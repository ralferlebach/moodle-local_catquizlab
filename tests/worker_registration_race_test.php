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

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_registry::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\attempt_scheduler::class)]
/**
 * A worker's registration and adoption against interleaved calls (2026120900, #184 AK01/AK02/AK04, re-audit 0.8.0):
 * deterministic, by the registry's injected faults. What two processes do at once against the real site is in
 * cli/identity_race.php (case registry).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\worker_registry
 * @covers     \local_catquizlab\local\attempt_scheduler
 */
final class worker_registration_race_test extends \advanced_testcase {
    /**
     * The faults taken away again.
     *
     * @return void
     */
    protected function tearDown(): void {
        foreach (['beforeregisterlock', 'afterregister'] as $fault) {
            worker_registry::simulate($fault, null);
        }
        parent::tearDown();
    }

    /**
     * A sitting being played by a worker id: running, leased, with its execution started at a given time.
     *
     * @param string $workerid The worker id holding it.
     * @param int $started When its execution started.
     * @return int The sitting.
     */
    protected function leased(string $workerid, int $started): int {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $id = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id, 'personid' => 0,
            'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'leaseowner' => $workerid,
            'leaseexpires' => time() + 300, 'nextruntime' => 0, 'timecreated' => time(), 'timemodified' => time()]);
        $execution = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $id, 'tryno' => 1,
            'runid' => $run->id, 'outcome' => attempt_history::STARTED, 'workerid' => $workerid, 'timecreated' => $started]);
        $DB->set_field('local_catquizlab_attempt', 'executionid', $execution, ['id' => $id]);

        return $id;
    }

    /**
     * A restart of a worker id releases exactly the executions its process before held, read under the claim lock —
     * not a claim of the new process made in the same second (2026120900, #184 AK04, re-audit 0.8.0: the release after the
     * lock asked for every execution that started no later than the registration's second). RED with the 0.8.0
     * release put back (release_lease($workerid, $now), mutation R1).
     *
     * @return void
     */
    public function test_a_claim_in_the_registrations_second_is_not_released(): void {
        global $DB;
        $this->resetAfterTest();

        $this->assertNotNull(worker_registry::acquire_slot(1, 'w-s'));
        worker_registry::heartbeat('w-s');
        $old = $this->leased('w-s', time() - 30);

        // Between the claim lock let go and the release: the new process claims, in the registration's own second.
        $new = 0;
        worker_registry::simulate('afterregister', function (string $workerid) use ($DB, &$new): void {
            $process = (int) $DB->get_field('local_catquizlab_worker', 'timestarted', ['workerid' => $workerid]);
            $new = $this->leased($workerid, $process);
        });
        $this->assertNotNull(worker_registry::acquire_slot(1, 'w-s'), 'the restart is registered');
        $this->assertGreaterThan(0, $new);

        $this->assertNotSame(
            attempt_scheduler::STATUS_RUNNING,
            (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $old]),
            'the process before it: its execution void'
        );
        $claim = $DB->get_record('local_catquizlab_attempt', ['id' => $new]);
        $this->assertSame(
            [attempt_scheduler::STATUS_RUNNING, 'w-s'],
            [(int) $claim->status, (string) $claim->leaseowner],
            'the new process\'s claim of the same second stays'
        );
        $registered = \local_catquizlab\local\run_log::WORKER_REGISTERED;
        $event = $DB->get_records('local_catquizlab_runlog', ['event' => $registered], 'id ASC');
        $last = json_decode((string) end($event)->detail, true);
        $this->assertSame([true, 1], [$last['restart'], $last['heldbefore']], 'what it held before, said');
    }

    /**
     * Two adoptions of a free worker id, the second between the first's look and its claim lock: one is adopted, the
     * other refused under the lock; the generation the adopted one is given is the one the registry holds, and its
     * admission (running, planned start now) is in the same write (2026120900, #184 AK01/AK02, re-audit 0.8.0: the live
     * holder was checked before the lock, the admission written and the generation read again after it). RED with the
     * check under the lock taken out (mutation R2).
     *
     * @return void
     */
    public function test_two_adoptions_at_once_admit_one(): void {
        global $DB;
        $this->resetAfterTest();

        $inner = null;
        worker_registry::simulate('beforeregisterlock', static function (string $workerid) use (&$inner): void {
            worker_registry::simulate('beforeregisterlock', null);
            $inner = worker_registry::adopt_generation($workerid);
        });
        $outer = worker_registry::adopt_generation('w-a');

        $this->assertNotNull($inner, 'the one that came first is adopted');
        $this->assertNull($outer, 'the other is refused: a live process holds the id');
        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w-a']);
        $this->assertSame($inner, (string) $row->generation, 'its generation is the one the registry holds');
        $this->assertSame(
            [worker_registry::STATUS_RUNNING, 'starting'],
            [(int) $row->status, (string) $row->workerstate],
            'admitted in the same write'
        );
        $this->assertGreaterThan(0, (int) $row->startsat);
        $refused = $DB->get_records('local_catquizlab_runlog', ['event' => \local_catquizlab\local\run_log::WORKER_REFUSED]);
        $this->assertCount(1, $refused);
        $this->assertSame('live-generation', json_decode((string) reset($refused)->detail, true)['state']);
    }
}
