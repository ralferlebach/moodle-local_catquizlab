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

use local_catquizlab\local\native_telemetry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\native_telemetry::class)]
/**
 * Native load indicators (#189 DoD01): what is there, what is missing, what went back — each said as what it is.
 *
 * The native functions are replaced by fixtures where a platform is simulated (no load average on Windows, a failing
 * getrusage(), a counter reset, a capacity that changes under a running process). Nothing reads a file of the operating
 * system or runs a command; there is no CPU count to normalise with, and none is invented.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\native_telemetry
 */
final class native_telemetry_test extends \advanced_testcase {
    /**
     * Forget the fixtures.
     *
     * @return void
     */
    protected function tearDown(): void {
        native_telemetry::probe();
        parent::tearDown();
    }

    /**
     * The load average as a raw value of unknown scope; missing (Windows) and failed are not 0.
     *
     * @return void
     */
    public function test_the_load_average_is_raw_and_missing_is_not_zero(): void {
        native_telemetry::probe('sys_getloadavg', static fn(): array => [1.5, 1.0, 0.5]);
        $this->assertSame(['status' => native_telemetry::OK, 'one' => 1.5, 'five' => 1.0, 'fifteen' => 0.5,
            'scope' => native_telemetry::UNKNOWN], native_telemetry::load());

        native_telemetry::probe('sys_getloadavg', null, true);
        $missing = native_telemetry::load();
        $this->assertSame(native_telemetry::UNSUPPORTED, $missing['status'], 'Windows: not there');
        $this->assertSame([null, null, null], [$missing['one'], $missing['five'], $missing['fifteen']], 'no false 0');

        foreach ([false, [1.0], [-1.0, 1.0, 1.0], [NAN, 1.0, 1.0], ['x', 1, 1]] as $broken) {
            native_telemetry::probe('sys_getloadavg', static fn() => $broken);
            $failed = native_telemetry::load();
            $this->assertSame(native_telemetry::ERROR, $failed['status'], json_encode($broken) ?: 'nan');
            $this->assertNull($failed['one']);
        }
    }

    /**
     * Capacity taken away and given back while the process runs, the CPU count unknown: the load is shown as it comes,
     * never normalised to a share and never turned into a verdict.
     *
     * @return void
     */
    public function test_a_changing_capacity_is_not_normalised(): void {
        foreach ([[2.0, 2.0, 2.0], [40.0, 20.0, 8.0], [3.0, 12.0, 9.0]] as $phase) {
            native_telemetry::probe('sys_getloadavg', static fn(): array => $phase);
            $load = native_telemetry::load();
            $this->assertSame($phase, [$load['one'], $load['five'], $load['fifteen']]);
            $this->assertSame(['status', 'one', 'five', 'fifteen', 'scope'], array_keys($load), 'no CPU count, no share');
        }
    }

    /**
     * PHP CPU time as the difference of getrusage() within one request, wall time apart from it; a counter that went
     * back is a reset, not a negative or a 0; a missing or failing getrusage() leaves the wall time.
     *
     * @return void
     */
    public function test_cpu_time_is_a_difference_and_a_reset_is_said(): void {
        $usage = static fn(float $user, float $system): array => ['ru_utime.tv_sec' => (int) $user,
            'ru_utime.tv_usec' => (int) round(($user - (int) $user) * 1e6), 'ru_stime.tv_sec' => (int) $system,
            'ru_stime.tv_usec' => (int) round(($system - (int) $system) * 1e6)];
        $clock = 5_000_000_000;
        native_telemetry::probe('hrtime', static function () use (&$clock): int {
            return $clock;
        });
        $reading = $usage(10.25, 2.5);
        native_telemetry::probe('getrusage', static function () use (&$reading): array {
            return $reading;
        });
        $start = native_telemetry::start();
        $clock += 750_000_000;
        $reading = $usage(10.75, 2.625);
        $used = native_telemetry::since($start);
        $this->assertSame([native_telemetry::OK, 750.0, 500.0, 125.0, native_telemetry::OK], [$used['status'],
            $used['wallms'], $used['userms'], $used['systemms'], $used['cpustatus']]);

        // The counter went back (another process, a restart): a reset.
        $reading = $usage(1.0, 0.5);
        $reset = native_telemetry::since($start);
        $this->assertSame([native_telemetry::RESET, null, null], [$reset['cpustatus'], $reset['userms'],
            $reset['systemms']]);
        $this->assertSame(native_telemetry::OK, $reset['status'], 'the wall time stands');

        native_telemetry::probe('getrusage', null, true);
        $nocpu = native_telemetry::since(native_telemetry::start());
        $this->assertSame([native_telemetry::UNSUPPORTED, null], [$nocpu['cpustatus'], $nocpu['userms']]);
        native_telemetry::probe('getrusage', static fn() => false);
        $this->assertSame(native_telemetry::ERROR, native_telemetry::since(native_telemetry::start())['cpustatus']);

        native_telemetry::probe('hrtime', null, true);
        $noclock = native_telemetry::since(native_telemetry::start());
        $this->assertSame([native_telemetry::UNKNOWN, null], [$noclock['status'], $noclock['wallms']]);
    }

    /**
     * PHP memory is the PHP process's, not the host's RAM.
     *
     * @return void
     */
    public function test_php_memory_is_not_host_memory(): void {
        native_telemetry::probe('memory_get_usage', static fn(): int => 4 * 1048576);
        native_telemetry::probe('memory_get_peak_usage', static fn(): int => 6 * 1048576);
        $used = native_telemetry::since(native_telemetry::start());
        $this->assertSame([4 * 1048576, 6 * 1048576, 'php-process'], [$used['memory'], $used['peak'],
            $used['memoryscope']]);
        native_telemetry::probe();
        $real = native_telemetry::since(native_telemetry::start());
        $this->assertGreaterThan(0, $real['memory']);
        $this->assertGreaterThanOrEqual($real['memory'], $real['peak']);
    }

    /**
     * This request's database work as Moodle's DML counts it; its time is wall time of the queries.
     *
     * @return void
     */
    public function test_the_request_db_counts_are_moodles(): void {
        global $DB;
        $this->resetAfterTest();
        $before = native_telemetry::request_db();
        $this->assertSame(native_telemetry::OK, $before['status']);
        $DB->get_records('config', [], '', 'id', 0, 1);
        $after = native_telemetry::request_db();
        $this->assertGreaterThan($before['queries'], $after['queries']);
        $this->assertGreaterThan($before['reads'], $after['reads']);
    }

    /**
     * Taken centrally once per TTL, by one reader at a time; the others get the last ones and their age — and a reader
     * that does not get the lock does not wait for it.
     *
     * @return void
     */
    public function test_the_snapshot_is_taken_once_per_ttl_by_one_reader(): void {
        global $CFG;
        $this->resetAfterTest();
        // File locks: a second lock of the same process is refused (database advisory locks are re-entrant per session).
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $now = time();
        native_telemetry::probe('sys_getloadavg', static fn(): array => [1.0, 1.0, 1.0]);
        $first = native_telemetry::snapshot($now);
        $this->assertSame([$now, 0, 'php+moodle-dml'], [$first['measured'], $first['age'], $first['source']]);
        $this->assertSame(native_telemetry::OK, $first['db']['status']);
        $this->assertContains($first['db']['scope'], ['local', 'remote']);

        native_telemetry::probe('sys_getloadavg', static fn(): array => [9.0, 9.0, 9.0]);
        $again = native_telemetry::snapshot($now + 30);
        $this->assertSame([$now, 30, 1.0], [$again['measured'], $again['age'], $again['load']['one']], 'within the TTL');

        // Another reader is taking them: this one gets the last ones at once, with their age.
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_telemetry')->get_lock('snapshot', 0);
        $this->assertNotFalse($lock);
        $busy = native_telemetry::snapshot($now + native_telemetry::TTL + 5);
        $lock->release();
        $this->assertSame([$now, native_telemetry::TTL + 5, 1.0], [$busy['measured'], $busy['age'], $busy['load']['one']]);

        $later = native_telemetry::snapshot($now + native_telemetry::TTL + 6);
        $this->assertSame([$now + native_telemetry::TTL + 6, 9.0], [$later['measured'], $later['load']['one']]);
    }

    /**
     * Nothing to read yet: unknown, with no age.
     *
     * @return void
     */
    public function test_no_snapshot_is_unknown(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_telemetry')->get_lock('snapshot', 0);
        $none = native_telemetry::snapshot();
        $lock->release();
        $this->assertSame([0, -1, native_telemetry::UNKNOWN, native_telemetry::UNKNOWN], [$none['measured'],
            $none['age'], $none['source'], $none['db']['status']]);
    }

    /**
     * The age is checked again under the lock, from the committed row (re-audit 11.12.2026, #189): a reader that found
     * the reading stale, and another process measured before this one got the lock, takes that reading — no second
     * measurement within the TTL.
     *
     * @return void
     */
    public function test_the_age_is_checked_again_under_the_lock(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $now = time();
        native_telemetry::probe('sys_getloadavg', static fn(): array => [1.0, 1.0, 1.0]);
        native_telemetry::snapshot($now - native_telemetry::TTL - 10, true);
        $taken = native_telemetry::$measurements;

        // Another process measures and commits; this request's config cache still has the stale reading.
        $fresh = ['measured' => $now - 2, 'source' => 'php+moodle-dml', 'load' => ['status' => native_telemetry::OK,
            'one' => 3.0, 'five' => 3.0, 'fifteen' => 3.0, 'scope' => 'host'], 'db' => ['status' => native_telemetry::OK],
            'error' => ''];
        $DB->set_field('config_plugins', 'value', json_encode($fresh), ['plugin' => 'local_catquizlab',
            'name' => 'nativetelemetry']);
        native_telemetry::probe('sys_getloadavg', static fn(): array => [9.0, 9.0, 9.0]);

        $read = native_telemetry::snapshot($now);
        $this->assertSame($taken, native_telemetry::$measurements, 'not measured twice');
        $this->assertSame([$now - 2, 2, 3.0], [$read['measured'], $read['age'], $read['load']['one']]);
    }

    /**
     * The DB status is OK only for a reading that has its values (re-audit 11.12.2026, #189): no connection count, or no
     * time, is UNKNOWN — with the error of a failing check apart.
     *
     * @return void
     */
    public function test_an_incomplete_db_reading_is_unknown_not_ok(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        native_telemetry::probe('sys_getloadavg', static fn(): array => [1.0, 1.0, 1.0]);

        set_config('dbreadiness_facts', json_encode(['time' => time(), 'family' => 'postgres', 'status' => [],
            'variables' => []]), 'local_catquizlab');
        $none = native_telemetry::snapshot(null, true);
        $this->assertSame(native_telemetry::UNKNOWN, $none['db']['status'], 'no connection count');
        $this->assertNull($none['db']['connections']);

        set_config('dbreadiness_facts', json_encode(['time' => time(), 'family' => 'postgres',
            'status' => ['connections' => 7], 'variables' => ['max_connections' => 100]]), 'local_catquizlab');
        $full = native_telemetry::snapshot(null, true);
        $this->assertSame(native_telemetry::OK, $full['db']['status']);
        $this->assertSame(7, $full['db']['connections']);
    }
}
