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
 * Stop an experiment, completely and now.
 *
 * Before this there was no such thing. Deleting asked the workers playing the experiment to finish their sitting
 * and refused until they had — while every tick started new workers for the sittings still waiting, so the next
 * attempt to delete found the same situation again. Cancelling was per run, and left the run's sittings queued.
 *
 * A stop takes the work away rather than asking for it back:
 *
 * - every run that can still build or hand out work (created, scheduled, ready, running) is cancelled, so no claim
 *   finds it and no tick starts a worker for it;
 * - its waiting and running sittings are closed as cancelled by an operator (#166; until 0.7.64 as failed, which
 *   counted a decision as a defect). A worker in the middle of one learns at
 *   its next heartbeat (every 20 s) that the sitting is no longer its own and stops before its next answer; what it
 *   reports afterwards is recorded as late and not applied;
 * - the workers that held them are asked to exit;
 * - setup and planning tasks of those runs are removed, the experiment leaves the execution queue.
 *
 * Kept: everything already collected, the traces still being fetched for sittings that finished, and runs that are
 * aggregating — their sittings are all done, and stopping them would only throw a finished measurement away.
 * A stopped experiment can be resumed (experiment_resume, #165): what was collected stays, the cancelled sittings are
 * played. Resetting a run and running it again is the other, destructive way.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class experiment_stop {
    /** @var string The reason, in runs' status log, the execution queue and the sittings' history. */
    public const REASON = 'stopped_by_operator';

    /** @var int[] Run statuses a stop cancels: every one that can still build or hand out work. */
    public const STOPPABLE = [
        registry::STATUS_DRAFT,
        registry::STATUS_SCHEDULED,
        registry::STATUS_READY,
        registry::STATUS_RUNNING,
    ];

    /** @var string[] Ad-hoc tasks that build or hand out work. Collection, aggregation and export stay. */
    public const TASKS = [
        '\local_catquizlab\task\orchestrate_run',
        '\local_catquizlab\task\schedule_attempts',
        '\local_catquizlab\task\dispatch_worker',
    ];

    /**
     * What a stop would do, before it is done.
     *
     * @param int $experimentid The experiment.
     * @return array{runs: int, queued: int, running: int, workers: int, tasks: int, queue: int, aggregating: int,
     *               any: bool}
     */
    public static function preview(int $experimentid): array {
        global $DB;

        $runs = $DB->get_records_menu('local_catquizlab_run', ['experimentid' => $experimentid], '', 'id, status');
        $stoppable = array_keys(array_filter($runs, static fn($status): bool => in_array((int) $status, self::STOPPABLE, true)));
        $aggregating = count(array_filter($runs, static fn($status): bool => (int) $status === registry::STATUS_AGGREGATING));

        $queued = 0;
        $running = 0;
        $workers = 0;
        if ($runs !== []) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($runs), SQL_PARAMS_NAMED, 'r');
            $queued = $DB->count_records_select(
                'local_catquizlab_attempt',
                'runid ' . $insql . ' AND status = :queued',
                $params + ['queued' => attempt_scheduler::STATUS_QUEUED]
            );
            $running = $DB->count_records_select(
                'local_catquizlab_attempt',
                'runid ' . $insql . ' AND status = :running',
                $params + ['running' => attempt_scheduler::STATUS_RUNNING]
            );
            $workers = count(self::lease_owners(array_map('intval', array_keys($runs))));
        }
        // Tasks of the runs a stop would cancel: they end without doing anything afterwards (no task row is deleted).
        $tasks = count(self::task_ids(array_map('intval', $stoppable)));
        $queue = $DB->get_manager()->table_exists('local_catquizlab_execqueue') ? $DB->count_records_select(
            'local_catquizlab_execqueue',
            'experimentid = :experimentid AND state IN (:waiting, :running)',
            ['experimentid' => $experimentid, 'waiting' => execution_queue::WAITING, 'running' => execution_queue::RUNNING]
        ) : 0;

        return [
            'runs'        => count($stoppable),
            'queued'      => $queued,
            'running'     => $running,
            'workers'     => $workers,
            'tasks'       => $tasks,
            'queue'       => $queue,
            'aggregating' => $aggregating,
            'any'         => count($stoppable) + $queued + $running + $tasks + $queue > 0,
        ];
    }

    /**
     * Stop the experiment.
     *
     * Idempotent: a second stop finds nothing left to stop and changes nothing.
     *
     * Takes the claim lock itself: never called by a holder of it (the lock is not reentrant). Not the global stop's
     * mechanism (#194): that one cancels nothing (global_control).
     *
     * @param int $experimentid The experiment.
     * @return array{busy: bool, runs: int, queued: int, running: int, workers: int, tasks: int, queue: int,
     *     aggregating: int} busy: the claim lock was not had, nothing changed.
     */
    public static function stop(int $experimentid): array {
        global $DB;

        // Under the claim lock, or not at all (#194, consolidation): a claim that reads a run as ready while the stop is
        // half done would hand out a sitting of a cancelled run. A stop that cannot have the lock changes nothing and
        // says so — it is asked for again, it does not go on without it.
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', 10);
        if (!$lock) {
            return ['busy' => true, 'runs' => 0, 'queued' => 0, 'running' => 0, 'workers' => 0, 'tasks' => 0,
                'queue' => 0, 'aggregating' => 0];
        }
        $transaction = null;
        try {
            $transaction = $DB->start_delegated_transaction();
            // Read under the lock: the runs this stop changes are exactly those that can still build or hand out work.
            // A run held, finished, failed, aggregating or cancelled before is not touched (no change to all runs).
            $runs = $DB->get_records_menu('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC', 'id, status');
            $stoppable = array_map('intval', array_keys(array_filter(
                $runs,
                static fn($status): bool => in_array((int) $status, self::STOPPABLE, true)
            )));
            $aggregating = count(array_filter(
                $runs,
                static fn($status): bool => (int) $status === registry::STATUS_AGGREGATING
            ));

            // Runs first, so nothing claims from them while their sittings are closed.
            foreach ($stoppable as $runid) {
                run_lifecycle::set_status($runid, registry::STATUS_CANCELLED, self::REASON, ['timemodified' => time()]);
            }

            $owners = $stoppable === [] ? [] : self::lease_owners($stoppable);
            $workers = 0;
            foreach ($owners as $workerid) {
                if (worker_registry::request_stop($workerid)) {
                    $workers++;
                }
            }

            $closed = self::close_sittings($stoppable);

            // No task row is deleted (#194): a setup, planning or dispatch task of a cancelled run finds it cancelled
            // and ends without doing anything (run_orchestrator::setup(), schedule_attempts, dispatch_worker).
            $tasks = self::task_ids($stoppable);

            $queue = execution_queue::forget($experimentid, self::REASON);
            // The evidence of this stop (#194, #186): the runs it cancelled, in the experiment's order record. Its
            // resume continues those, not every cancelled run of the experiment.
            execution_queue::record_stop($experimentid, $stoppable);

            $transaction->allow_commit();
        } catch (\Throwable $e) {
            // Rolled back here, not left open for whoever catches it: a caller that records the failure would
            // otherwise write into the transaction that is about to be thrown away.
            if ($transaction !== null) {
                $transaction->rollback($e);
            }
            throw $e;
        } finally {
            $lock->release();
        }

        run_lifecycle::refresh_experiment_by_id($experimentid);
        foreach ($stoppable as $runid) {
            \local_catquizlab\event\run_aborted::create([
                'objectid' => $runid,
                'context'  => \context_system::instance(),
            ])->trigger();
        }

        return [
            'busy'        => false,
            'runs'        => count($stoppable),
            'queued'      => $closed['queued'],
            'running'     => $closed['running'],
            'workers'     => $workers,
            'tasks'       => count($tasks),
            'queue'       => $queue,
            'aggregating' => $aggregating,
        ];
    }

    /**
     * The texts 0.7.49 to 0.7.64 wrote as the failure of the sittings a stop closed (`history:experimentstopped` in
     * English and German, unchanged since 0.7.49): what the upgrade to 2026111501 recognises them by (#166).
     */
    public const LEGACY_TEXTS = ['experiment stopped by an operator', 'Experiment von Hand gestoppt'];

    /**
     * Close the open sittings of runs, with the stop as their reason.
     *
     * Also for a run its setup was still building when it was stopped: the last setup stage plans sittings, and
     * those must not outlive the stop either. Also for a single run cancelled on its page (#166), which left its
     * sittings queued before.
     *
     * Closed as cancelled, not failed (#166): the reason is the stop's own, in the same words in every language
     * (REASON); the page says it in the reader's.
     *
     * @param int[] $runids The runs.
     * @param string $reason Why, as a code: REASON unless the caller closes them for a reason of its own.
     * @return array{queued: int, running: int} How many of each were closed.
     */
    public static function close_sittings(array $runids, string $reason = self::REASON): array {
        global $DB;

        if ($runids === []) {
            return ['queued' => 0, 'running' => 0];
        }
        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'r');

        // The sittings being played: each closed only while exactly the execution read still holds it (#194) — never a
        // lease of another or a newer execution. Each gets a line in its history: which worker held it, and that it was
        // a stop, not a failure of theirs.
        $running = $DB->get_records_select(
            'local_catquizlab_attempt',
            'runid ' . $insql . ' AND status = :running',
            $params + ['running' => attempt_scheduler::STATUS_RUNNING],
            'id',
            'id, leaseowner, executionid'
        );
        $closedrunning = 0;
        foreach ($running as $attempt) {
            $owner = $attempt->leaseowner === null ? 'leaseowner IS NULL' : 'leaseowner = :owner';
            $DB->execute(
                'UPDATE {local_catquizlab_attempt}
                    SET status = :cancelled, lasterror = :reason, leaseowner = NULL, leaseexpires = 0, timemodified = :now
                  WHERE id = :id AND status = :running AND executionid = :execution AND ' . $owner,
                ['cancelled' => attempt_scheduler::STATUS_CANCELLED, 'reason' => $reason, 'now' => time(),
                    'id' => $attempt->id, 'running' => attempt_scheduler::STATUS_RUNNING,
                    'execution' => (int) $attempt->executionid] + ($attempt->leaseowner === null ? []
                    : ['owner' => $attempt->leaseowner])
            );
            run_revision::bump_attempts((int) $attempt->id);
            if (
                (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $attempt->id])
                    !== attempt_scheduler::STATUS_CANCELLED
            ) {
                continue;
            }
            attempt_history::record((int) $attempt->id, attempt_history::CANCELLED, [
                'workerid'   => $attempt->leaseowner,
                'executionid' => (int) $attempt->executionid,
                'detail'     => get_string('history:experimentstopped', 'local_catquizlab'),
                'reasoncode' => $reason,
            ]);
            $closedrunning++;
        }

        // The waiting ones too, each with its line (AK1: auditable): who decided is the stop, not a worker.
        $queuedids = array_map('intval', $DB->get_fieldset_select(
            'local_catquizlab_attempt',
            'id',
            'runid ' . $insql . ' AND status = :queued',
            $params + ['queued' => attempt_scheduler::STATUS_QUEUED]
        ));
        foreach (array_chunk($queuedids, 500) as $chunk) {
            [$idsql, $idparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'q');
            $DB->execute(
                'UPDATE {local_catquizlab_attempt}
                    SET status = :cancelled, lasterror = :reason, leaseowner = NULL, leaseexpires = 0, timemodified = :now
                  WHERE id ' . $idsql . ' AND status = :queued',
                $idparams + ['cancelled' => attempt_scheduler::STATUS_CANCELLED, 'reason' => $reason, 'now' => time(),
                    'queued' => attempt_scheduler::STATUS_QUEUED]
            );
            run_revision::bump_attempts($chunk);
        }

        attempt_history::record_many(
            $queuedids,
            attempt_history::CANCELLED,
            $reason,
            get_string('history:experimentstopped', 'local_catquizlab')
        );

        return ['queued' => count($queuedids), 'running' => $closedrunning];
    }

    /**
     * Whether a run has been stopped (cancelled) since somebody last looked.
     *
     * @param int $runid The run.
     * @return bool
     */
    public static function is_stopped(int $runid): bool {
        global $DB;

        return (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]) === registry::STATUS_CANCELLED;
    }

    /**
     * The workers holding a sitting of these runs.
     *
     * Whatever the lease's expiry: an expired lease of a worker that is still alive is still a browser in the
     * experiment.
     *
     * @param int[] $runids The runs.
     * @return string[]
     */
    protected static function lease_owners(array $runids): array {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'r');

        return array_values(array_filter(array_map('strval', $DB->get_fieldset_sql(
            'SELECT DISTINCT leaseowner FROM {local_catquizlab_attempt}
              WHERE runid ' . $insql . ' AND status = :running AND leaseowner IS NOT NULL',
            $params + ['running' => attempt_scheduler::STATUS_RUNNING]
        ))));
    }

    /**
     * The ids of the work-building tasks queued for these runs.
     *
     * @param int[] $runids The runs.
     * @return int[]
     */
    protected static function task_ids(array $runids): array {
        global $DB;

        if ($runids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(self::TASKS, SQL_PARAMS_NAMED, 'cls');
        $ids = [];
        foreach ($DB->get_records_select('task_adhoc', 'classname ' . $insql, $params, '', 'id, customdata') as $row) {
            $data = json_decode((string) $row->customdata, true) ?: [];
            if (in_array((int) ($data['runid'] ?? 0), array_map('intval', $runids), true)) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }
}
