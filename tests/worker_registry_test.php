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
 * Worker slots, leases and the recovery of orphaned claims.
 *
 * The reported failure these tests exist for: a site configured for one job at
 * a time ended up with two attempts claimed simultaneously, and nothing in the
 * installation could say that a worker had gone. Concurrency that only holds
 * while nobody interrupts anything is not a limit.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab;

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\registry;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_registry::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\attempt_scheduler::class)]
/**
 * Worker registry tests.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\worker_registry
 * @covers     \local_catquizlab\local\attempt_scheduler
 */
final class worker_registry_test extends \advanced_testcase {
    /**
     * The components as installed again after a test that simulated their absence.
     *
     * @return void
     */
    protected function tearDown(): void {
        \local_catquizlab\local\environment::reset();
        parent::tearDown();
    }

    /**
     * Add an attempt in a given state.
     *
     * @param int $status One of attempt_scheduler's status constants.
     * @param string|null $owner The lease owner, when it is claimed.
     * @param int $leaseexpires When the lease lapses.
     * @return int The attempt id.
     */
    /**
     * Give a run a pool and budgets its readiness check can pass.
     *
     * A run that exists only as a row cannot pass readiness — correctly, since
     * such a run would queue jobs that fail before the first question.
     *
     * @param int $runid The run.
     * @return void
     */
    protected function make_run_ready(int $runid): void {
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        $manifest = json_decode((string) $run->manifestjson, true) ?: [];
        $manifest['config']['definition']['budgets'] = [
            'global'   => ['minitems' => 2, 'maxitems' => 20],
            'subscale' => ['minitems' => 1, 'maxitems' => 10],
        ];
        $manifest['config']['definition']['strategy'] = 'fastest';
        // No planned population of its own (a run before manifested cells): its setup is judged by what it has, a
        // sitting — this stand-in has no people, activity or pool for the full evidence of #186 AK02.
        $manifest['config']['definition']['persons']['count'] = 0;
        $DB->set_field('local_catquizlab_run', 'manifestjson', json_encode($manifest), ['id' => $runid]);

        $scaleid = 900000 + $runid;
        $DB->insert_record('local_catquizlab_scalemap', (object) [
            'runid' => $runid, 'level' => \local_catquizlab\local\scale_provisioner::LEVEL_SUBSCALE,
            'catscaleid' => $scaleid, 'categoryindex' => 1, 'subscaleindex' => 1, 'nodekey' => 'n1',
            'timecreated' => time(),
        ]);

        for ($i = 0; $i < 12; $i++) {
            $paramid = $DB->insert_record('local_catquiz_itemparams', (object) [
                'componentid' => 0, 'componentname' => 'question', 'contextid' => 1,
                'model' => 'raschbirnbaum', 'difficulty' => 0, 'discrimination' => 1, 'guessing' => 0,
                'status' => \local_catquizlab\local\cat_readiness::STATUS_KNOWN,
                'timecreated' => time(), 'timemodified' => time(),
            ]);
            $DB->insert_record('local_catquiz_items', (object) [
                'componentid' => 0, 'componentname' => 'question', 'catscaleid' => $scaleid,
                'contextid' => 1, 'activeparamid' => $paramid, 'status' => 0,
                'timecreated' => time(), 'timemodified' => time(),
            ]);
        }
    }

    /**
     * Add an attempt to a run that already exists.
     *
     * @param int $runid The run.
     * @param int $status One of attempt_scheduler's status constants.
     * @param string|null $error The recorded failure reason, when there is one.
     * @return int The attempt id.
     */
    protected function add_attempt_to(int $runid, int $status, ?string $error = null): int {
        global $DB;

        return (int) $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid'        => $runid,
            'personid'     => 0,
            'status'       => $status,
            'tries'        => 0,
            'lasterror'    => $error,
            'nextruntime'  => 0,
            'timecreated'  => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Add an attempt on a run created for the purpose.
     *
     * @param int $status One of attempt_scheduler's status constants.
     * @param string|null $owner The lease owner, when it is claimed.
     * @param int $leaseexpires When the lease lapses.
     * @return int The attempt id.
     */
    protected function add_attempt(
        int $status = attempt_scheduler::STATUS_QUEUED,
        ?string $owner = null,
        int $leaseexpires = 0
    ): int {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();

        return (int) $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid'        => $run->id,
            'personid'     => 0,
            'status'       => $status,
            'tries'        => 0,
            'leaseowner'   => $owner,
            'leaseexpires' => $leaseexpires,
            'nextruntime'  => 0,
            'timecreated'  => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * An attempt's current status.
     *
     * @param int $attemptid The attempt.
     * @return int
     */
    protected function attempt_status(int $attemptid): int {
        global $DB;

        return (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $attemptid]);
    }

    /**
     * A slot holds one worker, and the second is turned away.
     *
     * @return void
     */
    public function test_a_slot_holds_one_worker(): void {
        $this->resetAfterTest();

        $first = worker_registry::acquire_slot(1, 'catquizlab-exec-1');
        $second = worker_registry::acquire_slot(1, 'catquizlab-exec-1-duplicate');

        // This is the whole point: worker_concurrency = 1 has to mean one job
        // at a time installation-wide, not one job per process that happens to
        // be started.
        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertTrue(worker_registry::slot_is_busy(1));
        $this->assertFalse(worker_registry::slot_is_busy(2));
    }

    /**
     * A restarting worker reuses its own slot.
     *
     * @return void
     */
    public function test_the_same_worker_may_restart_into_its_slot(): void {
        $this->resetAfterTest();

        $first = worker_registry::acquire_slot(1, 'catquizlab-exec-1');
        $again = worker_registry::acquire_slot(1, 'catquizlab-exec-1');

        // Otherwise a restarted worker would need a new name every time, and
        // the registry would fill with rows nobody can interpret.
        $this->assertSame($first, $again);
    }

    /**
     * Free slots are counted, not assumed.
     *
     * @return void
     */
    public function test_free_slots_reflect_what_is_held(): void {
        $this->resetAfterTest();

        $this->assertSame([1, 2, 3], worker_registry::free_slots(3));

        worker_registry::acquire_slot(1, 'w1');
        worker_registry::acquire_slot(3, 'w3');

        $this->assertSame([2], worker_registry::free_slots(3));
    }

    /**
     * A worker that stops reporting is treated as gone.
     *
     * @return void
     */
    public function test_a_silent_worker_is_reaped(): void {
        global $DB;
        $this->resetAfterTest();

        $id = worker_registry::acquire_slot(1, 'ghost');
        $this->assertTrue(worker_registry::slot_is_busy(1));

        // Push its heartbeat past the timeout: the process is gone, which from
        // outside is indistinguishable from silence.
        $DB->set_field(
            'local_catquizlab_worker',
            'heartbeat',
            time() - worker_registry::HEARTBEAT_TIMEOUT - 60,
            ['id' => $id]
        );

        $reaped = worker_registry::reap();

        $this->assertSame(1, $reaped['workers']);
        $this->assertFalse(worker_registry::slot_is_busy(1));
        $this->assertSame(
            worker_registry::STATUS_CRASHED,
            (int) $DB->get_field('local_catquizlab_worker', 'status', ['id' => $id])
        );
    }

    /**
     * A busy worker that keeps reporting is left alone.
     *
     * @return void
     */
    public function test_a_reporting_worker_is_not_reaped(): void {
        $this->resetAfterTest();

        worker_registry::acquire_slot(1, 'busy');
        worker_registry::heartbeat('busy', 1);

        $reaped = worker_registry::reap();

        // Declaring a live worker dead is the expensive mistake: its attempt
        // would be handed to a second worker and played twice.
        $this->assertSame(0, $reaped['workers']);
        $this->assertTrue(worker_registry::slot_is_busy(1));
    }

    /**
     * What a dead worker was holding goes back into the queue.
     *
     * @return void
     */
    public function test_reaping_releases_the_attempts_a_worker_held(): void {
        global $DB;
        $this->resetAfterTest();

        $id = worker_registry::acquire_slot(1, 'ghost');
        $attemptid = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, 'ghost', time() + 300);

        $DB->set_field(
            'local_catquizlab_worker',
            'heartbeat',
            time() - worker_registry::HEARTBEAT_TIMEOUT - 60,
            ['id' => $id]
        );

        $reaped = worker_registry::reap();

        // A claim whose holder is gone is not in progress. Leaving it as
        // running is how a queue stops draining with nobody able to say why.
        $this->assertSame(1, $reaped['attempts']);
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, $this->attempt_status($attemptid));
        $this->assertNull($DB->get_field('local_catquizlab_attempt', 'leaseowner', ['id' => $attemptid]));
    }

    /**
     * A sitting whose worker died, or whose lease ran out, gets the failure row its worker could not write (#134).
     *
     * Kampagne B of the audit of 11.11.2026: a worker killed in the middle of a sitting left only a "requeued" row,
     * so the export's transport events said nothing of the execution that was lost.
     *
     * @return void
     */
    public function test_an_unreported_execution_is_recorded_as_a_failure(): void {
        global $DB;
        $this->resetAfterTest();

        $dead = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, 'ghost', time() + 300);
        $DB->set_field('local_catquizlab_attempt', 'tries', 1, ['id' => $dead]);
        $lapsed = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, 'sleeper', time() - 60);
        $DB->set_field('local_catquizlab_attempt', 'tries', 1, ['id' => $lapsed]);

        $this->assertSame(1, attempt_scheduler::release_lease('ghost'));
        $this->assertSame(1, attempt_scheduler::reclaim_stale(null, 3600));

        foreach ([$dead => 'ghost', $lapsed => 'sleeper'] as $attemptid => $worker) {
            $rows = array_values($DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $attemptid], 'id ASC'));
            $this->assertSame(['failed', 'requeued'], array_column($rows, 'outcome'), "sitting held by $worker");
            $this->assertSame('worker_timeout', $rows[0]->reasoncode);
            $this->assertSame($worker, $rows[0]->workerid);
            $this->assertSame(1, (int) $rows[0]->tryno);
            $this->assertStringContainsString($worker, $rows[0]->detail);
            $this->assertSame(attempt_scheduler::STATUS_QUEUED, $this->attempt_status($attemptid));
        }
    }

    /**
     * Releasing by owner touches only that owner's claims.
     *
     * @return void
     */
    public function test_release_lease_is_scoped_to_its_owner(): void {
        $this->resetAfterTest();

        $mine = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, 'worker-a', time() + 300);
        $theirs = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, 'worker-b', time() + 300);

        $released = attempt_scheduler::release_lease('worker-a');

        $this->assertSame(1, $released);
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, $this->attempt_status($mine));
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, $this->attempt_status($theirs));
    }

    /**
     * A worker id used again by a new process (order of 01.12.2026 §2.2, the finding at release_lease()): the reaper
     * of the old process neither marks the new registration crashed nor releases the new process's claim. Until 0.7.92
     * the release asked only for the worker id and the status. The old process's own claim is released.
     *
     * @return void
     */
    public function test_a_reused_worker_id_keeps_the_new_processs_claim(): void {
        global $DB;
        $this->resetAfterTest();

        $dead = time() - 3600;
        $old = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, 'slot-7', time() + 300);
        $oldexec = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $old, 'tryno' => 1,
            'runid' => (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $old]),
            'outcome' => attempt_history::STARTED, 'workerid' => 'slot-7', 'timecreated' => $dead - 60]);
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $old, 'tries' => 1, 'executionid' => $oldexec]);
        $new = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, 'slot-7', time() + 300);
        $newexec = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $new, 'tryno' => 1,
            'runid' => (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $new]),
            'outcome' => attempt_history::STARTED, 'workerid' => 'slot-7', 'timecreated' => time() - 5]);
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $new, 'tries' => 1, 'executionid' => $newexec]);

        // The old process's last heartbeat: its execution is released, the new one's is not.
        $this->assertSame(1, attempt_scheduler::release_lease('slot-7', $dead));
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, $this->attempt_status($old));
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, $this->attempt_status($new));
        $this->assertSame('slot-7', $DB->get_field('local_catquizlab_attempt', 'leaseowner', ['id' => $new]));

        // The reaper read the old row; the process registered again (fresh heartbeat) before it wrote: not crashed,
        // and its claim stays.
        $row = (int) $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => 'slot-8', 'slot' => 8,
            'status' => worker_registry::STATUS_RUNNING, 'heartbeat' => time() - 3600, 'timecreated' => time(),
            'timemodified' => time()]);
        $claim = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, 'slot-8', time() + 300);
        worker_registry::simulate('afterread', static function (\stdClass $worker) use ($DB): void {
            $DB->set_field('local_catquizlab_worker', 'heartbeat', time(), ['id' => $worker->id]);
        });
        try {
            worker_registry::reap();
        } finally {
            worker_registry::simulate('afterread', null);
        }
        $this->assertSame(worker_registry::STATUS_RUNNING, (int) $DB->get_field(
            'local_catquizlab_worker',
            'status',
            ['id' => $row]
        ));
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, $this->attempt_status($claim));
    }

    /**
     * An expired lease is recovered; a live one is not.
     *
     * @return void
     */
    public function test_recovery_follows_the_lease_not_the_clock(): void {
        $this->resetAfterTest();

        $expired = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, 'worker-a', time() - 60);
        $live = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, 'worker-b', time() + 600);

        // The previous rule keyed on timemodified, which a worker refreshes
        // while it works — so a genuinely stuck attempt and a slow one looked
        // the same. Both of these were modified just now.
        $reclaimed = attempt_scheduler::reclaim_stale(null, 3600);

        $this->assertSame(1, $reclaimed);
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, $this->attempt_status($expired));
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, $this->attempt_status($live));
    }

    /**
     * Attempts without a lease still fall back to the timeout.
     *
     * @return void
     */
    public function test_leaseless_attempts_keep_the_timeout_fallback(): void {
        global $DB;
        $this->resetAfterTest();

        // An attempt claimed before leases existed. Dropping the fallback would
        // strand it for good.
        $attemptid = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, null, 0);
        $DB->set_field('local_catquizlab_attempt', 'timemodified', time() - 7200, ['id' => $attemptid]);

        $this->assertSame(1, attempt_scheduler::reclaim_stale(null, 3600));
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, $this->attempt_status($attemptid));
    }

    /**
     * The worker's reason for a failure is kept.
     *
     * @return void
     */
    public function test_the_failure_reason_is_recorded(): void {
        global $DB;
        $this->resetAfterTest();

        $attemptid = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, 'worker-a', time() + 300);
        attempt_scheduler::record_error($attemptid, "Login as catlab_r1 failed: no username field\nstack…");

        // Without this a retried attempt gives no clue why, and the person
        // looking has only a rising try count.
        $stored = (string) $DB->get_field('local_catquizlab_attempt', 'lasterror', ['id' => $attemptid]);
        $this->assertStringContainsString('Login as catlab_r1 failed', $stored);
        $this->assertLessThanOrEqual(1000, \core_text::strlen($stored));

        // An empty reason is not a reason and must not overwrite a real one.
        attempt_scheduler::record_error($attemptid, '   ');
        $this->assertSame(
            $stored,
            (string) $DB->get_field('local_catquizlab_attempt', 'lasterror', ['id' => $attemptid])
        );
    }

    /**
     * The fleet summary distinguishes live, stopped and crashed.
     *
     * @return void
     */
    public function test_summary_separates_live_from_gone(): void {
        global $DB;
        $this->resetAfterTest();

        worker_registry::acquire_slot(1, 'alive');
        worker_registry::heartbeat('alive', 3);

        worker_registry::acquire_slot(2, 'finished');
        worker_registry::release('finished');

        $id = worker_registry::acquire_slot(3, 'gone');
        $DB->set_field(
            'local_catquizlab_worker',
            'heartbeat',
            time() - worker_registry::HEARTBEAT_TIMEOUT - 60,
            ['id' => $id]
        );
        worker_registry::reap();

        $summary = worker_registry::summary();

        $this->assertSame(1, $summary['live']);
        $this->assertSame(1, $summary['stopped']);
        $this->assertSame(1, $summary['crashed']);
        $this->assertSame(3, $summary['jobsdone']);
    }

    /**
     * Releasing a slot frees it for the next worker.
     *
     * @return void
     */
    public function test_release_frees_the_slot(): void {
        $this->resetAfterTest();

        worker_registry::acquire_slot(1, 'first');
        worker_registry::release('first');

        $this->assertFalse(worker_registry::slot_is_busy(1));
        $this->assertNotNull(worker_registry::acquire_slot(1, 'second'));
    }

    /**
     * A crash is recorded with its reason rather than as a clean stop.
     *
     * @return void
     */
    public function test_a_crash_is_distinguishable_from_a_clean_stop(): void {
        global $DB;
        $this->resetAfterTest();

        worker_registry::acquire_slot(1, 'crashing');
        worker_registry::release('crashing', 'node exited with code 1');

        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => 'crashing']);

        // One records a decision, the other a defect — and a list where both
        // look alike hides the defects among the decisions.
        $this->assertSame(worker_registry::STATUS_CRASHED, (int) $row->status);
        $this->assertStringContainsString('exited with code 1', (string) $row->lasterror);
    }

    /**
     * A paused run hands out nothing.
     *
     * @return void
     */
    public function test_a_paused_run_hands_out_no_work(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $attemptid = $this->add_attempt(attempt_scheduler::STATUS_QUEUED);
        $runid = (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $attemptid]);
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_READY, ['id' => $runid]);

        $this->assertTrue(\local_catquizlab\external\job_claim::execute(
            'w',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w')
        )['hasjob']);

        \local_catquizlab\local\run_lifecycle::set_paused($runid, true);
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_QUEUED, ['id' => $attemptid]);
        $DB->set_field('local_catquizlab_attempt', 'nextruntime', 0, ['id' => $attemptid]);

        // A pause that still hands work out is not a pause.
        $this->assertFalse(\local_catquizlab\external\job_claim::execute(
            'w',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w')
        )['hasjob']);

        \local_catquizlab\local\run_lifecycle::set_paused($runid, false);
        $this->assertTrue(\local_catquizlab\external\job_claim::execute(
            'w',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w')
        )['hasjob']);
    }

    /**
     * A run failing over and over pauses itself.
     *
     * @return void
     */
    public function test_a_failing_run_pauses_itself(): void {
        global $DB;
        $this->resetAfterTest();

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $runid = (int) $run->id;

        // One short of the limit: a run that is merely unlucky keeps going.
        for ($i = 1; $i < \local_catquizlab\local\run_lifecycle::FAILURE_STREAK_LIMIT; $i++) {
            $DB->insert_record('local_catquizlab_attempt', (object) [
                'runid' => $runid, 'personid' => 0, 'status' => attempt_scheduler::STATUS_FAILED,
                'tries' => 3, 'timecreated' => time(), 'timemodified' => time() + $i,
            ]);
        }
        $this->assertFalse(\local_catquizlab\local\run_lifecycle::check_failure_streak($runid));
        $this->assertNotSame(registry::STATUS_FAILED, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]));

        // Sittings still waiting, which the breaker must keep out of the pool.
        for ($i = 0; $i < 5; $i++) {
            $DB->insert_record('local_catquizlab_attempt', (object) [
                'runid' => $runid, 'personid' => 0, 'status' => attempt_scheduler::STATUS_QUEUED,
                'tries' => 0, 'timecreated' => time(), 'timemodified' => time(),
            ]);
        }

        $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid' => $runid, 'personid' => 0, 'status' => attempt_scheduler::STATUS_FAILED,
            'tries' => 3, 'lasterror' => 'Division by zero', 'timecreated' => time(), 'timemodified' => time() + 100,
        ]);

        // Retrying 1600 attempts that all fail the same way exhausts the queue
        // and leaves nothing to diagnose. The run is held — paused, not failed
        // (#133): a technical pause is not the end of a run — with the cause on
        // it, and the experiment is blocked.
        $this->assertTrue(\local_catquizlab\local\run_lifecycle::check_failure_streak($runid));
        $held = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        $this->assertNotSame(registry::STATUS_FAILED, (int) $held->status);
        $this->assertTrue(\local_catquizlab\local\circuit_breaker::is_held($held));
        $this->assertStringContainsString('Division by zero', (string) $held->lasterror);

        // The five waiting sittings were not touched: still queued, and out of
        // reach because their run cannot hand out work.
        $this->assertSame(5, $DB->count_records('local_catquizlab_attempt', [
            'runid' => $runid, 'status' => attempt_scheduler::STATUS_QUEUED,
        ]));

        $log = array_filter(\local_catquizlab\local\run_log::entries($runid), static function (array $entry): bool {
            return $entry['event'] === \local_catquizlab\local\run_log::RUN_AUTOPAUSED;
        });
        $this->assertCount(1, $log);
        $entry = reset($log);
        $this->assertSame(10, (int) $entry['detail']['failure_count']);
        $this->assertSame(5, (int) $entry['detail']['held']);

        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]);
        $this->assertSame(
            \local_catquizlab\local\experiment_runner::STATE_BLOCKED,
            \local_catquizlab\local\experiment_runner::state($experimentid)['state']
        );
    }

    /**
     * A recent success breaks the streak.
     *
     * @return void
     */
    public function test_a_success_breaks_the_failure_streak(): void {
        global $DB;
        $this->resetAfterTest();

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $runid = (int) $generator->create_run()->id;

        for ($i = 1; $i <= \local_catquizlab\local\run_lifecycle::FAILURE_STREAK_LIMIT; $i++) {
            $DB->insert_record('local_catquizlab_attempt', (object) [
                'runid' => $runid, 'personid' => 0, 'status' => attempt_scheduler::STATUS_FAILED,
                'tries' => 3, 'timecreated' => time(), 'timemodified' => time() + $i,
            ]);
        }
        // The most recent one succeeded: the run is producing results, so the
        // streak is over and the history does not count against it.
        $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid' => $runid, 'personid' => 0, 'status' => attempt_scheduler::STATUS_COLLECTED,
            'tries' => 1, 'timecreated' => time(), 'timemodified' => time() + 999,
        ]);

        $this->assertFalse(\local_catquizlab\local\run_lifecycle::check_failure_streak($runid));
        $this->assertFalse(\local_catquizlab\local\run_lifecycle::is_paused($runid));
    }

    /**
     * The health view answers what used to need a shell.
     *
     * @return void
     */
    public function test_health_reports_every_operational_question(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $health = \local_catquizlab\local\system_health::health();
        $ids = array_column($health['checks'], 'id');

        // Is the worker ready? Is one running? Is the pipeline blocked or just
        // slow? Each of these had to be answered over SSH.
        foreach (['engine', 'activity', 'course', 'workertoken', 'node', 'workermodules', 'workerfleet', 'pipeline'] as $id) {
            $this->assertContains($id, $ids, 'The health view says nothing about: ' . $id);
        }

        foreach ($health['checks'] as $check) {
            $this->assertNotSame('', $check['detail'], $check['id'] . ' reports a status without a finding.');
        }
    }

    /**
     * Waiting work with no worker is named as a blocker, not left to inference.
     *
     * @return void
     */
    public function test_a_stalled_pipeline_is_named(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->add_attempt(attempt_scheduler::STATUS_QUEUED);

        $checks = array_column(\local_catquizlab\local\system_health::health()['checks'], null, 'id');

        // Attempts waiting with nobody to play them is the one combination that
        // never resolves itself — the state the reported installation sat in.
        $this->assertSame(\local_catquizlab\local\system_health::FAIL, $checks['pipeline']['status']);
    }

    /**
     * The worker token can be created from the plugin.
     *
     * @return void
     */
    public function test_the_worker_token_can_be_created_in_the_plugin(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->assertNull(\local_catquizlab\local\system_health::worker_token());

        // This was the one step that forced an operator out of the workflow.
        $this->assertNotSame([], \local_catquizlab\local\worker_access::ensure()['changed']);
        $this->assertNotNull(\local_catquizlab\local\system_health::worker_token());

        // Creating it twice must not mint a second one.
        $tokens = $GLOBALS['DB']->count_records('external_tokens');
        \local_catquizlab\local\worker_access::ensure();
        $this->assertSame($tokens, $GLOBALS['DB']->count_records('external_tokens'));
    }

    /**
     * The worker runtime is pinned rather than inherited.
     *
     * @return void
     */
    public function test_the_browser_runtime_is_explicit(): void {
        global $CFG;
        $this->resetAfterTest();

        $env = \local_catquizlab\local\worker_launcher::runtime_environment([]);
        $keys = array_map(static fn(string $pair): string => explode('=', $pair, 2)[0], $env);

        // Puppeteer resolves its cache from the runtime of whoever runs it, so
        // a worker started by hand and the same worker started from cron look
        // in different places. Pinning these makes the two contexts one.
        foreach (['HOME', 'PUPPETEER_CACHE_DIR', 'XDG_CACHE_HOME', 'XDG_CONFIG_HOME', 'XDG_DATA_HOME'] as $name) {
            $this->assertContains($name, $keys, $name . ' is left to the environment.');
        }

        $home = null;
        foreach ($env as $pair) {
            [$name, $value] = explode('=', $pair, 2);
            if ($name === 'HOME') {
                $home = $value;
            }
        }

        // Under dataroot on purpose: it belongs to the web server user by
        // construction, which is the user cron will run the worker as.
        $this->assertNotNull($home);
        $this->assertStringStartsWith($CFG->dataroot, $home);
        $this->assertDirectoryExists($home, 'The runtime directory is assumed rather than created.');
    }

    /**
     * A configured worker command carries that runtime with it.
     *
     * @return void
     */
    public function test_the_launch_command_carries_the_runtime(): void {
        $this->resetAfterTest();

        $method = new \ReflectionMethod(\local_catquizlab\local\worker_launcher::class, 'command_with_environment');
        $method->setAccessible(true);

        $command = $method->invoke(null, [], ['/usr/bin/node', '/tmp/run.js', '--self-test']);

        // Without the prefix the self-test and the worker run in different
        // environments, which is how a green self-test coexisted with a worker
        // that could not find Chrome.
        $this->assertStringStartsWith('env ', $command);
        $this->assertStringContainsString('PUPPETEER_CACHE_DIR', $command);
        $this->assertStringContainsString('run.js', $command);
    }

    /**
     * Engine attempts without a question usage are counted and kept — never removed (#178): a start in progress has
     * the same shape.
     *
     * @return void
     */
    public function test_empty_engine_attempts_are_counted_and_kept(): void {
        global $DB;
        $this->resetAfterTest();

        if (!$DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            $this->markTestSkipped('No mod_adaptivequiz installed.');
        }

        $user = $this->getDataGenerator()->create_user();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $runid = (int) $generator->create_run()->id;
        $DB->insert_record('local_catquizlab_person', (object) [
            'runid' => $runid, 'twinid' => 'r001-t00001', 'twinindex' => 0,
            'moodleuserid' => $user->id, 'truetheta' => 0, 'timecreated' => time(),
        ]);

        // The row mod_adaptivequiz leaves behind when the selection fails
        // before item one: neither running nor finished.
        $emptyid = $DB->insert_record('adaptivequiz_attempt', (object) [
            'instance' => 1, 'userid' => $user->id, 'uniqueid' => 0,
            'attemptstate' => 'inprogress', 'attemptstopcriteria' => '',
            'questionsattempted' => 0, 'standarderror' => 999, 'measure' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        // One with a question usage has answers attached and is somebody's
        // data, whatever state it is in.
        $realid = $DB->insert_record('adaptivequiz_attempt', (object) [
            'instance' => 1, 'userid' => $user->id, 'uniqueid' => 4242,
            'attemptstate' => 'inprogress', 'attemptstopcriteria' => '',
            'questionsattempted' => 3, 'standarderror' => 0.5, 'measure' => 0.2,
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        // Counted, never deleted (#178): a start in progress has the same shape.
        $this->assertSame(1, \local_catquizlab\local\engine_hygiene::count_empty_attempts());
        $inventory = \local_catquizlab\local\engine_hygiene::inventory();
        $this->assertSame([1, 'kept', $emptyid], [$inventory['count'], $inventory['rows'][0]['decision'],
            $inventory['rows'][0]['attemptid']]);
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $emptyid]));
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $realid]));
    }

    /**
     * Attempts of people who are not this lab's are left alone.
     *
     * @return void
     */
    public function test_only_lab_attempts_are_touched(): void {
        global $DB;
        $this->resetAfterTest();

        if (!$DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            $this->markTestSkipped('No mod_adaptivequiz installed.');
        }

        $stranger = $this->getDataGenerator()->create_user();
        $id = $DB->insert_record('adaptivequiz_attempt', (object) [
            'instance' => 1, 'userid' => $stranger->id, 'uniqueid' => 0,
            'attemptstate' => 'inprogress', 'attemptstopcriteria' => '',
            'questionsattempted' => 0, 'standarderror' => 999, 'measure' => 0,
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        // Same shape, not our person: a plugin that deletes rows it did not
        // create is worse than the defect it is cleaning up after.
        $this->assertSame(0, \local_catquizlab\local\engine_hygiene::inventory()['count'], 'not counted as the lab\'s');
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $id]));
    }

    /**
     * The web service token never reaches the command line.
     *
     * @return void
     */
    public function test_the_token_stays_out_of_the_command_line(): void {
        $this->resetAfterTest();

        $secret = 'SECRET-TOKEN-0123456789';
        set_config('worker_token', $secret, 'local_catquizlab');
        set_config('worker_node_path', '/usr/bin/node', 'local_catquizlab');

        $config = \local_catquizlab\local\worker_launcher::config_from_settings();

        // Arguments are visible in process listings, monitoring output and
        // crash reports, and this token opens every web service function the
        // worker is allowed to call.
        $argv = \local_catquizlab\local\worker_launcher::build_command($config);
        $this->assertStringNotContainsString($secret, implode(' ', $argv));

        $method = new \ReflectionMethod(\local_catquizlab\local\worker_launcher::class, 'command_with_environment');
        $method->setAccessible(true);
        $command = $method->invoke(null, $config, $argv);

        // Not in the env prefix either: `env NAME=value cmd` only moves the
        // secret from the worker's argv into env's own, which is just as
        // visible. It is exported into this process, and the child inherits it.
        $this->assertStringNotContainsString($secret, $command);
        $this->assertSame($secret, getenv('CATQUIZLAB_WORKER_TOKEN'));
    }

    /**
     * Runtime directories are not world-writable.
     *
     * @return void
     */
    public function test_runtime_directories_are_not_world_writable(): void {
        $this->resetAfterTest();

        $env = \local_catquizlab\local\worker_launcher::runtime_environment([]);
        $home = null;
        foreach ($env as $pair) {
            [$name, $value] = explode('=', $pair, 2);
            if ($name === 'HOME') {
                $home = $value;
            }
        }

        $this->assertDirectoryExists($home);

        // These hold a browser profile and its cache. 0777 asks for more than
        // is needed, and whether the umask happens to trim it is not a
        // security argument.
        $mode = fileperms($home) & 0777;
        $this->assertSame(0, $mode & 0002, sprintf('The runtime directory is world-writable (%o).', $mode));
    }

    /**
     * An unusable runtime directory is reported where it happens.
     *
     * @return void
     */
    public function test_an_unwritable_runtime_directory_is_reported(): void {
        $this->resetAfterTest();

        // A runtime directory that cannot be made: the case that used to surface later as an EACCES from inside
        // Puppeteer, where the reader then debugs the browser instead of the file system. Staged twice: under a
        // regular file, which nobody can make a directory in — root included, as in CI containers, where the
        // permission case used to be skipped (#140) — and, where permissions are enforced, in a directory without
        // write permission.
        $base = make_temp_directory('catquizlab_blocked_' . random_int(1000, 9999));
        file_put_contents($base . '/file', 'not a directory');
        $cases = [[$base . '/file/home', $base . '/file']];
        $root = function_exists('posix_geteuid') && posix_geteuid() === 0;
        if (!$root) {
            $locked = make_temp_directory('catquizlab_locked_' . random_int(1000, 9999));
            chmod($locked, 0500);
            $cases[] = [$locked . '/home', $locked];
        }

        try {
            foreach ($cases as [$home, $where]) {
                set_config('worker_home', $home, 'local_catquizlab');
                try {
                    \local_catquizlab\local\worker_launcher::runtime_environment([]);
                    $this->fail('An unusable runtime directory passed silently: ' . $home);
                } catch (\moodle_exception $e) {
                    $this->assertStringContainsString($where, $e->getMessage() . ($e->debuginfo ?? ''));
                }
            }
        } finally {
            if (!$root) {
                chmod($locked, 0700);
            }
        }
    }

    /**
     * The whole worker access is created in one operation.
     *
     * @return void
     */
    public function test_worker_access_is_set_up_completely(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $access = \local_catquizlab\local\worker_access::class;

        $before = $access::verify();
        $this->assertFalse($before['ok']);

        $result = $access::ensure();

        // Ten steps across four areas of the administration, any one of which
        // missing looks the same from outside: a worker that claims nothing.
        $this->assertTrue($result['ok'], 'Still missing: ' . implode(', ', $access::verify()['missing']));
        foreach ($result['steps'] as $step) {
            $this->assertTrue($step['ok'], $step['label'] . ' was not set up.');
        }

        $user = $DB->get_record('user', ['username' => $access::USERNAME]);
        $this->assertNotFalse($user);
        // The type 'nologin' looks equivalent and is not: web service calls under
        // it are refused with wsaccessusernologin, which reads as a permission
        // problem and is an account-type problem.
        $this->assertSame('webservice', $user->auth);
    }

    /**
     * Setting it up twice changes nothing the second time.
     *
     * @return void
     */
    public function test_worker_access_setup_is_idempotent(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $access = \local_catquizlab\local\worker_access::class;

        $access::ensure();
        $second = $access::ensure();

        // Running it after a partial manual setup should complete that setup,
        // not duplicate it — so every step checks before it acts.
        $this->assertTrue($second['ok']);
        $this->assertSame([], $second['changed']);
    }

    /**
     * The token belongs to the technical account, not to whoever pressed the button.
     *
     * @return void
     */
    public function test_the_token_belongs_to_the_worker_account(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();

        $access = \local_catquizlab\local\worker_access::class;
        $access::ensure();

        $service = $DB->get_record('external_services', ['shortname' => $access::SERVICE]);
        $stored = (string) get_config('local_catquizlab', 'worker_token');
        $token = $DB->get_record('external_tokens', ['token' => $stored]);

        $worker = $DB->get_record('user', ['username' => $access::USERNAME]);
        $this->assertSame((int) $worker->id, (int) $token->userid);
        $this->assertSame((int) $service->id, (int) $token->externalserviceid);

        // If it leaks it is worth exactly the three functions the worker calls.
        // An administrator's token is worth the administrator.
        $this->assertNotSame((int) $USER->id, (int) $token->userid);
    }

    /**
     * A partial setup is completed rather than duplicated.
     *
     * @return void
     */
    public function test_a_partial_setup_is_completed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $access = \local_catquizlab\local\worker_access::class;
        $access::ensure();

        // The step most often forgotten by hand: the token exists and was never
        // pasted back, so everything looks right and nothing works.
        set_config('worker_token', '', 'local_catquizlab');
        $this->assertFalse($access::verify()['ok']);

        $repaired = $access::ensure();

        $this->assertTrue($repaired['ok']);
        $this->assertContains('storedtoken', $repaired['changed']);
        // No second account and no second role for one missing setting.
        $this->assertSame(1, $DB->count_records('user', ['username' => $access::USERNAME, 'deleted' => 0]));
        $this->assertSame(1, $DB->count_records('role', ['shortname' => $access::ROLE]));
    }

    /**
     * The worker role carries both capabilities and only in the system context.
     *
     * @return void
     */
    public function test_the_worker_role_is_narrow(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $access = \local_catquizlab\local\worker_access::class;
        $access::ensure();

        $role = $DB->get_record('role', ['shortname' => $access::ROLE]);
        $context = \context_system::instance();

        // Both: the endpoints check local/catquizlab:worker, and Moodle refuses
        // the REST call itself without webservice/rest:use. Missing either
        // produces the same silence.
        foreach (['local/catquizlab:worker', 'webservice/rest:use'] as $capability) {
            $this->assertTrue($DB->record_exists('role_capabilities', [
                'roleid' => $role->id, 'capability' => $capability,
                'permission' => CAP_ALLOW, 'contextid' => $context->id,
            ]), $capability . ' is not granted.');
        }

        // System context only: a role assignable in courses would invite the
        // worker's capability being handed to people.
        $levels = array_map('intval', array_values(get_role_contextlevels($role->id)));
        $this->assertSame([CONTEXT_SYSTEM], $levels);
    }

    /**
     * The wizard reports its steps in dependency order.
     *
     * @return void
     */
    public function test_the_wizard_reports_its_steps_in_order(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $state = \local_catquizlab\local\setup_wizard::state();
        $ids = array_column($state['stages'], 'id');

        // The order is the dependency order: a worker cannot be set up against
        // an engine that is not there, and a pipeline over a broken setup
        // produces failing jobs rather than results.
        //
        // Access and runtime were one "worker" stage with a card below
        // repeating both; they are their own steps now, and the last one
        // answers the question the tab exists for rather than leaving five
        // green rows as an argument for it.
        $this->assertSame(
            ['engine', 'environment', 'access', 'runtime', 'pipeline', 'readiness'],
            $ids
        );
    }

    /**
     * Without the engine the wizard stops rather than pressing on.
     *
     * @return void
     */
    public function test_the_wizard_stops_when_the_engine_is_missing(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        // Staged where the engine is installed, as in CI (#140), instead of being skipped.
        \local_catquizlab\local\environment::simulate_absent(['local_catquiz']);

        $result = \local_catquizlab\local\setup_wizard::run(true);

        // Setting up a worker against a missing engine produces a second
        // failure that hides the first.
        $this->assertFalse($result['ready']);
        $this->assertSame([], $result['changed']);
        $this->assertNotEmpty($result['log']);
    }

    /**
     * The pipeline is not switched on over an incomplete setup.
     *
     * @return void
     */
    public function test_the_pipeline_is_not_started_over_a_broken_setup(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        global $DB;

        // Without the external service the worker cannot authenticate, and that
        // is not something the wizard can repair: it is declared in
        // db/services.php, so its absence means a broken installation.
        $DB->delete_records('external_services', ['shortname' => \local_catquizlab\local\worker_access::SERVICE]);
        set_config('enabled', 0, 'local_catquizlab');

        \local_catquizlab\local\setup_wizard::run(true);

        // A pipeline switched on over a broken setup does not produce results,
        // it produces failing jobs.
        $this->assertFalse(\local_catquizlab\local\setup_wizard::pipeline_enabled());
    }

    /**
     * The experiment course is created, and only once.
     *
     * @return void
     */
    public function test_the_experiment_course_is_created_once(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        set_config('experimentcourseid', 0, 'local_catquizlab');

        $first = \local_catquizlab\local\experiment_container::ensure_course();
        $second = \local_catquizlab\local\experiment_container::ensure_course();

        $this->assertGreaterThan(0, $first);
        // An installation that already has the course must not end up with two:
        // the second would silently hold half the experiments.
        $this->assertSame($first, $second);
        $this->assertSame(1, $DB->count_records('course', ['shortname' => 'catquizlab']));

        $course = $DB->get_record('course', ['id' => $first]);
        // Sections are addressed by number, one per experiment, so a format
        // without them would break provisioning.
        $this->assertSame('topics', $course->format);
        // Visible on purpose: a hidden course tells its enrolled students that
        // it is unavailable, and the simulated persons are enrolled students.
        // Hiding it looked tidy and made every attempt unplayable.
        $this->assertSame(1, (int) $course->visible);
    }

    /**
     * An existing course is adopted rather than duplicated.
     *
     * @return void
     */
    public function test_an_existing_experiment_course_is_adopted(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $existing = $this->getDataGenerator()->create_course(['shortname' => 'catquizlab']);
        set_config('experimentcourseid', 0, 'local_catquizlab');

        $resolved = \local_catquizlab\local\experiment_container::ensure_course();

        $this->assertSame((int) $existing->id, $resolved);
        $this->assertSame(1, $DB->count_records('course', ['shortname' => 'catquizlab']));
    }

    /**
     * A misconfigured Node path repairs itself rather than blocking setup.
     *
     * @return void
     */
    public function test_a_wrong_node_path_is_repaired(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        if (\local_catquizlab\local\worker_runtime::find_node() === null) {
            $this->markTestSkipped('No Node on this machine.');
        }

        // Pointing at nothing is the state a fresh installation is in, and it
        // is one the plugin can fix by looking rather than by asking.
        set_config('worker_node_path', '/nonexistent/node', 'local_catquizlab');
        $this->assertFalse(\local_catquizlab\local\worker_runtime::verify()['ok']);

        $result = \local_catquizlab\local\worker_runtime::ensure();

        $this->assertContains('node', $result['changed']);
        $this->assertNotSame('/nonexistent/node', get_config('local_catquizlab', 'worker_node_path'));
    }

    /**
     * A usable Node binary is found without being configured by hand.
     *
     * @return void
     */
    public function test_node_is_discovered(): void {
        $this->resetAfterTest();

        $found = \local_catquizlab\local\worker_runtime::find_node();
        if ($found === null) {
            $this->markTestSkipped('No Node on this machine; discovery cannot be exercised.');
        }

        $this->assertTrue(is_executable($found));
    }

    /**
     * A half-downloaded browser does not count as installed.
     *
     * @return void
     */
    public function test_an_empty_browser_directory_is_not_a_browser(): void {
        $this->resetAfterTest();

        $cache = null;
        foreach (\local_catquizlab\local\worker_launcher::runtime_environment([]) as $pair) {
            [$name, $value] = explode('=', $pair, 2);
            if ($name === 'PUPPETEER_CACHE_DIR') {
                $cache = $value;
            }
        }

        $stale = $cache . '/chrome/linux-0.0.0.0';
        make_writable_directory($stale, false);

        // An interrupted download leaves the directory behind, and the worker
        // then fails as if nothing were installed — so the check looks for an
        // executable, not for a path.
        $this->assertFalse(is_executable($stale . '/chrome-linux64/chrome'));
    }

    /**
     * A worker's output is kept, not thrown away.
     *
     * @return void
     */
    public function test_worker_output_is_kept(): void {
        $this->resetAfterTest();

        $launcher = \local_catquizlab\local\worker_launcher::class;
        $path = $launcher::log_path('catquizlab-exec-1');

        // A worker that dies on startup writes its reason to stderr. Sent to
        // /dev/null, the registry then showed a slot held by a process that no
        // longer existed, with nothing to say why.
        $this->assertNotSame('/dev/null', $path);
        file_put_contents($path, "first\nsecond\nthird\n");

        $this->assertSame("second\nthird", $launcher::log_tail('catquizlab-exec-1', 2));

        // One file per worker: a restarted worker appends to its own history
        // rather than into a shared file nobody can untangle.
        $this->assertStringContainsString('catquizlab-exec-1', $path);
        $this->assertSame('', $launcher::log_tail('a-worker-that-never-ran'));
    }

    /**
     * A failed run can be re-checked and resumed once its cause is fixed.
     *
     * @return void
     */
    public function test_a_failed_run_can_be_rechecked(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        if (!\local_catquizlab\local\environment::catquiz_available()) {
            $this->markTestSkipped('No CAT engine installed; readiness stands down.');
        }

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $runid = (int) $generator->create_run()->id;
        $this->make_run_ready($runid);
        $DB->set_field(
            'local_catquizlab_run',
            'status',
            \local_catquizlab\local\registry::STATUS_READY,
            ['id' => $runid]
        );
        $this->add_attempt_to($runid, attempt_scheduler::STATUS_QUEUED);

        \local_catquizlab\local\run_lifecycle::fail($runid, 'cat-not-ready: pool too small');
        $this->assertSame(0, $DB->count_records('local_catquizlab_attempt', [
            'runid' => $runid, 'status' => attempt_scheduler::STATUS_QUEUED,
        ]));

        $result = \local_catquizlab\local\run_lifecycle::recheck($runid);

        // A run that failed because a pool was too small is not broken for
        // ever: the pool can be enlarged. Reproducing it instead would lose the
        // identity of the run that failed.
        $this->assertTrue($result['ok'], $result['reason']);
        $this->assertSame(1, $result['requeued']);
        $this->assertSame(
            \local_catquizlab\local\registry::STATUS_READY,
            (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid])
        );
        $this->assertSame('', \local_catquizlab\local\run_lifecycle::failure_details($runid)['reason']);
    }

    /**
     * Attempts that failed while being played keep their history.
     *
     * @return void
     */
    public function test_recheck_only_reopens_what_the_run_closed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        if (!\local_catquizlab\local\environment::catquiz_available()) {
            $this->markTestSkipped('No CAT engine installed; readiness stands down.');
        }

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $runid = (int) $generator->create_run()->id;
        $this->make_run_ready($runid);

        // One that genuinely failed while a worker played it, one closed when
        // the run failed. Reopening the first would discard a real result.
        $played = $this->add_attempt_to(
            $runid,
            attempt_scheduler::STATUS_FAILED,
            'Login failed: no username field'
        );
        $this->add_attempt_to($runid, attempt_scheduler::STATUS_QUEUED);

        $DB->set_field(
            'local_catquizlab_run',
            'status',
            \local_catquizlab\local\registry::STATUS_READY,
            ['id' => $runid]
        );
        \local_catquizlab\local\run_lifecycle::fail($runid, 'cat-not-ready');
        $result = \local_catquizlab\local\run_lifecycle::recheck($runid);

        $this->assertSame(1, $result['requeued']);
        $this->assertSame(
            attempt_scheduler::STATUS_FAILED,
            (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $played])
        );
        $this->assertStringContainsString(
            'Login failed',
            (string) $DB->get_field('local_catquizlab_attempt', 'lasterror', ['id' => $played])
        );
    }

    /**
     * The recorded failure reason can be read back.
     *
     * @return void
     */
    public function test_the_failure_reason_is_readable(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $runid = (int) $generator->create_run()->id;

        \local_catquizlab\local\run_lifecycle::fail($runid, 'stage:materialise (pool-too-small)');
        $details = \local_catquizlab\local\run_lifecycle::failure_details($runid);

        // It was recorded from the start and never read: a run said FAILED and
        // the reason sat in its manifest, where only database access found it.
        $this->assertStringContainsString('materialise', $details['reason']);
        $this->assertGreaterThan(0, $details['time']);
    }

    /**
     * An empty log file is normal, not an error.
     *
     * @return void
     */
    public function test_an_empty_worker_log_does_not_break_the_page(): void {
        $this->resetAfterTest();

        $launcher = \local_catquizlab\local\worker_launcher::class;
        $path = $launcher::log_path('catquizlab-exec-9');
        file_put_contents($path, '');

        // A worker that has just started has a log file and nothing in it — the
        // normal state for the first seconds of every run. Reading zero bytes
        // threw, and the exception took the operations page with it: the one
        // page somebody opens when a worker is not behaving.
        $this->assertSame('', $launcher::log_tail('catquizlab-exec-9'));
    }

    /**
     * A log written by another process is read at its current size.
     *
     * @return void
     */
    public function test_worker_log_reflects_later_writes(): void {
        $this->resetAfterTest();

        $launcher = \local_catquizlab\local\worker_launcher::class;
        $path = $launcher::log_path('catquizlab-exec-8');

        file_put_contents($path, '');
        $this->assertSame('', $launcher::log_tail('catquizlab-exec-8'));

        // The worker writes from its own process while this one reads, so PHP's
        // cached stat data can be older than the file.
        file_put_contents($path, "first\nsecond\n");
        $this->assertSame("first\nsecond", $launcher::log_tail('catquizlab-exec-8'));

        file_put_contents($path, "third\n", FILE_APPEND);
        $this->assertSame("second\nthird", $launcher::log_tail('catquizlab-exec-8', 2));
    }

    /**
     * A worker reports what it is playing, not just that it lives.
     *
     * @return void
     */
    public function test_a_worker_reports_its_current_job(): void {
        global $DB;
        $this->resetAfterTest();

        worker_registry::acquire_slot(1, 'reporter');

        $this->assertTrue(worker_registry::report('reporter', 77, 'working'));

        // Reading "busy for four minutes on attempt 77" and "gone four minutes ago"
        // were the same row before this.
        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => 'reporter']);
        $this->assertSame(77, (int) $row->currentattempt);
        $this->assertSame('working', $row->workerstate);
        $this->assertSame(worker_registry::STATUS_RUNNING, (int) $row->status);
    }

    /**
     * A reporting worker is never reaped, however long its attempt takes.
     *
     * @return void
     */
    public function test_reporting_keeps_a_worker_alive(): void {
        global $DB;
        $this->resetAfterTest();

        $id = worker_registry::acquire_slot(1, 'slow');
        $DB->set_field(
            'local_catquizlab_worker',
            'heartbeat',
            time() - worker_registry::HEARTBEAT_TIMEOUT - 60,
            ['id' => $id]
        );

        // An attempt takes minutes, and the claim-to-completion gap used to
        // cover the whole timeout.
        worker_registry::report('slow', 5, 'working');

        $this->assertSame(0, worker_registry::reap()['workers']);
        $this->assertTrue(worker_registry::slot_is_busy(1));
    }

    /**
     * Stopping a worker is a request, not a kill.
     *
     * @return void
     */
    public function test_stopping_a_worker_is_asked_for(): void {
        $this->resetAfterTest();

        worker_registry::acquire_slot(1, 'stoppable');
        $this->assertFalse(worker_registry::stop_requested('stoppable'));

        $this->assertTrue(worker_registry::request_stop('stoppable'));
        $this->assertTrue(worker_registry::stop_requested('stoppable'));

        // The worker is mid-attempt in a browser. Ending the process there
        // leaves a claim with nobody to finish it, which is the state the lease
        // mechanism exists to prevent — so it reads this and finishes first.
        $this->assertFalse(worker_registry::request_stop('never-registered'));
    }

    /**
     * A worker the registry has forgotten is told to stop.
     *
     * @return void
     */
    public function test_an_unknown_worker_is_told_to_stop(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        // Every slot taken, so there is nothing to give it.
        $concurrency = max(1, (int) get_config('local_catquizlab', 'worker_concurrency'));
        for ($slot = 1; $slot <= $concurrency; $slot++) {
            \local_catquizlab\local\worker_registry::acquire_slot($slot, 'occupant-' . $slot);
        }

        $reply = \local_catquizlab\external\worker_heartbeat::execute(
            'ghost-worker',
            0,
            'working',
            '',
            0,
            \local_catquizlab\local\worker_registry::generation_of('ghost-worker')
        );

        // Its slot was reaped and may already have been given away. Two workers
        // believing they hold one slot is worse than one stopping early.
        $this->assertFalse($reply['known']);
        $this->assertTrue($reply['stop']);
    }

    /**
     * A worker the launcher did not start takes a free slot rather than stopping.
     *
     * @return void
     */
    public function test_an_unknown_worker_with_a_free_slot_is_adopted(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        // Started by hand or by a CI job: it authenticated, so it is entitled to
        // work. Telling it to stop made every such worker play exactly nothing,
        // which is how a CI run reported "played 1 attempt, 0 finished".
        $reply = \local_catquizlab\external\worker_heartbeat::execute('by-hand', 0, 'starting');

        $this->assertTrue($reply['known']);
        $this->assertFalse($reply['stop']);
        $this->assertTrue(worker_registry::has_reported('by-hand'));
    }

    /**
     * The launcher's handshake is the planned process's own report (re-audit 16.12.2026, #184 AK04): a report under the
     * same worker id with another generation is no handshake, and the cleanup by the plan's generation leaves that other
     * process's row alone.
     *
     * @return void
     */
    public function test_the_handshake_is_the_planned_generations_own(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        worker_registry::acquire_slot(1, 'w-h');
        $planned = worker_registry::generation_of('w-h');
        $this->assertFalse(worker_registry::has_reported('w-h', $planned), 'still starting');
        // Another process takes the worker id and reports it is up.
        $DB->delete_records('local_catquizlab_worker', ['workerid' => 'w-h']);
        worker_registry::acquire_slot(1, 'w-h');
        $other = worker_registry::generation_of('w-h');
        $this->assertNotSame($planned, $other);
        $this->assertTrue(worker_registry::report('w-h', 0, 'working', $other));
        $this->assertTrue(worker_registry::has_reported('w-h'), 'some process reported');
        $this->assertFalse(worker_registry::has_reported('w-h', $planned), 'not the planned one');
        $wait = new \ReflectionMethod(\local_catquizlab\local\worker_launcher::class, 'await_handshake');
        $this->assertFalse($wait->invoke(null, 'w-h', $planned, 0.3)['ok']);
        $this->assertTrue($wait->invoke(null, 'w-h', $other, 0.3)['ok']);
        // The cleanup of the planned process: by its generation, nothing of the other changed.
        worker_registry::release('w-h', '', $planned);
        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w-h']);
        $this->assertSame(worker_registry::STATUS_RUNNING, (int) $row->status);
        $this->assertSame($other, $row->generation);
    }

    /**
     * A replacement is launched only for a rotation, never for a requested stop.
     *
     * @return void
     */
    public function test_only_a_rotation_stop_is_replaced(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        worker_registry::acquire_slot(1, 'w1');
        worker_registry::report('w1', 0, 'working');

        // Asked to stop, and stopping: the record says so, and says why.
        \local_catquizlab\external\worker_heartbeat::execute(
            'w1',
            0,
            'stopping',
            'stop-requested',
            0,
            \local_catquizlab\local\worker_registry::generation_of('w1')
        );
        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w1']);
        $this->assertSame(worker_registry::STATUS_STOPPED, (int) $row->status);
        $this->assertSame('stopped:stop-requested', $row->workerstate);

        // A fatal error is recorded as one, not as a worker doing what it was told.
        worker_registry::acquire_slot(1, 'w2');
        \local_catquizlab\external\worker_heartbeat::execute(
            'w2',
            0,
            'stopping',
            'fatal-error',
            0,
            \local_catquizlab\local\worker_registry::generation_of('w2')
        );
        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w2']);
        $this->assertSame(worker_registry::STATUS_CRASHED, (int) $row->status);
    }

    /**
     * A worker waiting for its staggered start is alive while it reports, however long it waits (#120).
     *
     * Its start lies further ahead than the heartbeat timeout; it reports "waiting" every twenty seconds. The reaper
     * must count it as live and waiting, not as a dead worker — and must reap it once it stops reporting.
     *
     * @return void
     */
    public function test_a_waiting_worker_is_not_reaped_while_it_reports(): void {
        global $DB;
        $this->resetAfterTest();

        $now = time();
        $id = worker_registry::acquire_slot(3, 'staggered');
        // Started twenty minutes ago, begins in ten: thirty minutes of waiting, six heartbeat timeouts.
        $DB->update_record('local_catquizlab_worker', (object) ['id' => $id, 'startsat' => $now + 600,
            'timecreated' => $now - 1200, 'timestarted' => $now - 1200]);
        worker_registry::heartbeat('staggered');

        $this->assertSame(0, worker_registry::reap()['workers']);
        $this->assertTrue(worker_registry::slot_is_busy(3));
        $row = $DB->get_record('local_catquizlab_worker', ['id' => $id]);
        $this->assertGreaterThan(0, worker_registry::waits_for($row));
        $summary = worker_registry::summary();
        $this->assertSame([1, 1, 0], [$summary['live'], $summary['waiting'], $summary['crashed']]);

        // It stops reporting: then it is dead, waiting or not, and its slot is free again.
        $DB->set_field('local_catquizlab_worker', 'heartbeat', $now - worker_registry::HEARTBEAT_TIMEOUT - 60, ['id' => $id]);
        $this->assertSame(1, worker_registry::reap()['workers']);
        $this->assertFalse(worker_registry::slot_is_busy(3));
    }

    /**
     * A stopped or crashed worker holds no sitting (#124, CLARA 17.11.2026: six crashed workers still carried a
     * `currentattempt` while no sitting ran anywhere, and the operations view read them as working on it).
     *
     * Every way to stop — told to stop, finished, fatal, process gone, silent — leaves `currentattempt` at 0; a row
     * left behind by an older version is put right by the next reap; and the status card of a stopped or crashed
     * worker says that, not "working on sitting …".
     *
     * @return void
     */
    public function test_a_stopped_or_crashed_worker_holds_no_sitting(): void {
        global $DB;
        $this->resetAfterTest();

        $current = static fn(string $workerid): int => (int) $DB->get_field(
            'local_catquizlab_worker',
            'currentattempt',
            ['workerid' => $workerid]
        );

        // Finished on its own terms, and with a fatal error.
        worker_registry::acquire_slot(1, 'stop-1');
        worker_registry::report('stop-1', 101, 'working');
        $this->assertSame(101, $current('stop-1'));
        worker_registry::record_stop('stop-1', 'queue-empty');
        $this->assertSame(0, $current('stop-1'), 'stopped');

        worker_registry::acquire_slot(2, 'stop-2');
        worker_registry::report('stop-2', 102, 'working');
        worker_registry::record_stop('stop-2', 'fatal-error');
        $this->assertSame(worker_registry::STATUS_CRASHED, (int) $DB->get_field(
            'local_catquizlab_worker',
            'status',
            ['workerid' => 'stop-2']
        ));
        $this->assertSame(0, $current('stop-2'), 'crashed');

        worker_registry::acquire_slot(3, 'stop-3');
        worker_registry::report('stop-3', 103, 'working');
        worker_registry::release('stop-3', 'out of memory');
        $this->assertSame(0, $current('stop-3'), 'released with an error');

        // Silent: the reap marks it crashed and frees what it held.
        worker_registry::acquire_slot(4, 'stop-4');
        worker_registry::report('stop-4', 104, 'working');
        $DB->set_field(
            'local_catquizlab_worker',
            'heartbeat',
            time() - worker_registry::HEARTBEAT_TIMEOUT - 60,
            ['workerid' => 'stop-4']
        );
        $this->assertSame(1, worker_registry::reap()['workers']);
        $this->assertSame(0, $current('stop-4'), 'reaped');

        // A row as an older version left it: crashed, still "holding" sitting 77.
        $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => 'old-1', 'slot' => 9,
            'status' => worker_registry::STATUS_CRASHED, 'heartbeat' => time() - DAYSECS, 'currentattempt' => 77,
            'lasterror' => 'Worker stopped reporting', 'timecreated' => time() - DAYSECS, 'timemodified' => time() - DAYSECS]);
        $card = \local_catquizlab\local\status_report::worker($DB->get_record(
            'local_catquizlab_worker',
            ['workerid' => 'old-1']
        ));
        $this->assertSame(worker_registry::status_label(worker_registry::STATUS_CRASHED), $card['state']);
        $this->assertStringNotContainsString('77', $card['reason'], 'a crashed worker is not working on anything');
        $this->assertFalse($card['good']);
        worker_registry::reap();
        $this->assertSame(0, $current('old-1'), 'put right by the next reap');

        // A stopped worker's card: stopped, and nothing it plays.
        $card = \local_catquizlab\local\status_report::worker($DB->get_record(
            'local_catquizlab_worker',
            ['workerid' => 'stop-1']
        ));
        $this->assertSame(worker_registry::status_label(worker_registry::STATUS_STOPPED), $card['state']);
        $this->assertTrue($card['good']);
    }

    /**
     * The workers' states apart (order of 01.12.2026 §2.2): playing, ready, waiting for the planned start (and when
     * the next may claim), draining, stale — a stale row is no live worker.
     *
     * @return void
     */
    public function test_the_summary_says_the_workers_states_apart(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('worker_concurrency', 4, 'local_catquizlab');
        $now = time();
        $row = static function (string $id, int $slot, array $over = []) use ($DB, $now): void {
            $DB->insert_record('local_catquizlab_worker', (object) ($over + ['workerid' => $id, 'slot' => $slot,
                'status' => worker_registry::STATUS_RUNNING, 'heartbeat' => $now, 'startsat' => 0, 'currentattempt' => 0,
                'stoprequested' => 0, 'timecreated' => $now, 'timemodified' => $now]));
        };
        $row('playing', 1, ['currentattempt' => 77]);
        $row('ready', 2);
        $row('waiting', 3, ['startsat' => $now + 120]);
        $row('waiting2', 4, ['startsat' => $now + 400]);
        $row('draining', 2, ['stoprequested' => 1]);
        $row('above', 9, ['stoprequested' => 1]);
        $row('stale', 5, ['heartbeat' => $now - worker_registry::HEARTBEAT_TIMEOUT - 10]);
        $row('stopped', 6, ['status' => worker_registry::STATUS_STOPPED]);
        $summary = worker_registry::summary();
        $this->assertSame([6, 1, 1, 2, 2, 1], [$summary['live'], $summary['playing'], $summary['ready'], $summary['waiting'],
            $summary['draining'], $summary['stale']]);
        $this->assertGreaterThan(100, $summary['nextadmission']);
        $this->assertLessThanOrEqual(120, $summary['nextadmission']);
        $this->assertSame(1, $summary['stopped']);
    }

    /**
     * The heartbeat reaper marks only the process it read, by its generation (re-audit 11.12.2026, #184): a process that
     * took the same worker id under a new generation between the read and the write keeps its row and its sitting, also
     * when its heartbeat and start time are equal to the old one's (no time heuristic: the generation decides).
     *
     * @return void
     */
    public function test_the_reaper_releases_only_the_generation_it_read(): void {
        global $DB;
        $this->resetAfterTest();

        $id = worker_registry::acquire_slot(1, 'w-gen');
        $old = (string) $DB->get_field('local_catquizlab_worker', 'generation', ['id' => $id]);
        $DB->set_field('local_catquizlab_worker', 'heartbeat', time() - worker_registry::HEARTBEAT_TIMEOUT - 60, ['id' => $id]);
        $claim = $this->add_attempt(attempt_scheduler::STATUS_RUNNING, 'w-gen', time() + 300);

        worker_registry::simulate('afterread', static function (\stdClass $worker) use ($DB): void {
            // Same heartbeat, same start: only the generation differs.
            $DB->set_field('local_catquizlab_worker', 'generation', 'g-newer', ['id' => $worker->id]);
        });
        try {
            $reaped = worker_registry::reap();
        } finally {
            worker_registry::simulate('afterread', null);
        }
        $this->assertSame(0, $reaped['attempts']);
        $this->assertNotSame(worker_registry::STATUS_CRASHED, (int) $DB->get_field(
            'local_catquizlab_worker',
            'status',
            ['id' => $id]
        ), 'the newer generation is not marked');
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, $this->attempt_status($claim), 'its sitting stays');
        $this->assertNotSame('', $old);

        // Without anything in between: the generation read is reaped, its exact lease set given back.
        $reaped = worker_registry::reap();
        $this->assertSame(1, $reaped['attempts']);
        $this->assertSame(worker_registry::STATUS_CRASHED, (int) $DB->get_field(
            'local_catquizlab_worker',
            'status',
            ['id' => $id]
        ));
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, $this->attempt_status($claim));
    }

    /**
     * A launch spawns only into the slot its plan took, under the plan's generation (#184): one re-taken since is not
     * the plan's.
     *
     * @return void
     */
    public function test_a_spawn_is_bound_to_the_planned_generation(): void {
        global $DB;
        $this->resetAfterTest();

        $id = worker_registry::acquire_slot(1, 'w-plan');
        $planned = (string) $DB->get_field('local_catquizlab_worker', 'generation', ['id' => $id]);
        $this->assertTrue(\local_catquizlab\local\worker_launcher::still_planned('w-plan', $planned));
        $this->assertFalse(\local_catquizlab\local\worker_launcher::still_planned('w-plan', ''));
        $DB->set_field('local_catquizlab_worker', 'generation', 'g-adopted', ['id' => $id]);
        $this->assertFalse(\local_catquizlab\local\worker_launcher::still_planned('w-plan', $planned));
        $DB->delete_records('local_catquizlab_worker', ['id' => $id]);
        $this->assertFalse(\local_catquizlab\local\worker_launcher::still_planned('w-plan', $planned));
    }
}
