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
 * {@see self::collect()} returns null when either is absent (so a unit test
 * needs none). The trace assembly itself, {@see self::build_trace()},
 * is pure and testable without any engine.
 */
class attempt_collector {
    /**
     * @var int What is left to do after a sitting's trace was stored, as bits of local_catquizlab_attempt.paramcleanup
     *     (R2-P0-2, #174 AK02, #176): the person's engine parameters (1), the run's record of ends in moodledata (2)
     *     and the terminal history row (4). Set together with the trace; each bit is cleared once its step is done and
     *     shown done; whatever a crash cut off, the sweep finishes (resume_cleanup()). A row of 0.7.93 has 1.
     */
    public const FINALISE_PARAMS = 1;

    /** @var int The run's record of ends (artefact_store) is still to be written. */
    public const FINALISE_ARTEFACT = 2;

    /** @var int The terminal "collected" history row is still to be written. */
    public const FINALISE_HISTORY = 4;

    /** @var int Everything, as the trace is stored. */
    public const FINALISE_ALL = 7;

    /** @var string Outcome of the history for a cleanup decision (R2-P0-2, #176 AK06): its code is the decision. */
    public const CLEANUP_EVENT = 'paramcleanup';

    /**
     * @var array<string, callable> Faults a test injects (order of 01.12.2026 §3.1, R2-P0-2): 'aftertrace' runs right
     *     after the trace is stored and before the person's engine parameters go, 'afterparams' after they went,
     *     'afterartefact' after the record of ends was written — a process that dies there. 'beforedelete' runs with
     *     every check of a cleanup done and the claim lock held, right before the delete.
     */
    protected static array $faults = [];

    /**
     * Inject a fault, for a test. Refused outside PHPUnit and Behat.
     *
     * @param string $fault 'aftertrace', 'afterparams', 'afterartefact' or 'beforedelete'.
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
     * How many sittings of a run collect_run() looks at.
     *
     * @param int $runid The run.
     * @return int
     */
    public static function collectable(int $runid): int {
        global $DB;

        return $DB->count_records_select(
            'local_catquizlab_attempt',
            'runid = ? AND engineattemptid > 0 AND status IN (?, ?, ?)',
            [$runid, attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED,
                attempt_scheduler::STATUS_TRACEPENDING]
        );
    }

    /**
     * Collect every attempt of a run that carries an engine attempt id.
     *
     * @param int $runid The run to collect.
     * @param int $after Only sittings after this one: the cursor of a packet (#219).
     * @param int $limit At most this many, or 0 for all.
     * @return array{candidates: int, collected: int, lastid: int, runtimems: int, dbreads: int, dbwrites: int} What was collected,
     *     how long it took, and the database reads and writes it made.
     */
    public static function collect_run(int $runid, int $after = 0, int $limit = 0): array {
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
            'runid = :runid AND id > :after AND engineattemptid IS NOT NULL AND engineattemptid > 0 AND status ' . $insql,
            ['runid' => $runid, 'after' => $after] + $params,
            'id ASC',
            'id',
            0,
            $limit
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
            'lastid'     => $attempts === [] ? $after : (int) array_key_last($attempts),
            'runtimems'  => (int) round((microtime(true) - $started) * 1000),
            'dbreads'    => $DB->perf_get_reads() - $readsbefore,
            'dbwrites'   => $DB->perf_get_writes() - $writesbefore,
        ];
    }

    /** @var string[] Why the last collect() stored nothing: the trace's defects (#138). */
    protected static array $lastdefects = [];

    /** @var array<mixed>|null The completion verdict of the last collection that reached the engine (completion_contract). */
    protected static ?array $lastcompletion = null;

    /** @var string The path collections are made on, for the verdict's provenance (set_source()). */
    protected static string $completionsource = 'collector';

    /**
     * Whether a trace holds what a sitting administered (#138): at least one answered question, and items and
     * responses that describe the same questions.
     *
     * @param mixed[] $trace A built trace.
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
     * @param mixed[] $trace A built trace.
     * @param mixed[]|null $engine What was read from the engine, when it was read.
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
     * @param mixed[] $verdict The completion verdict.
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
        // Whose end it is, as the lab expects it (the sitting's bound attempt and execution) and as the host shows it:
        // correlated like the hygiene's decisions (#176 AK06, #178).
        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid], 'id, engineattemptid, executionid');
        $expected = $sitting ? ['engineattemptid' => (int) ($sitting->engineattemptid ?? 0),
            'executionid' => (int) ($sitting->executionid ?? 0)] : ['engineattemptid' => 0, 'executionid' => 0];
        $observed = ['engineattemptid' => $engine,
            'generation' => isset($verdict['host']['timecreated']) ? (int) $verdict['host']['timecreated'] : null];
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
                'startedat' => isset($verdict['host']['timecreated'])
                    ? gmdate('Y-m-d\TH:i:s\Z', (int) $verdict['host']['timecreated']) : null,
                'expected' => $expected,
                'observed' => $observed,
            ]],
        ]);
    }

    /**
     * The completion verdict of the last collect() that reached the engine, stored or not (completion_contract).
     *
     * @return array<mixed>|null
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
     * @return array<mixed>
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
     * @return array{trace: ?array<mixed>, engine: ?array<mixed>, defects: string[], completion: ?array<mixed>}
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
        $progress = self::read_progress((int) $attempt->engineattemptid);
        // The questions the engine kept as pilots (its per-question record; null: none kept).
        $trace['pilots'] = $engine['pilots'] ?? null;
        $precision = precision::for_attempt(
            (int) $attempt->runid,
            (array) ($trace['items'] ?? []),
            (float) ($trace['finaltheta'] ?? 0.0),
            (array) $trace['scaleabilities'],
            (array) ($trace['responses'] ?? []),
            is_array($progress['playedquestionsbyscale'] ?? null) ? $progress['playedquestionsbyscale'] : null,
            $trace['pilots']
        );
        $trace['information'] = $precision['information'];
        // The global standard error is the engine's of the root scale of this attempt, or missing (#197 AK01): the
        // lab's model value is a control beside it, with its own provenance, never in its place.
        $trace['finalsesource'] = $engine['finalsesource'] ?? se_source::MISSING;
        $trace['finalthetasource'] = (string) ($engine['finalthetasource'] ?? se_source::MISSING);
        // The root and how the engine attempt was found (#197 AK01): the sitting's own root, not the run's newest one.
        $trace['rootscaleid'] = (int) ($engine['rootscaleid'] ?? 0);
        $trace['engineattemptsource'] = (string) ($engine['engineattemptsource'] ?? se_source::MISSING);
        $trace['rootresult'] = $engine['rootresult'] ?? null;
        $trace['thetarow'] = $engine['thetarow'] ?? null;
        $trace['scaleresults'] = (array) ($engine['scaleresults'] ?? []);
        $trace['finalsemodel'] = $precision['global'];
        $trace['finalsemodelsource'] = $precision['source'];
        // What the control could not count, and the same at the parameters the engine was given (#197 AK03).
        $trace['finalsemodelpartial'] = $precision['partial'];
        $trace['finalsemodelcoverage'] = $precision['coverage'];
        $trace['finalsemodelstored'] = $precision['globalstored'];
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
        // The engine's per-scale errors of the same attempt only (#197 AK02); a scale without one is marked missing in
        // scalesesource, and the lab's model value per scale is kept apart (scalestandarderrorsmodel), never filled in.
        $trace['scalestandarderrors'] = array_filter(
            (array) ($engine['scalestandarderrors'] ?? []),
            static fn($value): bool => se_source::usable($value) !== null
        );
        $trace['scalesesource'] = (array) ($engine['scalesesource'] ?? []);
        foreach (array_keys((array) $trace['scaleabilities']) as $scaleid) {
            $trace['scalesesource'][$scaleid] ??= se_source::MISSING;
        }
        $trace['scalestandarderrorsmodel'] = [];
        foreach ($precision['scales'] as $scaleid => $scale) {
            if ($scale['se'] !== null) {
                $trace['scalestandarderrorsmodel'][$scaleid] = $scale['se'];
            }
        }
        // The progress row carries what debug_info does not: which scales were
        // active, dropped or locked, and the item sequence. It survives the
        // attempt today, but only until the activity is deleted, and the engine
        // ships a delete() for it — so the lab keeps its own copy rather than
        // depending on someone else's retention decision.
        $trace['progress'] = $progress;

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
            'answered' => count(array_filter((array) ($trace['responses'] ?? []), static fn($f): bool => $f !== null)),
            'presented' => count((array) ($trace['responses'] ?? [])),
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
     * @return array{defects: string[], completion: ?array<mixed>, answered: ?int, state: ?string, collectable: bool}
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
     * @param mixed[] $set Further fields of the sitting to write with the trace.
     * @return array<mixed>|null The stored trace, or null when the engine data is unavailable or does not satisfy the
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
        self::record_host_end($attemptid, $read['completion']);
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
            // Set with the trace, each bit cleared once its step is done: whatever is cut off between them is resumed
            // by the sweep (resume_cleanup(), order of 01.12.2026 §3.1, R2-P0-2).
            'paramcleanup'    => self::FINALISE_ALL,
            'timemodified'    => time(),
        ] + $set));
        run_revision::bump_attempts($attemptid);

        // The engine's person parameters for this person have done their work:
        // the numbers are in this plugin's tables now. They go, so the next
        // simulated person is estimated from their own answers alone — and so
        // the context never accumulates fifty identical abilities, whose
        // standard deviation is zero and which the engine then divides by.
        if (isset(self::$faults['aftertrace'])) {
            (self::$faults['aftertrace'])($attemptid);
        }
        self::cleanup_params($attemptid);
        if (isset(self::$faults['afterparams'])) {
            (self::$faults['afterparams'])($attemptid);
        }

        // Why it ended, as a code, now that the stop reason is known — and in
        // the run's record of ends in moodledata (#107). The ends a test was
        // designed to reach are results as much as failures are faults.
        $code = self::outcome_code($attemptid, $trace);
        // The record is read for a line already there only when this execution was collected before (a collection
        // again): a first collection's line cannot be there, and the run's whole record is not read for it (#176 AK06).
        $execution = (int) $DB->get_field('local_catquizlab_attempt', 'executionid', ['id' => $attemptid]);
        $again = $execution > 0 && $DB->record_exists('local_catquizlab_attemptlog', ['attemptid' => $attemptid,
            'outcome' => attempt_history::COLLECTED, 'executionid' => $execution]);
        self::finalise_artefact($attemptid, $code, $again || $execution <= 0);
        if (isset(self::$faults['afterartefact'])) {
            (self::$faults['afterartefact'])($attemptid);
        }

        return $trace;
    }

    /**
     * The reason code of a collected sitting's end, from its trace and run (#107, #118), recorded on its collected
     * history row (or kept for it until it is written).
     *
     * @param int $attemptid The sitting.
     * @param mixed[] $trace Its trace.
     * @return string The code.
     */
    protected static function outcome_code(int $attemptid, array $trace): string {
        global $DB;

        $runid = (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $attemptid]);
        $runrecord = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        $rundefinition = $runrecord ? run_registry::definition_for($runrecord) : [];
        $options = $rundefinition === [] ? [] : test_provisioner::options_from_definition($rundefinition);
        $strategy = (string) ($rundefinition['strategy'] ?? '');

        return attempt_history::record_outcome_reason($attemptid, (string) ($trace['stopreason'] ?? ''), [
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
    }

    /**
     * Clear steps of a sitting's finalisation (bits of paramcleanup). Call with the sitting's lock held.
     *
     * @param int $attemptid The sitting.
     * @param int $bits FINALISE_* bits done.
     * @return int The bits still pending.
     */
    protected static function finalised(int $attemptid, int $bits): int {
        global $DB;

        $flag = (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $attemptid]);
        $left = $flag & ~$bits & self::FINALISE_ALL;
        if ($left !== $flag) {
            $DB->set_field('local_catquizlab_attempt', 'paramcleanup', $left, ['id' => $attemptid]);
        }

        return $left;
    }

    /**
     * The run's record of ends for a collected sitting, once (R2-P0-2): written when its bit is pending, then cleared.
     *
     * @param int $attemptid The sitting.
     * @param string $code The reason code.
     * @param bool $check Whether to look for this execution's line in the record first (a collection again, #176 AK06).
     * @return bool Whether it was written now.
     */
    public static function finalise_artefact(int $attemptid, string $code, bool $check = true): bool {
        global $DB;

        $flag = (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $attemptid]);
        if (!($flag & self::FINALISE_ARTEFACT)) {
            return false;
        }
        $result = artefact_store::document_once($attemptid, attempt_history::COLLECTED, $code, $check);
        if ($result === artefact_store::NOT_WRITTEN) {
            // Not documented: the bit stays, the sweep tries again (#176 AK06); said once per change, nothing is lost —
            // the trace and the result are stored already.
            self::cleanup_decision($attemptid, 'artefact:not-written', ['expected' => ['outcome' => attempt_history::COLLECTED,
                'reasoncode' => $code]]);

            return false;
        }
        self::finalised($attemptid, self::FINALISE_ARTEFACT);

        return true;
    }

    /**
     * A collected history row was written for the sitting (attempt_history::record()): its pending bit goes.
     *
     * @param int $attemptid The sitting.
     * @return void
     */
    public static function history_written(int $attemptid): void {
        global $DB;

        if (!$DB->get_manager()->field_exists('local_catquizlab_attempt', 'paramcleanup')) {
            return;
        }
        $flag = (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $attemptid]);
        if ($flag & self::FINALISE_HISTORY) {
            self::finalised($attemptid, self::FINALISE_HISTORY);
        }
    }

    /**
     * The person's engine parameters in the run's contexts go, once the trace is stored; its bit is cleared after.
     *
     * R2-P0-2 (#174 AK02, #178 AK04): the parameters are deleted only when it is shown that nothing else needs them,
     * and only as shown gone is the step done.
     * - Only for a sitting whose trace is stored (collected or validated, with its trace).
     * - Scoped to the person's account and the run's contexts; an account, a run scope or an engine that cannot be
     *   established holds the step (blocked:…, fail-closed) instead of clearing it.
     * - Serialised with every claim: the check and the delete happen under the claim lock (job_claim), taken without
     *   waiting — so no other sitting of the account can be handed out between them; a lock not free now defers.
     * - Not while another sitting of the same account whose run shares a context — or whose run's scope is unknown — is
     *   anything but collected, validated or cancelled: queued, running, held, waiting for its trace or failed, its
     *   host attempt and parameters may still be continued (deferred:account-sitting-open).
     * - Done only when the parameters are counted gone after the delete (blocked:params-remain otherwise).
     * Each decision different from the last is kept in the history (CLEANUP_EVENT) with the identity it expected and
     * what it found; a deferred or blocked sitting goes to the back of the sweep's line.
     *
     * @param int $attemptid The sitting.
     * @return string done, deferred:<why>, blocked:<why> or nothing:<why>.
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
        if (!$sitting || !((int) $sitting->paramcleanup & self::FINALISE_PARAMS)) {
            return 'nothing:not-pending';
        }
        $stored = in_array((int) $sitting->status, [attempt_scheduler::STATUS_COLLECTED,
            attempt_scheduler::STATUS_VALIDATED], true) && (int) $sitting->hastrace === 1;
        if (!$stored) {
            // No trace stored (a reset, a retire): the parameters stay, as they would without the flag, and there is no
            // collection to finish.
            self::finalised($attemptid, self::FINALISE_ALL);
            self::cleanup_decision($attemptid, 'nothing:no-trace', []);

            return 'nothing:no-trace';
        }
        $userid = (int) ($sitting->moodleuserid ?? 0);
        $contexts = array_map('intval', $DB->get_fieldset_select(
            'local_catquizlab_scalemap',
            'DISTINCT contextid',
            'runid = :runid AND contextid > 0',
            ['runid' => (int) $sitting->runid]
        ));
        $expected = ['userid' => $userid, 'runid' => (int) $sitting->runid, 'contexts' => $contexts];
        $hold = static function (string $why, array $found = []) use ($attemptid, $expected, $DB): string {
            // To the back of the line: the next tick takes the others first (resume_cleanup() reads oldest first).
            $DB->set_field('local_catquizlab_attempt', 'timemodified', time(), ['id' => $attemptid]);
            self::cleanup_decision($attemptid, $why, ['expected' => $expected, 'found' => $found]);

            return $why;
        };
        if ($userid <= 0) {
            return $hold('blocked:no-account');
        }
        if ($contexts === []) {
            return $hold('blocked:no-scope');
        }
        if (!environment::engine_available() || !$DB->get_manager()->table_exists('local_catquiz_personparams')) {
            return $hold('blocked:no-engine');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', 0);
        if (!$lock) {
            return $hold('deferred:claim-lock-busy');
        }
        try {
            [$ctxsql, $ctxparams] = $DB->get_in_or_equal($contexts, SQL_PARAMS_NAMED, 'ctx');
            $open = self::open_sittings_of_account($userid, $attemptid, $contexts);
            if ($open !== []) {
                return $hold('deferred:account-sitting-open', ['open' => array_values(array_map(
                    static fn($o) => ['sitting' => (int) $o->id, 'status' => (int) $o->status, 'runid' => (int) $o->runid],
                    $open
                ))]);
            }
            if (isset(self::$faults['beforedelete'])) {
                (self::$faults['beforedelete'])($attemptid);
            }
            $select = 'userid = :userid AND contextid ' . $ctxsql;
            $before = $DB->count_records_select('local_catquiz_personparams', $select, ['userid' => $userid] + $ctxparams);
            user_provisioner::forget_engine_person_params((int) $sitting->runid, $userid);
            $after = $DB->count_records_select('local_catquiz_personparams', $select, ['userid' => $userid] + $ctxparams);
        } finally {
            $lock->release();
        }
        if ($after > 0) {
            return $hold('blocked:params-remain', ['before' => $before, 'after' => $after]);
        }
        self::finalised($attemptid, self::FINALISE_PARAMS);
        self::cleanup_decision($attemptid, 'done', ['expected' => $expected, 'found' => ['before' => $before, 'after' => 0]]);

        return 'done';
    }

    /**
     * The account's other sittings that may still continue from its person parameters in these contexts (#174 AK02):
     * not collected or validated, and not cancelled for good. A cancelled sitting is cancelled for good only when its
     * experiment is being deleted or its run is no longer cancelled-and-resumable; a sitting an operator's stop closed
     * (run cancelled) can be resumed (#165) and continues from the same parameters, so it counts as open. Runs without
     * a mapped context count too (scope unknown).
     *
     * @param int $userid The account.
     * @param int $exclude The sitting asking.
     * @param int[] $contexts The contexts.
     * @return array<mixed> Up to 20 rows: id, status, runid.
     */
    public static function open_sittings_of_account(int $userid, int $exclude, array $contexts): array {
        global $DB;

        if ($contexts === []) {
            return [];
        }
        [$ctxsql, $ctxparams] = $DB->get_in_or_equal($contexts, SQL_PARAMS_NAMED, 'ctx');

        return $DB->get_records_sql(
            "SELECT o.id, o.status, o.runid
               FROM {local_catquizlab_attempt} o
               JOIN {local_catquizlab_person} op ON op.id = o.personid
               JOIN {local_catquizlab_run} r ON r.id = o.runid
          LEFT JOIN {local_catquizlab_experiment} e ON e.id = r.experimentid
              WHERE op.moodleuserid = :userid AND o.id <> :id
                AND o.status NOT IN (:collected, :validated)
                AND NOT (o.status = :cancelled AND (COALESCE(e.timedeleting, 0) > 0 OR r.status <> :runcancelled))
                AND (EXISTS (SELECT 1 FROM {local_catquizlab_scalemap} sm
                              WHERE sm.runid = o.runid AND sm.contextid {$ctxsql})
                     OR NOT EXISTS (SELECT 1 FROM {local_catquizlab_scalemap} sn
                                     WHERE sn.runid = o.runid AND sn.contextid > 0))",
            ['userid' => $userid, 'id' => $exclude, 'collected' => attempt_scheduler::STATUS_COLLECTED,
                'validated' => attempt_scheduler::STATUS_VALIDATED, 'cancelled' => attempt_scheduler::STATUS_CANCELLED,
                'runcancelled' => registry::STATUS_CANCELLED] + $ctxparams,
            0,
            20
        );
    }

    /**
     * Keep a cleanup decision in the sitting's history (R2-P0-2, #176 AK06, #178 AK06) — when it differs from the
     * last one kept, so that a sitting deferred tick after tick leaves one row, not one per tick. No tokens, no secrets:
     * ids, contexts and counts.
     *
     * @param int $attemptid The sitting.
     * @param string $decision done, deferred:…, blocked:… or nothing:….
     * @param mixed[] $facts What it expected and found.
     * @return void
     */
    protected static function cleanup_decision(int $attemptid, string $decision, array $facts): void {
        global $DB;

        $last = $DB->get_records(
            'local_catquizlab_attemptlog',
            ['attemptid' => $attemptid, 'outcome' => self::CLEANUP_EVENT],
            'id DESC',
            'id, reasoncode',
            0,
            1
        );
        $last = reset($last);
        if ($last !== false && (string) $last->reasoncode === $decision) {
            return;
        }
        attempt_history::record($attemptid, self::CLEANUP_EVENT, [
            'reasoncode' => \core_text::substr($decision, 0, 40),
            'detail' => stored_text::to_store('paramcleanup', $decision),
            'extra' => ['cleanup' => ['decision' => $decision] + $facts],
        ]);
    }

    /**
     * Finish collections cut off after the trace was stored (the sweep, order of 01.12.2026 §3.1, R2-P0-2): sittings
     * with a step pending a minute after their last change, oldest first, each with its lock (one held is left for the
     * next tick). The parameters as cleanup_params() decides; the record of ends from the stored trace; the terminal
     * history row when none was written after the sitting's last start — once, never a second outcome.
     *
     * @param int $now The clock.
     * @param int $limit At most this many per call.
     * @return int Sittings whose finalisation is complete now.
     */
    public static function resume_cleanup(int $now, int $limit): int {
        global $DB;

        $ids = array_map('intval', array_keys($DB->get_records_select(
            'local_catquizlab_attempt',
            'paramcleanup > 0 AND timemodified < :before',
            ['before' => $now - 60],
            'timemodified, id',
            'id',
            0,
            $limit
        )));
        $done = 0;
        foreach ($ids as $id) {
            [$had, $left] = sitting_lock::run($id, 0, static fn(): int => self::finish($id));
            $done += $had && $left === 0 ? 1 : 0;
        }

        return $done;
    }

    /**
     * Finish what is pending of one sitting's collection. Call with the sitting's lock held.
     *
     * @param int $attemptid The sitting.
     * @return int The bits still pending.
     */
    protected static function finish(int $attemptid): int {
        global $DB;

        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid], 'id, status, paramcleanup, tracejson, tries,
            engineattemptid');
        if (!$sitting || (int) $sitting->paramcleanup === 0) {
            return 0;
        }
        if ((int) $sitting->paramcleanup & self::FINALISE_PARAMS) {
            self::cleanup_params($attemptid);
        }
        $flag = (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $attemptid]);
        if (!($flag & (self::FINALISE_ARTEFACT | self::FINALISE_HISTORY))) {
            return $flag;
        }
        $trace = json_decode((string) $sitting->tracejson, true);
        $stored = is_array($trace) && in_array((int) $sitting->status, [attempt_scheduler::STATUS_COLLECTED,
            attempt_scheduler::STATUS_VALIDATED], true);
        if (!$stored) {
            // Reset or retired since: no collection to finish.
            return self::finalised($attemptid, self::FINALISE_ARTEFACT | self::FINALISE_HISTORY);
        }
        $code = self::outcome_code($attemptid, $trace);
        if ($flag & self::FINALISE_ARTEFACT) {
            self::finalise_artefact($attemptid, $code);
        }
        if ($flag & self::FINALISE_HISTORY) {
            // The terminal row after the sitting's last start, written by whoever collected it — or, when that process
            // was cut off before it, now, once.
            $laststart = (int) $DB->get_field_sql(
                'SELECT MAX(id) FROM {local_catquizlab_attemptlog} WHERE attemptid = :id AND outcome = :started',
                ['id' => $attemptid, 'started' => attempt_history::STARTED]
            );
            $written = $DB->record_exists_select(
                'local_catquizlab_attemptlog',
                'attemptid = :id AND outcome = :collected AND id > :laststart',
                ['id' => $attemptid, 'collected' => attempt_history::COLLECTED, 'laststart' => $laststart]
            );
            if (!$written) {
                attempt_history::record($attemptid, attempt_history::COLLECTED, [
                    'tryno' => (int) $sitting->tries,
                    'engineattemptid' => (int) $sitting->engineattemptid ?: null,
                    'reasoncode' => $code,
                    'detail' => get_string('history:collectedbysweep', 'local_catquizlab'),
                    'extra' => ['finalisation' => ['source' => 'sweep', 'pending' => $flag]],
                ]);
            }
            self::finalised($attemptid, self::FINALISE_HISTORY);
        }

        return (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $attemptid]);
    }

    /**
     * Assemble a compact trace from the engine's final estimate and responses.
     *
     * @param float $finaltheta The engine's final ability estimate.
     * @param float|null $finalse The final standard error, if known.
     * @param mixed[] $responses Map of question id to response fraction (0..1), in item order.
     * @param string $stopreason The engine's stop criterion, if any.
     * @return array<mixed> The trace (finaltheta, finalse, items, responses, nitems, stopreason).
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
     * @return array<mixed>|null The engine data, or null when the attempt is not found.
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
        // The CAT attempt of this host attempt, one and only one (#197 AK01, re-audit 2026121700): the host's attempt id
        // and component, the same user and the same activity. Several rows are no choice to make (ambiguous), none is
        // missing; either way the engine's results of this sitting are not taken from anywhere else.
        $candidates = $DB->get_records_select(
            'local_catquiz_attempts',
            "attemptid = :attemptid AND component IN ('adaptivequiz', 'mod_adaptivequiz')",
            ['attemptid' => $engineattemptid]
        );
        $catquiz = false;
        $owned = array_filter($candidates, static fn(\stdClass $c): bool => (int) $c->userid === (int) ($aq->userid ?? -1)
            && (!isset($c->instanceid) || !isset($aq->instance) || (int) $c->instanceid === (int) $aq->instance));
        $engineattemptsource = $owned === [] ? se_source::MISSING
            : (count($owned) > 1 ? se_source::AMBIGUOUS : 'unique');
        if (count($owned) === 1) {
            $catquiz = reset($owned);
        }
        // The engine's final results of this very attempt, one tuple per scale (θ, SE, N, validity, provenance).
        $results = self::read_engine_results($catquiz);
        $root = $catquiz ? ($results[(int) $catquiz->scaleid] ?? null) : null;
        $rootse = self::final_standarderror($catquiz, $results);
        $scaleerrors = self::read_scale_standarderrors($catquiz, $results);
        // The θ is the attempt row's, at its full precision: the engine stores the root's result row rounded to two
        // decimals (attempt_result_validator: "the precision they have always had"). The row of the SE is its check: one
        // measurement when the two agree within that rounding, a conflict when they do not, the attempt alone without it.
        $finaltheta = $catquiz ? (float) $catquiz->personability_after_attempt : 0.0;
        $thetasource = $catquiz ? 'engine-attempt' : se_source::MISSING;
        if ($catquiz && $root !== null && $root['status'] === se_source::ENGINE_SCALE && $root['theta'] !== null) {
            $thetasource = abs((float) $root['theta'] - $finaltheta) <= 0.005 + 1e-9 ? se_source::ENGINE_ROOT : se_source::CONFLICT;
        }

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
            'finalse'    => $rootse['se'],
            'finalsesource' => $rootse['status'],
            'finalthetasource' => $thetasource,
            // The measurement of the root as one tuple (#197 AK01): θ, SE, N, validity and the engine's status codes.
            'rootscaleid' => $catquiz ? (int) $catquiz->scaleid : 0,
            'engineattemptsource' => $engineattemptsource,
            'rootresult' => $root,
            'thetarow' => $catquiz ? (float) $catquiz->personability_after_attempt : null,
            'pilots' => self::read_engine_pilots($catquiz),
            'scaleresults' => $results,
            'responses'  => self::read_responses((int) $aq->uniqueid),
            'stopreason' => (string) ($aq->attemptstopcriteria ?? ''),
            // The engine's own end code beside its text (#118): the text is in
            // the language of the moment, the number is not.
            'enginestatus' => ($catquiz && $catquiz->status !== null) ? (int) $catquiz->status : null,
            // The host's code of the end (mod_adaptivequiz #20, 2026100905 on); null before.
            'hoststopcode' => isset($aq->stopcode) && $aq->stopcode !== '' ? (string) $aq->stopcode : null,
            'debug'      => self::parse_debug_info(
                $catquiz ? (string) ($catquiz->debug_info ?? '') : '',
                $catquiz ? (int) ($catquiz->contextid ?? 0) : 0
            ),
            'scalestandarderrors' => $scaleerrors['errors'],
            'scalesesource' => $scaleerrors['sources'],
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
     * @return array<mixed> The progress; empty when the engine has none.
     */
    public static function progress_of(int $engineattemptid): array {
        return self::read_progress($engineattemptid);
    }

    /**
     * The ability path from an engine progress' ability trace, as the collector derives it (progress_provenance).
     *
     * @param mixed[] $abilitytrace Scale id => list of {step, ability}.
     * @return array<array<mixed>>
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
     * @return array<mixed> The decoded snapshot, or an empty array when it is gone.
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
     * @param mixed[] $trace The trace being assembled.
     * @param mixed[] $debug The parsed debug_info.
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
     * @param mixed[] $abilitytrace Scale id => list of {step, ability}.
     * @return array<array<mixed>>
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
     * @return array<array<mixed>> One entry per question: questionid, scaleid, ability.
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
     * The questions the engine recorded as pilots in this attempt: its per-question record (graphicalsummary_data, one
     * entry per played question with a pilot flag). The played lists of the progress keep pilots; the engine's
     * standard error leaves them out (17.12.2026, experiment 160). Null where the engine kept no such record.
     *
     * @param \stdClass|false $catquiz The engine attempt row.
     * @return int[]|null Question ids, sorted; null: no record.
     */
    public static function read_engine_pilots($catquiz): ?array {
        if (!$catquiz || empty($catquiz->json)) {
            return null;
        }
        $decoded = json_decode((string) $catquiz->json, true);
        $record = is_array($decoded) ? ($decoded['graphicalsummary_data'] ?? null) : null;
        if (!is_array($record)) {
            return null;
        }
        $pilots = [];
        foreach ($record as $entry) {
            if (!is_array($entry) || !isset($entry['id']) || !array_key_exists('pilot', $entry)) {
                return null;
            }
            if (!empty($entry['pilot'])) {
                $pilots[] = (int) $entry['id'];
            }
        }
        sort($pilots);

        return $pilots;
    }

    /**
     * The engine's per-scale standard errors of this very CAT attempt (#197 AK02).
     *
     * local_catquiz_personparams carries one row per scale with the ability and its standard error, keyed by the
     * engine's internal CAT attempt id (attempt_finalizer). Until build 2026121700 the lab asked with the host's
     * attempt id — another id space, which can name another attempt — and, finding nothing, took every row of the
     * user and context: neither bound to this attempt. Now: the internal id and the attempt's user; nothing else. A
     * scale without a usable value is reported missing, not filled. Older engine builds shipped the table without the
     * standarderror column: no data, not a fatal.
     *
     * @param \stdClass|false $catquiz The engine attempt row.
     * @param mixed[]|null $results read_engine_results() of it, where read already.
     * @return array{errors: array<int, float>, sources: array<int, string>} By engine scale id.
     */
    protected static function read_scale_standarderrors($catquiz, ?array $results = null): array {
        $out = ['errors' => [], 'sources' => []];
        if (!$catquiz || empty($catquiz->id)) {
            return $out;
        }
        foreach ($results ?? self::read_engine_results($catquiz) as $scaleid => $result) {
            $status = is_array($result) && is_string($result['status'] ?? null) ? $result['status'] : se_source::MISSING;
            $out['sources'][(int) $scaleid] = $status;
            if ($status === se_source::ENGINE_SCALE && is_numeric($result['se'] ?? null)) {
                $out['errors'][(int) $scaleid] = (float) $result['se'];
            }
        }

        return $out;
    }

    /**
     * Parse an ability line of the form "Scale name: 0.42, Other scale: -1.3".
     *
     * @param string $line The rendered line, possibly wrapped in quotes.
     * @param mixed[] $scalenames Scale name => engine scale id.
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
     * @return array{steps: int, scaleabilities: array<int, float>, questionsperscale: array<mixed>}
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
                'step'      => (int) $index + 1,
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
     * @param mixed[] $scalenames Scale name => engine scale id, for rendered lines.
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
     * The engine's standard error of the test's root scale, of this very CAT attempt (#197 AK01).
     *
     * The person parameters are asked for by the internal CAT attempt id, the attempt's root scale, its user and its
     * context: the engine writes one row per scale of an attempt with one time stamp, so the newest row of an attempt
     * (what was read until build 2026121700) is as often a subscale's. No matching row, or more than one with
     * differing values, is no value: missing or ambiguous, never a value taken from another scale.
     *
     * @param \stdClass|false $catquiz The local_catquiz_attempts row, if any.
     * @param mixed[]|null $results read_engine_results() of it, where read already.
     * @return array{se: ?float, status: string}
     */
    protected static function final_standarderror($catquiz, ?array $results = null): array {
        $missing = ['se' => null, 'status' => se_source::MISSING];
        if (!$catquiz || empty($catquiz->id) || empty($catquiz->scaleid)) {
            return $missing;
        }
        $results ??= self::read_engine_results($catquiz);
        $root = $results[(int) $catquiz->scaleid] ?? null;
        if ($root === null) {
            return $missing;
        }
        if ($root['status'] === se_source::AMBIGUOUS) {
            return ['se' => null, 'status' => se_source::AMBIGUOUS];
        }

        return $root['se'] === null ? $missing : ['se' => $root['se'], 'status' => se_source::ENGINE_ROOT];
    }

    /**
     * The engine's final results of one CAT attempt, one tuple per scale (#197 AK01/AK02, re-audit 2026121700).
     *
     * local_catquiz_personparams holds, per attempt and scale, the provisional estimates while it runs
     * (validationstatus "provisional", no SE) and the final result at the end (attempt_finalizer: resultsource
     * "current", θ, SE, N, isvalid, validationstatus). Only final rows of this attempt (its internal id), its user and
     * its context count; several differing final rows of one scale are ambiguous, a scale without a usable SE is
     * missing — never filled from another attempt, user, context or the provisional rows. An older engine without the
     * columns: no result (not a fatal, not a guess).
     *
     * @param \stdClass|false $catquiz The engine attempt row.
     * @return array<int, array{theta: ?float, se: ?float, n: ?int, valid: ?bool, validation: string, status: string}>
     *     By engine scale id; status engine-scale, missing or ambiguous.
     */
    protected static function read_engine_results($catquiz): array {
        global $DB;

        if (!$catquiz || empty($catquiz->id)) {
            return [];
        }
        $columns = $DB->get_columns('local_catquiz_personparams');
        if (!isset($columns['standarderror']) || !isset($columns['attemptid'])) {
            return [];
        }
        $where = 'attemptid = :attemptid AND userid = :userid';
        $params = ['attemptid' => (int) $catquiz->id, 'userid' => (int) $catquiz->userid];
        if (!empty($catquiz->contextid)) {
            $where .= ' AND contextid = :contextid';
            $params['contextid'] = (int) $catquiz->contextid;
        }
        $fields = ['id', 'catscaleid', 'ability', 'standarderror'];
        foreach (['n', 'isvalid', 'resultsource', 'validationstatus'] as $column) {
            if (isset($columns[$column])) {
                $fields[] = $column;
            }
        }
        $byscale = [];
        foreach ($DB->get_records_select('local_catquiz_personparams', $where, $params, 'id', implode(', ', $fields)) as $row) {
            $validation = (string) ($row->validationstatus ?? '');
            if (
                $validation === 'provisional' || (isset($row->resultsource)
                    && $row->resultsource !== '' && $row->resultsource !== 'current')
            ) {
                continue;
            }
            $byscale[(int) $row->catscaleid][] = [
                'theta' => is_numeric($row->ability) ? round((float) $row->ability, 6) : null,
                'se' => se_source::usable($row->standarderror),
                'n' => isset($row->n) && is_numeric($row->n) ? (int) $row->n : null,
                'valid' => isset($row->isvalid) ? (bool) $row->isvalid : null,
                'validation' => $validation,
            ];
        }
        $out = [];
        foreach ($byscale as $scaleid => $rows) {
            $distinct = array_unique(array_map(static fn(array $r): string => serialize($r), $rows));
            if (count($distinct) > 1) {
                $out[$scaleid] = ['theta' => null, 'se' => null, 'n' => null, 'valid' => null, 'validation' => '',
                    'status' => se_source::AMBIGUOUS];
                continue;
            }
            $out[$scaleid] = $rows[0] + ['status' => $rows[0]['se'] === null ? se_source::MISSING : se_source::ENGINE_SCALE];
        }
        ksort($out);

        return $out;
    }

    /**
     * Read the per-item responses of a question usage, in slot order.
     *
     * @param int $questionusageid The question usage (adaptivequiz_attempt.uniqueid).
     * @return array<mixed> Map of question id to response fraction.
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
