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

use local_catquizlab\local\task_log_probe;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\task_log_probe::class)]
/**
 * A check's own task runs are told from others' by host, process and time (#211).
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\task_log_probe
 */
final class task_log_probe_test extends \advanced_testcase {
    /**
     * A line in Moodle's task log.
     *
     * @param int $pid The process.
     * @param int $result 0 for a task that returned normally.
     * @param int $time When it started.
     * @param string $host Where.
     * @return void
     */
    protected function line(int $pid, int $result, int $time, string $host = 'here'): void {
        global $DB;

        $DB->insert_record('task_log', (object) ['type' => 0, 'component' => 'local_catquizlab',
            'classname' => task_log_probe::CLASSES[0], 'userid' => 0, 'timestart' => $time, 'timeend' => $time + 1.5,
            'dbreads' => 0, 'dbwrites' => 0, 'result' => $result, 'output' => 'What it said', 'hostname' => $host, 'pid' => $pid]);
    }

    /**
     * An own failure is found although the process exited 0; a stranger's, an old one's and another host's are not ours.
     *
     * @return void
     */
    public function test_only_own_failures_count(): void {
        $this->resetAfterTest();
        $now = 1800000000;
        $entries = [['entry' => 'scheduled', 'pid' => 100, 'host' => 'here', 'exit' => 0],
            ['entry' => 'adhoc', 'pid' => 101, 'host' => 'here', 'exit' => 0]];
        $this->line(100, 0, $now);
        $this->line(101, 0, $now + 1);
        $this->line(555, 1, $now + 1);
        $this->line(100, 1, $now, 'elsewhere');
        $this->line(100, 1, $now - 500);

        $log = task_log_probe::of($entries, $now, $now + 5);
        $this->assertSame([], $log['problems'], 'others\' failures are not ours');
        $this->assertSame(['scheduled', 'adhoc'], array_column($log['own'], 'entry'));
        $this->assertCount(2, $log['others'], 'named, the old one is outside the window');

        // The control: our own task fails, its command line exits 0 all the same.
        $this->line(101, 1, $now + 2);
        $log = task_log_probe::of($entries, $now, $now + 5);
        $this->assertCount(1, $log['problems']);
        $this->assertStringContainsString('adhoc (process 101, 1.5 s) failed: What it said', $log['problems'][0]);
    }

    /**
     * A process whose id is not known cannot be checked, and that is said, not passed over.
     *
     * @return void
     */
    public function test_an_unknown_process_is_a_problem(): void {
        $this->resetAfterTest();

        $this->assertCount(1, task_log_probe::of([['entry' => 'adhoc', 'exit' => 0]], 0, 10)['problems']);
    }
}
