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

use local_catquizlab\external\job_claim;
use local_catquizlab\external\job_complete;
use local_catquizlab\external\worker_heartbeat;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\circuit_breaker;
use local_catquizlab\local\execution_queue;
use local_catquizlab\local\global_control;
use local_catquizlab\local\registry;
use local_catquizlab\local\sitting_control;
use local_catquizlab\local\worker_registry;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/cross_process.php');
require_once(__DIR__ . '/fixtures/other_processes.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\sitting_control::class)]
/**
 * One sitting stopped and put back by a person, apart from its run (Entwurf 01 of 30.12.2026).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\sitting_control
 */
final class sitting_control_test extends \advanced_testcase {
    use other_processes;

    /** @var int The run. */
    protected int $runid = 0;

    /** @var int[] Its sittings, in the order they are handed out. */
    protected array $sittings = [];

    /**
     * An experiment holding the line, with a ready run and three sittings that wait.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('worker_concurrency', 10, 'local_catquizlab');
        $this->line();
    }

    /**
     * Make it.
     *
     * @return void
     */
    protected function line(): void {
        global $DB;

        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $experiment = (int) $generator->create_experiment()->id;
        $this->runid = (int) $generator->create_run(['experimentid' => $experiment, 'status' => registry::STATUS_READY])->id;
        for ($i = 0; $i < 3; $i++) {
            $person = $generator->create_person(['runid' => $this->runid]);
            $this->sittings[] = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $this->runid,
                'personid' => $person->id, 'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0, 'nextruntime' => 0,
                'timecreated' => time() - 10 + $i, 'timemodified' => time()]);
        }
        $DB->insert_record('local_catquizlab_execqueue', (object) ['experimentid' => $experiment, 'position' => 1, 'userid' => 2,
            'state' => execution_queue::RUNNING, 'timecreated' => time(), 'timestarted' => time()]);
    }

    /**
     * Claim as a registered worker.
     *
     * @param string $workerid The worker.
     * @param int $slot Its slot.
     * @return mixed[]
     */
    protected function claim(string $workerid, int $slot): array {
        if (!worker_registry::exists($workerid)) {
            worker_registry::acquire_slot($slot, $workerid);
            worker_registry::heartbeat($workerid);
        }

        return job_claim::execute($workerid, job_claim::WORKER_CONTRACT, worker_registry::generation_of($workerid));
    }

    /**
     * A sitting as it stands.
     *
     * @param int $which Which one.
     * @return \stdClass
     */
    protected function sitting(int $which): \stdClass {
        global $DB;

        return $DB->get_record('local_catquizlab_attempt', ['id' => $this->sittings[$which]], '*', MUST_EXIST);
    }

    /**
     * Everything about a sitting is as it was.
     *
     * @param \stdClass $was The sitting before.
     * @param int $which Which one.
     * @return void
     */
    protected function assert_untouched(\stdClass $was, int $which): void {
        $this->assertEquals($was, $this->sitting($which));
    }

    /**
     * The one sitting is fenced and held with its engine attempt; the run, its other sittings and the worker are not
     * touched; its worker is told, and what it reports afterwards changes nothing.
     *
     * @return void
     */
    public function test_a_stop_reaches_only_this_sitting(): void {
        global $DB;

        $first = $this->claim('w1', 1);
        $second = $this->claim('w2', 2);
        $this->assertSame([$this->sittings[0], $this->sittings[1]], [$first['attemptid'], $second['attemptid']]);
        $DB->set_field('local_catquizlab_attempt', 'engineattemptid', 4711, ['id' => $this->sittings[0]]);
        $others = [1 => $this->sitting(1), 2 => $this->sitting(2)];
        $run = $DB->get_field('local_catquizlab_run', 'status', ['id' => $this->runid]);

        $sink = $this->redirectEvents();
        $done = sitting_control::stop($this->sittings[0], 2, 'hangs at question 12', (int) $first['executionid']);
        $events = array_values(array_filter($sink->get_events(), static fn($e): bool => $e instanceof event\sitting_controlled));
        $sink->close();
        $this->assertSame(['ok' => true, 'reason' => '', 'was' => 'running'], $done);
        $this->assertCount(1, $events);
        $this->assertSame(['stopped', 'running', $this->runid], [$events[0]->other['decision'], $events[0]->other['was'],
            $events[0]->other['runid']]);

        $stopped = $this->sitting(0);
        $this->assertSame([attempt_scheduler::STATUS_FAILED, sitting_control::MARK, null, 4711], [(int) $stopped->status,
            $stopped->lasterror, $stopped->leaseowner, (int) $stopped->engineattemptid]);
        $this->assertSame(1, $DB->count_records_select('local_catquizlab_attempt', 'id = ' . $this->sittings[0] . ' AND '
            . attempt_scheduler::held_sql('{local_catquizlab_attempt}')), 'held, not failed for good');
        foreach ($others as $which => $was) {
            $this->assert_untouched($was, $which);
        }
        $this->assertSame($run, $DB->get_field('local_catquizlab_run', 'status', ['id' => $this->runid]));
        $this->assertFalse(worker_registry::stop_requested('w1'), 'its worker takes other work');
        $history = array_column(attempt_history::of_attempt($this->sittings[0]), 'outcome');
        $this->assertSame([attempt_history::STARTED, attempt_history::INTERRUPTED, attempt_history::HELD], $history);
        $note = $DB->get_field('local_catquizlab_attemptlog', 'detail', ['attemptid' => $this->sittings[0],
            'outcome' => attempt_history::HELD]);
        $this->assertStringContainsString('hangs at question 12', $note);

        // The worker learns it with its next heartbeat, and its report comes too late.
        $told = worker_heartbeat::execute(
            'w1',
            $this->sittings[0],
            'working',
            '',
            (int) $first['executionid'],
            worker_registry::generation_of('w1')
        );
        $this->assertSame([true, 'closed', false], [$told['leaselost'], $told['leasefate'], $told['stop']]);
        job_complete::execute(
            $this->sittings[0],
            'failed',
            1000,
            0,
            'late',
            '',
            'w1',
            '',
            (int) $first['executionid'],
            worker_registry::generation_of('w1')
        );
        $this->assertSame(sitting_control::MARK, $this->sitting(0)->lasterror);

        // Nobody is handed it: the next claim gets the third.
        $this->assertSame($this->sittings[2], $this->claim('w1', 1)['attemptid']);
    }

    /**
     * One that waits is held too; one that is over, one that is gone and one in another state than was shown are left alone.
     *
     * @return void
     */
    public function test_what_waits_what_is_over_and_what_has_changed(): void {
        global $DB;

        $this->assertSame('queued', sitting_control::stop($this->sittings[0], 2, '', 0)['was']);
        $this->assertSame($this->sittings[1], $this->claim('w1', 1)['attemptid']);
        $playing = $this->sitting(1);
        // It waited when it was shown, now it is played.
        $this->assertSame('changed-since-shown', sitting_control::stop($this->sittings[1], 2, '', 0)['reason']);
        $this->assert_untouched($playing, 1);

        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_COLLECTED, ['id' => $this->sittings[2]]);
        $collected = $this->sitting(2);
        $this->assertSame('over', sitting_control::stop($this->sittings[2], 2)['reason']);
        $this->assertSame('notfailed', sitting_control::requeue($this->sittings[2], 2)['reason']);
        $this->assert_untouched($collected, 2);
        $this->assertSame('over', sitting_control::stop($this->sittings[0], 2)['reason'], 'stopped already');
        $this->assertSame('gone', sitting_control::stop(0, 2)['reason']);
    }

    /**
     * Put back, it goes on in its engine attempt, with no try used; not while the stopped execution may still be at work, and
     * the others do not wait for it.
     *
     * @return void
     */
    public function test_put_back_it_goes_on_and_nobody_waits_for_it(): void {
        global $DB;

        $first = $this->claim('w1', 1);
        sitting_control::stop($this->sittings[0], 2);
        $this->assertSame(1, attempt_scheduler::stopped_executions($this->sittings[0]), 'no failure of the execution');
        $this->assertTrue(sitting_control::requeue($this->sittings[0], 2)['ok']);
        $this->assertSame([attempt_scheduler::STATUS_QUEUED, null, 0], [(int) $this->sitting(0)->status,
            $this->sitting(0)->lasterror, (int) $this->sitting(0)->tries]);

        // The end of the stopped execution is not known: it waits, the next claim gets another.
        $this->assertFalse(global_control::settled($this->sittings[0]));
        $asked = $this->claim('w2', 2);
        $this->assertSame([false, 'unsettled', 1], [$asked['hasjob'], $asked['refusal'], $asked['nextdue']]);
        $this->assertGreaterThan(time(), (int) $this->sitting(0)->nextruntime);
        $this->assertSame($this->sittings[1], $this->claim('w2', 2)['attemptid']);

        // Its late report is the end of it; then it is handed out again.
        job_complete::execute(
            $this->sittings[0],
            'failed',
            1000,
            0,
            'late',
            '',
            'w1',
            '',
            (int) $first['executionid'],
            worker_registry::generation_of('w1')
        );
        $this->assertTrue(global_control::settled($this->sittings[0]));
        $DB->set_field('local_catquizlab_attempt', 'nextruntime', 0, ['id' => $this->sittings[0]]);
        $this->assertSame($this->sittings[0], $this->claim('w1', 1)['attemptid']);
    }

    /**
     * A person stopping sitting after sitting is not a run failing in a row.
     *
     * @return void
     */
    public function test_the_circuit_breaker_does_not_count_it(): void {
        global $DB;

        foreach ($this->sittings as $id) {
            $this->assertTrue(sitting_control::stop($id, 2)['ok']);
        }
        $this->assertSame(0, circuit_breaker::failure_streak($this->runid)['count']);
        // RED without the exception: the same three failed on their own count.
        $DB->set_field('local_catquizlab_attempt', 'lasterror', 'net::ERR', ['runid' => $this->runid]);
        $this->assertSame(3, circuit_breaker::failure_streak($this->runid)['count']);
    }

    /**
     * The worker's report and the stop at the same moment, from two processes: one of them decides, the other finds it
     * decided. Never both, and never a sitting that is still played or waits.
     *
     * @return void
     */
    public function test_a_report_and_the_stop_at_once(): void {
        global $DB;

        $this->leave_transaction();
        try {
            set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
            $this->sittings = [];
            $this->line();
            // Two tries are used: a failure reported now is the last one.
            $DB->set_field('local_catquizlab_attempt', 'tries', attempt_scheduler::MAX_TRIES, ['runid' => $this->runid]);
            foreach ($this->sittings as $id) {
                $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'executionid' => 900 + $id,
                    'status' => attempt_scheduler::STATUS_RUNNING, 'leaseowner' => 'w' . $id, 'leaseexpires' => time() + 600]);
            }
            $started = [];
            foreach ($this->sittings as $id) {
                $started[$id] = [$this->begin('report', $id), $this->begin('stopsitting', $id)];
            }
            touch($this->go);
            foreach ($started as $id => [$report, $stop]) {
                $reported = $this->answer($report);
                $stopped = $this->answer($stop);
                $this->assertArrayNotHasKey('exception', $reported + $stopped, json_encode([$reported, $stopped]));
                $this->assertNotSame($reported['acknowledged'], $stopped['ok'], 'one of the two: ' . json_encode([$reported,
                    $stopped]));
                $row = $DB->get_record('local_catquizlab_attempt', ['id' => $id]);
                $this->assertSame([attempt_scheduler::STATUS_FAILED, null], [(int) $row->status, $row->leaseowner]);
                $this->assertSame($stopped['ok'], sitting_control::is_stopped($row->lasterror));
                $this->assertSame($stopped['ok'] ? 1 : 0, $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $id,
                    'outcome' => attempt_history::INTERRUPTED]));
            }
        } finally {
            $this->end_processes();
        }
    }
}
