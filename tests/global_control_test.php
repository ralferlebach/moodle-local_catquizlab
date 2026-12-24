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

namespace local_catquizlab;

use local_catquizlab\external\job_claim;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\execution_queue;
use local_catquizlab\local\global_control;
use local_catquizlab\local\registry;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\global_control::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\task\global_operation::class)]
/**
 * The global execution control (#194 DoD01): pause, stop and resume as deterministic regressions — the admission fence,
 * interruption by exact execution, actual quiet, parked tasks, durable handoffs, operations of different sequence
 * numbers, individual holds kept, and nothing cancelled or deleted.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\global_control
 * @covers     \local_catquizlab\task\global_operation
 */
final class global_control_test extends \advanced_testcase {
    /**
     * The worker's process is found gone after the stop (what the registry's reaper records): the confirmation an
     * unanswered execution needs (re-audit 11.12.2026, #194).
     *
     * @param string $workerid The worker.
     * @return void
     */
    protected function worker_gone(string $workerid): void {
        global $DB;

        $DB->set_field('local_catquizlab_worker', 'status', worker_registry::STATUS_CRASHED, ['workerid' => $workerid]);
        $DB->set_field('local_catquizlab_worker', 'workerstate', 'stopped:process-gone', ['workerid' => $workerid]);
        $DB->set_field('local_catquizlab_worker', 'timemodified', time(), ['workerid' => $workerid]);
    }

    /**
     * A pid of this host that no longer exists: a child started and waited for.
     *
     * @return int
     */
    protected function dead_pid(): int {
        $process = proc_open(['true'], [], $pipes);
        $this->assertIsResource($process);
        $pid = (int) proc_get_status($process)['pid'];
        proc_close($process);
        $this->assertFalse(@posix_kill($pid, 0));

        return $pid;
    }

    /**
     * An execution whose process ended before the stop — its fatal error seen, the same generation — is confirmed ended
     * by the stop (E2E of 16.12.2026): it stayed "unsettled" for good, and no resume was possible, because the end had
     * to be later than the interruption. A lost row of the same history stays no end.
     *
     * @return void
     */
    public function test_an_end_seen_before_the_stop_confirms_it(): void {
        global $DB;

        $this->line(1);
        $first = $this->claim('w1');
        $attemptid = (int) $first['attemptid'];
        // The worker dies of a fatal error and says so; its sitting still counts as being played (its lease runs).
        worker_registry::record_stop('w1', 'fatal-error', worker_registry::generation_of('w1'));
        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w1']);
        $this->assertTrue(worker_registry::ended($row));
        // Its end was seen a while before the operator stops all.
        $DB->set_field('local_catquizlab_worker', 'timemodified', time() - 600, ['workerid' => 'w1']);
        global_control::stop(2);
        $seq = global_control::state()['seq'];
        $DB->execute(
            'UPDATE {local_catquizlab_attemptlog} SET timecreated = timecreated - :b WHERE outcome = :o',
            ['b' => global_control::REQUEST_BOUND + 1, 'o' => attempt_history::INTERRUPTED]
        );

        $this->assertTrue(global_control::settled($attemptid));
        $quiet = global_control::quiet($seq);
        $this->assertSame(1, $quiet['confirmed']);
        $this->assertSame(0, $quiet['unsettled']);
        $this->assertNotSame('unsettled', global_control::resume(2)['reason']);

        // A lost row (no end seen) of the same situation stays unconfirmed.
        $DB->set_field('local_catquizlab_worker', 'workerstate', worker_registry::STATE_LOST, ['workerid' => 'w1']);
        $this->assertFalse(global_control::settled($attemptid));
    }

    /**
     * Re-audit 16.12.2026, #194 AK01: the heartbeat reaper's "crashed" is no end — the process may still run and commit.
     * Neither a fenced bind nor a stale row without a reason confirms an end; the reaped row stays unconfirmed (resume
     * refused, overview STOPPING, sitting not handed out) while its pid lives; its own report revives it; only its
     * pid found gone on its host (or its own stop report) confirms the end.
     *
     * @return void
     */
    public function test_a_heartbeat_reaped_worker_is_no_confirmed_end(): void {
        global $DB;

        $this->line(1);
        $first = $this->claim('w1');
        $attemptid = (int) $first['attemptid'];
        global_control::stop(2);
        $seq = global_control::state()['seq'];
        $DB->execute(
            'UPDATE {local_catquizlab_attemptlog} SET timecreated = timecreated - :b WHERE outcome = :o',
            ['b' => global_control::REQUEST_BOUND + 1, 'o' => attempt_history::INTERRUPTED]
        );
        foreach (['bind_fenced', null] as $code) {
            attempt_history::record($attemptid, attempt_history::STALE, ['workerid' => 'w1',
                'executionid' => (int) $first['executionid'], 'reasoncode' => $code, 'detail' => 'not an end']);
        }
        $this->assertFalse(global_control::settled($attemptid), 'a fenced bind or a reasonless stale row is no end');

        // No heartbeat past the limit: the reaper marks it crashed — lost, its pid (this process) alive.
        $DB->set_field(
            'local_catquizlab_worker',
            'heartbeat',
            time() - worker_registry::HEARTBEAT_TIMEOUT - 5,
            ['workerid' => 'w1']
        );
        worker_registry::reap();
        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w1']);
        $this->assertSame(worker_registry::STATUS_CRASHED, (int) $row->status);
        $this->assertSame(worker_registry::STATE_LOST, $row->workerstate);
        $this->assertFalse(worker_registry::ended($row));
        $this->assertFalse(global_control::settled($attemptid));
        $this->assertSame(1, global_control::quiet($seq)['unsettled']);
        $this->assertSame('unsettled', global_control::resume(2)['reason']);
        $this->assertSame(global_control::STOPPING, global_control::overview()['phase']);
        set_config(global_control::CONFIG, json_encode(['mode' => 'running', 'seq' => $seq, 'opid' => 0]), 'local_catquizlab');
        $this->assertSame('unsettled', $this->claim('w2', 2)['refusal'], 'not handed out on a lost row');
        set_config(global_control::CONFIG, json_encode(['mode' => 'stopped', 'seq' => $seq, 'opid' => 0]), 'local_catquizlab');

        // The process check of this host: the pid lives — still lost, nothing confirmed.
        worker_registry::reap_dead_processes();
        $this->assertSame(worker_registry::STATE_LOST, $DB->get_field(
            'local_catquizlab_worker',
            'workerstate',
            ['workerid' => 'w1']
        ));
        $this->assertFalse(global_control::settled($attemptid));

        // It was alive: its report brings it back as running — no end.
        $this->assertTrue(worker_registry::report('w1', 0, 'working', worker_registry::generation_of('w1')));
        $this->assertFalse(global_control::settled($attemptid));

        // Lost again; then its pid is gone on this host: the end is seen and confirmed.
        $DB->set_field(
            'local_catquizlab_worker',
            'heartbeat',
            time() - worker_registry::HEARTBEAT_TIMEOUT - 5,
            ['workerid' => 'w1']
        );
        worker_registry::reap();
        $this->assertSame(worker_registry::STATE_LOST, $DB->get_field(
            'local_catquizlab_worker',
            'workerstate',
            ['workerid' => 'w1']
        ));
        $DB->set_field('local_catquizlab_worker', 'pid', $this->dead_pid(), ['workerid' => 'w1']);
        worker_registry::reap_dead_processes();
        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w1']);
        $this->assertSame('stopped:process-gone', $row->workerstate);
        $this->assertTrue(worker_registry::ended($row));
        $this->assertTrue(global_control::settled($attemptid));
        $this->assertSame(0, global_control::quiet($seq)['unsettled']);
    }

    /**
     * Re-audit rev2 16.12.2026, #194 AK01/AK03: a fenced bind after the stop, then the process found gone, then the
     * maintenance removes the worker's row. The end must outlive the row: the resume is settled after the purge, also on
     * a second purge, and a row of another generation or an alive worker is left alone.
     *
     * @return void
     */
    public function test_a_confirmed_end_outlives_a_fenced_bind_and_the_purge(): void {
        global $DB;

        $this->line(2);
        $first = $this->claim('w1');
        $attemptid = (int) $first['attemptid'];
        $second = $this->claim('w2', 2);
        global_control::stop(2);
        $seq = global_control::state()['seq'];
        $DB->execute(
            'UPDATE {local_catquizlab_attemptlog} SET timecreated = timecreated - :b WHERE outcome = :o',
            ['b' => global_control::REQUEST_BOUND + 1, 'o' => attempt_history::INTERRUPTED]
        );
        // The interrupted execution tried to bind after the stop: refused by the fence — a STALE row that is no end.
        attempt_history::record($attemptid, attempt_history::STALE, ['workerid' => 'w1',
            'executionid' => (int) $first['executionid'], 'reasoncode' => 'bind_fenced', 'detail' => 'fenced bind']);
        $this->assertFalse(global_control::settled($attemptid));

        // Its process is found gone (its pid on this host): confirmed by the registry.
        $DB->set_field('local_catquizlab_worker', 'pid', $this->dead_pid(), ['workerid' => 'w1']);
        $DB->set_field(
            'local_catquizlab_worker',
            'heartbeat',
            time() - worker_registry::HEARTBEAT_TIMEOUT - 5,
            ['workerid' => 'w1']
        );
        worker_registry::reap();
        worker_registry::reap_dead_processes();
        $this->assertTrue(global_control::settled($attemptid));

        // The maintenance removes the row: the end is written first, as an ending STALE row.
        $this->assertSame(1, global_control::keep_confirmations('w1'));
        $DB->delete_records('local_catquizlab_worker', ['workerid' => 'w1']);
        $this->assertTrue(global_control::settled($attemptid), 'the end outlives the worker row');
        $this->assertSame(1, $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $attemptid,
            'outcome' => attempt_history::STALE, 'reasoncode' => 'worker_gone']));
        $this->assertSame(0, global_control::keep_confirmations('w1'), 'kept once');

        // The other execution's worker is alive: nothing kept for it, its sitting stays unsettled, the resume waits.
        $this->assertSame(0, global_control::keep_confirmations('w2'));
        $this->assertFalse(global_control::settled((int) $second['attemptid']));
        $this->assertSame('unsettled', global_control::resume(2)['reason']);
        $this->assertSame(1, global_control::quiet($seq)['unsettled']);
        // Its own stop report ends it; then the resume goes through.
        worker_registry::record_stop('w2', 'stopped', worker_registry::generation_of('w2'));
        $this->assertSame(0, global_control::quiet($seq)['unsettled']);
        $this->assertNotSame('unsettled', global_control::resume(2)['reason']);
    }

    /** @var \local_catquizlab_generator The plugin's generator. */
    protected $generator;

    /**
     * Each test as the administrator, on a fresh database.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        set_config('worker_concurrency', 10, 'local_catquizlab');
        global_control::$afterfirstcommit = null;
    }

    /**
     * Reset the hook.
     *
     * @return void
     */
    protected function tearDown(): void {
        global_control::$afterfirstcommit = null;
        parent::tearDown();
    }

    /**
     * An experiment holding the line with one ready run and queued sittings, each of its own person.
     *
     * @param int $n Sittings.
     * @return array{experiment: int, run: int, sittings: int[]}
     */
    protected function line(int $n = 3): array {
        global $DB;

        $e = (int) $this->generator->create_experiment()->id;
        $run = (int) $this->generator->create_run(['experimentid' => $e, 'status' => registry::STATUS_READY])->id;
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $person = $this->generator->create_person(['runid' => $run]);
            $ids[] = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run, 'personid' => $person->id,
                'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0, 'nextruntime' => 0, 'timecreated' => time() - 10 + $i,
                'timemodified' => time()]);
        }
        $DB->insert_record('local_catquizlab_execqueue', (object) ['experimentid' => $e, 'state' => execution_queue::RUNNING,
            'position' => 1, 'userid' => 2, 'timecreated' => time(), 'timestarted' => time()]);

        return ['experiment' => $e, 'run' => $run, 'sittings' => $ids];
    }

    /**
     * Claim as a registered worker.
     *
     * @param string $workerid The worker.
     * @param int $slot Its slot.
     * @return array<mixed> The claim.
     */
    protected function claim(string $workerid, int $slot = 1): array {
        if (!worker_registry::exists($workerid)) {
            worker_registry::acquire_slot($slot, $workerid);
            worker_registry::heartbeat($workerid);
        }

        return job_claim::execute($workerid, job_claim::WORKER_CONTRACT, worker_registry::generation_of($workerid));
    }

    /**
     * Pause: no claim from the pause's commit on; a sitting claimed before it runs out; nothing is closed; a second
     * pause changes nothing; the audit keeps one row per operation.
     *
     * @return void
     */
    public function test_a_pause_admits_nothing_new_and_lets_admitted_work_run_out(): void {
        global $DB;

        $line = $this->line();
        $first = $this->claim('w1');
        $this->assertTrue($first['hasjob']);

        $paused = global_control::pause(2, 'maintenance');
        $this->assertTrue($paused['changed']);
        $this->assertSame(global_control::PAUSED, global_control::mode());
        $this->assertSame(global_control::PAUSING, global_control::overview()['phase'], 'a sitting is still played');

        $refused = $this->claim('w2', 2);
        $this->assertFalse($refused['hasjob']);
        $this->assertSame('global-paused', $refused['refusal']);
        // As the web service returns it (found by the worker E2E of 10.12.2026: a hyphenated code under PARAM_ALPHA
        // failed the response validation and the worker died instead of waiting).
        $this->assertSame('global-paused', \core_external\external_api::clean_returnvalue(
            job_claim::execute_returns(),
            $refused
        )['refusal']);
        // Admitted before the pause: still the worker's, nothing closed.
        $this->assertSame(
            attempt_scheduler::STATUS_RUNNING,
            (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $first['attemptid']])
        );
        $this->assertSame(2, $DB->count_records('local_catquizlab_attempt', ['runid' => $line['run'],
            'status' => attempt_scheduler::STATUS_QUEUED]));
        // Idempotent.
        $this->assertSame('unchanged', global_control::pause(2)['reason']);
        $this->assertSame(1, $DB->count_records('local_catquizlab_globalop', ['kind' => 'pause']));
        $op = $DB->get_record('local_catquizlab_globalop', ['kind' => 'pause']);
        $this->assertSame('maintenance', $op->reason);
        $this->assertSame('done', $op->state);
    }

    /**
     * The fence: the binding check is the locking read inside the admitting transaction; a value that cannot be read is
     * blocked (fail closed).
     *
     * @return void
     */
    public function test_the_fence_is_read_with_a_lock_and_fails_closed(): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $this->assertSame('', global_control::admit());
        $transaction->allow_commit();

        set_config(global_control::CONFIG, '{"mode":"running"', 'local_catquizlab');
        $this->assertSame(global_control::BLOCKED, global_control::mode());
        $this->assertSame('global-blocked', global_control::admits_now());
        $line = $this->line(1);
        $this->assertSame('global-blocked', $this->claim('w1')['refusal']);
        // A resume does not declare an unknown history harmless; a stop establishes a known state first.
        $this->assertSame('global-blocked', global_control::resume(2)['reason']);
        $stop = global_control::stop(2);
        $this->assertTrue($stop['changed']);
        $this->assertSame(global_control::STOPPED, global_control::mode());
        $this->assertTrue(global_control::resume(2)['changed']);
        $this->assertSame(global_control::RUNNING, global_control::mode());
        $this->assertTrue($this->claim('w1')['hasjob']);
        $this->assertNotEmpty($line);
    }

    /**
     * A missing fence row on an installed site, or a held mode whose operation is missing or of another sequence, is an
     * inconsistent state: blocked, not running (re-audit 11.12.2026, #194).
     *
     * @return void
     */
    public function test_a_missing_or_inconsistent_fence_row_fails_closed(): void {
        global $DB;

        $this->line(1);
        unset_config(global_control::CONFIG, 'local_catquizlab');
        $this->assertGreaterThanOrEqual(global_control::INTRODUCED, (int) get_config('local_catquizlab', 'version'));
        $this->assertSame(global_control::BLOCKED, global_control::mode());
        $this->assertSame('global-blocked', $this->claim('w1')['refusal']);

        // A pause names its operation; the operation gone, or of another sequence: blocked.
        global_control::stop(2);
        $this->assertTrue(global_control::resume(2)['changed']);
        global_control::pause(2);
        $state = global_control::state();
        $this->assertSame(global_control::PAUSED, $state['mode']);
        $DB->set_field('local_catquizlab_globalop', 'seq', $state['seq'] + 7, ['id' => $state['opid']]);
        $this->assertSame(global_control::BLOCKED, global_control::mode());
        $DB->delete_records('local_catquizlab_globalop', ['id' => $state['opid']]);
        $this->assertSame(global_control::BLOCKED, global_control::mode());
        set_config(global_control::CONFIG, json_encode(['mode' => 'paused', 'seq' => -1, 'opid' => 0]), 'local_catquizlab');
        $this->assertSame(global_control::BLOCKED, global_control::mode());
    }

    /**
     * An execution that was interrupted and has not confirmed its end gets nothing over the claim either, whatever the
     * mode says (re-audit 11.12.2026, #194).
     *
     * @return void
     */
    public function test_an_unsettled_sitting_is_not_handed_out(): void {
        global $DB;

        $this->line(1);
        $first = $this->claim('w1');
        global_control::stop(2);
        $DB->execute(
            'UPDATE {local_catquizlab_attemptlog} SET timecreated = timecreated - :b WHERE outcome = :o',
            ['b' => global_control::REQUEST_BOUND + 1, 'o' => attempt_history::INTERRUPTED]
        );
        $this->assertFalse(global_control::settled((int) $first['attemptid']));
        // Forced back to running behind the control's back (a restored backup, a manual edit): still not handed out.
        set_config(global_control::CONFIG, json_encode(['mode' => 'running', 'seq' => global_control::state()['seq'],
            'opid' => 0]), 'local_catquizlab');
        $again = $this->claim('w2', 2);
        $this->assertFalse($again['hasjob']);
        $this->assertSame('unsettled', $again['refusal']);
        $this->worker_gone('w1');
        $this->assertTrue($this->claim('w2', 2)['hasjob']);
    }

    /**
     * Stop: nothing new is admitted from its first commit; every sitting being played is interrupted — by exactly the
     * execution that held it — and goes back to the line; no run is cancelled, no line entry closed, no task deleted;
     * the interruption's history names the execution; a sitting whose execution changed meanwhile is not touched.
     *
     * @return void
     */
    public function test_a_stop_interrupts_exact_executions_and_cancels_nothing(): void {
        global $DB;

        $line = $this->line(3);
        $one = $this->claim('w1');
        $two = $this->claim('w2', 2);
        $this->assertTrue($one['hasjob'] && $two['hasjob']);
        $tasks = $DB->count_records('task_adhoc');
        $entry = execution_queue::entry_of($line['experiment']);

        // Between the stop's read and its sitting lock, the second sitting is reported and claimed again by another
        // execution: the stop must leave that newer execution alone.
        $DB->set_field('local_catquizlab_attempt', 'executionid', 999999, ['id' => $two['attemptid']]);
        $DB->set_field('local_catquizlab_attempt', 'executionid', (int) $two['executionid'], ['id' => $two['attemptid']]);

        $stop = global_control::stop(2, 'errors');
        $this->assertTrue($stop['changed']);
        $this->assertSame('done', $stop['result']['state']);
        $this->assertSame(2, $stop['result']['interrupted']);
        foreach ([$one, $two] as $claim) {
            $row = $DB->get_record('local_catquizlab_attempt', ['id' => $claim['attemptid']]);
            $this->assertSame(attempt_scheduler::STATUS_QUEUED, (int) $row->status);
            $this->assertNull($row->leaseowner);
            $this->assertTrue(global_control::interrupted((int) $claim['attemptid']));
            $log = $DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $claim['attemptid'],
                'outcome' => attempt_history::INTERRUPTED]);
            $this->assertCount(1, $log);
            $this->assertSame((int) $claim['executionid'], (int) reset($log)->executionid);
            // Its own typed reason, not a failure; the interrupted execution uses none of the sitting's tries (#175).
            $this->assertSame(global_control::REASON, reset($log)->reasoncode);
            $this->assertContains(reset($log)->reasoncode, \local_catquizlab\local\reason_catalog::GLOBAL_HOLDS);
            $this->assertNotContains(reset($log)->reasoncode, \local_catquizlab\local\reason_catalog::FAILURES);
            $this->assertSame(1, attempt_scheduler::stopped_executions((int) $claim['attemptid']));
        }
        // Nothing cancelled or deleted.
        $this->assertSame(registry::STATUS_RUNNING, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $line['run']]));
        $this->assertSame($entry->id, execution_queue::entry_of($line['experiment'])->id);
        $this->assertSame(0, $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_CANCELLED]));
        $this->assertSame($tasks + 1, $DB->count_records('task_adhoc'), 'only the stop\'s own handoff was added');
        // Nothing admitted.
        $this->assertSame('global-stopped', $this->claim('w3', 3)['refusal']);
        // Idempotent: a second stop changes nothing.
        $this->assertSame('unchanged', global_control::stop(2)['reason']);
    }

    /**
     * Quiet: an interrupted execution is "requested" until its own report (fenced) arrives or its process is found gone;
     * a resume waits for that; past the request bound without confirmation it is "unsettled" — not taken as ended, but
     * handed out again only through the host reconciliation.
     *
     * @return void
     */
    public function test_a_resume_waits_for_actual_quiet(): void {
        global $DB;

        $this->line(2);
        $one = $this->claim('w1');
        $two = $this->claim('w2', 2);
        $stop = global_control::stop(2);
        $seq = global_control::state()['seq'];
        $quiet = global_control::quiet($seq);
        $this->assertSame(['interrupted' => 2, 'requested' => 2, 'confirmed' => 0, 'unsettled' => 0], $quiet);
        $this->assertSame('not-quiet', global_control::resume(2)['reason']);
        $this->assertSame(global_control::STOPPED, global_control::mode());

        // The first execution's own report arrives: fenced, not applied — and confirms its end.
        $report = \local_catquizlab\external\job_complete::execute(
            (int) $one['attemptid'],
            'failed',
            0,
            0,
            '[lease:lost] stopped',
            '',
            'w1',
            '',
            (int) $one['executionid'],
            worker_registry::generation_of('w1')
        );
        $this->assertFalse($report['acknowledged']);
        $quiet = global_control::quiet($seq);
        $this->assertSame(1, $quiet['confirmed']);
        $this->assertSame(1, $quiet['requested']);
        // The second one never says anything: after the request bound it is unsettled, not ended.
        $DB->execute('UPDATE {local_catquizlab_attemptlog} SET timecreated = timecreated - :bound WHERE outcome = :o
            AND attemptid = :a', ['bound' => global_control::REQUEST_BOUND + 1, 'o' => attempt_history::INTERRUPTED,
            'a' => $two['attemptid']]);
        $quiet = global_control::quiet($seq);
        $this->assertSame(['interrupted' => 2, 'requested' => 0, 'confirmed' => 1, 'unsettled' => 1], $quiet);
        // Unsettled is not quiet (re-audit 11.12.2026, #194): no timeout releases it; the resume waits.
        $this->assertSame('unsettled', global_control::resume(2)['reason']);
        $this->assertSame(global_control::STOPPED, global_control::mode());
        $this->assertFalse(global_control::settled((int) $two['attemptid']));
        $this->assertSame(global_control::STOPPING, global_control::overview()['phase'], 'not shown as quiet');

        // Its process is found gone: now the end is confirmed and the resume may go.
        $this->worker_gone('w2');
        $this->assertTrue(global_control::settled((int) $two['attemptid']));
        $quiet = global_control::quiet($seq);
        $this->assertSame(0, $quiet['unsettled']);

        $resume = global_control::resume(2);
        $this->assertTrue($resume['changed']);
        $this->assertSame('done', $resume['result']['state']);
        $this->assertSame(global_control::RUNNING, global_control::mode());
        $this->assertNotEmpty($stop);
    }

    /**
     * An interrupted sitting is handed out again only through the host reconciliation: when the host cannot be read, it
     * is not handed out at all.
     *
     * @return void
     */
    public function test_an_interrupted_sitting_goes_through_the_host_reconciliation(): void {
        $this->line(1);
        $first = $this->claim('w1');
        global_control::stop(2);
        $DB = $GLOBALS['DB'];
        $DB->execute(
            'UPDATE {local_catquizlab_attemptlog} SET timecreated = timecreated - :b WHERE outcome = :o',
            ['b' => global_control::REQUEST_BOUND + 1, 'o' => attempt_history::INTERRUPTED]
        );
        $this->worker_gone('w1');
        $this->assertTrue(global_control::resume(2)['changed']);

        \local_catquizlab\local\host_reconciliation::simulate('assess', static function (): void {
            throw new \dml_read_exception('host unreadable');
        });
        try {
            $again = $this->claim('w2', 2);
        } finally {
            \local_catquizlab\local\host_reconciliation::simulate('assess', null);
        }
        $this->assertFalse($again['hasjob']);
        $this->assertSame('reconciled', $again['refusal']);
        // Readable: an unbound sitting goes on, from the server's own count (#173), as a new execution.
        $next = $this->claim('w2', 2);
        $this->assertTrue($next['hasjob']);
        $this->assertSame((int) $first['attemptid'], (int) $next['attemptid']);
        $this->assertNotSame((int) $first['executionid'], (int) $next['executionid']);
        $this->assertFalse(global_control::interrupted((int) $next['attemptid']));
    }

    /**
     * Parked, not cycled: a setup task under a pause parks one copy due far ahead and ends; the resume brings it forward
     * in its own commit, with the mode; after the resume a task does its work instead of parking.
     *
     * @return void
     */
    public function test_tasks_are_parked_once_and_brought_forward_by_the_resume(): void {
        global $DB;

        $run = (int) $this->generator->create_run(['status' => registry::STATUS_SCHEDULED])->id;
        global_control::pause(2);
        $task = new \local_catquizlab\task\orchestrate_run();
        $task->set_custom_data(['runid' => $run, 'options' => [], 'generation' => 'g']);
        ob_start();
        $task->execute();
        $said = ob_get_clean();
        $this->assertStringContainsString('parked', $said);
        $parked = $DB->get_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run']);
        $this->assertCount(1, $parked);
        $this->assertSame(global_control::PARKED, (int) reset($parked)->nextruntime);
        $this->assertSame(0, (int) reset($parked)->faildelay, 'not a failure, not a retry');
        // The same task run again (a crash after its park, before its end): the same stable token, no second copy.
        ob_start();
        $task->execute();
        ob_end_clean();
        $this->assertCount(1, $DB->get_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run']));

        $resume = global_control::resume(2);
        $this->assertSame('done', $resume['result']['state']);
        $this->assertSame(1, $resume['result']['unparked']);
        $row = $DB->get_record('task_adhoc', ['id' => reset($parked)->id]);
        $this->assertLessThanOrEqual(time(), (int) $row->nextruntime);
        // Durable handoff of the resume: the line and the workers asked for by a queued task.
        $this->assertTrue($DB->record_exists_select(
            'task_adhoc',
            'classname = :c AND ' . $DB->sql_like('customdata', ':w'),
            ['c' => '\\local_catquizlab\\task\\kick_pipeline', 'w' => '%global-resume%']
        ));
        // Running: park() does not park.
        $this->assertFalse(global_control::park($task));
    }

    /**
     * A park and a resume do not cross: a task that parks while a resume is waiting for the fence row either parked
     * before the resume's commit (and is brought forward) or sees the mode running (and does its work).
     *
     * @return void
     */
    public function test_a_park_after_the_resume_commit_does_not_park(): void {
        global $DB;

        global_control::pause(2);
        $this->assertTrue(global_control::resume(2)['changed']);
        $task = new \local_catquizlab\task\prepare_experiment();
        $task->set_custom_data(['experimentid' => 1, 'entryid' => 1]);
        $this->assertFalse(global_control::park($task));
        $this->assertSame(0, $DB->count_records_select('task_adhoc', 'nextruntime >= :p', ['p' => global_control::PARKED]));
    }

    /**
     * Crash after the first commit: the operation's own task carries it out; once done, a second run of it — or of the
     * request — does nothing. An operation superseded by a newer one never writes over it.
     *
     * @return void
     */
    public function test_operations_survive_a_crash_and_never_overwrite_a_newer_one(): void {
        global $DB;

        $this->line(1);
        $this->claim('w1');
        // The request dies right after the stop's first commit.
        global_control::$afterfirstcommit = static function (): void {
            throw new \moodle_exception('crash');
        };
        try {
            global_control::stop(2);
            $this->fail('the request died');
        } catch (\moodle_exception $e) {
            $this->assertSame('crash', $e->errorcode);
        }
        global_control::$afterfirstcommit = null;
        $this->assertSame(global_control::STOPPED, global_control::mode(), 'the fence was set before any side effect');
        $this->assertSame(global_control::STOPPING, global_control::overview()['phase']);
        $this->assertSame(1, $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_RUNNING]));
        $op = $DB->get_record('local_catquizlab_globalop', ['kind' => 'stop']);
        $task = new \local_catquizlab\task\global_operation();
        $task->set_custom_data(['opid' => (int) $op->id]);
        ob_start();
        $task->execute();
        $this->assertStringContainsString(': done', ob_get_clean());
        $this->assertSame(0, $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_RUNNING]));
        ob_start();
        $task->execute();
        $this->assertStringContainsString(': done', ob_get_clean(), 'done once, nothing twice');

        // A resume dies after its first commit, then a stop is asked for: the resume is superseded and does nothing.
        $DB->execute(
            'UPDATE {local_catquizlab_attemptlog} SET timecreated = timecreated - :b',
            ['b' => global_control::REQUEST_BOUND + 1]
        );
        $this->worker_gone('w1');
        global_control::$afterfirstcommit = static function (): void {
            throw new \moodle_exception('crash');
        };
        try {
            global_control::resume(2);
        } catch (\moodle_exception $e) {
            $this->assertSame('crash', $e->errorcode);
        }
        global_control::$afterfirstcommit = null;
        $this->assertSame(global_control::RESUMING, global_control::mode());
        $this->assertSame('global-resuming', $this->claim('w2', 2)['refusal'], 'resuming admits nothing yet');
        $resumeop = $DB->get_record('local_catquizlab_globalop', ['kind' => 'resume']);
        $this->assertTrue(global_control::stop(2)['changed']);
        $this->assertSame('superseded', $DB->get_field('local_catquizlab_globalop', 'state', ['id' => $resumeop->id]));
        $this->assertSame(['state' => 'superseded'], global_control::carry_out((int) $resumeop->id, false));
        $this->assertSame(global_control::STOPPED, global_control::mode(), 'the older operation wrote nothing');
    }

    /**
     * Individual holds are not released by the global resume: a run held by its circuit breaker or paused by a person
     * stays held; an experiment stopped on its own stays stopped.
     *
     * @return void
     */
    public function test_the_global_resume_releases_no_individual_hold(): void {
        global $DB;

        $line = $this->line(2);
        \local_catquizlab\local\run_lifecycle::set_paused($line['run'], true, 'circuit:navigation_error');
        $other = (int) $this->generator->create_experiment()->id;
        $stoppedrun = (int) $this->generator->create_run(['experimentid' => $other, 'status' => registry::STATUS_READY])->id;
        \local_catquizlab\local\experiment_stop::stop($other);
        $status = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $stoppedrun]);
        $this->assertSame(registry::STATUS_CANCELLED, $status);

        global_control::stop(2);
        global_control::resume(2);
        $this->assertSame(global_control::RUNNING, global_control::mode());
        $this->assertTrue(\local_catquizlab\local\run_lifecycle::is_paused($line['run']));
        $status = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $stoppedrun]);
        $this->assertSame(registry::STATUS_CANCELLED, $status);
    }

    /**
     * Start orders: accepted into the line during a pause and not carried out; refused during a stop. A batch accepts
     * its admissible experiments together and names each refused one.
     *
     * @return void
     */
    public function test_start_orders_are_kept_while_paused_and_refused_while_stopped(): void {
        global $DB;

        $a = (int) $this->generator->create_experiment()->id;
        $b = (int) $this->generator->create_experiment()->id;
        $deleting = (int) $this->generator->create_experiment()->id;
        $DB->set_field('local_catquizlab_experiment', 'timedeleting', time(), ['id' => $deleting]);

        global_control::pause(2);
        $started = \local_catquizlab\local\experiment_runner::start($a);
        $this->assertTrue($started['ok']);
        $entry = execution_queue::entry_of($a);
        $this->assertNotNull($entry);
        $this->assertSame(execution_queue::INTENT_PREPARE, $entry->intent);
        $this->assertSame(0, $DB->count_records('local_catquizlab_run', ['experimentid' => $a]), 'nothing prepared');
        $this->assertSame(execution_queue::WAITING, $entry->state, 'the line does not move while paused');

        $batch = execution_queue::accept_batch([$b, $deleting, $a]);
        $this->assertTrue($batch['ok']);
        $this->assertSame([$b, $a], array_keys($batch['accepted']));
        $this->assertSame('already-queued', $batch['accepted'][$a]['reason']);
        $this->assertSame(['being-deleted'], array_values($batch['refused']));
        $this->assertSame('global-paused', $batch['held']);
        // Paused: no move asked for by the acceptance; the resume's own kick does it.
        $this->assertSame(0, $this->kicks('batch-accepted'));

        global_control::stop(2);
        $c = (int) $this->generator->create_experiment()->id;
        $this->assertSame('global-stopped', \local_catquizlab\local\experiment_runner::start($c)['reason']);
        $refused = execution_queue::accept_batch([$c]);
        $this->assertFalse($refused['ok']);
        $this->assertSame([$c => 'global-stopped'], $refused['refused']);
        $this->assertNull(execution_queue::entry_of($c));
    }

    /**
     * Destructive recovery is refused while all execution is held: reset, the breaker's release, discard-and-restart.
     *
     * @return void
     */
    public function test_destructive_recovery_is_refused_while_held(): void {
        $line = $this->line(1);
        global_control::pause(2);
        $this->assertSame('global-paused', \local_catquizlab\local\run_lifecycle::reset($line['run'])['reason']);
        $this->assertSame('global-paused', \local_catquizlab\local\circuit_breaker::reset_and_continue($line['run'])['reason']);
        $this->assertSame('global-paused', \local_catquizlab\local\sitting_recovery::discard_and_restart(
            $line['sittings'][0],
            'note'
        )['reason']);
    }

    /**
     * A worker of another runtime than the released one gets no work, over the direct API too (#196); its binding is
     * the server's.
     *
     * @return void
     */
    public function test_a_worker_of_another_runtime_gets_no_work(): void {
        global $DB;

        $this->line(1);
        worker_registry::acquire_slot(1, 'w1');
        worker_registry::heartbeat('w1');
        $this->assertSame(\local_catquizlab\local\runtime_generation::released(), worker_registry::runtime_of('w1'));
        $DB->set_field('local_catquizlab_worker', 'runtimefp', 'old', ['workerid' => 'w1']);
        $claim = job_claim::execute('w1', job_claim::WORKER_CONTRACT, worker_registry::generation_of('w1'));
        $this->assertFalse($claim['hasjob']);
        $this->assertSame('runtime', $claim['refusal']);
        // A switch pending: no new generation is registered.
        set_config(\local_catquizlab\local\runtime_generation::RELEASED, 'previous', 'local_catquizlab');
        $this->assertNull(worker_registry::acquire_slot(2, 'w2'));
    }

    /**
     * The audit keeps a bounded number of operations, and the event names the operation, not a person's data.
     *
     * @return void
     */
    public function test_the_audit_is_bounded_and_carries_no_content(): void {
        global $DB;

        $sink = $this->redirectEvents();
        global_control::pause(2, 'why');
        global_control::resume(2);
        $events = array_values(array_filter(
            $sink->get_events(),
            static fn($e): bool => $e instanceof \local_catquizlab\event\global_control_changed
        ));
        $sink->close();
        $this->assertGreaterThanOrEqual(3, count($events));
        $this->assertSame('pause', $events[0]->other['kind']);
        $this->assertSame('local_catquizlab_globalop', $events[0]->objecttable);
        $this->assertGreaterThan(0, (int) $events[0]->objectid);
        for ($i = 0; $i < global_control::HISTORY + 5; $i++) {
            $DB->insert_record('local_catquizlab_globalop', (object) ['seq' => 1000 + $i, 'kind' => 'pause', 'state' => 'done',
                'userid' => 2, 'timecreated' => time()]);
        }
        global_control::pause(2);
        global_control::resume(2);
        $this->assertLessThanOrEqual(global_control::HISTORY + 1, $DB->count_records('local_catquizlab_globalop'));
    }

    /**
     * The global capability (#194 AK05, #173 DoD03): installed with the plugin, a manager's by default, not an editing
     * teacher's nor a plain operator's who may run experiments; risk flags for data loss and configuration.
     *
     * @return void
     */
    public function test_the_global_capability_is_its_own(): void {
        global $DB;

        $capability = get_capability_info('local/catquizlab:operateglobal');
        $this->assertNotNull($capability, 'installed (and added by the upgrade, as every new capability of a new version)');
        $this->assertSame(CONTEXT_SYSTEM, (int) $capability->contextlevel);
        $this->assertSame(RISK_DATALOSS | RISK_CONFIG, (int) $capability->riskbitmask);
        $system = \context_system::instance();
        $manager = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->role_assign(
            $DB->get_field('role', 'id', ['shortname' => 'manager']),
            $manager->id,
            $system->id
        );
        $this->getDataGenerator()->role_assign(
            $DB->get_field('role', 'id', ['shortname' => 'editingteacher']),
            $teacher->id,
            $system->id
        );
        $this->assertTrue(has_capability('local/catquizlab:operateglobal', $system, $manager));
        $this->assertFalse(has_capability('local/catquizlab:operateglobal', $system, $teacher));
        $operator = $this->getDataGenerator()->create_user();
        $role = create_role('Lab operator', 'laboperator', '');
        assign_capability('local/catquizlab:execute', CAP_ALLOW, $role, $system->id);
        role_assign($role, $operator->id, $system->id);
        $this->assertTrue(has_capability('local/catquizlab:execute', $system, $operator));
        $this->assertFalse(has_capability('local/catquizlab:operateglobal', $system, $operator), 'running experiments is '
            . 'not holding everybody\'s');
    }

    /**
     * Queued kicks of the line with this reason.
     *
     * @param string $why The reason.
     * @return int
     */
    protected function kicks(string $why): int {
        global $DB;

        return $DB->count_records_select(
            'task_adhoc',
            'classname = :c AND ' . $DB->sql_like('customdata', ':w'),
            ['c' => '\\local_catquizlab\\task\\kick_pipeline', 'w' => '%' . $why . '%']
        );
    }

    /**
     * The batch's handoff is durable in the acceptance's own commit (re-audit 11.12.2026, #195): the line's move is a
     * queued task written with the orders — a process dying after the commit leaves it, not an order waiting for the
     * periodic tick; a double click accepts nothing twice and queues no second kick; a stop refuses them all and queues
     * nothing; a rolled-back acceptance leaves neither orders nor kick.
     *
     * @return void
     */
    public function test_the_batch_handoff_is_durable_and_once(): void {
        global $DB;
        // Real commits and rollbacks, not nested in the test's own reset transaction.
        $this->preventResetByRollback();

        $a = (int) $this->generator->create_experiment()->id;
        $b = (int) $this->generator->create_experiment()->id;
        $DB->delete_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\kick_pipeline']);

        $first = execution_queue::accept_batch([$a, $b]);
        $this->assertTrue($first['ok']);
        $this->assertSame('', $first['held']);
        // The process "dies" here: no advance_now(). What it committed carries the move.
        $this->assertSame(1, $this->kicks('batch-accepted'));
        $this->assertNotNull(execution_queue::entry_of($a));
        $this->assertNotNull(execution_queue::entry_of($b));

        // Double click: the same orders, nothing twice.
        $again = execution_queue::accept_batch([$a, $b]);
        $this->assertSame('already-queued', $again['accepted'][$a]['reason']);
        $this->assertSame(1, $this->kicks('batch-accepted'));
        $this->assertSame(1, $DB->count_records('local_catquizlab_execqueue', ['experimentid' => $a]));

        // The queued kick moves the line, without the periodic tick.
        $task = \core\task\manager::get_next_adhoc_task(time() + 1);
        $this->assertInstanceOf(\local_catquizlab\task\kick_pipeline::class, $task);
        \core\task\manager::adhoc_task_complete($task);

        // A rolled-back acceptance leaves nothing: neither the order nor its kick.
        $c = (int) $this->generator->create_experiment()->id;
        $DB->delete_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\kick_pipeline']);
        $outer = $DB->start_delegated_transaction();
        execution_queue::accept_batch([$c]);
        try {
            $outer->rollback(new \moodle_exception('crash'));
        } catch (\moodle_exception $e) {
            $this->assertSame('crash', $e->errorcode);
        }
        $this->assertNull(execution_queue::entry_of($c));
        $this->assertSame(0, $this->kicks('batch-accepted'));

        // A stop: every order refused, nothing queued.
        global_control::stop(2);
        $d = (int) $this->generator->create_experiment()->id;
        $refused = execution_queue::accept_batch([$d]);
        $this->assertFalse($refused['ok']);
        $this->assertSame(0, $this->kicks('batch-accepted'));
    }

    /**
     * A definition with an order in the line is not replaced by an import (re-audit 11.12.2026, #195): checked under the
     * line's and the experiment's locks in the replacement's own commit; the preview says so too. Once the order is
     * over, it may be replaced.
     *
     * @return void
     */
    public function test_an_import_does_not_replace_a_definition_in_the_line(): void {
        global $DB;
        // Real commits and rollbacks, not nested in the test's own reset transaction.
        $this->preventResetByRollback();

        $definition = \local_catquizlab\local\experiment_definition::example_baseline();
        $id = (int) \local_catquizlab\local\experiment_service::save($definition)['id'];
        $this->assertTrue(\local_catquizlab\local\experiment_runner::start($id)['ok']);
        $this->assertTrue(execution_queue::in_line($id));
        $before = $DB->get_field('local_catquizlab_experiment', 'configjson', ['id' => $id]);

        $inspected = \local_catquizlab\local\experiment_io::inspect(json_encode($definition));
        $this->assertFalse($inspected['conflict']['canreplace']);
        $this->assertTrue($inspected['conflict']['inline']);
        $changed = $definition;
        $changed['description'] = 'replaced';
        try {
            \local_catquizlab\local\experiment_io::store($changed, \local_catquizlab\local\experiment_io::CONFLICT_REPLACE, $id);
            $this->fail('replaced under its order');
        } catch (\moodle_exception $e) {
            $this->assertContains($e->errorcode, ['experiment:inline', 'experiment:hasruns']);
        }
        $this->assertSame($before, $DB->get_field('local_catquizlab_experiment', 'configjson', ['id' => $id]));
        $this->assertFalse($DB->is_transaction_started(), 'nothing left open for the next entry of the import');

        // The order over (cancelled) and no runs: replaced.
        $DB->set_field('local_catquizlab_execqueue', 'state', execution_queue::CANCELLED, ['experimentid' => $id]);
        $DB->delete_records('local_catquizlab_run', ['experimentid' => $id]);
        $stored = \local_catquizlab\local\experiment_io::store(
            $changed,
            \local_catquizlab\local\experiment_io::CONFLICT_REPLACE,
            $id
        );
        $this->assertFalse($stored['created']);
        $this->assertStringContainsString('replaced', (string) $DB->get_field(
            'local_catquizlab_experiment',
            'configjson',
            ['id' => $id]
        ));
    }

    /**
     * No path plans runs past the admission (re-audit 11.12.2026, #194): the page's "create the runs", the task and the
     * command line all go through experiment_service; stopped, nothing is planned; paused, the plan is kept and nothing
     * of it is set up.
     *
     * @return void
     */
    public function test_planning_runs_goes_through_the_admission(): void {
        global $DB;

        $definition = \local_catquizlab\local\experiment_definition::example_baseline();
        $id = (int) \local_catquizlab\local\experiment_service::save($definition)['id'];

        global_control::stop(2);
        try {
            \local_catquizlab\local\experiment_service::create_sweep($id);
            $this->fail('planned while stopped');
        } catch (\moodle_exception $e) {
            $this->assertSame('global:refused_global-stopped', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('local_catquizlab_run', ['experimentid' => $id]));
        $this->assertSame(
            'global-stopped',
            \local_catquizlab\local\experiment_service::create_missing_runs($id)['reason']
        );

        $this->assertTrue(global_control::resume(2)['changed']);
        global_control::pause(2);
        $planned = \local_catquizlab\local\experiment_service::create_sweep($id);
        $this->assertGreaterThan(0, $planned['created'], 'a plan is kept while paused');
        $this->assertSame(0, $DB->count_records_select(
            'local_catquizlab_run',
            'experimentid = :e AND status <> :d',
            ['e' => $id, 'd' => registry::STATUS_DRAFT]
        ), 'nothing of it is set up');
        $started = \local_catquizlab\local\run_lifecycle::start_drafts($id);
        $this->assertSame(0, (int) $started['started']);
    }
}
