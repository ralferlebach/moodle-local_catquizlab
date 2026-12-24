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

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\run_log;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversMethod(\local_catquizlab\local\worker_registry::class, 'acquire_slot')]
#[\PHPUnit\Framework\Attributes\CoversMethod(\local_catquizlab\local\worker_registry::class, 'reap')]
#[\PHPUnit\Framework\Attributes\CoversMethod(\local_catquizlab\local\worker_registry::class, 'acquire_slot')]
#[\PHPUnit\Framework\Attributes\CoversMethod(\local_catquizlab\local\worker_registry::class, 'reap')]
/**
 * The workers' lifecycle in machine-readable events (R2, #184 AK06): a process taking a slot, a restart under the same
 * identity, a replacement of another identity, and the reaper's verdict with its reason and the leases it handed back.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\worker_registry::acquire_slot
 * @covers     \local_catquizlab\local\worker_registry::reap
 */
final class worker_lifecycle_test extends \advanced_testcase {
    /**
     * A pid no process can have: above the kernel's pid_max (Linux), so that "its process is gone" holds on any host.
     *
     * @return int
     */
    protected static function free_pid(): int {
        $max = (int) @file_get_contents('/proc/sys/kernel/pid_max');

        return ($max > 0 ? $max : 4194304) + 1000;
    }

    /**
     * The installation's lifecycle events of one kind, their details decoded, in order.
     *
     * @param string $event The event.
     * @return array[]
     */
    protected function events(string $event): array {
        global $DB;

        return array_map(
            static fn($r): array => json_decode((string) $r->detail, true),
            array_values($DB->get_records('local_catquizlab_runlog', ['runid' => 0, 'event' => $event], 'id ASC'))
        );
    }

    /**
     * Registered, restarted, gone quiet, reaped with its lease handed back, replaced by another identity: each step one
     * event that says which process, which slot, why — and nothing of a token.
     *
     * @return void
     */
    public function test_each_step_of_a_worker_is_one_event(): void {
        global $DB;
        $this->resetAfterTest();

        // Pids no process can have on any host (above pid_max): pid 4242 was assumed free and a CI runner had a process
        // of it (50873200366, Moodle 4.5 PHP 8.2 mariadb), so nothing was reaped.
        $gonepid = self::free_pid();
        $nextpid = $gonepid + 1;
        $this->assertNotNull(worker_registry::acquire_slot(3, 'w-a', $gonepid));
        $first = $this->events(run_log::WORKER_REGISTERED);
        $this->assertCount(1, $first);
        $this->assertSame(['w-a', 3, false, null], [$first[0]['workerid'], $first[0]['slot'], $first[0]['restart'],
            $first[0]['replaces']]);
        $process = $first[0]['process'];

        // The same identity again, its process before gone (the pid exists on no host): the reaper, which
        // every registration runs first, says that process gone — with its own generation —, then the restart is
        // registered and names the process before and the state the registry had it in.
        $DB->set_field('local_catquizlab_worker', 'timestarted', $process - 100, ['workerid' => 'w-a']);
        $this->assertNotNull(worker_registry::acquire_slot(3, 'w-a', $nextpid));
        $gone = $this->events(run_log::WORKER_REAPED);
        $this->assertCount(1, $gone, json_encode($gone));
        $this->assertSame(['w-a', 3, 'process-gone', $gonepid, $process - 100, 0], [$gone[0]['workerid'], $gone[0]['slot'],
            $gone[0]['why'], $gone[0]['pid'], $gone[0]['process'], $gone[0]['leases']]);
        $restart = $this->events(run_log::WORKER_REGISTERED)[1];
        $this->assertTrue($restart['restart']);
        $this->assertSame($process - 100, $restart['previousprocess']);
        $this->assertSame(worker_registry::STATUS_CRASHED, $restart['previousstatus']);

        // Quiet past the limit, holding a sitting: reaped for its heartbeat, the lease handed back, said so.
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $beat = time() - worker_registry::HEARTBEAT_TIMEOUT - 30;
        $DB->set_field('local_catquizlab_worker', 'heartbeat', $beat, ['workerid' => 'w-a']);
        $DB->set_field('local_catquizlab_worker', 'pid', null, ['workerid' => 'w-a']);
        $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id, 'personid' => 0,
            'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'leaseowner' => 'w-a', 'leaseexpires' => time() + 600,
            'timecreated' => $beat - 10, 'timemodified' => $beat - 10]);
        $reaped = worker_registry::reap();
        $this->assertSame(1, $reaped['workers']);
        $events = $this->events(run_log::WORKER_REAPED);
        $this->assertCount(2, $events, json_encode($events));
        $this->assertSame(['w-a', 3, 'heartbeat', worker_registry::HEARTBEAT_TIMEOUT, $restart['process']], [$events[1]['workerid'],
            $events[1]['slot'], $events[1]['why'], $events[1]['limit'], $events[1]['process']]);
        $this->assertGreaterThanOrEqual(worker_registry::HEARTBEAT_TIMEOUT + 30, $events[1]['heartbeatage']);
        $this->assertSame($reaped['attempts'], $events[1]['leases']);

        // Another identity in the slot: the replacement names what it replaced and its state.
        $this->assertNotNull(worker_registry::acquire_slot(3, 'w-b'));
        $replaced = $this->events(run_log::WORKER_REGISTERED)[2];
        $this->assertSame('w-b', $replaced['workerid']);
        $this->assertSame('w-a', $replaced['replaces']['workerid']);
        $this->assertSame(worker_registry::STATUS_CRASHED, $replaced['replaces']['status']);

        // A second reap finds nothing: no second verdict.
        worker_registry::reap();
        $this->assertCount(2, $this->events(run_log::WORKER_REAPED));
        // No token or secret in any of them.
        foreach ($DB->get_fieldset_select('local_catquizlab_runlog', 'detail', 'runid = 0') as $detail) {
            $this->assertDoesNotMatchRegularExpression('/token|password|secret/i', (string) $detail);
        }
    }
}
