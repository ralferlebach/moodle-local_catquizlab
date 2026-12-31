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

use local_catquizlab\external\job_claim;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\registry;
use local_catquizlab\local\worker_capacity;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_capacity::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\job_claim::class)]
/**
 * The server's admission of a worker to claim (#184 AK01/AK02/DoD01, re-audit 03.12.2026 §3.6), by a test clock: no
 * positive answer to an unknown worker past the limit or to a stale generation, a planned start however far ahead
 * kept, a worker the load guard is above told to wait rather than drained.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\worker_capacity
 * @covers     \local_catquizlab\external\job_claim
 */
final class worker_admission_test extends \advanced_testcase {
    /**
     * A run with queued sittings a claim could hand out.
     *
     * @return void
     */
    protected function work(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $runid = (int) $generator->create_run(['status' => registry::STATUS_READY])->id;
        for ($i = 0; $i < 5; $i++) {
            $person = $generator->create_person(['runid' => $runid]);
            $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $runid, 'personid' => $person->id,
                'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0, 'nextruntime' => 0, 'timecreated' => time(),
                'timemodified' => time()]);
        }
    }

    /**
     * A registered, live worker in a slot, with its planned start.
     *
     * @param string $workerid The worker.
     * @param int $slot Its slot.
     * @param int $startsat Its planned start.
     * @return void
     */
    protected function worker(string $workerid, int $slot, int $startsat): void {
        global $DB;
        $this->assertNotNull(worker_registry::acquire_slot($slot, $workerid));
        worker_registry::heartbeat($workerid);
        $DB->set_field('local_catquizlab_worker', 'startsat', $startsat, ['workerid' => $workerid]);
    }

    /**
     * An unknown worker gets a slot within the limit or nothing; every slot taken, a direct claim of an unknown
     * worker gets no sitting. RED with worker_capacity.php and job_claim.php of 0.7.95: it was handed one.
     *
     * @return void
     */
    public function test_an_unknown_worker_gets_nothing_past_the_limit(): void {
        global $DB;
        $this->work();
        set_config('worker_concurrency', 2, 'local_catquizlab');
        $this->worker('w-a', 1, time() - 10);
        $this->worker('w-b', 2, time() - 10);

        $claim = job_claim::execute(
            'w-stranger',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-stranger')
        );

        $this->assertFalse($claim['hasjob']);
        $this->assertSame('unknown', $claim['refusal']);
        $this->assertSame(get_string('job:unknownworker', 'local_catquizlab'), $claim['message']);
        $this->assertSame(0, $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_RUNNING]));
    }

    /**
     * An unknown worker while no runtime is released for the worker code (#196, E2E of 16.12.2026): refused as before,
     * and told why — every slot was free, and the message said none was.
     *
     * @return void
     */
    public function test_an_unknown_worker_is_told_the_runtime_is_not_released(): void {
        $this->work();
        set_config('worker_concurrency', 2, 'local_catquizlab');
        \local_catquizlab\local\runtime_generation::release('another-runtime');
        $this->assertTrue(\local_catquizlab\local\runtime_generation::switch_pending());

        $claim = job_claim::execute('w-stranger', job_claim::WORKER_CONTRACT, '');

        $this->assertFalse($claim['hasjob']);
        $this->assertSame('unknown', $claim['refusal']);
        $this->assertSame(get_string('job:unknownworker_runtime', 'local_catquizlab'), $claim['message']);
    }

    /**
     * A stale generation — crashed, or without a heartbeat for longer than the timeout — gets nothing, whatever its
     * slot. RED with worker_capacity.php and job_claim.php of 0.7.95: it was handed a sitting.
     *
     * @return void
     */
    public function test_a_stale_generation_gets_nothing(): void {
        global $DB;
        $this->work();
        set_config('worker_concurrency', 4, 'local_catquizlab');
        $this->worker('w-old', 1, time() - 1000);
        $DB->set_field(
            'local_catquizlab_worker',
            'heartbeat',
            time() - worker_registry::HEARTBEAT_TIMEOUT - 1,
            ['workerid' => 'w-old']
        );
        $this->assertSame('stale', job_claim::execute(
            'w-old',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-old')
        )['refusal']);
        $this->worker('w-gone', 2, time() - 1000);
        $DB->set_field('local_catquizlab_worker', 'status', worker_registry::STATUS_CRASHED, ['workerid' => 'w-gone']);
        $this->assertSame('stale', job_claim::execute(
            'w-gone',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-gone')
        )['refusal']);
        $this->assertSame(0, $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_RUNNING]));
    }

    /**
     * A planned start far ahead — beyond an hour — is kept by the server whatever the worker does (direct calls, its
     * own clock); then it is admitted. The wait is no try and no empty queue.
     *
     * @return void
     */
    public function test_a_planned_start_beyond_an_hour_is_kept(): void {
        global $DB;
        $this->work();
        set_config('worker_concurrency', 4, 'local_catquizlab');
        $now = time();
        $this->worker('w-late', 1, $now + 9490);
        foreach ([$now, $now + 3600, $now + 9489] as $t) {
            // It waits reporting in (the worker's heartbeats while it waits).
            $DB->set_field('local_catquizlab_worker', 'heartbeat', $t, ['workerid' => 'w-late']);
            $a = worker_capacity::admission('w-late', $t);
            $this->assertSame(['notyet', $now + 9490 - $t], [$a['state'], $a['wait']], "at +" . ($t - $now));
        }
        $DB->set_field('local_catquizlab_worker', 'heartbeat', $now + 9490, ['workerid' => 'w-late']);
        $this->assertSame(worker_capacity::ADMITTED, worker_capacity::admission('w-late', $now + 9490)['state']);
        // Without its heartbeats it would be stale by then: a wait is reported, not assumed.
        $DB->set_field('local_catquizlab_worker', 'heartbeat', $now, ['workerid' => 'w-late']);
        $this->assertSame('stale', worker_capacity::admission('w-late', $now + 9490)['state']);
        $claim = job_claim::execute(
            'w-late',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-late')
        );
        $this->assertSame('notyet', $claim['refusal']);
        $this->assertGreaterThan(3600, $claim['admission']);
        $this->assertSame(0, (int) $DB->get_field_sql('SELECT MAX(tries) FROM {local_catquizlab_attempt}'), 'no try spent');
    }

    /**
     * The load guard lowers the limit below a worker's slot: it waits (an admission state with its seconds), it is not
     * drained; a slot above the configured limit is. RED with job_claim.php of 0.7.95: "draining" for both.
     *
     * @return void
     */
    public function test_the_load_guard_makes_a_worker_wait_not_drain(): void {
        $this->work();
        set_config('worker_concurrency', 4, 'local_catquizlab');
        $this->worker('w-1', 1, time() - 10);
        $this->worker('w-4', 4, time() - 10);
        set_config('loadguard', json_encode(['checked' => time(), 'until' => time() + 120, 'failures' => 9,
            'executions' => 10, 'share' => 0.9]), 'local_catquizlab');

        $claim = job_claim::execute(
            'w-4',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-4')
        );
        $this->assertSame('guard', $claim['refusal']);
        $this->assertGreaterThan(0, $claim['admission']);
        $this->assertTrue(job_claim::execute(
            'w-1',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-1')
        )['hasjob'], 'within the lowered limit');

        set_config('worker_concurrency', 3, 'local_catquizlab');
        $this->assertSame('draining', job_claim::execute(
            'w-4',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-4')
        )['refusal'], 'above the configured limit');
    }

    /**
     * One planner at a time (re-audit 03.12.2026 §3.6, #184 AK03): while another dispatch plans, nothing is planned and
     * no slot is taken; then two waves plan disjoint windows, the interval apart, in the gaps the first left; a planned
     * start that a worker never reached is not made up for after the outage — the next wave starts from now, one by one,
     * no burst. The planner is a seam of 0.7.96 (worker_launcher::plan_launch()); against 0.7.95 there is nothing to call,
     * so this is a regression test, no RED. What it found while written: a worker whose start was this very second was
     * not counted as a window taken, and the next wave started beside it in the same second.
     *
     * @return void
     */
    public function test_one_planner_at_a_time_and_no_burst_after_an_outage(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        // Two holders of one lock in one process need a factory that is not re-entrant.
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        set_config('worker_concurrency', 8, 'local_catquizlab');
        set_config('worker_start_stagger', 20, 'local_catquizlab');

        $other = \core\lock\lock_config::get_lock_factory('local_catquizlab_launch')->get_lock('plan', 0);
        $this->assertNotFalse($other);
        try {
            $this->assertNull(\local_catquizlab\local\worker_launcher::plan_launch(8, 3, 'wave0'));
        } finally {
            $other->release();
        }
        $this->assertSame(0, $DB->count_records('local_catquizlab_worker'), 'no slot taken while another plans');

        $now = time();
        $first = \local_catquizlab\local\worker_launcher::plan_launch(8, 3, 'wave1')['planned'];
        // The second wave: six wanted in all, three of them up already.
        $second = \local_catquizlab\local\worker_launcher::plan_launch(8, 6, 'wave2')['planned'];
        $starts = array_merge(array_column($first, 'startsat'), array_column($second, 'startsat'));
        sort($starts);
        $this->assertCount(6, $starts);
        for ($i = 1; $i < 6; $i++) {
            $this->assertGreaterThanOrEqual(20, $starts[$i] - $starts[$i - 1], 'windows the interval apart');
        }
        $this->assertLessThanOrEqual($now + 5 * 20 + 2, max($starts), 'no horizon beyond the six starts');

        // The outage: every worker of both waves gone before its start (no heartbeat), an hour later.
        $gone = $now - \local_catquizlab\local\worker_registry::HEARTBEAT_TIMEOUT - 1;
        $DB->set_field('local_catquizlab_worker', 'heartbeat', $gone);
        $DB->set_field('local_catquizlab_worker', 'status', \local_catquizlab\local\worker_registry::STATUS_CRASHED);
        $later = \local_catquizlab\local\worker_launcher::plan_launch(8, 4, 'wave3')['planned'];
        $restart = array_column($later, 'startsat');
        sort($restart);
        $this->assertCount(4, $restart);
        $this->assertGreaterThanOrEqual(time(), $restart[0], 'nothing in the past made up for');
        for ($i = 1; $i < 4; $i++) {
            $this->assertGreaterThanOrEqual(20, $restart[$i] - $restart[$i - 1], 'one by one after the outage');
        }
    }

    /**
     * What the progress page says of the admission (re-audit 03.12.2026 §3.6, #184 AK05): the limit in force and what
     * set it, the last planned start, the oldest heartbeat's age, the last claim handed out — and the same number of
     * queries for three workers as for thirty (no query per worker). The German strings: lang/de, same keys.
     *
     * @return void
     */
    public function test_the_page_says_the_admission_in_constant_queries(): void {
        global $DB;
        $this->work();
        set_config('worker_concurrency', 40, 'local_catquizlab');
        // One moment for what is written and for what is expected (#205): with a time() at each place the minute could change
        // between the two, and the page then named the minute before.
        $now = time();
        $this->worker('w-1', 1, $now - 10);
        $this->worker('w-2', 2, $now + 120);
        $this->worker('w-3', 3, $now + 240);
        $DB->set_field('local_catquizlab_worker', 'heartbeat', time() - 7, ['workerid' => 'w-1']);
        $claimed = job_claim::execute(
            'w-1',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-1')
        );
        $this->assertTrue($claimed['hasjob']);

        $summary = worker_registry::summary();
        $this->assertSame(2, $summary['waiting']);
        $text = \local_catquizlab\local\live_progress::admission_text($summary);
        $this->assertStringContainsString('40 slot(s) in force, set by the configured concurrency', $text);
        $this->assertStringContainsString(userdate($now + 240, get_string('strftimedatetimeshort', 'langconfig')), $text);
        $this->assertMatchesRegularExpression('/oldest heartbeat [0-9]+ s ago/', $text);
        $this->assertStringNotContainsString('none in the last 24 hours', $text, 'the claim just handed out');

        \local_catquizlab\local\live_progress::reset_caches();
        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->settle_load_guard();
        $before = $DB->perf_get_reads();
        \local_catquizlab\local\live_progress::admission_text(worker_registry::summary());
        $three = $DB->perf_get_reads() - $before;
        for ($i = 4; $i <= 30; $i++) {
            $this->worker('w-' . $i, $i, time() + 20 * $i);
        }
        \local_catquizlab\local\live_progress::reset_caches();
        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->settle_load_guard();
        $before = $DB->perf_get_reads();
        \local_catquizlab\local\live_progress::admission_text(worker_registry::summary());
        $this->assertSame($three, $DB->perf_get_reads() - $before, 'no query per worker');
        // Asked again in the same request (the overview, a snapshot per experiment): no query at all.
        $again = worker_registry::summary();
        $before = $DB->perf_get_reads();
        \local_catquizlab\local\live_progress::admission_text($again);
        $this->assertSame(0, $DB->perf_get_reads() - $before);
    }

    /**
     * The planned start is said as it is written, on both sides of a change of the minute (#205): the last second of a
     * minute and the first of the next are two texts, whatever the time is when the page is asked.
     *
     * @return void
     */
    public function test_the_planned_start_is_right_on_both_sides_of_a_minute(): void {
        global $DB;
        $this->work();
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $minute = (intdiv(time(), MINSECS) + 5) * MINSECS;
        $this->worker('w-1', 1, $minute - 1);
        $said = [];
        foreach ([$minute - 1, $minute] as $start) {
            $DB->set_field('local_catquizlab_worker', 'startsat', $start, ['workerid' => 'w-1']);
            \local_catquizlab\local\live_progress::reset_caches();
            $text = \local_catquizlab\local\live_progress::admission_text(worker_registry::summary());
            $this->assertStringContainsString(userdate($start, $format), $text);
            $said[] = userdate($start, $format);
        }
        $this->assertNotSame($said[0], $said[1], 'the two moments lie in two minutes');
        $this->assertStringNotContainsString($said[0], $text, 'the minute before is not said any more');
    }

    /**
     * The lifecycle in machine-readable rows (re-audit 03.12.2026 §3.6, #184 AK06): a plan with each worker's planned
     * start; a generation's first claim with plan and actual apart, once; a refusal to a stale generation and to an
     * unknown worker past the limit, once per worker and state however often it asks.
     *
     * @return void
     */
    public function test_plan_admission_and_refusal_are_written_down(): void {
        global $DB;
        $this->work();
        set_config('worker_concurrency', 2, 'local_catquizlab');
        set_config('worker_start_stagger', 0, 'local_catquizlab');
        $rows = static fn(string $event): array => array_map(
            static fn(\stdClass $r): array => json_decode((string) $r->detail, true),
            array_values($DB->get_records('local_catquizlab_runlog', ['runid' => 0, 'event' => $event], 'id'))
        );

        $planned = \local_catquizlab\local\worker_launcher::plan_launch(2, 2, 'gen')['planned'];
        $this->assertCount(2, $planned);
        $plan = $rows(\local_catquizlab\local\run_log::WORKER_PLANNED);
        $this->assertCount(1, $plan);
        $this->assertSame(['gen-1', 'gen-2'], array_column($plan[0]['planned'], 'workerid'));

        foreach (['gen-1', 'gen-2'] as $workerid) {
            worker_registry::heartbeat($workerid);
        }
        $this->assertTrue(job_claim::execute(
            'gen-1',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('gen-1')
        )['hasjob']);
        $this->assertTrue(job_claim::execute(
            'gen-1',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('gen-1')
        )['hasjob']);
        $admitted = $rows(\local_catquizlab\local\run_log::WORKER_ADMITTED);
        $this->assertCount(1, $admitted, 'the first claim of the generation, once');
        $this->assertSame(['gen-1', 1], [$admitted[0]['workerid'], $admitted[0]['slot']]);
        $this->assertSame($planned[0]['startsat'], $admitted[0]['planned']);
        $this->assertGreaterThanOrEqual(0, $admitted[0]['late']);

        $DB->set_field(
            'local_catquizlab_worker',
            'heartbeat',
            time() - worker_registry::HEARTBEAT_TIMEOUT - 1,
            ['workerid' => 'gen-2']
        );
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('stale', job_claim::execute(
                'gen-2',
                \local_catquizlab\external\job_claim::WORKER_CONTRACT,
                \local_catquizlab\local\worker_registry::generation_of('gen-2')
            )['refusal']);
        }
        // Both slots live again: an unknown worker is past the limit.
        worker_registry::heartbeat('gen-2');
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('unknown', job_claim::execute(
                'intruder',
                \local_catquizlab\external\job_claim::WORKER_CONTRACT,
                \local_catquizlab\local\worker_registry::generation_of('intruder')
            )['refusal'] ?? 'handed a sitting');
        }
        $refused = $rows(\local_catquizlab\local\run_log::WORKER_REFUSED);
        $this->assertSame([['gen-2', 'stale'], ['intruder', 'unknown']], array_map(
            static fn(array $r): array => [$r['workerid'], $r['state']],
            $refused
        ));
    }

    /**
     * Clear the claim's seam after every test.
     *
     * @return void
     */
    protected function tearDown(): void {
        job_claim::$beforelock = null;
        job_claim::$afterrecheck = null;
        worker_registry::simulate('registerwait', null);
        parent::tearDown();
    }

    /**
     * Every claim, heartbeat, report, stop and release names the process's generation, and one of an earlier process
     * of the same worker id changes nothing (#184, re-audit 05.12.2026): the new registration voids its sitting, and
     * the current process goes on.
     *
     * @return void
     */
    public function test_a_process_of_an_earlier_generation_changes_nothing(): void {
        global $DB;
        $this->work();
        $this->worker('w-1', 1, time());
        $old = worker_registry::generation_of('w-1');
        $this->assertSame(32, strlen($old));
        $claim = job_claim::execute('w-1', job_claim::WORKER_CONTRACT, $old);
        $this->assertTrue($claim['hasjob']);
        $this->assertSame($old, $claim['generation']);

        // The same worker id registered again: a new process.
        $this->assertNotNull(worker_registry::acquire_slot(1, 'w-1'));
        $new = worker_registry::generation_of('w-1');
        $this->assertNotSame($old, $new);
        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $claim['attemptid']]);
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, (int) $sitting->status, 'the old process\'s sitting is free');
        $this->assertEmpty($sitting->leaseowner);

        $this->assertSame('stale', job_claim::execute('w-1', job_claim::WORKER_CONTRACT, $old)['refusal']);
        $this->assertSame(
            'stale',
            job_claim::execute('w-1', job_claim::WORKER_CONTRACT, '')['refusal'],
            'no generation is not the registered process'
        );
        $beat = \local_catquizlab\external\worker_heartbeat::execute(
            'w-1',
            (int) $claim['attemptid'],
            'working',
            '',
            (int) $claim['executionid'],
            $old
        );
        $this->assertFalse($beat['known']);
        $this->assertTrue($beat['stop']);
        $this->assertTrue($beat['leaselost']);
        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w-1']);
        $this->assertFalse(worker_registry::report('w-1', 0, 'working', $old));
        worker_registry::record_stop('w-1', 'fatal-error', $old);
        worker_registry::release('w-1', 'gone', $old);
        $after = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w-1']);
        $this->assertSame(
            [(int) $row->status, (string) $row->workerstate, $row->lasterror, $new],
            [(int) $after->status, (string) $after->workerstate, $after->lasterror, (string) $after->generation]
        );
        $done = \local_catquizlab\external\job_complete::execute(
            (int) $claim['attemptid'],
            'finished',
            0,
            0,
            '',
            '',
            'w-1',
            '',
            (int) $claim['executionid'],
            $old
        );
        $this->assertFalse($done['acknowledged']);

        // The current process: admitted, and its heartbeat applied.
        worker_registry::heartbeat('w-1', 0, $new);
        $this->assertTrue(job_claim::execute('w-1', job_claim::WORKER_CONTRACT, $new)['hasjob']);
        $this->assertTrue(\local_catquizlab\external\worker_heartbeat::execute('w-1', 0, 'idle', '', 0, $new)['known']);
    }

    /**
     * The admission is asked again under the claim lock (#184, re-audit 05.12.2026): a process replaced between the
     * first answer and the lock is not handed a sitting.
     *
     * @return void
     */
    public function test_the_admission_is_asked_again_under_the_claim_lock(): void {
        $this->work();
        $this->worker('w-1', 1, time());
        $generation = worker_registry::generation_of('w-1');
        job_claim::$beforelock = static function (string $workerid): void {
            worker_registry::acquire_slot(1, $workerid);
        };
        $claim = job_claim::execute('w-1', job_claim::WORKER_CONTRACT, $generation);
        $this->assertFalse($claim['hasjob']);
        $this->assertSame('stale', $claim['refusal']);
    }

    /**
     * The window that was left (0.8.0, #184 AK01/AK02/DoD02, re-audit 0.7.99): a new process registers under the worker
     * id after the old process's claim asked its admission again under the claim lock and before the claim is committed.
     * The registration now waits for the claim lock: it does not get it while the claim runs (two holders in one
     * process need the file lock factory), so it is refused and asked again; registered after the claim, it voids the
     * old process's sitting. The old process's report is refused, the new process claims under its own generation, and
     * no sitting stays leased under the worker id for a process that never claimed it. RED with worker_registry.php of
     * 0.7.99: the registration went through in that window, the old process's claim was committed under the new
     * generation and its sitting stayed running, renewed by the new process's heartbeat.
     *
     * @return void
     */
    public function test_a_registration_between_recheck_and_claim_leaves_no_foreign_lease(): void {
        global $CFG, $DB;
        $this->work();
        $this->worker('w-1', 1, time() - 10);
        $old = worker_registry::generation_of('w-1');
        $CFG->lock_factory = '\core\lock\file_lock_factory';
        worker_registry::simulate('registerwait', static fn(): int => 1);
        $during = null;
        job_claim::$afterrecheck = static function (string $workerid) use (&$during): void {
            job_claim::$afterrecheck = null;
            $during = worker_registry::acquire_slot(1, $workerid);
        };
        $claim = job_claim::execute('w-1', job_claim::WORKER_CONTRACT, $old);
        $this->assertTrue($claim['hasjob'], 'the old process was admitted before the registration');
        $this->assertNull($during, 'no registration while the claim holds the claim lock');
        $this->assertSame($old, worker_registry::generation_of('w-1'), 'the claim was committed under its own generation');

        // The new process asks again, now that the claim lock is free: registered, and the old process's sitting voided.
        $this->assertNotNull(worker_registry::acquire_slot(1, 'w-1'));
        $new = worker_registry::generation_of('w-1');
        $this->assertNotSame($old, $new);
        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $claim['attemptid']]);
        $this->assertNotSame(attempt_scheduler::STATUS_RUNNING, (int) $sitting->status, 'the old lease is not kept');
        $this->assertSame(0, $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_RUNNING,
            'leaseowner' => 'w-1']), 'nothing leased under the worker id that the new process did not claim');
        $done = \local_catquizlab\external\job_complete::execute(
            (int) $claim['attemptid'],
            'finished',
            0,
            0,
            '',
            '',
            'w-1',
            '',
            (int) $claim['executionid'],
            $old
        );
        $this->assertFalse($done['acknowledged'], 'the old process reports nothing');

        // The new process claims under its generation; the old one is stale.
        worker_registry::heartbeat('w-1', 0, $new);
        $this->assertSame('stale', job_claim::execute('w-1', job_claim::WORKER_CONTRACT, $old)['refusal']);
        $this->assertTrue(job_claim::execute('w-1', job_claim::WORKER_CONTRACT, $new)['hasjob']);
    }

    /**
     * Nothing of an experiment whose deletion was accepted is handed out, before its purge runs (#161, P08).
     *
     * @return void
     */
    public function test_nothing_of_an_experiment_being_deleted_is_handed_out(): void {
        global $DB;
        $this->work();
        $this->worker('w-1', 1, time());
        $experimentid = (int) $DB->get_field_sql('SELECT MAX(experimentid) FROM {local_catquizlab_run}');
        $DB->set_field('local_catquizlab_experiment', 'timedeleting', time(), ['id' => $experimentid]);
        $claim = job_claim::execute('w-1', job_claim::WORKER_CONTRACT, worker_registry::generation_of('w-1'));
        $this->assertFalse($claim['hasjob']);
    }
}
