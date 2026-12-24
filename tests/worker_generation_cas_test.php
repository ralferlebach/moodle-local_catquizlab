<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_catquizlab;

use local_catquizlab\external\job_claim;
use local_catquizlab\external\job_complete;
use local_catquizlab\external\worker_heartbeat;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\registry;
use local_catquizlab\local\worker_capacity;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_registry::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_capacity::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\job_complete::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\worker_heartbeat::class)]
/**
 * Worker generations against the server's own writes (#184 AK01/AK02/AK04, DoD02; re-audit 08.12.2026).
 *
 * The re-audit named four places where the server wrote a worker's row by its id alone, or let a call without a
 * generation stand for a live process:
 * - the drain asked whichever process held the row;
 * - the reaper of dead processes marked it;
 * - a "starting" heartbeat without a generation took over a live process's identity: new generation, the live process
 *   fenced out, its lease voided;
 * - a completion report of an unknown or reaped process was applied.
 *
 * And the drain ran on the load guard's temporary limit, so a throttle became a permanent stop. Each case below is RED
 * with the classes of 0.7.98 (`release/0.7.98/catquizlab`) and GREEN now; the multi-process form of the same races is
 * `cli/identity_race.php`, case "registry".
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\worker_registry
 * @covers     \local_catquizlab\local\worker_capacity
 * @covers     \local_catquizlab\external\job_complete
 * @covers     \local_catquizlab\external\worker_heartbeat
 */
final class worker_generation_cas_test extends \advanced_testcase {
    /**
     * A run in progress with one sitting leased to a worker, and that worker registered and live.
     *
     * @param string $workerid The worker.
     * @return array{0: int, 1: int} The sitting and the run.
     */
    protected function leased(string $workerid): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['status' => registry::STATUS_RUNNING]);
        $person = $generator->create_person(['runid' => $run->id]);
        $sitting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
            'personid' => $person->id, 'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'executionid' => 1,
            'leaseowner' => $workerid, 'leaseexpires' => time() + 600, 'timecreated' => time(), 'timemodified' => time()]);

        return [$sitting, (int) $run->id];
    }

    /**
     * The drain asks only the process it read: the same worker id registered again in between is not asked. RED with
     * worker_capacity.php of 0.7.98: the request was written by the row id, and the new process was asked to stop.
     *
     * @return void
     */
    public function test_a_drain_asks_only_the_process_it_read(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('worker_concurrency', 2, 'local_catquizlab');
        foreach ([1, 2, 3] as $slot) {
            worker_registry::acquire_slot($slot, 'w-' . $slot);
            worker_registry::heartbeat('w-' . $slot);
        }
        $read = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w-3']);
        // A new process of w-3 registers between the drain's read and its write.
        $DB->set_field('local_catquizlab_worker', 'timestarted', (int) $read->timestarted - 5, ['workerid' => 'w-3']);
        $read = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w-3']);
        $this->assertNotNull(worker_registry::acquire_slot(3, 'w-3'));
        $this->assertNotSame((string) $read->generation, worker_registry::generation_of('w-3'));

        $this->assertFalse(worker_registry::ask_to_stop($read, time()), 'the process read is gone');
        $this->assertSame(0, (int) $DB->get_field('local_catquizlab_worker', 'stoprequested', ['workerid' => 'w-3']));

        // The drain itself reads the current process and asks it, once.
        $this->assertSame(1, worker_capacity::drain());
        $this->assertGreaterThan(0, (int) $DB->get_field('local_catquizlab_worker', 'stoprequested', ['workerid' => 'w-3']));
        $this->assertSame(0, worker_capacity::drain(), 'idempotent');
        $this->assertSame(0, (int) $DB->get_field('local_catquizlab_worker', 'stoprequested', ['workerid' => 'w-2']));
    }

    /**
     * The reaper of dead processes marks only the process it read: a new process registered under the same worker id
     * between its read and its write keeps running. RED with worker_registry.php of 0.7.98: it was marked crashed.
     *
     * @return void
     */
    public function test_a_dead_process_is_reaped_only_as_read(): void {
        global $DB;
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('Needs posix.');
        }
        $this->resetAfterTest();
        set_config('worker_concurrency', 4, 'local_catquizlab');
        worker_registry::acquire_slot(1, 'w-dead');
        // A pid no process has here (above the kernel's default pid_max of 4194304).
        $DB->set_field('local_catquizlab_worker', 'pid', 4194999, ['workerid' => 'w-dead']);
        $DB->set_field('local_catquizlab_worker', 'timestarted', time() - 60, ['workerid' => 'w-dead']);
        $newgeneration = '';
        worker_registry::simulate('deadafterread', static function () use (&$newgeneration): void {
            global $DB;
            worker_registry::simulate('deadafterread', null);
            // The launcher starts a new process into the identity: its own pid and start, a new generation.
            $DB->update_record('local_catquizlab_worker', (object) [
                'id' => $DB->get_field('local_catquizlab_worker', 'id', ['workerid' => 'w-dead']),
                'pid' => getmypid(), 'timestarted' => time(), 'generation' => 'g-new', 'heartbeat' => time(),
            ]);
            $newgeneration = 'g-new';
        });
        try {
            $this->assertSame(0, worker_registry::reap_dead_processes());
        } finally {
            worker_registry::simulate('deadafterread', null);
        }
        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w-dead']);
        $this->assertSame('g-new', $newgeneration);
        $this->assertSame(worker_registry::STATUS_STARTING, (int) $row->status, 'the new process is not marked');
        $this->assertSame('g-new', (string) $row->generation);

        // Without a new process in between it is reaped.
        $DB->set_field('local_catquizlab_worker', 'pid', 4194999, ['workerid' => 'w-dead']);
        $this->assertSame(1, worker_registry::reap_dead_processes());
        $this->assertSame(worker_registry::STATUS_CRASHED, (int) $DB->get_field(
            'local_catquizlab_worker',
            'status',
            ['workerid' => 'w-dead']
        ));
    }

    /**
     * A "starting" heartbeat without a generation under the id of a live process is refused: the live process keeps
     * its generation and its lease. RED with worker_registry.php of 0.7.98: the call was given a new generation, the
     * live process fenced out and its sitting put back. An identity whose process is no longer live is adopted.
     *
     * @return void
     */
    public function test_a_process_without_a_generation_does_not_take_a_live_identity(): void {
        global $DB;
        [$sitting] = $this->leased('w-live');
        set_config('worker_concurrency', 4, 'local_catquizlab');
        worker_registry::acquire_slot(1, 'w-live');
        worker_registry::heartbeat('w-live');
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $sitting, 'leaseowner' => 'w-live',
            'leaseexpires' => time() + 600, 'status' => attempt_scheduler::STATUS_RUNNING]);
        $generation = worker_registry::generation_of('w-live');

        $answer = worker_heartbeat::execute('w-live', 0, 'starting', '', 0, '');
        $this->assertFalse($answer['known']);
        $this->assertTrue($answer['stop']);
        $this->assertSame('', $answer['generation']);
        $this->assertSame($generation, worker_registry::generation_of('w-live'), 'the live process keeps its generation');
        $row = $DB->get_record('local_catquizlab_attempt', ['id' => $sitting]);
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, (int) $row->status, 'its sitting is not put back');
        $this->assertSame('w-live', (string) $row->leaseowner);
        // The live process goes on.
        $this->assertTrue(worker_heartbeat::execute('w-live', $sitting, 'working', '', 1, $generation)['known']);

        // Its heartbeat run out: presumed lost, not ended — its Node may still answer (re-audit rev2 16.12.2026,
        // #184/#196). The identity is not taken by a call without a generation (its sitting went back to the queue with
        // the reaper, its execution void — any late answer of the old process is fenced).
        $DB->set_field('local_catquizlab_worker', 'heartbeat', time() - worker_registry::HEARTBEAT_TIMEOUT - 5, [
            'workerid' => 'w-live']);
        $refused = worker_heartbeat::execute('w-live', 0, 'starting', '', 0, '');
        $this->assertFalse($refused['known']);
        $this->assertSame($generation, worker_registry::generation_of('w-live'), 'the lost generation keeps its identity');
        $this->assertSame(worker_registry::STATE_LOST, $DB->get_field(
            'local_catquizlab_worker',
            'workerstate',
            ['workerid' => 'w-live']
        ));

        // Its pid found gone on its host: the end is seen, the identity is free, and the call without a generation is
        // adopted.
        $process = proc_open(['true'], [], $pipes);
        $pid = (int) proc_get_status($process)['pid'];
        proc_close($process);
        $DB->set_field('local_catquizlab_worker', 'pid', $pid, ['workerid' => 'w-live']);
        worker_registry::reap_dead_processes();
        $adopted = worker_heartbeat::execute('w-live', 0, 'starting', '', 0, '');
        $this->assertTrue($adopted['known']);
        $this->assertNotSame($generation, $adopted['generation']);
    }

    /**
     * A completion of an unknown process, or of one the reaper marked crashed, is fenced however valid its lease and
     * execution: nothing it reports is applied. RED with job_complete.php of 0.7.98: a report without a generation of
     * an unregistered worker was applied.
     *
     * @return void
     */
    public function test_no_positive_result_for_an_unknown_or_reaped_worker(): void {
        global $DB;
        [$sitting] = $this->leased('w-ghost');

        $report = job_complete::execute($sitting, 'failed', 10, 0, 'boom', '', 'w-ghost', '', 1);
        $this->assertFalse($report['acknowledged']);
        $this->assertSame('worker-unknown', $report['fence']);
        $row = $DB->get_record('local_catquizlab_attempt', ['id' => $sitting]);
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, (int) $row->status, 'nothing applied');
        $this->assertSame(1, (int) $row->tries);

        // Registered, then reaped as crashed: the same.
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $generator->create_worker('w-ghost');
        $DB->set_field('local_catquizlab_worker', 'status', worker_registry::STATUS_CRASHED, ['workerid' => 'w-ghost']);
        $report = job_complete::execute($sitting, 'failed', 10, 0, 'boom', '', 'w-ghost', '', 1);
        $this->assertSame('worker-reaped', $report['fence']);
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $sitting]
        ));

        // Live again under its generation: applied.
        $DB->set_field('local_catquizlab_worker', 'status', worker_registry::STATUS_RUNNING, ['workerid' => 'w-ghost']);
        $this->assertTrue(job_complete::execute($sitting, 'failed', 10, 0, 'boom', '', 'w-ghost', '', 1)['acknowledged']);

        // A report without a generation where the row has one: refused.
        $DB->set_field('local_catquizlab_worker', 'generation', 'g-1', ['workerid' => 'w-ghost']);
        $this->assertFalse(job_complete::execute($sitting, 'failed', 10, 0, 'x', '', 'w-ghost', '', 1)['acknowledged']);
    }

    /**
     * 150 → throttled → 150: the workers above the throttle wait (admission "guard") and claim again when it lifts;
     * none is asked to stop. An explicit scale-down to 100 drains the 50 above it, once. RED with worker_capacity.php of
     * 0.7.98: the throttle asked every worker above it to stop, and they never came back.
     *
     * @return void
     */
    public function test_a_throttle_waits_and_a_scale_down_drains(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('worker_concurrency', 150, 'local_catquizlab');
        foreach (range(1, 150) as $slot) {
            worker_registry::acquire_slot($slot, 'w-' . $slot);
            worker_registry::heartbeat('w-' . $slot);
        }
        set_config('loadguard', json_encode(['checked' => time(), 'until' => time() + 120, 'failures' => 9,
            'executions' => 10, 'share' => 0.9]), 'local_catquizlab');
        $throttled = worker_capacity::effective();
        $this->assertSame('loadguard', $throttled['by']);
        $this->assertLessThan(150, $throttled['limit']);

        // The page and the forecast read the same states (AK05): the ones above the throttle wait for the guard, they
        // are not "ready", and the admitted capacity is the throttled limit.
        $summary = worker_registry::summary();
        $this->assertSame(150 - $throttled['limit'], $summary['guardwaiting']);
        $this->assertSame($throttled['limit'], $summary['ready']);
        $this->assertStringContainsString(
            (150 - $throttled['limit']) . ' waiting for the load guard',
            worker_capacity::snapshot()['text']['line']
        );
        // The forecast's capacity is the same admitted count, from the same summary and limit (#184 AK05, #181 AK07): the
        // ones waiting for the guard are no capacity.
        $capacity = \local_catquizlab\local\eta::forecast([], time())['capacity'];
        $this->assertSame($throttled['limit'], $capacity['physical']);
        $this->assertSame(0, worker_capacity::drain(), 'a throttle drains nothing');
        $this->assertSame(0, worker_capacity::note_change());
        $this->assertSame('guard', worker_capacity::admission('w-150')['state']);
        $this->assertFalse(worker_capacity::may_claim('w-150'));
        $this->assertFalse(worker_heartbeat::execute('w-150', 0, 'idle', '', 0, worker_registry::generation_of('w-150'))['stop']);
        $this->assertSame(0, $DB->count_records_select('local_catquizlab_worker', 'stoprequested > 0'));

        // The throttle lifts: admitted again, nobody had to be started.
        set_config('loadguard', '', 'local_catquizlab');
        set_config('loadguard_minfailures', 0, 'local_catquizlab');
        $this->assertSame(150, worker_capacity::effective()['limit']);
        $this->assertSame(worker_capacity::ADMITTED, worker_capacity::admission('w-150')['state']);

        // An explicit scale-down: the 50 above 100 are asked, once.
        set_config('worker_concurrency', 100, 'local_catquizlab');
        $this->assertSame(50, worker_capacity::note_change());
        $this->assertSame(0, worker_capacity::note_change());
        $this->assertSame('draining', worker_capacity::admission('w-101')['state']);
        $this->assertSame(worker_capacity::ADMITTED, worker_capacity::admission('w-100')['state']);
        $this->assertTrue(worker_heartbeat::execute('w-120', 0, 'idle', '', 0, worker_registry::generation_of('w-120'))['stop']);
    }

    /**
     * What a waiting worker costs the server (#184 AK06): its heartbeat ("waiting") and its refused claim ("notyet"),
     * each a bounded handful of queries and one write at most — and only the heartbeat writes. Measured on the worker's
     * side in nachweise/184-ak06-wartende-worker-kosten.json: three heartbeats and one claim a minute, no browser.
     *
     * @return void
     */
    public function test_a_waiting_worker_costs_a_bounded_handful_of_queries(): void {
        global $DB;
        [, $runid] = $this->leased('w-other');
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_READY, ['id' => $runid]);
        set_config('worker_concurrency', 4, 'local_catquizlab');
        worker_registry::acquire_slot(2, 'w-wait');
        worker_registry::heartbeat('w-wait');
        $DB->set_field('local_catquizlab_worker', 'startsat', time() + 7200, ['workerid' => 'w-wait']);
        $generation = worker_registry::generation_of('w-wait');
        // Warm: the config and the capacity read once, as in a running site.
        worker_heartbeat::execute('w-wait', 0, 'waiting', '', 0, $generation);
        job_claim::execute('w-wait', job_claim::WORKER_CONTRACT, $generation);

        $costs = [];
        foreach (['heartbeat', 'claim'] as $call) {
            $queries = $DB->perf_get_queries();
            $writes = $DB->perf_get_writes();
            if ($call === 'heartbeat') {
                $this->assertFalse(worker_heartbeat::execute('w-wait', 0, 'waiting', '', 0, $generation)['stop']);
            } else {
                $this->assertSame('notyet', job_claim::execute('w-wait', job_claim::WORKER_CONTRACT, $generation)['refusal']);
            }
            $costs[$call] = ['queries' => $DB->perf_get_queries() - $queries, 'writes' => $DB->perf_get_writes() - $writes];
        }
        // Measured 7 and 2 (0.7.99, PostgreSQL); the budget leaves room, not a multiple.
        $this->assertLessThanOrEqual(10, $costs['heartbeat']['queries'], json_encode($costs));
        $this->assertLessThanOrEqual(5, $costs['claim']['queries'], json_encode($costs));
        $this->assertSame(0, $costs['claim']['writes'], 'a refused claim writes nothing: ' . json_encode($costs));
        $this->assertLessThanOrEqual(2, $costs['heartbeat']['writes'], json_encode($costs));
    }

    /**
     * A worker waiting for its planned start is in an admission state, not an empty queue: refused with the seconds
     * left, no try spent; asked to stop while it waits, it stops cleanly and nothing it never held changes.
     *
     * @return void
     */
    public function test_a_waiting_worker_stops_safely(): void {
        global $DB;
        [$sitting, $runid] = $this->leased('w-other');
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_READY, ['id' => $runid]);
        set_config('worker_concurrency', 4, 'local_catquizlab');
        worker_registry::acquire_slot(2, 'w-wait');
        worker_registry::heartbeat('w-wait');
        $DB->set_field('local_catquizlab_worker', 'startsat', time() + 7200, ['workerid' => 'w-wait']);
        $generation = worker_registry::generation_of('w-wait');

        $claim = job_claim::execute('w-wait', job_claim::WORKER_CONTRACT, $generation);
        $this->assertSame('notyet', $claim['refusal']);
        $this->assertGreaterThan(3600, $claim['admission']);
        $this->assertSame(0, (int) $DB->get_field_sql(
            'SELECT MAX(tries) FROM {local_catquizlab_attempt} WHERE id <> ?',
            [$sitting]
        ));

        $stop = worker_heartbeat::execute('w-wait', 0, 'stopping', 'stop-requested', 0, $generation);
        $this->assertTrue($stop['known']);
        $this->assertSame(worker_registry::STATUS_STOPPED, (int) $DB->get_field(
            'local_catquizlab_worker',
            'status',
            ['workerid' => 'w-wait']
        ));
        $row = $DB->get_record('local_catquizlab_attempt', ['id' => $sitting]);
        $this->assertSame('w-other', (string) $row->leaseowner, 'another worker\'s lease unchanged');
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, (int) $row->status);
    }
}
