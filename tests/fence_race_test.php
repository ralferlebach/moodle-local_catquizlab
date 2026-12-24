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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/fixtures/cross_process.php');

use local_catquizlab\local\execution_queue;
use local_catquizlab\local\global_control;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\global_control::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\execution_queue::class)]
/**
 * The fence between processes (#194 DoD01/02, precision 1 of 23:33): two real processes on the database the suite runs
 * on (PostgreSQL or MariaDB), not two calls in one. A stop's first commit and an admission serialise on the fence row —
 * an admission sent while a stop holds it waits and then sees the stop; a stop sent while an admission holds it waits
 * until that admission is committed, so the stop's scan finds what was admitted. Admissions do not wait for each other:
 * the shared lock is no bottleneck.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\global_control
 * @covers     \local_catquizlab\local\execution_queue
 */
final class fence_race_test extends \advanced_testcase {
    /** @var int How long the holding side holds its lock, in milliseconds. */
    protected const HOLD = 1500;

    /** @var string The markers' directory. */
    protected $dir;

    /**
     * A fresh database; the markers in a directory of this test.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        // The suite runs each test in a transaction where the database allows (PostgreSQL): this one's writes must be
        // committed for the other processes to see them, and must hold no row lock while they run. Without that
        // transaction the suite resets the database as a whole after the test.
        if ($DB->is_transaction_started()) {
            $DB->force_transaction_rollback();
        }
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }
        $this->dir = make_request_directory();
        $this->running();
    }

    /**
     * The fence row back to running, written by this process: the other processes' change of it is not one the suite's
     * reset sees by itself (their inserts it sees by the sequences), this write makes it restore the row.
     *
     * @return void
     */
    protected function running(): void {
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
    }

    /**
     * Leave the fence row as found.
     *
     * @return void
     */
    protected function tearDown(): void {
        \local_catquizlab_test_mark_tables_written();
        $this->running();
        parent::tearDown();
    }

    /**
     * Start one side.
     *
     * @param string $role The role.
     * @param int $experimentid The experiment, where the role needs one.
     * @return array{0: resource, 1: array<int, resource>}
     */
    protected function spawn(string $role, int $experimentid = 0): array {
        $command = [PHP_BINARY, __DIR__ . '/fixtures/fence_race_child.php', $role, $this->dir, (string) $experimentid,
            (string) self::HOLD];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null);
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * Wait for one side and read what it saw.
     *
     * @param mixed[] $side The side.
     * @return array<string, mixed>
     */
    protected function outcome_of(array $side): array {
        [$process, $pipes] = $side;
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        $this->assertSame(0, $code, $stderr . $stdout);
        $lines = array_values(array_filter(explode("\n", trim((string) $stdout))));
        $decoded = json_decode((string) end($lines), true);
        $this->assertIsArray($decoded, $stdout . $stderr);

        return $decoded;
    }

    /**
     * A start order sent while a stop holds the fence row waits for the stop's commit and is then refused.
     *
     * @return void
     */
    public function test_an_admission_waits_for_a_stop_and_sees_it(): void {
        $this->setAdminUser();
        $experimentid = (int) $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_experiment()->id;

        $stop = $this->spawn('stop-holding');
        $start = $this->spawn('enqueue', $experimentid);
        $stopped = $this->outcome_of($stop);
        $answer = $this->outcome_of($start);

        $this->assertSame(global_control::STOPPED, $stopped['result']);
        $this->assertFalse($answer['ok']);
        $this->assertSame('global-stopped', $answer['reason'], 'the admission saw the stop, not the mode before it');
        $this->assertGreaterThanOrEqual(
            $stopped['commit'] - 0.05,
            $answer['answered'],
            'the admission was answered only after the stop\'s commit'
        );
        $this->assertNull(execution_queue::entry_of($experimentid), 'nothing was admitted');
    }

    /**
     * A stop sent while an admission holds the fence row waits until that admission is committed.
     *
     * @return void
     */
    public function test_a_stop_waits_for_an_admission_in_flight(): void {
        $admission = $this->spawn('admit-holding');
        $stop = $this->spawn('stop-after');
        $admitted = $this->outcome_of($admission);
        $stopped = $this->outcome_of($stop);

        $this->assertSame('', $admitted['hold'], 'admitted while running');
        $this->assertSame(global_control::STOPPED, $stopped['mode']);
        $this->assertGreaterThanOrEqual(
            $admitted['commit'] - 0.05,
            $stopped['answered'],
            'the stop\'s first commit came after the admission\'s commit'
        );
        $this->assertGreaterThan(self::HOLD / 1000 * 0.5, $stopped['answered'] - $stopped['sent'], 'the stop waited');
        $this->assertSame(global_control::STOPPED, global_control::mode());
    }

    /**
     * Admissions share the lock: two at once neither wait for each other nor for anything else.
     *
     * @return void
     */
    public function test_admissions_do_not_wait_for_each_other(): void {
        $first = $this->spawn('admit-parallel');
        $second = $this->spawn('admit-parallel');
        // Both have loaded Moodle and wait for the signal; then both admit while the other holds its shared lock.
        usleep(1500000);
        touch($this->dir . '/go');
        $a = $this->outcome_of($first);
        $b = $this->outcome_of($second);

        $this->assertSame('', $a['hold']);
        $this->assertSame('', $b['hold']);
        $this->assertLessThan(self::HOLD / 1000 * 0.5, $a['admitted'] - $a['sent'], 'the first did not wait');
        $this->assertLessThan(self::HOLD / 1000 * 0.5, $b['admitted'] - $b['sent'], 'the second did not wait');
        $this->assertLessThan(self::HOLD / 1000, abs($a['admitted'] - $b['admitted']), 'both held the shared lock at once');
    }
}
