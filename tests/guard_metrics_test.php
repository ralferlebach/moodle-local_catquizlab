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
    /**
     * Reset the test hook.
     *
     * @return void
     */
    protected function tearDown(): void {
        guard_metrics::$fault = null;
        parent::tearDown();
    }

    /**
     * The view's count is kept under the release's own time, not under the guard's window start (2026120900, #189 AK04,
     * re-audit 0.8.0): that start moves with every evaluation of the guard (now - window), so every view counted
     * again. RED with the 0.8.0 behaviour put back (native_view() passing load_guard()['since'], mutation M1).
     *
     * @covers \local_catquizlab\local\worker_capacity::native_view
     * @covers \local_catquizlab\local\guard_metrics::cached
     * @return void
     */
    public function test_a_rolling_window_start_does_not_count_again_within_the_ttl(): void {
        $this->resetAfterTest();
        $now = time();
        $this->log(1, 1, attempt_history::FAILED, 'submit_http_5xx', $now - 10);
        $thresholds = ['window' => 300, 'minfailures' => 5];
        $measures = 0;
        guard_metrics::$fault = static function (string $stage) use (&$measures): void {
            $measures += $stage === 'measure' ? 1 : 0;
        };

        // Three views, each with the guard evaluated anew a second after the view took its clock: its window start
        // moves on and lies inside the view's window; there is no release.
        foreach ([0, 7, 20] as $later) {
            $guard = ['since' => $now + $later + 1 - 300, 'released' => []];
            $view = worker_capacity::native_view($guard, $thresholds, $now + $later);
            $this->assertStringContainsString('1', $view['events']);
        }
        $this->assertSame(1, $measures, 'counted once within the TTL, not once per view');
        $kept = guard_metrics::cached(300, 5, 0, $now + 20);
        $this->assertSame([guard_metrics::COUNTED, $now, 20], [$kept['status'], $kept['measured'], $kept['age']]);

        // A release in force: counted from it, under its time, which stays the same from view to view.
        $guard = ['since' => $now + 30, 'released' => ['at' => $now + 30, 'reason' => 'test', 'probation' => $now + 99]];
        worker_capacity::native_view($guard, $thresholds, $now + 31);
        $guard['since'] = $now + 30;
        worker_capacity::native_view($guard, $thresholds, $now + 45);
        $this->assertSame(2, $measures, 'the release is a new window: counted once more, then kept');
        $released = guard_metrics::cached(300, 5, $now + 30, $now + 45);
        $this->assertSame(
            [guard_metrics::COUNTED, $now + 31, $now + 30, 0],
            [$released['status'], $released['measured'], $released['since'], $released['metrics']['events']['capacity']]
        );
    }

    /**
     * The reader that gets the lock reads the kept count again under it and counts only if it is still due (2026120900,
     * #189 AK04): another reader may have counted between the first read and the lock. RED with the 0.8.0 behaviour put
     * back (counting again with what was read before the lock, mutation M2).
     *
     * @covers \local_catquizlab\local\guard_metrics::cached
     * @return void
     */
    public function test_the_kept_count_is_read_again_under_the_lock(): void {
        $this->resetAfterTest();
        $now = time();
        $this->log(1, 1, attempt_history::FAILED, 'submit_http_5xx', $now - 10);
        $other = guard_metrics::window($now - 300, $now, 5);
        $measures = 0;
        guard_metrics::$fault = static function (string $stage) use (&$measures, $now, $other): void {
            if ($stage === 'locked') {
                // Another reader counted and let go of the lock just before this one got it.
                set_config('guardmetrics', json_encode(['window' => 300, 'minfailures' => 5, 'released' => 0,
                    'measured' => $now, 'attempted' => $now, 'metrics' => $other, 'error' => '', 'ms' => 1.0,
                    'queries' => 2]), 'local_catquizlab');
            } else {
                $measures++;
            }
        };
        $result = guard_metrics::cached(300, 5, 0, $now);
        $this->assertSame(0, $measures, 'not counted a second time');
        $this->assertSame([guard_metrics::COUNTED, $now, 2], [$result['status'], $result['measured'], $result['queries']]);
        $this->assertEquals($other, $result['metrics'], 'the other reader\'s count (JSON: 1.0 is kept as 1)');
    }

    /**
     * A failed count keeps when it was last counted apart from when it was tried (2026120900, #189 AK04): the count before
     * it is shown with its own time and age, and the failure with its time; nothing counted at all is unknown, not
     * zero. RED with the 0.8.0 behaviour put back ("measured" renewed on a failure, old data shown as new, mutation M3);
     * native_view() of 0.8.0 showed no count as zero events.
     *
     * @covers \local_catquizlab\local\guard_metrics::cached
     * @covers \local_catquizlab\local\worker_capacity::native_view
     * @return void
     */
    public function test_a_failed_count_keeps_its_time_and_no_count_is_unknown(): void {
        $this->resetAfterTest();
        $now = time();
        $this->log(1, 1, attempt_history::FAILED, 'submit_http_5xx', $now - 10);
        $thresholds = ['window' => 300, 'minfailures' => 5];
        $guard = ['since' => $now - 300, 'released' => []];
        guard_metrics::$fault = static function (string $stage): void {
            if ($stage === 'measure') {
                throw new \dml_read_exception('test');
            }
        };

        // Nothing counted before: no count, and the view says unknown — not "0 capacity events".
        $none = guard_metrics::cached(300, 5, 0, $now);
        $this->assertSame(
            [guard_metrics::FAILED, 0, $now, -1, null, 'dml_read_exception'],
            [$none['status'], $none['measured'], $none['attempted'], $none['age'], $none['metrics'], $none['error']]
        );
        $view = worker_capacity::native_view($guard, $thresholds, $now + 1);
        $this->assertSame(get_string('loadguard:eventsunknown', 'local_catquizlab'), $view['events']);
        $this->assertSame(get_string('loadguard:executionsunknown', 'local_catquizlab'), $view['executions']);
        $this->assertSame(['', ''], [$view['open'], $view['small']]);
        $this->assertStringContainsString('dml_read_exception', $view['counted']);

        // Counted after the TTL; a later failure keeps that count with its own time and age.
        guard_metrics::$fault = null;
        $first = guard_metrics::cached(300, 5, 0, $now + 61);
        $this->assertSame([guard_metrics::COUNTED, $now + 61], [$first['status'], $first['measured']]);
        guard_metrics::$fault = static function (string $stage): void {
            if ($stage === 'measure') {
                throw new \dml_read_exception('test');
            }
        };
        $failed = guard_metrics::cached(300, 5, 0, $now + 130);
        $this->assertSame(
            [guard_metrics::FAILED, $now + 61, $now + 130, 69, 1],
            [$failed['status'], $failed['measured'], $failed['attempted'], $failed['age'],
            $failed['metrics']['events']['capacity']]
        );
        $view = worker_capacity::native_view($guard, $thresholds, $now + 131);
        $this->assertStringContainsString(gmdate('H:i:s', $now + 61), $view['counted'], 'the count\'s own time');
        $this->assertStringContainsString(gmdate('H:i:s', $now + 130), $view['counted'], 'the failure\'s time');
    }

    /**
     * A count is shown only for the window it was taken over (2026120900, #189 AK04): with the window changed and another
     * reader counting, the view gets no count and says that the window changed. RED with the 0.8.0 behaviour put back
     * (the count of the old window handed out, mutation M4).
     *
     * @covers \local_catquizlab\local\guard_metrics::cached
     * @return void
     */
    public function test_a_changed_window_shows_no_count_of_the_old_one(): void {
        global $CFG;
        $this->resetAfterTest();
        $now = time();
        $this->log(1, 1, attempt_history::FAILED, 'submit_http_5xx', $now - 10);
        $this->assertSame(guard_metrics::COUNTED, guard_metrics::cached(300, 5, 0, $now)['status']);

        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_telemetry')->get_lock('guardmetrics', 0);
        $this->assertNotFalse($lock);
        try {
            $changed = guard_metrics::cached(600, 5, 0, $now + 5);
            $released = guard_metrics::cached(300, 5, $now + 2, $now + 5);
        } finally {
            $lock->release();
        }
        $this->assertSame(
            [guard_metrics::CHANGED, null, 0, -1],
            [$changed['status'], $changed['metrics'], $changed['measured'], $changed['age']]
        );
        $this->assertSame([guard_metrics::CHANGED, null], [$released['status'], $released['metrics']]);
    }
}
