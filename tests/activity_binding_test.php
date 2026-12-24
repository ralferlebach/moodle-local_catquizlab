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
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\execution_queue;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_log;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\job_claim::class)]
/**
 * The activity a sitting is played in, bound before the sitting is handed out (#187, incident 09.12.2026): a run whose
 * course module is missing, not an adaptive quiz, without its instance, being deleted or in another course hands out
 * nothing — it is paused with that cause, its sittings stay queued and unchanged. That a sitting handed out carries the
 * course module it was bound to in its history is asserted where a bound sitting is claimed (engine_identity_test).
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\external\job_claim
 */
final class activity_binding_test extends \advanced_testcase {
    /**
     * A fresh database, as the administrator.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('worker_concurrency', 10, 'local_catquizlab');
        job_claim::$strictactivity = true;
    }

    /**
     * The hook off.
     *
     * @return void
     */
    protected function tearDown(): void {
        job_claim::$strictactivity = false;
        parent::tearDown();
    }

    /**
     * One run holding the line with a queued sitting, bound to the course module given.
     *
     * @param int $cmid The run's course module.
     * @param int $courseid The run's course.
     * @return array{run: int, sitting: int}
     */
    protected function line(int $cmid, int $courseid): array {
        global $DB;

        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $e = (int) $generator->create_experiment()->id;
        $run = (int) $generator->create_run(['experimentid' => $e, 'status' => registry::STATUS_READY, 'testcmid' => $cmid,
            'courseid' => $courseid])->id;
        $person = $generator->create_person(['runid' => $run]);
        $sitting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run, 'personid' => $person->id,
            'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0, 'nextruntime' => 0, 'timecreated' => time() - 10,
            'timemodified' => time()]);
        $DB->insert_record('local_catquizlab_execqueue', (object) ['experimentid' => $e, 'state' => execution_queue::RUNNING,
            'position' => 1, 'userid' => 2, 'timecreated' => time(), 'timestarted' => time()]);

        return ['run' => $run, 'sitting' => $sitting];
    }

    /**
     * Claim as a registered worker.
     *
     * @return array<mixed>
     */
    protected function claim(): array {
        if (!worker_registry::exists('w1')) {
            worker_registry::acquire_slot(1, 'w1');
            worker_registry::heartbeat('w1');
        }

        return job_claim::execute('w1', job_claim::WORKER_CONTRACT, worker_registry::generation_of('w1'));
    }

    /**
     * Every kind of broken binding is named; a real adaptive quiz in the run's course is bound.
     *
     * @return void
     */
    public function test_the_binding_is_checked_against_the_course_module(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = static function (int $cmid, int $courseid) use ($generator): int {
            return (int) $generator->create_run(['testcmid' => $cmid, 'courseid' => $courseid])->id;
        };

        $context = \context_module::instance((int) $quiz->cmid);
        $this->assertSame(
            ['ok' => true, 'why' => '', 'cmid' => (int) $quiz->cmid, 'courseid' => (int) $course->id,
                'instance' => (int) $quiz->id, 'contextid' => (int) $context->id],
            job_claim::activity_binding($run((int) $quiz->cmid, (int) $course->id))
        );
        // No course is no identity (re-audit 11.12.2026): courseid 0 does not mean "any course".
        $this->assertSame('no-course', job_claim::activity_binding($run((int) $quiz->cmid, 0))['why']);
        $this->assertSame('no-run', job_claim::activity_binding(987654321)['why']);
        // The instance recorded with the run is the one bound: another instance behind the same course module (an
        // activity replaced under it) or none recorded is no binding.
        $replaced = (int) $generator->create_run(['testcmid' => (int) $quiz->cmid, 'courseid' => (int) $course->id,
            'testinstance' => (int) $quiz->id + 1000])->id;
        $this->assertSame('other-instance', job_claim::activity_binding($replaced)['why']);
        $unrecorded = (int) $generator->create_run(['testcmid' => (int) $quiz->cmid, 'courseid' => (int) $course->id,
            'testinstance' => null])->id;
        $this->assertSame('no-instance-recorded', job_claim::activity_binding($unrecorded)['why']);
        // A module context not made yet is made when asked for, as Moodle does: bound, with its new context.
        $DB->delete_records('context', ['id' => $context->id]);
        \context_helper::reset_caches();
        $healed = job_claim::activity_binding($run((int) $quiz->cmid, (int) $course->id));
        $this->assertTrue($healed['ok']);
        $this->assertSame((int) \context_module::instance((int) $quiz->cmid)->id, $healed['contextid']);
        $DB->delete_records('course', ['id' => $other->id]);
        $this->assertSame('no-course-module', job_claim::activity_binding($run(999998, (int) $course->id))['why']);
        $this->assertSame('no-activity', job_claim::activity_binding($run(0, (int) $course->id))['why']);
        $this->assertSame('no-course-module', job_claim::activity_binding($run(999999, (int) $course->id))['why']);
        $this->assertSame(
            'no-course-module',
            job_claim::activity_binding($run((int) $page->cmid, (int) $course->id))['why'],
            'a course module of another kind is none for a sitting'
        );
        $this->assertSame('other-course', job_claim::activity_binding($run((int) $quiz->cmid, (int) $other->id))['why']);
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $quiz->cmid]);
        $this->assertSame('being-deleted', job_claim::activity_binding($run((int) $quiz->cmid, (int) $course->id))['why']);
        $DB->set_field('course_modules', 'deletioninprogress', 0, ['id' => $quiz->cmid]);
        $DB->delete_records('adaptivequiz', ['id' => $quiz->id]);
        $this->assertSame('no-instance', job_claim::activity_binding($run((int) $quiz->cmid, (int) $course->id))['why']);
    }

    /**
     * A run without its activity hands out nothing: paused with the cause, the sitting queued and unchanged, said once.
     *
     * @return void
     */
    public function test_an_unbound_run_hands_out_nothing_and_is_paused(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $line = $this->line(999999, (int) $course->id);
        $before = $DB->get_record('local_catquizlab_attempt', ['id' => $line['sitting']]);

        // Found while the sitting is chosen, before the population guards (which could not read a missing activity's
        // context and would hold the run for a reason not its own): nothing handed out.
        $claim = $this->claim();
        $this->assertFalse($claim['hasjob']);
        $after = $DB->get_record('local_catquizlab_attempt', ['id' => $line['sitting']]);
        $this->assertEquals($before, $after, 'the sitting is left exactly as it was');
        $this->assertTrue(run_lifecycle::is_paused($line['run']));
        $this->assertStringContainsString('activity_unbound', run_lifecycle::pause_reason($line['run']));
        $logged = $DB->get_records('local_catquizlab_runlog', ['runid' => $line['run'], 'event' => run_log::WORKER_REFUSED]);
        $this->assertCount(1, $logged);
        $this->assertStringContainsString('no-course-module', reset($logged)->detail);

        // Paused: the next claim does not even look at it, and says nothing more.
        $this->assertFalse($this->claim()['hasjob']);
        $this->assertCount(1, $DB->get_records('local_catquizlab_runlog', ['runid' => $line['run'],
            'event' => run_log::WORKER_REFUSED]));
        $this->assertSame(0, $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $line['sitting']]));
    }

    /**
     * The binding handed out is the one validated (re-audit 11.12.2026, #187): the claim's answer and the execution's
     * STARTED row name the same course module, course, instance and context; a binding changed after the commit (a reset,
     * a new setup) does not change what this execution was given.
     *
     * @return void
     */
    public function test_the_binding_handed_out_is_the_validated_one(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $line = $this->line((int) $quiz->cmid, (int) $course->id);
        // The stand-in test's scale context, which the population guard reads (#174 AK04).
        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_root_scale($line['run']);
        $claim = $this->claim();
        $this->assertTrue($claim['hasjob'], json_encode($claim));
        $this->assertSame((int) $quiz->cmid, (int) $claim['quizcmid']);
        $started = $DB->get_record('local_catquizlab_attemptlog', ['id' => (int) $claim['executionid']]);
        $binding = json_decode((string) $started->diagnosis, true)['binding'] ?? null;
        $this->assertSame(['cmid' => (int) $quiz->cmid, 'courseid' => (int) $course->id, 'instance' => (int) $quiz->id,
            'contextid' => (int) \context_module::instance((int) $quiz->cmid)->id], $binding);
        $this->assertSame($line['sitting'], (int) $claim['attemptid']);

        // Reset after the commit: the execution keeps the binding it was given; a new claim of the run finds none.
        $DB->set_field('local_catquizlab_run', 'testcmid', 0, ['id' => $line['run']]);
        $this->assertSame($binding['cmid'], json_decode((string) $DB->get_field(
            'local_catquizlab_attemptlog',
            'diagnosis',
            ['id' => (int) $claim['executionid']]
        ), true)['binding']['cmid']);
        $this->assertSame('no-activity', job_claim::activity_binding($line['run'])['why']);
    }
}
