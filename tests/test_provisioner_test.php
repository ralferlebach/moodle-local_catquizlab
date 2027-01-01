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

/**
 * Tests for the test provisioner.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab;

use local_catquizlab\local\environment;
use local_catquizlab\local\strategy_catalog;
use local_catquizlab\local\test_provisioner;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\test_provisioner::class)]
/**
 * Test provisioner tests.
 *
 * @covers \local_catquizlab\local\test_provisioner
 */
final class test_provisioner_test extends \advanced_testcase {
    /**
     * The components as installed again after a test that simulated their absence.
     *
     * @return void
     */
    protected function tearDown(): void {
        \local_catquizlab\local\environment::reset();
        parent::tearDown();
    }

    /**
     * The built settings carry the catquiz fields the engine needs, in the right shape.
     *
     * @return void
     */
    public function test_build_quizsettings(): void {
        $settings = test_provisioner::build_quizsettings('Demo', 1, [2, 3, 88], [
            'minquestions' => 8,
            'maxquestions' => 20,
            'se_min'       => 0.30,
            'teststrategy' => 4,
        ]);

        $this->assertSame('catquiz', $settings['catmodel']);
        $this->assertSame('1', $settings['catquiz_catscales']);
        $this->assertSame('4', $settings['catquiz_selectteststrategy']);
        $this->assertSame(8, $settings['maxquestionsgroup']['catquiz_minquestions']);
        $this->assertSame(20, $settings['maxquestionsgroup']['catquiz_maxquestions']);
        $this->assertEqualsWithDelta(0.30, $settings['catquiz_standarderrorgroup']['catquiz_standarderror_min'], 1e-9);

        // The root scale and each subscale are activated.
        $this->assertSame('1', $settings['catquiz_subscalecheckbox_1']);
        $this->assertSame('1', $settings['catquiz_subscalecheckbox_2']);
        $this->assertSame('1', $settings['catquiz_subscalecheckbox_88']);
        $this->assertArrayNotHasKey('catquiz_subscalecheckbox_99', $settings);
    }

    /**
     * Defaults fill in when options are omitted.
     *
     * @return void
     */
    public function test_build_quizsettings_defaults(): void {
        $settings = test_provisioner::build_quizsettings('Demo', 5, []);
        $this->assertSame(10, $settings['maxquestionsgroup']['catquiz_minquestions']);
        $this->assertSame(15, $settings['maxquestionsgroup']['catquiz_maxquestions']);
        // No silent default 4 any more: an unspecified strategy resolves
        // through the catalogue rather than landing on weakest-subscale by
        // accident (issue #1).
        $this->assertSame(
            (string) strategy_catalog::engine_id('fastest'),
            $settings['catquiz_selectteststrategy']
        );
    }

    /**
     * Creation is a no-op without the engine and host activity.
     *
     * @return void
     */
    public function test_create_requires_engine(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        // Where the engine is installed, as in CI, the guard runs against a simulated absence instead of being skipped (#140).
        \local_catquizlab\local\environment::simulate_absent(['local_catquiz', 'mod_adaptivequiz']);

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();

        $this->assertNull(test_provisioner::create($run->id, 1, [2, 3]));
        $this->assertNull($DB->get_field('local_catquizlab_run', 'testcmid', ['id' => $run->id]));
    }

    /**
     * The PF(t) time-penalty defaults on and can be switched off.
     *
     * @return void
     */
    public function test_timepenalty_toggle(): void {
        $on = test_provisioner::build_quizsettings('T', 1, [2, 3]);
        $this->assertSame('1', $on['catquiz_lasttimeplayedpenalty']);

        $off = test_provisioner::build_quizsettings('T', 1, [2, 3], ['timepenalty' => false]);
        $this->assertSame('0', $off['catquiz_lasttimeplayedpenalty']);
    }

    /**
     * An activity of the course, ready to be added once more.
     *
     * @param int $people How many people have a grade on it.
     * @return array{0: \stdClass, 1: \stdClass} The module info and the course.
     */
    protected function another_activity(int $people): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'grade' => 100]);
        grade_regrade_final_grades($course->id);
        $itemid = $DB->get_field('grade_items', 'id', ['itemmodule' => 'quiz', 'iteminstance' => $quiz->id]);
        $grades = [];
        for ($i = 1; $i <= $people; $i++) {
            $grades[] = (object) ['itemid' => $itemid, 'userid' => 900000 + $i, 'rawgrade' => 50, 'finalgrade' => 50];
        }
        $DB->insert_records('grade_grades', $grades);
        [$course, $cm] = get_course_and_cm_from_cmid($quiz->cmid);
        [, , , $info] = get_moduleinfo_data($cm->get_course_module_record(true), $course);
        unset($info->id, $info->instance, $info->coursemodule, $info->update);
        $info->section = 0;
        $info->quizpassword = '';

        return [$info, $course];
    }

    /**
     * With many graded people in the course, adding an activity does not work out their grades again: that took minutes
     * inside one transaction, in which every other page of the course failed (CLARA, 29.12.2026).
     *
     * @return void
     */
    public function test_an_activity_is_added_without_working_out_every_grade_again(): void {
        [$info, $course] = $this->another_activity(101);

        $made = test_provisioner::add_activity($info, $course);

        $this->assertArrayHasKey((int) $made->coursemodule, get_fast_modinfo($course->id)->get_cms());
        $this->assertSame(
            1,
            (int) \grade_item::fetch_course_item($course->id)->needsupdate,
            'left to whoever opens the gradebook'
        );
    }

    /**
     * A course structure of a change that was rolled back does not stay in the cache all processes share.
     *
     * @return void
     */
    public function test_a_failed_addition_leaves_nothing_of_itself_in_the_course(): void {
        global $DB;

        [$info, $course] = $this->another_activity(1);
        // As it is left behind: a revision ahead of the course's, with an activity that never came to be.
        $known = get_fast_modinfo($course->id);
        $ghost = clone $known->get_cms()[array_key_first($known->get_cms())]->get_course_module_record(true);
        $cache = \cache::make('core', 'coursemodinfo');
        $revision = (int) $DB->get_field('course', 'cacherev', ['id' => $course->id]);
        $structure = $cache->get_versioned($course->id, $revision);
        $ghost->cm = $ghost->id = 987654;
        $ghost->mod = $ghost->modname;
        $structure->modinfo[$ghost->cm] = $ghost;
        $structure->cacherev = $revision + 20;
        $cache->acquire_lock($course->id);
        $cache->set_versioned($course->id, $revision + 20, $structure);
        $cache->release_lock($course->id);
        get_fast_modinfo($course->id, 0, true);
        $this->assertArrayHasKey(987654, get_fast_modinfo($course->id)->get_cms(), 'taken for the course as it is');
        $info->modulename = 'nosuchmodule';

        try {
            test_provisioner::add_activity($info, $course);
            $said = 'added';
        } catch (\moodle_exception $e) {
            $said = $e->errorcode;
        }
        $this->assertSame('modulemissingcode', $said, 'the cause itself, not a second error');

        $this->assertArrayNotHasKey(987654, get_fast_modinfo($course->id)->get_cms());
    }
}
