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

use local_catquizlab\local\check_workers;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\check_workers::class)]
/**
 * A command line check is not played by the workers of an earlier one (#201).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\check_workers
 */
final class check_workers_test extends \advanced_testcase {
    /** @var resource[] The processes a test started. */
    protected array $processes = [];

    /**
     * No process outlives its test.
     *
     * @return void
     */
    protected function tearDown(): void {
        foreach ($this->processes as $process) {
            proc_terminate($process, 9);
            proc_close($process);
        }
        $this->processes = [];
        parent::tearDown();
    }

    /**
     * A real process with a worker's row: what a check finds running.
     *
     * @param string $workerid Its name.
     * @param int $slot Its slot.
     * @param string[] $environment Its environment.
     * @return int Its process id.
     */
    protected function worker(string $workerid, int $slot, array $environment): int {
        global $DB;

        $pipes = [];
        $process = proc_open(['sleep', '120'], [], $pipes, null, $environment + ['PATH' => (string) getenv('PATH')]);
        $this->assertIsResource($process);
        $this->processes[$workerid] = $process;
        $pid = (int) proc_get_status($process)['pid'];
        // The environment is the new program's only once it has been executed.
        for ($i = 0; $i < 200 && trim((string) @file_get_contents("/proc/$pid/comm")) !== 'sleep'; $i++) {
            usleep(10000);
        }
        $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => $workerid, 'slot' => $slot,
            'status' => worker_registry::STATUS_RUNNING, 'pid' => $pid, 'hostname' => gethostname(), 'heartbeat' => time(),
            'timestarted' => time(), 'timecreated' => time(), 'timemodified' => time()]);

        return $pid;
    }

    /**
     * The case of CI run 51362249979: a worker of the step before still asks for work, with that step's faults.
     *
     * @return void
     */
    public function test_a_worker_with_other_faults_is_sent_away(): void {
        global $DB;

        if (!is_readable('/proc/self/environ')) {
            $this->markTestSkipped('No /proc on this system.');
        }
        $this->resetAfterTest();
        $faults = 'endexecution@15,slowresponse@7';
        $pid = $this->worker('old', 1, [check_workers::VARIABLE => $faults]);
        $this->worker('plain', 2, []);
        $this->assertSame($faults, check_workers::faults_of($pid));
        $this->assertNull(check_workers::faults_of(0));

        // A check without faults: the old one is not its own, the plain one is — and the other way round.
        $this->assertSame(['old' => $faults], check_workers::foreign(''));
        $this->assertSame(['plain' => ''], check_workers::foreign($faults));

        // Asked to stop, and named while it is still there: the check does not begin under it.
        $this->assertSame(['stopped' => [], 'left' => ['old' => $faults]], check_workers::send_away(1, ''));
        $this->assertTrue(worker_registry::stop_requested('old'));
        $this->assertFalse(worker_registry::stop_requested('plain'));

        // Gone: the check begins, and the worker without faults is still at work.
        proc_terminate($this->processes['old'], 9);
        proc_close($this->processes['old']);
        unset($this->processes['old']);
        $this->assertSame(['stopped' => [], 'left' => []], check_workers::send_away(5, ''));
        $this->assertSame(['plain'], array_column(worker_registry::live(), 'workerid'));
        $this->assertSame(1, $DB->count_records('local_catquizlab_worker', ['workerid' => 'old', 'status' =>
            worker_registry::STATUS_CRASHED]));
    }
}
