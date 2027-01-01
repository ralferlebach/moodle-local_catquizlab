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

use local_catquizlab\local\environment;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_orchestrator;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\run_orchestrator::class)]
/**
 * A setup in packets makes the run a setup in one go makes (#219): the same people with the same abilities, each with one
 * account, one enrolment and one sitting, and stages that are confirmed are not done again.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\run_orchestrator
 * @covers     \local_catquizlab\local\user_provisioner
 * @covers     \local_catquizlab\local\course_provisioner
 */
final class setup_packets_test extends \advanced_testcase {
    /**
     * The packets' size is the usual one again.
     *
     * @return void
     */
    protected function tearDown(): void {
        run_orchestrator::$people = null;
        parent::tearDown();
    }

    /**
     * What a run is made of, without what must differ between two runs.
     *
     * @param int $runid The run.
     * @return mixed[]
     */
    protected function made(int $runid): array {
        global $DB;

        $people = $DB->get_records('local_catquizlab_person', ['runid' => $runid], 'id', 'id, twinid, abilityglobal, profilejson,
            stratum, severity, moodleuserid');
        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        $out = [];
        foreach ($people as $person) {
            $user = $DB->get_record('user', ['id' => $person->moodleuserid], '*', MUST_EXIST);
            $out[] = [$person->twinid, (float) $person->abilityglobal, $person->profilejson, $person->stratum, $person->severity,
                str_replace('_r' . $runid . '_', '_r_', $user->username), (int) $user->suspended,
                $DB->count_records_sql('SELECT COUNT(1) FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid
                    WHERE e.courseid = ? AND ue.userid = ?', [$run->courseid, $user->id]),
                $DB->count_records('local_catquizlab_attempt', ['runid' => $runid, 'personid' => $person->id]),
                $DB->count_records('role_assignments', ['userid' => $user->id])];
        }

        return $out;
    }

    /**
     * Two runs of the same definition, one set up in one go and one by its tasks, packet by packet.
     *
     * @return void
     */
    public function test_packets_make_the_same_run(): void {
        global $DB;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        if (!environment::engine_available() || !environment::adaptivequiz_available()) {
            $this->markTestSkipped('Needs local_catquiz and mod_adaptivequiz: the runs are set up as on a real site.');
        }
        $course = $this->getDataGenerator()->create_course();
        set_config(\local_catquizlab\local\experiment_container::SETTING_COURSE, $course->id, 'local_catquizlab');
        $definition = experiment_definition::example_baseline();
        $definition['persons']['count'] = 10;
        $definition['pool']['scales'] = ['categories' => 2, 'subcategories' => 2, 'itemspersubscale' => 6];
        $definition['budgets'] = ['global' => ['minitems' => 4, 'maxitems' => 20],
            'subscale' => ['minitems' => 1, 'maxitems' => 5], 'se' => ['min' => 0.35, 'max' => 1.0]];
        $made = [];
        foreach (['whole', 'packets'] as $how) {
            $definition['name'] = 'Setup ' . $how;
            $runid = experiment_service::create_sweep((int) experiment_service::save($definition)['id'])['runs'][0];
            if ($how === 'whole') {
                $this->assertTrue(run_orchestrator::setup($runid)['ok']);
                $made[$how] = $this->made($runid);
                continue;
            }
            run_orchestrator::$people = 4;
            $this->assertTrue(run_lifecycle::start($runid)['started']);
            $class = '\\local_catquizlab\\task\\orchestrate_run';
            $seen = [];
            for ($packet = 1; $packet < 10 && $DB->record_exists('task_adhoc', ['classname' => $class]); $packet++) {
                ob_start();
                $this->runAdhocTasks($class);
                ob_end_clean();
                $seen[] = $DB->count_records_select('local_catquizlab_person', 'runid = ? AND moodleuserid > 0', [$runid]);
                if ($packet === 1) {
                    // Its process died between an account and its enrolment: the next packet finds who is not enrolled.
                    $userid = $DB->get_field_select('local_catquizlab_person', 'MIN(moodleuserid)', 'runid = ?', [$runid]);
                    $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual']);
                    enrol_get_plugin('manual')->unenrol_user($instance, $userid);
                    $this->assertFalse(run_lifecycle::is_runnable($runid), 'not before all of it is there');
                    $this->assertSame(0, $DB->count_records('local_catquizlab_attempt', ['runid' => $runid]));
                }
            }
            $this->assertSame([4, 8, 10], array_slice($seen, 0, 3), 'a packet per task');
            $this->assertSame(registry::STATUS_READY, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]));
            $made[$how] = $this->made($runid);
            // Built once: a stage confirmed in the first packet has one step in the log.
            foreach (['materialise', 'container', 'test', 'attempts'] as $stage) {
                $this->assertSame(1, $DB->count_records('local_catquizlab_runlog', ['runid' => $runid, 'stage' => $stage,
                    'event' => local\run_log::STAGE_COMPLETED]), $stage);
            }
        }
        $this->assertCount(10, $made['whole']);
        $this->assertSame($made['whole'], $made['packets']);
        foreach ($made['packets'] as $person) {
            $this->assertSame([1, 1, 1, 1], array_slice($person, 6), 'suspended, one enrolment, one sitting, one role');
        }
    }
}
