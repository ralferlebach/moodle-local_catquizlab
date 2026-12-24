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

use local_catquizlab\local\worker_launcher;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_launcher::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_registry::class)]
/**
 * A launcher-started worker killed without a stop report gives its slot again once its process is gone (build
 * 2026122100, #151/#184/#196).
 *
 * Since 2026121700 the stable slot identity of a generation the heartbeat reaper marked lost is given to no new process
 * until its end is seen: its own stop report, or its pid found gone on its host. The launcher never recorded a pid, so
 * for the workers it starts — the only ones in production — no end could ever be seen: the worker E2E "one start, then
 * nobody" (cli/one_start_check.php) killed its workers and stalled with "no-slot-acquired", sittings claimable and no
 * worker for good. And where the reaper of last resort does not collect orphans (a container without an init), the
 * killed process stays a zombie, which signal 0 still answers.
 *
 * The cases follow worker_launcher::launch_pool() step by step — plan, spawn, record — with a plain process standing in
 * for Node (the launch itself needs a released runtime; its multi-process form is the worker E2E step "Issue 151").
 * RED with the classes of 2026121800: worker_launcher::spawn() and worker_registry::record_process() did not exist (the
 * launcher's exec() returned no pid), and the zombie counted as alive.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\worker_launcher
 * @covers     \local_catquizlab\local\worker_registry
 */
final class worker_process_test extends \advanced_testcase {
    /** @var int[] Processes this test started, killed at the end whatever happened. */
    protected array $started = [];

    protected function tearDown(): void {
        foreach ($this->started as $pid) {
            @posix_kill($pid, 9);
        }
        $this->started = [];
        parent::tearDown();
    }

    /**
     * Start a stand-in for a worker the way the launcher does: detached, through an env prefix, output to a log.
     *
     * @return int Its pid.
     */
    protected function spawn_standin(): int {
        $log = make_request_directory() . '/worker.log';
        $pid = worker_launcher::spawn('env -u PUPPETEER_EXECUTABLE_PATH CATQUIZLAB_STANDIN=1 sleep 60', $log);
        if ($pid > 0) {
            $this->started[] = $pid;
        }

        return $pid;
    }

    /**
     * Kill a process and wait until it no longer runs (gone, or a zombie nobody collects).
     *
     * @param int $pid The process.
     * @return void
     */
    protected function kill_and_wait(int $pid): void {
        posix_kill($pid, 9);
        for ($i = 0; $i < 50 && worker_registry::process_alive($pid); $i++) {
            usleep(100000);
        }
    }

    /**
     * spawn() says the started command's own process, not the shell's: env execs the command, so the pid is the
     * worker's. And it does not wait for it.
     *
     * @return void
     */
    public function test_spawn_says_the_workers_own_process(): void {
        if (!function_exists('posix_kill') || !is_readable('/proc/self/stat')) {
            $this->markTestSkipped('needs posix and /proc');
        }
        $before = microtime(true);
        $pid = $this->spawn_standin();
        $this->assertLessThan(5.0, microtime(true) - $before, 'spawn does not wait for the worker');
        $this->assertGreaterThan(0, $pid);
        $this->assertTrue(worker_registry::process_alive($pid));
        // Right after the fork the child may not have exec'd yet; the pid stays the same through env's and the shell's
        // exec, so it becomes the command's own.
        $command = '';
        for ($i = 0; $i < 50; $i++) {
            $command = basename(explode("\0", (string) @file_get_contents('/proc/' . $pid . '/cmdline'))[0]);
            if ($command === 'sleep') {
                break;
            }
            usleep(100000);
        }
        $this->assertSame('sleep', $command, 'the pid is the command itself, not env or the shell');
    }

    /**
     * A killed process counts as ended, also as a zombie nobody collects; a process of another user counts as alive.
     *
     * @return void
     */
    public function test_a_killed_process_is_not_alive(): void {
        if (!function_exists('posix_kill') || !is_readable('/proc/self/stat')) {
            $this->markTestSkipped('needs posix and /proc');
        }
        $pid = $this->spawn_standin();
        $this->assertTrue(worker_registry::process_alive($pid));
        $this->kill_and_wait($pid);
        $this->assertFalse(worker_registry::process_alive($pid), 'killed: gone, or a zombie that runs nothing');
        $this->assertFalse(worker_registry::process_alive(0));

        // A zombie for certain: a child of this process, killed and not yet collected. Signal 0 still answers it.
        $child = proc_open(['sleep', '60'], [], $pipes);
        $zombie = (int) proc_get_status($child)['pid'];
        $this->started[] = $zombie;
        posix_kill($zombie, 9);
        $state = '';
        for ($i = 0; $i < 50 && $state !== 'Z'; $i++) {
            usleep(50000);
            $stat = (string) @file_get_contents('/proc/' . $zombie . '/stat');
            $state = substr(ltrim(substr($stat, (int) strrpos($stat, ')') + 1)), 0, 1);
        }
        $this->assertSame('Z', $state, 'the killed child is a zombie until collected');
        $this->assertTrue(@posix_kill($zombie, 0), 'signal 0 answers a zombie');
        $this->assertFalse(worker_registry::process_alive($zombie), 'a zombie has ended');
        proc_close($child);
        if (posix_geteuid() !== 0) {
            $this->assertTrue(worker_registry::process_alive(1), 'another user\'s process (EPERM) is alive');
        }
    }

    /**
     * The whole chain: a planned slot, its process started and recorded for its generation; the heartbeat lost while
     * the process still runs — the slot stays refused (the rule of 2026121700 holds); the process killed — the slot is
     * given again, with a new generation. Without the recorded pid the slot stayed refused for good.
     *
     * @return void
     */
    public function test_a_killed_launched_worker_gives_its_slot_again(): void {
        global $DB;
        if (!function_exists('posix_kill') || !is_readable('/proc/self/stat')) {
            $this->markTestSkipped('needs posix and /proc');
        }
        $this->resetAfterTest();
        set_config('worker_start_stagger', 0, 'local_catquizlab');

        $plan = worker_launcher::plan_launch(1, 1, 'cqlproc');
        $this->assertNotNull($plan);
        $this->assertCount(1, $plan['planned'], 'the free slot is planned');
        ['workerid' => $workerid, 'generation' => $generation] = $plan['planned'][0];

        $pid = $this->spawn_standin();
        $this->assertTrue(worker_registry::record_process($workerid, $generation, $pid));
        $this->assertSame($pid, (int) $DB->get_field('local_catquizlab_worker', 'pid', ['workerid' => $workerid]));
        // Another generation's pid is not written, and a recorded one not replaced.
        $this->assertFalse(worker_registry::record_process($workerid, 'not-its-generation', $pid + 1));
        $this->assertFalse(worker_registry::record_process($workerid, $generation, $pid + 1));
        $this->assertSame($pid, (int) $DB->get_field('local_catquizlab_worker', 'pid', ['workerid' => $workerid]));

        // Its heartbeat ran out, its process still runs: presumed lost, its slot refused.
        $DB->set_field('local_catquizlab_worker', 'status', worker_registry::STATUS_RUNNING, ['workerid' => $workerid]);
        $DB->set_field('local_catquizlab_worker', 'heartbeat', time() - worker_registry::HEARTBEAT_TIMEOUT - 5, [
            'workerid' => $workerid]);
        worker_registry::reap();
        $this->assertSame(worker_registry::STATE_LOST, (string) $DB->get_field(
            'local_catquizlab_worker',
            'workerstate',
            ['workerid' => $workerid]
        ));
        $refused = worker_launcher::plan_launch(1, 1, 'cqlproc');
        $this->assertSame([], $refused['planned'], 'a lost generation whose process runs keeps its slot');
        $this->assertSame($generation, worker_registry::generation_of($workerid));

        // Killed (no stop report): its end is seen by its pid, and the slot is given again.
        $this->kill_and_wait($pid);
        $again = worker_launcher::plan_launch(1, 1, 'cqlproc');
        $this->assertCount(1, $again['planned'], 'the slot of a process found gone is given again');
        $this->assertSame($workerid, $again['planned'][0]['workerid']);
        $this->assertNotSame($generation, $again['planned'][0]['generation']);
    }
}
