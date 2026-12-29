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

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\recovery_advisor;
use local_catquizlab\local\registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\recovery_advisor::class)]
/**
 * What the progress page advises when something stands in the way (#205): the first obstacle, one action for it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\recovery_advisor
 */
final class recovery_advisor_test extends \advanced_testcase {
    /** @var \local_catquizlab_generator The plugin's generator. */
    private $lab;

    /**
     * An operator's session.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->lab = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
    }

    /**
     * A run with one sitting.
     *
     * @param int $experimentid The experiment.
     * @param int $status The sitting's status.
     * @param mixed[] $run Fields of the run.
     * @param mixed[] $sitting Fields of the sitting.
     * @return int The run.
     */
    private function run_with(int $experimentid, int $status, array $run = [], array $sitting = []): int {
        global $DB;
        if (!isset($run['testcmid'])) {
            $course = $this->getDataGenerator()->create_course();
            $run['testcmid'] = $this->getDataGenerator()->create_module('page', ['course' => $course->id])->cmid;
        }
        $id = (int) $this->lab->create_run($run + ['experimentid' => $experimentid,
            'status' => registry::STATUS_RUNNING])->id;
        $person = $this->lab->create_person(['runid' => $id, 'moodleuserid' => $this->getDataGenerator()->create_user()->id]);
        $DB->insert_record('local_catquizlab_attempt', (object) ($sitting + ['runid' => $id, 'personid' => $person->id,
            'status' => $status, 'timecreated' => time(), 'timemodified' => time()]));

        return $id;
    }

    /**
     * Nothing in the way: no advice, with and without an experiment in view.
     */
    public function test_nothing_to_say(): void {
        $this->assertNull(recovery_advisor::advise());
        $this->assertNull(recovery_advisor::advise((int) $this->lab->create_experiment()->id));
    }

    /**
     * One failed run: where to read why. Several: one action for all, whatever is in view.
     */
    public function test_held_runs_come_first(): void {
        $experiment = (int) $this->lab->create_experiment()->id;
        $failed = $this->run_with(
            $experiment,
            attempt_scheduler::STATUS_RUNNING,
            ['status' => registry::STATUS_FAILED],
            ['leaseexpires' => time() - 60]
        );

        $advice = recovery_advisor::advise($experiment);
        $this->assertSame(get_string('recovery:problemheld', 'local_catquizlab', $failed), $advice['problem']);
        $this->assertNull($advice['command'], 'a page to read, nothing to press');
        $this->assertStringContainsString('/logs.php?runid=' . $failed, $advice['url']);

        // Another experiment's failed run is not this one's obstacle; the expired lease behind it is everybody's.
        $other = (int) $this->lab->create_experiment()->id;
        $this->assertSame('releaseorphans', recovery_advisor::advise($other)['command']);

        $this->run_with($other, attempt_scheduler::STATUS_COLLECTED, ['status' => registry::STATUS_FAILED]);
        $advice = recovery_advisor::advise();
        $this->assertSame('resetallheld', $advice['command']);
        $this->assertStringContainsString('2', $advice['problem']);
        $this->assertSame(sesskey(), $advice['sesskey']);
    }

    /**
     * Sittings waiting and nobody to play them: without cron the cause is cron, with it a worker is missing.
     */
    public function test_waiting_without_a_worker(): void {
        $experiment = (int) $this->lab->create_experiment()->id;
        $this->run_with($experiment, attempt_scheduler::STATUS_QUEUED);

        set_config('lastcronstart', time() - DAYSECS, 'tool_task');
        set_config('lastcroninterval', DAYSECS, 'tool_task');
        $advice = recovery_advisor::advise($experiment);
        $this->assertNull($advice['command']);
        $this->assertStringContainsString('section=systempaths', $advice['url']);

        set_config('lastcronstart', time() - 20, 'tool_task');
        set_config('lastcroninterval', 60, 'tool_task');
        $this->assertSame('startworkers', recovery_advisor::advise($experiment)['command']);

        $this->lab->create_worker('w-live');
        $this->assertNull(recovery_advisor::advise($experiment), 'somebody plays them');
    }

    /**
     * Failed sittings are not "nothing left": the way leads to the run that has them, unless it was cancelled.
     */
    public function test_failed_sittings_are_named(): void {
        global $DB;
        $experiment = (int) $this->lab->create_experiment()->id;
        $first = $this->run_with($experiment, attempt_scheduler::STATUS_FAILED);
        $this->run_with($experiment, attempt_scheduler::STATUS_FAILED);

        $advice = recovery_advisor::advise($experiment);
        $this->assertSame(
            get_string('recovery:problemincomplete', 'local_catquizlab', (object) ['sittings' => 2, 'runs' => 2]),
            $advice['problem']
        );
        $this->assertStringContainsString('/runs.php?runid=' . $first, $advice['url']);
        $this->assertNull(recovery_advisor::advise(), 'said on the experiment, not on every page');

        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_CANCELLED, ['experimentid' => $experiment]);
        $this->assertNull(recovery_advisor::advise($experiment));
    }

    /**
     * Workers that stopped reporting while holding nothing: tidied away, once nothing else is wrong.
     */
    public function test_crashed_workers_last(): void {
        global $DB;
        $worker = $this->lab->create_worker('w-gone');
        $DB->set_field('local_catquizlab_worker', 'heartbeat', time() - DAYSECS, ['id' => $worker->id]);
        $this->assertSame('reap', recovery_advisor::advise()['command']);
    }
}
