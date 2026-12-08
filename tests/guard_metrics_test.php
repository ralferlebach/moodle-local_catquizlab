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
use local_catquizlab\local\guard_metrics;
use local_catquizlab\local\worker_capacity;

/**
 * The load guard's count taken apart (#189 AK03, DoD02): events as the guard counts them beside executions, each
 * labelled; the guard's own decision unchanged.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\guard_metrics
 */
final class guard_metrics_test extends \advanced_testcase {
    /**
     * A history entry.
     *
     * @param int $attempt The sitting.
     * @param int $execution The execution.
     * @param string $outcome The outcome.
     * @param string $code The reason code.
     * @param int $at When.
     * @return void
     */
    protected function log(int $attempt, int $execution, string $outcome, string $code, int $at): void {
        global $DB;
        $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attempt, 'runid' => 1, 'tryno' => 1,
            'executionid' => $execution, 'outcome' => $outcome, 'reasoncode' => $code, 'timecreated' => $at]);
    }

    /**
     * Eight collected and two failed for a 5xx (8/2): the guard counts the failed ones in both sets — 2 of 12 events —,
     * the executions are 2 of 10. Each is labelled; the guard's own count is the events'.
     *
     * @return void
     */
    public function test_eight_and_two_counted_as_events_and_as_executions(): void {
        $this->resetAfterTest();
        $now = time();
        for ($i = 1; $i <= 8; $i++) {
            $this->log($i, $i, attempt_history::COLLECTED, 'finished', $now - 10);
        }
        foreach ([9, 10] as $i) {
            $this->log($i, $i, attempt_history::FAILED, 'submit_http_5xx', $now - 10);
        }
        $m = guard_metrics::window($now - 600, $now, 5);
        $this->assertSame(['capacity' => 2, 'failedcapacity' => 2, 'recoveredcapacity' => 0, 'ended' => 10,
            'share' => round(2 / 12, 3)], $m['events']);
        $this->assertSame(['ended' => 10, 'withcapacity' => 2, 'failedcapacity' => 2, 'recoveredonly' => 0,
            'share' => 0.2], $m['executions']);
        $this->assertFalse($m['small']);
        $this->assertSame('unknown', $m['answers'], 'unique answers are not in the history: not estimated');

        // The guard's own count is the events' — unchanged.
        set_config('loadguard_minfailures', 2, 'local_catquizlab');
        set_config('loadguard_share', 10, 'local_catquizlab');
        $guard = worker_capacity::load_guard($now, 8);
        $this->assertSame([2, 10], [$guard['failures'], $guard['executions']]);
        $this->assertTrue($guard['throttled'], '2 of 12 = 17 % ≥ 10 %: as before');
    }

    /**
     * Several recovered failures of one execution count several times as events and once as an execution; an
     * execution that only recovered is apart from one that failed.
     *
     * @return void
     */
    public function test_several_recovered_failures_of_one_execution_are_one_execution(): void {
        $this->resetAfterTest();
        $now = time();
        foreach ([1, 2, 3] as $n) {
            $this->log(1, 7, attempt_history::RECOVERED, 'submit_connect_timeout', $now - 30 + $n);
        }
        $this->log(1, 7, attempt_history::COLLECTED, 'finished', $now - 20);
        $this->log(2, 8, attempt_history::RECOVERED, 'submit_http_5xx', $now - 20);
        $this->log(2, 8, attempt_history::FAILED, 'submit_http_5xx', $now - 15);
        $m = guard_metrics::window($now - 600, $now, 5);
        $this->assertSame([5, 1, 4, 2], [$m['events']['capacity'], $m['events']['failedcapacity'],
            $m['events']['recoveredcapacity'], $m['events']['ended']]);
        $this->assertSame([2, 2, 1, 1, 1.0], [$m['executions']['ended'], $m['executions']['withcapacity'],
            $m['executions']['failedcapacity'], $m['executions']['recoveredonly'], $m['executions']['share']]);
    }

    /**
     * A sitting in play for hours with nothing in the window is in neither count — said apart; one of 1 ended under the
     * minimum of failures is a small denominator; the window slides.
     *
     * @return void
     */
    public function test_open_sittings_small_denominators_and_the_window(): void {
        global $DB;
        $this->resetAfterTest();
        $now = time();
        $open = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => 1, 'personid' => 1,
            'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'timecreated' => $now - 5 * 3600,
            'timemodified' => $now - 5 * 3600]);
        $this->log($open, 3, attempt_history::STARTED, '', $now - 5 * 3600);
        $this->log(5, 5, attempt_history::FAILED, 'worker_timeout', $now - 100);
        $m = guard_metrics::window($now - 600, $now, 3);
        $this->assertSame(1, $m['open'], 'five hours in play, nothing in the window');
        $this->assertSame([1, 1, true], [$m['events']['capacity'], $m['executions']['ended'], $m['small']], '1/1 < 3');

        // Slid past the failure: nothing counted, still open.
        $later = guard_metrics::window($now + 600, $now + 1200, 3);
        $this->assertSame([0, 0, null, 1], [$later['events']['capacity'], $later['executions']['ended'],
            $later['executions']['share'], $later['open']]);
        $this->assertSame(0.0, $later['events']['share']);
    }

    /**
     * The operations view shows the native indicators and the guard's count taken apart to operators only, each with
     * its unit and scope (#189 AK04, DoD03); a viewer without the capability gets none of it.
     *
     * @covers \local_catquizlab\local\worker_capacity::guard_view
     * @return void
     */
    public function test_the_view_is_for_operators_and_says_units_and_scope(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $now = time();
        $this->log(1, 1, attempt_history::FAILED, 'submit_http_5xx', $now - 10);
        \local_catquizlab\local\native_telemetry::probe('sys_getloadavg', static fn(): array => [1.5, 1.0, 0.5]);
        $view = worker_capacity::snapshot($now)['guardview']['native'];
        \local_catquizlab\local\native_telemetry::probe();
        $this->assertNotNull($view);
        $this->assertStringContainsString('not a CPU share', $view['load'], 'load average, never a CPU share');
        $this->assertStringContainsString('not the host', $view['cost']);
        $this->assertStringContainsString('1 capacity event', $view['events']);
        $this->assertStringContainsString('not used by the guard', $view['executions']);
        $this->assertStringContainsString('at most once a minute', $view['counted'], 'when, how and how often it is taken');

        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertNull(worker_capacity::snapshot($now)['guardview']['native'], 'not for a viewer without the capability');
    }

    /**
     * The count for the view is taken centrally (0.8.0, #189 AK04, re-audit 0.7.99): once per TTL for everybody, kept
     * with its time, cost and age; a second view within the TTL reads the history not at all. One reader at a time: one
     * that finds another taking it gets the last count, none if there is none yet, and waits for nothing. A failure is
     * said and keeps the count before it. RED with worker_capacity.php of 0.7.99: every view counted the window itself.
     *
     * @covers \local_catquizlab\local\guard_metrics::cached
     * @return void
     */
    public function test_the_count_is_taken_centrally_once_per_ttl_by_one_reader(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $now = time();
        $this->log(1, 1, attempt_history::FAILED, 'submit_http_5xx', $now - 10);

        // Another reader holds the count: nothing kept yet, so none, at once.
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_telemetry')->get_lock('guardmetrics', 0);
        $this->assertNotFalse($lock);
        try {
            $busy = guard_metrics::cached(300, 5, 0, $now);
        } finally {
            $lock->release();
        }
        $this->assertSame([0, -1, null], [$busy['measured'], $busy['age'], $busy['metrics']], 'none, not waited for');

        $first = guard_metrics::cached(300, 5, 0, $now);
        $this->assertSame([$now, 0, 1], [$first['measured'], $first['age'], $first['metrics']['events']['capacity']]);
        $this->assertGreaterThan(0, $first['queries'], 'its cost is said');
        $this->assertNotNull($first['ms']);

        // Within the TTL: the kept count, its age, and no query of the history.
        $this->log(2, 1, attempt_history::FAILED, 'submit_http_5xx', $now + 5);
        $reads = $DB->perf_get_reads();
        $again = guard_metrics::cached(300, 5, 0, $now + 30);
        $this->assertSame([$now, 30, 1], [$again['measured'], $again['age'], $again['metrics']['events']['capacity']]);
        $this->assertSame(0, $DB->perf_get_reads() - $reads - 1, 'only the kept count is read (one config read)');

        // After the TTL: taken again, by this reader, with the new failure.
        $later = guard_metrics::cached(300, 5, 0, $now + 61);
        $this->assertSame([$now + 61, 2], [$later['measured'], $later['metrics']['events']['capacity']]);

        // A release of the throttle inside the window is counted from, as the guard does: another count.
        $released = guard_metrics::cached(300, 5, $now + 1, $now + 62);
        $this->assertSame([$now + 62, 1], [$released['measured'], $released['metrics']['events']['capacity']]);
    }
}
