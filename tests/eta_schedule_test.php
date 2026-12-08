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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/catquizlab/tests/fixtures/execution_identity.php');

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\eta;
use local_catquizlab\local\live_progress;
use local_catquizlab\local\question_progress;
use local_catquizlab\local\registry;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\eta::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\queue_simulation::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\population_guard::class)]
/**
 * The queue of experiment 27 played through, against its ground truth (#181 AK09, AK11, DoD06; order of 30.11.2026 §7).
 *
 * Six strategies × 1000 sittings, the CLASSIC run of 2500 items, the engine's guard threshold of 50 (both engine
 * lines). 6 s a question everywhere: a CLASSIC sitting takes 15000 s, a sitting of the others 120 s. The runs were
 * queued in this order: classic, fastest, balanced, allsubs, lowestsub, highestsub.
 *
 * The ground truth is worked out by hand in each test, sitting wave by sitting wave, from what job_claim does: claim
 * order, a run not while 50 of its sittings are in play, a retry not before it is due. Where the site's processors and
 * not its slots set the pace, the last sittings of the site go faster once fewer share it; that end is worked out too,
 * and the range must hold both.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\eta
 * @covers     \local_catquizlab\local\queue_simulation
 * @covers     \local_catquizlab\local\population_guard
 */
final class eta_schedule_test extends \advanced_testcase {
    use \local_catquizlab\tests\execution_identity;

    /** @var int The fake clock. */
    protected const NOW = 1800000000;

    /** @var string[] The six strategies in the order their runs were queued. */
    protected const STRATEGIES = ['classic', 'fastest', 'balanced', 'allsubs', 'lowestsub', 'highestsub'];

    /** @var int The experiment. */
    protected int $experimentid = 0;

    /** @var int Course-module instances handed out. */
    protected int $instance = 27000;

    /** @var int Simulated users handed out (no account: only the ids are compared). */
    protected int $userids = 27100000;

    /**
     * An experiment, the engine's table, the engine's guard threshold.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        if (!$DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            $this->markTestSkipped('Needs mod_adaptivequiz.');
        }
        if (\local_catquizlab\local\population_guard::threshold() !== 50) {
            $this->markTestSkipped('Needs the engine with its threshold of 50.');
        }
        question_progress::reset_caches();
        $this->experimentid = (int) $this->getDataGenerator()->get_plugin_generator('local_catquizlab')
            ->create_experiment()->id;
    }

    /**
     * A run of a strategy with its pool, its test and its root scale (an engine context of its own, as materialised).
     *
     * @param string $strategy The strategy.
     * @return array{runid: int, instance: int}
     */
    protected function make_run(string $strategy): array {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $pool = $strategy === 'classic' ? 2500 : 20;
        $definition = ['strategy' => $strategy, 'budgets' => ['global' => $strategy === 'classic' ? [] : ['maxitems' => 20]]];
        $run = $generator->create_run(['experimentid' => $this->experimentid, 'status' => registry::STATUS_RUNNING,
            'manifestjson' => json_encode(['config' => ['strategy' => ['key' => $strategy], 'definition' => $definition]])]);
        $instance = $this->instance++;
        $cmid = (int) $DB->insert_record('course_modules', (object) ['course' => 1, 'module' => 1,
            'instance' => $instance, 'section' => 0, 'added' => self::NOW]);
        $DB->set_field('local_catquizlab_run', 'testcmid', $cmid, ['id' => $run->id]);
        $generator->create_root_scale((int) $run->id);
        $items = [];
        for ($i = 0; $i < $pool; $i++) {
            $items[] = (object) ['runid' => $run->id, 'poolid' => 0, 'questionid' => 0, 'itemname' => 'i' . $i,
                'model' => 'raschbirnbaum', 'truedifficulty' => 0, 'storeddifficulty' => 0, 'discrimination' => 1,
                'guessing' => 0, 'timecreated' => self::NOW];
        }
        $DB->insert_records('local_catquizlab_item', $items);

        return ['runid' => (int) $run->id, 'instance' => $instance];
    }

    /**
     * A person and its engine attempt.
     *
     * @param array $run From make_run().
     * @param int $answered Questions stored.
     * @param string $state attemptstate.
     * @return array{0: int, 1: int} Person id, engine attempt id.
     */
    protected function person(array $run, int $answered, string $state): array {
        global $DB;

        $userid = $this->userids++;
        $personid = (int) $DB->insert_record('local_catquizlab_person', (object) ['runid' => $run['runid'],
            'twinid' => 't' . $userid, 'twinindex' => 1, 'stratum' => 'conforming', 'abilityglobal' => 0,
            'profilejson' => '{}', 'moodleuserid' => $userid, 'timecreated' => self::NOW, 'timemodified' => self::NOW]);
        $engine = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => $run['instance'],
            'userid' => $userid, 'uniqueid' => (int) $DB->insert_record('question_usages', (object) ['contextid' => 1,
                'component' => 'mod_adaptivequiz', 'preferredbehaviour' => 'deferredfeedback']),
            'attemptstate' => $state, 'attemptstopcriteria' => '',
            'questionsattempted' => $answered, 'timecreated' => self::NOW, 'timemodified' => self::NOW]);

        return [$personid, $engine];
    }

    /**
     * Collected sittings judged regular, each $seconds long, ended well before the capacity window.
     *
     * @param array $run From make_run().
     * @param int $n How many.
     * @param int $seconds Duration of each.
     * @param int $answered Questions of each.
     * @return void
     */
    protected function collected(array $run, int $n, int $seconds, int $answered): void {
        global $DB;

        $logs = [];
        for ($i = 0; $i < $n; $i++) {
            [$personid, $engine] = $this->person($run, $answered, 'complete');
            $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run['runid'],
                'personid' => $personid, 'engineattemptid' => $engine, 'status' => attempt_scheduler::STATUS_COLLECTED,
                'completionjson' => json_encode(['class' => 'regular']), 'tries' => 1, 'runtimems' => $seconds * 1000,
                'timecreated' => self::NOW - 900000, 'timemodified' => self::NOW]);
            $end = self::NOW - 400000 + $i;
            // One structure for every row (insert_records()).
            $logs[] = (object) ['attemptid' => $attemptid, 'runid' => $run['runid'], 'tryno' => 1,
                'outcome' => attempt_history::STARTED, 'runtimems' => null, 'engineattemptid' => null,
                'timecreated' => $end - $seconds];
            $logs[] = (object) ['attemptid' => $attemptid, 'runid' => $run['runid'], 'tryno' => 1,
                'outcome' => attempt_history::COLLECTED, 'runtimems' => $seconds * 1000, 'engineattemptid' => $engine,
                'timecreated' => $end];
        }
        $DB->insert_records('local_catquizlab_attemptlog', $logs);
        $this->give_executions();
    }

    /**
     * Sittings in flight, bound at NOW with nothing answered yet: each has its whole duration ahead.
     *
     * @param array $run From make_run().
     * @param int $n How many.
     * @return void
     */
    protected function flying(array $run, int $n): void {
        global $DB;

        for ($i = 0; $i < $n; $i++) {
            [$personid, $engine] = $this->person($run, 0, 'inprogress');
            $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run['runid'],
                'personid' => $personid, 'engineattemptid' => $engine, 'status' => attempt_scheduler::STATUS_RUNNING,
                'tries' => 1, 'leaseowner' => 'w', 'leaseexpires' => self::NOW + 3600, 'timecreated' => self::NOW - 900000,
                'timemodified' => self::NOW]);
            $execution = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid,
                'runid' => $run['runid'], 'tryno' => 1, 'outcome' => attempt_history::STARTED, 'timecreated' => self::NOW]);
            $DB->set_field('local_catquizlab_attemptlog', 'executionid', $execution, ['id' => $execution]);
            $DB->set_field('local_catquizlab_attempt', 'executionid', $execution, ['id' => $attemptid]);
            $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid, 'runid' => $run['runid'],
                'tryno' => 1, 'executionid' => $execution, 'outcome' => attempt_history::BOUND, 'engineattemptid' => $engine,
                'diagnosis' => json_encode(['server' => ['found' => true,
                    'qubaid' => $this->quba_of($engine), 'questionsattempted' => 0]]),
                'timecreated' => self::NOW]);
        }
    }

    /**
     * Queued sittings, created $created seconds before NOW, due at $due (0: since ever).
     *
     * @param array $run From make_run().
     * @param int $n How many.
     * @param int $created Seconds before NOW.
     * @param int $due nextruntime.
     * @return void
     */
    protected function queued(array $run, int $n, int $created, int $due = 0): void {
        global $DB;

        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = (object) ['runid' => $run['runid'], 'personid' => 0, 'status' => attempt_scheduler::STATUS_QUEUED,
                'tries' => $due > 0 ? 1 : 0, 'nextruntime' => $due, 'timecreated' => self::NOW - $created,
                'timemodified' => self::NOW];
        }
        $DB->insert_records('local_catquizlab_attempt', $rows);
    }

    /**
     * Workers up and reporting.
     *
     * @param int $n How many.
     * @return void
     */
    protected function workers(int $n): void {
        global $DB;

        // As many as the limit lets take work (#184 AK05: a process above the limit is no capacity).
        set_config('worker_concurrency', max(1, $n), 'local_catquizlab');
        $rows = [];
        for ($i = 1; $i <= $n; $i++) {
            $rows[] = (object) ['workerid' => 'w' . $i, 'slot' => $i, 'status' => worker_registry::STATUS_RUNNING,
                'heartbeat' => time(), 'timecreated' => time(), 'timemodified' => time()];
        }
        $DB->insert_records('local_catquizlab_worker', $rows);
    }

    /**
     * The six runs.
     *
     * @return array<string, array> Strategy => run.
     */
    protected function six_runs(): array {
        $runs = [];
        foreach (self::STRATEGIES as $strategy) {
            $runs[$strategy] = $this->make_run($strategy);
        }

        return $runs;
    }

    /**
     * The times at NOW, each run's by strategy.
     *
     * @param array $runs From six_runs().
     * @return array{0: array, 1: array<string, array>} The experiment's times, each run's.
     */
    protected function times(array $runs): array {
        question_progress::reset_caches();
        $snapshot = live_progress::snapshot($this->experimentid);
        $time = eta::estimate($this->experimentid, $snapshot, self::NOW);
        $byrun = array_column($time['runs'], null, 'runid');
        $out = [];
        foreach ($runs as $strategy => $run) {
            $out[$strategy] = $byrun[$run['runid']];
        }

        return [$time, $out];
    }

    /**
     * Each run's remaining seconds.
     *
     * @param array[] $times From times(), by strategy.
     * @return array<string, ?int>
     */
    protected function remaining(array $times): array {
        return array_map(static fn(array $t): ?int => $t['remaining'], $times);
    }

    /**
     * Overlapping (experiment 27 as configured): 100 workers. The CLASSIC run plays 50 at a time — its guard scope is
     * full then —, the short runs one after the other on the other 50 slots meanwhile.
     *
     * At NOW: classic 50 collected, 50 in flight, 900 queued; fastest 50 collected, 50 in flight, 900 queued; the four
     * others 1000 queued each. Ground truth, slot by slot:
     * - classic: 50 slots throughout; the 50 in flight end at 15000 s, then 18 waves of 50: 19 × 15000 = 285000 s.
     * - fastest on the other 50: in flight to 120 s, 18 waves: 2280 s. Then balanced in 20 waves of 120 s: 4680 s,
     *   allsubs 7080 s, lowestsub 9480 s, highestsub 11880 s — 50 slots, each run filling its scope at a time.
     * Until 0.7.89 the forecast gave the CLASSIC run every slot and made the short runs wait behind all of it.
     * If the processors set the pace, the CLASSIC run's sittings go twice as fast once the short runs are done: then
     * the site is done when all its work is, over 100 slots: (50 × 15000 + 50 × 120 + 900 × 15000 + 900 × 120 +
     * 4000 × 120) / 100 = 148440 s. The forecast for the site's last run lies between the two, its range holds both.
     *
     * @return void
     */
    public function test_overlapping_runs_share_the_slots_as_the_guard_lets_them(): void {
        $runs = $this->six_runs();
        $this->workers(100);
        foreach (['classic' => [15000, 2500], 'fastest' => [120, 20]] as $strategy => [$seconds, $answered]) {
            $this->collected($runs[$strategy], 50, $seconds, $answered);
            $this->flying($runs[$strategy], 50);
        }
        $this->queued($runs['classic'], 900, 3000);
        $this->queued($runs['fastest'], 900, 2000);
        foreach (['balanced', 'allsubs', 'lowestsub', 'highestsub'] as $strategy) {
            $this->queued($runs[$strategy], 1000, 1000);
        }

        [$time, $times] = $this->times($runs);
        $this->assertEquals(100.0, $time['capacity']['slots']);
        $this->assertSame(['fastest' => 2280, 'balanced' => 4680, 'allsubs' => 7080, 'lowestsub' => 9480,
            'highestsub' => 11880], array_slice($this->remaining($times), 1), 'the short runs on the other 50 slots');
        $this->assertSame([eta::ESTIMATE, eta::ESTIMATE], [$times['classic']['reliability'], $times['fastest']['reliability']]);
        // Borrowed: 6 s a question of the others, times 20.
        $this->assertSame([eta::PROVISIONAL, '120'], [$times['balanced']['reliability'],
            (string) $times['balanced']['meanseconds']]);

        $classic = $times['classic'];
        $this->assertSame((285000 + 148440) / 2, $classic['remaining'], 'the middle of the slot- and processor-bound end');
        $this->assertLessThanOrEqual(148440, $time['range']['low']);
        $this->assertGreaterThanOrEqual(285000, $time['range']['high']);
        $this->assertSame($classic['remaining'], $time['remaining'], 'the experiment ends with its CLASSIC run');
        // Ahead of the CLASSIC run's last sitting: the work of the others in flight and handed out before it — all of
        // it, worker time; over the slots, calendar time (#181 AK09).
        $this->assertSame(50 * 120 + 900 * 120 + 4000 * 120, $classic['ahead']);
        $this->assertSame((int) round($classic['ahead'] / 100), $classic['aheadcalendar']);
        $this->assertEquals(100.0, $classic['aheadslots']);
        // Ahead of the short runs: the CLASSIC sittings in flight now and what of the short runs went before — not the
        // CLASSIC queue, which waits for the CLASSIC run's own 50 slots.
        $this->assertSame(50 * 15000, $times['fastest']['ahead']);
        $this->assertSame(50 * 15000 + 50 * 120 + 900 * 120, $times['balanced']['ahead']);
    }

    /**
     * Serial (experiment 27 as it ran on CLARA): 30 effective workers. A run never fills its guard scope of 50, so the
     * runs follow one another, and their calendar times add up.
     *
     * At NOW: classic 40 collected, 30 in flight, 930 queued; the five others 1000 queued each (durations borrowed: 6 s
     * a question of the CLASSIC run, times 20). Ground truth, slot by slot:
     * - classic: in flight to 15000 s, then 31 waves of 30: 32 × 15000 = 480000 s;
     * - then 5000 short sittings on 30 slots, in waves of 120 s from 480000 s: sitting 1000 (the last of fastest) in
     *   wave 34: 484080 s; sitting 2000 in wave 67: 488040 s; 3000 in wave 100: 492000 s; 4000 in wave 134: 496080 s;
     *   5000 in wave 167: 500040 s. The last wave is short (20 sittings): processor-bound, the site would be done at
     *   15000000 / 30 = 500000 s.
     *
     * @return void
     */
    public function test_serial_runs_add_their_calendar_times(): void {
        $runs = $this->six_runs();
        $this->workers(30);
        $this->collected($runs['classic'], 40, 15000, 2500);
        $this->flying($runs['classic'], 30);
        $this->queued($runs['classic'], 930, 3000);
        foreach (array_slice(self::STRATEGIES, 1) as $strategy) {
            $this->queued($runs[$strategy], 1000, 1000);
        }

        [$time, $times] = $this->times($runs);
        $this->assertEquals(30.0, $time['capacity']['slots']);
        $this->assertSame(['classic' => 480000, 'fastest' => 484080, 'balanced' => 488040, 'allsubs' => 492000,
            'lowestsub' => 496080, 'highestsub' => 500020], $this->remaining($times));
        $this->assertLessThanOrEqual(500000, $time['range']['low']);
        $this->assertGreaterThanOrEqual(500040, $time['range']['high']);
        // Worker time ahead of fastest's last sitting: all of the CLASSIC run's. The 20 sittings of balanced in wave 34
        // are handed out after fastest's last ten, in claim order, so they are not ahead of it. In calendar time, over
        // 30 slots: 480000 s — the CLASSIC run's end, after which fastest's 34 waves of 120 s give 484080 s —, not 14
        // million.
        $this->assertSame(30 * 15000 + 930 * 15000, $times['fastest']['ahead']);
        $this->assertSame(480000, $times['fastest']['aheadcalendar']);
    }

    /**
     * A late retry and a long CLASSIC tail: as overlapping, but 50 of fastest's sittings failed before their first
     * answer and wait for a retry due at 5000 s. They keep their place in the claim order — ahead of every run queued
     * after fastest — and are taken at the first free slot once due.
     *
     * Ground truth: fastest's regular sittings end at 120 + 17 × 120 = 2160 s; balanced from there in 20 waves:
     * 4560 s; allsubs from 4560 s, four waves until 5040 s, when the retries are due and go first: fastest ends at
     * 5160 s; allsubs' other 16 waves from there: 7080 s; lowestsub 9480 s; highestsub 11880 s. The CLASSIC run is not
     * touched: its scope is full throughout.
     *
     * @return void
     */
    public function test_a_late_retry_is_taken_at_its_place_once_due(): void {
        $runs = $this->six_runs();
        $this->workers(100);
        foreach (['classic' => [15000, 2500], 'fastest' => [120, 20]] as $strategy => [$seconds, $answered]) {
            $this->collected($runs[$strategy], 50, $seconds, $answered);
            $this->flying($runs[$strategy], 50);
        }
        $this->queued($runs['classic'], 900, 3000);
        $this->queued($runs['fastest'], 850, 2000);
        $this->queued($runs['fastest'], 50, 2000, self::NOW + 5000);
        foreach (['balanced', 'allsubs', 'lowestsub', 'highestsub'] as $strategy) {
            $this->queued($runs[$strategy], 1000, 1000);
        }

        [$time, $times] = $this->times($runs);
        $this->assertSame(['fastest' => 5160, 'balanced' => 4560, 'allsubs' => 7080, 'lowestsub' => 9480,
            'highestsub' => 11880], array_slice($this->remaining($times), 1));
        $this->assertSame((285000 + 148440) / 2, $times['classic']['remaining']);
        $this->assertSame(950, $times['fastest']['own']['sittings'], 'its own: 950 open sittings, the retries among them');
    }

    /**
     * A run the guard holds — its context cannot be established — gets no end, and nor does a run of the next
     * experiment in the line behind it; the experiment says why (#174 AK04 in the forecast).
     *
     * @return void
     */
    public function test_a_run_the_guard_holds_has_no_end(): void {
        global $DB;

        $run = $this->make_run('fastest');
        $DB->delete_records('local_catquizlab_scalemap', ['runid' => $run['runid']]);
        $this->workers(4);
        $this->collected($run, 3, 120, 20);
        $this->flying($run, 1);
        $this->queued($run, 10, 1000);

        [$time, $times] = $this->times(['fastest' => $run]);
        $expected = [eta::UNRELIABLE, get_string('eta:whyguard', 'local_catquizlab')];
        $this->assertSame($expected, [$times['fastest']['reliability'], $times['fastest']['text']['reason']]);
        $this->assertNull($times['fastest']['remaining']);
        $this->assertSame(eta::UNRELIABLE, $time['reliability']);
    }

    /**
     * The question usage of an engine attempt, as a bind reads it (engine_identity::snapshot(), #181 AK02).
     *
     * @param int $engine The engine attempt.
     * @return int
     */
    protected function quba_of(int $engine): int {
        global $DB;

        return (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['id' => $engine]);
    }
}
