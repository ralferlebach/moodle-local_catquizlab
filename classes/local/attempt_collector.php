<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Attempt collector: copy a finished engine attempt into an analysis trace.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Reads a finished adaptive attempt from the engine tables into a lab trace (E3.5).
 *
 * After the worker has played an attempt through the adaptivequiz UI, the CAT
 * engine has recorded which items it selected, the responses, and the final
 * ability estimate with its standard error. This class copies that black-box
 * record — the adaptivequiz_attempt's question usage plus the engine's
 * local_catquiz_attempts / local_catquiz_personparams rows (the tables the
 * Wunderbyte simulation scripts write) — into a compact {@see attempt} trace and
 * marks the attempt collected.
 *
 * Reading the engine tables obviously needs the engine and the host activity, so
 * {@see self::collect()} returns null when either is absent (which keeps CI and
 * stand-alone installs green). The trace assembly itself, {@see self::build_trace()},
 * is pure and testable without any engine.
 */
class attempt_collector {
    /**
     * @var array<string, callable> Faults a test injects (order of 01.12.2026 §3.1): 'aftertrace' runs right after
     *     the trace is stored and before the person's engine parameters go (a process that dies there).
     */
    protected static array $faults = [];

    /**
     * Inject a fault, for a test. Refused outside PHPUnit and Behat.
     *
     * @param string $fault 'aftertrace'.
     * @param callable|null $fn What happens there (it may throw); null takes the fault away.
     * @return void
     */
    public static function simulate(string $fault, ?callable $fn): void {
        if (!(defined('PHPUNIT_TEST') && PHPUNIT_TEST) && !(defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING)) {
            throw new \coding_exception('simulate() is for tests only.');
        }
        if ($fn === null) {
            unset(self::$faults[$fault]);
        } else {
            self::$faults[$fault] = $fn;
        }
    }
    /**
     * Queue the ad-hoc task that collects a run's attempts.
     *
     * @param int $runid The run whose attempts to collect.
     * @return void
     */
    public static function queue(int $runid): void {
        $task = new \local_catquizlab\task\collect_attempts();
        $task->set_custom_data(['runid' => $runid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Collect every attempt of a run that carries an engine attempt id.
     *
     * @param int $runid The run to collect.
     * @return array{candidates: int, collected: int, runtimems: int} What was collected and how long it took.
     */
    public static function collect_run(int $runid): array {
        global $DB;

        $started = microtime(true);
        $readsbefore = $DB->perf_get_reads();
        $writesbefore = $DB->perf_get_writes();
        // Only sittings that finished: collecting a queued, running or failed one would turn it into "collected"
        // behind the scheduler's back (#138).
        [$insql, $params] = $DB->get_in_or_equal([attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED,
            attempt_scheduler::STATUS_TRACEPENDING], SQL_PARAMS_NAMED, 'st');
        $attempts = $DB->get_records_select(
            'local_catquizlab_attempt',
            'runid = :runid AND engineattemptid IS NOT NULL AND engineattemptid > 0 AND status ' . $insql,
            ['runid' => $runid] + $params,
            'id ASC',
            'id'
        );

        $collected = 0;
        $statuses = [attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED,
            attempt_scheduler::STATUS_TRACEPENDING];
        foreach ($attempts as $attempt) {
            // Under the sitting's lock, on its status as it is now (#138): a worker report or the trace look may have
            // changed it since the list was read.
            [, $trace] = sitting_lock::run((int) $attempt->id, sitting_lock::COLLECT_WAIT, static function () use (
                $DB,
                $attempt,
                $statuses
            ): ?array {
                $row = $DB->get_record('local_catquizlab_attempt', ['id' => $attempt->id], 'id, status, tries, runid');
                if (!$row || !in_array((int) $row->status, $statuses, true)) {
                    return null;
                }
                $trace = self::collect((int) $attempt->id);
                // A sitting that waited for its trace and has it now is collected now, and said so in its history, as
                // when the pipeline's look finds it (#138). It used to change status here without a word: its history
                // ended with "waiting for its trace", and the run was not told that one more sitting had finished.
                if ($trace !== null && (int) $row->status === attempt_scheduler::STATUS_TRACEPENDING) {
                    $looks = $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $row->id,
                        'outcome' => attempt_history::TRACE_PENDING]);
                    attempt_history::record((int) $row->id, attempt_history::COLLECTED, [
                        'tryno' => (int) $row->tries,
                        'detail' => get_string('history:tracearrived', 'local_catquizlab', $looks),
                    ]);
                    run_lifecycle::attempt_finished((int) $row->runid);
                }
                return $trace;
            });
            if ($trace !== null) {
                $collected++;
            }
        }

        return [
            'candidates' => count($attempts),
            'collected'  => $collected,
            'runtimems'  => (int) round((microtime(true) - $started) * 1000),
            'dbreads'    => $DB->perf_get_reads() - $readsbefore,
            'dbwrites'   => $DB->perf_get_writes() - $writesbefore,
        ];
    }

    /** @var string[] Why the last collect() stored nothing: the trace's defects (#138). */
    protected static array $lastdefects = [];

    /** @var array|null The completion verdict of the last collection that reached the engine (completion_contract). */
    protected static ?array $lastcompletion = null;

    /** @var string The path collections are made on, for the verdict's provenance (set_source()). */
    protected static string $completionsource = 'collector';

    /**
     * Whether a trace holds what a sitting administered (#138): at least one answered question, and items and
     * responses that describe the same questions.
     *
     * @param array $trace A built trace.
     * @return bool
     */
    public static function usable(array $trace): bool {
        return array_intersect(self::defects($trace), ['noanswers', 'itemsmismatch', 'badresponse']) === [];
    }

    /**
     * What a trace lacks to be stored as the record of a finished sitting (#138, re-audit 2026-11-09).
     *
     * The contract, each clause a code:
     * - noattempt: the host's attempt was not found;
     * - notcomplete: the host's attempt is not complete yet, so its answers may still be written;
     * - noengineresult: the engine's own record of the attempt is missing, so the final ability would be invented
     *   (it used to read as 0.0);
     * - noanswers: not one question with an answer (a null fraction is a question shown and not answered);
     * - itemsmismatch: items, responses and nitems do not name the same questions in the same order;
     * - badresponse: an answer that is not a fraction between 0 and 1;
     * - badtheta: a final ability that is not a finite number;
     * - nostop: nothing says why the sitting ended — no stop criterion, no host stop code, no engine status.
     *
     * The engine part ($engine, from read_engine_attempt()) is optional, so a trace on its own can be checked too.
     * A sitting with defects is not collected: it waits for its trace and, if the defects stay, is given up as a
     * technical non-result; it never reaches a result, a figure or an export.
     *
     * @param array $trace A built trace.
     * @param array|null $engine What was read from the engine, when it was read.
     * @return string[] The codes, empty when the trace may be stored.
     */
    public static function defects(array $trace, ?array $engine = null): array {
        $defects = [];
        if ($engine !== null) {
            if (empty($engine['found'])) {
                return ['noattempt'];
            }
            if (($engine['attemptstate'] ?? '') !== 'complete') {
                $defects[] = 'notcomplete';
            }
            if (empty($engine['catquizrow'])) {
                $defects[] = 'noengineresult';
            }
        }
        $responses = (array) ($trace['responses'] ?? []);
        $items = array_values((array) ($trace['items'] ?? []));
        $answered = array_filter($responses, static fn($fraction): bool => $fraction !== null);
        if ($answered === []) {
            $defects[] = 'noanswers';
        }
        if (
            $items !== array_keys($responses)
            || (isset($trace['nitems']) && (int) $trace['nitems'] !== count($items))
        ) {
            $defects[] = 'itemsmismatch';
        }
        foreach ($answered as $fraction) {
            if (!is_numeric($fraction) || !is_finite((float) $fraction) || $fraction < 0 || $fraction > 1) {
                $defects[] = 'badresponse';
                break;
            }
        }
        if (array_key_exists('finaltheta', $trace) && !is_finite((float) $trace['finaltheta'])) {
            $defects[] = 'badtheta';
        }
        if ($engine !== null) {
            $stop = trim((string) ($trace['stopreason'] ?? '')) !== '' || ($trace['hoststopcode'] ?? null) !== null
                || ($trace['enginestatus'] ?? null) !== null;
            if (!$stop) {
                $defects[] = 'nostop';
            }
        }

        return $defects;
    }

    /**
     * A technical end of the host as a lifecycle event of its own, once per engine attempt (#176 AK06): when the host
     * closed it — its timefinished, null when it keeps none, never made up — and when the lab found it.
     *
     * @param int $attemptid The sitting.
     * @param array $verdict The completion verdict.
     * @return void
     */
    protected static function record_host_end(int $attemptid, array $verdict): void {
        global $DB;

        if ($verdict['class'] !== completion_contract::TECHNICAL) {
            return;
        }
        $engine = (int) ($verdict['host']['engineattemptid'] ?? 0);
        if (
            $DB->record_exists('local_catquizlab_attemptlog', ['attemptid' => $attemptid,
                'outcome' => attempt_history::HOST_CLOSED, 'engineattemptid' => $engine])
        ) {
            return;
        }
        $closedat = $verdict['host']['timefinished'] ?? null;
        attempt_history::record($attemptid, attempt_history::HOST_CLOSED, [
            'engineattemptid' => $engine,
            'reasoncode' => (string) $verdict['technical'],
            'executionid' => 0,
            'detail' => get_string('history:hostclosed', 'local_catquizlab', (object) [
                'why' => (string) $verdict['technical'],
                'answered' => (int) ($verdict['host']['answered'] ?? 0),
                'closed' => $closedat !== null ? gmdate('Y-m-d H:i:s', (int) $closedat) . 'Z'
                    : get_string('history:hostclosedunknown', 'local_catquizlab'),
            ]),
            'extra' => ['hostend' => [
                'technical' => (string) $verdict['technical'],
                'stopcode' => $verdict['host']['stopcode'] ?? null,
                'enginestatus' => $verdict['host']['enginestatus'] ?? null,
                'closedat' => $closedat !== null ? gmdate('Y-m-d\TH:i:s\Z', (int) $closedat) : null,
                'detectedat' => gmdate('Y-m-d\TH:i:s\Z'),
                'detectedby' => (string) $verdict['source'],
                'answered' => $verdict['host']['answered'] ?? null,
                'startedat' => isset($verdict['host']['timecreated']) && $verdict['host']['timecreated'] !== null
                    ? gmdate('Y-m-d\TH:i:s\Z', (int) $verdict['host']['timecreated']) : null,
            ]],
        ]);
    }

    /**
     * The completion verdict of the last collect() that reached the engine, stored or not (completion_contract).
     *
     * @return array|null
     */
    public static function last_completion(): ?array {
        return self::$lastcompletion;
    }

    /**
     * The path the next collections are made on, for the verdict's provenance; 'collector' by default.
     *
     * @param string $source worker-report, late-report, lease-recovery, trace-pending, resume, recollect, …
     * @return void
     */
    public static function set_source(string $source): void {
        self::$completionsource = $source !== '' ? $source : 'collector';
    }

    /**
     * What the completion contract needs of a run's design: strategy, minimum, maximum, the SE bound, and for a fixed
     * form the question ids of the run's pool — the form as materialised for this run, not a number.
     *
     * @param int $runid The run.
     * @return array
     */
    public static function design_of(int $runid): array {
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        $definition = $run ? run_registry::definition_for($run) : [];
        $options = $definition === [] ? [] : test_provisioner::options_from_definition($definition);
        $strategy = (string) ($definition['strategy'] ?? '');
        $design = [
            'strategy' => $strategy,
            'minitems' => $options !== [] && $strategy !== '' && strategy_catalog::uses($strategy, 'globalmin')
                ? (int) $options['minquestions'] : 0,
            'maxitems' => $options !== [] ? (int) $options['maxquestions'] : 0,
            'semin' => $definition['budgets']['se']['min'] ?? null,
        ];
        if ($strategy !== '' && strategy_catalog::fixed_form($strategy)) {
            $design['form'] = array_map('intval', $DB->get_fieldset_select(
                'local_catquizlab_item',
                'questionid',
                'runid = :runid',
                ['runid' => $runid]
            ));
        }

        return $design;
    }

    /**
     * Why the last collect() stored nothing.
     *
     * @return string[] Defect codes; empty after a collection that stored a trace.
     */
    public static function last_defects(): array {
        return self::$lastdefects;
    }

    /**
     * Forget the last collection's defects, before a collection that may not be this class's own (tests).
     *
     * @return void
     */
    public static function clear_defects(): void {
        self::$lastdefects = [];
    }

    /**
     * Read a sitting's engine attempt and judge its end, writing nothing: the trace as it would be stored, what it
     * lacks by the contract, and the completion verdict (shared by collect() and preview(), so that a dry run judges
     * exactly as the collection will).
     *
     * @param \stdClass $attempt The sitting's row, with the engine attempt to read in engineattemptid.
     * @param string $source The path that asks, kept with the verdict.
     * @return array{trace: ?array, engine: ?array, defects: string[], completion: ?array}
     */
    protected static function assemble(\stdClass $attempt, string $source): array {
        if (
            empty($attempt->engineattemptid)
            || !environment::engine_available()
            || !environment::adaptivequiz_available()
        ) {
            return ['trace' => null, 'engine' => null, 'defects' => ['noengine'], 'completion' => null];
        }

        $engine = self::read_engine_attempt((int) $attempt->engineattemptid);
        if ($engine === null) {
            return ['trace' => null, 'engine' => null, 'defects' => ['noattempt'], 'completion' => null];
        }

        $trace = self::build_trace(
            $engine['finaltheta'],
            $engine['finalse'],
            $engine['responses'],
            $engine['stopreason']
        );
        $trace['enginestatus'] = $engine['enginestatus'] ?? null;
        $trace['hoststopcode'] = $engine['hoststopcode'] ?? null;
        // What the engine knows about the validity of this sitting (#112): N,
        // share of points and SE per scale by its own functions, and its own
        // verdict. Kept here so that results need not ask the engine again.
        $trace['enginevalidity'] = engine_validity::measure((int) $attempt->engineattemptid);
        // Where the engine has nothing, why — kept with the sitting, not guessed later (AK 7).
        $trace['enginevalidityunknown'] = $trace['enginevalidity'] === null
            ? engine_validity::unmeasured_reason((int) $attempt->engineattemptid) : null;
        // The engine's own request timing for this sitting, where it traced it
        // (local_catquiz #136): kept here, beyond the engine's retention (#110).
        $trace['engineperf'] = engine_perf::for_sitting((int) $attempt->engineattemptid);
        $debug = $engine['debug'] ?? [];
        // The debug_info blob comes first, since it carries the whole path; the
        // attempt row is the fallback that exists on every site.
        $trace['scaleabilities'] = $debug['scaleabilities'] ?: ($engine['finalabilities'] ?? []);

        // The precision the administered items imply, globally and per scale.
        // The engine's own standard errors would be preferred; they are absent,
        // and this is computable from what the lab generated.
        $precision = precision::for_attempt(
            (int) $attempt->runid,
            (array) ($trace['items'] ?? []),
            (float) ($trace['finaltheta'] ?? 0.0),
            (array) $trace['scaleabilities']
        );
        $trace['information'] = $precision['information'];
        if (($trace['finalse'] ?? null) === null) {
            $trace['finalse'] = $precision['global'];
        }
        $trace['questionsperscale'] = $debug['questionsperscale'] ?? [];
        $trace['abilitypath'] = $debug['abilitypath'] ?? [];
        $trace['steps'] = $debug['steps'] ?? 0;
        // Per-scale standard errors come from the engine's person parameters,
        // not from debug_info. Without them the local agreement measures — is
        // the estimated deviation within one or two standard errors of the true
        // one — cannot be computed at all, and guessing a value would turn a
        // missing measurement into a fabricated one.
        // The engine's own values first, and what they leave out is filled from
        // the computed precision. Empty means "nothing usable", not "no rows":
        // the engine writes person parameters with a null standard error, so
        // the array arrives populated and useless.
        $engineerrors = array_filter(
            (array) ($engine['scalestandarderrors'] ?? []),
            static fn($value): bool => $value !== null
        );
        if ($engineerrors === []) {
            $engineerrors = [];
            foreach ($precision['scales'] as $scaleid => $scale) {
                if ($scale['se'] !== null) {
                    $engineerrors[$scaleid] = $scale['se'];
                }
            }
        }
        $trace['scalestandarderrors'] = $engineerrors;
        // The progress row carries what debug_info does not: which scales were
        // active, dropped or locked, and the item sequence. It survives the
        // attempt today, but only until the activity is deleted, and the engine
        // ships a delete() for it — so the lab keeps its own copy rather than
        // depending on someone else's retention decision.
        $trace['progress'] = self::read_progress((int) $attempt->engineattemptid);

        // The engine's own per-question summary, where debug_info no longer
        // carries the path. From catquiz 1.2.1 (2026092612) on, debug_info is
        // empty and the progress row is deleted when the attempt ends — so a
        // sitting was collected with its fifteen items and a step count of
        // zero. The summary has one entry per question with the ability after
        // it, which is the path.
        $summary = self::read_summary((int) $attempt->engineattemptid);

        // Richest first. The progress trace (progressretention = trace) holds
        // every scale's estimate after every answer; debug_info holds the
        // same when store_debug_info is on; the attempt summary holds only the
        // scale of each question.
        $progresspath = self::path_from_progress_trace((array) ($trace['progress']['abilitytrace'] ?? []));
        if ($trace['abilitypath'] === [] && $progresspath !== []) {
            $trace['abilitypath'] = $progresspath;
        }
        if ($trace['abilitypath'] === [] && $summary !== []) {
            $trace['abilitypath'] = $summary;
        }
        $trace['summarysteps'] = max(count($summary), count($progresspath));

        $trace['steps'] = self::step_series($trace, $debug);

        // A trace is one that holds what was administered (#138): an engine attempt that answers with no item and
        // no response has not been read, whatever else it says. Nothing is written; the caller holds the sitting
        // as waiting for its trace.
        // The whole contract (#138, re-audit 2026-11-09): complete in the host, recorded by the engine, answers
        // that are fractions of the questions named, a final ability, and a reason for the end.
        $trace['consistency'] = [
            // What the host counts beside what was read, kept so the agreement can be measured on real runs.
            'hostattempted' => $engine['questionsattempted'],
            'answered' => count(array_filter((array) $trace['responses'], static fn($f): bool => $f !== null)),
            'presented' => count((array) $trace['responses']),
        ];
        $defects = self::defects($trace, $engine);
        // How it ended, told apart before anything is stored or removed (P0 "[ENGINE-LIFECYCLE]", re-audit
        // 27.11.2026): until 0.7.84 the end code was read after the trace was stored and the person parameters gone.
        $design = self::design_of((int) $attempt->runid);
        $completion = completion_contract::judge([
            'state' => (string) $engine['attemptstate'],
            'stopcode' => $engine['hoststopcode'] ?? null,
            'enginestatus' => $engine['enginestatus'] ?? null,
            'stopreason' => (string) $engine['stopreason'],
            'answered' => (int) $engine['questionsattempted'],
            'slots' => count((array) $engine['responses']),
            'engineattemptid' => (int) $attempt->engineattemptid,
            'qubaid' => (int) $engine['uniqueid'],
            'timecreated' => $engine['timecreated'],
            'timefinished' => $engine['timefinished'],
        ], $trace, $defects, $design, $source);

        return ['trace' => $trace, 'engine' => $engine, 'defects' => $defects, 'completion' => $completion];
    }

    /**
     * How a sitting's engine attempt would be collected now, writing nothing (#179, order of 01.12.2026 §3): what the
     * trace lacks by the contract, the completion verdict, and what the host holds. For the dry run of a
     * reconciliation, which has to judge exactly as the collection will.
     *
     * @param int $attemptid The sitting.
     * @param int $engineattemptid The engine attempt to read; 0 for the bound one.
     * @param string $source The path that asks.
     * @return array{defects: string[], completion: ?array, answered: ?int, state: ?string, collectable: bool}
     */
    public static function preview(int $attemptid, int $engineattemptid = 0, string $source = 'preview'): array {
        global $DB;

        $attempt = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid], '*', MUST_EXIST);
        if ($engineattemptid > 0) {
            $attempt->engineattemptid = $engineattemptid;
        }
        $read = self::assemble($attempt, $source);

        return [
            'defects' => $read['defects'],
            'completion' => $read['completion'],
            'answered' => $read['engine'] !== null ? (int) $read['engine']['questionsattempted'] : null,
            'state' => $read['engine'] !== null ? (string) $read['engine']['attemptstate'] : null,
            'collectable' => $read['completion'] !== null && $read['defects'] === [],
        ];
    }

    /**
     * Collect one attempt's trace from the engine and store it.
     *
     * Called only with the sitting's lock held (sitting_lock): the caller has read the sitting's status under it.
     * The status "collected", the trace, the engine attempt id and the caller's own fields ($set, such as the
     * runtime) are written in one update, so no reader sees a sitting collected without its trace or a trace
     * without its engine attempt (#138).
     *
     * @param int $attemptid The lab attempt id (local_catquizlab_attempt).
     * @param int $engineattemptid The engine attempt, when the caller has just learnt it; 0 for the stored one.
     * @param array $set Further fields of the sitting to write with the trace.
     * @return array|null The stored trace, or null when the engine data is unavailable or does not satisfy the
     *     contract (see last_defects()).
     */
    public static function collect(int $attemptid, int $engineattemptid = 0, array $set = []): ?array {
        global $DB;

        self::$lastdefects = [];
        self::$lastcompletion = null;
        $attempt = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid], '*', MUST_EXIST);
        if ($engineattemptid > 0) {
            $attempt->engineattemptid = $engineattemptid;
        }
        $read = self::assemble($attempt, self::$completionsource);
        self::$lastdefects = $read['defects'];
        self::$lastcompletion = $read['completion'];
        if ($read['completion'] === null) {
            return null;
        }
        $trace = $read['trace'];
        $engine = $read['engine'];
        self::record_host_end($attemptid, self::$lastcompletion);
        if (self::$lastdefects !== []) {
            return null;
        }
        // The verdict travels with the trace: the figures read it from there (result_validity).
        $trace['completion'] = self::$lastcompletion;

        $json = json_encode($trace, JSON_UNESCAPED_SLASHES);
        $DB->update_record('local_catquizlab_attempt', (object) (trace_digest::fields((string) $json) + [
            'id'              => $attemptid,
            'status'          => attempt_scheduler::STATUS_COLLECTED,
            'tracejson'       => $json,
            // Its size beside it, for reading traces in batches bounded by bytes (#147).
            'tracebytes'      => strlen((string) $json),
            'engineattemptid' => (int) $attempt->engineattemptid,
            'completionjson'  => json_encode(self::$lastcompletion, JSON_UNESCAPED_SLASHES),
            // Set with the trace, cleared once the parameters are gone: a cleanup cut off between the two is resumed
            // by the sweep (resume_cleanup(), order of 01.12.2026 §3.1, #174 AK02).
            'paramcleanup'    => 1,
            'timemodified'    => time(),
        ] + $set));

        // The engine's person parameters for this person have done their work:
        // the numbers are in this plugin's tables now. They go, so the next
        // simulated person is estimated from their own answers alone — and so
        // the context never accumulates fifty identical abilities, whose
        // standard deviation is zero and which the engine then divides by.
        if (isset(self::$faults['aftertrace'])) {
            (self::$faults['aftertrace'])($attemptid);
        }
        self::cleanup_params($attemptid);

        // Why it ended, as a code, now that the stop reason is known — and in
        // the run's record of ends in moodledata (#107). The ends a test was
        // designed to reach are results as much as failures are faults.
        $runid = (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $attemptid]);
        $runrecord = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        $rundefinition = $runrecord ? run_registry::definition_for($runrecord) : [];
        $options = $rundefinition === [] ? [] : test_provisioner::options_from_definition($rundefinition);
        $strategy = (string) ($rundefinition['strategy'] ?? '');
        $code = attempt_history::record_outcome_reason($attemptid, (string) ($trace['stopreason'] ?? ''), [
            'strategy' => $strategy,
            'finalse'  => $trace['finalse'] ?? null,
            'semin'    => $rundefinition['budgets']['se']['min'] ?? null,
            // The design's minimum, and the engine's code (#118): without them an
            // end after seven of fifteen questions read as a standard error reached.
            'minitems' => $options !== [] && strategy_catalog::uses($strategy, 'globalmin') ? (int) $options['minquestions'] : 0,
            'maxitems' => $options !== [] ? (int) $options['maxquestions'] : 0,
            'enginestatus' => $trace['enginestatus'] ?? null,
            'hoststopcode' => $trace['hoststopcode'] ?? null,
            'dropped'  => count((array) ($trace['progress']['droppedscales'] ?? [])),
            'played'   => (int) ($trace['nitems'] ?? count((array) ($trace['items'] ?? []))),
            'poolsize' => $DB->count_records('local_catquizlab_item', ['runid' => $runid]),
        ] + (isset($trace['enginevalidity']['n']) ? ['answered' => (int) $trace['enginevalidity']['n']] : []));
        artefact_store::document($attemptid, attempt_history::COLLECTED, $code);

        return $trace;
    }

    /**
     * The person's engine parameters in the run's contexts go, once the trace is stored; the flag is cleared after.
     *
     * Only for a sitting whose trace is stored (collected or validated, with its trace). Not while the same account has
     * another sitting in play: its parameters are that sitting's (0.7.93) — the flag stays, the sweep comes back.
     *
     * @param int $attemptid The sitting.
     * @return string done, deferred:<why> or nothing:<why>.
     */
    public static function cleanup_params(int $attemptid): string {
        global $DB;

        $sitting = $DB->get_record_sql(
            "SELECT a.id, a.runid, a.status, a.paramcleanup, p.moodleuserid,
                    CASE WHEN a.tracejson IS NULL THEN 0 ELSE 1 END AS hastrace
               FROM {local_catquizlab_attempt} a
          LEFT JOIN {local_catquizlab_person} p ON p.id = a.personid
              WHERE a.id = :id",
            ['id' => $attemptid]
        );
        if (!$sitting || (int) $sitting->paramcleanup !== 1) {
            return 'nothing:not-pending';
        }
        $stored = in_array((int) $sitting->status, [attempt_scheduler::STATUS_COLLECTED,
            attempt_scheduler::STATUS_VALIDATED], true) && (int) $sitting->hastrace === 1;
        if (!$stored) {
            // No trace stored (a reset, a retire): the parameters stay, as they would without the flag.
            $DB->set_field('local_catquizlab_attempt', 'paramcleanup', 0, ['id' => $attemptid]);

            return 'nothing:no-trace';
        }
        $userid = (int) ($sitting->moodleuserid ?? 0);
        if ($userid > 0) {
            $busy = $DB->record_exists_sql(
                "SELECT 1
                   FROM {local_catquizlab_attempt} o
                   JOIN {local_catquizlab_person} op ON op.id = o.personid
                  WHERE op.moodleuserid = :userid AND o.id <> :id AND o.status = :running",
                ['userid' => $userid, 'id' => $attemptid, 'running' => attempt_scheduler::STATUS_RUNNING]
            );
            if ($busy) {
                // To the back of the line: the next tick takes the others first (resume_cleanup() reads oldest first).
                $DB->set_field('local_catquizlab_attempt', 'timemodified', time(), ['id' => $attemptid]);

                return 'deferred:account-in-play';
            }
            user_provisioner::forget_engine_person_params((int) $sitting->runid, $userid);
        }
        $DB->set_field('local_catquizlab_attempt', 'paramcleanup', 0, ['id' => $attemptid]);

        return 'done';
    }

    /**
     * Resume cleanups cut off after the trace was stored (the sweep, order of 01.12.2026 §3.1): sittings still flagged a
     * minute after their last change, each with its lock (one held is left for the next tick).
     *
     * @param int $now The clock.
     * @param int $limit At most this many per call.
     * @return int Cleanups completed.
     */
    public static function resume_cleanup(int $now, int $limit): int {
        global $DB;

        $ids = array_map('intval', array_keys($DB->get_records_select(
            'local_catquizlab_attempt',
            'paramcleanup = 1 AND timemodified < :before',
            ['before' => $now - 60],
            'timemodified, id',
            'id',
            0,
            $limit
        )));
        $done = 0;
        foreach ($ids as $id) {
            [$had, $result] = sitting_lock::run($id, 0, static fn(): string => self::cleanup_params($id));
            $done += $had && $result === 'done' ? 1 : 0;
        }

        return $done;
    }

    /**
     * Assemble a compact trace from the engine's final estimate and responses.
     *
     * @param float $finaltheta The engine's final ability estimate.
     * @param float|null $finalse The final standard error, if known.
     * @param array $responses Map of question id to response fraction (0..1), in item order.
     * @param string $stopreason The engine's stop criterion, if any.
     * @return array The trace (finaltheta, finalse, items, responses, nitems, stopreason).
     */
    public static function build_trace(float $finaltheta, ?float $finalse, array $responses, string $stopreason = ''): array {
        $items = array_keys($responses);

        return [
            'finaltheta' => round($finaltheta, 5),
            'finalse'    => $finalse === null ? null : round($finalse, 5),
            'items'      => $items,
            'responses'  => $responses,
            'nitems'     => count($items),
            'stopreason' => $stopreason,
        ];
    }

    /**
     * Read a finished engine attempt: final ability/SE and the per-item responses.
     *
     * Mirrors the engine schema used by the Wunderbyte simulation scripts: the
     * adaptivequiz_attempt carries the question usage; question_attempts /
     * question_attempt_steps hold the played items and their fractions;
     * local_catquiz_attempts / local_catquiz_personparams hold the final ability
     * and standard error.
     *
     * @param int $engineattemptid The adaptivequiz_attempt id.
     * @return array|null The engine data, or null when the attempt is not found.
     */
    protected static function read_engine_attempt(int $engineattemptid): ?array {
        global $DB;

        $aq = $DB->get_record('adaptivequiz_attempt', ['id' => $engineattemptid]);
        if (!$aq) {
            return null;
        }

        // Both spellings of the component (catquiz::component_names()): a sitting
        // whose result page was never saved keeps 'mod_adaptivequiz', and its
        // engine row — ability, SE, status — was not found under 'adaptivequiz'.
        $catquiz = $DB->get_record_select(
            'local_catquiz_attempts',
            "attemptid = :attemptid AND component IN ('adaptivequiz', 'mod_adaptivequiz')",
            ['attemptid' => $engineattemptid],
            '*',
            IGNORE_MULTIPLE
        );
        $finaltheta = $catquiz ? (float) $catquiz->personability_after_attempt : 0.0;
        $finalse = self::final_standarderror($catquiz);

        return [
            // For the contract (defects()): found, complete, recorded by the engine, and what the host counts.
            'found'      => true,
            'attemptstate' => (string) ($aq->attemptstate ?? ''),
            'catquizrow' => (bool) $catquiz,
            'questionsattempted' => (int) ($aq->questionsattempted ?? 0),
            // For the completion contract: its usage and times as the host has them; null where it has none.
            'uniqueid' => (int) ($aq->uniqueid ?? 0),
            'timecreated' => isset($aq->timecreated) ? (int) $aq->timecreated : null,
            'timefinished' => isset($aq->timefinished) && (int) $aq->timefinished > 0 ? (int) $aq->timefinished : null,
            'finaltheta' => $finaltheta,
            'finalse'    => $finalse,
            'responses'  => self::read_responses((int) $aq->uniqueid),
            'stopreason' => (string) ($aq->attemptstopcriteria ?? ''),
            // The engine's own end code beside its text (#118): the text is in
            // the language of the moment, the number is not.
            'enginestatus' => ($catquiz && $catquiz->status !== null) ? (int) $catquiz->status : null,
            // The host's code of the end (mod_adaptivequiz #20, 2026100905 on); null before.
            'hoststopcode' => isset($aq->stopcode) && $aq->stopcode !== '' ? (string) $aq->stopcode : null,
            'debug'      => self::parse_debug_info(
                (string) ($catquiz->debug_info ?? ''),
                (int) ($catquiz->contextid ?? 0)
            ),
            'scalestandarderrors' => self::read_scale_standarderrors($catquiz),
            // Computed from the items the person actually saw, because the
            // engine leaves the person parameters' standard error empty and a
            // diagnosis without a precision is a number without a claim.
            'precision' => null,
            // The engine records the final per-scale abilities on its own
            // attempt row. debug_info holds them too, but only when the site
            // has debug information switched on, so a plain run collected
            // nothing and every local diagnostic was left without data.
            'finalabilities' => self::read_final_abilities($catquiz),
        ];
    }

    /**
     * The sitting's own engine progress, as the collector reads it (progress_provenance, #168).
     *
     * @param int $engineattemptid The activity's attempt.
     * @return array The progress; empty when the engine has none.
     */
    public static function progress_of(int $engineattemptid): array {
        return self::read_progress($engineattemptid);
    }

    /**
     * The ability path from an engine progress' ability trace, as the collector derives it (progress_provenance).
     *
     * @param array $abilitytrace Scale id => list of {step, ability}.
     * @return array[]
     */
    public static function path_of(array $abilitytrace): array {
        return self::path_from_progress_trace($abilitytrace);
    }

    /**
     * Archive the engine's progress snapshot of an attempt, if it still exists.
     *
     * The row currently outlives the attempt and is removed only when the
     * activity itself is deleted. That is not something to rely on: the engine
     * defines progress::delete(), and the table is documented as holding the
     * data needed to continue an attempt. A missing row is therefore treated as
     * ordinary rather than as an error.
     *
     * @param int $engineattemptid The engine attempt id.
     * @return array The decoded snapshot, or an empty array when it is gone.
     */
    protected static function read_progress(int $engineattemptid): array {
        global $DB;

        if ($engineattemptid <= 0 || !$DB->get_manager()->table_exists('local_catquiz_progress')) {
            return [];
        }

        // Keyed by the CAT attempt, not the activity's attempt: since catquiz
        // 1.2.1 local_catquiz_progress.attemptid is local_catquiz_attempts.id.
        // Looked up without a component filter, because the engine writes
        // "adaptivequiz" there while its own progress lookup asks for
        // "mod_adaptivequiz".
        //
        // Only by the CAT attempt where there is one (0.7.75, CI cd4a6dfc). Until 0.7.74 both numbers were asked for
        // and the newest row taken: the activity attempt's number is also the id of some other CAT attempt, and that
        // attempt's progress — another person's, often still running — was read as this sitting's whenever it was the
        // newer row. Its steps, scale states and ability path stood in the sitting (highestsub@50: 46 steps of
        // another sitting for 65 items; allsubs@50: 105 of another for 105, by scale one apart). The activity attempt's
        // number is asked for only where no CAT attempt exists (an engine before 1.2.1), and in both cases only rows
        // of the sitting's own person count.
        $owner = (int) $DB->get_field('adaptivequiz_attempt', 'userid', ['id' => $engineattemptid]);
        if ($owner <= 0) {
            return [];
        }
        $catattemptid = (int) $DB->get_field_sql(
            'SELECT MAX(id) FROM {local_catquiz_attempts} WHERE attemptid = :attemptid AND userid = :userid',
            ['attemptid' => $engineattemptid, 'userid' => $owner]
        );
        $record = $DB->get_records(
            'local_catquiz_progress',
            ['attemptid' => $catattemptid > 0 ? $catattemptid : $engineattemptid, 'userid' => $owner],
            'id DESC',
            '*',
            0,
            1
        );
        if (!$record) {
            return [];
        }
        $record = reset($record);
        // The engine's own reader where it has one (local_catquiz #177, 2026112700): the progress is a head of fixed
        // size and its events, and only replaying the events gives the played questions, responses and abilities in
        // the structure before. Older engines keep everything in the head's JSON.
        $reader = [\local_catquiz\teststrategy\progress::class, 'stored_structure'];
        $decoded = is_callable($reader) && $catattemptid > 0
            ? $reader($catattemptid, (string) ($record->json ?? ''))
            : json_decode((string) ($record->json ?? ''), true);
        if (!is_array($decoded)) {
            return [];
        }

        // Only the parts the test-flow view needs are kept. The rest is engine
        // bookkeeping and would bloat every trace row.
        $keep = [
            'playedquestions', 'playedquestionsbyscale', 'activescales',
            'droppedscales', 'lockedscales', 'responses', 'abilities',
            'preattemptabilities', 'starttime',
            // The step-by-step path, written by catquiz 1.2.1 when
            // progressretention is "trace". Without this key in the list the
            // richest source the engine offers was read and thrown away.
            'abilitytrace',
            // Every change of a scale's state with its step, in trace mode
            // (local_catquiz#133): what was active, locked or dropped when.
            'scalestatetrace',
        ];

        return array_intersect_key($decoded, array_flip($keep));
    }

    /**
     * Build the per-step series of a test flow.
     *
     * Prefers the progress snapshot, which records the ability after each
     * response; falls back to the step count debug_info reports, which is all
     * that survives once the progress row is deleted.
     *
     * @param array $trace The trace being assembled.
     * @param array $debug The parsed debug_info.
     * @return int The number of steps.
     */
    protected static function step_series(array $trace, array $debug): int {
        $progress = (array) ($trace['progress'] ?? []);
        $played = (array) ($progress['playedquestions'] ?? []);

        if ($played !== []) {
            return count($played);
        }

        // The sources in the order they are trustworthy, the first that has an
        // answer winning: the engine's per-question summary, its debug step
        // count, and last the items actually read back from the question usage
        // — which exist whatever the engine version, because they are Moodle's
        // own record of what was asked.
        $candidates = [
            (int) ($trace['summarysteps'] ?? 0),
            (int) ($debug['steps'] ?? 0),
            count((array) ($trace['items'] ?? [])),
        ];
        foreach ($candidates as $candidate) {
            if ($candidate > 0) {
                return $candidate;
            }
        }

        return 0;
    }

    /**
     * The ability path from the engine's progress trace.
     *
     * catquiz 1.2.1 records, with progressretention = trace, a list per scale
     * of {step, ability}. Turned round into one entry per step with every
     * scale's ability at that step — the shape the debug_info path had.
     *
     * @param array $abilitytrace Scale id => list of {step, ability}.
     * @return array[]
     */
    protected static function path_from_progress_trace(array $abilitytrace): array {
        $bystep = [];
        foreach ($abilitytrace as $scaleid => $entries) {
            foreach ((array) $entries as $entry) {
                $entry = (array) $entry;
                if (!isset($entry['step'], $entry['ability'])) {
                    continue;
                }
                $bystep[(int) $entry['step']][(int) $scaleid] = (float) $entry['ability'];
            }
        }
        ksort($bystep);

        $path = [];
        foreach ($bystep as $step => $abilities) {
            if ($step <= 0) {
                continue;
            }
            ksort($abilities);
            $path[] = ['step' => $step, 'abilities' => $abilities];
        }

        return $path;
    }

    /**
     * The ability after each question, from the engine's attempt summary.
     *
     * @param int $engineattemptid The adaptivequiz attempt.
     * @return array[] One entry per question: questionid, scaleid, ability.
     */
    protected static function read_summary(int $engineattemptid): array {
        global $DB;

        if ($engineattemptid <= 0) {
            return [];
        }

        $json = $DB->get_field('local_catquiz_attempts', 'json', ['attemptid' => $engineattemptid]);
        $decoded = json_decode((string) $json, true);
        $rows = (array) ($decoded['graphicalsummary_data'] ?? []);

        // The same shape the debug_info path had — step, and a scale => ability
        // map — so everything that reads the path (the test-flow view, the
        // export) reads this one without knowing which engine wrote it. The
        // summary gives the ability of the question's own scale; that is the
        // map's one entry.
        $path = [];
        foreach (array_values($rows) as $index => $row) {
            if (!is_array($row) || !array_key_exists('personability_after', $row)) {
                continue;
            }
            $scaleid = (int) ($row['questionscale'] ?? 0);
            $path[] = [
                'step'       => $index + 1,
                'abilities'  => [$scaleid => (float) $row['personability_after']],
                'questionid' => (int) ($row['id'] ?? 0),
                'response'   => isset($row['lastresponse']) ? (float) $row['lastresponse'] : null,
            ];
        }

        return $path;
    }

    /**
     * The final per-scale abilities the engine recorded for an attempt.
     *
     * @param \stdClass|false $catquiz The engine attempt row.
     * @return array<int, float> Ability keyed by engine scale id.
     */
    protected static function read_final_abilities($catquiz): array {
        if (!$catquiz || empty($catquiz->json)) {
            return [];
        }
        $decoded = json_decode((string) $catquiz->json, true);
        if (!is_array($decoded)) {
            return [];
        }

        return self::normalise_abilities($decoded['personabilities'] ?? []);
    }

    /**
     * Read the per-scale standard errors of a finished attempt.
     *
     * local_catquiz_personparams carries one row per scale with the ability and
     * its standard error. Older engine builds shipped the table without the
     * standarderror column, so a missing column is reported as no data rather
     * than as a fatal.
     *
     * @param \stdClass|false $catquiz The engine attempt row.
     * @return array<int, float> Standard error keyed by engine scale id.
     */
    protected static function read_scale_standarderrors($catquiz): array {
        global $DB;

        if (!$catquiz || empty($catquiz->attemptid)) {
            return [];
        }
        $columns = $DB->get_columns('local_catquiz_personparams');
        if (!isset($columns['standarderror']) || !isset($columns['attemptid'])) {
            return [];
        }

        // Keyed by attempt where the engine records one. It does not always:
        // a completed attempt left its person parameters with a null attemptid,
        // so asking by attempt alone found nothing at all. The user and context
        // of the attempt identify the same rows.
        $rows = $DB->get_records(
            'local_catquiz_personparams',
            ['attemptid' => (int) $catquiz->attemptid],
            '',
            'id, catscaleid, standarderror'
        );

        if (!$rows && !empty($catquiz->userid) && !empty($catquiz->contextid)) {
            $rows = $DB->get_records(
                'local_catquiz_personparams',
                ['userid' => (int) $catquiz->userid, 'contextid' => (int) $catquiz->contextid],
                '',
                'id, catscaleid, standarderror'
            );
        }

        $out = [];
        foreach ($rows as $row) {
            if ($row->standarderror !== null) {
                $out[(int) $row->catscaleid] = (float) $row->standarderror;
            }
        }

        return $out;
    }

    /**
     * Parse an ability line of the form "Scale name: 0.42, Other scale: -1.3".
     *
     * @param string $line The rendered line, possibly wrapped in quotes.
     * @param array $scalenames Scale name => engine scale id.
     * @return array<int, float> Ability keyed by scale id; names that cannot be
     *         resolved are left out rather than guessed at.
     */
    protected static function abilities_from_line(string $line, array $scalenames): array {
        $line = trim($line, "\" \t\n\r");
        if ($line === '' || $scalenames === []) {
            return [];
        }

        $out = [];
        // Split on the comma that precedes a name, not on any comma: a scale
        // name may contain one, and a decimal separator never does here.
        foreach (explode(',', $line) as $part) {
            $position = strrpos($part, ':');
            if ($position === false) {
                continue;
            }
            $name = trim(substr($part, 0, $position));
            $value = trim(substr($part, $position + 1));
            if (!is_numeric($value) || !isset($scalenames[$name])) {
                continue;
            }
            $out[(int) $scalenames[$name]] = (float) $value;
        }

        return $out;
    }

    /**
     * The engine scale names of a CAT context, for translating ability lines.
     *
     * @param int $contextid The CAT context.
     * @return array<string, int> Scale name => scale id.
     */
    protected static function scale_names(int $contextid): array {
        global $DB;

        if ($contextid <= 0 || !$DB->get_manager()->table_exists('local_catquiz_catscales')) {
            return [];
        }

        $names = [];
        foreach ($DB->get_records('local_catquiz_catscales', ['contextid' => $contextid], '', 'id, name') as $row) {
            $names[(string) $row->name] = (int) $row->id;
        }

        return $names;
    }

    /**
     * Extract the per-scale ability path and exposure from an engine debug_info blob.
     *
     * The engine records debug_info as a JSON list of per-step snapshots; the last
     * snapshot carries the final per-scale ability estimates (personabilities) and
     * the number of questions asked per scale (numquestionsperscale). These give
     * the subscale-level estimates the DPF diagnostics compare against the truth.
     *
     * @param string $json The debug_info JSON.
     * @param int $contextid The CAT context, used to translate scale names.
     * @return array{steps: int, scaleabilities: array<int, float>, questionsperscale: array}
     */
    public static function parse_debug_info(string $json, int $contextid = 0): array {
        $scalenames = self::scale_names($contextid);

        $empty = ['steps' => 0, 'scaleabilities' => [], 'questionsperscale' => []];
        if ($json === '') {
            return $empty;
        }
        $rows = json_decode($json, true);
        if (!is_array($rows) || $rows === []) {
            return $empty;
        }

        $last = null;
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['personabilities'])) {
                $last = $row;
            }
        }
        $last = $last ?? (array) end($rows);

        // The debug_info blob is a list of per-step snapshots, so the path is
        // the sequence of them — not just the final one. Reading only the last
        // snapshot, as this used to, discards the trajectory the test-flow view
        // exists to show.
        $path = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row) || !isset($row['personabilities'])) {
                continue;
            }
            $path[] = [
                'step'      => $index + 1,
                'abilities' => self::normalise_abilities($row['personabilities'], $scalenames),
            ];
        }

        return [
            'steps'             => count($rows),
            'scaleabilities'    => self::normalise_abilities($last['personabilities'] ?? [], $scalenames),
            'abilitypath'       => $path,
            'questionsperscale' => is_array($last['numquestionsperscale'] ?? null)
                ? $last['numquestionsperscale']
                : [],
        ];
    }

    /**
     * Normalise a personabilities structure to a scaleid => ability map.
     *
     * Accepts a map keyed by scale id or a list of rows with a scale id and value.
     *
     * @param mixed $abilities The raw personabilities value.
     * @param array $scalenames Scale name => engine scale id, for rendered lines.
     * @return array<int, float>
     */
    protected static function normalise_abilities($abilities, array $scalenames = []): array {
        // The engine's debug rows carry the abilities as a rendered line —
        // '"Scale A: 0.5, Scale A / K1: 0.4"' — rather than as a map. It reads
        // well in a report and says nothing a machine can use, so the names are
        // translated back into scale ids here. Without the translation the
        // whole ability path was silently dropped.
        if (is_string($abilities)) {
            return self::abilities_from_line($abilities, $scalenames);
        }

        if (!is_array($abilities)) {
            return [];
        }

        $out = [];
        foreach ($abilities as $key => $value) {
            if (is_array($value)) {
                $scaleid = $value['catscaleid'] ?? $value['scaleid'] ?? $key;
                $ability = $value['ability'] ?? $value['value'] ?? null;
                if ($ability !== null) {
                    $out[(int) $scaleid] = (float) $ability;
                }
            } else {
                $out[(int) $key] = (float) $value;
            }
        }
        return $out;
    }

    /**
     * Read the latest standard error recorded for the engine attempt.
     *
     * @param \stdClass|false $catquiz The local_catquiz_attempts row, if any.
     * @return float|null
     */
    protected static function final_standarderror($catquiz): ?float {
        global $DB;

        if (!$catquiz) {
            return null;
        }
        $params = $DB->get_records(
            'local_catquiz_personparams',
            ['attemptid' => $catquiz->id],
            'timemodified DESC, id DESC',
            'id, standarderror',
            0,
            1
        );
        $param = reset($params);

        return $param && $param->standarderror !== null ? (float) $param->standarderror : null;
    }

    /**
     * Read the per-item responses of a question usage, in slot order.
     *
     * @param int $questionusageid The question usage (adaptivequiz_attempt.uniqueid).
     * @return array Map of question id to response fraction.
     */
    protected static function read_responses(int $questionusageid): array {
        global $DB;

        if ($questionusageid <= 0) {
            return [];
        }
        // One query for the whole sitting: each question's last step (sequencenumber is unique per question
        // attempt). It used to be one query per question — 625 for a long classical sitting.
        $rows = $DB->get_recordset_sql(
            'SELECT qa.slot, qa.questionid, qas.fraction
               FROM {question_attempts} qa
          LEFT JOIN {question_attempt_steps} qas
                 ON qas.questionattemptid = qa.id
                AND qas.sequencenumber = (SELECT MAX(s2.sequencenumber)
                                            FROM {question_attempt_steps} s2
                                           WHERE s2.questionattemptid = qa.id)
              WHERE qa.questionusageid = :usage
           ORDER BY qa.slot ASC',
            ['usage' => $questionusageid]
        );
        $responses = [];
        foreach ($rows as $row) {
            $responses[(int) $row->questionid] = $row->fraction !== null ? (float) $row->fraction : null;
        }
        $rows->close();
        return $responses;
    }
}
