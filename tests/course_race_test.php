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

require_once(__DIR__ . '/fixtures/cross_process.php');
require_once(__DIR__ . '/fixtures/incomplete_world.php');
require_once(__DIR__ . '/fixtures/mass_packets.php');
require_once(__DIR__ . '/fixtures/other_processes.php');

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\course_gate;
use local_catquizlab\local\global_control;
use local_catquizlab\local\incomplete_recovery;
use local_catquizlab\local\registry;
use local_catquizlab\local\repair_plan;
use local_catquizlab\local\run_lifecycle;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\course_gate::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\incomplete_recovery::class)]
/**
 * What else happens while a course is changed (#217, #221): a stop and a continue, late reports, leases, a confirmed recovery.
 *
 * Two runs are played in the course and one in another. Every player, the change and everything that happens meanwhile is a
 * process of its own on the database the suite runs on. The change is held at a given moment until all of it has happened.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2027 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\course_gate
 * @covers     \local_catquizlab\local\incomplete_recovery
 */
final class course_race_test extends \advanced_testcase {
    use incomplete_world;
    use mass_packets;
    use other_processes;

    /** @var int[] The course that is changed, and the control course. */
    protected array $courses = [];

    /** @var int[] The sittings being played: two in the course, in two runs, one in the control course. */
    protected array $playing = [];

    /** @var int The second run in the course. */
    protected int $second = 0;

    /**
     * Committed fixtures, outside the suite's test transaction: a run with every kind of incomplete sitting, a second one in
     * its course, and one in another course, each with an activity of its own.
     *
     * @return void
     */
    protected function setUp(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/lib.php');
        parent::setUp();
        $this->leave_transaction();
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
        $this->setAdminUser();
        $this->incomplete_run();
        $DB->set_field_select('local_catquizlab_attempt', 'leaseexpires', time() - 60, 'leaseexpires > 0 AND leaseexpires < ?', [
            time()]);
        $run = $DB->get_record('local_catquizlab_run', ['id' => $this->runid], '*', MUST_EXIST);
        course_add_cm_to_section((int) $run->courseid, (int) $run->testcmid, 1);
        rebuild_course_cache((int) $run->courseid, true);
        $this->courses = [(int) $run->courseid, (int) $this->getDataGenerator()->create_course()->id];
        $this->playing = [$this->is['played']];
        foreach ($this->courses as $n => $courseid) {
            $other = $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_run([
                'status' => registry::STATUS_RUNNING]);
            $page = $this->getDataGenerator()->create_module('page', ['course' => $courseid]);
            $DB->update_record('local_catquizlab_run', (object) ['id' => $other->id, 'courseid' => $courseid,
                'testcmid' => $page->cmid]);
            $this->worker('w' . $n, local\worker_registry::STATUS_RUNNING, 'playing');
            $first = $this->runid;
            $this->runid = (int) $other->id;
            $this->playing[] = $this->sitting(['leaseowner' => 'w' . $n, 'leaseexpires' => time() + 300]);
            $this->runid = $first;
            $this->second = $n === 0 ? (int) $other->id : $this->second;
        }
    }

    /**
     * What the other processes wrote is restored too, and none of them is left.
     *
     * @return void
     */
    protected function tearDown(): void {
        course_gate::$step = null;
        course_gate::$wait = null;
        array_map('putenv', ['CQL_SHOWN', 'CQL_BATCH', 'CQL_ENGINE', 'CQL_WORKER', 'CQL_HOLDAT', 'CQL_MODULE']);
        $this->end_processes();
        parent::tearDown();
    }

    /**
     * The moments of a change, how it ends, and whether the recovery is confirmed before the late report comes.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function moments(): array {
        return [
            'before the commit, the report first' => ['inside', 'commit', false],
            'before the commit, the recovery first' => ['inside', 'rollback', true],
            'after the commit' => ['changed', 'commit', true],
            'after the rollback' => ['undone', 'rollback', false],
        ];
    }

    /**
     * Everything that happens meanwhile is done at once and waits for nobody; the change ends as it would have; nobody of the
     * course opens a page in between, and everybody goes on afterwards.
     *
     * @dataProvider moments
     * @param string $moment Where the change is held.
     * @param string $end commit or rollback.
     * @param bool $recovery Whether the recovery is confirmed before the late report comes.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('moments')]
    public function test_what_happens_while_the_course_is_changed(string $moment, string $end, bool $recovery): void {
        global $DB;

        $modules = $DB->count_records('course_modules', ['course' => $this->courses[0]]);
        $mine = $DB->get_record('local_catquizlab_attempt', ['id' => $this->is['played']]);
        putenv('CQL_MODULE=' . $DB->get_field('local_catquizlab_run', 'testcmid', ['id' => $this->second]));
        putenv('CQL_HOLDAT=' . $moment);
        $players = array_map(fn(int $id): int => $this->begin('gateplay', $id), $this->playing);
        $change = $this->begin('gatechange', $this->courses[0]);
        touch($this->go);
        foreach ($this->playing as $id) {
            $this->until(fn(): bool => file_exists($this->go . '.playing' . $id), 'sitting ' . $id . ' played');
        }
        if ($moment !== 'inside') {
            file_put_contents($this->go . '.end', $end);
        }
        touch($this->go . '.change');
        $this->until(fn(): bool => file_exists($this->go . ($moment === 'inside' ? '.inside' : '.at')), 'the change is held');
        $state = $moment === 'inside' ? course_gate::CHANGING : course_gate::CHECKING;
        $this->assertSame($state, (string) course_gate::of($this->courses[0])->state);

        $since = microtime(true);
        $this->what_happens($recovery);
        $took = (int) round((microtime(true) - $since) * 1000);
        $this->assertSame($state, (string) course_gate::of($this->courses[0])->state, 'and the course was held all the time');
        $this->assertFalse(course_gate::admits($this->courses[0]));
        $this->assertTrue(course_gate::admits($this->courses[1]));
        $this->assertSame(0, course_gate::recover(), 'its owner is there');

        // The change ends, and the players go on.
        if ($moment === 'inside') {
            file_put_contents($this->go . '.end.new', $end);
            rename($this->go . '.end.new', $this->go . '.end');
        }
        touch($this->go . '.on');
        $answer = $this->answer($change);
        $this->assertSame($end === 'rollback' ? 'error' : null, $answer['exception'] ?? null, json_encode($answer));
        $this->assertSame(course_gate::OPEN, (string) course_gate::of($this->courses[0])->state);
        usleep(300000);
        touch($this->go . '.stop');
        $played = array_map(fn(int $which): array => $this->answer($which), $players);
        $this->nobody_was_there($played);

        // Nothing is left of any of it.
        $this->assertSame(
            $modules + (int) ($end === 'commit'),
            $DB->count_records('course_modules', ['course' => $this->courses[0]])
        );
        course_gate::recover();
        $this->assertSame(0, $DB->count_records('local_catquizlab_gatehold'));
        $this->assertFalse(run_lifecycle::is_paused($this->second), 'no run is left stopped');
        $status = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $this->second]);
        $this->assertSame(registry::STATUS_RUNNING, $status);
        $this->assertSame(global_control::RUNNING, global_control::mode());
        $now = $DB->get_record('local_catquizlab_attempt', ['id' => $this->is['played']]);
        $this->assertSame(
            [$mine->status, $mine->executionid, $mine->leaseowner, $mine->personid, $mine->tries],
            [$now->status, $now->executionid, $now->leaseowner, $now->personid, $now->tries],
            'the sitting being played is the same one'
        );
        fwrite(STDOUT, "\nCourse race (#217, #221): " . json_encode(['moment' => $moment, 'end' => $end,
            'recovery' => $recovery ? 'before the report' : 'after the report', 'meanwhilems' => $took,
            'sittings' => array_map(static fn(array $p): array => ['pages' => count($p['pages']), 'held' => $p['held']], $played),
        ]) . "\n");
    }

    /**
     * A stop and a continue of the second run and of everything, a heartbeat of a sitting that holds and of one whose lease has
     * run out, a confirmed recovery and the late report of a sitting it is about.
     *
     * @param bool $recovery Whether the recovery is confirmed before the late report comes.
     * @return void
     */
    protected function what_happens(bool $recovery): void {
        global $DB;

        $left = $DB->get_field('local_catquizlab_attempt', 'leaseexpires', ['id' => $this->is['silent']]);
        $at = [$this->begin('pauserun', $this->second), $this->begin('stopall', (int) get_admin()->id),
            $this->begin('renewnow', $this->is['played']), $this->begin('renewnow', $this->is['silent'])];
        [$paused, $stopped, $renewed, $lapsed] = array_map(fn(int $which): array => $this->answer($which), $at);
        $this->assertSame([true, true], [$paused['changed'], $stopped['changed']]);
        $this->assertTrue(run_lifecycle::is_paused($this->second));
        $this->assertSame(global_control::PAUSED, global_control::mode());
        $this->assertTrue($renewed['renewed'], 'a sitting that holds keeps its lease');
        $this->assertFalse($lapsed['renewed'], 'one whose lease has run out does not come back');
        $this->assertSame($left, $DB->get_field('local_catquizlab_attempt', 'leaseexpires', ['id' => $this->is['silent']]));
        $at = [$this->begin('resumerun', $this->second), $this->begin('continueall', (int) get_admin()->id)];
        foreach ($at as $which) {
            $answer = $this->answer($which);
            $this->assertTrue($answer['changed'], json_encode($answer));
        }

        // The report comes from the execution the sitting had before.
        [$engine] = $this->world_engine($this->is['ended'], 3, $recovery ? 'inprogress' : 'complete');
        putenv('CQL_ENGINE=' . $engine);
        putenv('CQL_WORKER=ended');
        $report = fn(): array => $this->answer($this->begin('finish', $this->is['ended']));
        if (!$recovery) {
            $report();
        }
        $plan = repair_plan::finding('requeueincomplete', $this->runid);
        $this->assertSame($recovery ? 4 : 3, $plan['affected']);
        putenv('CQL_SHOWN=' . $plan['shown']);
        $at = [$this->begin('incomplete', $this->runid), $this->begin('incomplete', $this->runid)];
        $reasons = array_map(fn(int $which): string => $this->answer($which)['reason'], $at);
        sort($reasons);
        $this->assertSame(['', 'changed'], $reasons, 'confirmed twice, taken once');
        $this->do_packets();
        $this->assertSame($plan['affected'], $DB->count_records('local_catquizlab_recovery', [
            'state' => incomplete_recovery::CHANGED]));
        if ($recovery) {
            $before = $this->stand([$this->is['ended']])[$this->is['ended']][0];
            $report();
            $this->assertEquals($before, $this->stand([$this->is['ended']])[$this->is['ended']][0], 'too late: nothing is changed');
            $this->assertSame(attempt_scheduler::STATUS_QUEUED, $this->state_of('ended'));
            // The same report when the engine has the sitting as finished: that is what counts, and it is collected.
            $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'complete', ['id' => $engine]);
            $report();
        }
        $this->assertContains($this->state_of('ended'), [attempt_scheduler::STATUS_COLLECTED,
            attempt_scheduler::STATUS_TRACEPENDING]);
        $this->assertSame((int) $recovery, $this->put_back($this->is['ended']));
        foreach (['failed', 'second'] as $which) {
            $this->assertSame([attempt_scheduler::STATUS_QUEUED, 1], [$this->state_of($which), $this->put_back($this->is[$which])]);
        }
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, $this->state_of('silent'));
            $this->assertSame(0, $this->put_back($this->is['silent']));
    }

    /**
     * No page of the course was opened from the change to its end, the other course's were, and everybody went on.
     *
     * @param mixed[][] $played What the players say.
     * @return void
     */
    protected function nobody_was_there(array $played): void {
        $at = [];
        foreach (file($this->go . '.steps') as $line) {
            [$name, $time] = json_decode($line, true);
            $at[$name] = $time;
        }
        foreach ([0, 1] as $n) {
            $this->assertGreaterThan(0, $played[$n]['held'], 'sitting ' . $n . ' held');
            $inside = array_filter(
                [...$played[$n]['pages'], ...$played[$n]['refused']],
                static fn(array $p): bool => $p[1] > $at['changing'] && $p[0] < $at['opening']
            );
            $this->assertSame([], array_values($inside), 'no page of the course while it is changed: ' . json_encode($at));
            $after = array_filter($played[$n]['pages'], static fn(array $p): bool => $p[0] >= $at['open']);
            $this->assertNotSame([], $after, 'played on afterwards');
        }
        $this->assertSame(0, $played[2]['held'], 'the other course is not touched');
        $during = array_filter($played[2]['pages'], static fn(array $p): bool => $p[0] > $at['changing'] && $p[1] < $at['opening']);
        $this->assertNotSame([], $during, 'the control sitting was played meanwhile');
        $this->assertSame([0, 0, 0], array_column($played, 'errors'), 'nobody saw what was not there');
    }

    /**
     * A lease in its last second can still be renewed, so the change waits for that sitting; one that ran out some seconds ago
     * cannot, and is not waited for. Nobody can come back into a course that is being changed.
     *
     * @return void
     */
    public function test_a_lease_about_to_run_out_is_waited_for(): void {
        global $DB;

        course_gate::$wait = 1;
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_QUEUED, ['id' => $this->playing[1]]);
        $DB->set_field('local_catquizlab_attempt', 'leaseexpires', time() - 1, ['id' => $this->is['played']]);
        $busy = null;
        try {
            course_gate::change($this->courses[0], 'addsection', static fn(): bool => true);
        } catch (\moodle_exception $e) {
            $busy = $e->errorcode;
        }
        $this->assertSame('container:sectionbusy', $busy, 'a heartbeat may be on its way');

        $DB->set_field('local_catquizlab_attempt', 'leaseexpires', time() - course_gate::LAPSED - 1, ['id' => $this->is['played']]);
        touch($this->go);
        $renewed = course_gate::change(
            $this->courses[0],
            'addsection',
            fn(): bool => $this->answer($this->begin('renewnow', $this->is['played']))['renewed']
        );
        $this->assertFalse($renewed);
    }
}
