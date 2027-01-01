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

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\global_control;
use local_catquizlab\local\incomplete_recovery;
use local_catquizlab\local\mass_chain;
use local_catquizlab\local\registry;
use local_catquizlab\local\repair_plan;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\worker_registry;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/incomplete_world.php');
require_once(__DIR__ . '/fixtures/mass_packets.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\incomplete_recovery::class)]
/**
 * Putting incomplete sittings back: exactly those that were shown, each only as it was shown (#221), in packets (#219).
 *
 * @package    local_catquizlab
 * @copyright  2027 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\incomplete_recovery
 */
final class incomplete_recovery_test extends \advanced_testcase {
    use incomplete_world;
    use mass_packets;

    /**
     * A run with sittings of every kind.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->incomplete_run();
    }

    /**
     * No hooks are left.
     *
     * @return void
     */
    protected function tearDown(): void {
        mass_chain::$limit = null;
        incomplete_recovery::$step = null;
        parent::tearDown();
    }

    /**
     * Confirm what is shown now.
     *
     * @param string $shown What was shown; now by default.
     * @param string $batch The confirmation.
     * @return mixed[]
     */
    protected function confirm(string $shown = '', string $batch = ''): array {
        $shown = $shown !== '' ? $shown : repair_plan::finding('requeueincomplete', $this->runid)['shown'];

        return repair_plan::confirm_incomplete($this->runid, $shown, $batch !== '' ? $batch : random_string(20));
    }

    /**
     * What is shown, what is done, what stays: four put back, one of them by its due time alone, nothing else touched.
     *
     * @return void
     */
    public function test_what_was_shown_is_done(): void {
        global $DB;

        $plan = repair_plan::finding('requeueincomplete', $this->runid);
        $this->assertSame(4, $plan['affected']);
        $this->assertSame(
            array_map(static fn(int $id): string => '#' . $id, array_values(array_slice($this->is, 0, 4))),
            $plan['objects']
        );
        $this->assertSame([['n' => 1, 'why' => incomplete_recovery::why(incomplete_recovery::UNPROVEN)]], $plan['left']);
        $others = [$this->is['silent'], $this->is['played'], $this->is['collected']];
        $before = $this->stand($others);

        $done = $this->confirm($plan['shown'], $plan['params']['batch']);
        $this->assertSame([true, ''], [$done['ok'], $done['reason']]);
        $became = incomplete_recovery::outcome($this->runid, $done['batch']);
        $this->assertEquals(['requeued' => 2, 'released' => 1, 'hurried' => 1], $became['changed']);
        $this->assertSame([[], 0], [$became['left'], $became['waiting']]);

        $this->assertEquals($before, $this->stand($others), 'untouched, with their history');
        foreach (['failed', 'second', 'delayed', 'ended'] as $which) {
            $row = $DB->get_record('local_catquizlab_attempt', ['id' => $this->is[$which]]);
            $this->assertSame([attempt_scheduler::STATUS_QUEUED, 0, ''], [(int) $row->status, (int) $row->nextruntime,
                (string) $row->leaseowner], $which);
            $this->assertSame($which === 'delayed' ? 0 : 1, $this->put_back((int) $row->id), $which);
        }
        // The lost execution is on record before the sitting goes back, as when the automatic recovery finds it.
        $this->assertSame(['started', 'failed', 'requeued'], array_values($DB->get_fieldset_select(
            'local_catquizlab_attemptlog',
            'outcome',
            'attemptid = ? ORDER BY id',
            [$this->is['ended']]
        )));
        // Said on the plan from now on.
        $this->assertStringContainsString(
            incomplete_recovery::in_words($became),
            repair_plan::finding('requeueincomplete', $this->runid)['last']
        );
    }

    /**
     * The same confirmation again is answered with what it did; the plan seen before is not confirmed twice; another person's
     * is not confirmed at all.
     *
     * @return void
     */
    public function test_once_and_by_who_saw_it(): void {
        global $DB;

        $plan = repair_plan::finding('requeueincomplete', $this->runid);
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame('changed', $this->confirm($plan['shown'], $plan['params']['batch'])['reason']);
        $this->setAdminUser();
        $this->assertSame('no-batch', repair_plan::confirm_incomplete($this->runid, $plan['shown'], 'x')['reason']);
        $this->assertSame('changed', repair_plan::confirm_incomplete($this->runid, '', random_string(20))['reason']);
        $this->assertSame(0, $DB->count_records('local_catquizlab_recovery'));

        $this->assertTrue($this->confirm($plan['shown'], $plan['params']['batch'])['ok']);
        $after = $this->stand();
        $again = $this->confirm($plan['shown'], $plan['params']['batch']);
        $this->assertSame([true, 'already'], [$again['ok'], $again['reason']]);
        $this->assertSame('changed', $this->confirm($plan['shown'])['reason'], 'with another token');
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame('no-batch', $this->confirm($plan['shown'], $plan['params']['batch'])['reason'], 'nor by its token');
        $this->assertEquals($after, $this->stand());
    }

    /**
     * One more, one less, or one that is another one now: nothing is done, it is shown again.
     *
     * @return void
     */
    public function test_another_selection_is_not_confirmed(): void {
        global $DB;

        foreach (
            [
                'one more' => ['played', ['status' => attempt_scheduler::STATUS_FAILED]],
                'one less' => ['second', ['status' => attempt_scheduler::STATUS_COLLECTED]],
                'another execution' => ['failed', ['executionid' => 1]],
                'another lease' => ['ended', ['leaseexpires' => time() - 1]],
                'another error' => ['failed', ['lasterror' => 'stopped by somebody']],
            ] as $what => [$which, $fields]
        ) {
            $shown = repair_plan::finding('requeueincomplete', $this->runid)['shown'];
            $DB->update_record('local_catquizlab_attempt', (object) ($fields + ['id' => $this->is[$which]]));
            $before = $this->stand();
            $this->assertSame('changed', $this->confirm($shown)['reason'], $what);
            $this->assertEquals($before, $this->stand(), $what);
        }
        $this->assertSame(0, $DB->count_records('local_catquizlab_recovery'));
        $this->assertSame(0, $DB->count_records('local_catquizlab_chain'));
    }

    /**
     * A sitting the engine has completed is collected, not played again.
     *
     * @return void
     */
    public function test_one_the_engine_has_finished(): void {
        $this->world_engine($this->is['ended']);
        $done = $this->confirm();
        $this->assertSame(1, incomplete_recovery::outcome($this->runid, $done['batch'])['changed']['collected']);
        $this->assertSame(0, $this->put_back($this->is['ended']));
        $this->assertContains($this->state_of('ended'), [attempt_scheduler::STATUS_COLLECTED,
            attempt_scheduler::STATUS_TRACEPENDING]);
    }

    /**
     * What counts as the end of a worker: that process, and an end somebody has seen. Time alone is none.
     *
     * @return void
     */
    public function test_when_a_worker_has_ended(): void {
        global $DB;

        $offered = function (): bool {
            $plan = repair_plan::finding('requeueincomplete', $this->runid);

            return in_array('#' . $this->is['ended'], $plan['objects'], true);
        };
        $set = static fn(array $fields): bool => $DB->update_record('local_catquizlab_worker', (object) ($fields + [
            'id' => $DB->get_field('local_catquizlab_worker', 'id', ['workerid' => 'ended'])]));
        $this->assertTrue($offered());
        $set(['status' => worker_registry::STATUS_STOPPED, 'workerstate' => 'stopped']);
        $this->assertTrue($offered(), 'it said so');
        $set(['timestarted' => time()]);
        $this->assertFalse($offered(), 'the process after it says nothing about it');
        $set(['timestarted' => time() - 900, 'status' => worker_registry::STATUS_RUNNING, 'workerstate' => 'playing',
            'heartbeat' => time() - 90000]);
        $this->assertFalse($offered(), 'silent for a day, and no more');
        $set(['hostname' => worker_registry::host(), 'pid' => getmypid()]);
        $this->assertFalse($offered(), 'its process is here');
        if (function_exists('posix_kill')) {
            $set(['pid' => 2 ** 22 + 1]);
            $this->assertTrue($offered(), 'its process is gone from this host');
        }
        $DB->delete_records('local_catquizlab_worker', ['workerid' => 'ended']);
        $this->assertFalse($offered(), 'nobody knows of it');
    }

    /**
     * A run that was stopped, and a stop of everything: nothing is put back.
     *
     * @return void
     */
    public function test_nothing_under_a_stop(): void {
        global $DB;

        $shown = repair_plan::finding('requeueincomplete', $this->runid)['shown'];
        $before = $this->stand();
        set_config('globalcontrol', json_encode(['mode' => 'stopped', 'seq' => 1, 'opid' => 0]), 'local_catquizlab');
        $this->assertNotSame('', repair_plan::finding('requeueincomplete', $this->runid)['refused']);
        $this->assertSame(global_control::hold_reason(), $this->confirm($shown)['reason']);
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 2, 'opid' => 0]), 'local_catquizlab');
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_CANCELLED, ['id' => $this->runid]);
        $plan = repair_plan::finding('requeueincomplete', $this->runid);
        $this->assertSame([0, 5], [$plan['affected'], $plan['left'][0]['n']]);
        $this->assertSame('changed', $this->confirm($shown)['reason']);

        // Stopped after the confirmation was checked: what was confirmed is left, and says why.
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_RUNNING, ['id' => $this->runid]);
        incomplete_recovery::$step = function (string $name) use ($DB): void {
            if ($name === 'shown') {
                $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_CANCELLED, ['id' => $this->runid]);
            }
        };
        $done = $this->confirm();
        $became = incomplete_recovery::outcome($this->runid, $done['batch']);
        $this->assertSame([[], ['stopped' => 4], 0], [$became['changed'], $became['left'], $became['waiting']]);
        $this->assertEquals($before, $this->stand());
    }

    /**
     * A pause between the packets: the next one waits, and goes on with the same sittings.
     *
     * @return void
     */
    public function test_a_pause_between_packets(): void {
        mass_chain::$limit = 2;
        $done = $this->confirm();
        $this->assertSame(2, incomplete_recovery::outcome($this->runid, $done['batch'])['waiting']);
        $this->assertTrue(incomplete_recovery::waiting($this->runid));
        $this->assertNull(run_lifecycle::attempt_finished($this->runid));
        $this->assertSame([['n' => 1, 'why' => incomplete_recovery::why(incomplete_recovery::UNPROVEN)],
            ['n' => 2, 'why' => incomplete_recovery::why(incomplete_recovery::WAITING)]], repair_plan::finding(
                'requeueincomplete',
                $this->runid
            )['left'], 'not offered twice');
        set_config('globalcontrol', json_encode(['mode' => 'paused', 'seq' => 1, 'opid' => 0]), 'local_catquizlab');
        $chain = (object) ['runid' => $this->runid, 'lastid' => 0, 'total' => 4, 'done' => 2];
        $this->assertSame(['lastid' => 0, 'done' => 0, 'more' => true], incomplete_recovery::packet($chain, 2));
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 2, 'opid' => 0]), 'local_catquizlab');
        $this->do_packets();
        $became = incomplete_recovery::outcome($this->runid, $done['batch']);
        $this->assertEquals([['requeued' => 2, 'released' => 1, 'hurried' => 1], 0], [$became['changed'], $became['waiting']]);
    }

    /**
     * One, a packet, one more, and several packets: shown and done with the same number of reads per packet, each once (#219).
     *
     * @return void
     */
    public function test_packets_whatever_the_number(): void {
        global $DB;

        $reads = [];
        foreach ([1, incomplete_recovery::LIMIT, incomplete_recovery::LIMIT + 1, 1200] as $count) {
            $DB->delete_records('local_catquizlab_attempt', ['runid' => $this->runid]);
            $DB->delete_records('local_catquizlab_recovery', ['runid' => $this->runid]);
            $rows = [];
            for ($i = 0; $i < $count; $i++) {
                $rows[] = (object) ['runid' => $this->runid, 'personid' => $i + 1, 'status' => attempt_scheduler::STATUS_FAILED,
                    'tries' => 3, 'lasterror' => 'net::ERR_TIMED_OUT', 'timecreated' => time(), 'timemodified' => time()];
            }
            $DB->insert_records('local_catquizlab_attempt', $rows);
            $before = $DB->perf_get_reads();
            $plan = repair_plan::finding('requeueincomplete', $this->runid);
            $reads[$count] = $DB->perf_get_reads() - $before;
            $this->assertSame($count, $plan['affected']);
            $done = $this->confirm($plan['shown']);
            $became = incomplete_recovery::outcome($this->runid, $done['batch']);
            $this->assertSame(min($count, incomplete_recovery::LIMIT), $became['changed']['requeued'], 'the page does one packet');
            $this->assertSame(max(0, $count - incomplete_recovery::LIMIT), $became['waiting']);
            $this->do_packets();
            $this->assertSame(['requeued' => $count], incomplete_recovery::outcome($this->runid, $done['batch'])['changed']);
            $this->assertSame($count, (int) $DB->count_records_sql(
                'SELECT COUNT(DISTINCT l.attemptid) FROM {local_catquizlab_attemptlog} l
                   JOIN {local_catquizlab_attempt} a ON a.id = l.attemptid WHERE a.runid = ? AND l.outcome = ?',
                [$this->runid, 'requeued']
            ));
            $this->assertSame($count, (int) $DB->count_records_sql(
                'SELECT COUNT(1) FROM {local_catquizlab_attemptlog} l
                   JOIN {local_catquizlab_attempt} a ON a.id = l.attemptid WHERE a.runid = ? AND l.outcome = ?',
                [$this->runid, 'requeued']
            ), 'once each');
        }
        $this->assertLessThanOrEqual($reads[1] + 1, $reads[incomplete_recovery::LIMIT], json_encode($reads));
        $this->assertLessThanOrEqual(3 * $reads[1], $reads[1200], json_encode($reads));
    }

    /**
     * More than one confirmation takes: the rest is counted and named, and comes with the next one.
     *
     * @return void
     */
    public function test_more_than_one_confirmation_takes(): void {
        global $DB;

        $rows = [];
        for ($i = 0; $i < incomplete_recovery::MOST + 700; $i++) {
            $rows[] = (object) ['runid' => $this->runid, 'personid' => $i + 1, 'status' => attempt_scheduler::STATUS_FAILED,
                'tries' => 3, 'timecreated' => time(), 'timemodified' => time()];
        }
        $DB->insert_records('local_catquizlab_attempt', $rows);
        $plan = repair_plan::finding('requeueincomplete', $this->runid);
        $this->assertSame(incomplete_recovery::MOST, $plan['affected']);
        $this->assertSame(704, array_column($plan['left'], 'n', 'why')[incomplete_recovery::why(incomplete_recovery::BEYOND)]);
    }

    /**
     * The futile retries of many sittings in one read are those of each on its own.
     *
     * @return void
     */
    public function test_futile_retries_of_many(): void {
        global $DB;

        $history = ['failed' => 'FRFRFRF', 'second' => 'FRFCRF', 'delayed' => '', 'ended' => 'RRFF'];
        foreach ($history as $which => $story) {
            foreach (str_split($story) as $letter) {
                $outcome = ['F' => 'failed', 'R' => 'requeued', 'C' => 'collected'][$letter] ?? null;
                $outcome === null ?: $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $this->is[$which],
                    'runid' => $this->runid, 'outcome' => $outcome, 'timecreated' => time()]);
            }
        }
        $ids = array_intersect_key($this->is, $history);
        $reads = $DB->perf_get_reads();
        $this->assertSame([$ids['failed'] => 3, $ids['second'] => 1, $ids['ended'] => 1], local\attempt_history::futile_retries_of(
            array_values($ids)
        ));
        $many = $DB->perf_get_reads() - $reads;
        $this->assertSame(3, local\attempt_history::futile_retries($ids['failed']));
        $this->assertSame(2 * $many, $DB->perf_get_reads() - $reads, 'as many reads for one as for all');
        $plan = repair_plan::finding('requeueincomplete', $this->runid);
        $this->assertSame(3, $plan['affected']);
        $this->assertContains(['n' => 1, 'why' => incomplete_recovery::why(incomplete_recovery::FUTILE)], $plan['left']);
    }
}
