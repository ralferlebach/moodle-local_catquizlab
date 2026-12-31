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

namespace local_catquizlab\local;

/**
 * Two actions: prepare an experiment, and run it.
 *
 * Everything this plugin does for a person reduces to those two. Which
 * background task advances which run, which worker claims which sitting, and
 * what state a queue is in are all things the plugin has to know and nobody
 * should have to decide — and the interface asked anyway, one button per
 * internal step, so operating an experiment meant understanding its machinery.
 *
 * The internals below stay exactly as they were: separate services, separate
 * tasks, separate stages. This is a façade over them, not a rewrite of them.
 * What changes is that a person presses "prepare" and then "run", and the
 * plugin decides the rest.
 *
 * An experiment has three states a person needs: it is being defined, it is
 * ready, or it is blocked. Everything else — scheduled, provisioning, ready,
 * running, aggregating, finished, per run, times thirty runs — is the plugin's
 * bookkeeping, and reporting it as the experiment's state is how a person ends
 * up reading a table of thirty statuses to answer one question.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class experiment_runner {
    /** @var string Nothing has been built from the definition yet. */
    public const STATE_DRAFT = 'draft';

    /**
     * @var string Runs exist and none of them has been started yet: the next step is starting them. Without this
     *      state such an experiment read "being prepared" and offered no action at all (incident 2026-11-09).
     */
    public const STATE_CREATED = 'created';

    /** @var string Preparation is under way. */
    public const STATE_PREPARING = 'preparing';

    /** @var string Every run is prepared and waiting to be started. */
    public const STATE_READY = 'ready';

    /** @var string Queued or running. */
    public const STATE_RUNNING = 'running';

    /** @var string Everything finished. */
    public const STATE_FINISHED = 'finished';

    /** @var string Something needs a person before anything else can happen. */
    public const STATE_BLOCKED = 'blocked';

    /**
     * @var string Stopped by a person: every run that had not finished was cancelled (0.7.49). Said as such
     *      rather than as "blocked", which would call a decision a defect.
     */
    public const STATE_STOPPED = 'stopped';

    /** @var string[] Where a start can be accepted: everything before running, whatever is prepared already (#151). */
    public const STARTABLE = [self::STATE_DRAFT, self::STATE_CREATED, self::STATE_PREPARING, self::STATE_READY];

    /**
     * The one start (#151): "Start experiment", once, from a saved definition — everything after it runs by itself.
     *
     * Short and synchronous only in what has to be said at once: the experiment exists, is not being deleted, has a
     * valid definition and has not been started already. Then the order is put in the execution line and that is all
     * this request does. Preparing (runs, items, people, questions, the activity), the workers, the sittings, the
     * traces and the aggregation follow from the pipeline tick and the tasks it queues, with no browser and no session
     * (execution_queue::advance(), task\prepare_experiment). An installation that cannot run yet does not refuse the
     * order: it waits in the line and says why, and goes on once that is fixed.
     *
     * Idempotent: a second start, from a double click or a second browser, finds the order already there.
     *
     * @param int $experimentid The experiment.
     * @return array{ok: bool, reason: string, position: int, warning: string, detail: string}
     */
    public static function start(int $experimentid): array {
        global $DB;

        $answer = static fn(bool $ok, string $reason, int $position = 0, string $warning = '', string $detail = ''): array
            => ['ok' => $ok, 'reason' => $reason, 'position' => $position, 'warning' => $warning, 'detail' => $detail];
        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid]);
        if (!$experiment) {
            return $answer(false, 'experiment-not-found');
        }
        if ((int) $experiment->timedeleting > 0) {
            return $answer(false, 'being-deleted');
        }
        // Stopped or blocked by the global control (#194 AK05): not accepted. Paused: accepted, it waits in the line
        // (advance_now does not move it) until the operator resumes.
        if (global_control::refuses_requests()) {
            return $answer(false, global_control::hold_reason());
        }
        // A definition that is not valid blocks the start, at once and with its reasons: it is the one thing a
        // person has to change, and the line is no place to find that out.
        $validation = experiment_service::validate(json_decode((string) $experiment->configjson, true) ?: []);
        if (empty($validation['valid'])) {
            return $answer(false, 'invalid-definition', 0, '', implode('; ', (array) ($validation['errors'] ?? [])));
        }
        $state = self::state($experimentid)['state'];
        if (!in_array($state, self::STARTABLE, true)) {
            return $answer(false, 'not-startable-' . $state);
        }

        $queued = execution_queue::enqueue($experimentid);
        debug_trace::record('ui', 'start_accepted', ['experimentid' => $experimentid, 'state' => $state] + $queued);
        if (!empty($queued['ok'])) {
            // The line moves now (#186, re-audit 05.12.2026 P01): at its turn the experiment's preparation task is
            // queued by the line itself, not by a maintenance tick queued to find out that it should be.
            execution_queue::advance_now('start-accepted');
        }

        return $answer(
            (bool) $queued['ok'],
            (string) $queued['reason'],
            (int) ($queued['place'] ?? $queued['position']),
            (string) ($queued['warning'] ?? '')
        );
    }

    /**
     * Why an experiment cannot be accepted for a start now, '' when it can — the checks of start(), apart from the global
     * control's, for the binding acceptance under the line's lock (execution_queue::enqueue(), accept_batch(), #195).
     *
     * @param int $experimentid The experiment.
     * @return string experiment-not-found, being-deleted, invalid-definition or not-startable-<state>; ''.
     */
    public static function refusal(int $experimentid): string {
        global $DB;

        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid], 'id, timedeleting, configjson');
        if (!$experiment) {
            return 'experiment-not-found';
        }
        if ((int) $experiment->timedeleting > 0) {
            return 'being-deleted';
        }
        $validation = experiment_service::validate(json_decode((string) $experiment->configjson, true) ?: []);
        if (empty($validation['valid'])) {
            return 'invalid-definition';
        }
        $state = self::state($experimentid)['state'];

        return in_array($state, self::STARTABLE, true) ? '' : 'not-startable-' . $state;
    }

    /**
     * Prepare an experiment in the background, at its turn in the line (#151).
     *
     * The runs of the sweep are created when there are none; every draft run is then started, each by its own setup
     * task (run_lifecycle::start_drafts(), the orchestrator), so that a sweep of hundreds of runs is not one long
     * request. Runs that are ready hand out their sittings as soon as they are. A large sweep is started packet by
     * packet (#219): what is left for the packets behind this one is `later`.
     *
     * Idempotent: runs are created only when the experiment has none, and only draft runs are started.
     *
     * @param int $experimentid The experiment.
     * @return array{ok: bool, created: int, started: int, blocked: int, reason: string, later?: int}
     */
    public static function prepare_in_background(int $experimentid): array {
        global $DB;

        $created = 0;
        if (!$DB->record_exists('local_catquizlab_run', ['experimentid' => $experimentid])) {
            $created = (int) (experiment_service::create_sweep($experimentid)['created'] ?? 0);
        } else {
            // A sweep written in part — a task that died between rows — is completed by the task's own retry (#186,
            // re-audit 05.12.2026 P02), not left with its missing cells until somebody presses Continue. Only the
            // planned cells whose rows are missing, from the stored plan (create_missing_runs(): once, under its lock).
            $missing = experiment_service::create_missing_runs($experimentid);
            if (!$missing['ok']) {
                return ['ok' => false, 'created' => 0, 'started' => 0, 'blocked' => 1,
                    'reason' => 'create: ' . $missing['reason']];
            }
            $created = count($missing['created']);
        }
        $started = run_lifecycle::start_drafts($experimentid);

        return [
            'ok'      => (int) $started['blocked'] === 0,
            'created' => $created,
            'started' => (int) $started['started'],
            'blocked' => (int) $started['blocked'],
            'reason'  => (string) $started['reason'],
            'later'   => $started['later'],
        ];
    }

    /**
     * Prepare every run of an experiment, from definition to queued sittings.
     *
     * Idempotent by construction: each stage underneath already checks whether
     * its work exists before doing it, and a run that is past preparation is
     * skipped rather than rebuilt. Pressing the button twice is a thing people
     * do when the first press seemed not to work.
     *
     * @param int $experimentid The experiment.
     * @return array{ok: bool, state: string, prepared: int, total: int, blockers: array<array<mixed>>}
     */
    public static function prepare(int $experimentid): array {
        global $DB;

        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid]);
        if (!$experiment) {
            return self::verdict(false, self::STATE_BLOCKED, 0, 0, [
                ['reason' => 'experiment-not-found'],
            ]);
        }

        // Validate before mutating: a definition that cannot be read should not
        // leave half an experiment built behind it.
        $validation = self::validate($experimentid);
        if (!$validation['ok']) {
            return self::verdict(false, self::STATE_BLOCKED, 0, 0, $validation['blockers']);
        }

        // The runs themselves, created from the design if they do not exist.
        // Creating them twice is what the sweep's own idempotency prevents.
        if (!$DB->record_exists('local_catquizlab_run', ['experimentid' => $experimentid])) {
            experiment_service::create_sweep($experimentid);
        } else {
            // A planned run whose row is missing is created now, once (#186 AK01); the others are left as they are.
            experiment_service::create_missing_runs($experimentid);
        }

        $runs = $DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC');
        if ($runs === []) {
            return self::verdict(false, self::STATE_BLOCKED, 0, 0, [
                ['reason' => 'no-runs-created'],
            ]);
        }

        $prepared = 0;
        $blockers = [];

        foreach ($runs as $run) {
            $runid = (int) $run->id;
            $status = (int) $run->status;

            // Already past preparation: nothing to do, and rebuilding would
            // discard data somebody may be reading.
            $past = [
                registry::STATUS_READY,
                registry::STATUS_RUNNING,
                registry::STATUS_AGGREGATING,
                registry::STATUS_FINISHED,
            ];

            if (in_array($status, $past, true)) {
                $prepared++;
                continue;
            }

            if ($status === registry::STATUS_DRAFT) {
                $start = run_lifecycle::start($runid);
                if (empty($start['started'])) {
                    $blockers[] = [
                        'runid'   => $runid,
                        'cellkey' => (string) $run->cellkey,
                        'stage'   => 'preflight',
                        'reason'  => (string) ($start['reason'] ?? ''),
                    ];
                    continue;
                }
            }

            $outcome = run_lifecycle::provision_now($runid);
            if (empty($outcome['ok'])) {
                // Named to the run and the stage: "provisioning failed" for an
                // experiment of thirty runs is not something anybody can act on.
                $blockers[] = [
                    'runid'   => $runid,
                    'cellkey' => (string) $run->cellkey,
                    'stage'   => $outcome['stage'],
                    'reason'  => (string) ($outcome['reason'] ?? ''),
                ];
                continue;
            }

            $prepared++;
        }

        $ok = $blockers === [];

        return self::verdict(
            $ok,
            $ok ? self::STATE_READY : self::STATE_BLOCKED,
            $prepared,
            count($runs),
            $blockers
        );
    }

    /**
     * Whether an experiment's definition can be built at all.
     *
     * @param int $experimentid The experiment.
     * @return array{ok: bool, blockers: array<array<mixed>>}
     */
    public static function validate(int $experimentid): array {
        global $DB;

        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid]);
        if (!$experiment) {
            return ['ok' => false, 'blockers' => [['reason' => 'experiment-not-found']]];
        }

        try {
            experiment_definition::from_json((string) $experiment->configjson)->get_normalised();
        } catch (\Throwable $e) {
            return ['ok' => false, 'blockers' => [['stage' => 'definition', 'reason' => $e->getMessage()]]];
        }

        // What preparation itself needs: the engine and somewhere to build.
        // Asking for the whole runtime here — browser, worker, cron — refused
        // to build anything on an installation that could have built
        // everything and run it later. Running checks the rest, when it is
        // actually needed.
        $situation = setup_wizard::preparation_state();
        if (empty($situation['ready'])) {
            return ['ok' => false, 'blockers' => [[
                'stage'  => 'preparation',
                'reason' => 'setup-incomplete: ' . implode(', ', $situation['blockers']),
            ]]];
        }

        return ['ok' => true, 'blockers' => []];
    }

    /**
     * Where an experiment stands, in the terms a person asked in.
     *
     * @param int $experimentid The experiment.
     * @return array{state: string, label: string, runs: array<mixed>, attempts: array<mixed>, canprepare: bool,
     *     canstart: bool, canstartruns: bool, canstop: bool, canresume: bool, cancontinue: bool, continueruns: int}
     */
    public static function state(int $experimentid): array {
        global $DB;

        $component = 'local_catquizlab';

        $runs = $DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid]);
        $counts = ['total' => count($runs), 'draft' => 0, 'provisioning' => 0, 'ready' => 0, 'running' => 0,
            'finished' => 0, 'failed' => 0, 'cancelled' => 0, 'stoppable' => 0, 'setupmissing' => 0, 'paused' => 0,
            'held' => 0, 'missing' => 0];
        // The plan, not only the rows (#186 AK01/AK05, re-audit 03.12.2026 §3.5): a planned run whose row is missing
        // counts — as a run that needs a person (Continue creates it), and with its planned sittings in the
        // denominator. Before the first run exists the line creates them all; nothing is counted missing then.
        $missingsittings = 0;
        foreach (experiment_service::missing_runs($experimentid, $runs) as $cell) {
            $counts['missing']++;
            $missingsittings += $cell['sittings'];
        }
        $counts['total'] += $counts['missing'];
        $counts['failed'] += $counts['missing'];
        // Sittings per run (#186 AK02): a run said to be ready or running with fewer sittings than its cell plans was
        // never set up (CLARA runs 133–137: FAILED→READY by the circuit breaker). It needs a person as much as a
        // failed one, and is counted as such — not as ready, which closed the line and read "Complete".
        $sittings = [];
        if ($runs !== []) {
            [$sinsql, $sparams] = $DB->get_in_or_equal(array_keys($runs), SQL_PARAMS_NAMED, 'sr');
            $sittings = $DB->get_records_sql_menu(
                "SELECT runid, COUNT(1) FROM {local_catquizlab_attempt} WHERE runid {$sinsql} GROUP BY runid",
                $sparams
            );
        }

        foreach ($runs as $run) {
            $status = (int) $run->status;
            $manifest = json_decode((string) ($run->manifestjson ?? ''), true) ?: [];
            $planned = setup_evidence::planned_sittings($manifest);
            $setupmissing = $planned > 0 && (int) ($sittings[(int) $run->id] ?? 0) < $planned
                && in_array($status, [registry::STATUS_READY, registry::STATUS_RUNNING, registry::STATUS_AGGREGATING], true);
            if (in_array($status, experiment_stop::STOPPABLE, true)) {
                $counts['stoppable']++;
            }
            if ($status === registry::STATUS_CANCELLED) {
                $counts['cancelled']++;
            }
            $held = circuit_breaker::is_held($run);
            $counts['held'] += $held ? 1 : 0;
            $counts['paused'] += !$held && !empty($manifest['lifecycle']['paused'])
                && in_array($status, [registry::STATUS_READY, registry::STATUS_RUNNING], true) ? 1 : 0;
            if ($status === registry::STATUS_FINISHED) {
                $counts['finished']++;
            } else if ($setupmissing) {
                $counts['setupmissing']++;
                $counts['failed']++;
            } else if (
                $status === registry::STATUS_FAILED || $status === registry::STATUS_CANCELLED
                || $held
            ) {
                // Paused by the circuit breaker needs a person as much as failed does (#133).
                $counts['failed']++;
            } else if (in_array($status, [registry::STATUS_RUNNING, registry::STATUS_AGGREGATING], true)) {
                $counts['running']++;
            } else if ($status === registry::STATUS_READY) {
                $counts['ready']++;
            } else if ($status === registry::STATUS_DRAFT) {
                $counts['draft']++;
            } else if ($status === registry::STATUS_SCHEDULED) {
                $counts['provisioning']++;
            }
        }

        $attempts = ['planned' => 0, 'collected' => 0];
        if ($runs !== []) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($runs), SQL_PARAMS_NAMED, 'r');
            // Planned: what each run's cell plans, or what it has where it has more; and the missing runs' plan. Not the
            // sittings that happen to exist (#186 AK05): a run not set up has none and still plans its sittings.
            $attempts['planned'] = $missingsittings;
            foreach ($runs as $run) {
                $manifest = json_decode((string) ($run->manifestjson ?? ''), true) ?: [];
                $attempts['planned'] += max(setup_evidence::planned_sittings($manifest), (int) ($sittings[(int) $run->id] ?? 0));
            }
            $attempts['collected'] = $DB->count_records_select(
                'local_catquizlab_attempt',
                'runid ' . $insql . ' AND status IN (:collected, :validated)',
                $params + ['collected' => attempt_scheduler::STATUS_COLLECTED,
                    'validated' => attempt_scheduler::STATUS_VALIDATED]
            );
        }

        $state = self::derive_state($counts, $runs);
        // What a Continue would act on, apart from the runs a stop cancelled (those alone are a resume, #165).
        // Drafts count only beside started runs and with the experiment out of the line: in it, the line prepares them.
        $inline = execution_queue::state_of($experimentid) !== null;
        $startedother = $counts['total'] > $counts['draft'] && !$inline;
        $continue = ($startedother ? $counts['draft'] : 0) + $counts['failed'] - $counts['cancelled'] + $counts['paused'];

        return [
            'state'    => $state,
            'label'    => get_string('runner:state' . $state, $component),
            'runs'     => $counts,
            'attempts' => $attempts,
            // The two questions a person actually has, answered as yes or no
            // rather than as a table of statuses.
            'canprepare' => in_array($state, [self::STATE_DRAFT, self::STATE_BLOCKED], true),
            'canstart'   => $state === self::STATE_READY,
            // Runs that exist and were never started: started in the background, run by run, by the pipeline —
            // what "Start runs" on the experiment page does, offered wherever the experiment is shown.
            'canstartruns' => $counts['draft'] > 0 && $counts['running'] === 0
                && in_array($state, [self::STATE_CREATED, self::STATE_PREPARING], true),
            // Something that can still build or hand out work (0.7.49): offered as "Stop experiment".
            // Created runs alone are not that: nothing runs, and deleting or starting them is the question.
            'canstop' => $counts['stoppable'] > $counts['draft'] || $inline,
            // Runs a stop cancelled, nothing of the experiment running and it not in the line: it can go on, keeping
            // what it collected (#165). Whether each run can is the resume's own preview.
            'canresume' => $counts['cancelled'] > 0 && $counts['running'] === 0
                && !$inline && $continue === 0,
            // One Continue for the whole experiment (#186 AK01): runs whose setup failed or never happened, drafts beside
            // started runs, runs held by the circuit breaker or paused — and, with them, the runs a stop cancelled.
            // Offered instead of "Resume" whenever there is more to continue than what a stop cancelled.
            'cancontinue' => $continue > 0,
            'continueruns' => $continue,
        ];
    }

    /**
     * The experiment's state from its runs.
     *
     * @param mixed[] $counts Run counts by outcome.
     * @param mixed[] $runs The runs themselves.
     * @return string
     */
    protected static function derive_state(array $counts, array $runs): string {
        if ($counts['total'] === 0) {
            return self::STATE_DRAFT;
        }

        if ($counts['finished'] === $counts['total']) {
            return self::STATE_FINISHED;
        }

        if ($counts['running'] > 0) {
            return self::STATE_RUNNING;
        }

        // Stopped: every run that had not finished was cancelled, nothing failed (0.7.49).
        $failed = $counts['failed'] - ($counts['cancelled'] ?? 0);
        if (($counts['cancelled'] ?? 0) > 0 && $failed === 0 && $counts['cancelled'] + $counts['finished'] === $counts['total']) {
            return self::STATE_STOPPED;
        }

        // A failure anywhere blocks the experiment: an experiment whose runs
        // partly failed produces a result over the runs that happened to work,
        // which is a different quantity from the one that was designed.
        if ($counts['failed'] > 0) {
            return self::STATE_BLOCKED;
        }

        if ($counts['ready'] + $counts['finished'] === $counts['total']) {
            return self::STATE_READY;
        }

        // Runs that nobody started and nothing is building: waiting for a person, not for the pipeline.
        if (($counts['draft'] ?? 0) > 0 && ($counts['provisioning'] ?? 0) === 0) {
            return self::STATE_CREATED;
        }

        return self::STATE_PREPARING;
    }

    /**
     * Assemble a preparation verdict.
     *
     * @param bool $ok Whether it worked.
     * @param string $state The resulting state.
     * @param int $prepared How many runs are ready.
     * @param int $total How many there are.
     * @param mixed[][] $blockers What stopped it, per run.
     * @return array{ok: bool, state: string, prepared: int, total: int, blockers: array<array<mixed>>}
     */
    protected static function verdict(bool $ok, string $state, int $prepared, int $total, array $blockers): array {
        return [
            'ok'       => $ok,
            'state'    => $state,
            'prepared' => $prepared,
            'total'    => $total,
            'blockers' => $blockers,
        ];
    }
}
