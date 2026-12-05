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
require_once($CFG->dirroot . '/mod/adaptivequiz/catmodel/catquiz/tests/fixtures/trace_scenario.php');
require_once($CFG->dirroot . '/local/catquiz/lib.php');

use adaptivequizcatmodel_catquiz\local\monitoring\request_simulator;
use adaptivequizcatmodel_catquiz\trace_scenario;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\engine_hygiene;
use local_catquizlab\local\engine_identity;
use local_catquizlab\local\registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\engine_hygiene::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\task\pipeline_tick::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\task\kick_pipeline::class)]
/**
 * No tick deletes a start in progress (#178, re-audit 27.11.2026).
 *
 * CLARA, run 120, sitting 46856: the host wrote its attempt (uniqueid 0), the CAT model its attempt for it, the usage was
 * saved a second later — and between the two the pipeline tick deleted every lab attempt without a usage. Here, with
 * the real engine: the host's attempt is created and stopped right there (host insert and the CAT model's callback,
 * no usage yet), the scheduled tick and the ad-hoc tick both run, and the start goes on. Until 0.7.84 the host's attempt
 * was gone after the first tick (RED: run with classes/local/engine_hygiene.php and classes/task/pipeline_tick.php of
 * 0.7.84); now it is kept, the start finishes in it, and the sitting binds it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\engine_hygiene
 * @covers     \local_catquizlab\task\pipeline_tick
 * @covers     \local_catquizlab\task\kick_pipeline
 */
final class engine_hygiene_test extends \advanced_testcase {
    /**
     * Run a task as cron would, its output kept out of the test's.
     *
     * @param \core\task\task_base $task The task.
     * @return string What it said.
     */
    protected function run_task(\core\task\task_base $task): string {
        ob_start();
        $task->execute();

        return (string) ob_get_clean();
    }

    /**
     * A start of the real engine, stopped between the host's attempt and its question usage; both ticks; the start goes
     * on in the same attempt.
     *
     * @return void
     */
    public function test_no_tick_deletes_a_start_in_progress(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'local_catquizlab');
        putenv('CATQUIZ_TESTING_SKIP_FEEDBACK=true');
        $scenario = trace_scenario::create($this->getDataGenerator());
        /** @var \local_catquizlab_generator $lab */
        $lab = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $runid = (int) $lab->create_run(['status' => registry::STATUS_RUNNING,
            'testcmid' => (int) $scenario->adaptivequiz->cm->id])->id;
        $person = $lab->create_person(['runid' => $runid, 'moodleuserid' => $scenario->userid]);
        $sitting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $runid,
            'personid' => $person->id, 'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'executionid' => 31,
            'leaseowner' => 'w1', 'leaseexpires' => time() + 300, 'timecreated' => time(), 'timemodified' => time()]);

        // The host writes its attempt and the CAT model its own for it; the question usage comes with the first item.
        $this->setUser($scenario->userid);
        $host = (new \mod_adaptivequiz\local\attempt($scenario->adaptivequiz, $scenario->userid))->get_attempt();
        $this->setAdminUser();
        $this->assertSame(0, (int) $host->uniqueid, 'between the host\'s insert and the usage');
        $inventory = engine_hygiene::inventory();
        $this->assertSame([1, 1, engine_hygiene::INITIALISING, engine_hygiene::KEPT, [31]], [$inventory['count'],
            $inventory['initialising'], $inventory['rows'][0]['state'], $inventory['rows'][0]['decision'],
            $inventory['rows'][0]['executions']]);

        // The scheduled tick and the ad-hoc one, at this very moment.
        $said = $this->run_task(new \local_catquizlab\task\pipeline_tick());
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $host->id]), 'kept by the scheduled tick');
        $this->assertStringContainsString('without a question usage, kept', $said);
        $this->assertStringNotContainsString('removed', $said);
        $this->run_task(new \local_catquizlab\task\kick_pipeline());
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $host->id]), 'kept by the ad-hoc tick');
        // The decision in the sitting's history, once for both ticks, with the attempt and why (#176 AK06).
        $kept = $DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $sitting,
            'outcome' => \local_catquizlab\local\attempt_history::HYGIENE_KEPT]);
        $this->assertCount(1, $kept);
        $kept = reset($kept);
        $this->assertSame([(int) $host->id, 31, 'hygiene_kept_initialising'], [(int) $kept->engineattemptid,
            (int) $kept->executionid, $kept->reasoncode]);
        $this->assertSame(engine_hygiene::KEPT, json_decode($kept->diagnosis, true)['hygiene']['decision']);

        // The start goes on — in the same attempt — and the sitting binds it.
        $this->setUser($scenario->userid);
        $first = request_simulator::request($scenario->adaptivequiz, $scenario->context, $scenario->userid, null);
        $this->setAdminUser();
        $this->assertNotNull($first['questionid']);
        $this->assertSame((int) $host->id, (int) $first['attemptid'], 'the same attempt, no second one');
        $this->assertSame(1, $DB->count_records('adaptivequiz_attempt', ['userid' => $scenario->userid]));
        $usage = (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['id' => $host->id]);
        $this->assertGreaterThan(0, $usage);
        $bound = engine_identity::bind($sitting, $usage, 'w1', 31);
        $this->assertTrue($bound['found'], $bound['reason']);
        $this->assertSame((int) $host->id, $bound['engineattemptid']);
        $this->assertSame(0, engine_hygiene::inventory()['count']);
    }

    /**
     * A start that failed (no sitting being played) is counted and kept too; another account's attempt is not counted.
     *
     * @return void
     */
    public function test_a_failed_start_is_counted_and_kept(): void {
        global $DB;
        $this->resetAfterTest();
        if (!$DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            $this->markTestSkipped('Needs mod_adaptivequiz.');
        }
        /** @var \local_catquizlab_generator $lab */
        $lab = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        set_config('enabled', 1, 'local_catquizlab');
        $runid = (int) $lab->create_run()->id;
        $user = $this->getDataGenerator()->create_user();
        $lab->create_person(['runid' => $runid, 'moodleuserid' => $user->id]);
        $dead = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => 77, 'userid' => $user->id,
            'uniqueid' => 0, 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '', 'questionsattempted' => 0,
            'timecreated' => time() - 7200, 'timemodified' => time() - 7200]);
        $stranger = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => 77,
            'userid' => $this->getDataGenerator()->create_user()->id, 'uniqueid' => 0, 'attemptstate' => 'inprogress',
            'attemptstopcriteria' => '', 'questionsattempted' => 0, 'timecreated' => time(), 'timemodified' => time()]);
        $inventory = engine_hygiene::inventory(50, time());
        $this->assertSame([1, 0, 1], [$inventory['count'], $inventory['initialising'], $inventory['notplayed']]);
        $this->assertSame([$dead, engine_hygiene::NOT_PLAYED, engine_hygiene::KEPT], [$inventory['rows'][0]['attemptid'],
            $inventory['rows'][0]['state'], $inventory['rows'][0]['decision']]);
        $this->assertGreaterThanOrEqual(7200, $inventory['rows'][0]['ageseconds']);
        $this->run_task(new \local_catquizlab\task\pipeline_tick());
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $dead]), 'not by age either');
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $stranger]));
        $this->assertSame(0, $DB->count_records('local_catquizlab_attemptlog'), 'no sitting being played: no history row');
    }

    /**
     * A failed start is removed only by the host's lifecycle API (mod_adaptivequiz #27, #178): an attempt of no sitting
     * being played whose first binding failed long enough ago goes; a start without that mark, a young failure and an
     * attempt of a sitting being played stay.
     *
     * @return void
     */
    public function test_a_failed_start_is_removed_only_by_the_host(): void {
        global $DB;
        $this->resetAfterTest();
        if (!method_exists('\\mod_adaptivequiz\\local\\attempt\\lifecycle', 'abort_initialization')) {
            $this->markTestSkipped('Needs mod_adaptivequiz with the lifecycle API (#27).');
        }
        /** @var \local_catquizlab_generator $lab */
        $lab = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $runid = (int) $lab->create_run(['status' => registry::STATUS_RUNNING, 'testcmid' => (int) $activity->cmid])->id;
        $attempt = function (int $failedago, bool $playing) use ($DB, $lab, $runid, $activity): int {
            $user = $this->getDataGenerator()->create_user();
            $person = $lab->create_person(['runid' => $runid, 'moodleuserid' => $user->id]);
            // Every owner has its sitting (#178 AK02: no sitting, no hand-over); the idle ones failed.
            $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $runid, 'personid' => $person->id,
                'status' => $playing ? attempt_scheduler::STATUS_RUNNING : attempt_scheduler::STATUS_FAILED, 'tries' => 1,
                'nextruntime' => 0, 'timecreated' => time(), 'timemodified' => time()]);
            $time = time() - 600;
            return (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => $activity->id,
                'userid' => $user->id, 'uniqueid' => 0, 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '',
                'questionsattempted' => 0, 'difficultysum' => 0, 'standarderror' => 999, 'measure' => 0,
                'timecreated' => $time, 'timemodified' => $time, 'initfailed' => $failedago > 0 ? time() - $failedago : 0]);
        };
        $failed = $attempt(120, false);
        $unmarked = $attempt(0, false);
        $young = $attempt(10, false);
        $playing = $attempt(120, true);

        $result = engine_hygiene::abort_failed_starts(engine_hygiene::inventory());

        $this->assertSame(1, $result['aborted']);
        ksort($result['verdicts']);
        $this->assertSame([$failed => 'aborted', $unmarked => 'notfailed', $young => 'young'], $result['verdicts']);
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $failed]));
        foreach ([$unmarked, $young, $playing] as $kept) {
            $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $kept]));
        }
    }

    /**
     * A failed start of one of the lab's persons, owned or not: a run on an activity, the person, its sitting, and the
     * host's attempt whose first binding failed two minutes ago.
     *
     * @param int|null $instance Put the attempt in this adaptivequiz instance (another activity), or in the run's.
     * @return array{runid: int, sitting: int, userid: int, attemptid: int, timecreated: int, activity: \stdClass}
     */
    protected function failed_start(?int $instance = null): array {
        global $DB;
        /** @var \local_catquizlab_generator $lab */
        $lab = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $runid = (int) $lab->create_run(['status' => registry::STATUS_RUNNING, 'testcmid' => (int) $activity->cmid])->id;
        $user = $this->getDataGenerator()->create_user();
        $person = $lab->create_person(['runid' => $runid, 'moodleuserid' => $user->id]);
        $sitting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $runid,
            'personid' => $person->id, 'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 1, 'nextruntime' => 0,
            'timecreated' => time(), 'timemodified' => time() - 300]);
        $time = time() - 600;
        $attemptid = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => $instance ?? $activity->id,
            'userid' => $user->id, 'uniqueid' => 0, 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '',
            'questionsattempted' => 0, 'difficultysum' => 0, 'standarderror' => 999, 'measure' => 0,
            'timecreated' => $time, 'timemodified' => $time, 'initfailed' => time() - 120]);

        return ['runid' => $runid, 'sitting' => $sitting, 'userid' => (int) $user->id, 'attemptid' => $attemptid,
            'timecreated' => $time, 'activity' => $activity];
    }

    /**
     * What the hygiene must not change of an account: its engine attempts, CAT attempts, person parameters, question
     * usages of its attempts and its sittings, as rows.
     *
     * @param int $userid The account.
     * @return string A fingerprint.
     */
    protected function fingerprint(int $userid): string {
        global $DB;
        $rows = ['host' => array_values($DB->get_records('adaptivequiz_attempt', ['userid' => $userid], 'id ASC'))];
        foreach (['local_catquiz_attempts', 'local_catquiz_personparams'] as $table) {
            if ($DB->get_manager()->table_exists($table)) {
                $rows[$table] = array_values($DB->get_records($table, ['userid' => $userid], 'id ASC'));
            }
        }
        $rows['usages'] = $DB->count_records_sql("SELECT COUNT(1) FROM {question_usages} qu
            JOIN {adaptivequiz_attempt} aa ON aa.uniqueid = qu.id WHERE aa.userid = ?", [$userid]);
        $rows['sittings'] = array_values($DB->get_records_sql("SELECT a.id, a.status, a.tries, a.executionid,
                a.engineattemptid FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_person} p ON p.id = a.personid
                WHERE p.moodleuserid = ? ORDER BY a.id", [$userid]));

        return json_encode($rows);
    }

    /**
     * Skip without the host's lifecycle API.
     *
     * @return void
     */
    protected function needs_lifecycle(): void {
        if (!method_exists('\\mod_adaptivequiz\\local\\attempt\\lifecycle', 'abort_initialization')) {
            $this->markTestSkipped('Needs mod_adaptivequiz with the lifecycle API (#27).');
        }
    }

    /**
     * The lab's person, failed in an activity of no run of the lab (re-audit 03.12.2026 §3.1): runs = [], never handed
     * over, nothing of the account changes. RED with engine_hygiene.php of 0.7.95: the host removed it ("aborted").
     *
     * @return void
     */
    public function test_a_failed_start_in_a_foreign_activity_is_never_handed_over(): void {
        global $DB;
        $this->resetAfterTest();
        $this->needs_lifecycle();
        $course = $this->getDataGenerator()->create_course();
        $foreign = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $start = $this->failed_start((int) $foreign->id);
        $before = $this->fingerprint($start['userid']);

        $inventory = engine_hygiene::inventory();
        $this->assertSame([], $inventory['rows'][0]['runs']);
        $result = engine_hygiene::abort_failed_starts($inventory);

        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $start['attemptid']]), 'foreign: kept');
        $this->assertSame($before, $this->fingerprint($start['userid']));
        $this->assertSame([$start['attemptid'] => engine_hygiene::SKIP_FOREIGN], $result['verdicts']);
        $this->assertFalse($result['decisions'][0]['handedover']);
        $this->run_task(new \local_catquizlab\task\pipeline_tick());
        $this->run_task(new \local_catquizlab\task\kick_pipeline());
        $this->assertSame($before, $this->fingerprint($start['userid']), 'nor by either tick');
    }

    /**
     * Chosen as a candidate, then claimed before the hand-over (the claim, a new execution): not handed over. RED with
     * engine_hygiene.php of 0.7.95: it read the ids again, handed the attempt over, and the host removed it.
     *
     * @return void
     */
    public function test_a_candidate_claimed_after_the_inventory_is_not_handed_over(): void {
        global $DB;
        $this->resetAfterTest();
        $this->needs_lifecycle();
        $start = $this->failed_start();
        $inventory = engine_hygiene::inventory();
        // Between the inventory and the hand-over a worker claims the sitting: a new execution, a lease.
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $start['sitting'],
            'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 2, 'executionid' => 77, 'leaseowner' => 'w9',
            'leaseexpires' => time() + 300, 'timemodified' => time()]);
        $before = $this->fingerprint($start['userid']);

        $result = engine_hygiene::abort_failed_starts($inventory);

        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $start['attemptid']]), 'claimed: kept');
        $this->assertSame($before, $this->fingerprint($start['userid']));
        $this->assertSame([$start['attemptid'] => engine_hygiene::SKIP_ACTIVE], $result['verdicts']);
    }

    /**
     * Chosen as a candidate, then the sitting changed while idle (requeued, a resume): not handed over either.
     *
     * @return void
     */
    public function test_a_candidate_whose_sitting_changed_is_not_handed_over(): void {
        global $DB;
        $this->resetAfterTest();
        $this->needs_lifecycle();
        $start = $this->failed_start();
        $inventory = engine_hygiene::inventory();
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $start['sitting'], 'tries' => 2,
            'timemodified' => time()]);

        $result = engine_hygiene::abort_failed_starts($inventory);

        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $start['attemptid']]));
        $this->assertSame([$start['attemptid'] => engine_hygiene::SKIP_CHANGED], $result['verdicts']);
    }

    /**
     * Chosen as a candidate, then the host row became another generation (the same id, another `timecreated`): the
     * host gets the generation the inventory read and refuses. RED with engine_hygiene.php of 0.7.95: it read the
     * generation again and the host removed the new one.
     *
     * @return void
     */
    public function test_the_generation_of_the_inventory_is_handed_over_not_read_again(): void {
        global $DB;
        $this->resetAfterTest();
        $this->needs_lifecycle();
        $start = $this->failed_start();
        $inventory = engine_hygiene::inventory();
        $DB->set_field('adaptivequiz_attempt', 'timecreated', $start['timecreated'] + 5, ['id' => $start['attemptid']]);

        $result = engine_hygiene::abort_failed_starts($inventory);

        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $start['attemptid']]), 'new generation kept');
        $this->assertSame([$start['attemptid'] => 'generation'], $result['verdicts']);
        $decision = $result['decisions'][0];
        $this->assertSame([$start['timecreated'], $start['timecreated'] + 5], [$decision['expected']['timecreated'],
            $decision['observed']['timecreated']]);
    }

    /**
     * Another process holds the claim lock: nothing is handed over now (no wait), the attempt stays; the next tick
     * decides. Two holders in one process need the file lock factory (the database's locks are re-entrant per
     * connection).
     *
     * @return void
     */
    public function test_nothing_is_handed_over_while_the_claim_lock_is_held(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        $this->needs_lifecycle();
        $start = $this->failed_start();
        $CFG->lock_factory = '\core\lock\file_lock_factory';
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', 0);
        $this->assertNotFalse($lock);
        try {
            $result = engine_hygiene::abort_failed_starts(engine_hygiene::inventory());
        } finally {
            $lock->release();
        }
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $start['attemptid']]));
        $this->assertSame([$start['attemptid'] => engine_hygiene::SKIP_BUSY], $result['verdicts']);
        $this->assertSame(
            [$start['attemptid'] => engine_hygiene::ABORTED],
            engine_hygiene::abort_failed_starts(engine_hygiene::inventory())['verdicts'],
            'the next tick'
        );
    }

    /**
     * The lab's own idle failed start goes to the host and is removed; the decision is in the sitting's history with
     * the run, the attempt, the expected and the observed generation and the verdict, once (#178 AK06).
     *
     * @return void
     */
    public function test_an_owned_idle_failed_start_is_removed_by_the_host_and_correlated(): void {
        global $DB;
        $this->resetAfterTest();
        $this->needs_lifecycle();
        $start = $this->failed_start();

        $result = engine_hygiene::abort_failed_starts(engine_hygiene::inventory());
        engine_hygiene::abort_failed_starts(engine_hygiene::inventory());

        $this->assertSame([$start['attemptid'] => engine_hygiene::ABORTED], $result['verdicts']);
        $this->assertFalse($DB->record_exists('adaptivequiz_attempt', ['id' => $start['attemptid']]));
        $rows = $DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $start['sitting'],
            'outcome' => \local_catquizlab\local\attempt_history::HYGIENE_HANDED]);
        $this->assertCount(1, $rows);
        $row = reset($rows);
        $hygiene = json_decode($row->diagnosis, true)['hygiene'];
        $this->assertSame([$start['attemptid'], 'hygiene_aborted', $start['runid'], [$start['sitting']], true,
            $start['timecreated'], $start['timecreated']], [(int) $row->engineattemptid, $row->reasoncode,
            $hygiene['runid'], $hygiene['sittings'], $hygiene['handedover'], $hygiene['expected']['timecreated'],
            $hygiene['observed']['timecreated']]);
        $this->assertStringNotContainsString('token', strtolower($row->diagnosis));
    }

    /**
     * The state CLARA left with run 120 and run 128 (#178 DoD04, read-only evidence in the issue of 27.–29.11.2026),
     * built here from what is known of it: run 120, sitting 46856 — a CAT attempt (27988) for a host attempt (29477)
     * that is gone, the usage (27579) with its first slot started, in the activity's context, and the sitting held with
     * foreign-usage; run 128, sitting 48195 — a usage (28920) of the activity that no host attempt holds, the sitting
     * held too. Nothing of it is repaired or deleted by the lab: both ticks leave every row as it is, the hygiene does
     * not hand anything over (no host attempt without a usage), and the host's own read-only inventory names both usages
     * as orphans. Which process deleted 29477 is not provable (binlog off, task log of 28.11 empty); the second loss is
     * equally unproven — the fixture stands for the state, not for its cause.
     *
     * @return void
     */
    public function test_the_state_of_run_120_and_run_128_is_left_as_it_is(): void {
        global $DB, $CFG;
        require_once($CFG->libdir . '/questionlib.php');
        $this->resetAfterTest();
        $this->needs_lifecycle();
        /** @var \local_catquizlab_generator $lab */
        $lab = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $context = \context_module::instance((int) $activity->cmid);
        $questions = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questions->create_question_category(['contextid' => $context->id]);
        $question = \question_bank::load_question((int) $questions->create_question(
            'truefalse',
            null,
            ['category' => $category->id]
        )->id);
        $state = [];
        foreach (['run120' => true, 'run128' => false] as $name => $withcat) {
            $runid = (int) $lab->create_run(['status' => registry::STATUS_RUNNING, 'testcmid' => (int) $activity->cmid])->id;
            $user = $this->getDataGenerator()->create_user();
            $person = $lab->create_person(['runid' => $runid, 'moodleuserid' => $user->id]);
            $quba = \question_engine::make_questions_usage_by_activity('mod_adaptivequiz', $context);
            $quba->set_preferred_behaviour('deferredfeedback');
            $quba->add_question($question);
            $quba->start_all_questions();
            \question_engine::save_questions_usage_by_activity($quba);
            $sitting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $runid,
                'personid' => $person->id, 'status' => attempt_scheduler::STATUS_FAILED, 'tries' => 1, 'executionid' => 5,
                'lasterror' => '[identity:foreign-usage] the usage is no attempt of this sitting', 'timecreated' => time(),
                'timemodified' => time()]);
            \local_catquizlab\local\attempt_history::record(
                $sitting,
                \local_catquizlab\local\attempt_history::HELD,
                ['reasoncode' => \local_catquizlab\local\engine_identity::FOREIGN_USAGE]
            );
            if ($withcat && $DB->get_manager()->table_exists('local_catquiz_attempts')) {
                // The CAT attempt of the host attempt that is gone (27988 → 29477).
                $DB->insert_record('local_catquiz_attempts', (object) ['userid' => $user->id, 'scaleid' => 0,
                    'contextid' => $context->id, 'courseid' => $course->id, 'attemptid' => 999999,
                    'component' => 'mod_adaptivequiz', 'instanceid' => $activity->id, 'teststrategy' => 0, 'status' => 0,
                    'total_number_of_testitems' => 0, 'number_of_testitems_used' => 0, 'starttime' => time(),
                    'endtime' => 0, 'json' => '{}', 'debug_info' => '', 'timecreated' => time(), 'timemodified' => time()]);
            }
            $state[$name] = ['usage' => (int) $quba->get_id(), 'user' => (int) $user->id, 'sitting' => $sitting];
        }
        $print = function () use ($DB, $state): string {
            $out = [];
            foreach ($state as $s) {
                $out[] = [$this->fingerprint($s['user']), $DB->get_record('question_usages', ['id' => $s['usage']]),
                    array_values($DB->get_records('question_attempts', ['questionusageid' => $s['usage']], 'id')),
                    $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $s['sitting']])];
            }
            return json_encode($out);
        };
        $before = $print();

        $this->assertSame(0, engine_hygiene::inventory()['count'], 'no host attempt without a usage: nothing to hand over');
        $this->run_task(new \local_catquizlab\task\pipeline_tick());
        $this->run_task(new \local_catquizlab\task\kick_pipeline());

        $this->assertSame($before, $print(), 'left as it is: no repair, no deletion');
        $orphans = \mod_adaptivequiz\local\attempt\lifecycle::inventory((int) $activity->id)['usage_without_attempt'];
        $this->assertSame('orphan', $orphans['class']);
        $this->assertSame([$state['run120']['usage'], $state['run128']['usage']], $orphans['ids']);
    }
}
