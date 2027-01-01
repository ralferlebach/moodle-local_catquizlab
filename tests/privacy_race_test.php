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

use core_privacy\local\request\approved_contextlist;
use local_catquizlab\external\job_complete;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\lease_fence;
use local_catquizlab\local\registry;
use local_catquizlab\local\sitting_lock;
use local_catquizlab\local\sitting_packets;
use local_catquizlab\privacy\provider;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/cross_process.php');
require_once(__DIR__ . '/fixtures/remeasure_world.php');
require_once(__DIR__ . '/fixtures/other_processes.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\privacy\provider::class)]
/**
 * A data request about an account while its sittings are played and reported by other processes (#206 AK03, DoD01).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\privacy\provider
 */
final class privacy_race_test extends \advanced_testcase {
    use other_processes;
    use remeasure_world;

    /** @var \stdClass A real account, linked to every simulated person of the run but the last. */
    protected \stdClass $someone;

    /** @var int[] The sittings: four being played, two waiting, one whose trace is due, one a stop had cancelled, two results. */
    protected array $sittings = [];

    /** @var int The run. */
    protected int $runid = 0;

    /**
     * A committed run in the middle of its execution.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->leave_transaction();
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
        $this->setAdminUser();
        $world = $this->world();
        $this->runid = $world['runs'][0];
        $this->sittings = $this->ended($this->runid, array_merge(array_fill(0, 4, 'timeout'), ['open', 'open', 'timeout',
            'cancelled', 'regular', 'regular']), registry::STATUS_RUNNING);
        $this->someone = $this->getDataGenerator()->create_user();
        $last = (int) $DB->get_field('local_catquizlab_attempt', 'personid', ['id' => $this->sittings[9]]);
        $DB->set_field_select('local_catquizlab_person', 'moodleuserid', $this->someone->id, 'runid = ? AND id <> ?', [
            $this->runid, $last]);
        foreach (array_slice($this->sittings, 0, 4) as $i => $id) {
            $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'tries' => 1, 'tracejson' => null,
                'digestjson' => null, 'completionjson' => null, 'status' => attempt_scheduler::STATUS_RUNNING,
                'leaseowner' => 'worker' . $i, 'leaseexpires' => time() + 600]);
        }
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $this->sittings[6], 'tracejson' => null,
            'digestjson' => null, 'completionjson' => null, 'status' => attempt_scheduler::STATUS_TRACEPENDING]);
        $DB->insert_record('local_catquizlab_snapshot', (object) ['entrykey' => str_repeat('a', 64), 'runid' => $this->runid,
            'name' => 'facts', 'revision' => 'r', 'checksum' => 'c', 'payload' => 'x']);
    }

    /**
     * What the other processes wrote is restored too.
     *
     * @return void
     */
    protected function tearDown(): void {
        sitting_lock::$maxwait = null;
        $this->end_processes();
        parent::tearDown();
    }

    /**
     * How many persons still have the account.
     *
     * @return int
     */
    protected function linked(): int {
        global $DB;

        return $DB->count_records('local_catquizlab_person', ['moodleuserid' => $this->someone->id]);
    }

    /**
     * After a request: nothing is played or waits without an account, nothing refers to what is not there, the results stay.
     *
     * @param mixed[] $results The two results as they were.
     * @param mixed[] $people The persons as they were, without their accounts.
     * @return void
     */
    protected function assert_consistent(array $results, array $people): void {
        global $DB;

        $this->assertSame(0, $this->linked());
        $this->assertEquals($people, $this->people());
        foreach (array_slice($this->sittings, 0, 8) as $id) {
            $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $id]);
            $this->assertSame(
                [attempt_scheduler::STATUS_CANCELLED, sitting_packets::UNLINKED, null, null],
                [(int) $sitting->status, $sitting->lasterror, $sitting->leaseowner, $sitting->tracejson],
                'sitting ' . $id
            );
        }
        foreach ($results as $id => $was) {
            $this->assertEquals($was, $DB->get_record('local_catquizlab_attempt', ['id' => $id]));
        }
        foreach (
            [
                'a sitting without its person' => 'FROM {local_catquizlab_attempt} a
                    LEFT JOIN {local_catquizlab_person} p ON p.id = a.personid WHERE p.id IS NULL',
                'a claim of a twin without its person' => 'FROM {local_catquizlab_twinclaim} t
                    LEFT JOIN {local_catquizlab_person} p ON p.id = t.personid WHERE p.id IS NULL',
                'an event without its sitting' => 'FROM {local_catquizlab_attemptlog} l
                    LEFT JOIN {local_catquizlab_attempt} a ON a.id = l.attemptid WHERE a.id IS NULL',
            ] as $what => $sql
        ) {
            $this->assertSame(0, $DB->count_records_sql('SELECT COUNT(1) ' . $sql), $what);
        }
        $this->assertSame(0, $DB->count_records('local_catquizlab_snapshot', ['runid' => $this->runid]));
        $this->assertCount(0, provider::get_contexts_for_userid((int) $this->someone->id));
    }

    /**
     * The persons without their accounts: identity, twin, ability, profile, and the claims on the twins.
     *
     * @return mixed[]
     */
    protected function people(): array {
        global $DB;

        $people = $DB->get_records('local_catquizlab_person', ['runid' => $this->runid], 'id');
        foreach ($people as $person) {
            unset($person->moodleuserid);
        }

        return [$people, $DB->get_records('local_catquizlab_twinclaim', ['runid' => $this->runid], 'id')];
    }

    /**
     * The two results.
     *
     * @return array<int, \stdClass>
     */
    protected function results(): array {
        global $DB;

        return $DB->get_records_list('local_catquizlab_attempt', 'id', array_slice($this->sittings, 8), 'id');
    }

    /**
     * A report being taken in is finished first; the request waits for it, and then finds the sitting as it left it.
     *
     * @return void
     */
    public function test_it_waits_for_a_report_in_progress(): void {
        $before = [$this->results(), $this->people()];
        $holding = $this->begin('holdsitting', $this->sittings[1]);
        touch($this->go);
        $this->until(fn(): bool => file_exists($this->go . '.holding'), 'held');
        $request = $this->begin('forget', (int) $this->someone->id);
        // Well past the start of the process: it would have been done by now.
        for ($i = 0; $i < 30 && proc_get_status($this->processes[$request][0])['running']; $i++) {
            usleep(100000);
        }
        $this->assertTrue(proc_get_status($this->processes[$request][0])['running'], 'it waits');
        $this->assertSame(9, $this->linked(), 'and has changed nothing');
        touch($this->go . '.end');
        $this->assertTrue($this->answer($holding)['had']);
        $this->assertTrue($this->answer($request)['forgotten']);
        $this->assert_consistent(...$before);
    }

    /**
     * Four reports and the request at once. A report that came first put its sitting back into the queue, one that came
     * later is refused: either way nothing is left that would be played, and what arrives afterwards changes nothing.
     *
     * @return void
     */
    public function test_reports_and_the_request_at_once(): void {
        global $DB;

        $before = [$this->results(), $this->people()];
        $leases = $DB->get_records_list(
            'local_catquizlab_attempt',
            'id',
            array_slice($this->sittings, 0, 4),
            'id',
            'id, leaseowner, executionid, engineattemptid'
        );
        $started = array_map(fn(int $id): int => $this->begin('report', $id), array_slice($this->sittings, 0, 4));
        $started[] = $this->begin('forget', (int) $this->someone->id);
        usleep(1200000);
        touch($this->go);
        foreach ($started as $which) {
            $answer = $this->answer($which);
            $this->assertArrayNotHasKey('exception', $answer, json_encode($answer));
        }
        $this->assert_consistent(...$before);

        // Late, of the executions that were cut off: one that failed, and one that finished with an engine attempt of its own.
        $after = $DB->get_records('local_catquizlab_attempt', ['runid' => $this->runid], 'id');
        foreach (array_values($leases) as $i => $lease) {
            $said = job_complete::execute(
                (int) $lease->id,
                $i % 2 ? 'finished' : 'failed',
                1000,
                (int) $lease->engineattemptid,
                '',
                '',
                (string) $lease->leaseowner,
                '',
                (int) $lease->executionid
            );
            $this->assertFalse($said['acknowledged']);
            $this->assertNotSame(lease_fence::HOLDS, $said['fence']);
        }
        $this->assertEquals($after, $DB->get_records('local_catquizlab_attempt', ['runid' => $this->runid], 'id'));
        $this->assertSame(0, attempt_scheduler::retry_pending_traces()['collected']);
        $this->assert_consistent(...$before);
    }

    /**
     * A sitting held for longer than the request waits: refused, and nothing at all was changed. Later it goes through.
     *
     * @return void
     */
    public function test_refused_as_a_whole_when_it_takes_too_long(): void {
        global $DB;

        $before = [$this->results(), $this->people()];
        $was = $DB->get_records('local_catquizlab_attempt', ['runid' => $this->runid], 'id');
        $holding = $this->begin('holdsitting', $this->sittings[3]);
        touch($this->go);
        $this->until(fn(): bool => file_exists($this->go . '.holding'), 'held');
        sitting_lock::$maxwait = 1;
        $request = new approved_contextlist($this->someone, 'local_catquizlab', [\context_system::instance()->id]);
        try {
            provider::delete_data_for_user($request);
            $this->fail('done although a sitting was being recorded');
        } catch (\moodle_exception $e) {
            $this->assertSame('privacy:busy', $e->errorcode);
        }
        $this->assertSame(9, $this->linked());
        $this->assertEquals($was, $DB->get_records('local_catquizlab_attempt', ['runid' => $this->runid], 'id'));
        touch($this->go . '.end');
        $this->answer($holding);
        provider::delete_data_for_user($request);
        $this->assert_consistent(...$before);
    }
}
