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

/**
 * Tests with other processes on the same database: started, asked, waited for and killed.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait other_processes {
    /** @var string The markers' path. */
    protected $go;

    /** @var array<int, array{0: resource, 1: resource[]}> The other processes. */
    protected $processes = [];

    /**
     * Leave the suite's test transaction: what is written from here on is seen by the other processes.
     *
     * @return void
     */
    protected function leave_transaction(): void {
        global $DB;

        $this->resetAfterTest();
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }
        if ($DB->is_transaction_started()) {
            $DB->force_transaction_rollback();
        }
        $this->go = make_request_directory() . '/go';
    }

    /**
     * None of them is left, and what they wrote is restored.
     *
     * @return void
     */
    protected function end_processes(): void {
        foreach (array_keys($this->processes) as $which) {
            $this->kill($which);
        }
        \local_catquizlab_test_mark_tables_written();
    }

    /**
     * Kill a process as a crash would.
     *
     * @param int $which Which one.
     * @return void
     */
    protected function kill(int $which): void {
        [$process, $pipes] = $this->processes[$which];
        unset($this->processes[$which]);
        proc_terminate($process, 9);
        array_map('fclose', $pipes);
        proc_close($process);
    }

    /**
     * Start another process.
     *
     * @param string $role What it does.
     * @param int $id What with.
     * @return int Which one it is.
     */
    protected function begin(string $role, int $id): int {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/concurrent_child.php', $role, $this->go, (string) $id],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $this->processes[] = [$process, $pipes];

        return array_key_last($this->processes);
    }

    /**
     * What another process answered when it has ended.
     *
     * @param int $which Which one.
     * @return mixed[]
     */
    protected function answer(int $which): array {
        [$process, $pipes] = $this->processes[$which];
        unset($this->processes[$which]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        array_map('fclose', $pipes);
        $this->assertSame(0, proc_close($process), $stderr . $stdout);
        $lines = array_values(array_filter(explode("\n", trim($stdout))));

        return (array) json_decode((string) end($lines), true);
    }

    /**
     * Wait until something is so.
     *
     * @param callable $is Whether it is.
     * @param string $what What is waited for.
     * @return void
     */
    protected function until(callable $is, string $what): void {
        global $DB;

        for ($i = 0; $i < 3000; $i++) {
            clearstatcache();
            if ($is()) {
                return;
            }
            usleep(10000);
        }
        // What the processes say that have ended before their time.
        $said = [];
        foreach ($this->processes as $which => [$process, $pipes]) {
            if (!proc_get_status($process)['running']) {
                $said[$which] = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            }
        }
        // And what the database does for those that are still there: a wait for a lock is seen only here.
        $connections = $DB->get_records_sql($DB->get_dbfamily() === 'postgres'
            ? 'SELECT pid AS id, state, wait_event AS waits, query FROM pg_stat_activity WHERE datname = current_database()'
            : 'SELECT id, time, state AS waits, info AS query FROM information_schema.processlist');
        $this->fail('never happened: ' . $what . '; ended: ' . json_encode($said) . '; at work: '
            . json_encode(array_values($connections)));
    }
}
