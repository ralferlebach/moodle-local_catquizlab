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
use local_catquizlab\local\worker_capacity;
use local_catquizlab\local\worker_launcher;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversMethod(\local_catquizlab\local\worker_launcher::class, 'plan_starts_around')]
#[\PHPUnit\Framework\Attributes\CoversMethod(\local_catquizlab\local\worker_capacity::class, 'admission_wait')]
#[\PHPUnit\Framework\Attributes\CoversMethod(\local_catquizlab\local\worker_registry::class, 'summary')]
#[\PHPUnit\Framework\Attributes\CoversMethod(\local_catquizlab\local\worker_registry::class, 'planned_starts')]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\job_claim::class)]
/**
 * Worker admission on a test clock (R2-P1-2, #184 DoD01): staggers of 0, 1 and 20 s for 100, 400 and 500 slots — a
 * horizon far beyond an hour —, two launch waves, gaps freed by workers that died, an outage, a stop while waiting, the
 * 300 s heartbeat limit, and the CLARA state of 30.11.2026 (42 playing of which 8 asked to stop and 8 begun before their
 * start, 152 live and waiting, 188 stale, 18 sittings held by no live worker). No real waiting: every time is a test
 * clock, the server's; a worker's own clock does not enter (the server says how long, not when).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\worker_launcher::plan_starts_around
 * @covers     \local_catquizlab\local\worker_capacity::admission_wait
 * @covers     \local_catquizlab\local\worker_registry::summary
 * @covers     \local_catquizlab\local\worker_registry::planned_starts
 * @covers     \local_catquizlab\external\job_claim
 */
final class admission_testclock_test extends \advanced_testcase {
    /** @var int The test clock's start. */
    protected const T0 = 1800000000;

    /**
     * A worker row.
     *
     * @param string $id Worker id.
     * @param int $slot Slot.
     * @param array $set Fields.
     * @return void
     */
    protected function worker(string $id, int $slot, array $set = []): void {
        global $DB;

        $DB->insert_record('local_catquizlab_worker', (object) ($set + ['workerid' => $id, 'slot' => $slot,
            'status' => worker_registry::STATUS_RUNNING, 'heartbeat' => self::T0, 'startsat' => 0, 'currentattempt' => 0,
            'stoprequested' => 0, 'jobsdone' => 0, 'timestarted' => self::T0 - 60, 'timecreated' => self::T0 - 60,
            // Registered as the registry registers a process (#184): with a generation of its own.
            'generation' => 'gen-' . $id, 'timemodified' => self::T0]));
    }

    /**
     * Staggers of 0, 1 and 20 s for 100, 400 and 500 slots: every start the stagger apart, the first now, the horizon
     * exactly what the slots need (500 × 20 s: 9980 s, far past an hour) — and each worker admitted at its own start,
     * not a second before, however far ahead.
     *
     * @return void
     */
    public function test_staggers_slots_and_horizons(): void {
        $this->resetAfterTest();
        foreach ([0, 1, 20] as $stagger) {
            foreach ([100, 400, 500] as $slots) {
                $starts = worker_launcher::plan_starts_around($slots, $stagger, self::T0, []);
                $this->assertCount($slots, $starts);
                $this->assertSame(self::T0, $starts[0]);
                $this->assertSame(self::T0 + ($slots - 1) * $stagger, max($starts), "{$slots} at {$stagger} s");
                for ($i = 1; $i < $slots; $i++) {
                    $this->assertSame($stagger, $starts[$i] - $starts[$i - 1]);
                }
            }
        }
        // Admission on the server's clock: the last of 500 at 20 s waits 9980 s — never cut to an hour.
        $starts = worker_launcher::plan_starts_around(500, 20, self::T0, []);
        $this->worker('w-last', 500, ['startsat' => $starts[499]]);
        $this->assertSame(9980, worker_capacity::admission_wait('w-last', self::T0));
        $this->assertSame(1, worker_capacity::admission_wait('w-last', $starts[499] - 1));
        $this->assertSame(0, worker_capacity::admission_wait('w-last', $starts[499]));
        $this->assertSame(0, worker_capacity::admission_wait('w-unknown', self::T0), 'a worker the registry does not know');
    }

    /**
     * Two launch waves with gaps: the first plans 100 at 20 s; 30 of them die before they begin (their windows free);
     * a second wave of 30 a little later takes exactly those free windows — every start still 20 s from every other,
     * none beyond the first wave's last start: the horizon does not grow. After an outage (every planned start passed)
     * the next wave begins now and is spread again — no burst.
     *
     * @return void
     */
    public function test_two_waves_gaps_and_an_outage(): void {
        $wave1 = worker_launcher::plan_starts_around(100, 20, self::T0, []);
        $dead = array_slice($wave1, 40, 30);
        $alive = array_values(array_diff($wave1, $dead));
        $now = self::T0 + 100;
        $wave2 = worker_launcher::plan_starts_around(30, 20, $now, $alive);
        $this->assertCount(30, $wave2);
        $this->assertSame([], array_values(array_diff($wave2, $dead)), 'exactly the freed windows');
        $this->assertLessThanOrEqual(max($wave1), max($wave2), 'the horizon does not grow');
        $all = array_merge($alive, $wave2);
        sort($all);
        for ($i = 1; $i < count($all); $i++) {
            $this->assertGreaterThanOrEqual(20, $all[$i] - $all[$i - 1]);
        }
        // Repeated waves of replacements never push the horizon: ten times 30 dying and 30 replaced.
        $planned = $all;
        for ($k = 0; $k < 10; $k++) {
            $now += 50;
            $gone = array_slice(array_values(array_filter($planned, static fn(int $t): bool => $t > $now)), 0, 30);
            $planned = array_values(array_diff($planned, $gone));
            $planned = array_merge($planned, worker_launcher::plan_starts_around(30, 20, $now, $planned));
            $this->assertLessThanOrEqual(max($wave1) + 20, max($planned), "wave {$k}");
        }
        // An outage of two hours: every planned start lies in the past and holds no window; the next 50 are spread from
        // now, the stagger apart — not all at once.
        $after = self::T0 + 7200 + max($wave1) - self::T0;
        $restart = worker_launcher::plan_starts_around(50, 20, $after, $wave1);
        $this->assertSame($after, $restart[0]);
        $this->assertSame($after + 49 * 20, max($restart));
    }

    /**
     * On the server: a claim before the worker's start is refused as "not yet" with the wait, the sitting untouched (no
     * try, no execution); a stop asked for while it waits ends the waiting (draining), the sitting untouched; at its
     * start it claims. A worker whose heartbeat is 299 s old is live and waiting; at 301 s the reaper takes it and its
     * window is free for a replacement.
     *
     * @return void
     */
    public function test_waiting_stopping_and_the_heartbeat_limit(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $DB->set_field('local_catquizlab_run', 'status', \local_catquizlab\local\registry::STATUS_READY, ['id' => $run->id]);
        set_config('worker_concurrency', 3, 'local_catquizlab');
        $sitting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
            'personid' => $generator->create_person(['runid' => $run->id])->id, 'status' => attempt_scheduler::STATUS_QUEUED,
            'tries' => 0, 'timecreated' => time(), 'timemodified' => time()]);
        $now = time();
        $this->worker('w-1', 1, ['heartbeat' => $now, 'startsat' => $now + 4000]);
        $this->worker('w-2', 2, ['heartbeat' => $now, 'startsat' => $now + 4020]);
        $untouched = static fn(): array => [(int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $sitting]),
            (int) $DB->get_field('local_catquizlab_attempt', 'tries', ['id' => $sitting]),
            $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $sitting])];

        $early = job_claim::execute(
            'w-1',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-1')
        );
        $this->assertSame(['notyet', false], [$early['refusal'], $early['hasjob']]);
        $this->assertGreaterThan(3990, $early['admission']);
        $this->assertSame([attempt_scheduler::STATUS_QUEUED, 0, 0], $untouched(), 'no try, no execution');

        worker_registry::request_stop('w-2');
        $stopped = job_claim::execute(
            'w-2',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-2')
        );
        $this->assertSame(['draining', false], [$stopped['refusal'], $stopped['hasjob']]);
        $this->assertSame([attempt_scheduler::STATUS_QUEUED, 0, 0], $untouched());
        $this->assertNotContains($now + 4020, worker_registry::planned_starts(), 'asked to stop: it will not begin');

        // The heartbeat limit: 299 s is live, 301 s is reaped and its window freed.
        $DB->set_field('local_catquizlab_worker', 'heartbeat', time() - 299, ['workerid' => 'w-1']);
        $this->assertSame(1, worker_registry::summary()['waiting']);
        worker_registry::reap();
        $this->assertSame(worker_registry::STATUS_RUNNING, (int) $DB->get_field(
            'local_catquizlab_worker',
            'status',
            ['workerid' => 'w-1']
        ));
        $DB->set_field('local_catquizlab_worker', 'heartbeat', time() - 301, ['workerid' => 'w-1']);
        worker_registry::reap();
        $this->assertSame(worker_registry::STATUS_CRASHED, (int) $DB->get_field(
            'local_catquizlab_worker',
            'status',
            ['workerid' => 'w-1']
        ));
        $this->assertNotContains($now + 4000, worker_registry::planned_starts(), 'its window is free');

        // At its start it claims.
        $this->worker('w-3', 3, ['heartbeat' => time(), 'startsat' => time() - 1]);
        $claim = job_claim::execute(
            'w-3',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-3')
        );
        $this->assertTrue($claim['hasjob']);
        $this->assertSame($sitting, (int) $claim['attemptid']);
    }

    /**
     * The CLARA state of 30.11.2026 on a test clock: 42 workers playing — 8 of them asked to stop, 8 begun before their
     * planned start —, 152 live and waiting for their start, 188 registered as up without a heartbeat for longer than
     * the limit, and 18 sittings in play held by no live worker. The summary says each group, disjoint where they are,
     * the overlaps as overlaps; the next admission is the nearest start; the reaper takes the 188 and only them.
     *
     * @return void
     */
    public function test_the_clara_state_of_30_november(): void {
        global $DB;
        $this->resetAfterTest();
        $now = self::T0;
        $slot = 0;
        for ($i = 0; $i < 42; $i++) {
            $this->worker('play-' . $i, ++$slot, ['currentattempt' => 1000 + $i, 'stoprequested' => $i < 8 ? $now - 60 : 0,
                'startsat' => $i >= 8 && $i < 16 ? $now + 600 : $now - 3600]);
        }
        $starts = worker_launcher::plan_starts_around(152, 20, $now + 40, []);
        foreach ($starts as $i => $start) {
            $this->worker('wait-' . $i, ++$slot, ['startsat' => $start]);
        }
        for ($i = 0; $i < 188; $i++) {
            $this->worker('stale-' . $i, ++$slot, ['heartbeat' => $now - 301 - $i, 'startsat' => $now - 9000]);
        }
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $rows = [];
        for ($i = 0; $i < 18; $i++) {
            $rows[] = (object) ['runid' => $run->id, 'personid' => 0, 'status' => attempt_scheduler::STATUS_RUNNING,
                'tries' => 1, 'leaseowner' => 'gone-' . $i, 'leaseexpires' => $now + 600, 'timecreated' => $now,
                'timemodified' => $now];
        }
        for ($i = 0; $i < 42; $i++) {
            $rows[] = (object) ['runid' => $run->id, 'personid' => 0, 'status' => attempt_scheduler::STATUS_RUNNING,
                'tries' => 1, 'leaseowner' => 'play-' . $i, 'leaseexpires' => $now + 600, 'timecreated' => $now,
                'timemodified' => $now];
        }
        $DB->insert_records('local_catquizlab_attempt', $rows);

        $summary = worker_registry::summary($now);
        $this->assertSame(42 + 152, $summary['live']);
        $this->assertSame(42, $summary['playing']);
        $this->assertSame(8, $summary['playingdraining'], 'asked to stop, still finishing: an overlap, said');
        $this->assertSame(8, $summary['early'], 'begun before their start: an overlap, said');
        $this->assertSame(152, $summary['waiting'], 'live, not begun, not asked to stop');
        $this->assertSame(0, $summary['ready']);
        $this->assertSame(188, $summary['stale']);
        $this->assertSame(18, $summary['orphanleases']);
        $this->assertSame(40, $summary['nextadmission'], 'the nearest start of a worker that has not begun');
        $this->assertSame($summary['live'], $summary['playing'] + $summary['waiting'] + $summary['ready']
            + $summary['draining'], 'the live workers, each in one state');
        // The planned starts are those of the 152 that have not begun.
        $this->assertCount(152, worker_registry::planned_starts($now));
        // The capacity line on the progress and operations pages says the same reading (#184 AK05): the states apart,
        // the overlaps as overlaps — not the waiting processes as working capacity.
        $line = worker_capacity::snapshot($now)['text']['line'];
        foreach (
            ['194 live, each in one state: 42 playing, 0 draining', '152 waiting for their staggered start', '0 ready',
                'Of the playing, 8 asked to stop', '8 begun before their planned start', '188 registered as up without a heartbeat',
                '18 sitting(s) held by no live worker'] as $said
        ) {
            $this->assertStringContainsString($said, $line);
        }
        // The forecast's capacity from the same reading (re-audit 03.12.2026 §3.6/§3.11, #184 AK05, #181 AK07): the
        // workers admitted now — 42 playing less the 8 asked to stop, none ready —, not the 152 waiting, not the 188
        // stale, at most the limit of 400. Until 0.7.95 the forecast counted the 194 live processes as slots.
        $capacity = new \ReflectionMethod(\local_catquizlab\local\eta::class, 'capacity');
        $capacity->setAccessible(true);
        $slots = $capacity->invoke(null, ['now' => $now, 'runs' => [], 'workers' => $summary, 'limit' => 400]);
        $this->assertSame([34, 152, 40], [$slots['physical'], $slots['waiting'] ?? null, $slots['nextadmission'] ?? null]);
    }
}
