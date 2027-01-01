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

use local_catquizlab\local\registry;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_orchestrator;
use local_catquizlab\local\work_budget;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\work_budget::class)]
/**
 * Shares of the site's capacity (#218): never more than there are, whoever asks at the same moment; given back by a process
 * that dies and not before; waited for in order, at bounded and scattered intervals; without failing the work.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\work_budget
 */
final class work_budget_test extends \advanced_testcase {
    use other_processes;

    /**
     * Committed fixtures, outside the suite's test transaction.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->leave_transaction();
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
        $this->setAdminUser();
        $this->figures();
    }

    /**
     * What the other processes wrote is restored too.
     *
     * @return void
     */
    protected function tearDown(): void {
        foreach (['a', 'b', 'c', 'd', 'late'] as $object) {
            foreach (work_budget::KINDS as $kind) {
                work_budget::give($kind, $object);
            }
        }
        work_budget::$figures = null;
        $this->end_processes();
        parent::tearDown();
    }

    /**
     * What the limits are made of.
     *
     * @param mixed[] $figures Other than the usual ones.
     * @return void
     */
    protected function figures(array $figures = []): void {
        work_budget::$figures = $figures + ['processes' => 3, 'setup' => 0, 'connections' => null, 'throttled' => false];
    }

    /**
     * The limits, and which of the figures decides: a process is left for closing and control wherever there are two.
     *
     * @return void
     */
    public function test_the_limits(): void {
        $limits = function (array $figures): array {
            $this->figures($figures);
            $limits = work_budget::limits();

            return [$limits['setup'], $limits['bulk'], $limits['total'], $limits['reserve'], $limits['by']];
        };
        $this->assertSame([2, 2, 2, 1, 'processes'], $limits([]));
        $this->assertSame([1, 1, 1, 0, 'processes'], $limits(['processes' => 1]), 'one process: nothing to keep back');
        $this->assertSame([2, 9, 9, 1, 'processes'], $limits(['processes' => 10]));
        $this->assertSame([5, 9, 9, 1, 'configured'], $limits(['processes' => 10, 'setup' => 5]));
        $this->assertSame([2, 2, 2, 1, 'processes'], $limits(['setup' => 50]), 'a setting does not take the reserve');
        $this->assertSame([1, 1, 1, 1, 'loadguard'], $limits(['throttled' => true]));
        $this->assertSame([0, 0, 0, 1, 'dbconnections'], $limits(['connections' => 0.9]));
        $this->assertSame([2, 2, 2, 1, 'processes'], $limits(['connections' => 0.5]));
        // Read from the database the suite runs on.
        work_budget::$figures = ['processes' => 3];
        $this->assertGreaterThan(0, work_budget::limits()['connections']);
        $this->assertLessThan(1, work_budget::limits()['connections']);
    }

    /**
     * Two processes, or eight, ask for the last share at the same moment: one gets it; never more hold one than there are.
     *
     * @return void
     */
    public function test_the_last_share_is_given_once(): void {
        global $DB;

        foreach ([[2, 2, 1], [8, 3, 2]] as [$askers, $processes, $most]) {
            putenv('CQL_PROCESSES=' . $processes);
            $started = [];
            for ($i = 1; $i <= $askers; $i++) {
                $started[] = $this->begin('share', $i);
            }
            touch($this->go);
            $held = [];
            foreach ($started as $which) {
                $answer = $this->answer($which);
                $this->assertArrayNotHasKey('exception', $answer, json_encode($answer));
                $held[] = $answer['held'];
            }
            putenv('CQL_PROCESSES');
            $this->assertSame($most, $this->peak($held), 'as many as there are, and no more');
            $this->assertSame(0, $DB->count_records('local_catquizlab_budget'), 'all given back, nobody left waiting');
            array_map('unlink', glob($this->go . '*'));
        }
    }

    /**
     * The most that were held at the same time.
     *
     * @param float[][] $held Asked, from, to.
     * @return int
     */
    protected function peak(array $held): int {
        return max(array_map(static fn(array $one): int => count(array_filter(
            $held,
            static fn(array $other): bool => $other[1] <= $one[1] && $one[1] < $other[2]
        )), $held));
    }

    /**
     * The holder of the only share is killed: while it is there the share is its own however old it looks, and afterwards it
     * is taken back, said in the log, and the work can be done.
     *
     * @return void
     */
    public function test_a_share_comes_back_from_a_dead_process_and_not_before(): void {
        global $DB;

        putenv('CQL_PROCESSES=1');
        putenv('CQL_HOLD=1');
        $holder = $this->begin('share', 7);
        touch($this->go);
        $this->until(fn(): bool => file_exists($this->go . '.held7'), 'a share held');
        putenv('CQL_PROCESSES');
        putenv('CQL_HOLD');
        $this->figures(['processes' => 1]);
        $DB->set_field('local_catquizlab_budget', 'timechanged', 1);
        $this->assertSame(0, work_budget::reconcile());
        $this->assertSame([false, 'full'], array_slice(array_values(work_budget::take(work_budget::SETUP, 'a')), 0, 2));

        $this->kill($holder);
        $this->until(static fn(): bool => work_budget::reconcile() === 1, 'the share taken back');
        $this->assertSame(1, $DB->count_records('local_catquizlab_runlog', ['event' => local\run_log::SHARE_TAKEN_BACK]));
        $this->assertTrue(work_budget::take(work_budget::SETUP, 'a')['ok']);
    }

    /**
     * Who waits longest comes first; one that comes later does not go before it, and is not kept out by one that has gone.
     * The longest waiting one's task is brought forward when a share is given back.
     *
     * @return void
     */
    public function test_waiting_in_order(): void {
        global $DB;

        $this->figures(['processes' => 1]);
        $this->assertTrue(work_budget::take(work_budget::BULK, 'a')['ok']);
        // Another process would be refused here; this one holds a share, so its further work is part of it.
        $this->assertTrue(work_budget::take(work_budget::SETUP, 'part')['ok']);
        $this->assertSame(1, $DB->count_records('local_catquizlab_budget'));
        work_budget::give(work_budget::BULK, 'a');

        $task = new task\orchestrate_run();
        $task->set_custom_data(['runid' => 0]);
        $task->set_next_run_time(time() + 100);
        $taskid = (int) \core\task\manager::queue_adhoc_task($task);
        $wait = static fn(string $kind, string $object, int $since, int $next, int $taskid = 0): int
            => (int) $DB->insert_record('local_catquizlab_budget', (object) ['kind' => $kind, 'object' => $object,
                'state' => 'waiting', 'slot' => 0, 'checks' => 1, 'taskid' => $taskid, 'nextcheck' => $next, 'runid' => 0,
                'timecreated' => $since, 'timechanged' => $since]);
        $wait(work_budget::SETUP, 'b', time() - 50, time() + 30, $taskid);
        $wait(work_budget::BULK, 'c', time() - 40, time() + 30);
        $turn = work_budget::take(work_budget::BULK, 'late');
        $this->assertSame([false, 'turn'], [$turn['ok'], $turn['reason']]);
        $this->assertFalse(work_budget::take(work_budget::BULK, 'c')['ok'], 'b waits longer, whatever its kind');
        $this->assertTrue(work_budget::take(work_budget::SETUP, 'b')['ok']);
        $DB->set_field('local_catquizlab_budget', 'taskid', $taskid, ['object' => 'c']);
        work_budget::give(work_budget::SETUP, 'b');
        $this->assertLessThanOrEqual(time(), (int) $DB->get_field('task_adhoc', 'nextruntime', ['id' => $taskid]), 'woken');

        // One that does not ask any more holds nobody up for long.
        $DB->set_field('local_catquizlab_budget', 'nextcheck', time() - 1000);
        $this->assertTrue(work_budget::take(work_budget::BULK, 'late')['ok']);
        work_budget::give(work_budget::BULK, 'late');
        $DB->set_field('local_catquizlab_budget', 'nextcheck', time() - 100000);
        work_budget::reconcile();
        $this->assertSame(0, $DB->count_records('local_catquizlab_budget'));
    }

    /**
     * Asked again at growing intervals with an upper bound, not all at the same second.
     *
     * @return void
     */
    public function test_the_intervals(): void {
        $this->figures(['connections' => 0.99]);
        $firsts = [];
        for ($i = 0; $i < 30; $i++) {
            $firsts[] = work_budget::take(work_budget::BULK, 'object' . $i)['retryin'];
        }
        $this->assertGreaterThan(3, count(array_unique($firsts)), 'scattered');
        $this->assertGreaterThanOrEqual(work_budget::FIRST_WAIT, min($firsts));
        for ($i = 0; $i < 12; $i++) {
            $answer = work_budget::take(work_budget::BULK, 'object0');
            $this->assertSame('dbconnections', $answer['reason']);
            $this->assertLessThanOrEqual(1.5 * work_budget::LONGEST_WAIT, $answer['retryin']);
        }
        $this->assertGreaterThanOrEqual(work_budget::LONGEST_WAIT, $answer['retryin']);
        $view = work_budget::view();
        $this->assertSame([30, 13, 'dbconnections'], [$view['waitingtotal'], $view['waiting'][0]['checks'],
            $view['limits']['by']]);
        // The pressure is gone: the first of them is served.
        $this->figures();
        $this->assertTrue(work_budget::take(work_budget::BULK, 'object0')['ok']);
        work_budget::give(work_budget::BULK, 'object0');
    }

    /**
     * A setup without a share is no failure: the run stays scheduled, its task asks again, and it does so whichever way the
     * setup was asked for. Paused, nothing is taken.
     *
     * @return void
     */
    public function test_a_setup_waits_and_does_not_fail(): void {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['status' => registry::STATUS_SCHEDULED]);
        $runid = (int) $run->id;
        $DB->set_field('local_catquizlab_run', 'manifestjson', json_encode(['lifecycle' => ['setupgeneration' => 'g']]), [
            'id' => $runid]);
        $this->figures(['connections' => 0.99]);

        $task = new task\orchestrate_run();
        $task->set_custom_data(['runid' => $runid, 'options' => [], 'generation' => 'g']);
        $this->expectOutputRegex('/waits for its turn/');
        $task->execute();
        $this->assertSame(registry::STATUS_SCHEDULED, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]));
        $row = $DB->get_record('local_catquizlab_budget', ['object' => 'run:' . $runid]);
        $next = $DB->get_record('task_adhoc', ['id' => $row->taskid], '*', MUST_EXIST);
        $this->assertGreaterThan(time(), (int) $next->nextruntime);
        $this->assertSame([1, 'g'], [json_decode($next->customdata)->waits, json_decode($next->customdata)->generation]);

        // From the page: the same, and no second task beside the one that asks again.
        $answer = run_lifecycle::provision_now($runid);
        $this->assertSame([false, true, work_budget::REASON], [$answer['ok'], $answer['later'], $answer['reason']]);
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run']));
        $this->assertSame(registry::STATUS_SCHEDULED, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]));
        $this->assertSame(2, (int) $DB->get_field('local_catquizlab_budget', 'checks', ['object' => 'run:' . $runid]));

        // Stopped meanwhile: the task ends, and does not wait for ever for something nobody wants.
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_CANCELLED, ['id' => $runid]);
        $this->assertSame(run_orchestrator::REASON_STOPPED, run_orchestrator::setup($runid, [], 'g')['reason']);
        $this->assertSame(0, $DB->count_records('local_catquizlab_budget'), 'its place is given up');
    }

    /**
     * Mass work without a share: its task is there once, asks again, and does the work when there is one.
     *
     * @return void
     */
    public function test_a_task_waits_with_its_own_data(): void {
        global $DB;

        $this->figures(['processes' => 1, 'connections' => 0.99]);
        $done = 0;
        $work = static function () use (&$done): void {
            $done++;
        };
        $task = new task\export_run();
        $task->set_custom_data(['runid' => 5, 'formats' => ['csv']]);
        $task->set_id(\core\task\manager::queue_adhoc_task($task));
        $this->expectOutputRegex('/waits for its turn/');
        $this->assertFalse(work_budget::task($task, work_budget::BULK, 5, $work));
        $DB->delete_records('task_adhoc', ['id' => $task->get_id()]);
        // Asked for once more by somebody: it waits already.
        $again = new task\export_run();
        $again->set_custom_data(['runid' => 5, 'formats' => ['csv']]);
        $again->set_id(\core\task\manager::queue_adhoc_task($again));
        $this->assertFalse(work_budget::task($again, work_budget::BULK, 5, $work));
        $DB->delete_records('task_adhoc', ['id' => $again->get_id()]);
        $this->assertSame(1, $DB->count_records('task_adhoc'));
        $this->assertSame(0, $done);

        $this->figures();
        $waiting = \core\task\manager::adhoc_task_from_record($DB->get_record('task_adhoc', []));
        $this->assertTrue(work_budget::task($waiting, work_budget::BULK, 5, $work));
        $this->assertSame([1, 0], [$done, $DB->count_records('local_catquizlab_budget')]);

        // Given back when the work fails.
        try {
            work_budget::task($waiting, work_budget::BULK, 5, static fn() => throw new \moodle_exception('error'));
            $this->fail('the failure is the task\'s');
        } catch (\moodle_exception $e) {
            $this->assertSame(0, $DB->count_records('local_catquizlab_budget'));
        }
    }
}
