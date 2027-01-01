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
 * External function: a worker claims the next queued attempt job.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_catquizlab\local\attempt_scheduler;

/**
 * Hands the calling worker the next attempt to play, if any.
 *
 * Used by the queue-polling worker variant (E3.2), where timed ad-hoc tasks
 * enqueue attempt jobs and workers on a separate host claim them over the web
 * service. The direct-process-start variant does not need this endpoint.
 *
 * One claim at a time, site-wide, and only a sitting of the experiment that
 * holds the execution line (#163, see execution_queue).
 */
class job_claim extends external_api {
    /** @var int Seconds a claim waits for another claim to finish. */
    public const LOCK_TIMEOUT = 10;

    /**
     * @var int The worker contract this server speaks (#173): a worker that does not send it, or sends an older one,
     *     is given no sitting. It would play without binding its engine attempt and count from an unverified start.
     *     Contract 2 (re-audit 27.11.2026): bind, heartbeat and report carry the claim's execution, and are applied
     *     only for the execution holding the lease (lease_fence); a worker of contract 1 sends none of it.
     *     Contract 3 (order of 01.12.2026 §2.2/§2.3, 0.7.93): the server holds each worker's planned start and refuses a
     *     claim before it ("admission"); every answer without a sitting says why in a code ("refusal"). A worker of
     *     contract 2 does not know the admission: it is given nothing new and drains — what it plays it finishes, its
     *     calls fenced by their execution as before — and the launcher starts workers of the plugin's own contract.
     *     Contract 4 (#184, re-audit 05.12.2026, 0.7.98): every claim, heartbeat and report names the process's
     *     generation, and the server applies it only for the process registered under the worker id now; the claim
     *     answers with it. A worker of contract 3 names none: it is given nothing and drains.
     *     Contract 7 (#222): every call about a sitting names the worker, the execution and the generation, also those that
     *     only ask (sitting_state, diagnose_attempt), and is answered only for the lease holder. A worker of contract 6
     *     gets no answer to them: it ends its execution as "state unavailable" and the sitting is played on by a new one.
     */
    public const WORKER_CONTRACT = 7;

    /** @var string[] Why no sitting was handed out (order of 01.12.2026 §2.3): structured, not a text to parse. */
    public const REFUSALS = ['contract', 'unknown', 'stale', 'draining', 'notyet', 'guard', 'busy', 'empty'];

    /** @var \Closure|null Test seam: called after the admission was read and before the claim lock is taken. */
    public static ?\Closure $beforelock = null;

    /** @var \Closure|null Test seam (0.8.0): called under the claim lock, after the admission was read again. */
    public static ?\Closure $afterrecheck = null;

    /** @var int Seconds a worker is asked to wait while the holder's last sittings are in play (#163). */
    public const IN_PLAY_WAIT = 20;

    /**
     * Describes the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'workerid' => new external_value(PARAM_ALPHANUMEXT, 'Stable identifier of the calling worker.'),
            'contract' => new external_value(
                PARAM_INT,
                'The worker contract the caller speaks (#173); a worker without one is given nothing.',
                VALUE_DEFAULT,
                0
            ),
            'generation' => new external_value(
                PARAM_ALPHANUMEXT,
                'The calling process\'s generation (#184): from the launcher or a first answer; \'\' for a process that '
                    . 'has none yet, which is registered as a new process of its worker id.',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Claim the next queued attempt job.
     *
     * @param string $workerid Stable identifier of the calling worker.
     * @param int $contract The worker contract the caller speaks; this server's own when called from PHP.
     * @param string $generation The calling process's generation (#184); '' for one that has none yet.
     * @return array<mixed> The claim result.
     */
    public static function execute(string $workerid, int $contract = self::WORKER_CONTRACT, string $generation = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'workerid' => $workerid,
            'contract' => $contract,
            'generation' => $generation,
        ]);

        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/catquizlab:worker', $context);

        $none = [
            'hasjob'    => false,
            'runid'     => 0,
            'attemptid' => 0,
            'quizcmid'  => 0,
            'userid'    => 0,
            'username'  => '',
            'experimentid' => 0,
            'execution' => 0,
            'executionid' => 0,
            'correlationid' => '',
            'message'   => get_string('job:none', 'local_catquizlab'),
        ];

        // A worker of an older contract gets nothing (#173): it would answer from a starting count it never checked
        // and into whichever engine attempt it found. Said, not guessed around.
        if ((int) $params['contract'] < self::WORKER_CONTRACT) {
            return ['message' => get_string('job:outdatedworker', 'local_catquizlab', self::WORKER_CONTRACT),
                'refusal' => 'contract'] + $none;
        }

        // The server's admission (#184 AK01/AK02, re-audit 03.12.2026 §3.6), as worker_capacity::admission() says it:
        // an unknown worker is registered (a slot within the limit) or gets nothing, a stale one gets nothing (a
        // positive answer only to a live, registered generation); one asked
        // to stop or above the configured limit drains; one whose planned start is ahead, or whose slot the load guard
        // lowered the limit below, waits — told how long, in steps of at most a minute with a little scatter, so that
        // waiting workers do not ask in step. Waiting is not an empty queue, and no try is spent.
        $workerid = (string) $params['workerid'];
        $generation = (string) $params['generation'];
        if ($generation === '' && !\local_catquizlab\local\worker_registry::exists($workerid)) {
            // A process without a generation the registry has never seen, started by hand or by a CI job: registered
            // here as on its first heartbeat — a slot within the effective limit, admitted from now, and a generation
            // of its own, which the answer gives it (#184). Without a free slot it stays unknown and gets nothing —
            // until 0.7.95 an unknown worker was let through past every slot and limit. A process without a generation
            // whose worker id is registered is not taken for the process registered under it: it is refused as stale.
            // The generation written with the admission under the claim lock, not read again afterwards (2026120900, #184).
            $generation = (string) \local_catquizlab\local\worker_registry::adopt_generation($workerid);
        }
        $refused = self::refusal($workerid, $generation, $none);
        if ($refused !== null) {
            return $refused;
        }
        if (self::$beforelock !== null) {
            (self::$beforelock)($workerid);
        }

        // One claim at a time, site-wide (#135 re-audit, 17.10.2026). The claim
        // reads the oldest queued sitting and then marks it running; a database
        // transaction does not make that pair atomic. Under PostgreSQL's (and
        // MariaDB's) default isolation two workers read the same queued row and
        // both mark it. A burst of eight workers handed 62 sittings out 200
        // times; in the 300-sitting load test two executions played attempt 71
        // at once, and Moodle refused the second's answers as out of sequence
        // (HTTP 404). The lock is held until the claim is committed, so the next
        // claimer reads it as running. A claim takes milliseconds; a worker that
        // waits longer than the timeout is told so and asks again.
        $factory = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim');
        $lock = $factory->get_lock('claim', self::LOCK_TIMEOUT);
        if (!$lock) {
            // Not an empty queue: the worker asks again instead of stopping.
            return ['message' => get_string('job:busy', 'local_catquizlab'), 'retry' => true, 'refusal' => 'busy'] + $none;
        }
        try {
            // Asked again under the claim lock (#184, re-audit 05.12.2026): the process may have been replaced under its
            // worker id, asked to stop or its slot lowered below the limit since the answer above; that answer is not
            // taken as leave to claim.
            $admission = [];
            $refused = self::refusal($workerid, $generation, $none, $admission);
            if ($refused !== null) {
                return $refused;
            }
            if (self::$afterrecheck !== null) {
                (self::$afterrecheck)($workerid);
            }

            $answer = ['generation' => $generation] + self::claim_next($params, $none, $admission);
        } finally {
            $lock->release();
        }
        // After the claim's lock: the account of this sitting is opened for this execution, with a password only this
        // answer carries.
        if ($answer['hasjob']) {
            $answer['password'] = \local_catquizlab\local\simulated_account::open((int) $answer['userid']);
        }

        return $answer;
    }

    /**
     * Why this process may not claim now, as the answer saying so; null when it may.
     *
     * The server's admission (#184 AK01/AK02, re-audit 03.12.2026 §3.6), as worker_capacity::admission() says it, for
     * the process registered under the worker id now (#184, re-audit 05.12.2026): a process of the id before it is
     * stale. An unknown worker gets nothing, a stale one gets nothing (a positive answer only to a live, registered
     * generation); one asked to stop or above the configured limit drains; one whose planned start is ahead, or whose
     * slot the load guard lowered the limit below, waits — told how long, in steps of at most a minute with a little
     * scatter, so that waiting workers do not ask in step. Waiting is not an empty queue, and no try is spent.
     *
     * @param string $workerid The worker.
     * @param string $generation The calling process's generation.
     * @param mixed[] $none The answer without a sitting.
     * @param mixed[] $admission Filled with the admission it read.
     * @return array<mixed>|null
     */
    protected static function refusal(string $workerid, string $generation, array $none, array &$admission = []): ?array {
        // The global control first (#194 AK05): paused, stopped or blocked, no sitting is handed out to anybody, old
        // generations included. Asked before and again under the claim lock, which every change of the mode takes: no
        // claim straddles a pause or a stop. The worker is told to wait, not that the queue is empty.
        $hold = \local_catquizlab\local\global_control::hold_reason();
        if ($hold !== '') {
            $admission = ['state' => $hold];

            return ['message' => get_string('job:globalhold', 'local_catquizlab'), 'refusal' => $hold,
                'nextdue' => 60 + random_int(0, 5), 'generation' => $generation] + $none;
        }
        $admission = \local_catquizlab\local\worker_capacity::admission($workerid, time());
        if ($generation === '') {
            // No generation: nothing is handed to a process the registry cannot tell apart from another of the same id
            // — unknown where the id is not registered, stale where another process holds it.
            $admission['state'] = $admission['state'] === 'unknown' ? 'unknown' : 'stale';
        } else if (
            $admission['state'] !== 'unknown'
            && \local_catquizlab\local\worker_registry::generation_of($workerid) !== $generation
        ) {
            $admission['state'] = 'stale';
        }
        if (
            !in_array($admission['state'], ['unknown', 'stale'], true)
            && !\local_catquizlab\local\runtime_generation::matches(
                \local_catquizlab\local\worker_registry::runtime_of($workerid)
            )
        ) {
            // Another runtime than the released one (#196): bound by the server at registration, so a direct call
            // of an old or incompatible process gets nothing either. Told to drain, not that the queue is empty.
            $admission['state'] = 'runtime';
        }
        if (in_array($admission['state'], ['unknown', 'stale'], true)) {
            self::record_refusal($workerid, $admission);
        }
        $generation = ['generation' => in_array($admission['state'], ['stale', 'unknown'], true) ? '' : $generation];
        switch ($admission['state']) {
            case 'unknown':
                // Not registered because no runtime is released for this worker code yet (#196, E2E of 16.12.2026: the
                // message said "no slot is free" while every slot was free): said as such.
                $unknown = \local_catquizlab\local\runtime_generation::switch_pending() ? 'job:unknownworker_runtime'
                    : 'job:unknownworker';
                return ['message' => get_string($unknown, 'local_catquizlab'), 'refusal' => 'unknown']
                    + $generation + $none;
            case 'stale':
                return ['message' => get_string('job:staleworker', 'local_catquizlab'), 'refusal' => 'stale']
                    + $generation + $none;
            case 'draining':
                return ['message' => get_string('job:draining', 'local_catquizlab'), 'refusal' => 'draining']
                    + $generation + $none;
            case 'runtime':
                return ['message' => get_string('job:otherruntime', 'local_catquizlab'), 'refusal' => 'runtime']
                    + $generation + $none;
            case 'notyet':
            case 'guard':
                $wait = (int) $admission['wait'];

                return ['message' => get_string('job:notyet', 'local_catquizlab', $wait), 'admission' => $wait,
                    'refusal' => $admission['state'] === 'guard' ? 'guard' : 'notyet',
                    'nextdue' => min($wait, 60 + random_int(0, 5))] + $generation + $none;
        }

        return null;
    }

    /** @var bool Tests of the binding itself: a fixture run without an activity is not taken as bound. */
    public static bool $strictactivity = false;

    /**
     * Whether a run's sittings have an activity to be played in (#187), by its full identity: the run's course module,
     * an adaptive quiz of the run's course (a course that exists; 0 is no course), whose instance is the one recorded
     * with the run when the activity was bound, whose module context exists, not being deleted. Inside a claim the run's
     * row is read with a shared locking read (re-audit 11.12.2026): a reset, a purge or a new setup writing the run's
     * binding waits for the claim's commit, so the binding handed out is the one validated here. Indexed reads only, no
     * modinfo, no cache.
     *
     * @param int $runid The run.
     * @param bool $locked Read the run's row with a shared locking read (inside the claim's transaction).
     * @return array{ok: bool, cmid: int, courseid: int, instance: int, contextid: int, why: string}
     */
    public static function activity_binding(int $runid, bool $locked = false): array {
        global $DB;

        $sql = 'SELECT id, testcmid, courseid, testinstance FROM {local_catquizlab_run} WHERE id = :id';
        if ($locked && $DB->is_transaction_started()) {
            $family = $DB->get_dbfamily();
            $sql .= $family === 'postgres' ? ' FOR SHARE' : ($family === 'mysql' ? ' LOCK IN SHARE MODE' : '');
        }
        $run = $DB->get_record_sql($sql, ['id' => $runid]);
        $cmid = $run ? (int) $run->testcmid : 0;
        $courseid = $run ? (int) $run->courseid : 0;
        $recorded = $run ? (int) $run->testinstance : 0;
        $out = ['ok' => false, 'cmid' => $cmid, 'courseid' => $courseid, 'instance' => $recorded, 'contextid' => 0,
            'why' => ''];
        if (!$run) {
            return ['why' => 'no-run'] + $out;
        }
        if ($cmid <= 0 && !self::$strictactivity && defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
            // A PHPUnit fixture of the claim that has no activity at all; a test of the binding sets $strictactivity.
            return ['ok' => true] + $out;
        }
        if ($cmid <= 0) {
            return ['why' => 'no-activity'] + $out;
        }
        if ($courseid <= 0) {
            // No course recorded is no identity: never "any course" (re-audit 11.12.2026).
            return ['why' => 'no-course'] + $out;
        }
        $cm = $DB->get_record_sql(
            'SELECT cm.id, cm.course, cm.instance AS cminstance, cm.deletioninprogress, a.id AS instance, a.course AS acourse,
                    c.id AS courseexists, ctx.id AS contextid
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = :modname
          LEFT JOIN {adaptivequiz} a ON a.id = cm.instance
          LEFT JOIN {course} c ON c.id = cm.course
          LEFT JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :level
              WHERE cm.id = :cmid',
            ['modname' => 'adaptivequiz', 'cmid' => $cmid, 'level' => CONTEXT_MODULE]
        );
        if (!$cm) {
            return ['why' => 'no-course-module'] + $out;
        }
        $row = (array) $cm;
        $out['contextid'] = (int) $row['contextid'];
        if ($out['contextid'] <= 0 && (int) $row['deletioninprogress'] === 0 && !empty($row['instance'])) {
            // Moodle makes a module's context when it is first asked for (context_module::instance()): a course module
            // without its row yet is not broken. Asked for here once; none to be had is no binding.
            $context = \context_module::instance($cmid, IGNORE_MISSING);
            $out['contextid'] = $context ? (int) $context->id : 0;
        }
        $why = (int) $row['deletioninprogress'] !== 0 ? 'being-deleted'
            : (empty($row['instance']) ? 'no-instance'
            : (empty($row['courseexists']) ? 'no-course'
            : ((int) $row['course'] !== $courseid || (int) $row['acourse'] !== $courseid ? 'other-course'
            : ($recorded <= 0 ? 'no-instance-recorded'
            : ((int) $row['instance'] !== $recorded ? 'other-instance'
            : ($out['contextid'] <= 0 ? 'no-context' : ''))))));

        return ['ok' => $why === '', 'why' => $why] + $out;
    }

    /**
     * Pause a run whose activity is not bound, with that cause, and say so once (#187): its sittings stay queued and
     * unchanged; the operator resumes the run once the activity is set up again (a reset of the run rebuilds it).
     *
     * @param int $runid The run.
     * @param mixed[] $binding activity_binding().
     * @return void
     */
    protected static function pause_unbound(int $runid, array $binding): void {
        $paused = \local_catquizlab\local\run_lifecycle::set_paused(
            $runid,
            true,
            \local_catquizlab\local\circuit_breaker::PAUSE_REASON . ':activity_unbound',
            [
                'cause' => 'activity_unbound', 'category' => 'permission', 'cmid' => $binding['cmid'],
                'courseid' => $binding['courseid'], 'why' => $binding['why'],
            ]
        );
        if ($paused) {
            \local_catquizlab\local\run_log::record(
                $runid,
                \local_catquizlab\local\run_log::WORKER_REFUSED,
                ['state' => 'activity-unbound', 'cmid' => $binding['cmid'], 'courseid' => $binding['courseid'],
                'why' => $binding['why']]
            );
        }
    }

    /**
     * Hand out the next sitting of the experiment holding the line; called with the claim lock held.
     *
     * Bound to the line (#163). Until 0.7.65 this read every ready run of the installation, oldest due time first: the
     * line said one experiment ran while workers played another's sittings, and sittings never started (due time 0)
     * went before any retry. Now only the holder's sittings are handed out (execution_queue::holder()), and among
     * them by their place: the order they were queued in (timecreated, then id). The due time decides only from when a
     * sitting may be handed out: a retry keeps its place and is taken as soon as its backoff is over, and nothing
     * queued later goes before it.
     *
     * @param mixed[] $params The validated parameters.
     * @param mixed[] $none The answer when there is nothing to hand out.
     * @param mixed[] $admission worker_capacity::admission() as it admitted this claim (#184 AK06).
     * @return array<mixed> The claim result.
     */
    protected static function claim_next(array $params, array $none, array $admission): array {
        global $DB;

        // Nobody holds the line, or its holder has nothing left to hand out: the line moves now, not at the next tick.
        $holder = \local_catquizlab\local\execution_queue::holder();
        $attempt = $holder > 0 ? self::next_of($holder) : null;
        if ($attempt === null) {
            $holder = \local_catquizlab\local\execution_queue::take_turn();
            $attempt = $holder > 0 ? self::next_of($holder) : null;
        }

        // A sitting a global stop interrupted (#194): handed out again only through the host reconciliation, under its
        // own lock — a complete engine attempt is collected instead of played, an unreadable host decides nothing in
        // favour of playing. Whether a request the interrupted execution began has committed is not assumed either
        // way: the new execution starts from the server's own count (#173), and an answer out of sequence is refused
        // by the question engine and reconciled by the worker (#134).
        if ($attempt !== null && \local_catquizlab\local\global_control::interrupted((int) $attempt->id)) {
            // Not before the interrupted execution's end is confirmed (re-audit 11.12.2026): a request it began may still
            // commit; the host's state read now says nothing about it. The sitting waits, with its reason.
            if (!\local_catquizlab\local\global_control::settled((int) $attempt->id)) {
                if (\local_catquizlab\local\sitting_control::postpone((int) $attempt->id)) {
                    // Stopped on its own and put back at once: it waits, the others do not wait for it.
                    return ['nextdue' => 1, 'refusal' => 'unsettled', 'retry' => true] + $none;
                }
                return ['nextdue' => 15, 'refusal' => 'unsettled', 'retry' => true] + $none;
            }
            [$had, $settled] = \local_catquizlab\local\sitting_lock::run(
                (int) $attempt->id,
                0,
                static fn(): string => \local_catquizlab\local\host_reconciliation::before_retry(
                    (int) $attempt->id,
                    'claim-after-interruption'
                )
            );
            if (!$had || $settled !== \local_catquizlab\local\host_reconciliation::GO_ON) {
                return ['nextdue' => 5, 'refusal' => $had ? 'reconciled' : 'busy', 'retry' => true] + $none;
            }
        }

        if ($attempt !== null) {
            // The course's gate exists before it is locked below (#217): a row that is not there locks nothing.
            $courseid = (int) $DB->get_field('local_catquizlab_run', 'courseid', ['id' => $attempt->runid]);
            if ($courseid > 0) {
                \local_catquizlab\local\course_gate::of($courseid);
            }
        }

        $transaction = $DB->start_delegated_transaction();
        // The binding admission (#194 AK05): the fence row's shared lock in this claim's own transaction. A pause or
        // stop committed before this read is seen; one committing after it waits for this claim's commit.
        $hold = \local_catquizlab\local\global_control::admit();
        if ($hold !== '') {
            $transaction->allow_commit();

            return ['message' => get_string('job:globalhold', 'local_catquizlab'), 'refusal' => $hold,
                'nextdue' => 60 + random_int(0, 5)] + $none;
        }
        // Read again inside the transaction: the sitting is still queued (a stop or a reclaim may have closed it).
        if ($attempt !== null) {
            $attempt = $DB->get_record(
                'local_catquizlab_attempt',
                ['id' => $attempt->id, 'status' => attempt_scheduler::STATUS_QUEUED]
            ) ?: null;
        }
        // Nothing of an experiment being deleted (#161, re-audit 05.12.2026 P08): its deletion was accepted, and from
        // that moment no sitting of it is handed out — not only from when its purge task runs.
        if (
            $attempt !== null && $DB->record_exists_sql(
                'SELECT 1 FROM {local_catquizlab_run} r JOIN {local_catquizlab_experiment} e ON e.id = r.experimentid
              WHERE r.id = :runid AND e.timedeleting > 0',
                ['runid' => (int) $attempt->runid]
            )
        ) {
            $attempt = null;
        }
        if (!$attempt) {
            $transaction->allow_commit();

            return ['nextdue' => self::next_due($holder), 'refusal' => 'empty'] + $none;
        }

        // The activity the sitting is played in, bound before it is handed out (#187 incident 09.12.2026): the run's
        // course module, in the run's course, an adaptive quiz whose instance exists and that is not being deleted. A
        // run without one hands out nothing: it is paused with that cause (a concrete blocker, not a retry), its sittings
        // stay queued and nothing of them is changed; the operator resumes it once the activity is set up again.
        $binding = self::activity_binding((int) $attempt->runid, true);
        if ($binding['ok'] === false) {
            self::pause_unbound((int) $attempt->runid, $binding);
            $transaction->allow_commit();

            return ['nextdue' => 5, 'refusal' => 'activity'] + $none;
        }

        // The course is not being changed (#217): read under the claim's own transaction, so that a change closing the
        // course either waits for this commit and then counts the sitting as being played, or is seen here.
        if (!\local_catquizlab\local\course_gate::admits($binding['courseid'])) {
            $transaction->allow_commit();

            return ['message' => get_string('job:coursechanging', 'local_catquizlab'), 'nextdue' => 2,
                'refusal' => \local_catquizlab\local\course_gate::REFUSAL, 'retry' => true] + $none;
        }

        $DB->update_record('local_catquizlab_attempt', (object) [
            'id'           => $attempt->id,
            'status'       => attempt_scheduler::STATUS_RUNNING,
            // The claim names its holder and says when it lapses. An
            // unattributed claim can only be recovered by a timeout that
            // guesses whether the worker is slow or gone.
            'leaseowner'   => $params['workerid'],
            'leaseexpires' => time() + \local_catquizlab\local\worker_registry::HEARTBEAT_TIMEOUT,
            'tries'        => (int) $attempt->tries + 1,
            'timemodified' => time(),
        ]);

        // The execution starts here, and the history says so before anything
        // can go wrong with it. Its row's id is the execution's identity (#173):
        // unique and never reused, unlike the try number, which a reset clears.
        // Every call that changes the sitting from now on has to name it.
        $executionid = \local_catquizlab\local\attempt_history::record(
            (int) $attempt->id,
            \local_catquizlab\local\attempt_history::STARTED,
            // The activity handed out with it (#187): which course module this execution was bound to, so that a later
            // error names the binding it was given, not one read afterwards.
            ['workerid' => $params['workerid'], 'tryno' => (int) $attempt->tries + 1, 'executionid' => 0,
                'extra' => ['binding' => ['cmid' => $binding['cmid'], 'courseid' => $binding['courseid'],
                    'instance' => $binding['instance'], 'contextid' => $binding['contextid']]]]
        );
        $DB->set_field('local_catquizlab_attempt', 'executionid', $executionid, ['id' => $attempt->id]);
        $DB->set_field('local_catquizlab_attemptlog', 'executionid', $executionid, ['id' => $executionid]);

        // The documented lifecycle is READY → first attempt claimed → RUNNING,
        // and this is the moment it happens. Inside the transaction with the
        // claim: a run whose attempt is being played must not be able to look
        // READY to anything that reads it in between, and a claim that is
        // rolled back must not leave the run marked as running.
        \local_catquizlab\local\run_lifecycle::attempt_claimed((int) $attempt->runid);

        // Claiming work is a sign of life, so the registry hears about it at
        // the same time rather than waiting for the worker's own heartbeat.
        \local_catquizlab\local\worker_registry::heartbeat($params['workerid']);
        self::record_first_admission((string) $params['workerid'], $admission, $executionid);

        $run = $DB->get_record('local_catquizlab_run', ['id' => $attempt->runid]);
        $userid = (int) $DB->get_field('local_catquizlab_person', 'moodleuserid', ['id' => $attempt->personid]);
        // The username travels with the job. The worker used to derive it as
        // catlab_user_<id>, but the provisioner makes usernames unique per run
        // and produces names like catlab_r9_p-conforming-0001 — so the worker
        // could never have logged in, and nothing noticed because no worker had
        // tried against a real installation.
        $username = $userid > 0
            ? (string) $DB->get_field('user', 'username', ['id' => $userid])
            : '';

        $transaction->allow_commit();
        // The most answers a sitting of this run can hold (#172): the run's pool, or unknown.
        $budget = \local_catquizlab\local\sitting_budget::for_run((int) $attempt->runid);

        return [
            'hasjob'    => true,
            'runid'     => (int) $attempt->runid,
            'attemptid' => (int) $attempt->id,
            // The binding validated above under the run row's shared lock, not one read again (re-audit 11.12.2026).
            'quizcmid'  => $binding['cmid'],
            'userid'    => $userid,
            'username'  => $username,
            // Where this execution's artefacts belong (#107): experiment, run,
            // attempt and which try this is.
            'experimentid' => $run ? (int) $run->experimentid : 0,
            'execution' => (int) $attempt->tries + 1,
            // The execution's identity (#173): sent back with every bind, heartbeat and report.
            'executionid' => $executionid,
            // The id the start of this execution was recorded under: the worker
            // carries it in its artefacts and sends it with every request of the
            // sitting, so that browser, server and history meet (#107, #110).
            'correlationid' => \local_catquizlab\local\debug_trace::correlation_id(),
            'budget' => (int) $budget['limit'],
            'budgetkind' => (string) $budget['kind'],
            'expectedlength' => (int) $budget['expected'],
            'contract' => self::WORKER_CONTRACT,
            'message'   => get_string('job:claimed', 'local_catquizlab'),
        ];
    }

    /**
     * The next sitting of an experiment a worker may take now, or null (#163).
     *
     * The experiment's runs that hand out work are read first, and the query asks only for their sittings. Fifty
     * candidates of the whole installation, of which the unusable ones were skipped afterwards, found nothing as soon
     * as fifty sittings of paused runs came first; a run found unusable here is left out of the next page instead,
     * so the search ends with a sitting or with every run looked at.
     *
     * And never a person who is already sitting the test somewhere else. Two workers logging in as the same simulated
     * person open the same adaptive quiz attempt, and Moodle rejects the second one's answers:
     * "adaptivequiz/uniquenotpartofattempt". A person sits the test once at a time, which is also what the experiment
     * assumes.
     *
     * @param int $experimentid The experiment holding the line.
     * @return \stdClass|null The sitting.
     */
    protected static function next_of(int $experimentid): ?\stdClass {
        global $DB;

        $runids = array_map('intval', $DB->get_fieldset_select(
            'local_catquizlab_run',
            'id',
            // Not those whose course is being changed (#217): sittings of the experiment in another course go on meanwhile.
            'experimentid = :experimentid AND status IN (:ready, :running) AND NOT EXISTS (
                SELECT 1 FROM {local_catquizlab_coursegate} g
                 WHERE g.courseid = {local_catquizlab_run}.courseid AND g.state <> :open)',
            ['open' => \local_catquizlab\local\course_gate::OPEN, 'experimentid' => $experimentid,
                'ready' => \local_catquizlab\local\registry::STATUS_READY,
                'running' => \local_catquizlab\local\registry::STATUS_RUNNING]
        ));
        $usable = [];
        while ($runids !== []) {
            [$insql, $inparams] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'run');
            $now = time();
            $queued = $DB->get_records_select(
                'local_catquizlab_attempt',
                "status = :status AND nextruntime <= :now AND runid {$insql}
                   AND personid NOT IN (
                       SELECT DISTINCT busy.personid
                         FROM {local_catquizlab_attempt} busy
                        WHERE busy.status = :inflight
                          AND busy.leaseexpires > :leasenow
                          AND busy.personid > 0
                   )",
                $inparams + [
                    'status'   => attempt_scheduler::STATUS_QUEUED,
                    'now'      => $now,
                    'inflight' => attempt_scheduler::STATUS_RUNNING,
                    'leasenow' => $now,
                ],
                'timecreated ASC, id ASC',
                '*',
                0,
                50
            );
            if ($queued === []) {
                return null;
            }
            foreach ($queued as $candidate) {
                $runid = (int) $candidate->runid;
                if (!isset($usable[$runid])) {
                    $usable[$runid] = self::hands_out_work($runid);
                }
                if ($usable[$runid]) {
                    return $candidate;
                }
            }
            // Every candidate of this page belonged to a run that hands out nothing: the next page without those runs.
            $runids = array_values(array_filter($runids, static fn(int $runid): bool => $usable[$runid] ?? true));
        }

        return null;
    }

    /**
     * Whether a run may hand out a sitting now; a run with a twin more than once is failed on the way (#117).
     *
     * @param int $runid The run.
     * @return bool
     */
    protected static function hands_out_work(int $runid): bool {
        global $DB;

        // Two conditions, and the run status is the one that matters most: a failed or cancelled run must never hand
        // out work again, however its attempts got into the queue. A pause can change at any moment, so it is
        // checked here and not taken from the run list.
        if (\local_catquizlab\local\run_lifecycle::is_paused($runid)) {
            return false;
        }
        // The activity first (#187): a run without one would otherwise be held by the guards below for a reason that
        // is not its own (no context to read) and look like a run that hangs. Checked again in the claim's transaction.
        $binding = self::activity_binding($runid);
        if (!$binding['ok']) {
            self::pause_unbound($runid, $binding);

            return false;
        }
        // The engine's minimum population and time penalty the run is played under (order of 01.12.2026 §2.1): recorded
        // at the first claim; changed since, nothing more is handed out until the operator decides (engine_policy).
        if (!\local_catquizlab\local\engine_policy::check($runid)['ok']) {
            return false;
        }
        // No twin's estimate may be another's prior (#174 AK04): while the engine could take the admissible abilities
        // in the run's contexts as a population — at its threshold, counting the sittings being played, each of which
        // may end before it is collected — nothing more is handed out. Said in the run's log, not more than every ten
        // minutes; it lifts by itself as soon as the collections catch up.
        $population = \local_catquizlab\local\population_guard::state($runid);
        if ($population['blocked']) {
            $recent = $DB->record_exists_select('local_catquizlab_runlog', 'runid = :runid AND event = :event AND '
                . 'timecreated > :since', ['runid' => $runid, 'event' => \local_catquizlab\local\run_log::POPULATION_HELD,
                'since' => time() - 600]);
            if (!$recent) {
                \local_catquizlab\local\run_log::record($runid, \local_catquizlab\local\run_log::POPULATION_HELD, $population);
            }

            return false;
        }
        // A run with a twin more than once is not executed (#117): its results would count people twice. It is
        // failed, with the reason, rather than left to hand out nothing — which would look like a run that hangs.
        if (\local_catquizlab\local\person_integrity::has_duplicates($runid)) {
            \local_catquizlab\local\run_lifecycle::fail(
                $runid,
                get_string('integrity:runblocked', 'local_catquizlab', $runid)
            );

            return false;
        }

        return \local_catquizlab\local\run_lifecycle::is_runnable($runid);
    }

    /**
     * Seconds until the next queued sitting of the line's holder may be claimed; 0 when there is none.
     *
     * An empty claim is not always an empty queue: a sitting whose execution failed waits out its retry's backoff,
     * and a person busy in another sitting is passed over for now. A worker told how long that is waits for it instead
     * of leaving (audit 11.11.2026: in the load matrix one of twenty sittings sat out the whole time limit in a backoff
     * after every worker had left the queue as empty). Only the holder's sittings count (#163): another experiment's
     * retry is not work this worker may take, and waiting for it would keep the worker for nothing.
     *
     * @param int $holder The experiment holding the line, 0 for none.
     * @return int Seconds, at least 1 where something is queued.
     */
    protected static function next_due(int $holder): int {
        global $DB;

        if ($holder <= 0) {
            return 0;
        }
        // Its runs that will hand out work once a sitting is due: not a paused one, whose sittings would have a worker
        // asking every second until somebody resumes it.
        $runids = array_values(array_filter(
            array_map('intval', $DB->get_fieldset_select(
                'local_catquizlab_run',
                'id',
                'experimentid = :experimentid AND status IN (:ready, :running)',
                ['experimentid' => $holder, 'ready' => \local_catquizlab\local\registry::STATUS_READY,
                    'running' => \local_catquizlab\local\registry::STATUS_RUNNING]
            )),
            static fn(int $runid): bool => !\local_catquizlab\local\run_lifecycle::is_paused($runid)
        ));
        if ($runids === []) {
            return 0;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'run');
        $next = $DB->get_field_sql(
            "SELECT MIN(nextruntime) FROM {local_catquizlab_attempt} WHERE status = :status AND runid {$insql}",
            $inparams + ['status' => attempt_scheduler::STATUS_QUEUED]
        );
        if ($next === null || $next === false) {
            // Nothing queued, but sittings in play (#163): when they are done the line moves on to the next experiment,
            // and a worker that asks again then is handed its sittings instead of having left.
            $inplay = $DB->record_exists_select(
                'local_catquizlab_attempt',
                "status = :running AND runid {$insql}",
                $inparams + ['running' => attempt_scheduler::STATUS_RUNNING]
            );

            return $inplay ? self::IN_PLAY_WAIT : 0;
        }

        return max(1, (int) $next - time());
    }

    /**
     * A generation's first claim, once (re-audit 03.12.2026 §3.6, #184 AK06): the start planned for it and the actual
     * admission apart, with its process generation. First: no other start of this worker since its process registered —
     * read by the index of the load guard's window (timecreated, outcome), from the registration on.
     *
     * @param string $workerid The worker.
     * @param mixed[] $admission worker_capacity::admission() as it admitted the claim.
     * @param int $executionid The execution this claim started.
     * @return void
     */
    protected static function record_first_admission(string $workerid, array $admission, int $executionid): void {
        global $DB;

        $process = (int) ($admission['process'] ?? 0);
        $earlier = $DB->record_exists_select(
            'local_catquizlab_attemptlog',
            'timecreated >= :since AND outcome = :started AND workerid = :w AND id <> :e',
            ['since' => $process, 'started' => \local_catquizlab\local\attempt_history::STARTED, 'w' => $workerid,
                'e' => $executionid]
        );
        if ($earlier) {
            return;
        }
        $now = time();
        $planned = (int) ($admission['startsat'] ?? 0);
        \local_catquizlab\local\run_log::record(0, \local_catquizlab\local\run_log::WORKER_ADMITTED, [
            'workerid' => $workerid, 'slot' => (int) ($admission['slot'] ?? 0), 'process' => $process,
            'generation' => (string) ($admission['generation'] ?? ''),
            'planned' => $planned, 'actual' => $now, 'late' => $planned > 0 ? $now - $planned : null,
            'executionid' => $executionid,
        ]);
    }

    /**
     * A refusal to an unknown worker or a stale generation, said once per worker and state in ten minutes (#184 AK06): a
     * process the registry does not admit, written down without letting a caller that asks in a loop fill the log.
     *
     * @param string $workerid The worker.
     * @param mixed[] $admission worker_capacity::admission().
     * @return void
     */
    protected static function record_refusal(string $workerid, array $admission): void {
        global $DB;

        $state = (string) $admission['state'];
        $recent = $DB->record_exists_select(
            'local_catquizlab_runlog',
            'runid = 0 AND event = :event AND timecreated >= :since AND ' . $DB->sql_like('detail', ':needle'),
            ['event' => \local_catquizlab\local\run_log::WORKER_REFUSED, 'since' => time() - 600,
                'needle' => '%' . $DB->sql_like_escape('"workerid":' . json_encode($workerid, JSON_UNESCAPED_SLASHES)
                    . ',"state":' . json_encode($state) . ',') . '%']
        );
        if ($recent) {
            return;
        }
        // The identity and the state first, in this order: the needle above is this pair as JSON.
        \local_catquizlab\local\run_log::record(0, \local_catquizlab\local\run_log::WORKER_REFUSED, [
            'workerid' => $workerid, 'state' => $state, 'slot' => (int) ($admission['slot'] ?? 0),
            'process' => (int) ($admission['process'] ?? 0), 'generation' => (string) ($admission['generation'] ?? ''),
            'heartbeatage' => $admission['heartbeatage'] ?? null,
        ]);
    }

    /**
     * Describes the return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'hasjob'    => new external_value(PARAM_BOOL, 'True when a job was handed out.'),
            'runid'     => new external_value(PARAM_INT, 'Lab run id of the claimed job (0 when none).'),
            'attemptid' => new external_value(PARAM_INT, 'Lab attempt id to play (0 when none).'),
            'quizcmid'  => new external_value(PARAM_INT, 'Course-module id of the adaptivequiz to sit (0 when none).'),
            'userid'    => new external_value(PARAM_INT, 'Simulated user id to log in as (0 when none).'),
            'username'  => new external_value(
                PARAM_USERNAME,
                'Username to log in as. Supplied by the server because the provisioner chooses it.',
                VALUE_OPTIONAL,
                ''
            ),
            'password'  => new external_value(
                PARAM_RAW,
                'The password of the simulated user for this execution only; empty when none was opened.',
                VALUE_OPTIONAL,
                ''
            ),
            'experimentid' => new external_value(PARAM_INT, 'Experiment of the claimed run (0 when none).', VALUE_OPTIONAL, 0),
            'correlationid' => new external_value(
                PARAM_ALPHANUMEXT,
                'Correlation id of this execution, as recorded in its history.',
                VALUE_OPTIONAL,
                ''
            ),
            'retry' => new external_value(
                PARAM_BOOL,
                'True when no job was handed out because another claim held the queue: ask again, the queue is not empty.',
                VALUE_OPTIONAL,
                false
            ),
            'execution'    => new external_value(PARAM_INT, 'Which try of the sitting this is (0 when none).', VALUE_OPTIONAL, 0),
            'executionid'  => new external_value(
                PARAM_INT,
                'The execution\'s identity (#173): unique, never reused; every call that changes the sitting names it.',
                VALUE_OPTIONAL,
                0
            ),
            'nextdue' => new external_value(
                PARAM_INT,
                'Without a job: seconds until the next queued sitting may be claimed (a retry\'s backoff, a busy person); '
                    . '0 when nothing is queued.',
                VALUE_OPTIONAL,
                0
            ),
            'budget' => new external_value(
                PARAM_INT,
                'The most answers a sitting of this run can hold: its pool (#172); 0 when unknown.',
                VALUE_OPTIONAL,
                0
            ),
            'budgetkind' => new external_value(PARAM_ALPHA, 'pool or unknown (#172).', VALUE_OPTIONAL, 'unknown'),
            'expectedlength' => new external_value(
                PARAM_INT,
                'The length the design fixes or caps (the classical form, a maximum); 0 when it does not (#172).',
                VALUE_OPTIONAL,
                0
            ),
            'contract' => new external_value(PARAM_INT, 'The worker contract of this server (#173).', VALUE_OPTIONAL, 0),
            'generation' => new external_value(
                PARAM_ALPHANUMEXT,
                'The process generation this claim was answered for (#184): a process that had none takes this one; '
                    . '\'\' for a process not known or of an earlier generation.',
                VALUE_OPTIONAL,
                ''
            ),
            'refusal' => new external_value(
                // Hyphenated codes since #194/#196/#187 (global-paused, global-stopped, global-resuming, global-blocked):
                // letters, digits, hyphen and underscore, as the worker reads them (worker/run_attempt.js globalHold()).
                PARAM_ALPHANUMEXT,
                'Without a job, why (contract 3): contract, unknown, stale, draining, notyet, guard, busy, empty, '
                    . 'runtime, activity, reconciled or a global hold (global-paused, global-stopped, global-resuming, '
                    . 'global-blocked); empty with a job.',
                VALUE_OPTIONAL,
                ''
            ),
            'admission' => new external_value(
                PARAM_INT,
                'Without a job: seconds until this worker\'s planned start, which the server holds (#184); 0 when it may '
                    . 'claim. Not an empty queue: wait (nextdue at a time) and ask again.',
                VALUE_OPTIONAL,
                0
            ),
            'message'   => new external_value(PARAM_TEXT, 'Human-readable status.'),
        ]);
    }
}
