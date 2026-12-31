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
require_once(__DIR__ . '/fixtures/mass_packets.php');

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\experiment_stop;
use local_catquizlab\local\mass_chain;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_packets;
use local_catquizlab\local\sitting_packets;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\mass_chain::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\sitting_packets::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\run_packets::class)]
/**
 * Mass work in packets (#219): every record once, whatever its number, whoever dies when, and however often a task comes.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\mass_chain
 * @covers     \local_catquizlab\local\sitting_packets
 * @covers     \local_catquizlab\local\run_packets
 */
final class mass_chain_test extends \advanced_testcase {
    use mass_packets;
    use other_processes;

    /** @var int The run. */
    protected $runid = 0;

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
        mass_chain::$limit = 3;
        $this->runid = (int) $this->getDataGenerator()->get_plugin_generator('local_catquizlab')
            ->create_run(['status' => registry::STATUS_FINISHED])->id;
    }

    /**
     * What the other processes wrote is restored too.
     *
     * @return void
     */
    protected function tearDown(): void {
        mass_chain::$limit = null;
        mass_chain::$step = null;
        local\run_orchestrator::$people = null;
        local\purger::$people = null;
        $this->end_processes();
        parent::tearDown();
    }

    /**
     * Failed sittings, each with an error of its own.
     *
     * @param int $count How many.
     * @param int $status Their status.
     * @return int[]
     */
    protected function sittings(int $count, int $status = attempt_scheduler::STATUS_FAILED): array {
        global $DB;

        $ids = [];
        for ($i = 1; $i <= $count; $i++) {
            $ids[] = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $this->runid, 'personid' => $i,
                'status' => $status, 'tries' => 3, 'lasterror' => 'error of sitting ' . $i, 'timecreated' => $i,
                'timemodified' => 1]);
        }

        return $ids;
    }

    /**
     * Every sitting put back exactly once, with its own diagnosis in its history.
     *
     * @param int[] $ids The sittings.
     * @return void
     */
    protected function assert_each_once(array $ids): void {
        global $DB;

        $rows = $DB->get_records('local_catquizlab_attempt', ['runid' => $this->runid], 'id', 'id, status, tries, lasterror');
        $this->assertSame($ids, array_map('intval', array_keys($rows)), 'none lost, none added');
        foreach ($rows as $row) {
            $now = [(int) $row->status, (int) $row->tries, $row->lasterror];
            $this->assertSame([attempt_scheduler::STATUS_QUEUED, 0, null], $now);
        }
        $said = $DB->get_records('local_catquizlab_attemptlog', ['runid' => $this->runid,
            'outcome' => attempt_history::REQUEUED], 'attemptid', 'id, attemptid, detail, tryno');
        $this->assertSame($ids, array_map(static fn($r): int => (int) $r->attemptid, array_values($said)), 'one line each');
        foreach (array_values($said) as $n => $line) {
            $this->assertSame(['error of sitting ' . ($n + 1), 3], [$line->detail, (int) $line->tryno]);
        }
    }

    /**
     * None, one, a packet, one more than a packet, several packets.
     *
     * @return void
     */
    public function test_whatever_the_number(): void {
        global $DB;

        foreach ([0, 1, 2, 3, 4, 10] as $count) {
            $DB->delete_records('local_catquizlab_attempt');
            $DB->delete_records('local_catquizlab_attemptlog');
            $DB->delete_records('local_catquizlab_chain');
            $ids = $this->sittings($count);
            $this->assertSame($count, run_lifecycle::requeue_failed($this->runid));
            $chain = $DB->get_record('local_catquizlab_chain', []);
            if ($count < 3) {
                $this->assertFalse($chain, 'one packet: nothing to remember');
            } else {
                $this->assertSame([1, 3, $count, mass_chain::RUNNING], [(int) $chain->packet, (int) $chain->done,
                    (int) $chain->total, $chain->state]);
                $this->assertTrue(mass_chain::open_for_run($this->runid));
                $this->assertSame(intdiv($count, 3), $this->do_packets());
                $chain = $DB->get_record('local_catquizlab_chain', []);
                $this->assertSame([$count, mass_chain::DONE], [(int) $chain->done, $chain->state]);
                $this->assertGreaterThan(0, $chain->maxqueries);
            }
            $this->assertFalse(mass_chain::open_for_run($this->runid));
            $this->assert_each_once($ids);
        }
    }

    /**
     * The process of the second packet is killed: before its commit, after it, and before and after the next task is queued.
     * The next tick goes on, and every sitting is put back once.
     *
     * @return void
     */
    public function test_a_process_killed_at_every_step(): void {
        global $DB;

        foreach (['worked', 'committed', 'queued'] as $die) {
            foreach (['local_catquizlab_attempt', 'local_catquizlab_attemptlog', 'local_catquizlab_chain', 'task_adhoc'] as $t) {
                $DB->delete_records($t);
            }
            $ids = $this->sittings(10);
            run_lifecycle::requeue_failed($this->runid);
            $chain = $DB->get_record('local_catquizlab_chain', []);
            putenv('CQL_DIE=' . $die);
            putenv('CQL_PACKET=1');
            $which = $this->begin('packet', (int) $chain->id);
            touch($this->go);
            $this->until(fn(): bool => file_exists($this->go . '.dead'), 'killed at ' . $die);
            $this->until(fn(): bool => !proc_get_status($this->processes[$which][0])['running'], 'gone');
            $this->kill($which);
            putenv('CQL_DIE');
            putenv('CQL_PACKET');
            $chain = $DB->get_record('local_catquizlab_chain', []);
            $this->assertSame($die === 'worked' ? [1, 3] : [2, 6], [(int) $chain->packet, (int) $chain->done], $die);
            $this->assertSame((int) $chain->done, $DB->count_records('local_catquizlab_attemptlog'), 'as far as the cursor');
            // What Moodle does with the killed task's row: it is still there and comes again.
            if ($die === 'committed') {
                $DB->delete_records('task_adhoc');
                $this->assertSame(0, mass_chain::close_gaps(), 'not while it may still be at it');
                $DB->set_field('local_catquizlab_chain', 'timechanged', time() - 100);
                $this->assertSame(1, mass_chain::close_gaps());
                $this->assertSame(0, mass_chain::close_gaps(), 'once');
            }
            $this->do_packets();
            $this->assertSame(mass_chain::DONE, $DB->get_field('local_catquizlab_chain', 'state', []));
            $this->assert_each_once($ids);
            array_map('unlink', glob($this->go . '*'));
        }
    }

    /**
     * The same packet in four processes at once, and an old one after all: done once.
     *
     * @return void
     */
    public function test_a_packet_delivered_more_than_once(): void {
        global $DB;

        $ids = $this->sittings(10);
        run_lifecycle::requeue_failed($this->runid);
        $chainid = (int) $DB->get_field('local_catquizlab_chain', 'id', []);
        putenv('CQL_PACKET=1');
        $started = [];
        for ($i = 0; $i < 4; $i++) {
            $started[] = $this->begin('packet', $chainid);
        }
        usleep(500000);
        touch($this->go);
        $results = array_map(fn(int $which): string => (string) ($this->answer($which)['result'] ?? 'none'), $started);
        putenv('CQL_PACKET');
        sort($results);
        $this->assertSame(['more', 'stale', 'stale', 'stale'], $results);
        $this->assertSame(1, $DB->count_records_select('task_adhoc', $DB->sql_like('customdata', '?'), ['%"packet":2,%']));
        $this->do_packets();
        $this->assertSame('stale', mass_chain::work($chainid, 1));
        $this->assertSame('stale', mass_chain::work($chainid, 9));
        $this->assert_each_once($ids);
    }

    /**
     * The work asked for again while it is under way: the new occasion takes over, the old one's task does nothing, and no
     * sitting is put back twice.
     *
     * @return void
     */
    public function test_another_occasion_takes_over(): void {
        global $DB;

        $ids = $this->sittings(10);
        run_lifecycle::requeue_failed($this->runid);
        $old = (int) $DB->get_field('local_catquizlab_chain', 'id', []);
        $this->assertSame(7, run_lifecycle::requeue_failed($this->runid), 'what was left');
        $this->assertSame(mass_chain::SUPERSEDED, $DB->get_field('local_catquizlab_chain', 'state', ['id' => $old]));
        $this->assertSame('stale', mass_chain::work($old, 1));
        $this->do_packets();
        $this->assert_each_once($ids);
    }

    /**
     * A packet that fails is tried again from the same place, later each time, and is never skipped; in the end the chain
     * stands still with the reason, and goes on when somebody says so.
     *
     * @return void
     */
    public function test_a_failing_packet_is_not_skipped(): void {
        global $DB;

        $ids = $this->sittings(7);
        run_lifecycle::requeue_failed($this->runid);
        $chainid = (int) $DB->get_field('local_catquizlab_chain', 'id', []);
        mass_chain::$step = static function (string $name): void {
            if ($name === 'worked') {
                throw new \moodle_exception('error', '', '', null, 'broken');
            }
        };
        $last = 0;
        for ($try = 1; $try <= mass_chain::TRIES; $try++) {
            $this->assertSame('failed', mass_chain::work($chainid, 1));
            $chain = $DB->get_record('local_catquizlab_chain', ['id' => $chainid]);
            $this->assertSame([1, 3, $try], [(int) $chain->packet, (int) $chain->done, (int) $chain->tries]);
            if ($try < mass_chain::TRIES) {
                $due = (int) $DB->get_field('task_adhoc', 'nextruntime', ['id' => $chain->taskid]) - time();
                $this->assertGreaterThan($last, $due);
                $last = $due;
            }
        }
        $this->assertSame(mass_chain::FAILED, $chain->state);
        $this->assertNotSame('', (string) $chain->error);
        $this->assertSame(4, $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_FAILED]));
        $this->assertTrue(mass_chain::open_for_run($this->runid), 'the run is not taken for finished');
        $this->assertNull(run_lifecycle::attempt_finished($this->runid));
        $this->assertSame([$chainid, 'failed', 3, 7], [($v = mass_chain::view()[0])['id'], $v['state'], $v['done'], $v['total']]);
        $DB->delete_records('task_adhoc');
        $DB->set_field('local_catquizlab_chain', 'timechanged', 1);
        $this->assertSame(0, mass_chain::close_gaps(), 'a person decides');

        mass_chain::$step = null;
        $this->assertTrue(mass_chain::go_on($chainid));
        $this->assertFalse(mass_chain::go_on($chainid));
        $this->do_packets();
        $this->assert_each_once($ids);
    }

    /**
     * The database reads and writes of a packet do not depend on how many sittings are in it.
     *
     * @return void
     */
    public function test_the_queries_of_a_packet(): void {
        global $DB;

        $queries = [];
        // The first one fills Moodle's caches and does not count.
        foreach ([1, 1, 100] as $count) {
            $DB->delete_records('local_catquizlab_attempt');
            $this->sittings($count);
            mass_chain::$limit = 500;
            $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_FINISHED, ['id' => $this->runid]);
            $reads = $DB->perf_get_reads();
            $writes = $DB->perf_get_writes();
            run_lifecycle::requeue_failed($this->runid);
            $queries[$count] = [$DB->perf_get_reads() - $reads, $DB->perf_get_writes() - $writes];
        }
        $this->assertSame($queries[1][0], $queries[100][0], 'reads');
        // The history lines go in as Moodle writes many rows: a statement for every so many of them.
        $this->assertLessThanOrEqual($queries[1][1] + 5, $queries[100][1], 'writes');
    }

    /**
     * A stop holds from its own commit on, before the waiting sittings are closed; closing them goes on while everything
     * stands still, and leaves alone a run that was resumed meanwhile.
     *
     * @return void
     */
    public function test_a_stop_is_in_force_before_its_packets_are_done(): void {
        global $DB;

        $this->sittings(8, attempt_scheduler::STATUS_QUEUED);
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_CANCELLED, ['id' => $this->runid]);
        $this->assertSame(['queued' => 8, 'running' => 0], experiment_stop::close_sittings([$this->runid]));
        $this->assertSame(5, $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_QUEUED]));
        $this->assertFalse(run_lifecycle::is_runnable($this->runid), 'nothing of it is handed out');
        // Paused: this work is done nevertheless.
        set_config('globalcontrol', json_encode(['mode' => 'stopped', 'seq' => 3, 'opid' => 0]), 'local_catquizlab');
        $this->do_packets();
        $this->assertSame(8, $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_CANCELLED]));
        $this->assertSame(8, $DB->count_records('local_catquizlab_attemptlog', ['outcome' => attempt_history::CANCELLED,
            'reasoncode' => experiment_stop::REASON]));

        // Putting sittings back is new work: it waits, parked once however often it is looked at, and goes on afterwards.
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_FAILED, []);
        mass_chain::begin(sitting_packets::REQUEUE, 'run:' . $this->runid, 'x', ['runids' => [$this->runid]], $this->runid, 8);
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_READY, ['id' => $this->runid]);
        ob_start();
        $this->runAdhocTasks('\\local_catquizlab\\task\\work_packet');
        ob_end_clean();
        $DB->set_field('local_catquizlab_chain', 'timechanged', 1);
        $this->assertSame(0, mass_chain::close_gaps());
        $task = $DB->get_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\work_packet']);
        $this->assertCount(1, $task);
        $this->assertSame(local\global_control::PARKED, (int) reset($task)->nextruntime);
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 4, 'opid' => 0]), 'local_catquizlab');
        $this->do_packets();
        $this->assertSame(8, $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_QUEUED]));

        // Closing that comes late, when the run has been resumed.
        $of = ['runids' => [$this->runid]];
        $chain = mass_chain::begin(sitting_packets::CLOSE, 'run:' . $this->runid, 'y', $of, $this->runid, 8);
        $this->assertSame(mass_chain::RUNNING, $chain->state);
        $this->do_packets();
        $this->assertSame(5, $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_QUEUED]));
    }

    /**
     * Many runs started or released: a packet at once, the rest in the background, each run once.
     *
     * @return void
     */
    public function test_many_runs(): void {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $experimentid = (int) $generator->create_experiment()->id;
        $runs = [];
        for ($i = 0; $i < 8; $i++) {
            $runs[] = (int) $generator->create_run(['experimentid' => $experimentid, 'status' => registry::STATUS_DRAFT])->id;
        }
        $answer = run_lifecycle::start_drafts($experimentid);
        $this->assertSame([3, 5], [$answer['started'] + $answer['blocked'], $answer['later']]);
        $this->do_packets();
        $chain = $DB->get_record('local_catquizlab_chain', ['phase' => run_packets::START_DRAFTS]);
        $carry = json_decode($chain->carry, true);
        $this->assertSame([8, mass_chain::DONE, 8], [(int) $chain->done, $chain->state,
            ($carry['started'] ?? 0) + ($carry['blocked'] ?? 0)]);

        foreach ($runs as $runid) {
            $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_RUNNING, ['id' => $runid]);
            run_lifecycle::set_paused($runid, true, local\circuit_breaker::PAUSE_REASON . ':x');
        }
        mass_chain::begin(run_packets::RELEASE_HELD, 'site', '', [], 0, 8, 'runs');
        $this->do_packets();
        $chain = $DB->get_record('local_catquizlab_chain', ['phase' => run_packets::RELEASE_HELD]);
        $this->assertSame([8, mass_chain::DONE], [(int) $chain->done, $chain->state]);
    }

    /**
     * An experiment deleted packet by packet: one run after the other, a run's accounts in parts, nobody else's touched; a
     * deletion whose process died goes on.
     *
     * @return void
     */
    public function test_a_deletion_in_packets(): void {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $experimentid = (int) $generator->create_experiment()->id;
        $other = $this->getDataGenerator()->create_user(['username' => 'somebody_else']);
        $accounts = [];
        for ($r = 0; $r < 2; $r++) {
            $runid = (int) $generator->create_run(['experimentid' => $experimentid, 'status' => registry::STATUS_FINISHED])->id;
            for ($i = 0; $i < 5; $i++) {
                $user = $this->getDataGenerator()->create_user(['username' => "catlab_r{$runid}_{$i}"]);
                $generator->create_person(['runid' => $runid, 'moodleuserid' => $user->id]);
                $accounts[] = (int) $user->id;
            }
            $generator->create_person(['runid' => $runid, 'moodleuserid' => $other->id]);
        }
        local\purger::$people = 2;
        $this->assertTrue(task\delete_experiment::queue($experimentid, true)['ok']);
        $class = '\\local_catquizlab\\task\\delete_experiment';
        $live = [];
        for ($packet = 1; $packet < 20 && $DB->record_exists('local_catquizlab_experiment', ['id' => $experimentid]); $packet++) {
            if ($packet === 2) {
                // Its process died after the commit of a packet, and its task with it.
                $DB->delete_records('task_adhoc', ['classname' => $class]);
                $this->assertSame(0, task\delete_experiment::close_gaps(), 'not at once');
                $DB->set_field('local_catquizlab_experiment', 'timedeleting', time() - 1000, ['id' => $experimentid]);
                $this->assertSame(1, task\delete_experiment::close_gaps());
                $this->assertTrue(json_decode($DB->get_field('task_adhoc', 'customdata', ['classname' => $class]))->deep);
            }
            ob_start();
            $this->runAdhocTasks($class);
            ob_end_clean();
            [$insql, $params] = $DB->get_in_or_equal($accounts);
            $live[] = $DB->count_records_select('user', "id {$insql} AND deleted = 0", $params);
        }
        $this->assertSame([8, 6, 5, 3, 1, 0], $live, 'two at a time');
        $this->assertSame(0, $DB->count_records('local_catquizlab_run', ['experimentid' => $experimentid]));
        $this->assertSame(0, (int) $DB->get_field('user', 'deleted', ['id' => $other->id]));
    }
}
