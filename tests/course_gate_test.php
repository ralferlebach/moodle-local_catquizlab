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
require_once(__DIR__ . '/fixtures/cross_process.php');
require_once(__DIR__ . '/fixtures/other_processes.php');
require_once(__DIR__ . '/fixtures/cold_cache.php');

use local_catquizlab\external\job_claim;
use local_catquizlab\external\job_complete;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\course_gate;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_log;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\course_gate::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\job_claim::class)]
/**
 * Nobody of the lab is in a course while it is changed (#217): with real processes on the database the suite runs on, held
 * at a barrier before the change is committed, undone, killed; two runs in the course and one in another as the control.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\course_gate
 * @covers     \local_catquizlab\external\job_claim
 */
final class course_gate_test extends \advanced_testcase {
    use cold_cache;
    use other_processes;

    /** @var int[] The course that is changed, and the control course. */
    protected $courses = [];

    /** @var int[] The sittings being played: two in the course, in two runs, one in the control course. */
    protected $sittings = [];

    /**
     * Committed fixtures (the other processes must see them), outside the suite's test transaction.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->leave_transaction();
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
        $this->setAdminUser();
        $this->courses = [(int) $this->getDataGenerator()->create_course(['numsections' => 1])->id,
            (int) $this->getDataGenerator()->create_course(['numsections' => 1])->id];
        foreach ([$this->courses[0], $this->courses[0], $this->courses[1]] as $n => $courseid) {
            $this->sittings[] = $this->sitting($courseid, 1000 + $n);
        }
    }

    /**
     * What the other processes wrote is restored too, and none of them is left.
     *
     * @return void
     */
    protected function tearDown(): void {
        course_gate::$wait = null;
        course_gate::$step = null;
        $this->locks_again();
        $this->end_processes();
        parent::tearDown();
    }

    /**
     * A sitting in a run of its own.
     *
     * @param int $courseid The run's course.
     * @param int $executionid The execution playing it, or 0 for a queued one.
     * @param int $experimentid The experiment, or 0 for one of its own.
     * @return int
     */
    protected function sitting(int $courseid, int $executionid, int $experimentid = 0): int {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['status' => registry::STATUS_RUNNING]
            + ($experimentid > 0 ? ['experimentid' => $experimentid] : []));
        $DB->set_field('local_catquizlab_run', 'courseid', $courseid, ['id' => $run->id]);
        $person = $generator->create_person(['runid' => $run->id]);

        return (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id, 'personid' => $person->id,
            'status' => $executionid > 0 ? attempt_scheduler::STATUS_RUNNING : attempt_scheduler::STATUS_QUEUED,
            'executionid' => $executionid, 'leaseowner' => $executionid > 0 ? 'w' . $executionid : null,
            'leaseexpires' => $executionid > 0 ? time() + 600 : 0, 'tries' => $executionid > 0 ? 1 : 0, 'nextruntime' => 0,
            'timecreated' => 1, 'timemodified' => time()]);
    }

    /**
     * The state of the changed course's gate.
     *
     * @return string
     */
    protected function state(): string {
        return (string) course_gate::of($this->courses[0])->state;
    }

    /**
     * Setups that close the gate of one course at the same moment: one of them has it, none ends in a database error.
     *
     * Each compares the gate's state while it changes it. MariaDB found the row by the index on that state and locked it
     * there first; of two at once one ended in a deadlock (CI of 31.12.2026: two of three setups made their section).
     *
     * @return void
     */
    public function test_closing_at_the_same_moment_is_no_deadlock(): void {
        $courseid = $this->courses[1];
        course_gate::of($courseid);
        $setups = [];
        for ($n = 0; $n < 4; $n++) {
            $setups[] = $this->begin('closegate', $courseid);
        }
        usleep(2500000);
        file_put_contents($this->go . '.new', (string) (microtime(true) + 0.2));
        rename($this->go . '.new', $this->go);
        $closed = 0;
        foreach ($setups as $which) {
            $answer = $this->answer($which);
            $this->assertArrayNotHasKey('exception', $answer, json_encode($answer));
            $closed += $answer['closed'];
        }
        $gate = course_gate::of($courseid);
        $this->assertSame(course_gate::OPEN, (string) $gate->state);
        $this->assertSame((int) $gate->generation, $closed, 'every closing was one setup\'s');
    }

    /**
     * Two sittings of two runs are played in the course and one in another, while the course is changed: before the commit
     * nobody of the course opens a page, afterwards everybody goes on; the other course never notices. Then the same with a
     * change that is undone. Both with a warm cache and with a cold one, whose lock directories are made at that moment (#217,
     * CI of 31.12.2026), and once with a cache that gives no lock at first: a page that Moodle refuses there counts as opened,
     * and the worker opens it again.
     *
     * @return void
     */
    public function test_nobody_opens_a_page_while_the_course_is_changed(): void {
        global $DB;

        $rounds = [['commit', 'cold'], ['rollback', 'cold'], ['commit', 'warm'], ['rollback', 'warm'], ['commit', 'refused']];
        foreach ($rounds as $round => [$end, $cache]) {
            $before = $DB->count_records('course_sections', ['course' => $this->courses[0]]);
            $players = array_map(fn(int $id): int => $this->begin('gateplay', $id), $this->sittings);
            $change = $this->begin('gatechange', $this->courses[0]);
            $this->until(fn(): bool => count(glob($this->go . '.up.*')) === 4, 'all of them are up');
            if ($cache === 'cold') {
                $this->cool();
            } else if ($cache === 'refused') {
                $this->no_locks();
            } else {
                array_map(static fn(int $id) => get_fast_modinfo($id), $this->courses);
            }
            touch($this->go);
            if ($cache === 'refused') {
                foreach ($this->sittings as $id) {
                    $this->until(fn(): bool => file_exists($this->go . '.refused' . $id), 'sitting ' . $id . ' refused');
                }
                $this->locks_again();
            }
            foreach ($this->sittings as $id) {
                $this->until(fn(): bool => file_exists($this->go . '.playing' . $id), 'sitting ' . $id . ' played');
            }
            touch($this->go . '.change');
            $this->until(fn(): bool => file_exists($this->go . '.inside'), 'the change under way');
            $this->assertSame(course_gate::CHANGING, $this->state());
            $this->assertFalse(course_gate::admits($this->courses[0]));
            $this->assertTrue(course_gate::admits($this->courses[1]));
            $this->assertSame(0, course_gate::recover(), 'its owner is there');
            usleep(400000);
            file_put_contents($this->go . '.end.new', $end);
            rename($this->go . '.end.new', $this->go . '.end');
            $answer = $this->answer($change);
            usleep(300000);
            touch($this->go . '.stop');
            $played = array_map(fn(int $which): array => $this->answer($which), $players);

            $this->assertSame($end === 'rollback' ? 'error' : null, $answer['exception'] ?? null, json_encode($answer));
            $steps = array_map(static fn(string $l): array => json_decode($l, true), file($this->go . '.steps'));
            $at = array_column($steps, 1, 0);
            $generation = $steps[0][2];
            $this->assertSame($round + 1, $generation, 'a generation of its own');
            // The time line and its invariants. Pages may be opened from the commit that opens the course, which lies between
            // 'opening' and 'open': what is noted after a commit comes later than who saw it.
            $this->assertGreaterThan($at['closed'], $at['changing']);
            $this->assertGreaterThan($at['changing'], $at[$end === 'commit' ? 'changed' : 'undone']);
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
            $during = array_filter(
                $played[2]['pages'],
                static fn(array $p): bool => $p[0] > $at['changing'] && $p[1] < $at['open']
            );
            $this->assertNotSame([], $during, 'the control sitting was played meanwhile');
            $this->assertSame([0, 0, 0], array_column($played, 'errors'), 'nobody saw a section that is not there');
            $refused = array_map('count', array_column($played, 'refused'));
            if ($cache === 'refused') {
                $this->assertNotContains(0, $refused, 'every sitting was refused at first, and played');
            } else {
                // The worker opens a page up to five times (REOPEN_WAITS); with a warm cache no lock is asked for.
                $this->assertLessThan(5, max(array_column($played, 'inarow')), 'a refused page opens when opened again');
            }
            $this->say($end, $cache, $at, $played);

            $this->assertSame(course_gate::OPEN, $this->state());
            course_gate::recover();
            $this->assertSame(0, $DB->count_records('local_catquizlab_gatehold'), 'nothing is left of it');
            $sections = $DB->count_records('course_sections', ['course' => $this->courses[0]]);
            $this->assertSame($before + (int) ($end === 'commit'), $sections);
            \course_modinfo::clear_instance_cache($this->courses[0]);
            $this->assertCount(
                $DB->count_records('course_sections', ['course' => $this->courses[0]]),
                get_fast_modinfo($this->courses[0])->get_section_info_all()
            );
            array_map('unlink', glob($this->go . '*'));
        }
    }

    /**
     * The time line of a round in the log of the test run: milliseconds from the closing, sittings by their place alone.
     *
     * @param string $end commit or rollback.
     * @param string $cache cold, warm or refused.
     * @param float[] $at The steps of the change and when they were.
     * @param mixed[] $played What the sittings did.
     * @return void
     */
    protected function say(string $end, string $cache, array $at, array $played): void {
        global $DB;

        $line = $DB->get_field_sql('SELECT MAX(id) FROM {local_catquizlab_coursegate} WHERE courseid = ?', [$this->courses[0]]);
        $line = json_decode((string) $DB->get_field('local_catquizlab_coursegate', 'detail', ['id' => $line]), true);
        $since = $at['closed'];
        fwrite(STDOUT, "\nCourse gate (#217): " . json_encode(['end' => $end, 'cache' => $cache,
            'steps' => array_map(static fn(float $t): int => (int) round(1000 * ($t - $since)), $at),
            'gate' => array_intersect_key((array) $line, array_flip(['waitms', 'lockms', 'changems', 'checkms', 'queries',
                'missed', 'missedms', 'missedcold'])),
            'sittings' => array_map(static fn(array $p): array => ['pages' => count($p['pages']), 'held' => $p['held'],
                'refused' => count($p['refused']), 'refusedms' => $p['refused'] === [] ? 0
                    : (int) round(1000 * max(array_map(static fn(array $r): float => $r[1] - $r[0], $p['refused'])))], $played),
        ]) . "\n");
    }

    /**
     * A change whose process is killed before its commit: the course stays closed while the process is there, however long
     * it takes, and is opened when the database has let go of it — not because time has gone by.
     *
     * @return void
     */
    public function test_a_killed_change_is_undone_and_the_course_opened_again(): void {
        global $DB;

        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_QUEUED);
        $before = $DB->count_records('course_sections', ['course' => $this->courses[0]]);
        $change = $this->begin('gatechange', $this->courses[0]);
        touch($this->go);
        touch($this->go . '.change');
        $this->until(fn(): bool => file_exists($this->go . '.inside'), 'the change under way');
        // As old as it may look.
        $DB->set_field('local_catquizlab_coursegate', 'timechanged', 1, ['courseid' => $this->courses[0]]);
        $this->assertSame(0, course_gate::recover());
        $this->assertSame(course_gate::CHANGING, $this->state());

        $this->kill($change);
        $this->until(static fn(): bool => course_gate::recover() === 1, 'the course opened');
        $this->assertSame(course_gate::OPEN, $this->state());
        $this->assertSame($before, $DB->count_records('course_sections', ['course' => $this->courses[0]]), 'undone');
        $this->assertCount($before, get_fast_modinfo($this->courses[0])->get_section_info_all());
        // And can be changed again.
        $this->assertSame('done', course_gate::change($this->courses[0], 'addsection', static fn(): string => 'done'));
    }

    /**
     * A sitting that does not hold: nothing is changed, the course is open again, and the caller is told to come back.
     * When its lease has run out it is not waited for; the server refuses whatever that execution asks.
     *
     * @return void
     */
    public function test_a_sitting_that_does_not_hold_is_waited_for_and_then_nothing_is_changed(): void {
        global $DB;

        course_gate::$wait = 1;
        $done = 0;
        $change = function () use (&$done): string {
            return 'change ' . ++$done;
        };
        $runid = (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $this->sittings[0]]);
        try {
            course_gate::change($this->courses[0], 'addsection', $change, $runid);
            $this->fail('changed while a sitting was played');
        } catch (\moodle_exception $e) {
            $this->assertSame('container:sectionbusy', $e->errorcode);
        }
        $this->assertSame(0, $done);
        $this->assertSame(course_gate::OPEN, $this->state());
        $said = $DB->get_records('local_catquizlab_runlog', ['runid' => $runid, 'event' => run_log::COURSE_CHANGED]);
        $this->assertCount(1, $said, 'said in the run\'s log');

        // One holds, the other one's lease has run out.
        course_gate::$step = function (string $name) use ($runid): void {
            if ($name === 'waiting') {
                $this->assertTrue(course_gate::holds($runid, $this->sittings[0], 1000));
            }
        };
        $DB->set_field('local_catquizlab_attempt', 'leaseexpires', time() - course_gate::LAPSED - 1, ['id' => $this->sittings[1]]);
        $this->assertSame('change 1', course_gate::change($this->courses[0], 'addsection', $change, $runid));
        $this->assertFalse(course_gate::holds($runid, $this->sittings[0], 1000), 'and goes on');

        // A hold noted just after the opening: of no use to a later closing, and taken away by the tick. One noted for a
        // closing under way stays.
        $gate = course_gate::of($this->courses[0]);
        $hold = ['courseid' => $this->courses[0], 'executionid' => 1000, 'attemptid' => $this->sittings[0], 'timecreated' => 1];
        $DB->insert_record('local_catquizlab_gatehold', (object) ($hold + ['generation' => $gate->generation]));
        course_gate::recover();
        $this->assertSame(0, $DB->count_records('local_catquizlab_gatehold'));
        $DB->insert_record('local_catquizlab_gatehold', (object) ($hold + ['generation' => $gate->generation + 1]));
        course_gate::recover();
        $this->assertSame(1, $DB->count_records('local_catquizlab_gatehold'));
    }

    /**
     * A closing whose owner does not come back is given up, and the owner that comes back after all changes nothing.
     *
     * @return void
     */
    public function test_a_late_owner_changes_nothing(): void {
        global $DB;

        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_QUEUED);
        $done = false;
        course_gate::$step = function (string $name) use ($DB): void {
            if ($name === 'closed') {
                course_gate::$step = null;
                $where = ['courseid' => $this->courses[0]];
                $DB->set_field('local_catquizlab_coursegate', 'timechanged', time() - course_gate::GIVE_UP - 1, $where);
                // Another process: given up, and closed again for a change of its own.
                $row = $DB->get_record('local_catquizlab_coursegate', $where);
                $DB->update_record('local_catquizlab_coursegate', (object) ['id' => $row->id, 'state' => course_gate::OPEN,
                    'generation' => $row->generation + 1, 'owner' => 'elsewhere|1|x']);
            }
        };
        try {
            course_gate::change($this->courses[0], 'addsection', static function () use (&$done): void {
                $done = true;
            });
            $this->fail('changed by an owner that had lost the course');
        } catch (\moodle_exception $e) {
            $this->assertSame('container:sectionbusy', $e->errorcode);
        }
        $this->assertFalse($done);
        $gate = course_gate::of($this->courses[0]);
        $this->assertSame([course_gate::OPEN, 'elsewhere|1|x'], [$gate->state, $gate->owner], 'the other one\'s is left alone');

        // One that never comes back.
        $DB->update_record('local_catquizlab_coursegate', (object) ['id' => $gate->id, 'state' => course_gate::CLOSING,
            'timechanged' => time()]);
        $this->assertSame(0, course_gate::recover(), 'not at once');
        $DB->set_field('local_catquizlab_coursegate', 'timechanged', time() - course_gate::GIVE_UP - 1, ['id' => $gate->id]);
        $this->assertSame(1, course_gate::recover());
        $this->assertSame(course_gate::OPEN, $this->state());
    }

    /**
     * A course whose pages would not show the change is not opened; the tick opens it when they do.
     *
     * @return void
     */
    public function test_a_change_nobody_can_see_keeps_the_course_closed(): void {
        global $DB;

        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_QUEUED);
        try {
            course_gate::change($this->courses[0], 'addactivity', static fn(): int => 1, 0, static fn(): array => [99999999]);
            $this->fail('opened on a change that is not there');
        } catch (\moodle_exception $e) {
            $this->assertSame('container:notseen', $e->errorcode);
        }
        $this->assertSame(course_gate::CHECKING, $this->state());
        $this->assertFalse(course_gate::admits($this->courses[0]));
        $this->assertSame([$this->courses[0]], array_keys(course_gate::closed()));
        $this->assertSame(1, course_gate::recover());
        $this->assertTrue(course_gate::admits($this->courses[0]));
    }

    /**
     * While a course is changed its sittings are not handed out and the worker is told to ask again; those of the same
     * experiment in another course are. Afterwards they are, unchanged.
     *
     * @return void
     */
    public function test_a_claim_waits_for_the_course(): void {
        global $DB;

        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_COLLECTED);
        $experimentid = (int) $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_experiment()->id;
        $first = $this->sitting($this->courses[0], 0, $experimentid);
        $second = $this->sitting($this->courses[1], 0, $experimentid);
        \local_catquizlab\local\execution_queue::enqueue($experimentid);
        set_config('worker_concurrency', 10, 'local_catquizlab');
        foreach (['w1', 'w2'] as $n => $worker) {
            worker_registry::acquire_slot($n + 1, $worker);
        }
        $claim = static fn(string $worker): array => job_claim::clean_returnvalue(
            job_claim::execute_returns(),
            job_claim::execute($worker, job_claim::WORKER_CONTRACT, worker_registry::generation_of($worker))
        );
        $gate = course_gate::of($this->courses[0]);
        $DB->set_field('local_catquizlab_coursegate', 'state', course_gate::CHANGING, ['id' => $gate->id]);
        $row = $DB->get_record('local_catquizlab_attempt', ['id' => $first]);

        $this->assertSame($second, $claim('w1')['attemptid'], 'the other course goes on');
        $none = $claim('w2') + ['nextdue' => 0];
        $this->assertFalse($none['hasjob']);
        $this->assertGreaterThan(0, $none['nextdue'], 'not an empty queue: ' . json_encode($none));
        $this->assertEquals($row, $DB->get_record('local_catquizlab_attempt', ['id' => $first]), 'nothing of it changed');

        $DB->set_field('local_catquizlab_coursegate', 'state', course_gate::OPEN, ['id' => $gate->id]);
        $this->assertSame($first, $claim('w2')['attemptid']);
    }

    /**
     * An activity that cannot be seen for a moment ends an execution, not the sitting (#217 AK03): person, engine attempt
     * and the 108 answers in it stay, and nobody stops the run. Gone for good, or another one's, it is said to be that.
     *
     * @return void
     */
    public function test_a_passing_invisibility_keeps_the_sitting(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->courses[0]]);
        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $this->sittings[0]]);
        $DB->set_field('local_catquizlab_run', 'testcmid', $page->cmid, ['id' => $sitting->runid]);
        $engine = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => 1, 'userid' => 5, 'uniqueid' => 77,
            'attemptstate' => 'inprogress', 'questionsattempted' => 108, 'timecreated' => 1, 'timemodified' => 1]);
        $before = $DB->get_record('adaptivequiz_attempt', ['id' => $engine]);
        $DB->set_field('local_catquizlab_attempt', 'engineattemptid', $engine, ['id' => $sitting->id]);
        worker_registry::acquire_slot(1, 'w1000');
        attempt_history::record((int) $sitting->id, attempt_history::STARTED, ['executionid' => 1000, 'workerid' => 'w1000']);
        job_complete::execute(
            (int) $sitting->id,
            'failed',
            1,
            0,
            '[moodle:invalidcoursemodule] Invalid course module ID',
            '',
            'w1000',
            'invalid_course_module',
            1000,
            worker_registry::generation_of('w1000')
        );
        $after = $DB->get_record('local_catquizlab_attempt', ['id' => $sitting->id]);
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, (int) $after->status, 'tried again');
        $this->assertSame([(int) $sitting->personid, $engine], [(int) $after->personid, (int) $after->engineattemptid]);
        $this->assertEquals($before, $DB->get_record('adaptivequiz_attempt', ['id' => $engine]), 'with its 108 answers');
        $this->assertSame(registry::STATUS_RUNNING, (int) $DB->get_field('local_catquizlab_run', 'status', [
            'id' => $sitting->runid]));
        $this->assertFalse(\local_catquizlab\local\run_lifecycle::is_paused((int) $sitting->runid));
    }
}
