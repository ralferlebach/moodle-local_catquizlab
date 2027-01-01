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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_catquizlab;

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\circuit_breaker;
use local_catquizlab\local\global_control;
use local_catquizlab\local\registry;
use local_catquizlab\local\repair_plan;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\worker_registry;
use local_catquizlab\output\diagnosis_page;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\repair_plan::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\output\diagnosis_page::class)]
/**
 * What a repair would do, said before it is done, and nothing else (Entwurf 01 of 30.12.2026).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\repair_plan
 * @covers     \local_catquizlab\output\diagnosis_page
 */
final class repair_plan_test extends \advanced_testcase {
    /** @var int The experiment. */
    protected int $experimentid = 0;

    /** @var int Its run. */
    protected int $runid = 0;

    /** @var array<int, int> Its sittings by status. */
    protected array $sittings = [];

    /**
     * A run held by the breaker, with a sitting in every state.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $this->experimentid = (int) $generator->create_experiment()->id;
        $this->runid = (int) $generator->create_run(['experimentid' => $this->experimentid,
            'status' => registry::STATUS_RUNNING])->id;
        foreach (
            [attempt_scheduler::STATUS_QUEUED, attempt_scheduler::STATUS_RUNNING, attempt_scheduler::STATUS_COLLECTED,
                attempt_scheduler::STATUS_FAILED] as $status
        ) {
            $running = $status === attempt_scheduler::STATUS_RUNNING;
            $this->sittings[$status] = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $this->runid,
                'personid' => $generator->create_person(['runid' => $this->runid])->id, 'status' => $status, 'tries' => 1,
                'nextruntime' => 0, 'leaseowner' => $running ? 'gone' : null, 'leaseexpires' => $running ? time() - 5 : 0,
                'executionid' => $running ? 7 : 0, 'lasterror' => $status === attempt_scheduler::STATUS_FAILED
                    ? 'browser_not_started' : null, 'timecreated' => time() - 100, 'timemodified' => time() - 100]);
        }
        $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => 'gone', 'slot' => 1,
            'status' => worker_registry::STATUS_RUNNING, 'heartbeat' => time() - 10000, 'pid' => 0, 'hostname' => 'elsewhere',
            'timecreated' => time() - 20000, 'timestarted' => time() - 20000, 'timemodified' => time() - 10000]);
    }

    /**
     * The breaker holds the run.
     *
     * @return void
     */
    protected function hold_run(): void {
        run_lifecycle::set_paused($this->runid, true, circuit_breaker::PAUSE_REASON . ':browser_not_started');
    }

    /**
     * Every place, with the object it is of.
     *
     * @return array<string, int>
     */
    protected function places(): array {
        return [repair_plan::SITE => 0, repair_plan::EXPERIMENT => $this->experimentid, repair_plan::RUN => $this->runid,
            repair_plan::SITTING => $this->sittings[attempt_scheduler::STATUS_FAILED]];
    }

    /**
     * Opening the page of any place writes nothing, not once.
     *
     * @return void
     */
    public function test_reading_writes_nothing(): void {
        global $DB;

        $tables = ['run', 'attempt', 'worker', 'execqueue', 'attemptlog', 'runlog', 'globalop', 'coursegate', 'snapshot'];
        $all = fn(): array => array_map(
            static fn(string $t): array => $DB->get_records('local_catquizlab_' . $t, null, 'id'),
            $tables
        );
        // Once before, so that what Moodle caches in its tables is there.
        foreach ($this->places() as $place => $id) {
            repair_plan::of($place, $id);
        }
        $before = $all();
        $writes = $DB->perf_get_writes();
        foreach ($this->places() as $place => $id) {
            $this->assertNotEmpty(repair_plan::of($place, $id), $place);
        }
        $this->assertSame($writes, $DB->perf_get_writes(), 'a preview wrote to the database');
        $this->assertEquals($before, $all());
    }

    /**
     * What a preview says is what there is: the number, the cause, what is left out.
     *
     * @return void
     */
    public function test_it_says_what_is_reached_and_what_is_left(): void {
        $failed = repair_plan::finding('requeuefailed', $this->runid);
        $this->assertSame(1, $failed['affected']);
        $this->assertSame(['#' . $this->sittings[attempt_scheduler::STATUS_FAILED]], $failed['objects']);
        $this->assertNotSame('', $failed['cause']);
        $this->assertSame(1, $failed['left'][0]['n'], 'the collected one is named as staying');

        // The failed one. That whose lease has run out is named, not taken: nobody has seen its worker end (#221).
        $incomplete = repair_plan::finding('requeueincomplete', $this->runid);
        $this->assertSame([1, 1], [$incomplete['affected'], $incomplete['left'][0]['n']]);
        $this->assertSame(1, repair_plan::finding('releaseorphans', 0)['affected']);
        $this->assertSame(['gone'], repair_plan::finding('reap', 0)['objects']);

        $this->assertSame(0, repair_plan::finding('resetcircuit', $this->runid)['affected'], 'nothing holds the run');
        $this->hold_run();
        $this->assertSame(1, repair_plan::finding('resetcircuit', $this->runid)['affected']);
        $this->assertSame(1, repair_plan::finding('resetallheld', 0)['affected']);
    }

    /**
     * A sitting can be stopped while it waits or is played, put back when it failed, and neither when it is collected.
     *
     * @return void
     */
    public function test_a_sitting_offers_what_its_state_allows(): void {
        $can = [];
        foreach ($this->sittings as $status => $id) {
            $can[$status] = [repair_plan::finding('stopattempt', $id)['affected'],
                repair_plan::finding('requeueattempt', $id)['affected']];
        }
        $this->assertSame([
            attempt_scheduler::STATUS_QUEUED => [1, 0], attempt_scheduler::STATUS_RUNNING => [1, 0],
            attempt_scheduler::STATUS_COLLECTED => [0, 0], attempt_scheduler::STATUS_FAILED => [0, 1],
        ], $can);
    }

    /**
     * A confirmation counts for what was shown, not for what has become of it since, nor for another object.
     *
     * @return void
     */
    public function test_a_confirmation_is_of_what_was_shown(): void {
        global $DB;

        $shown = repair_plan::finding('requeuefailed', $this->runid)['shown'];
        $this->assertTrue(repair_plan::is_shown('requeuefailed', $this->runid, $shown));
        $this->assertFalse(repair_plan::is_shown('requeuefailed', $this->runid, ''));
        $this->assertFalse(repair_plan::is_shown('requeueincomplete', $this->runid, $shown), 'another action');
        $this->assertFalse(repair_plan::is_shown('requeuefailed', $this->runid + 1, $shown), 'another run');

        // One more failed meanwhile: what is confirmed is not what would be done.
        $DB->set_field(
            'local_catquizlab_attempt',
            'status',
            attempt_scheduler::STATUS_FAILED,
            ['id' => $this->sittings[attempt_scheduler::STATUS_RUNNING]]
        );
        $this->assertFalse(repair_plan::is_shown('requeuefailed', $this->runid, $shown));

        // The same sitting, handed out again since: the stop shown was of the earlier execution.
        $id = $this->sittings[attempt_scheduler::STATUS_RUNNING];
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_RUNNING, ['id' => $id]);
        $stop = repair_plan::finding('stopattempt', $id)['shown'];
        $DB->set_field('local_catquizlab_attempt', 'executionid', 8, ['id' => $id]);
        $this->assertFalse(repair_plan::is_shown('stopattempt', $id, $stop));
    }

    /**
     * While all execution is held the repairs that would start work say so; a single stop stays possible.
     *
     * @return void
     */
    public function test_a_global_hold_is_named(): void {
        $this->hold_run();
        $this->assertSame('', repair_plan::finding('resetallheld', 0)['refused']);
        global_control::pause(2, 'maintenance');
        $this->assertNotSame('', repair_plan::finding('resetallheld', 0)['refused']);
        $this->assertSame('', repair_plan::finding('stopattempt', $this->sittings[attempt_scheduler::STATUS_QUEUED])['refused']);
    }

    /**
     * Every action has its words in both languages.
     *
     * @return void
     */
    public function test_every_action_has_its_words(): void {
        foreach (['en', 'de'] as $lang) {
            $string = [];
            include(__DIR__ . "/../lang/{$lang}/local_catquizlab.php");
            foreach ([...array_keys(repair_plan::GATED), ...array_keys(repair_plan::OWN_PREVIEW), 'remeasure'] as $action) {
                foreach (['action', 'effect', 'kept'] as $kind) {
                    $this->assertNotSame('', $string["repair:{$kind}_{$action}"] ?? '', "{$lang} repair:{$kind}_{$action}");
                }
            }
            foreach (['runs', 'sittings', 'workers', 'checks', 'generations'] as $unit) {
                $this->assertArrayHasKey("repair:n_{$unit}", $string, $lang);
            }
        }
    }

    /**
     * The page: the narrowest object named, a button only where something can be done and may be, the places above.
     *
     * @return void
     */
    public function test_the_page_of_an_object(): void {
        $sitting = new diagnosis_page(0, 0, $this->sittings[attempt_scheduler::STATUS_FAILED]);
        $this->assertSame(
            [repair_plan::SITTING, $this->runid, $this->experimentid],
            [$sitting->place, $sitting->runid, $sitting->experimentid]
        );
        $this->assertCount(3, $sitting->context()['levels']);

        $page = new diagnosis_page(0, $this->runid);
        $findings = array_column($page->context('requeueincomplete')['findings'], null, 'action');
        $this->assertSame('requeueincomplete', array_key_first($findings), 'what somebody came for stands first');
        $this->assertTrue($findings['requeuefailed']['can']);
        $this->assertStringContainsString('shown', json_encode($findings['requeuefailed']['params']));
        $this->assertStringContainsString('data-finding="requeuefailed"', $page->render());

        // Asked for although there is nothing to do: said, without a button.
        $none = array_column($page->context('resetcircuit')['findings'], null, 'action')['resetcircuit'];
        $this->assertTrue($none['none']);
        $this->assertFalse($none['can']);

        // Somebody who may only look sees the same, and no button.
        $role = $this->getDataGenerator()->create_role();
        assign_capability('local/catquizlab:view', CAP_ALLOW, $role, \context_system::instance());
        $looker = $this->getDataGenerator()->create_user();
        role_assign($role, $looker->id, \context_system::instance());
        $this->setUser($looker);
        $seen = $page->context();
        $this->assertFalse($seen['may']);
        $this->assertSame([], array_filter(array_column($seen['findings'], 'can')));
        $this->assertStringNotContainsString('<button', $page->render());
    }

    /**
     * An action that needs a plan does not go through without one: it ends on the page.
     *
     * @return void
     */
    public function test_an_action_without_its_plan_ends_on_the_page(): void {
        diagnosis_page::require_shown('start', $this->runid);
        try {
            diagnosis_page::require_shown('requeuefailed', $this->runid);
            $this->fail('went through');
        } catch (\moodle_exception $e) {
            $this->assertSame('redirecterrordetected', $e->errorcode);
        }
        $this->assertSame(
            '/local/catquizlab/diagnosis.php?runid=' . $this->runid . '&about=requeuefailed',
            diagnosis_page::url(repair_plan::RUN, $this->runid, 'requeuefailed')->out_as_local_url(false)
        );
    }

    /**
     * Somebody who may only look and sends the form of somebody else is told so, for every action that needs a plan.
     *
     * @return void
     */
    public function test_a_confirmation_without_the_right_is_refused_as_such(): void {
        $role = $this->getDataGenerator()->create_role();
        assign_capability('local/catquizlab:view', CAP_ALLOW, $role, \context_system::instance());
        $looker = $this->getDataGenerator()->create_user();
        role_assign($role, $looker->id, \context_system::instance());
        $ids = [repair_plan::SITE => 0, repair_plan::RUN => $this->runid,
            repair_plan::SITTING => $this->sittings[attempt_scheduler::STATUS_FAILED]];
        foreach (repair_plan::GATED as $action => [$place]) {
            $this->setAdminUser();
            $shown = repair_plan::finding($action, $ids[$place])['shown'];
            $this->setUser($looker);
            $_POST = ['confirm' => 1, 'shown' => $shown];
            try {
                diagnosis_page::require_shown($action, $ids[$place]);
                $this->fail("{$action} went through");
            } catch (\required_capability_exception $e) {
                $this->assertSame('nopermissions', $e->errorcode, $action);
            }
        }
    }
}
