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
 * Run orchestrator: set up a full run end to end.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Chains the building blocks to set up a run end to end (E7).
 *
 * {@see self::plan_stages()} names the ordered pipeline (pure). {@see self::setup()}
 * runs it for a run: materialise the scale tree, then the questions and items, then
 * create and bind the CAT test, then the persons/users/course/enrolment, then queue
 * the attempts — advancing the run's status to scheduled. Every stage delegates to a
 * building block that guards the engine, so without the engine setup reports each
 * stage as skipped rather than failing (a unit test needs no engine). The actual
 * playing, collection and aggregation happen asynchronously via the worker and tasks.
 */
class run_orchestrator {
    /** @var string A mandatory stage returned nothing. */
    public const REASON_NO_RESULT = 'stage-returned-no-result';

    /** @var string The run has no root scale to build a test on. */
    public const REASON_NO_ROOT_SCALE = 'no-root-scale';

    /** @var string The adaptivequiz activity could not be created. */
    public const REASON_NO_TEST = 'test-not-created';

    /** @var string The engine holds different settings than the run defines. */
    public const REASON_ENGINE_MISMATCH = 'engine-settings-differ';

    /** @var string The effective configuration differs from the manifest. */
    public const REASON_MANIFEST_DRIFT = 'manifest-configuration-drift';

    /** @var string The realised pool is smaller than the test's own minimum. */
    public const REASON_POOL_TOO_SMALL = 'pool-smaller-than-minimum-questions';

    /** @var string Materialise the engine scale tree and context. */
    public const STAGE_SCALES = 'scales';

    /** @var string Materialise questions and register items. */
    public const STAGE_MATERIALISE = 'materialise';

    /** @var string Create and bind the adaptivequiz CAT test. */
    public const STAGE_TEST = 'test';

    /** @var string Generate persons and provision users, course and enrolment. */
    public const STAGE_PEOPLE = 'people';

    /** @var string Another process is setting this run up: nothing was done (#116). */
    public const REASON_SETUP_IN_PROGRESS = 'setup_in_progress';

    /** @var string Another process has set this run up already: nothing was done (#116). */
    public const REASON_ALREADY_SET_UP = 'already_set_up';

    /** @var string The task belongs to an earlier start of the run (P03): nothing was done. */
    public const REASON_STALE_SETUP = 'stale_setup';

    /** @var string The run was stopped while, or before, it was being set up: nothing more is built for it. */
    public const REASON_STOPPED = experiment_stop::REASON;

    /** @var string Queue the simulated attempts. */
    /**
     * Stage: can this configuration actually select a first question?
     *
     * Between the test and the attempt queue on purpose. Checked afterwards, a
     * run that cannot start has already had its queue built — and a failed run
     * with 150 claimable attempts is worse than no check at all, because the
     * workers then play them.
     *
     * @var string
     */
    public const STAGE_READINESS = 'readiness';

    /**
     * Stage: can the simulated person actually reach the test.
     *
     * After the test exists and before the queue is built, because a run whose
     * people cannot open the activity should not have attempts made for them.
     *
     * @var string
     */
    public const STAGE_ACCESS = 'access';

    /** @var string Stage: create the queue of attempts to be played. */
    public const STAGE_ATTEMPTS = 'attempts';

    /** @var string Resolving the shared course and the experiment's section. */
    public const STAGE_CONTAINER = 'container';

    /**
     * The ordered setup pipeline.
     *
     * @return string[]
     */
    public static function plan_stages(): array {
        // The container comes before the test, because an adaptivequiz needs a
        // course and a section to be created in. The old order put the test
        // stage first, where the run had no course yet, so test_provisioner
        // returned null every time and the run was still reported as ok.
        return [
            self::STAGE_SCALES,
            self::STAGE_MATERIALISE,
            self::STAGE_CONTAINER,
            self::STAGE_PEOPLE,
            self::STAGE_TEST,
            self::STAGE_READINESS,
            self::STAGE_ACCESS,
            self::STAGE_ATTEMPTS,
        ];
    }

    /**
     * Set up a run end to end.
     *
     * @param int $runid The run to set up.
     * @param mixed[] $options 'questioncategoryid' for materialisation, 'template'. Polytomy follows the model.
     * @param string|null $generation The setup generation of the task that asks (P03); null when not asked by a task.
     * @return array{ok: bool, reason?: string, stages: array<string, mixed>, concurrent?: bool, transient?: bool,
     *     published?: bool, failedstage?: string|null, retry?: int, retryin?: float|int, held?: bool, waits?: bool,
     *     partial?: bool}
     */
    public static function setup(int $runid, array $options = [], ?string $generation = null): array {
        global $DB;

        // One setup of a run at a time (#116). Two did run at once — the
        // queued task from cron and "provision now" from a page — and each
        // people stage stored every twin, so a run of fifty had a hundred people
        // and a hundred sittings. Whoever does not get the lock does nothing: it
        // neither fails the run nor sets it up a second time.
        $factory = \core\lock\lock_config::get_lock_factory('local_catquizlab_setup');
        $lock = $factory->get_lock('run_' . $runid, 0);
        if (!$lock) {
            run_log::record($runid, run_log::SETUP_SKIPPED, [
                'why' => get_string('reasontext:setup_in_progress', 'local_catquizlab'),
            ]);
            return ['ok' => false, 'reason' => self::REASON_SETUP_IN_PROGRESS, 'stages' => [], 'concurrent' => true];
        }
        try {
            // Asked again under the lock: the other one may just have finished it.
            $status = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
            $done = [registry::STATUS_READY, registry::STATUS_RUNNING, registry::STATUS_AGGREGATING, registry::STATUS_FINISHED];
            if ($status === registry::STATUS_CANCELLED || in_array($status, $done, true)) {
                // It waits for no share any more (#218).
                work_budget::forget(work_budget::SETUP, 'run:' . $runid);
            }
            if ($status === registry::STATUS_CANCELLED) {
                // Stopped before its setup came round (0.7.49): building it now would undo the stop.
                run_log::record($runid, run_log::SETUP_SKIPPED, [
                    'why' => get_string('reasontext:stopped_by_operator', 'local_catquizlab'), 'status' => $status,
                ]);
                return ['ok' => false, 'reason' => self::REASON_STOPPED, 'stages' => [], 'concurrent' => true];
            }
            if (in_array($status, $done, true)) {
                run_log::record($runid, run_log::SETUP_SKIPPED, [
                    'why' => get_string('reasontext:already_set_up', 'local_catquizlab'), 'status' => $status,
                ]);
                return ['ok' => true, 'reason' => self::REASON_ALREADY_SET_UP, 'stages' => [], 'concurrent' => true];
            }
            if ($generation !== null) {
                // A setup task sets up only the start that queued it (P03), checked under the setup lock: the run
                // must still be SCHEDULED and carry the task's generation. A task of an earlier start — a reset, a
                // stop and a new start in between — or a second copy of a task queued before 0.7.98 for a run that
                // has a generation now does nothing; the current start's own task sets the run up.
                $current = run_lifecycle::setup_generation($runid);
                if ($status !== registry::STATUS_SCHEDULED || $generation !== $current) {
                    run_log::record($runid, run_log::SETUP_SKIPPED, [
                        'why' => get_string('reasontext:stale_setup', 'local_catquizlab'), 'status' => $status,
                        'generation' => $generation, 'current' => $current,
                    ]);
                    return ['ok' => false, 'reason' => self::REASON_STALE_SETUP, 'stages' => [], 'concurrent' => true];
                }
            }

            // A share of the site's capacity (#218), by whichever way the setup was asked for: its task, a page, a script.
            $share = self::share($runid, $generation === null);
            if (!$share['ok']) {
                run_log::record($runid, run_log::SETUP_SKIPPED, ['why' => work_budget::REASON . ': ' . $share['reason'],
                    'retryin' => $share['retryin'], 'waitingsince' => $share['since']]);

                return ['ok' => false, 'reason' => work_budget::REASON, 'stages' => [], 'concurrent' => true, 'waits' => true,
                    'retryin' => $share['retryin']];
            }
            try {
                // Asked for by a task or a page, it is done packet by packet (#219); a script does it in one go.
                $result = self::setup_locked($runid, $options, $generation);
            } finally {
                work_budget::give(work_budget::SETUP, 'run:' . $runid);
            }
            if ($generation !== null && empty($result['transient']) && empty($result['concurrent'])) {
                // The outcome is published under the setup lock (P03), by the generation that did the work: a reset
                // waits for this lock and cannot run between the setup's last stage and its READY or FAILED.
                run_lifecycle::provisioned($runid, !empty($result['ok']), (string) ($result['reason'] ?? ''));
                $result['published'] = true;
            }

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Take the setup's share of the site's capacity.
     *
     * A script on the command line has no task that asks again, so it waits here.
     *
     * @param int $runid The run.
     * @param bool $notask Whether nothing else asks again.
     * @return array{ok: bool, reason: string, retryin: int, since: int}
     */
    protected static function share(int $runid, bool $notask): array {
        $until = time() + ($notask && CLI_SCRIPT && !(defined('PHPUNIT_TEST') && PHPUNIT_TEST) ? 1800 : 0);
        while (true) {
            $share = work_budget::take(work_budget::SETUP, 'run:' . $runid, $runid);
            if ($share['ok'] || time() >= $until) {
                return $share;
            }
            sleep(max(1, min(5, $share['retryin'])));
        }
    }

    /**
     * End a setup whose run was stopped while it ran.
     *
     * Reported as concurrent: the stop decided this run's state, and the task that ran the setup must not decide
     * it again. Sittings the last stage planned before it noticed are closed.
     *
     * @param int $runid The run.
     * @param mixed[] $stages The stages done so far.
     * @return array{ok: bool, reason: string, stages: array<mixed>, concurrent: bool}
     */
    protected static function stopped_during_setup(int $runid, array $stages): array {
        experiment_stop::close_sittings([$runid]);
        run_log::record($runid, run_log::SETUP_SKIPPED, [
            'why' => get_string('reasontext:stopped_by_operator', 'local_catquizlab'),
            'stages' => array_keys($stages),
        ]);

        return ['ok' => false, 'reason' => self::REASON_STOPPED, 'stages' => $stages, 'concurrent' => true];
    }

    /**
     * Set up a run end to end, holding its setup lock.
     *
     * @param int $runid The run to set up.
     * @param mixed[] $options 'questioncategoryid' for materialisation, 'template'. Polytomy follows the model.
     * @param string|null $generation The setup's generation: it is done in packets, and the stages confirmed for this
     *     generation are not done again; null for all in one go.
     * @return array{ok: bool, reason?: string, stages: array<string, mixed>, concurrent?: bool, transient?: bool,
     *     published?: bool, failedstage?: string|null, retry?: int, retryin?: float|int, held?: bool, partial?: bool}
     */
    protected static function setup_locked(int $runid, array $options = [], ?string $generation = null): array {
        global $DB;

        if (!environment::engine_available()) {
            return ['ok' => false, 'reason' => 'engine-unavailable', 'stages' => []];
        }

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], '*', MUST_EXIST);
        $definition = self::definition_for($run);

        $drift = self::manifest_drift($run, $definition);
        if ($drift !== []) {
            run_lifecycle::set_status($runid, registry::STATUS_FAILED, 'setup_failed');

            return [
                'ok'          => false,
                'reason'      => self::REASON_MANIFEST_DRIFT . ' (' . implode('; ', $drift) . ')',
                'failedstage' => null,
                'stages'      => [],
            ];
        }
        $seed = (int) $run->seed;
        $context = [
            'runid'      => $runid,
            'run'        => $run,
            'definition' => $definition,
            'seed'       => $seed,
            'seeds'      => self::seeds_for($run, $definition),
            'options'    => $options,
            'packeted'   => $generation !== null,
        ];
        $confirmed = $generation !== null ? self::confirmed_stages($runid, $generation) : [];
        $begun = microtime(true);

        // Stages stop at the first failure. Carrying on would build a test in a
        // section that does not exist, or enrol users into a course that was
        // never resolved, and bury the real cause under the consequences.
        $stages = [];
        $failedstage = null;
        $within = $DB->is_transaction_started();
        foreach (self::plan_stages() as $stage) {
            // Stopped while being set up (0.7.49): the next stage is not built, and the run keeps the status the stop
            // gave it — "failed" would call a decision a defect.
            if (experiment_stop::is_stopped($runid)) {
                return self::stopped_during_setup($runid, $stages);
            }
            // The global control (#194): paused or stopped, the setup ends at this stage boundary — the stages done are
            // kept, the run stays scheduled with its generation (its intent), and a resume hands it its setup task
            // again (experiment_continue::ensure_setup_task()). Reported as concurrent: nothing failed.
            $hold = global_control::admits_now();
            if ($hold !== '') {
                run_log::record($runid, run_log::SETUP_SKIPPED, ['why' => $hold, 'stages' => array_keys($stages)]);

                return ['ok' => false, 'reason' => $hold, 'stages' => $stages, 'concurrent' => true, 'held' => true];
            }
            if (in_array($stage, $confirmed, true)) {
                continue;
            }
            if ($generation !== null && $stages !== [] && microtime(true) - $begun > self::PACKET_SECONDS) {
                // Enough for one packet (#219): the next stage is the next packet's.
                return ['ok' => false, 'reason' => self::REASON_PARTIAL, 'stages' => $stages, 'concurrent' => true,
                    'partial' => true];
            }
            try {
                $stages[$stage] = self::run_stage($stage, $context);
            } catch (\moodle_exception $e) {
                if (!course_structure::is_only_locked($e)) {
                    throw $e;
                }
                // The course's structure could not be built just now (#217). Nothing of this stage is left, and the setup
                // comes back for it: no run is failed for a lock that nobody held.
                if (!$within && $DB->is_transaction_started()) {
                    $DB->force_transaction_rollback();
                }
                $stages[$stage] = ['failed' => true, 'ok' => false, 'reason' => course_structure::REASON];
            }
            if (is_array($stages[$stage]) && !empty($stages[$stage]['partial'])) {
                return ['ok' => false, 'reason' => self::REASON_PARTIAL, 'stages' => $stages, 'concurrent' => true,
                    'partial' => true];
            }

            if (self::stage_failed($stage, $stages[$stage])) {
                $failedstage = $stage;
                break;
            }

            // The pool exists now, so the one thing that can still doom the run
            // arithmetically is knowable: a minimum the pool cannot serve.
            if ($stage === self::STAGE_MATERIALISE && is_array($stages[$stage])) {
                $infeasible = self::budget_feasible(
                    $definition,
                    (int) ($stages[$stage]['enginevisible'] ?? 0)
                );
                if ($infeasible !== null) {
                    $stages[$stage]['failed'] = true;
                    $stages[$stage]['reason'] = $infeasible;
                    $failedstage = $stage;
                    break;
                }
            }
            if ($generation !== null && in_array($stage, self::CONFIRMED_STAGES, true)) {
                self::confirm_stage($runid, $generation, $stage);
            }
        }

        if (experiment_stop::is_stopped($runid)) {
            return self::stopped_during_setup($runid, $stages);
        }

        if ($failedstage !== null) {
            $reason = self::stage_reason($failedstage, $stages[$failedstage]);
            // The engine could not say which items it sees (#186 AK03/AK04): transient, retried a bounded number of
            // times by the setup task itself, the run staying scheduled meanwhile; the pool written so far is checked
            // again, not built again (materialiser::existing_pool()). Then, or for anything else, the setup failed.
            // Transient only when the engine said so (re-audit 03.12.2026 §3.5, #186 AK03): every scale it could not
            // answer for failed with a transient code (pool changed while read, lock busy). A refusal (no such scale, a
            // deterministic error) blocks at once — retrying it would only repeat it, a retry storm with one outcome.
            $transient = ($failedstage === self::STAGE_MATERIALISE && is_array($stages[$failedstage])
                && (string) ($stages[$failedstage]['reason'] ?? '') === cat_item_provisioner::REASON_VISIBILITY_UNAVAILABLE
                && self::only_transient((array) ($stages[$failedstage]['diagnostics'] ?? [])))
                // The section's lock held by another run's setup (#186): retried within the same bound, nothing created.
                || (is_array($stages[$failedstage])
                    && in_array(
                        (string) ($stages[$failedstage]['reason'] ?? ''),
                        [experiment_container::REASON_BUSY, course_structure::REASON],
                        true
                    ));
            if ($transient) {
                $busy = (string) ($stages[$failedstage]['reason'] ?? '') === experiment_container::REASON_BUSY;
                // A course that is in use is no failure (#217, #218): many runs set up in one course take turns there.
                $most = $busy ? self::BUSY_SETUP_RETRIES : self::TRANSIENT_SETUP_RETRIES;
                $tries = self::count_setup_retry($runid, $busy ? 'setupbusy' : 'setupretries');
                if ($tries <= $most) {
                    run_log::record($runid, run_log::STAGE_FAILED, ['reason' => $reason, 'transient' => true,
                        'retry' => $tries, 'of' => $most], $failedstage);
                    $delay = self::TRANSIENT_SETUP_DELAY * (2 ** ($tries - 1));
                    if ($busy) {
                        $delay = random_int(20, 20 + 20 * min(5, $tries));
                    }

                    return [
                        'ok'          => false,
                        'reason'      => $reason,
                        'failedstage' => $failedstage,
                        'stages'      => $stages,
                        'transient'   => true,
                        'retry'       => $tries,
                        'retryin'     => $delay,
                    ];
                }
            }
            run_lifecycle::set_status($runid, registry::STATUS_FAILED, 'setup_failed');

            return [
                'ok'          => false,
                'reason'      => $reason,
                'failedstage' => $failedstage,
                'stages'      => $stages,
            ];
        }

        run_lifecycle::set_status($runid, registry::STATUS_SCHEDULED, 'setup_complete');

        \local_catquizlab\event\run_scheduled::create([
            'objectid' => $runid,
            'context'  => \context_system::instance(),
        ])->trigger();

        return ['ok' => true, 'stages' => $stages];
    }

    /** @var string A packet of the setup is done; the next one follows (#219): nothing failed. */
    public const REASON_PARTIAL = 'setup_partial';

    /** @var int Seconds after which a setup's task leaves the next stage to the next packet. */
    public const PACKET_SECONDS = 90;

    /** @var int People given an account and enrolled per packet. */
    public const PACKET_PEOPLE = 200;

    /** @var string The people of the run are stored, their accounts may not be there yet. */
    protected const STEP_PERSONS = 'persons';

    /** @var string[] The stages not done again in a later packet: what follows is cheap to check and is checked. */
    protected const CONFIRMED_STAGES = [self::STAGE_SCALES, self::STAGE_MATERIALISE, self::STAGE_CONTAINER, self::STAGE_PEOPLE];

    /** @var int|null Tests: people per packet. */
    public static ?int $people = null;

    /**
     * The stages confirmed for a setup's generation.
     *
     * @param int $runid The run.
     * @param string $generation The generation.
     * @return string[]
     */
    protected static function confirmed_stages(int $runid, string $generation): array {
        global $DB;

        $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]), true) ?: [];
        $done = (array) ($manifest['lifecycle']['setupdone'] ?? []);

        return ($done['generation'] ?? null) === $generation ? array_map('strval', (array) ($done['stages'] ?? [])) : [];
    }

    /**
     * Confirm a stage for a setup's generation, when what it wrote is committed.
     *
     * @param int $runid The run.
     * @param string $generation The generation.
     * @param string $stage The stage.
     * @return void
     */
    protected static function confirm_stage(int $runid, string $generation, string $stage): void {
        global $DB;

        $stages = self::confirmed_stages($runid, $generation);
        $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]), true) ?: [];
        $manifest['lifecycle']['setupdone'] = ['generation' => $generation,
            'stages' => array_values(array_unique(array_merge($stages, [$stage])))];
        $DB->set_field('local_catquizlab_run', 'manifestjson', json_encode($manifest, JSON_UNESCAPED_SLASHES), ['id' => $runid]);
    }

    /**
     * Whether the engine's unanswered scales of a materialisation all failed transiently (#186 AK03).
     *
     * @param mixed[][] $diagnostics The stage's diagnostics (materialiser).
     * @return bool False when any scale was refused for good, or nothing says why.
     */
    public static function only_transient(array $diagnostics): bool {
        $unanswered = array_filter($diagnostics, static fn(array $d): bool => empty($d['ok']));
        if ($unanswered === []) {
            return false;
        }
        foreach ($unanswered as $d) {
            if (empty($d['transient'])) {
                return false;
            }
        }

        return true;
    }

    /** @var int Setups retried by themselves after a transient engine answer (#186 AK03): bounded, then failed. */
    public const TRANSIENT_SETUP_RETRIES = 3;

    /** @var int Setups asked again because their course was in use: over an hour of it, then something else is wrong. */
    public const BUSY_SETUP_RETRIES = 60;

    /** @var int Seconds before the first such retry; doubled for each further one. */
    public const TRANSIENT_SETUP_DELAY = 60;

    /**
     * Count one more transient retry of a run's setup, in its manifest; a reset clears it with the lifecycle.
     *
     * @param int $runid The run.
     * @param string $what setupretries, or setupbusy for a course in use.
     * @return int The retry this is (1 for the first).
     */
    protected static function count_setup_retry(int $runid, string $what = 'setupretries'): int {
        global $DB;

        $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]), true) ?: [];
        $tries = (int) ($manifest['lifecycle'][$what] ?? 0) + 1;
        $manifest['lifecycle'][$what] = $tries;
        $DB->set_field('local_catquizlab_run', 'manifestjson', json_encode($manifest, JSON_UNESCAPED_SLASHES), ['id' => $runid]);

        return $tries;
    }

    /**
     * Resolve the shared course and the experiment's section.
     *
     * @param mixed[] $context The run context.
     * @return array<mixed> The container outcome.
     */
    protected static function stage_container(array $context): array {
        global $DB;

        $experimentid = (int) ($context['run']->experimentid ?? 0);
        $outcome = experiment_container::provision($experimentid);

        if (!empty($outcome['ok'])) {
            // Every run of an experiment shares its course, which is what makes
            // one section per experiment possible in the first place.
            $DB->set_field(
                'local_catquizlab_run',
                'courseid',
                (int) $outcome['courseid'],
                ['id' => (int) $context['runid']]
            );
        }

        return $outcome + ['failed' => empty($outcome['ok'])];
    }

    /**
     * The derived seeds of a run, one per random source.
     *
     * @param \stdClass $run The run record.
     * @param mixed[] $definition The normalised definition.
     * @return array{master: int, person: int, deviation: int, pool: int, mutation: int, manifest: array<mixed>}
     */
    protected static function seeds_for(\stdClass $run, array $definition): array {
        $master = (int) ($run->masterseed ?? 0);
        if ($master === 0) {
            $master = (int) ($definition['seed'] ?? $run->seed);
        }
        $replication = (int) ($run->replication ?? 1);
        $stratum = (string) ($definition['persons']['stratum'] ?? 'conforming');
        $severity = (string) ($definition['persons']['severity'] ?? 'none');
        $variant = (string) ($definition['pool']['variant'] ?? 'ideal');
        $poolcondition = (string) ($definition['model'] ?? '2pl');

        return [
            'master'    => $master,
            'person'    => seed_domains::person_base($master, $replication),
            'deviation' => seed_domains::person_deviation($master, $replication, $stratum, $severity),
            'pool'      => seed_domains::pool($master, $replication, $poolcondition),
            'mutation'  => seed_domains::mutation($master, $replication, $variant, $poolcondition),
            'manifest'  => seed_domains::manifest_block(
                $master,
                $replication,
                $stratum,
                $severity,
                $variant,
                $poolcondition
            ),
        ];
    }

    /**
     * Whether a stage result means the stage did not do its job.
     *
     * @param string $stage The stage name.
     * @param mixed $result What the stage returned.
     * @return bool
     */
    public static function stage_failed(string $stage, $result): bool {
        if ($result === null || $result === false) {
            return true;
        }
        if (is_array($result) && !empty($result['failed'])) {
            return true;
        }
        // A stage that answers ok => false has failed. Readiness and access
        // answered that way and were logged as failed — and then provisioning
        // carried on, because only stages that also set 'failed' were stopped.
        // Six runs on a live installation reached "ready" past a readiness
        // refusal that said, in words, why they could not work.
        if (is_array($result) && array_key_exists('ok', $result) && empty($result['ok'])) {
            return true;
        }
        if ($stage === self::STAGE_MATERIALISE && is_array($result)) {
            return !self::materialisation_complete($result);
        }
        if ($stage === self::STAGE_TEST && is_array($result)) {
            // No activity, no run: this is the condition the whole issue is
            // about, and it must not survive as a scheduled run.
            return (int) ($result['testcmid'] ?? 0) <= 0;
        }

        return false;
    }

    /**
     * The reason a stage gives for its failure.
     *
     * @param string $stage The stage name.
     * @param mixed $result What the stage returned.
     * @return string A reason of the form "stage:name (detail)".
     */
    protected static function stage_reason(string $stage, $result): string {
        if (!is_array($result)) {
            // Null or false is no result at all; any other scalar carries no reason.
            if ($result === null || $result === false) {
                return 'stage:' . $stage . ' (' . self::REASON_NO_RESULT . ')';
            }
            $result = [];
        }
        $reason = (string) ($result['reason'] ?? '');
        if ($reason === '' && $stage === self::STAGE_MATERIALISE) {
            $reason = cat_item_provisioner::REASON_NOT_VISIBLE;
        }
        if ($reason === '' && $stage === self::STAGE_TEST) {
            $reason = self::REASON_NO_TEST;
        }

        return 'stage:' . $stage . ($reason !== '' ? ' (' . $reason . ')' : '');
    }

    /**
     * The first stage that did not meet its postconditions.
     *
     * A stage counts as failed when it says so, but also when it returns
     * nothing at all. A null return used to pass as success, so a stage that
     * bailed out early — no question category, no scale map — left the run
     * scheduled with no pool behind it.
     *
     * @param mixed[] $stages The stage results.
     * @return string|null A reason of the form "stage:name (detail)", or null when all stages hold.
     */
    protected static function first_failure(array $stages): ?string {
        foreach (self::plan_stages() as $name) {
            $result = $stages[$name] ?? null;

            if ($result === null || $result === false) {
                return 'stage:' . $name . ' (' . self::REASON_NO_RESULT . ')';
            }
            if (is_array($result) && !empty($result['failed'])) {
                $reason = (string) ($result['reason'] ?? '');

                return 'stage:' . $name . ($reason !== '' ? ' (' . $reason . ')' : '');
            }
            if ($name === 'materialise' && is_array($result) && !self::materialisation_complete($result)) {
                return 'stage:materialise (' . cat_item_provisioner::REASON_NOT_VISIBLE . ')';
            }
        }

        return null;
    }

    /**
     * Whether a materialisation result meets every postcondition of the stage.
     *
     * A run may only be scheduled when every planned item exists as a question,
     * is registered with the engine, carries active parameters and can be
     * retrieved through the engine's own path. Anything less is a pool the test
     * cannot actually be played from.
     *
     * @param mixed[] $result The materialisation stage result.
     * @return bool
     */
    /**
     * Whether the realised pool can satisfy the run's own item budget.
     *
     * A test whose minimum exceeds the number of items it can be given has no
     * way to finish: the engine runs out and reports an error, and the run
     * produces a trace of one item and a stop reason that blames the strategy.
     * The arithmetic is knowable before anything is played, so it is checked
     * here rather than discovered afterwards.
     *
     * @param mixed[] $definition The run's normalised definition.
     * @param int $available How many items the engine can retrieve for the run.
     * @return string|null A reason when the budget cannot be met, null otherwise.
     */
    public static function budget_feasible(array $definition, int $available): ?string {
        $minimum = (int) ($definition['budgets']['global']['minitems'] ?? 0);
        if ($minimum <= 0 || $available <= 0) {
            return null;
        }
        if ($available < $minimum) {
            return self::REASON_POOL_TOO_SMALL . ' (' . get_string('run:pooltoosmall', 'local_catquizlab', (object) [
                'available' => $available, 'minimum' => $minimum,
            ]) . ')';
        }

        return null;
    }

    /**
     * Whether a materialisation result meets every postcondition of the stage.
     *
     * A run may only be scheduled when every planned item exists as a question,
     * is registered with the engine, carries active parameters and can be
     * retrieved through the engine's own path.
     *
     * @param mixed[] $result The materialisation stage result.
     * @return bool
     */
    public static function materialisation_complete(array $result): bool {
        $planned = (int) ($result['planned'] ?? 0);
        if ($planned <= 0) {
            return false;
        }
        if ((int) ($result['faileditems'] ?? 0) > 0) {
            return false;
        }

        foreach (['questionscreated', 'itemsregistered', 'parametersregistered', 'enginevisible'] as $counter) {
            if (!isset($result[$counter]) || (int) $result[$counter] !== $planned) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve the normalised experiment definition for a run.
     *
     * @param \stdClass $run The run record.
     * @return array<mixed>
     */
    protected static function definition_for(\stdClass $run): array {
        global $DB;

        // The cell definition from the manifest, not the experiment's base
        // definition. A sweep expands one base definition into cells that
        // differ in strategy, model, pool variant, stratum, severity or
        // budgets; reading the base definition back here would run every cell
        // with the same configuration while the cell key and the manifest
        // claimed otherwise. That is not a configuration mistake but an
        // invalidated experiment: the recorded intervention and the executed
        // one would differ.
        $manifest = json_decode((string) ($run->manifestjson ?? ''), true);
        $cell = $manifest['config']['definition'] ?? null;
        if (is_array($cell) && $cell !== []) {
            return (new experiment_definition($cell))->get_normalised();
        }

        // Only a run predating manifested cell definitions falls back, and it
        // says so, because for such a run the base definition is all there is.
        $configjson = (string) $DB->get_field('local_catquizlab_experiment', 'configjson', ['id' => $run->experimentid]);
        if ($configjson === '') {
            $configjson = json_encode(experiment_definition::example_baseline(), JSON_THROW_ON_ERROR);
        }

        return experiment_definition::from_json($configjson)->get_normalised();
    }

    /**
     * Whether a run carries its own cell definition.
     *
     * @param \stdClass $run The run record.
     * @return bool False for legacy runs provisioned before manifests held one.
     */
    public static function has_cell_definition(\stdClass $run): bool {
        $manifest = json_decode((string) ($run->manifestjson ?? ''), true);
        $cell = $manifest['config']['definition'] ?? null;

        return is_array($cell) && $cell !== [];
    }

    /**
     * Check that the run was set up with the configuration its manifest records.
     *
     * The manifest is what a later reader treats as the description of the
     * intervention. If the effective configuration drifts from it, every result
     * of the run is attributed to conditions it did not run under, so a
     * mismatch is a hard failure rather than a warning.
     *
     * @param \stdClass $run The run record.
     * @param mixed[] $definition The definition the setup actually used.
     * @return string[] The fields that disagree; empty when they match.
     */
    public static function manifest_drift(\stdClass $run, array $definition): array {
        $manifest = json_decode((string) ($run->manifestjson ?? ''), true);
        $config = $manifest['config'] ?? null;
        if (!is_array($config)) {
            return [];
        }

        $checks = [
            'strategy' => [$config['strategy']['key'] ?? null, $definition['strategy'] ?? null],
            'model'    => [$config['model']['key'] ?? null, $definition['model'] ?? null],
            'variant'  => [$config['pool']['variant'] ?? null, $definition['pool']['variant'] ?? null],
            'stratum'  => [$config['persons']['stratum'] ?? null, $definition['persons']['stratum'] ?? null],
            'severity' => [$config['persons']['severity'] ?? null, $definition['persons']['severity'] ?? null],
        ];

        $drift = [];
        foreach ($checks as $field => [$recorded, $effective]) {
            if ($recorded !== null && (string) $recorded !== (string) $effective) {
                $drift[] = $field . ': manifest=' . $recorded . ', effective=' . $effective;
            }
        }

        return $drift;
    }

    /**
     * Dispatch a single setup stage.
     *
     * @param string $stage The stage name.
     * @param mixed[] $context The shared setup context.
     * @return mixed The stage result.
     */
    protected static function run_stage(string $stage, array $context) {
        $token = run_log::start_step((int) ($context['runid'] ?? 0), $stage);

        try {
            $result = self::dispatch_stage($stage, $context);
        } catch (\Throwable $e) {
            // With what the database said, which Moodle's message leaves out unless debugging is on.
            $said = $e instanceof \moodle_exception ? trim(explode("\n", (string) $e->debuginfo)[0]) : '';
            $reason = $e->getMessage() . ($said !== '' && strpos($e->getMessage(), $said) === false ? ' (' . $said . ')' : '');
            run_log::finish_step($token, false, ['reason' => $reason]);
            debug_trace::exception(debug_trace::LIFECYCLE, 'stage_exception', $e, (int) ($context['runid'] ?? 0));
            throw $e;
        }

        $ok = !is_array($result) || !array_key_exists('ok', $result) || !empty($result['ok']);
        // A failed materialisation says so in its step (#186 AK04): it answers "failed", not "ok", and was logged as
        // completed with its reason beside it.
        if ($stage === self::STAGE_MATERIALISE && is_array($result)) {
            $ok = !self::stage_failed($stage, $result);
        }
        $detail = is_array($result) && !empty($result['reason']) ? ['reason' => (string) $result['reason']] : [];
        // What the engine was asked and answered, scale by scale, where it was not what was expected — and the first
        // item errors (#186 AK04): the diagnosis a failure is reproduced from.
        if (is_array($result) && !empty($result['diagnostics'])) {
            $detail['diagnostics'] = array_slice((array) $result['diagnostics'], 0, 20);
            $detail['diagnosticscount'] = count((array) $result['diagnostics']);
        }
        if (!$ok && is_array($result) && !empty($result['errors'])) {
            $detail['errors'] = array_slice((array) $result['errors'], 0, 3);
        }
        run_log::finish_step($token, $ok, $detail);

        return $result;
    }

    /**
     * Run one stage, without the measurement around it.
     *
     * @param string $stage The stage name.
     * @param mixed[] $context The shared setup context.
     * @return mixed The stage result.
     */
    protected static function dispatch_stage(string $stage, array $context) {
        switch ($stage) {
            case self::STAGE_SCALES:
                return self::stage_scales($context);
            case self::STAGE_MATERIALISE:
                return self::stage_materialise($context);
            case self::STAGE_CONTAINER:
                return self::stage_container($context);
            case self::STAGE_TEST:
                // Checked before the test is built, not discovered while
                // building it: an inconsistent tree produced a database warning
                // about a call, at this stage, when the fact had been true
                // since provisioning.
                $health = scale_health::check((int) $context['runid']);
                if (!$health['ok']) {
                    return ['ok' => false, 'reason' => $health['summary'], 'facts' => $health['facts']];
                }

                return self::stage_test($context);
            case self::STAGE_PEOPLE:
                return self::stage_people($context);
            case self::STAGE_ACCESS:
                // Asked before the run is called READY, in the user's own
                // terms. Checked afterwards it arrives as "no question was
                // presented", which is true and three steps from the cause.
                $access = access_readiness::check((int) $context['runid']);
                $reason = $access['code'] === course_structure::REASON ? course_structure::REASON : $access['summary'];

                return [
                    'ok'     => $access['ok'],
                    'reason' => $access['ok'] ? '' : $reason,
                    'facts'  => ['code' => $access['code']],
                ];

            case self::STAGE_READINESS:
                // Recovery before readiness: a run with several trees cannot be
                // called ready, because which tree its items live in is exactly
                // what nobody can say.
                if (scale_inventory::recovery_required((int) $context['runid'])) {
                    return [
                        'ok'     => false,
                        'reason' => get_string(
                            'scales:recoveryrequired',
                            'local_catquizlab',
                            (int) $context['runid']
                        ),
                        'facts'  => ['code' => 'recovery-required'],
                    ];
                }

                // The run comes from the shared context like every other stage
                // uses it. Reaching for an undefined $runid here meant the
                // readiness stage threw on every provisioning — introduced when
                // the stage was added, and invisible in the tests because they
                // call cat_readiness directly rather than through the stage.
                $readiness = cat_readiness::check((int) $context['runid']);

                if (!$readiness['ok']) {
                    return [
                        'ok'     => false,
                        'reason' => cat_readiness::summary($readiness),
                        // The counts travel with the stage so the interface can
                        // show what was actually found rather than only that it
                        // failed.
                        'facts'  => $readiness['facts'],
                    ];
                }

                // Configuration can be right and the engine can still throw on
                // the first question. Every check above reads settings; this one
                // asks the engine for an item exactly as the attempt page would,
                // inside a transaction it rolls back, and catches what it throws
                // — with the file and the line a production error page hides.
                $dryrun = engine_dryrun::first_question((int) $context['runid']);
                if (!$dryrun['ok']) {
                    return [
                        'ok'     => false,
                        'reason' => get_string('readiness:enginethrew', 'local_catquizlab', $dryrun['reason']),
                        'facts'  => $readiness['facts'] + [
                            'code'      => 'engine-dryrun-failed',
                            'exception' => $dryrun['exception'],
                        ],
                    ];
                }

                return [
                    'ok'     => true,
                    'reason' => '',
                    'facts'  => $readiness['facts'] + ['firstquestionid' => $dryrun['questionid']],
                ];

            case self::STAGE_ATTEMPTS:
                return self::stage_attempts($context);
            default:
                return null;
        }
    }

    /**
     * Scale-tree stage: build the engine context and scale tree.
     *
     * @param mixed[] $context The setup context.
     * @return array<mixed>|null
     */
    protected static function stage_scales(array $context): ?array {
        $scales = $context['definition']['pool']['scales'] ?? [];
        $blueprint = [
            // The run identifies the scale tree; the cell key alone is empty
            // when nothing is swept, and identical across replications when it
            // is not.
            'name'          => get_string('naming:runscale', 'local_catquizlab', (int) $context['runid'])
                . (trim((string) ($context['run']->cellkey ?? '')) !== ''
                    ? ' – ' . $context['run']->cellkey
                    : ''),
            'categories'    => (int) ($scales['categories'] ?? 0),
            'subcategories' => (int) ($scales['subcategories'] ?? 0),
        ];
        return scale_provisioner::provision((int) $context['runid'], $blueprint);
    }

    /**
     * Materialisation stage: create questions and register items.
     *
     * @param mixed[] $context The setup context.
     * @return array<mixed>|null
     */
    protected static function stage_materialise(array $context): ?array {
        $options = $context['options'];
        $seeds = $context['seeds'];

        // Polytomy follows from the model rather than from a separate switch:
        // a run whose definition says GPCM is polytomous, and one that says 2PL
        // cannot be made polytomous by an option passed at setup time.
        return materialiser::materialise((int) $context['runid'], $context['definition'], [
            // The experiment's own category unless the caller names one. A
            // shared bank becomes unreadable after a few sweeps, and an item
            // should be traceable to its study without consulting the lab's
            // tables.
            'questioncategoryid' => (int) ($options['questioncategoryid'] ?? 0)
                ?: experiment_container::question_category((int) ($context['run']->experimentid ?? 0)),
            'seed'               => (int) $context['seed'],
            'poolseed'           => $seeds['pool'],
            'mutationseed'       => $seeds['mutation'],
            // For the canonical item key (#154): the pool depends on replication and model, and so does the key.
            'replication'        => (int) ($context['run']->replication ?? 1),
            'template'           => $options['template'] ?? null,
        ]);
    }

    /**
     * Test stage: create and bind the adaptivequiz CAT test.
     *
     * @param mixed[] $context The setup context.
     * @return array<string, mixed> failed, the test course-module id (testcmid), its section; reason when it failed.
     */
    protected static function stage_test(array $context): array {
        $runid = (int) $context['runid'];
        $root = self::root_scale($runid);
        if ($root === null) {
            return ['failed' => true, 'reason' => self::REASON_NO_ROOT_SCALE, 'testcmid' => 0];
        }

        $container = experiment_container::existing((int) ($context['run']->experimentid ?? 0));
        if ($container['sectionid'] <= 0) {
            return ['failed' => true, 'reason' => experiment_container::REASON_NO_SECTION, 'testcmid' => 0];
        }

        // An activity this run already has is reused. Re-provisioning used to
        // add a second adaptivequiz to the section, leaving two activities for
        // one run and no way to tell which one its attempts belonged to.
        global $DB;
        $existingcmid = (int) ($context['run']->testcmid ?? 0);
        if ($existingcmid > 0 && $DB->record_exists('course_modules', ['id' => $existingcmid])) {
            // A reused activity is held to the same postcondition as a new one.
            $check = provisioning_check::compare($runid);
            if (!$check['ok']) {
                return [
                    'failed'   => true,
                    'reason'   => self::REASON_ENGINE_MISMATCH . ': ' . implode(' ', $check['differences']),
                    'testcmid' => $existingcmid,
                ];
            }
            return [
                'failed'   => false,
                'testcmid' => $existingcmid,
                'section'  => $container['sectionnum'],
                'reused'   => true,
            ];
        }
        // Added by a setup that was cut off before the run knew of it (#219): taken over where it is what this run defines,
        // instead of a second one beside it.
        $unbound = test_provisioner::unbound($runid, $container['courseid']);
        if ($unbound > 0) {
            run_registry::bind_activity($runid, $unbound);
            if (provisioning_check::compare($runid)['ok']) {
                return ['failed' => false, 'testcmid' => $unbound, 'section' => $container['sectionnum'], 'reused' => true];
            }
            run_registry::bind_activity($runid, 0);
        }
        // The definition is the only source for strategy, budgets and SE
        // bounds. Passing just the name here is what let two experimentally
        // different cells run with identical CAT settings.
        $options = test_provisioner::options_from_definition($context['definition'], [
            'name'    => experiment_container::activity_name($context['run']),
            'section' => $container['sectionnum'],
        ]);

        try {
            $testcmid = test_provisioner::create($runid, $root, self::subscale_ids($runid), $options);
        } catch (\moodle_exception $e) {
            if (!in_array($e->errorcode, course_gate::PASSING, true)) {
                throw $e;
            }
            // Another run's setup is adding its activity to the course: tried again within the setup's own bound.
            return ['failed' => true, 'reason' => experiment_container::REASON_BUSY, 'testcmid' => 0];
        }

        // A null here used to pass as success, which is how a run with no CAT
        // activity at all ended up scheduled.
        if ($testcmid === null || $testcmid <= 0) {
            return ['failed' => true, 'reason' => self::REASON_NO_TEST, 'testcmid' => 0];
        }

        // Postcondition (#104): the engine holds what the run defines. Read
        // back from the engine's own record of the test and compared field by
        // field; a difference fails the stage and names what differs, rather
        // than letting a run test something other than its manifest says.
        run_registry::bind_activity($runid, $testcmid);
        $check = provisioning_check::compare($runid);
        if (!$check['ok']) {
            return [
                'failed'   => true,
                'reason'   => self::REASON_ENGINE_MISMATCH . ': ' . implode(' ', $check['differences']),
                'testcmid' => $testcmid,
            ];
        }

        return ['failed' => false, 'testcmid' => $testcmid, 'section' => $container['sectionnum']];
    }

    /**
     * People stage: generate persons and provision users, course and enrolment.
     *
     * @param mixed[] $context The setup context.
     * @return array<mixed>
     */
    protected static function stage_people(array $context): array {
        $runid = (int) $context['runid'];
        // A run with a twin more than once is not provisioned further (#116):
        // its population is not the planned one, and every extra row would get
        // a sitting of its own. Removing them is the operator's decision.
        $before = person_integrity::check_run($runid);
        if ($before['duplicates'] !== []) {
            return ['failed' => true, 'reason' => person_integrity::REASON_DUPLICATE_TWINS,
                'duplicates' => $before['duplicates']];
        }
        $packeted = !empty($context['packeted']);
        $generation = $packeted ? run_lifecycle::setup_generation($runid) : '';
        // Drawn and stored in one commit: they come from one sequence of random numbers, so there are no parts of it.
        $persons = $packeted && in_array(self::STEP_PERSONS, self::confirmed_stages($runid, $generation), true)
            ? $before['rows']
            : person_generator::generate_and_persist(
                $runid,
                $context['definition'],
                (int) $context['seeds']['person'],
                [
                    'deviationseed' => (int) $context['seeds']['deviation'],
                    'replication'   => (int) ($context['run']->replication ?? 1),
                ]
            );
        // The stage's postcondition (#116, POP-005): as many people as planned,
        // each a different twin. Without it, the attempts stage is not reached.
        $planned = person_generator::planned_count($context['definition']);
        $after = person_integrity::check_run($runid, $planned);
        if (!$after['ok']) {
            return ['failed' => true, 'reason' => person_integrity::REASON_POPULATION_MISMATCH,
                'planned' => $planned, 'rows' => $after['rows'], 'distinct' => $after['distinct'],
                'duplicates' => $after['duplicates']];
        }
        if ($packeted) {
            self::confirm_stage($runid, $generation, self::STEP_PERSONS);
        }
        // Accounts and enrolments a packet at a time (#219): whoever has none yet, whatever an earlier try got done.
        $limit = $packeted ? (self::$people ?? self::PACKET_PEOPLE) : 0;
        $users = user_provisioner::provision($runid, ['limit' => $limit]);
        $course = course_provisioner::provision($runid, ['limit' => $limit]);
        if (!empty($course['more']) || $limit > 0 && $users['created'] >= $limit) {
            return ['partial' => true, 'persons' => $persons, 'users' => $users, 'course' => $course];
        }

        // No starting abilities are written. They used to be: one row per
        // person per scale, all at 0.0, on the belief that the engine needed a
        // value before it could choose a first question. It does not — and
        // once a context held fifty of them (the engine's threshold), it took
        // their standard deviation as the prior for every estimate. Fifty
        // identical values have a standard deviation of zero, and the first
        // answer of every sitting divided by it. That is what "Division by
        // zero" on the live installation was, for every run with fifty people.
        //
        // A person nobody knows anything about should have no prior. The
        // engine's own default for an empty context is sd = 1, which is one.
        $seeded = user_provisioner::remove_seeded_parameters($runid);

        // The last word before the test is created: everything the engine
        // caches about scales, contexts and items describes this run now —
        // this run's pools, not every pool of the installation (#186 AK04).
        cat_item_provisioner::purge_engine_cache($runid);

        return [
            'persons' => $persons,
            'users'   => $users,
            'unseeded' => $seeded,
            'course'  => $course,
        ];
    }

    /**
     * Attempts stage: queue the simulated attempts.
     *
     * @param mixed[] $context The setup context.
     * @return array<mixed>
     */
    protected static function stage_attempts(array $context): array {
        global $DB;

        $runid = (int) $context['runid'];
        $scheduled = attempt_scheduler::schedule($runid);
        // One sitting per planned person, no more and no fewer (#117).
        $planned = person_generator::planned_count($context['definition']);
        $sittings = $DB->count_records('local_catquizlab_attempt', ['runid' => $runid]);
        if ($sittings !== $planned) {
            return ['failed' => true, 'reason' => population_plan::SITTINGS_MISMATCH,
                'planned' => $planned, 'sittings' => $sittings, 'scheduled' => $scheduled];
        }

        return ['scheduled' => $scheduled, 'sittings' => $sittings];
    }

    /**
     * The run's root engine scale id from the scale map.
     *
     * @param int $runid The run.
     * @return int|null
     */
    protected static function root_scale(int $runid): ?int {
        // The get_field() call threw when a run owned more than one root, and did so
        // at the test stage — long after the second tree was created, and with
        // a message about a database call rather than about the run. The
        // ambiguity is reported where it is now, and the newest generation is
        // used, which is the one everything else already points at.
        if (scale_inventory::is_ambiguous($runid)) {
            run_log::record($runid, run_log::STAGE_FAILED, [
                'reason'      => 'ambiguous-scale-tree',
                'generations' => count(scale_inventory::generations($runid)),
            ], 'scales');
        }

        return scale_inventory::current_root($runid);
    }

    /**
     * Every engine scale of the run below the root.
     *
     * All of them, not only the leaves. The tree is root → domain → subscale,
     * and the items hang on the leaves — but a leaf is only reachable through
     * its domain. Reporting the leaves while leaving the domain out of the
     * test's scale selection describes a tree with a hole in the middle, and
     * the engine has to walk through that hole to find any item at all.
     *
     * @param int $runid The run.
     * @return int[]
     */
    protected static function subscale_ids(int $runid): array {
        global $DB;

        $rows = $DB->get_records_select(
            'local_catquizlab_scalemap',
            'runid = :runid AND level > :root',
            ['runid' => $runid, 'root' => scale_provisioner::LEVEL_ROOT],
            'level ASC, id ASC',
            'catscaleid'
        );

        return array_map('intval', array_keys($rows));
    }
}
