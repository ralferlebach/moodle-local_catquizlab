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
 * The one place that decides what state a run is in.
 *
 * The guiding invariant: an experiment may only appear as executed when its
 * runs have been through the real execution path. An expanded sweep is not an
 * execution, a scheduled run is not an attempt, and an attempt without a trace
 * is not a result.
 *
 * Before this class the same decision was made in several places — the web
 * interface, the worker's claim and complete calls, the ad-hoc tasks — and they
 * could disagree. The visible symptom was an experiment marked "Executed" whose
 * runs were all still drafts at 0%: nothing had run, and the interface said the
 * opposite.
 *
 * The transitions:
 *
 *     DRAFT
 *       ↓ start requested
 *     SCHEDULED          run_orchestrator is queued
 *       ↓ provisioning succeeded
 *     READY              persons, test and attempt queue exist
 *       ↓ first attempt claimed
 *     RUNNING
 *       ↓ every attempt reached a terminal state
 *     AGGREGATING        aggregate_results queued exactly once
 *       ↓ aggregation succeeded
 *     FINISHED
 *
 * A mandatory operation that fails for good lands on FAILED; CANCELLED stays
 * separate, because one records a decision and the other a defect.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_lifecycle {
    /**
     * Start a run: check, mark it scheduled, hand it to the orchestrator.
     *
     * The one entry point for starting, used by the web interface and by tasks
     * alike. It deliberately contains no orchestration of its own — that lives
     * in run_orchestrator, and a second copy in the interface would be a second
     * thing to keep in step.
     *
     * @param int $runid The run to start.
     * @param mixed[] $options Passed through to the orchestrator.
     * @param \context|null $context Context for the capability check.
     * @return array{started: bool, reason: string}
     */
    public static function start(int $runid, array $options = [], ?\context $context = null): array {
        run_log::record($runid, run_log::START_REQUESTED);
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        if (!$run) {
            return ['started' => false, 'reason' => 'run-not-found'];
        }

        // Only a run that has not been through the path yet. Re-starting a
        // running one would give it a second attempt queue.
        if ((int) $run->status !== registry::STATUS_DRAFT) {
            return ['started' => false, 'reason' => 'run-not-in-draft'];
        }

        $preflight = preflight::check($context);
        if (!$preflight['ok']) {
            // Not started rather than started-and-silently-stuck: a run queued
            // without an engine or a course sits there looking started.
            return ['started' => false, 'reason' => preflight::summary($preflight)];
        }

        // SCHEDULED and the task that sets the run up are one transition (#186, re-audit 05.12.2026 P03): written in
        // one transaction, so that a run is never SCHEDULED without its setup task, nor a task queued for a run whose
        // status did not change. The status is set only while the run is still a draft (a stop or a second start in
        // between keeps what it set).
        $transaction = $DB->start_delegated_transaction();
        // The admission of the run's setup (#194 AK05): bound to the fence row in this commit. Paused or stopped, the run
        // stays a draft — its intent is the order in the line, carried out after a resume.
        $hold = global_control::admit();
        if ($hold !== '') {
            $transaction->allow_commit();
            return ['started' => false, 'reason' => $hold];
        }
        $from = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
        if ($from !== registry::STATUS_DRAFT) {
            $transaction->allow_commit();
            return ['started' => false, 'reason' => 'run-not-in-draft'];
        }
        // A new setup generation with every start (P03): the task carries it, and a task of an earlier start — left
        // behind by a reset, a stop or a second start — finds another generation (or none) and does nothing.
        $generation = random_string(20);
        $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]), true) ?: [];
        $manifest['lifecycle']['setupgeneration'] = $generation;
        self::update_run((object) [
            'id'           => $runid,
            'status'       => registry::STATUS_SCHEDULED,
            'manifestjson' => json_encode($manifest, JSON_UNESCAPED_SLASHES),
            'timemodified' => time(),
        ], 'start_requested');
        \local_catquizlab\task\orchestrate_run::queue($runid, $options, 0, 0, $generation);
        $transaction->allow_commit();
        self::refresh_experiment($runid);

        return ['started' => true, 'reason' => ''];
    }

    /**
     * Start every draft run of an experiment.
     *
     * @param int $experimentid The experiment.
     * @param mixed[] $options Passed through to the orchestrator.
     * @param \context|null $context Context for the capability check.
     * @return array{started: int, blocked: int, reason: string, later: int}
     */
    public static function start_drafts(int $experimentid, array $options = [], ?\context $context = null): array {
        global $DB;

        $drafts = $DB->count_records('local_catquizlab_run', ['experimentid' => $experimentid,
            'status' => registry::STATUS_DRAFT]);
        if ($drafts === 0) {
            return ['started' => 0, 'blocked' => 0, 'reason' => '', 'later' => 0];
        }
        // A packet of runs here, the rest in the background (#219): each start checks and queues its own setup.
        $chain = mass_chain::begin(run_packets::START_DRAFTS, 'experiment:' . $experimentid, '', ['experimentid' => $experimentid,
            'options' => $options, 'contextid' => $context !== null ? $context->id : 0], 0, $drafts, 'runs');
        $carry = (array) json_decode((string) $chain->carry, true);

        return ['started' => (int) ($carry['started'] ?? 0), 'blocked' => (int) ($carry['blocked'] ?? 0),
            'reason' => (string) ($carry['reason'] ?? ''),
            'later' => $chain->state === mass_chain::RUNNING ? max(0, $drafts - (int) $chain->done) : 0];
    }

    /**
     * Record that provisioning finished, successfully or not.
     *
     * @param int $runid The run.
     * @param bool $ok Whether every mandatory stage succeeded.
     * @param string $reason The failing stage and cause, when it did not.
     * @return void
     */
    public static function provisioned(int $runid, bool $ok, string $reason = ''): void {
        // Stopped while its setup ran (0.7.49): the stop decided this run's state. Setting it ready here put a
        // cancelled run back into play a minute after somebody stopped it.
        if (experiment_stop::is_stopped($runid)) {
            experiment_stop::close_sittings([$runid]);

            return;
        }

        run_log::record(
            $runid,
            $ok ? run_log::PROVISIONING_READY : run_log::RUN_FAILED,
            $reason !== '' ? ['reason' => $reason] : []
        );
        global $DB;

        if (!$ok) {
            self::fail($runid, $reason !== '' ? $reason : 'provisioning-failed');

            return;
        }

        // READY and the work that starts its workers are one transition (#186/#184, re-audit 05.12.2026 P04): its
        // sittings can be played now, and workers are started at once, not at the next scheduled tick (#151 AK8) — never
        // a READY run whose wake-up was lost.
        // Only from the state a setup starts in (P03): a stop, a reset or a second outcome in between is never
        // overwritten by READY — the change is a compare-and-set under the run's row lock.
        $transaction = $DB->start_delegated_transaction();
        $from = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
        if (
            !in_array($from, [registry::STATUS_DRAFT, registry::STATUS_SCHEDULED], true)
            || !self::set_status_if($runid, $from, registry::STATUS_READY, 'provisioned', ['timemodified' => time()])
        ) {
            $transaction->allow_commit();
            run_log::record($runid, run_log::SETUP_SKIPPED, ['why' => 'state changed during setup', 'status' => $from]);

            return;
        }
        \local_catquizlab\task\kick_pipeline::queue_workers('run-ready');
        $transaction->allow_commit();
        // The host's time limit as it applies to this run's attempts, kept with it (P0 "[ENGINE-LIFECYCLE]" AK05).
        host_time_limit::record($runid, 'provisioned');
        self::refresh_experiment($runid);
    }

    /**
     * How many consecutive failures pause a run by themselves.
     *
     * A run whose attempts all fail the same way does not get better by being
     * retried 1600 times. Stopping it early keeps the queue free for work that
     * can succeed and leaves a diagnosable state instead of an exhausted one.
     *
     * @var int
     */
    public const FAILURE_STREAK_LIMIT = circuit_breaker::THRESHOLD;

    /**
     * Hold a run's attempts back, or let them go again.
     *
     * A paused run keeps everything it has: its attempts stay queued and are
     * simply not handed out. Pausing is a decision an operator takes, so it
     * survives until it is taken back.
     *
     * Every change is recorded in the run's log, append-only (#133): when, by
     * whom or what, why, and what it held or released. Setting what is already
     * set records nothing and changes nothing.
     *
     * @param int $runid The run.
     * @param bool $paused Whether it should be paused.
     * @param string $reason Why, when the pause is automatic.
     * @param mixed[] $detail More for the log: cause, counts, who.
     * @return bool Whether anything changed.
     */
    public static function set_paused(int $runid, bool $paused, string $reason = '', array $detail = []): bool {
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        if (!$run) {
            return false;
        }

        $manifest = json_decode((string) $run->manifestjson, true) ?: [];
        if (!empty($manifest['lifecycle']['paused']) === $paused) {
            return false;
        }
        $was = (string) ($manifest['lifecycle']['pausedreason'] ?? '');
        if ($paused) {
            $manifest['lifecycle']['paused'] = true;
            $manifest['lifecycle']['pausedtime'] = time();
            $manifest['lifecycle']['pausedreason'] = $reason;
        } else {
            unset(
                $manifest['lifecycle']['paused'],
                $manifest['lifecycle']['pausedtime'],
                $manifest['lifecycle']['pausedreason']
            );
        }

        $DB->update_record('local_catquizlab_run', (object) [
            'id'           => $runid,
            'manifestjson' => json_encode($manifest, JSON_UNESCAPED_SLASHES),
            'timemodified' => time(),
        ]);
        run_revision::bump($runid);
        run_log::record(
            $runid,
            $paused ? run_log::RUN_AUTOPAUSED : run_log::RUN_RESUMED,
            ['reason' => $paused ? ($reason !== '' ? $reason : 'operator') : 'resumed', 'was' => $was] + $detail
        );

        return true;
    }

    /**
     * Whether a run is holding its attempts back.
     *
     * @param int $runid The run.
     * @return bool
     */
    public static function is_paused(int $runid): bool {
        global $DB;

        $manifest = json_decode(
            (string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]),
            true
        ) ?: [];

        return !empty($manifest['lifecycle']['paused']);
    }

    /**
     * Why a run was paused, when it was paused automatically.
     *
     * @param int $runid The run.
     * @return string
     */
    public static function pause_reason(int $runid): string {
        global $DB;

        $manifest = json_decode(
            (string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]),
            true
        ) ?: [];

        return (string) ($manifest['lifecycle']['pausedreason'] ?? '');
    }

    /**
     * Put a run's sittings that gave up back in the queue.
     *
     * A sitting that failed three times stays failed, and its run never reaches
     * its planned number: "896 of 1000 collected" on a run where the missing
     * hundred will never arrive. Sometimes the cause was transient — a browser
     * that died, a server under load — and the only thing needed is another
     * try. Their counters are cleared, so they get the full three again.
     *
     * @param int $runid The run.
     * @return int How many were requeued.
     */
    public static function requeue_failed(int $runid): int {
        global $DB;

        $failed = $DB->count_records('local_catquizlab_attempt', [
            'runid' => $runid,
            'status' => attempt_scheduler::STATUS_FAILED,
        ]);
        if ($failed === 0) {
            return 0;
        }

        // Their diagnosis first, each sitting's own, kept in its history before it is cleared. A packet at a time (#219): one
        // read, one update and one insert whatever their number; beyond one packet the background goes on.
        mass_chain::begin(sitting_packets::REQUEUE, 'run:' . $runid, '', ['runids' => [$runid]], $runid, $failed);

        // The run has work again, so it may not stay finished.
        self::reopen_for_work($runid);

        run_log::record($runid, run_log::RUN_RESUMED, ['requeued' => $failed]);

        return $failed;
    }

    /**
     * Make a run hand out work again after sittings were put back.
     *
     * From every state a run reaches once it has run out of work: finished,
     * failed — and aggregating, which is where it goes the moment the last
     * sitting ends. Reopened from that state only, a requeued sitting waited
     * for ever, because an aggregating run hands out nothing.
     *
     * @param int $runid The run.
     * @return void
     */
    public static function reopen_for_work(int $runid): void {
        global $DB;

        $status = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
        if (in_array($status, [registry::STATUS_FINISHED, registry::STATUS_FAILED, registry::STATUS_AGGREGATING], true)) {
            // Not a run that was never set up (#186 AK02): there is no work of it to reopen.
            if ($status === registry::STATUS_FAILED && !setup_evidence::is_complete($runid)) {
                return;
            }
            self::set_status($runid, registry::STATUS_READY, 'reopened_for_work');
        }
        // Sittings put back are work now (#186 AK03, re-audit 05.12.2026 §2.1; found by the #179 time-limit E2E on
        // 07.12.2026: a sitting put back after a recovery decision waited for the next five-minute tick): the workers'
        // dispatch is asked for at once, not left to the maintenance tick. Deduplicated while one is pending.
        \local_catquizlab\task\kick_pipeline::queue_workers('sittings-put-back');
    }

    /** @var int Retries after which a sitting that keeps failing is left alone. */
    public const MAX_FUTILE_RETRIES = 3;

    /**
     * The incomplete sittings of a run: failed, being played on a lease that has run out, or waiting out a delay.
     *
     * @param int $runid The run.
     * @return array<int, \stdClass> id, status and lasterror.
     */
    public static function incomplete(int $runid): array {
        global $DB;

        $now = time();

        return $DB->get_records_select(
            'local_catquizlab_attempt',
            'runid = :runid AND (status = :failed
                OR (status = :running AND leaseexpires < :now1)
                OR (status = :queued AND nextruntime > :now2))',
            [
                'runid'   => $runid,
                'failed'  => attempt_scheduler::STATUS_FAILED,
                'running' => attempt_scheduler::STATUS_RUNNING,
                'queued'  => attempt_scheduler::STATUS_QUEUED,
                'now1'    => $now,
                'now2'    => $now,
            ],
            'id ASC',
            'id, status, lasterror'
        );
    }

    /**
     * Put every incomplete sitting of a run back, and leave the finished ones.
     *
     * Incomplete means failed, being played on an expired lease, or waiting
     * out a retry delay. Collected sittings are not touched — their results
     * are the experiment. A sitting that has already been put back and failed
     * again three times is left where it is: the failure is deterministic, and
     * requeueing it would only turn a bulk action into an endless loop. It can
     * still be retried on its own, deliberately.
     *
     * @param int $runid The run.
     * @return array{requeued: int, released: int, hurried: int, skipped: int}
     */
    public static function requeue_incomplete(int $runid): array {
        global $DB;

        $now = time();
        $done = ['requeued' => 0, 'released' => 0, 'hurried' => 0, 'skipped' => 0];

        foreach (self::incomplete($runid) as $row) {
            $status = (int) $row->status;

            if ($status === attempt_scheduler::STATUS_QUEUED) {
                // Waiting out a delay: brought forward, nothing else changes.
                $DB->set_field('local_catquizlab_attempt', 'nextruntime', 0, ['id' => $row->id]);
                $done['hurried']++;
                continue;
            }

            if (attempt_history::futile_retries((int) $row->id) >= self::MAX_FUTILE_RETRIES) {
                $done['skipped']++;
                continue;
            }

            attempt_history::record((int) $row->id, attempt_history::REQUEUED, [
                'detail' => $status === attempt_scheduler::STATUS_RUNNING
                    ? get_string('attempt:leaseexpired', 'local_catquizlab')
                    : (string) $row->lasterror,
            ]);
            $DB->update_record('local_catquizlab_attempt', (object) [
                'id' => $row->id,
                'status' => attempt_scheduler::STATUS_QUEUED,
                'tries' => 0, 'nextruntime' => 0, 'lasterror' => null,
                'leaseowner' => null, 'leaseexpires' => 0, 'timemodified' => $now,
            ]);
            run_revision::bump($runid);
            $done[$status === attempt_scheduler::STATUS_RUNNING ? 'released' : 'requeued']++;
        }

        if ($done['requeued'] + $done['released'] > 0) {
            self::reopen_for_work($runid);
            run_log::record($runid, run_log::RUN_RESUMED, $done);
        }

        return $done;
    }

    /**
     * Whether a run holds every sitting it was planned with.
     *
     * The one rule for "complete", used wherever completeness is shown or
     * decided: every planned sitting collected, none failed, none still open.
     * A run can be finished — nothing left to play — and still not be
     * complete; the results say so rather than presenting a smaller sample
     * as the designed one.
     *
     * @param int $runid The run.
     * @return bool
     */
    public static function is_complete(int $runid): bool {
        $counts = self::attempt_counts($runid);

        return $counts['total'] > 0
            && $counts['collected'] === $counts['total']
            && $counts['failed'] === 0
            && $counts['open'] === 0;
    }

    /**
     * Stop a run that is failing the same way over and over.
     *
     * Delegates to the circuit breaker, which is the one place that decides
     * this. Two implementations of "ten failures in a row" existed for a
     * release: this one, reached by the worker's completion report, paused the
     * run; the newer one, reached by the scheduler's retry path, held it as
     * failed with the cause. The worker path is the one that fires in
     * practice, so the newer behaviour never showed up where it mattered.
     *
     * @param int $runid The run.
     * @return bool Whether this call tripped the breaker.
     */
    public static function check_failure_streak(int $runid): bool {
        return (bool) circuit_breaker::check($runid)['tripped'];
    }

    /**
     * Move a run to RUNNING when a worker claims its first attempt.
     *
     * Idempotent: later claims of the same run change nothing, and a run that
     * has moved past RUNNING is never pulled back.
     *
     * @param int $runid The run whose attempt was claimed.
     * @return bool Whether the status changed.
     */
    public static function attempt_claimed(int $runid): bool {
        global $DB;

        // One conditional UPDATE rather than a read followed by a write. Two
        // workers claiming the first two attempts of the same run reach this at
        // the same moment, and a read-then-write lets both believe they made
        // the transition — the second then repeats the side effects of the
        // first. The database decides here instead.
        //
        // READY only: a scheduled run has not finished provisioning, and the
        // claim refuses its attempts anyway (see is_runnable()). Accepting it
        // here would let a run skip the state that says its pool was checked.
        // The answer this returns is "did this call move the run", not "is the
        // run running" — a later claim on the same run must not report that it
        // made a transition that had already happened, or the caller repeats
        // whatever it does on a first claim.
        $status = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
        if ($status !== registry::STATUS_READY) {
            return false;
        }

        // Conditional even so: callers hold a transaction that serialises the
        // claims, and the condition is what keeps that true if one ever does
        // not. An UPDATE that matches nothing is not an error here.
        self::set_status_if(
            $runid,
            registry::STATUS_READY,
            registry::STATUS_RUNNING,
            'first_sitting_claimed',
            ['timemodified' => time()]
        );

        self::refresh_experiment($runid);

        return true;
    }

    /**
     * React to an attempt reaching a terminal state.
     *
     * Called after every completion, successful or not. While any attempt is
     * still queued or running there is nothing to decide; once none is, the run
     * either goes to AGGREGATING or, if nothing usable came out of it, to
     * FAILED.
     *
     * @param int $runid The run the attempt belongs to.
     * @return string|null The new status name, or null when the run stays put.
     */
    public static function attempt_finished(int $runid): ?string {
        global $DB;

        // Sittings approved to be measured again are not all back yet (#215). Asked first: one put back between the two
        // questions is open, one that is not is still approved.
        if (remeasure::waiting($runid)) {
            return null;
        }
        if (self::has_open_attempts($runid)) {
            return null;
        }
        if (mass_chain::open_for_run($runid)) {
            // Sittings are still being put back (#219): those that are over so far are not all.
            return null;
        }

        $status = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
        if (registry::is_terminal($status) || $status === registry::STATUS_AGGREGATING) {
            // Already decided. Completion callbacks can arrive more than once —
            // a retried worker, a re-collected attempt — and the decision must
            // not be taken twice.
            return null;
        }

        $counts = self::attempt_counts($runid);
        if ($counts['collected'] === 0) {
            self::fail($runid, 'no-attempt-produced-a-trace');

            return 'failed';
        }

        // AGGREGATING and its aggregation task are one transition (#186, re-audit 05.12.2026 P05): written in one
        // transaction, so that no run waits in AGGREGATING without the task that ends it. Exactly once: the guard above
        // means a second caller finds the run already in AGGREGATING and returns before reaching this line.
        // A compare-and-set from the status read above (re-audit 05.12.2026 P05): of two last reports, one makes the
        // change and queues the one task; the other changes nothing. The task carries a fresh aggregation generation,
        // so that a task of an earlier aggregation — before a reset or a reopening — never aggregates this one.
        $transaction = $DB->start_delegated_transaction();
        if (!self::set_status_if($runid, $status, registry::STATUS_AGGREGATING, 'all_sittings_done')) {
            $transaction->allow_commit();

            return null;
        }
        $generation = random_string(20);
        $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]), true) ?: [];
        $manifest['lifecycle']['aggregationgeneration'] = $generation;
        $DB->set_field('local_catquizlab_run', 'manifestjson', json_encode($manifest, JSON_UNESCAPED_SLASHES), ['id' => $runid]);
        run_revision::bump($runid);
        \local_catquizlab\task\aggregate_results::queue($runid, null, $generation);
        $transaction->allow_commit();
        self::refresh_experiment($runid);

        return 'aggregating';
    }

    /**
     * Record that aggregation finished a run.
     *
     * @param int $runid The run.
     * @param bool $ok Whether aggregation succeeded.
     * @param string $reason The failure reason, when it did not.
     * @param bool $notify Whether this call hands the line on when the experiment is finished; the aggregation task
     *     does that itself after its run lock is released (P05).
     * @return void
     */
    public static function aggregated(int $runid, bool $ok = true, string $reason = '', bool $notify = true): void {
        run_log::record(
            $runid,
            $ok ? run_log::RUN_FINISHED : run_log::RUN_FAILED,
            $reason !== '' ? ['reason' => $reason] : []
        );
        global $DB;

        if (!$ok) {
            self::fail($runid, $reason !== '' ? $reason : 'aggregation-failed');

            return;
        }

        self::set_status($runid, registry::STATUS_FINISHED, 'aggregated');
        $DB->set_field('local_catquizlab_run', 'timemodified', time(), ['id' => $runid]);
        self::refresh_experiment($runid);
        // Finished: its observations are made once, in the background (#199 AK04); queued once for the experiment.
        \local_catquizlab\task\build_snapshots::queue((int) $DB->get_field(
            'local_catquizlab_run',
            'experimentid',
            ['id' => $runid]
        ));
        // The experiment's last run: its place in the line is closed and the next one begins at once, not at the next
        // scheduled tick (#151 AK12).
        if ($notify) {
            self::hand_on_if_finished($runid);
        }
    }

    /**
     * Hand the line on when a run's experiment is finished: the line closes its entry and gives the next one its turn
     * at once, not at the next scheduled tick (#151 AK12, #186 re-audit 05.12.2026 P05).
     *
     * @param int $runid The run that just ended.
     * @return bool Whether the experiment was finished and the line was asked to move.
     */
    public static function hand_on_if_finished(int $runid): bool {
        global $DB;

        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]);
        if ($experimentid <= 0 || experiment_runner::state($experimentid)['state'] !== experiment_runner::STATE_FINISHED) {
            return false;
        }
        execution_queue::advance_now('experiment-finished');

        return true;
    }

    /**
     * Put a run into its failed state with a stated reason.
     *
     * @param int $runid The run.
     * @param string $reason A short, diagnosable reason.
     * @return void
     */
    public static function fail(int $runid, string $reason): void {
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        if (!$run) {
            return;
        }

        // The reason travels in the manifest, where a later reader looks for
        // what a run did. A status without a reason forces the next person to
        // reconstruct it from logs that may no longer exist.
        $manifest = json_decode((string) $run->manifestjson, true) ?: [];
        $manifest['lifecycle']['failedreason'] = $reason;
        $manifest['lifecycle']['failedtime'] = time();

        // The counts behind the verdict, so the interface can show what was
        // found rather than only that something was wrong.
        if (str_contains($reason, 'cat-not-ready')) {
            $readiness = cat_readiness::check($runid);
            $manifest['lifecycle']['readinessfacts'] = $readiness['facts'];
        }

        self::update_run((object) [
            'id'           => $runid,
            'status'       => registry::STATUS_FAILED,
            'manifestjson' => json_encode($manifest, JSON_UNESCAPED_SLASHES),
            'timemodified' => time(),
        ], 'failed: ' . $reason);

        run_log::record($runid, run_log::RUN_FAILED, ['reason' => $reason]);

        // A failed run must not leave work behind. Its queued attempts are
        // closed rather than deleted: the history of what was planned is worth
        // keeping, and a worker playing attempts of a run that already failed
        // is worse than no check at all.
        self::close_open_attempts($runid, $reason);

        self::refresh_experiment($runid);
    }

    /**
     * Close the attempts of a run that will not run.
     *
     * Queued attempts become failed with the run's reason; running ones are
     * left to their worker, which will report back and find the run terminal.
     *
     * @param int $runid The run.
     * @param string $reason Why the run failed.
     * @return int How many attempts were closed.
     */
    public static function close_open_attempts(int $runid, string $reason = ''): int {
        global $DB;

        $queued = $DB->get_records('local_catquizlab_attempt', [
            'runid'  => $runid,
            'status' => attempt_scheduler::STATUS_QUEUED,
        ], '', 'id');

        foreach ($queued as $attempt) {
            $DB->update_record('local_catquizlab_attempt', (object) [
                'id'           => $attempt->id,
                'status'       => attempt_scheduler::STATUS_FAILED,
                'lasterror'    => \core_text::substr(get_string('history:runfailed', 'local_catquizlab', $reason), 0, 1000),
                'leaseowner'   => null,
                'leaseexpires' => 0,
                'timemodified' => time(),
            ]);
            run_revision::bump_attempts((int) $attempt->id);
        }

        return count($queued);
    }

    /**
     * Run the provisioning of a scheduled run now, in this request.
     *
     * The orchestrator task normally does this, and a run can wait for it
     * indefinitely: the ad-hoc task may never have been queued, or was queued
     * while cron was not running. From the outside that is indistinguishable
     * from work in progress — "Scheduled, 0%", workers idle beside it.
     *
     * This does not set READY directly, and must not: READY means provisioning
     * succeeded and the pool was checked. It runs the same orchestrator the task
     * would have run, and lets it reach whatever conclusion it reaches.
     *
     * @param int $runid The run to provision.
     * @return array{ok: bool, reason: string, stage: string, later: bool} later: its task goes on with it;
     *     stage: where its setup failed ('' when it did not, or failed before its stages).
     */
    public static function provision_now(int $runid): array {
        global $DB;

        $status = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
        if ($status !== registry::STATUS_SCHEDULED) {
            return ['ok' => false, 'reason' => 'run-not-scheduled', 'stage' => '', 'later' => false];
        }

        // The run's own generation (P03): the result is published under the setup lock, as by its task.
        $result = run_orchestrator::setup($runid, [], self::setup_generation($runid));

        // Set up by another process at the same time: not this call's to judge (#116).
        if (empty($result['concurrent']) && empty($result['published'])) {
            self::provisioned($runid, !empty($result['ok']), (string) ($result['reason'] ?? ''));
        }
        if (!empty($result['waits']) || !empty($result['partial'])) {
            // No share of the site's capacity free (#218), or one packet done (#219): the run's own task goes on.
            experiment_continue::ensure_setup_task($runid);
        }

        return [
            'ok'     => !empty($result['ok']),
            'reason' => (string) ($result['reason'] ?? ''),
            'stage'  => (string) ($result['failedstage'] ?? ''),
            'later'  => !empty($result['waits']) || !empty($result['partial']),
        ];
    }

    /**
     * What resetting this run would remove, before it removes it.
     *
     * @param int $runid The run.
     * @return array{ok: bool, counts: array<mixed>, keeps: string[]}
     */
    public static function preview_reset(int $runid): array {
        global $DB;

        $counts = [];
        $tables = [
            'local_catquizlab_attempt'  => 'attempts',
            'local_catquizlab_person'   => 'people',
            'local_catquizlab_item'     => 'items',
            'local_catquizlab_scalemap' => 'scales',
            'local_catquizlab_result'   => 'results',
            'local_catquizlab_twinclaim' => 'twinclaims',
            'local_catquizlab_attemptlog' => 'history',
            'local_catquizlab_remeasure' => 'remeasured',
        ];

        foreach ($tables as $table => $label) {
            if ($DB->get_manager()->table_exists($table)) {
                $counts[$label] = $DB->count_records($table, ['runid' => $runid]);
            }
        }

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        if ($run && (int) $run->testcmid > 0) {
            $counts['activities'] = 1;
        }

        if ($DB->get_manager()->table_exists('local_catquizlab_item')) {
            $counts['questions'] = $DB->count_records_select(
                'local_catquizlab_item',
                'runid = ? AND questionid > 0',
                [$runid]
            );
        }

        $counts['tasks'] = self::queued_tasks_for($runid);

        // The same condition the reset itself applies, not a stricter one: a
        // preview that refuses what the action would allow teaches people to
        // ignore the preview.
        $status = $run ? (int) $run->status : 0;
        $blocked = $status === registry::STATUS_RUNNING && self::has_open_attempts($runid);

        // The log is the exception, on purpose: what went wrong last time is
        // what somebody needs while looking at the next attempt.
        return [
            'ok'     => !$blocked,
            'counts' => array_filter($counts),
            'keeps'  => ['log', 'cellkey', 'seed'],
        ];
    }

    /**
     * How many of this plugin's tasks are queued for a run.
     *
     * @param int $runid The run.
     * @return int
     */
    protected static function queued_tasks_for(int $runid): int {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal(task_overview::ADHOC, SQL_PARAMS_NAMED, 'cls');

        $count = 0;
        foreach ($DB->get_records_select('task_adhoc', 'classname ' . $insql, $params) as $row) {
            $data = json_decode((string) $row->customdata, true) ?: [];
            if ((int) ($data['runid'] ?? 0) === $runid) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The confirmation text for a reset, naming what would go.
     *
     * @param int $runid The run.
     * @param string $component For the strings.
     * @return string
     */
    public static function reset_preview_message(int $runid, string $component): string {
        $preview = self::preview_reset($runid);

        return get_string('run:confirmreset', $component, $runid)
            . \html_writer::tag('p', purger::counts_line($preview['counts']), ['class' => 'mt-2'])
            . \html_writer::tag('p', get_string('run:resetkeeps', $component), ['class' => 'small text-muted']);
    }

    /**
     * Reset a run and start it again, as one action.
     *
     * The two halves were always done together and never as one thing, so a
     * reset that succeeded and a start that was forgotten looked exactly like a
     * run nobody had touched.
     *
     * @param int $runid The run.
     * @return array{ok: bool, removed: array<mixed>, reason: string, restarted: bool, message?: string}
     */
    public static function reset_and_rerun(int $runid): array {
        $reset = self::reset($runid);
        if (empty($reset['ok'])) {
            return $reset + ['restarted' => false];
        }

        $start = self::start($runid);

        // The start() call reports 'started', not 'ok'. Reading the wrong key made every
        // successful restart report as a failure — and the run had in fact
        // restarted, so the message and the database disagreed.
        return [
            'ok'        => !empty($start['started']),
            'removed'   => $reset['removed'],
            'reason'    => (string) ($start['reason'] ?? ''),
            'restarted' => !empty($start['started']),
        ];
    }


    /**
     * Put a run back to draft, clearing what provisioning created.
     *
     * Re-checking suits a run whose cause was fixed outside it — a pool
     * enlarged, an engine installed. This is for the other case: a run that is
     * wrong in itself, or stuck in a state nothing moves it out of. Reproducing
     * it makes a second run and leaves the first sitting there; this returns
     * the one that exists to the state it started in.
     *
     * What is removed is what provisioning made: attempts, people, the scale
     * map, the item records. What is kept is the run, its cell and its seed —
     * the identity of the experiment condition, which is the point of a run.
     *
     * Engine-side objects are deliberately left alone. Deleting scales and
     * questions from under an engine that may be mid-attempt is a much bigger
     * promise than this needs to make, and re-provisioning reuses them.
     *
     * @param int $runid The run to reset.
     * @return array{ok: bool, removed: array<mixed>, reason: string, message?: string}
     */
    public static function reset(int $runid): array {
        // Destructive, and the start of a new setup (#194): not while all execution is paused, stopped or resuming.
        if (!global_control::allows_new_work()) {
            return ['ok' => false, 'removed' => [], 'reason' => global_control::hold_reason()];
        }
        // A reset shares the setup lock (P03): a setup that is still building the run is not taken apart under it,
        // and a setup task that runs after the reset finds the run a draft without its generation and does nothing.
        // A lock not obtained is not taken as leave to go on.
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_setup')->get_lock('run_' . $runid, 10);
        if (!$lock) {
            return ['ok' => false, 'removed' => [], 'reason' => 'run-is-being-set-up'];
        }
        try {
            return self::reset_locked($runid);
        } finally {
            $lock->release();
        }
    }

    /**
     * Reset a run to a draft, under its setup lock.
     *
     * @param int $runid The run.
     * @return array{ok: bool, removed: array<mixed>, reason: string, message?: string}
     */
    protected static function reset_locked(int $runid): array {
        global $DB;

        // A new execution attempt rather than a clean slate: the log of what
        // went wrong last time is exactly what somebody needs while looking at
        // this one, and the number is what keeps the two apart.
        run_log::new_attempt($runid, get_string('history:resettodraft', 'local_catquizlab'));

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        if (!$run) {
            return ['ok' => false, 'removed' => [], 'reason' => 'run-not-found'];
        }

        if ((int) $run->status === registry::STATUS_RUNNING && self::has_open_attempts($runid)) {
            // A worker is playing one of these right now. Resetting underneath
            // it would strand the claim it holds, which is the failure the
            // whole lease mechanism exists to prevent.
            return ['ok' => false, 'removed' => [], 'reason' => 'run-is-being-played'];
        }

        // The engine objects go with the lab rows. Clearing the scale map while
        // leaving the scales behind loses the record of which scales belonged
        // to this run — and an engine object nobody owns is not a leftover, it
        // is a scale a later selection can still find.
        // The same end state as a deep deletion (#161 AK3): the run's footprint in the engine and its activity is
        // taken first and checked after; a failing activity deletion or anything left or lost keeps the lab rows,
        // which are what leads to those engine rows, and says so.
        $before = engine_footprint::of_run($runid);
        try {
            $removed = purger::delete_engine_objects($runid);
            $check = engine_footprint::check($before);
            if (!$check['ok']) {
                throw new purge_incomplete($runid, $check);
            }
        } catch (purge_incomplete $e) {
            run_log::record($runid, run_log::STAGE_FAILED, ['reason' => 'engine-incomplete',
                'message' => \core_text::substr($e->getMessage(), 0, 1000)], 'reset');
            return ['ok' => false, 'removed' => [], 'reason' => 'engine-incomplete', 'message' => $e->getMessage()];
        }

        // Its queued tasks too: one that wakes up to provision a run that has
        // been reset would provision it a second time.
        $removed['tasks'] = purger::kill_tasks($runid);

        foreach (
            [
            'local_catquizlab_attempt'   => 'attempts',
            'local_catquizlab_person'    => 'people',
            'local_catquizlab_item'      => 'items',
            'local_catquizlab_scalemap'  => 'scales',
            'local_catquizlab_result'    => 'results',
            // The twins' claims point at the persons removed above: kept, a provisioning after the reset found each
            // twin "provisioned before" and stored no person for it (found by the acceptance inventory, 18.11.2026).
            'local_catquizlab_twinclaim' => 'twinclaims',
            // The history of sittings that no longer exist (the inventory found 8 such rows).
            'local_catquizlab_attemptlog' => 'history',
            'local_catquizlab_remeasure' => 'remeasured',
            ] as $table => $label
        ) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            $count = $DB->count_records($table, ['runid' => $runid]);
            if ($count > 0) {
                $DB->delete_records($table, ['runid' => $runid]);
                $removed[$label] = $count;
            }
        }

        // The manifest keeps its configuration and loses its history: the cell
        // definition is what makes this run this run, the failure reason
        // describes an attempt at it that no longer exists.
        $manifest = json_decode((string) $run->manifestjson, true) ?: [];
        // A Continue's mark survives the reset it asked for (#186 AK03): set before the reset, it says "start this draft"
        // even when the process dies between the reset and the start.
        $continued = $manifest['lifecycle'][experiment_continue::MARK] ?? null;
        // The whole lifecycle goes, its setup and aggregation generations with it (P03/P05): no task of the run's
        // earlier start may set up or aggregate what comes after the reset.
        unset($manifest['lifecycle']);
        if ($continued !== null) {
            $manifest['lifecycle'][experiment_continue::MARK] = $continued;
        }

        self::update_run((object) [
            'id'           => $runid,
            'status'       => registry::STATUS_DRAFT,
            'testcmid'     => 0,
            'testinstance' => null,
            'sectionid'    => 0,
            'manifestjson' => json_encode($manifest, JSON_UNESCAPED_SLASHES),
            'timemodified' => time(),
        ], 'reset');

        self::refresh_experiment($runid);

        return ['ok' => true, 'removed' => $removed, 'reason' => ''];
    }

    /**
     * Check a failed run again, and put it back if it can run now.
     *
     * A run that failed readiness because a pool was too small is not broken
     * for ever — the pool can be enlarged, a budget corrected, an engine
     * installed. Without this the only way back was to reproduce the run, which
     * loses the identity of the one that failed and makes the experiment's
     * history harder to read than it needs to be.
     *
     * @param int $runid The run to re-check.
     * @return array{ok: bool, reason: string, requeued: int}
     */
    public static function recheck(int $runid): array {
        run_log::record($runid, run_log::RECHECKED);
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        if (!$run || (int) $run->status !== registry::STATUS_FAILED) {
            return ['ok' => false, 'reason' => 'run-not-failed', 'requeued' => 0];
        }
        // A setup that failed is not re-checked into "ready" (#186 AK02): what it did not build is still not there.
        $evidence = setup_evidence::of_run($runid);
        if ($evidence['missing'] !== []) {
            return ['ok' => false, 'reason' => setup_evidence::REASON_INCOMPLETE . ': '
                . implode(', ', $evidence['missing']), 'requeued' => 0];
        }

        $readiness = cat_readiness::check($runid);
        if (!$readiness['ok']) {
            // Recorded again: the reason may have changed even when the verdict
            // has not, and the older one is no longer true.
            self::fail($runid, 'cat-not-ready: ' . cat_readiness::summary($readiness));

            return ['ok' => false, 'reason' => cat_readiness::summary($readiness), 'requeued' => 0];
        }

        // Attempts that were closed when the run failed go back into the queue.
        // Ones that genuinely failed while being played keep their history:
        // only the ones this plugin closed are reopened.
        $reopened = 0;
        foreach (
            $DB->get_records_select(
                'local_catquizlab_attempt',
                'runid = :runid AND status = :status AND ' . $DB->sql_like('lasterror', ':pattern'),
                ['runid' => $runid, 'status' => attempt_scheduler::STATUS_FAILED, 'pattern' => 'run failed:%'],
                '',
                'id'
            ) as $attempt
        ) {
            $DB->update_record('local_catquizlab_attempt', (object) [
                'id'           => $attempt->id,
                'status'       => attempt_scheduler::STATUS_QUEUED,
                'tries'        => 0,
                'nextruntime'  => 0,
                'lasterror'    => null,
                'timemodified' => time(),
            ]);
            run_revision::bump_attempts((int) $attempt->id);
            $reopened++;
        }

        $manifest = json_decode((string) $run->manifestjson, true) ?: [];
        unset(
            $manifest['lifecycle']['failedreason'],
            $manifest['lifecycle']['failedtime'],
            $manifest['lifecycle']['readinessfacts']
        );

        self::update_run((object) [
            'id'           => $runid,
            'status'       => registry::STATUS_READY,
            'manifestjson' => json_encode($manifest, JSON_UNESCAPED_SLASHES),
            'timemodified' => time(),
        ], 'rechecked');
        self::refresh_experiment($runid);

        return ['ok' => true, 'reason' => '', 'requeued' => $reopened];
    }

    /**
     * Why a run failed, and what the readiness check counted.
     *
     * Recorded at failure time and never read until now: a run said FAILED and
     * the reason sat in its manifest, where only somebody with database access
     * would find it. The facts are carried alongside because "not ready" is not
     * actionable and "2 usable items against a minimum of 4" is.
     *
     * @param int $runid The run.
     * @return array{reason: string, time: int, facts: array<mixed>}
     */
    public static function failure_details(int $runid): array {
        global $DB;

        $manifest = json_decode(
            (string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]),
            true
        ) ?: [];

        $lifecycle = $manifest['lifecycle'] ?? [];

        return [
            'reason' => (string) ($lifecycle['failedreason'] ?? ''),
            'time'   => (int) ($lifecycle['failedtime'] ?? 0),
            'facts'  => (array) ($lifecycle['readinessfacts'] ?? []),
        ];
    }

    /**
     * Whether a run is in a state that may hand out work.
     *
     * @param int $runid The run.
     * @return bool
     */
    public static function is_runnable(int $runid): bool {
        global $DB;

        $status = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);

        if (!in_array($status, [registry::STATUS_READY, registry::STATUS_RUNNING], true)) {
            // A scheduled run has not been provisioned yet, and everything past
            // RUNNING is either aggregating or finished.
            return false;
        }

        // A run owning several scale generations hands out nothing. Its items
        // were materialised into one of them and which one is not knowable from
        // the map, so an attempt played now draws from a tree that may be the
        // wrong one — and a wrong answer nobody can detect is worse than no
        // answer.
        return !scale_inventory::recovery_required($runid);
    }

    /**
     * Whether a run still has attempts that could change its outcome.
     *
     * @param int $runid The run.
     * @return bool
     */
    public static function has_open_attempts(int $runid): bool {
        global $DB;

        // A sitting waiting for its trace is open: the run is not done while it may still be collected (#138).
        [$insql, $params] = $DB->get_in_or_equal([
            attempt_scheduler::STATUS_QUEUED,
            attempt_scheduler::STATUS_RUNNING,
            attempt_scheduler::STATUS_TRACEPENDING,
        ], SQL_PARAMS_NAMED, 'st');
        $params['runid'] = $runid;

        return $DB->record_exists_select(
            'local_catquizlab_attempt',
            'runid = :runid AND status ' . $insql,
            $params
        );
    }

    /**
     * How a run's attempts are distributed across the states that matter.
     *
     * @param int $runid The run.
     * @return array{total: int, open: int, collected: int, failed: int, cancelled: int}
     */
    public static function attempt_counts(int $runid): array {
        global $DB;

        $rows = $DB->get_records_sql(
            'SELECT status, COUNT(*) AS n
               FROM {local_catquizlab_attempt}
              WHERE runid = :runid
           GROUP BY status',
            ['runid' => $runid]
        );

        $counts = ['total' => 0, 'open' => 0, 'collected' => 0, 'failed' => 0, 'cancelled' => 0];
        foreach ($rows as $row) {
            $n = (int) $row->n;
            $counts['total'] += $n;
            switch ((int) $row->status) {
                case attempt_scheduler::STATUS_QUEUED:
                case attempt_scheduler::STATUS_RUNNING:
                case attempt_scheduler::STATUS_TRACEPENDING:
                    $counts['open'] += $n;
                    break;
                case attempt_scheduler::STATUS_COLLECTED:
                case attempt_scheduler::STATUS_VALIDATED:
                    $counts['collected'] += $n;
                    break;
                case attempt_scheduler::STATUS_CANCELLED:
                    // Closed by an operator (#166): not a failure of the run.
                    $counts['cancelled'] += $n;
                    break;
                default:
                    $counts['failed'] += $n;
            }
        }

        return $counts;
    }

    /**
     * The experiment status implied by the states of its runs.
     *
     * Derived rather than stored, so the two can never contradict each other.
     * The rule that matters: while every run is still a draft, the experiment
     * has not been executed, however many runs the sweep created.
     *
     * @param int $experimentid The experiment.
     * @return int One of experiment_service's status constants.
     */
    public static function experiment_status(int $experimentid): int {
        global $DB;

        $rows = $DB->get_records_sql(
            'SELECT status, COUNT(*) AS n
               FROM {local_catquizlab_run}
              WHERE experimentid = :id
           GROUP BY status',
            ['id' => $experimentid]
        );

        if (!$rows) {
            // No runs at all: the experiment is whatever validation made it.
            $current = (int) $DB->get_field('local_catquizlab_experiment', 'status', ['id' => $experimentid]);

            return in_array($current, [
                experiment_service::STATUS_DRAFT,
                experiment_service::STATUS_VALIDATED,
            ], true) ? $current : experiment_service::STATUS_DRAFT;
        }

        $byrunstatus = [];
        $total = 0;
        foreach ($rows as $row) {
            $byrunstatus[(int) $row->status] = (int) $row->n;
            $total += (int) $row->n;
        }

        $draft = $byrunstatus[registry::STATUS_DRAFT] ?? 0;
        $finished = $byrunstatus[registry::STATUS_FINISHED] ?? 0;
        $failed = $byrunstatus[registry::STATUS_FAILED] ?? 0;
        $cancelled = $byrunstatus[registry::STATUS_CANCELLED] ?? 0;

        // Runs exist but none has left the draft state: the sweep was expanded,
        // nothing was executed. This is the case that used to read "Executed".
        if ($draft === $total) {
            return experiment_service::STATUS_EXPANDED;
        }

        if ($finished + $failed + $cancelled === $total) {
            return $finished > 0 ? experiment_service::STATUS_EXECUTED : experiment_service::STATUS_FAILED;
        }

        return experiment_service::STATUS_RUNNING;
    }

    /**
     * Write the derived experiment status back, for listings that read it.
     *
     * @param int $runid A run of the experiment to refresh.
     * @return void
     */
    public static function refresh_experiment(int $runid): void {
        global $DB;

        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]);
        if ($experimentid <= 0) {
            return;
        }

        self::refresh_experiment_by_id($experimentid);
    }

    /**
     * Write the derived experiment status back.
     *
     * @param int $experimentid The experiment.
     * @return void
     */
    public static function refresh_experiment_by_id(int $experimentid): void {
        global $DB;

        $status = self::experiment_status($experimentid);
        $current = (int) $DB->get_field('local_catquizlab_experiment', 'status', ['id' => $experimentid]);
        if ($status === $current) {
            return;
        }

        $DB->update_record('local_catquizlab_experiment', (object) [
            'id'           => $experimentid,
            'status'       => $status,
            'timemodified' => time(),
        ]);
    }

    /**
     * A new run with exactly the configuration of an existing one (#96).
     *
     * The run's manifest, with the definition that was in force for it —
     * strategy, model, every effective budget — is copied as it is: the new
     * run is provisioned from that, not from the experiment as it reads now,
     * which may have changed since. Same seeds; a new id; it says which run it
     * reproduces.
     *
     * @param int $runid The run to reproduce.
     * @return int The new run's id.
     */
    public static function reproduce(int $runid): int {
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], '*', MUST_EXIST);
        $now = time();
        $copy = (array) $run;
        unset($copy['id']);
        $copy['status'] = registry::STATUS_DRAFT;
        // The new run says which run it came from, so a reproduction can be
        // told from an original without comparing seeds by hand.
        $manifest = json_decode((string) $run->manifestjson, true) ?: [];
        $manifest['config']['reproducedfrom'] = (int) $run->id;
        $copy['manifestjson'] = json_encode($manifest, JSON_UNESCAPED_SLASHES);
        $copy['courseid'] = null;
        $copy['testcmid'] = null;
        $copy['testinstance'] = null;
        $copy['timecreated'] = $now;
        $copy['timemodified'] = $now;

        return run_revision::start((int) $DB->insert_record('local_catquizlab_run', $copy));
    }

    /**
     * A status by its name, for the log.
     *
     * @param int|null $status The status.
     * @return string
     */
    protected static function status_name(?int $status): string {
        $names = [
            registry::STATUS_DRAFT => 'draft', registry::STATUS_SCHEDULED => 'scheduled',
            registry::STATUS_READY => 'ready', registry::STATUS_RUNNING => 'running',
            registry::STATUS_AGGREGATING => 'aggregating', registry::STATUS_FINISHED => 'finished',
            registry::STATUS_FAILED => 'failed', registry::STATUS_CANCELLED => 'cancelled',
        ];

        return $status === null ? 'none' : ($names[$status] ?? (string) $status);
    }

    /**
     * Record a change of a run's status, if it is one (#90).
     *
     * @param int $runid The run.
     * @param int|null $from The status before.
     * @param int $to The status after.
     * @param string $why Why, in a word or two.
     * @return void
     */
    protected static function record_status(int $runid, ?int $from, int $to, string $why): void {
        if ($from === $to) {
            return;
        }
        run_log::record($runid, run_log::STATUS_CHANGED, [
            'from' => self::status_name($from),
            'to'   => self::status_name($to),
            'why'  => $why,
        ]);
    }

    /**
     * The setup generation of a run (P03): written by every start, carried by its setup task, '' for a run started
     * before 0.7.98.
     *
     * @param int $runid The run.
     * @return string
     */
    public static function setup_generation(int $runid): string {
        global $DB;

        $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]), true) ?: [];

        return (string) ($manifest['lifecycle']['setupgeneration'] ?? '');
    }

    /**
     * The aggregation generation of a run (P05): written when the run turns AGGREGATING, carried by its aggregation
     * task, '' for a run that turned AGGREGATING before 0.7.98.
     *
     * @param int $runid The run.
     * @return string
     */
    public static function aggregation_generation(int $runid): string {
        global $DB;

        $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]), true) ?: [];

        return (string) ($manifest['lifecycle']['aggregationgeneration'] ?? '');
    }

    /**
     * Set a run's status — the one way it is changed, so that every change is
     * recorded: from, to, why (#90, "every status change is logged").
     *
     * @param int $runid The run.
     * @param int $to The new status.
     * @param string $why Why, in a word or two.
     * @param mixed[] $fields Other fields written with it.
     * @return void
     */
    public static function set_status(int $runid, int $to, string $why, array $fields = []): void {
        global $DB;

        $from = $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
        $DB->update_record('local_catquizlab_run', (object) (['id' => $runid, 'status' => $to] + $fields));
        run_revision::bump($runid);
        self::record_status($runid, $from === false ? null : (int) $from, $to, $why);
    }

    /**
     * Change a run's status only if it is the expected one — atomically, for
     * transitions several processes may attempt at once — and record it if it
     * happened.
     *
     * @param int $runid The run.
     * @param int $from The status it must have.
     * @param int $to The new status.
     * @param string $why Why, in a word or two.
     * @param mixed[] $fields Other fields written with it (name => value).
     * @return bool Whether this call made the change.
     */
    public static function set_status_if(int $runid, int $from, int $to, string $why, array $fields = []): bool {
        global $DB;

        // A real compare-and-set (re-audit 05.12.2026, P03/P05): the row is locked first — an update that changes
        // nothing still takes the row lock on every supported database, and holds it to the end of the outermost
        // transaction — and only then read. Two callers can no longer both see the old status and both report the
        // change, which the read-before/read-after of 0.7.97 allowed (the second update hit no row and the read after
        // it found the first one's status).
        $transaction = $DB->start_delegated_transaction();
        $DB->execute('UPDATE {local_catquizlab_run} SET status = status WHERE id = :id', ['id' => $runid]);
        $current = $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
        if ($current === false || (int) $current !== $from) {
            $transaction->allow_commit();

            return false;
        }
        $sets = ['status = :to'];
        $params = ['to' => $to, 'id' => $runid];
        foreach ($fields as $name => $value) {
            $sets[] = $name . ' = :f_' . $name;
            $params['f_' . $name] = $value;
        }
        $DB->execute('UPDATE {local_catquizlab_run} SET ' . implode(', ', $sets) . ' WHERE id = :id', $params);
        run_revision::bump($runid);
        self::record_status($runid, $from, $to, $why);
        $transaction->allow_commit();

        return true;
    }

    /**
     * Write a run record, recording its status change if it carries one (#90).
     *
     * @param \stdClass $record The record, with its id.
     * @param string $why Why, in a word or two.
     * @return void
     */
    public static function update_run(\stdClass $record, string $why): void {
        global $DB;

        $from = isset($record->status)
            ? $DB->get_field('local_catquizlab_run', 'status', ['id' => $record->id])
            : false;
        $DB->update_record('local_catquizlab_run', $record);
        run_revision::bump((int) $record->id);
        if (isset($record->status)) {
            self::record_status((int) $record->id, $from === false ? null : (int) $from, (int) $record->status, $why);
        }
    }
}
