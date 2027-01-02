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
        array_map([$this, 'end_process'], array_keys($this->processes));
        check_workers::$reader = null;
        parent::tearDown();
    }

    /**
     * End a process a test started and wait until it is gone.
     *
     * @param string $workerid Its name.
     * @return void
     */
    protected function end_process(string $workerid): void {
        [$process, $pipes] = $this->processes[$workerid];
        unset($this->processes[$workerid]);
        // It reads until its input ends.
        array_map('fclose', $pipes);
        proc_close($process);
    }

    /**
     * A real process with a worker's row: what a check finds running. It says when it runs — its environment is its own
     * from then on — and ends when its input does.
     *
     * @param string $workerid Its name.
     * @param int $slot Its slot.
     * @param string[]|null $environment Its environment, beside the path; null for none at all, which reads like one that
     *     cannot be read.
     * @return int Its process id.
     */
    protected function worker(string $workerid, int $slot, ?array $environment): int {
        $pipes = [];
        $command = ['/bin/sh', '-c', 'echo ready; read -r line'];
        $process = proc_open(
            $environment === null ? array_merge(['/usr/bin/env', '-i'], $command) : $command,
            [['pipe', 'r'], ['pipe', 'w']],
            $pipes,
            null,
            ($environment ?? []) + ['PATH' => (string) getenv('PATH')]
        );
        $this->assertIsResource($process);
        $this->processes[$workerid] = [$process, $pipes];
        $this->assertSame("ready\n", fgets($pipes[1]));
        $pid = (int) proc_get_status($process)['pid'];
        $this->row($workerid, $slot, $pid);

        return $pid;
    }

    /**
     * A worker's row.
     *
     * @param string $workerid Its name.
     * @param int $slot Its slot.
     * @param int $pid Its process.
     * @param string $host Its host; '' for this one.
     * @param int $status Its status.
     * @return void
     */
    protected function row(
        string $workerid,
        int $slot,
        int $pid,
        string $host = '',
        int $status = worker_registry::STATUS_RUNNING
    ): void {
        global $DB;

        $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => $workerid, 'slot' => $slot,
            'status' => $status, 'pid' => $pid, 'hostname' => $host !== '' ? $host : gethostname(), 'heartbeat' => time(),
            'timestarted' => time(), 'timecreated' => time(), 'timemodified' => time()]);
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
        $this->end_process('old');
        $this->assertSame(['stopped' => [], 'left' => []], check_workers::send_away(5, ''));
        $this->assertSame(['plain'], array_column(worker_registry::live(), 'workerid'));
        $this->assertSame(1, $DB->count_records('local_catquizlab_worker', ['workerid' => 'old', 'status' =>
            worker_registry::STATUS_CRASHED]));
    }

    /**
     * A process just started has an empty environment for a moment (CI run 51655034880, job 159676560296): read again until
     * it is there, for as long as the process lives, and not for ever.
     *
     * @return void
     */
    public function test_a_process_just_started_is_read_again(): void {
        if (!is_readable('/proc/self/environ')) {
            $this->markTestSkipped('No /proc on this system.');
        }
        $this->resetAfterTest();
        $pid = $this->worker('young', 1, [check_workers::VARIABLE => 'endexecution@15']);
        $reads = 0;
        check_workers::$reader = static function (int $of) use (&$reads): string {
            return ++$reads <= 3 ? '' : (string) file_get_contents("/proc/$of/environ");
        };
        $this->assertSame('endexecution@15', check_workers::faults_of($pid));
        $this->assertSame(4, $reads);

        // It ends while it is asked: not known, and no worker any more.
        check_workers::$reader = function (int $of) use (&$reads): string {
            if (isset($this->processes['young'])) {
                $this->end_process('young');
            }
            $reads++;
            return '';
        };
        $this->assertNull(check_workers::faults_of($pid));
        $this->assertSame(5, $reads);
        $this->assertSame([], check_workers::foreign(''));
    }

    /**
     * A worker that lives and whose environment cannot be read is not taken for the check's own, whatever the check's
     * faults are: asked to stop, waited for, and said by name where it stays. Gone or of another host, it is none.
     *
     * @return void
     */
    public function test_a_worker_that_cannot_be_read_is_not_taken_for_harmless(): void {
        if (!is_readable('/proc/self/environ')) {
            $this->markTestSkipped('No /proc on this system.');
        }
        $this->resetAfterTest();
        $this->worker('own', 1, [check_workers::VARIABLE => 'slowresponse@7']);
        $pid = $this->worker('unknown', 2, null);
        $this->row('elsewhere', 3, 1, 'another.host');
        $this->assertNull(check_workers::faults_of($pid));
        $this->assertSame(['unknown' => null], check_workers::foreign('slowresponse@7'));

        // One just met may only be starting: asked to stop when it is still unknown the next time, and there is a next time even
        // where the first look took all the time there was.
        $this->assertSame(['stopped' => [], 'left' => ['unknown' => null]], check_workers::send_away(0, 'slowresponse@7'));
        $this->assertTrue(worker_registry::stop_requested('unknown'));
        $this->assertFalse(worker_registry::stop_requested('own'));
        try {
            putenv(check_workers::VARIABLE . '=slowresponse@7');
            check_workers::begin(3);
            $this->fail('The check began under a worker nothing is known of.');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('unknown (environment not readable)', $e->getMessage());
        } finally {
            putenv(check_workers::VARIABLE);
        }
        $this->assertTrue(worker_registry::stop_requested('unknown'));
        $this->assertFalse(worker_registry::stop_requested('own'));

        $this->end_process('unknown');
        $this->assertSame(['stopped' => [], 'left' => []], check_workers::send_away(5, 'slowresponse@7'));
        // Registered and not yet a process: about to play, under faults nobody can say.
        $this->row('starting', 4, 0, '', worker_registry::STATUS_STARTING);
        $this->assertSame(['starting' => null], check_workers::foreign('slowresponse@7'));
    }
}
