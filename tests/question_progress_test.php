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

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\eta;
use local_catquizlab\local\live_progress;
use local_catquizlab\local\question_progress;
use local_catquizlab\local\registry;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\question_progress::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\eta::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\live_progress::class)]
/**
 * Progress and ETA in questions, on a fake clock (#141, #142), by identity (#180).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\question_progress
 * @covers     \local_catquizlab\local\eta
 * @covers     \local_catquizlab\local\live_progress
 */
final class question_progress_test extends \advanced_testcase {
    /** @var int The fake clock's zero. */
    protected const T0 = 1800000000;

    /** @var int The experiment. */
    protected int $experimentid = 0;

    /** @var int Course-module instances handed out. */
    protected int $instance = 9000;

    /**
     * An experiment, and the engine's table.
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
        // The processes of these tests all within the limit (#184 AK05: a process above it is no capacity).
        set_config('worker_concurrency', 50, 'local_catquizlab');
        question_progress::reset_caches();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $this->experimentid = (int) $generator->create_experiment()->id;
        // One worker up: the slot the sittings are played on.
        $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => 'w-1', 'slot' => 1,
            'status' => worker_registry::STATUS_RUNNING, 'heartbeat' => time(), 'timecreated' => time(),
            'timemodified' => time()]);
    }

    /**
     * A run with a strategy, a pool and a test.
     *
     * @param string $strategy The strategy key.
     * @param int $pool Items in its pool.
     * @param int|null $maxitems The global maximum; null for the default, -1 for unlimited.
     * @return array{runid: int, instance: int}
     */
    protected function make_run(string $strategy, int $pool, ?int $maxitems = null): array {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $definition = ['strategy' => $strategy, 'budgets' => ['global' => $maxitems === null ? []
            : ['maxitems' => $maxitems === -1 ? 'unlimited' : $maxitems]]];
        $run = $generator->create_run(['experimentid' => $this->experimentid, 'status' => registry::STATUS_RUNNING,
            'manifestjson' => json_encode(['config' => [
            'strategy' => ['key' => $strategy], 'definition' => $definition]])]);
        $instance = $this->instance++;
        $course = $this->getDataGenerator()->create_course();
        $cmid = (int) $DB->insert_record('course_modules', (object) ['course' => $course->id, 'module' => 1,
            'instance' => $instance, 'section' => 0, 'added' => time()]);
        $DB->set_field('local_catquizlab_run', 'testcmid', $cmid, ['id' => $run->id]);
        // Its root scale, as a materialised run has it: the forecast applies the population guard (0.7.90).
        $generator->create_root_scale((int) $run->id);
        $items = [];
        for ($i = 0; $i < $pool; $i++) {
            $items[] = (object) ['runid' => $run->id, 'poolid' => 0, 'questionid' => 0, 'itemname' => 'i' . $i,
                'model' => 'raschbirnbaum', 'truedifficulty' => 0, 'storeddifficulty' => 0, 'discrimination' => 1,
                'guessing' => 0, 'timecreated' => time()];
        }
        $DB->insert_records('local_catquizlab_item', $items);

        return ['runid' => (int) $run->id, 'instance' => $instance];
    }

    /**
     * A sitting: queued, being played with some questions answered, or collected.
     *
     * @param array $run From make_run().
     * @param int $status The sitting status.
     * @param int $answered Questions the engine has stored as answered.
     * @param int $runtime Seconds it took, for a collected one.
     * @param int $started Seconds after T0 it started.
     * @return array{attemptid: int, engine: int, userid: int}
     */
    protected function sitting(array $run, int $status, int $answered = 0, int $runtime = 0, int $started = 0): array {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $user = $this->getDataGenerator()->create_user();
        $person = $generator->create_person(['runid' => $run['runid'], 'moodleuserid' => $user->id]);
        $engine = 0;
        if ($status !== attempt_scheduler::STATUS_QUEUED) {
            $engine = $this->engine_attempt(
                $run,
                (int) $user->id,
                $answered,
                $status === attempt_scheduler::STATUS_RUNNING ? 'inprogress' : 'complete'
            );
        }
        $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run['runid'],
            'personid' => $person->id, 'status' => $status, 'tries' => 1,
            'engineattemptid' => $engine ?: null,
            'runtimems' => $runtime > 0 ? $runtime * 1000 : null,
            // A collected sitting carries the completion contract's verdict (#179): here a regular end; a test that
            // wants another one sets it (R2: no verdict is no regular end).
            'completionjson' => in_array(
                $status,
                [attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED],
                true
            ) ? json_encode(['class' => 'regular']) : null,
            'leaseowner' => $status === attempt_scheduler::STATUS_RUNNING ? 'w-1' : null,
            // Held well past the fake clock: in flight on it (#160 reads leases at the clock it is given).
            'leaseexpires' => $status === attempt_scheduler::STATUS_RUNNING ? self::T0 + 100000 : 0,
            'timecreated' => time(), 'timemodified' => time()]);
        if ($status !== attempt_scheduler::STATUS_QUEUED) {
            $execution = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid,
                'runid' => $run['runid'], 'tryno' => 1, 'outcome' => attempt_history::STARTED,
                'timecreated' => self::T0 + $started]);
            // The execution's identity is its start row, as job_claim writes it; the collection carries it (#181 AK01).
            $DB->set_field('local_catquizlab_attempt', 'executionid', $execution, ['id' => $attemptid]);
            $DB->set_field('local_catquizlab_attemptlog', 'executionid', $execution, ['id' => $execution]);
            if ($status === attempt_scheduler::STATUS_RUNNING) {
                // Bound at its first question, as the worker binds it, with the server's count then (0): the pace
                // counts from here (#181 AK02). Until 0.7.89 this fixture had no binding, and the forecast took the
                // unknown baseline for 0 (eta.php:797).
                $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid,
                    'runid' => $run['runid'], 'tryno' => 1, 'outcome' => attempt_history::BOUND,
                    'executionid' => $execution, 'engineattemptid' => $engine,
                    'diagnosis' => json_encode(['server' => ['found' => true,
                    'qubaid' => $this->quba_of($engine), 'questionsattempted' => 0]]),
                    'timecreated' => self::T0 + $started]);
            }
        }
        if ($status === attempt_scheduler::STATUS_COLLECTED) {
            $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid,
                'runid' => $run['runid'], 'tryno' => 1, 'outcome' => attempt_history::COLLECTED,
                'runtimems' => $runtime * 1000, 'engineattemptid' => $engine, 'executionid' => $execution,
                'timecreated' => self::T0 + $started + $runtime]);
        }

        return ['attemptid' => $attemptid, 'engine' => $engine, 'userid' => (int) $user->id];
    }

    /**
     * An engine attempt.
     *
     * @param array $run From make_run().
     * @param int $userid The simulated user.
     * @param int $answered questionsattempted.
     * @param string $state attemptstate.
     * @return int Its id.
     */
    protected function engine_attempt(array $run, int $userid, int $answered, string $state): int {
        global $DB;

        // With its question usage, as the host starts it: an attempt whose usage is gone is said apart (R2, #180).
        $usage = (int) $DB->insert_record('question_usages', (object) ['contextid' => 1, 'component' => 'mod_adaptivequiz',
            'preferredbehaviour' => 'deferredfeedback']);

        return (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => $run['instance'],
            'userid' => $userid, 'uniqueid' => $usage, 'attemptstate' => $state, 'attemptstopcriteria' => '',
            'questionsattempted' => $answered, 'timecreated' => time(), 'timemodified' => time()]);
    }

    /**
     * The snapshot, with its times recomputed on the fake clock.
     *
     * @param int $now Seconds after T0.
     * @return array
     */
    protected function snapshot(int $now): array {
        question_progress::reset_caches();
        $snapshot = live_progress::snapshot($this->experimentid);
        $snapshot['time'] = eta::estimate($this->experimentid, $snapshot, self::T0 + $now);

        return $snapshot;
    }

    /**
     * One CLASSIC sitting of 625 questions, six seconds a question: the bar and the forecast move with every
     * question, and the forecast is the actual remaining time (0, 1, 100, 624, 625).
     *
     * @return void
     */
    public function test_a_625_question_sitting_moves_question_by_question(): void {
        global $DB;

        $run = $this->make_run('classic', 625);
        $sitting = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 0);

        $expected = [0 => 0, 1 => 0, 100 => 16, 624 => 99];
        foreach ($expected as $answered => $percent) {
            $DB->set_field('adaptivequiz_attempt', 'questionsattempted', $answered, ['id' => $sitting['engine']]);
            $snapshot = $this->snapshot($answered * 6);
            $q = $snapshot['questions'];
            $this->assertSame($answered, $q['done'], "{$answered} answered");
            $this->assertSame(625, $q['expected'], 'a fixed form: the whole pool');
            $this->assertSame(question_progress::EXACT, $q['kind']);
            $this->assertSame($percent, $q['percent'], "{$answered} of 625");
            // The sitting bar does not move until the sitting is collected; that is why there is a second one.
            $this->assertSame(0, $snapshot['done']);

            $time = $snapshot['time'];
            if ($answered < eta::MIN_QUESTIONS) {
                $this->assertSame(eta::CALCULATING, $time['reliability'], "{$answered}: too few questions for a pace");
                continue;
            }
            // Forecast against what actually remains at six seconds a question.
            $this->assertSame(eta::PROVISIONAL, $time['reliability']);
            $this->assertEqualsWithDelta(6.0, $time['pace']['seconds'], 0.001);
            $this->assertSame((625 - $answered) * 6, $time['remaining'], "{$answered}: remaining seconds");
            $this->assertSame(self::T0 + 625 * 6, $time['finish'], "{$answered}: the finish does not move");
        }

        // 625: collected; the sitting and the questions are complete, and the times are the recorded ones.
        $DB->set_field('adaptivequiz_attempt', 'questionsattempted', 625, ['id' => $sitting['engine']]);
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'complete', ['id' => $sitting['engine']]);
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $sitting['attemptid'],
            'status' => attempt_scheduler::STATUS_COLLECTED, 'engineattemptid' => $sitting['engine'],
            'runtimems' => 3750000, 'leaseowner' => null, 'leaseexpires' => 0]);
        $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $sitting['attemptid'],
            'runid' => $run['runid'], 'tryno' => 1, 'outcome' => attempt_history::COLLECTED, 'runtimems' => 3750000,
            'timecreated' => self::T0 + 3750]);
        $snapshot = $this->snapshot(3750);
        $this->assertSame(625, $snapshot['questions']['done']);
        $this->assertSame(100, $snapshot['questions']['percent']);
        $this->assertSame(1, $snapshot['done']);
        $this->assertSame(eta::FINAL, $snapshot['time']['reliability']);
        $this->assertSame(0, $snapshot['time']['remaining']);
    }

    /**
     * The projection of one run, read fresh.
     *
     * @param array $run From make_run().
     * @return array
     */
    protected function project(array $run): array {
        question_progress::reset_caches();

        return question_progress::for_runs([$run['runid'] => []])[$run['runid']];
    }

    /**
     * A sitting's state, and its binding.
     *
     * @param array $sitting From sitting().
     * @param int $status The status.
     * @param int|null $engine The engine attempt bound, or null to leave it.
     * @return void
     */
    protected function move(array $sitting, int $status, ?int $engine = null): void {
        global $DB;
        $set = ['id' => $sitting['attemptid'], 'status' => $status,
            'leaseowner' => $status === attempt_scheduler::STATUS_RUNNING ? 'w-1' : null,
            'leaseexpires' => $status === attempt_scheduler::STATUS_RUNNING ? self::T0 + 100000 : 0];
        if ($engine !== null) {
            $set['engineattemptid'] = $engine;
        }
        $DB->update_record('local_catquizlab_attempt', (object) $set);
    }

    /**
     * The same engine attempt through a retry: 300 answered, requeued (its binding kept), on hold, running again at
     * 340 — the answers stay counted throughout, the remaining work falls with them, nothing is discarded (#180 AK02,
     * DoD01; CLARA run 121: 1162 answers of two requeued sittings shown as "discarded"). Until 0.7.84 a queued or held
     * sitting's answers fell out of the progress into "discarded".
     *
     * @return void
     */
    public function test_a_retry_of_the_same_engine_attempt_keeps_its_answers(): void {
        global $DB;
        $run = $this->make_run('classic', 625);
        $sitting = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 300);
        $this->sitting($run, attempt_scheduler::STATUS_QUEUED);
        $figures = fn(array $q): array => [$q['done'], $q['remaining'], $q['notahead'], $q['discarded'], $q['unknown'],
            $q['percent'], $q['diagnostics']];

        $this->assertSame([300, 950, 0, 0, 0, 24, []], $figures($this->project($run)), 'running at 300');
        // Requeued after a fetch failure: the engine attempt and its binding stay; the retry goes on in it.
        $this->move($sitting, attempt_scheduler::STATUS_QUEUED);
        $q = $this->project($run);
        $this->assertSame([300, 950, 0, 0, 0, 24, []], $figures($q), 'waiting for its retry: the same');
        $this->assertSame(300, $q['queuedanswered']);
        $this->assertSame([1, 300], $q['buckets']['queued']);
        // Held (failed, held for a decision — the persisted disposition, as job_complete records it; 0.7.90): kept, but
        // not ahead without a decision.
        $this->move($sitting, attempt_scheduler::STATUS_FAILED);
        $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $sitting['attemptid'],
            'runid' => $run['runid'], 'tryno' => 1, 'outcome' => \local_catquizlab\local\attempt_history::HELD,
            'timecreated' => time()]);
        $q = $this->project($run);
        $this->assertSame([300, 625, 325, 0, 0, 24, []], $figures($q), 'held: kept, its rest not ahead');
        $this->assertSame(300, $q['held']);
        // Requeued by hand and running again, in the same engine attempt: 340, counted once.
        $this->move($sitting, attempt_scheduler::STATUS_RUNNING);
        $DB->set_field('adaptivequiz_attempt', 'questionsattempted', 340, ['id' => $sitting['engine']]);
        $q = $this->project($run);
        $this->assertSame([340, 910, 0, 0, 0, 27, []], $figures($q), 'running again at 340');
        $this->assertSame(1250, $q['done'] + $q['remaining'] + $q['notahead'], 'the planned questions, all accounted for');

        // The page says the same: no "discarded", the kept answers in the figure.
        $snapshot = $this->snapshot(0);
        $this->assertSame(340, $snapshot['questions']['done']);
        $this->assertSame('', $snapshot['questions']['discardedtext']);
    }

    /**
     * A new generation by explicit decision: the 300 of the retired attempt are discarded — the decision is the
     * evidence —, the new attempt's 40 count (#180 AK03).
     *
     * @return void
     */
    public function test_a_new_generation_discards_only_what_was_retired(): void {
        $run = $this->make_run('classic', 625);
        $sitting = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 300);
        $this->move($sitting, attempt_scheduler::STATUS_FAILED);
        $this->setAdminUser();
        $decided = \local_catquizlab\local\sitting_recovery::decide(
            $sitting['attemptid'],
            \local_catquizlab\local\sitting_recovery::NEW_GENERATION,
            'test: replay from the start'
        );
        $this->assertTrue($decided['ok'], $decided['reason']);
        $q = $this->project($run);
        $this->assertSame([0, 300, 0, 625], [$q['done'], $q['discarded'], $q['unknown'], $q['remaining'] + $q['notahead']]);

        $new = $this->engine_attempt($run, $sitting['userid'], 40, 'inprogress');
        $this->move($sitting, attempt_scheduler::STATUS_RUNNING, $new);
        $q = $this->project($run);
        $this->assertSame([40, 300, 0, 585, 0, []], [$q['done'], $q['discarded'], $q['unknown'], $q['remaining'],
            $q['notahead'], $q['diagnostics']]);
        $snapshot = $this->snapshot(0);
        $this->assertStringContainsString('300', $snapshot['questions']['discardedtext']);
    }

    /**
     * A newer engine attempt of the person that no sitting owns is not taken for the sitting's (until 0.7.84 the
     * newest id was): the bound one counts, the other is said apart as unknown, never discarded (#180 AK01, AK03).
     *
     * @return void
     */
    public function test_a_newer_unbound_engine_attempt_is_not_the_sittings(): void {
        $run = $this->make_run('classic', 625);
        $sitting = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 300);
        $this->engine_attempt($run, $sitting['userid'], 40, 'inprogress');

        $q = $this->project($run);
        $this->assertSame([300, 40, 0, 325, []], [$q['done'], $q['unknown'], $q['discarded'], $q['remaining'],
            $q['diagnostics']]);
        $this->assertSame([1, 40], $q['buckets']['unknown']);
        $snapshot = $this->snapshot(0);
        $this->assertSame(300, $snapshot['questions']['done']);
        $this->assertSame('', $snapshot['questions']['discardedtext']);
        $this->assertStringContainsString('40', $snapshot['questions']['unknowntext']);
    }

    /**
     * No binding, two engine attempts: nothing is chosen. The answers are unknown, the person ambiguous, the sitting's
     * whole form ahead (#180 AK01, #173).
     *
     * @return void
     */
    public function test_an_unbound_sitting_with_two_attempts_is_ambiguous(): void {
        global $DB;
        $run = $this->make_run('classic', 625);
        $sitting = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 120);
        $this->engine_attempt($run, $sitting['userid'], 80, 'inprogress');
        $DB->set_field('local_catquizlab_attempt', 'engineattemptid', null, ['id' => $sitting['attemptid']]);

        $q = $this->project($run);
        $this->assertSame([0, 200, 1, 1, 625, []], [$q['done'], $q['unknown'], $q['ambiguous'], $q['unbound'],
            $q['remaining'], $q['diagnostics']]);
    }

    /**
     * Bindings that are wrong are said, not counted: one to another person's attempt, one to an attempt gone from the
     * host (#180 AK06).
     *
     * @return void
     */
    public function test_a_wrong_binding_is_diagnosed(): void {
        global $DB;
        $run = $this->make_run('classic', 625);
        $one = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 10);
        $two = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 20);
        $stranger = $this->engine_attempt($run, (int) $this->getDataGenerator()->create_user()->id, 99, 'inprogress');
        $this->move($one, attempt_scheduler::STATUS_RUNNING, $stranger);
        $DB->delete_records('adaptivequiz_attempt', ['id' => $two['engine']]);

        $q = $this->project($run);
        $this->assertSame(0, $q['done']);
        $this->assertSame(10, $q['unknown'], 'the person\'s own attempt, no longer bound');
        $this->assertSame(['foreign', 'missing'], $q['diagnostics']);
        $this->assertSame([1, 1], [$q['sittings']['foreign'], $q['sittings']['missing']]);
    }

    /**
     * A fixed form of 2500 items for 50 sittings plans 125000 answers, whatever happens to them: collected, waiting for
     * its trace, ended by the host's time limit, held, queued with its answers, running, not bound yet (#180 AK04).
     *
     * @return void
     */
    public function test_a_fixed_form_plans_its_whole_pool_for_every_sitting(): void {
        global $DB;
        $run = $this->make_run('classic', 2500);
        $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, 2500, 3000);
        $this->sitting($run, attempt_scheduler::STATUS_TRACEPENDING, 2500);
        $timeout = $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, 1000, 1200);
        $DB->set_field('local_catquizlab_attempt', 'completionjson', json_encode(['class' => 'technical',
            'technical' => 'host_timeout']), ['id' => $timeout['attemptid']]);
        $held = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 587);
        $this->move($held, attempt_scheduler::STATUS_FAILED);
        $queued = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 575);
        $this->move($queued, attempt_scheduler::STATUS_QUEUED);
        for ($i = 0; $i < 40; $i++) {
            $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 1200);
        }
        for ($i = 0; $i < 5; $i++) {
            $this->sitting($run, attempt_scheduler::STATUS_QUEUED);
        }

        $q = $this->project($run);
        $done = 2500 + 2500 + 1000 + 587 + 575 + 40 * 1200;
        $this->assertSame(question_progress::EXACT, $q['kind']);
        $this->assertSame(125000, $q['expected']);
        $this->assertSame($done, $q['done']);
        $this->assertSame((2500 - 575) + 40 * 1300 + 5 * 2500, $q['remaining']);
        $this->assertSame((2500 - 1000) + (2500 - 587), $q['notahead']);
        $this->assertSame(125000, $q['done'] + $q['remaining'] + $q['notahead']);
        // Collected is a regular end with its trace; the one waiting for its trace is said apart (R2, #180).
        $this->assertSame([1, 1, 1], [$q['buckets']['collected'][0], $q['buckets']['tracepending'][0],
            $q['buckets']['technical'][0]]);
        $this->assertSame(50, $q['sittings']['total']);
        $this->assertSame([], $q['diagnostics']);
        $this->assertSame((int) floor(100 * $done / 125000), $q['percent']);
    }

    /**
     * Twenty adaptive questions and 625 fixed ones are not weighed alike: the experiment's figure is in questions.
     *
     * @return void
     */
    public function test_a_20_and_a_625_question_run_are_weighed_by_questions(): void {
        $classic = $this->make_run('classic', 625);
        $adaptive = $this->make_run('fastest', 100, 30);
        $this->sitting($classic, attempt_scheduler::STATUS_RUNNING, 100);
        for ($i = 0; $i < 3; $i++) {
            $this->sitting($adaptive, attempt_scheduler::STATUS_COLLECTED, 20, 60, $i * 60);
        }
        $this->sitting($adaptive, attempt_scheduler::STATUS_QUEUED);
        $this->sitting($adaptive, attempt_scheduler::STATUS_QUEUED);

        $snapshot = $this->snapshot(600);
        $runs = array_column($snapshot['runs'], 'questions', 'runid');
        $this->assertSame(question_progress::EXACT, $runs[$classic['runid']]['kind']);
        $this->assertSame(625, $runs[$classic['runid']]['expected']);
        $this->assertSame(question_progress::ESTIMATE, $runs[$adaptive['runid']]['kind']);
        $this->assertEquals(20.0, $runs[$adaptive['runid']]['persitting']);
        $this->assertSame(100, $runs[$adaptive['runid']]['expected'], '60 answered plus two sittings of about 20');

        // Sittings say 3 of 6 (50 %); questions say 160 of 725 (22 %). The sums agree with the rows.
        $this->assertSame(3, $snapshot['done']);
        $this->assertSame(160, $snapshot['questions']['done']);
        $this->assertSame(725, $snapshot['questions']['expected']);
        $this->assertSame(22, $snapshot['questions']['percent']);
        $this->assertSame(question_progress::ESTIMATE, $snapshot['questions']['kind'], 'the least certain run');
        $this->assertSame(
            array_sum(array_column(array_column($snapshot['runs'], 'questions'), 'done')),
            $snapshot['questions']['done']
        );
    }

    /**
     * An early CAT stop: the maximum is the bound until enough sittings show how many a sitting really has.
     *
     * @return void
     */
    public function test_an_early_stop_turns_the_bound_into_an_estimate(): void {
        $run = $this->make_run('fastest', 100, 30);
        $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, 12, 30);
        for ($i = 0; $i < 3; $i++) {
            $this->sitting($run, attempt_scheduler::STATUS_QUEUED);
        }

        $q = $this->snapshot(60)['questions'];
        $this->assertSame(question_progress::BOUND, $q['kind']);
        $this->assertSame(12 + 3 * 30, $q['expected'], 'at most the maximum per sitting');
        $this->assertStringContainsString(get_string(
            'questions:donebound',
            'local_catquizlab',
            (object) ['done' => 12, 'expected' => 102, 'percent' => 11]
        ), $q['text']);

        $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, 12, 30);
        $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, 12, 30);
        $q = $this->snapshot(60)['questions'];
        $this->assertSame(question_progress::ESTIMATE, $q['kind']);
        $this->assertSame(36 + 3 * 12, $q['expected']);
    }

    /**
     * No maximum and no pool: the denominator is said to be unknown, never shown as a number.
     *
     * @return void
     */
    public function test_an_undeterminable_total_is_marked(): void {
        $run = $this->make_run('fastest', 0, -1);
        $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 7);

        $q = $this->snapshot(0)['questions'];
        $this->assertSame(question_progress::UNKNOWN, $q['kind']);
        $this->assertNull($q['expected']);
        $this->assertFalse($q['hasexpected']);
        $this->assertSame(get_string('questions:doneunknown', 'local_catquizlab', (object) ['done' => 7,
            'expected' => '–', 'percent' => '–']), $q['text']);
    }

    /**
     * The question figures cost the same number of queries for two runs as for twelve.
     *
     * @return void
     */
    public function test_the_query_count_does_not_grow_with_runs(): void {
        global $DB;

        $cost = function (int $n) use ($DB): int {
            $runs = [];
            for ($i = 0; $i < $n; $i++) {
                $run = $this->make_run('fastest', 10, 20);
                $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 3);
                $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, 20, 30);
                $runs[$run['runid']] = ['inflight' => 1, 'queued' => 0];
            }
            question_progress::reset_caches();
            $before = $DB->perf_get_queries();
            question_progress::for_runs($runs);

            return $DB->perf_get_queries() - $before;
        };

        $two = $cost(2);
        $twelve = $cost(12);
        $this->assertSame($two, $twelve, "2 runs cost {$two} queries, 12 cost {$twelve}");
        $this->assertLessThanOrEqual(6, $twelve);
    }

    /**
     * The CLARA case of #181 (DoD01): a CLASSIC run of 50 sittings of 2500 items, none collected, 48 being played,
     * 2 queued, and 20 executions broken off before (failed partial executions of sittings now played again in the
     * same engine attempt). On a controlled pace — every execution bound 600 s ago, 100 questions since, the claim
     * two minutes before the bind — the figures are checked against the ground truth:
     * - no sample from the broken-off executions (until 0.7.84 they were 20 "finished sittings"), they are partial;
     * - the remaining work is the whole form of the 50 sittings less what the engine has stored (the resumed
     *   sittings' earlier 50 each included, counted once);
     * - the pace is that of the answers since each bind: 6 s a question, not the 7.2 s the claim times give (0.7.89)
     *   and not the 5 s the earlier answers would give if their baseline were taken as 0;
     * - the forecast is that work at that pace on 48 slots: no sitting finished, provisional, never final.
     *
     * @return void
     */
    public function test_the_clara_case_of_181_has_no_samples_from_broken_off_executions(): void {
        global $DB;

        $run = $this->make_run('classic', 2500);
        // 48 workers up (setUp has one).
        for ($w = 2; $w <= 48; $w++) {
            $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => 'w-' . $w, 'slot' => $w,
                'status' => worker_registry::STATUS_RUNNING, 'heartbeat' => time(), 'timecreated' => time(),
                'timemodified' => time()]);
        }
        $now = 600;
        for ($i = 0; $i < 48; $i++) {
            $resumed = $i < 20;
            $user = $this->getDataGenerator()->create_user();
            /** @var \local_catquizlab_generator $generator */
            $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
            $person = $generator->create_person(['runid' => $run['runid'], 'moodleuserid' => $user->id]);
            $engine = $this->engine_attempt($run, (int) $user->id, $resumed ? 150 : 100, 'inprogress');
            $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run['runid'],
                'personid' => $person->id, 'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => $resumed ? 2 : 1,
                'engineattemptid' => $engine, 'leaseowner' => 'w-' . ($i + 1), 'leaseexpires' => self::T0 + 100000,
                'timecreated' => time(), 'timemodified' => time()]);
            $log = fn(array $row): int => (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ($row + [
                'attemptid' => $attemptid, 'runid' => $run['runid']]));
            if ($resumed) {
                // The first execution: 50 answers, then broken off by a connection timeout after 900 s; requeued.
                $first = $log(['tryno' => 1, 'outcome' => attempt_history::STARTED, 'timecreated' => self::T0 - 3000]);
                $log(['tryno' => 1, 'outcome' => attempt_history::BOUND, 'executionid' => $first,
                    'engineattemptid' => $engine, 'timecreated' => self::T0 - 2900,
                    'diagnosis' => json_encode(['server' => ['found' => true,
                    'qubaid' => $this->quba_of($engine), 'questionsattempted' => 0]])]);
                $log(['tryno' => 1, 'outcome' => attempt_history::FAILED, 'runtimems' => 900000,
                    'engineattemptid' => $engine, 'timecreated' => self::T0 - 2100]);
                $log(['tryno' => 1, 'outcome' => attempt_history::REQUEUED, 'timecreated' => self::T0 - 2100]);
            }
            // The execution now: claimed two minutes before it bound the engine attempt, bound at T0 with the
            // server's count then (50 for a resumed sitting, 0 for a new one).
            $tryno = $resumed ? 2 : 1;
            $execution = $log(['tryno' => $tryno, 'outcome' => attempt_history::STARTED, 'timecreated' => self::T0 - 120]);
            $DB->set_field('local_catquizlab_attemptlog', 'executionid', $execution, ['id' => $execution]);
            $DB->set_field('local_catquizlab_attempt', 'executionid', $execution, ['id' => $attemptid]);
            $log(['tryno' => $tryno, 'outcome' => attempt_history::BOUND, 'executionid' => $execution,
                'engineattemptid' => $engine, 'timecreated' => self::T0,
                'diagnosis' => json_encode(['server' => ['found' => true,
                    'qubaid' => $this->quba_of($engine), 'questionsattempted' => $resumed ? 50 : 0]])]);
        }
        $this->sitting($run, attempt_scheduler::STATUS_QUEUED);
        $this->sitting($run, attempt_scheduler::STATUS_QUEUED);

        // No sample from what broke off; 20 partial executions, said as such.
        $figures = \local_catquizlab\local\run_figures::read([$run['runid']], self::T0 + $now)['runs'][$run['runid']];
        $this->assertSame(['n' => 0, 's' => 0.0, 'ss' => 0.0], $figures['sample']);
        $this->assertSame([20, 0], [$figures['partial'], $figures['collected']]);
        $this->assertSame([48, 2, 1000], [$figures['flying'], $figures['queued'], $figures['flyingbaseline']]);

        // The work: 50 × 2500 planned, 28 × 100 + 20 × 150 stored, nothing discarded, nothing unknown.
        $q = $this->project($run);
        $this->assertSame([125000, 5800, 119200, 0, 0, 0], [$q['expected'], $q['done'], $q['remaining'], $q['notahead'],
            $q['discarded'], $q['unknown']]);

        $snapshot = $this->snapshot($now);
        $this->assertSame(0, $snapshot['done'], 'no sitting is finished');
        $time = $snapshot['time'];
        $this->assertSame(eta::PROVISIONAL, $time['reliability']);
        $this->assertEqualsWithDelta(6.0, $time['pace']['seconds'], 0.001, 'the pace since the bind');
        $this->assertSame(4800, $time['pace']['questions'], 'the answers of these executions');
        $this->assertEquals(48.0, $time['capacity']['slots']);
        // Ground truth at 6 s a question. In flight: 48 × 2500 − 5800 = 114200 questions, 685200 s of work; queued: two
        // sittings of 15000 s. Bound by the processors (the work shared out over 48 slots) the site is done after
        // (685200 + 30000) / 48 = 14900 s. Bound by the slots (each sitting at its own pace, as here), the resumed
        // sittings free their slots first, after 2350 × 6 = 14100 s, the queued two start then and end 15000 s
        // later: 29100 s. The forecast is the middle of its processor-bound and slot-bound end, and its range must hold
        // both true ends. Slot-bound since 0.7.90 (#181 AK11: work in flight holds its slots): the forecast knows the
        // sittings in flight only in sum (114200 questions = 45.68 sittings of 15000 s); the last one claimed has at
        // least 1 − 720/15000 = 0.952 of a sitting left (its claim 720 s ago: 14280 s), the other 47 share the rest,
        // 0.95166 each (14274.89 s). Then the two queued, 15000 s each: 29274.89 s. Middle: (14900 + 29274.89) / 2 =
        // 22087.45 s, 22088 s up. (Until 0.7.89, all work shared out over the slots first: 14900 + 15000 × 47/48 =
        // 29587.5 s, middle 22244 s.)
        $this->assertSame(22088, $time['remaining'], '(14900 + 29274.89) / 2');
        $this->assertLessThanOrEqual(14900, $time['range']['low']);
        $this->assertGreaterThanOrEqual(29100, $time['range']['high']);
        $this->assertSame(self::T0 + $now + $time['remaining'], $time['finish']);
        // Nothing collected before the completion contract either (0.7.90: such sittings are counted apart).
        $this->assertSame(0, $figures['legacy']);
        // Against the linear reference of the observed rate (#181 AK10): 119200 questions at 6 s on 48 = 14900 s;
        // the forecast's 22088 s lie within one sitting's end of it.
        $plausibility = array_column($time['runs'], null, 'runid')[$run['runid']]['plausibility'];
        $this->assertSame(['consistent', 14900, 22088, 15000], [$plausibility['verdict'], $plausibility['reference'],
            $plausibility['own'], $plausibility['allowance']]);
    }

    /**
     * A forecast that the run's observed rate does not bear out is provisional, said why (#181 AK10). Three sittings
     * of the run took 60 s a question (another load, another time); its two sittings in flight answer one every 6 s
     * now. The duration sample says 2 × 1.92 sittings of 150000 s on two slots; the rate says 4800 questions at 6 s on
     * two: 14400 s. Until 0.7.89 the forecast stood as an estimate on its own sample.
     *
     * @return void
     */
    public function test_a_forecast_the_observed_rate_does_not_bear_out_is_provisional(): void {
        global $DB;
        $run = $this->make_run('classic', 2500);
        $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => 'w-2', 'slot' => 2,
            'status' => worker_registry::STATUS_RUNNING, 'heartbeat' => time(), 'timecreated' => time(),
            'timemodified' => time()]);
        for ($i = 0; $i < 3; $i++) {
            $done = $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, 2500, 150000, -500000 + $i * 150000);
            $regular = json_encode(['class' => 'regular']);
            $DB->set_field('local_catquizlab_attempt', 'completionjson', $regular, ['id' => $done['attemptid']]);
        }
        $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 100);
        $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 100);

        $time = $this->snapshot(600)['time'];
        $own = array_column($time['runs'], null, 'runid')[$run['runid']];
        $this->assertSame('run', $own['basis']);
        $this->assertSame(['deviates', 14400], [$own['plausibility']['verdict'], $own['plausibility']['reference']]);
        $this->assertSame(eta::PROVISIONAL, $own['reliability']);
        $this->assertSame(get_string('eta:whydeviates', 'local_catquizlab'), $own['text']['reason']);
        $this->assertSame(eta::PROVISIONAL, $time['reliability']);
    }

    /**
     * Held is the persisted disposition, not an engine attempt that happens to be open (#175 AK05, #180 AK03; order of
     * 30.11.2026): a sitting whose retries are used up stays failed for good while its engine attempt is open, and a
     * sitting held for a decision stays held after the host closed its attempt. The progress, the queue and the
     * sittings table say the same. Until 0.7.89 the open engine attempt decided, both ways round.
     *
     * @return void
     */
    public function test_held_is_the_disposition_not_the_open_host(): void {
        global $DB;
        $run = $this->make_run('classic', 625);
        // Exhausted: the history's last word is "failed"; its engine attempt is still open on the host.
        $exhausted = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 200);
        $this->move($exhausted, attempt_scheduler::STATUS_FAILED);
        $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $exhausted['attemptid'],
            'runid' => $run['runid'], 'tryno' => 3, 'outcome' => attempt_history::FAILED, 'timecreated' => time()]);
        // Held for a decision: its engine attempt closed by the host meanwhile.
        $held = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 300);
        $this->move($held, attempt_scheduler::STATUS_FAILED);
        $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $held['attemptid'],
            'runid' => $run['runid'], 'tryno' => 1, 'outcome' => attempt_history::HELD, 'timecreated' => time()]);
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'complete', ['id' => $held['engine']]);

        $q = $this->project($run);
        $this->assertSame([1, 300], $q['buckets']['held'], 'held: the one with the decision pending');
        $this->assertSame([1, 200], $q['buckets']['terminal'], 'failed for good, its host open or not');
        $this->assertSame([500, 0, 750], [$q['done'], $q['remaining'], $q['notahead']]);

        $queue = attempt_scheduler::queue_breakdown($this->experimentid);
        $this->assertSame([1, 1], [$queue['heldsittings'], $queue['failed']]);

        $words = static function (int $attemptid) use ($DB): string {
            $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid]);
            $history = array_map(
                static fn($row): array => (array) $row,
                array_values($DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $attemptid], 'id ASC'))
            );

            return attempt_scheduler::state_in_words($sitting, $history)['code'];
        };
        $this->assertSame(['exhausted', 'held'], [$words($exhausted['attemptid']), $words($held['attemptid'])]);

        // The page, the poll and the forecast say the same (#180 AK05): one on hold, one failed for good.
        $this->setAdminUser();
        \local_catquizlab\local\experiment_status::reset();
        $page = \local_catquizlab\local\experiment_status::snapshot($this->experimentid, true)['progress']['now'];
        $poll = \local_catquizlab\external\live_status::execute($this->experimentid);
        $this->assertSame([1, 1], [$page['heldsittings'], $page['failed']], 'page');
        $this->assertSame([1, 1], [$poll['heldsittings'], $poll['failed']], 'poll');
        $this->assertSame([1, 1], [$this->snapshot(0)['now']['heldsittings'], $this->snapshot(0)['now']['failed']], 'snapshot');
        // The run's own row in the table and in the poll, and its export, say the same too (0.7.90): until 0.7.89 the
        // row's "failed" held both.
        $snapshot = live_progress::snapshot($this->experimentid);
        $row = array_column($snapshot['runs'], null, 'runid')[$run['runid']];
        $this->assertSame([1, 1], [$row['heldsittings'], $row['failed']], 'table');
        // Said beside the run's sittings, in the poll too: on hold and failed for good apart. The execution ends the
        // forecast does not use as samples are no failures: only in the technical line (#180 AK05, re-audit 05.12.2026).
        $this->assertSame(get_string('progress:runheld', 'local_catquizlab', 1) . ' · '
            . get_string('progress:runfailed', 'local_catquizlab', 1), $row['sittingsapart']);
        $this->assertSame(1, $snapshot['now']['notsampled']);
        $this->assertStringContainsString(
            get_string('status:technicalnotsampled', 'local_catquizlab', 1),
            \local_catquizlab\local\experiment_status::snapshot($this->experimentid, true)['technical']
        );
        $this->assertStringEndsWith(' · ' . $row['sittingsapart'], $row['sittingsshort']);
        $pollrow = array_column($poll['runs'], null, 'runid')[$run['runid']];
        $this->assertSame([1, 1], [$pollrow['heldsittings'], $pollrow['failed']], 'poll row');
        $pollprogress = array_column($poll['progress']['runs'], null, 'runid')[$run['runid']];
        $this->assertSame([1, 1], [$pollprogress['heldsittings'], $pollprogress['failed']], 'poll progress row');
        $export = [];
        foreach (\local_catquizlab\local\progress_export::table($run['runid'], $snapshot)['rows'] as $figure) {
            $export[$figure['unit'] . ':' . $figure['measure']] = $figure['value'];
        }
        $this->assertSame([1, 1], [$export['sittings:held'], $export['sittings:failedforgood']], 'export');
        $this->assertSame($row['total'], $export['sittings:planned']);
        $this->assertSame($row['questions']['held'], $export['questions:held'], 'the kept answers of the one on hold');
        $this->assertSame(1, $export['executions:partial']);

        // A decision ends the hold: decided, it counts with the ended until it is put back in the queue as decided.
        $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $held['attemptid'],
            'runid' => $run['runid'], 'tryno' => 1, 'outcome' => attempt_history::DECIDED, 'timecreated' => time()]);
        $q = $this->project($run);
        $this->assertSame([0, 0], $q['buckets']['held']);
        $this->assertSame([2, 500], $q['buckets']['terminal']);
        $this->assertSame('decided', $words($held['attemptid']));
    }

    /**
     * The disposition costs no query per sitting (#180 DoD04, #181 AK08): two held and two exhausted sittings cost as
     * many queries as forty of each, in the projection and in the queue.
     *
     * @return void
     */
    public function test_the_disposition_costs_no_query_per_sitting(): void {
        global $DB;

        $cost = function (int $n) use ($DB): array {
            $run = $this->make_run('classic', 625);
            for ($i = 0; $i < $n; $i++) {
                foreach ([attempt_history::HELD, attempt_history::FAILED] as $word) {
                    $sitting = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 10);
                    $this->move($sitting, attempt_scheduler::STATUS_FAILED);
                    $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $sitting['attemptid'],
                        'runid' => $run['runid'], 'tryno' => 1, 'outcome' => $word, 'timecreated' => time()]);
                }
            }
            question_progress::reset_caches();
            $before = $DB->perf_get_queries();
            $q = question_progress::for_runs([$run['runid'] => []])[$run['runid']];
            $projection = $DB->perf_get_queries() - $before;
            // Warmed once: the first call reads what is cached for the request after it, whatever the sittings.
            attempt_scheduler::queue_breakdown($this->experimentid);
            $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->settle_load_guard();
            $before = $DB->perf_get_queries();
            attempt_scheduler::queue_breakdown($this->experimentid);
            $this->assertSame($n, $q['buckets']['held'][0]);

            return [$projection, $DB->perf_get_queries() - $before];
        };

        $two = $cost(2);
        $forty = $cost(40);
        $this->assertSame($two, $forty, '2 against 40 held and exhausted sittings: projection, queue');
    }

    /**
     * A baseline belongs to the execution and the engine attempt it bound (order of 30.11.2026 §7): a sitting bound to
     * another engine attempt since has none, and the run has no pace — not the old count against the new attempt.
     *
     * @return void
     */
    public function test_a_baseline_of_another_engine_attempt_is_unknown(): void {
        $run = $this->make_run('classic', 625);
        $one = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 100);
        $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 100);
        $read = fn(): array => \local_catquizlab\local\run_figures::read([$run['runid']], self::T0 + 600)['runs'][$run['runid']];
        $this->assertSame([0, 2 * self::T0], [$read()['flyingbaseline'], $read()['flyingbound']]);
        $this->assertEqualsWithDelta(6.0, $this->snapshot(600)['time']['pace']['seconds'], 0.001);

        // A new generation, not bound by this execution: no baseline, no pace.
        $new = $this->engine_attempt($run, $one['userid'], 10, 'inprogress');
        $this->move($one, attempt_scheduler::STATUS_RUNNING, $new);
        $this->assertSame([null, null], [$read()['flyingbaseline'], $read()['flyingbound']]);
        $this->assertNull($this->snapshot(600)['time']['pace']);
    }

    /**
     * The snapshot and the forecast cost the same number of queries for 6 × 10 sittings as for 6 × 1000 (order of
     * 30.11.2026 §7: query budget at 6000 sittings; #181 AK08): six strategies, a CLASSIC of 2500 items among them,
     * sittings queued, running, collected, held and failed for good in each run.
     *
     * @return void
     */
    public function test_the_snapshot_costs_the_same_at_6000_sittings(): void {
        global $DB;

        $cost = function (int $per) use ($DB): int {
            $this->experimentid = (int) $this->getDataGenerator()->get_plugin_generator('local_catquizlab')
                ->create_experiment()->id;
            $strategies = ['classic' => 2500, 'fastest' => 20, 'balanced' => 20, 'allsubs' => 20, 'lowestsub' => 20,
                'highestsub' => 20];
            foreach ($strategies as $strategy => $pool) {
                $run = $this->make_run($strategy, $pool, $strategy === 'classic' ? null : 20);
                // A few with history and an engine attempt; the rest queued, written in one go.
                $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 5);
                $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, $pool, 60);
                foreach ([attempt_history::HELD, attempt_history::FAILED] as $word) {
                    $failed = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 3);
                    $this->move($failed, attempt_scheduler::STATUS_FAILED);
                    $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $failed['attemptid'],
                        'runid' => $run['runid'], 'tryno' => 1, 'outcome' => $word, 'timecreated' => time()]);
                }
                $rows = [];
                for ($i = 0; $i < $per - 4; $i++) {
                    // A large stock of unclassified ends and sittings waiting for their trace beside the queued (R2).
                    $status = [attempt_scheduler::STATUS_QUEUED, attempt_scheduler::STATUS_COLLECTED,
                        attempt_scheduler::STATUS_TRACEPENDING][$i % 3];
                    $rows[] = (object) ['runid' => $run['runid'], 'personid' => 0, 'status' => $status, 'tries' => 0,
                        'nextruntime' => 0, 'completionjson' => $status === attempt_scheduler::STATUS_COLLECTED
                            ? json_encode(['class' => 'unknown']) : null, 'timecreated' => time(), 'timemodified' => time()];
                }
                $DB->insert_records('local_catquizlab_attempt', $rows);
            }
            $this->snapshot(600);
            $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->settle_load_guard();
            $before = $DB->perf_get_queries();
            $snapshot = $this->snapshot(600);
            $this->assertSame(6 * $per, $snapshot['total']);

            return $DB->perf_get_queries() - $before;
        };

        $small = $cost(10);
        $large = $cost(1000);
        $this->assertSame($small, $large, "6 × 10 sittings cost {$small} queries, 6 × 1000 cost {$large}");
    }

    /**
     * R2 (#180 AK03, re-audit of 0.7.92/0.7.93): what is not a regular end is not "collected". A collected sitting whose
     * end the completion contract could not decide (or that has no verdict) is unclassified; one waiting for its trace
     * is tracepending; an open or held sitting whose engine attempt lost its question usage is qubamissing (and a
     * diagnostic); a held sitting without an engine attempt is held, not "ended unbound". Their answers stay counted,
     * once; the estimate per sitting comes from regular ends only.
     *
     * @return void
     */
    public function test_what_is_not_a_regular_end_is_said_apart(): void {
        global $DB;
        $run = $this->make_run('fastest', 400, 25);
        for ($i = 0; $i < 3; $i++) {
            $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, 20, 60);
        }
        $unclassified = $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, 25, 60);
        $DB->set_field(
            'local_catquizlab_attempt',
            'completionjson',
            json_encode(['class' => 'unknown']),
            ['id' => $unclassified['attemptid']]
        );
        $noverdict = $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, 25, 60);
        $DB->set_field('local_catquizlab_attempt', 'completionjson', null, ['id' => $noverdict['attemptid']]);
        $this->sitting($run, attempt_scheduler::STATUS_TRACEPENDING, 22);
        $lost = $this->sitting($run, attempt_scheduler::STATUS_RUNNING, 7);
        $DB->delete_records('question_usages', ['id' => $DB->get_field(
            'adaptivequiz_attempt',
            'uniqueid',
            ['id' => $lost['engine']]
        )]);
        // Held by its disposition, without an engine attempt bound.
        $heldunbound = $this->sitting($run, attempt_scheduler::STATUS_QUEUED);
        $this->move($heldunbound, attempt_scheduler::STATUS_FAILED);
        $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $heldunbound['attemptid'],
            'runid' => $run['runid'], 'tryno' => 1, 'outcome' => attempt_history::HELD, 'timecreated' => time()]);

        $q = $this->project($run);
        $buckets = array_map(static fn(array $b): int => $b[0], $q['buckets']);
        $this->assertSame(3, $buckets['collected'], 'regular ends only');
        $this->assertSame(2, $buckets['unclassified'], 'not decided, or no verdict');
        $this->assertSame(1, $buckets['tracepending']);
        $this->assertSame(1, $buckets['qubamissing']);
        $this->assertSame(1, $q['sittings']['held'], 'held, not ended unbound');
        $this->assertSame(0, $q['sittings']['terminal']);
        $this->assertContains('qubamissing', $q['diagnostics']);
        $this->assertSame(3 * 20 + 25 + 25 + 22 + 7, $q['done'], 'every answer once');
        // The estimate per sitting from the three regular ends (20 each), not from the unclassified 25s.
        $this->assertSame(question_progress::ESTIMATE, $q['kind']);
        $this->assertEquals(20.0, $q['persitting']);

        // What the page says, for the run and for the experiment alike (re-audit 03.12.2026 §3.10, #180 AK05): the
        // sitting without its question usage apart, in words; what does not add up in words, not as the keys of the
        // computation. RED with live_progress.php and question_progress.php of 0.7.95: "Does not add up: qubamissing".
        $words = new \ReflectionMethod(\local_catquizlab\local\live_progress::class, 'question_text');
        $words->setAccessible(true);
        foreach (['run' => $q, 'experiment' => question_progress::total([$q])] as $level => $figures) {
            $page = $words->invoke(null, $figures);
            $this->assertStringContainsString(
                get_string('questions:qubamissing', 'local_catquizlab', 1),
                $page['aparttext'],
                $level
            );
            $this->assertStringContainsString(
                get_string('questions:diag_qubamissing', 'local_catquizlab'),
                $page['diagnosticstext'],
                $level
            );
            $this->assertStringNotContainsString(': qubamissing', $page['diagnosticstext'], $level);
        }
    }

    /**
     * The plan is the denominator before the sittings exist (#186 AK05, re-audit 03.12.2026 §3.5): a classic run of a
     * five-item pool planning four sittings, one of them created and collected — 5 of 20 questions, 25 %, three
     * sittings still to be built; not 5 of 5 and 100 %. RED with question_progress.php of 0.7.95: the existing sitting
     * was the whole run.
     *
     * @return void
     */
    public function test_the_planned_sittings_are_the_denominator_before_they_exist(): void {
        global $DB;
        $run = $this->make_run('classic', 5);
        $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $run['runid']]), true);
        $manifest['config']['definition']['persons']['count'] = 4;
        $DB->set_field('local_catquizlab_run', 'manifestjson', json_encode($manifest), ['id' => $run['runid']]);
        $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, 5, 60);

        $p = $this->project($run);

        $this->assertSame([20, 5, 25, 4, 3], [$p['expected'], $p['done'], $p['percent'], $p['sittings']['total'],
            $p['sittings']['unbuilt']]);
    }

    /**
     * A duration sample is one proven whole execution (#181 AK01, re-audit 03.12.2026 §3.11): one start, one
     * collection, and the collection of that very execution. A collection without a start (a release that wrote none, a
     * log cut off), a second collection of the sitting, a retried sitting and a collection of another execution are no
     * sample; they are counted apart. RED with run_figures.php of 0.7.95: "at most one start" made the first, second and
     * fourth of these samples.
     *
     * @return void
     */
    public function test_a_sample_is_one_proven_whole_execution(): void {
        global $DB;
        $run = $this->make_run('fastest', 50);
        $regular = json_encode(['class' => \local_catquizlab\local\completion_contract::REGULAR]);
        $make = function (array $events) use ($DB, $run, $regular): void {
            $sitting = $this->sitting($run, attempt_scheduler::STATUS_COLLECTED, 10, 60);
            $DB->set_field('local_catquizlab_attempt', 'completionjson', $regular, ['id' => $sitting['attemptid']]);
            // The history is the case's own, not the helper's one start and one collection.
            $DB->delete_records('local_catquizlab_attemptlog', ['attemptid' => $sitting['attemptid']]);
            $starts = [];
            foreach ($events as $i => [$outcome, $execution]) {
                $id = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $sitting['attemptid'],
                    'runid' => $run['runid'], 'tryno' => 1, 'outcome' => $outcome,
                    'runtimems' => $outcome === attempt_history::COLLECTED ? 60000 : null, 'timecreated' => time() + $i]);
                if ($outcome === attempt_history::STARTED) {
                    $starts[] = $id;
                    $DB->set_field('local_catquizlab_attemptlog', 'executionid', $id, ['id' => $id]);
                } else {
                    $DB->set_field('local_catquizlab_attemptlog', 'executionid', $execution === 'last' ? end($starts)
                        : ($execution === 'other' ? 999999 : null), ['id' => $id]);
                }
            }
        };
        $s = attempt_history::STARTED;
        $c = attempt_history::COLLECTED;
        $make([[$s, null], [$c, 'last']]);
        $make([[$c, null]]);
        $make([[$s, null], [$c, 'last'], [$c, 'last']]);
        $make([[$s, null], [$s, null], [$c, 'last']]);
        $make([[$s, null], [$c, 'other']]);

        $figures = \local_catquizlab\local\run_figures::read([$run['runid']], time() + 100)['runs'][$run['runid']];

        $this->assertSame(1, $figures['sample']['n'], 'one whole execution');
        $this->assertSame(5, $figures['partial'], 'the others apart (one sitting had two collections)');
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

    /**
     * What a probe read while a page said 100 % of the questions.
     *
     * @return array<string, array{0: mixed[], 1: mixed[], 2: string|null}> The run, read again later, the contradiction.
     */
    public static function readings_at_all_questions(): array {
        // As read on 24.12.2026 (Moodle 5.3): 360 of 360 questions, the third sitting being handed in.
        $run = ['runid' => 429, 'done' => 2, 'total' => 3, 'failed' => 0, 'held' => 0, 'inflight' => 1, 'tracepending' => 0,
            'questions' => 360, 'expected' => 360, 'ownsittings' => 1];

        return [
            'answered, being handed in' => [$run, [], null],
            'answered, its trace on the way' => [['inflight' => 0, 'tracepending' => 1] + $run, [], null],
            'answered between the two readings' => [['questions' => 341] + $run, ['done' => 2, 'questions' => 360], null],
            'ended between the two readings' => [['questions' => 341] + $run, ['done' => 3, 'questions' => 360], null],
            'nothing open' => [['done' => 3, 'inflight' => 0, 'ownsittings' => 0] + $run, [], null],
            'one question open' => [['questions' => 359] + $run, ['done' => 2, 'questions' => 359], '359 of 360 questions'],
            'a sitting waits' => [['inflight' => 0] + $run, [], '1 sitting(s) wait'],
            'one handed in, another waits' => [['done' => 1, 'ownsittings' => 2] + $run, [], '1 sitting(s) wait'],
            'how many there are is not known' => [['expected' => null] + $run, [], 'not known'],
        ];
    }

    /**
     * #181, #199 (re-audit 2026122400): 100 % of the questions stands while the last sitting is handed in, and is a
     * contradiction while a question is unanswered or a sitting waits.
     *
     * @dataProvider readings_at_all_questions
     * @param mixed[] $run The run as read.
     * @param mixed[] $later The same a moment later.
     * @param string|null $why The contradiction; null: none.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('readings_at_all_questions')]
    public function test_all_questions_answered_is_not_all_sittings_ended(array $run, array $later, ?string $why): void {
        $said = question_progress::not_complete([$run], $later === [] ? [] : [429 => $later]);
        $this->assertCount($why === null ? 0 : 1, $said);
        if ($why !== null) {
            $this->assertStringContainsString($why, $said[0]);
        }
    }
}
