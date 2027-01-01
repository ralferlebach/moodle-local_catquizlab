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

use core_external\external_api;
use local_catquizlab\external\diagnose_attempt;
use local_catquizlab\external\job_complete;
use local_catquizlab\external\sitting_state;
use local_catquizlab\external\worker_heartbeat;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_replay;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\lease_fence;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/engine_world.php');

#[\PHPUnit\Framework\Attributes\CoversClass(attempt_replay::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(diagnose_attempt::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(lease_fence::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(sitting_state::class)]
/**
 * The worker's service answers about a sitting only the process that plays it (#222).
 *
 * Every call goes the way a web service call goes: by the function's name, through Moodle's registry, its parameters and
 * its answer checked against the description, as the service account with the one right it has.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\external\diagnose_attempt
 * @covers     \local_catquizlab\external\sitting_state
 * @covers     \local_catquizlab\local\attempt_replay
 * @covers     \local_catquizlab\local\lease_fence
 */
final class worker_lease_scope_test extends \advanced_testcase {
    use \local_catquizlab\tests\engine_world;

    /** @var string[] The functions that only ask. */
    private const ASKING = ['sitting_state', 'diagnose_attempt'];

    /** @var array<string, mixed> The call of the process playing the sitting. */
    private array $own = [];

    /** @var int Another sitting, played by another worker. */
    private int $other = 0;

    /** @var int The engine attempt of the sitting. */
    private int $engine = 0;

    /** @var int Its question usage. */
    private int $usage = 0;

    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $this->world_activity((int) $run->id);
        $sitting = function (string $worker) use ($DB, $generator, $run): array {
            $person = $generator->create_person(['runid' => $run->id]);
            $id = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id, 'personid' => $person->id,
                'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'leaseowner' => $worker,
                'leaseexpires' => time() + 600, 'timecreated' => time(), 'timemodified' => time()]);
            $execution = attempt_history::record($id, attempt_history::STARTED, ['workerid' => $worker, 'executionid' => 0]);
            $DB->set_field('local_catquizlab_attempt', 'executionid', $execution, ['id' => $id]);
            $generation = random_string(32);
            $generator->create_worker($worker, $generation);

            return [$id, $execution, $generation];
        };
        [$mine, $execution, $generation] = $sitting('w-own');
        [$this->other] = $sitting('w-other');
        foreach ([$this->other, $mine] as $id) {
            [$this->engine, $this->usage] = $this->world_engine($id, 2, 'inprogress', 3);
            $DB->set_field('local_catquizlab_attempt', 'engineattemptid', $this->engine, ['id' => $id]);
        }
        $this->own = ['attemptid' => $mine, 'workerid' => 'w-own', 'executionid' => $execution, 'generation' => $generation];
        $account = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        assign_capability('local/catquizlab:worker', CAP_ALLOW, $role, \context_system::instance()->id);
        role_assign($role, $account->id, \context_system::instance()->id);
        $this->setUser($account);
    }

    /**
     * A call as the web service makes it. The caller's session key stands for its token.
     *
     * @param string $function The function, without the plugin's name.
     * @param mixed[] $args The arguments.
     * @return array<string, mixed> error, data, exception.
     */
    private function call(string $function, array $args): array {
        $_POST['sesskey'] = sesskey();
        $answer = external_api::call_external_function('local_catquizlab_' . $function, $args);

        return json_decode((string) json_encode($answer), true);
    }

    /**
     * Everything a call could have changed.
     *
     * @return string
     */
    private function world(): string {
        global $DB;
        $rows = [];
        foreach (
            ['local_catquizlab_attempt', 'local_catquizlab_attemptlog', 'local_catquizlab_worker', 'local_catquizlab_run',
            'adaptivequiz_attempt', 'question_usages', 'question_attempts'] as $table
        ) {
            $rows[$table] = $DB->get_records($table, null, 'id');
        }

        return sha1((string) json_encode($rows));
    }

    /**
     * Who is not answered: what differs from the call of the process playing the sitting, and what happened to the sitting.
     *
     * @return mixed[][]
     */
    public static function strangers(): array {
        $both = [
            'another worker, as itself' => [['workerid' => 'w-other'], []],
            'a worker nobody registered' => [['workerid' => 'w-nobody'], []],
            'another sitting' => [['attemptid' => 'other'], []],
            'a sitting that does not exist' => [['attemptid' => 99999999], []],
            'no sitting' => [['attemptid' => 0], []],
            'an earlier execution' => [['executionid' => 'earlier'], []],
            'no execution' => [['executionid' => 0], []],
            'another process of the same name' => [['generation' => 'abcdefabcdefabcdefabcdefabcdefab'], []],
            'a process that names no generation' => [['generation' => ''], []],
            'a lease that ran out' => [[], ['leaseexpires' => 1]],
            'a lease renewed for a later execution' => [[], ['executionid' => 99999998]],
            'a lease that went to another worker' => [[], ['leaseowner' => 'w-other']],
            'queued again' => [[], ['status' => attempt_scheduler::STATUS_QUEUED]],
            'collected' => [[], ['status' => attempt_scheduler::STATUS_COLLECTED]],
            'failed' => [[], ['status' => attempt_scheduler::STATUS_FAILED]],
        ];
        $cases = [];
        foreach ($both as $name => $case) {
            foreach (self::ASKING as $function) {
                $cases[$function . ': ' . $name] = array_merge([$function], $case);
            }
        }

        return $cases;
    }

    /**
     * Anybody but the process playing the sitting learns nothing, starts nothing and changes nothing.
     *
     * @dataProvider strangers
     * @param string $function The function.
     * @param mixed[] $args What the caller says differently.
     * @param mixed[] $sitting What became of the sitting.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('strangers')]
    public function test_a_stranger_learns_nothing(string $function, array $args, array $sitting): void {
        global $DB;
        if (($args['attemptid'] ?? 0) === 'other') {
            $args['attemptid'] = $this->other;
        }
        if (($args['executionid'] ?? 0) === 'earlier') {
            $args['executionid'] = $this->own['executionid'] - 1;
        }
        if ($sitting !== []) {
            $DB->update_record('local_catquizlab_attempt', (object) ($sitting + ['id' => $this->own['attemptid']]));
        }
        $before = $this->world();
        $answer = $this->call($function, $args + $this->own);

        $this->assertFalse($answer['error'], json_encode($answer['exception'] ?? null));
        $expected = $function === 'sitting_state'
            ? ['found' => false, 'reason' => 'not-lease-holder', 'engineattemptid' => 0, 'state' => '',
                'questionsattempted' => 0, 'slots' => 0]
            : ['ok' => false, 'reason' => 'not-lease-holder', 'class' => ''];
        $this->assertSame($expected, $answer['data'], 'the same for everybody, whether the sitting is there or not');
        $this->assertSame($before, $this->world());
    }

    /**
     * The process playing the sitting gets what it goes on from, and only that.
     */
    public function test_the_lease_holder_is_told_where_its_sitting_stands(): void {
        $this->assertSame(
            ['found' => true, 'reason' => '', 'engineattemptid' => $this->engine, 'qubaid' => $this->usage,
                'state' => 'inprogress', 'questionsattempted' => 2, 'slots' => 3],
            $this->call('sitting_state', $this->own)['data']
        );
        $wrong = $this->call('sitting_state', ['qubaid' => $this->usage + 999] + $this->own)['data'];
        $this->assertSame([false, 'quba-mismatch'], [$wrong['found'], $wrong['reason']]);
    }

    /**
     * A call without the lease's identity, as a worker of contract 6 makes it, is no answer at all; nor is one without the
     * right.
     */
    public function test_a_call_without_identity_or_right_is_an_error(): void {
        $before = $this->world();
        foreach (self::ASKING as $function) {
            $old = $this->call($function, ['attemptid' => $this->own['attemptid']]);
            $this->assertTrue($old['error']);
            $this->assertSame('invalidparameter', $old['exception']['errorcode']);
            $this->assertArrayNotHasKey('data', $old);
        }
        $this->setUser($this->getDataGenerator()->create_user());
        foreach (self::ASKING as $function) {
            $this->assertSame('nopermissions', $this->call($function, $this->own)['exception']['errorcode']);
        }
        $this->assertSame($before, $this->world());
    }

    /**
     * One replay per execution: the class for the caller, the place for the history and for the failure reported next.
     */
    public function test_a_replay_runs_once_and_its_place_stays_on_the_server(): void {
        global $CFG, $DB;
        if (!class_exists('\\local_catquiz\\catquiz_handler')) {
            $this->markTestSkipped('Needs local_catquiz.');
        }
        $this->preventResetByRollback();
        $attempts = static fn(): array => $DB->get_records('adaptivequiz_attempt', null, 'id');
        $before = $attempts();
        $first = $this->call('diagnose_attempt', $this->own);
        $this->assertFalse($first['error'], json_encode($first['exception'] ?? null));
        $this->assertEquals($before, $attempts(), 'nothing of it stays in the engine');
        $this->assertSame(['ok', 'reason', 'class'], array_keys($first['data']));
        $this->assertFalse($first['data']['ok']);
        $said = json_encode($first['data']);
        $this->assertStringNotContainsString('.php', $said);
        $this->assertStringNotContainsString($CFG->dirroot, $said);

        $kept = static fn(): array => $DB->get_records('local_catquizlab_attemptlog', ['outcome' => 'replayed'], 'id');
        $rows = $kept();
        $this->assertCount(1, $rows);
        $row = reset($rows);
        $this->assertSame([$this->own['attemptid'], $this->own['executionid'], 'w-own', $this->engine], [(int) $row->attemptid,
            (int) $row->executionid, $row->workerid, (int) $row->engineattemptid]);
        $this->assertNotSame('', (string) $row->detail);
        $this->assertStringNotContainsString($CFG->dirroot, $row->detail . $row->diagnosis);

        // Asked again: the same answer, and no second replay.
        $this->assertSame($first['data'], $this->call('diagnose_attempt', $this->own)['data']);
        $this->assertEquals($rows, $kept());

        // The failure reported next says what the server found.
        $report = $this->call('job_complete', ['status' => 'failed', 'message' => 'Moodle showed an error page after 2 answer(s).']
            + $this->own);
        $this->assertTrue($report['data']['acknowledged'] ?? false, json_encode($report));
        $failed = $DB->get_field('local_catquizlab_attemptlog', 'detail', ['attemptid' => $this->own['attemptid'],
            'outcome' => 'failed']);
        $this->assertStringContainsString('after 2 answer(s). | server replay: ' . substr((string) $row->detail, 0, 20), $failed);
        $this->assertSame('not-lease-holder', $this->call('diagnose_attempt', $this->own)['data']['reason'], 'and that was it');
    }

    /**
     * What the history keeps is said the way the reason catalogue and the pages read it; a replay that ended the process counts.
     */
    public function test_what_was_found_is_quoted(): void {
        global $DB;
        $log = attempt_history::record($this->own['attemptid'], attempt_history::REPLAYED, [
            'executionid' => $this->own['executionid'], 'extra' => ['replay' => ['reason' => 'interrupted']]]);
        $this->assertSame(
            ['ok' => false, 'reason' => 'interrupted', 'class' => ''],
            $this->call('diagnose_attempt', $this->own)['data'],
            'a replay the process did not survive is not tried again'
        );
        $said = fn(int $execution): string => attempt_replay::said($this->own['attemptid'], $execution);
        $this->assertSame('', $said($this->own['executionid']));
        $this->assertSame('', $said(0));
        $this->assertSame('', $said($this->own['executionid'] + 1));
        attempt_history::replayed($log, ['ok' => false, 'reason' => 'engine-threw', 'class' => 'DivisionByZeroError',
            'detail' => 'DivisionByZeroError: Division by zero at local/catquiz/a.php:7', 'line' => 7,
            'file' => 'local/catquiz/a.php',
            'trace' => ['a', 'b', 'c', 'd', 'e']]);
        $this->assertSame(
            ' | server replay: DivisionByZeroError at local/catquiz/a.php:7 | trace: a <- b <- c <- d',
            $said($this->own['executionid'])
        );
        $this->assertSame(
            ['ok' => false, 'reason' => 'engine-threw', 'class' => 'DivisionByZeroError'],
            $this->call('diagnose_attempt', $this->own)['data']
        );
        attempt_history::replayed($log, ['ok' => false, 'reason' => 'engine-refused', 'class' => '',
            'detail' => 'engine-refused: no items', 'file' => '', 'line' => 0, 'trace' => []]);
        $this->assertSame(' | server replay: engine-refused: no items', $said($this->own['executionid']));
        $DB->delete_records('local_catquizlab_attemptlog', ['id' => $log]);
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'complete', ['id' => $this->engine]);
        $this->assertSame('not-in-progress', $this->call('diagnose_attempt', $this->own)['data']['reason']);
        $this->assertFalse($DB->record_exists('local_catquizlab_attemptlog', ['outcome' => 'replayed']));
    }

    /**
     * Binding and answering name the process too: the right worker and execution from another process get nothing.
     */
    public function test_binding_and_answering_ask_for_the_process(): void {
        global $DB;
        $runid = (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $this->own['attemptid']]);
        foreach (['', 'abcdefabcdefabcdefabcdefabcdefab'] as $generation) {
            $who = ['generation' => $generation] + $this->own;
            $bound = $this->call('sitting_bind', ['qubaid' => $this->usage] + $who)['data'];
            $this->assertSame([false, 'not-lease-holder', lease_fence::OTHER_PROCESS, 0], [$bound['found'], $bound['reason'],
                $bound['fence'], $bound['questionsattempted']]);
            $answer = $this->call('oracle_answer', ['runid' => $runid, 'questionid' => 0, 'qubaid' => $this->usage, 'slot' => 3]
                + $who)['data'];
            $this->assertSame([false, lease_fence::OTHER_PROCESS, 'lease'], [$answer['ready'], $answer['refusal'],
                $answer['kind']]);
        }
        $this->assertTrue($this->call('sitting_bind', ['qubaid' => $this->usage] + $this->own)['data']['found']);
        $answer = $this->call('oracle_answer', ['runid' => $runid, 'questionid' => 0, 'qubaid' => $this->usage, 'slot' => 3]
            + $this->own)['data'];
        $this->assertSame('', $answer['refusal'] ?? '');
    }

    /**
     * What became of a sitting is said to a worker that had it, never to one that did not.
     */
    public function test_the_fate_of_a_sitting_is_said_to_who_had_it(): void {
        global $DB;
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_QUEUED, ['id' => $this->own['attemptid']]);
        $mine = $this->call('worker_heartbeat', $this->own)['data'];
        $this->assertSame([true, 'requeued'], [$mine['leaselost'], $mine['leasefate']]);
        $theirs = $this->call('worker_heartbeat', ['attemptid' => $this->other] + $this->own)['data'];
        $this->assertSame([true, 'gone'], [$theirs['leaselost'], $theirs['leasefate']]);
        $none = $this->call('worker_heartbeat', ['attemptid' => 99999999] + $this->own)['data'];
        $this->assertSame([true, 'gone'], [$none['leaselost'], $none['leasefate']]);
    }

    /**
     * The history of a sitting is nobody else's to write in: a report or a bind about another worker's sitting leaves no row.
     */
    public function test_a_foreign_report_leaves_nothing_in_the_history(): void {
        $foreign = ['attemptid' => $this->other] + $this->own;
        $before = $this->world();
        for ($i = 0; $i < 3; $i++) {
            $said = $this->call('job_complete', ['status' => 'failed', 'message' => 'x'] + $foreign)['data'];
            $this->assertSame([false, lease_fence::OTHER_OWNER, ''], [$said['acknowledged'], $said['fence'], $said['recovered']]);
            $this->call('sitting_bind', ['qubaid' => $this->usage] + $foreign);
            $this->call('sitting_bind', ['qubaid' => $this->usage, 'generation' => ''] + $this->own);
        }
        $this->assertSame($before, $this->world());
    }

    /**
     * The late report of an execution that was the worker's own is kept, once however often it comes.
     */
    public function test_a_late_report_is_kept_once(): void {
        global $DB;
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_CANCELLED, [
            'id' => $this->own['attemptid']]);
        for ($i = 0; $i < 3; $i++) {
            $said = $this->call('job_complete', ['status' => 'finished', 'message' => 'late ' . $i] + $this->own)['data'];
            $this->assertSame(lease_fence::NOT_RUNNING, $said['fence']);
        }
        $kept = $DB->get_records('local_catquizlab_attemptlog', ['outcome' => attempt_history::STALE]);
        $this->assertCount(1, $kept);
        $this->assertStringContainsString('late 0', (string) reset($kept)->detail);
    }

    /**
     * A report is held to the size the worker itself keeps to, and to what a worker can say: the server's word is the server's.
     */
    public function test_a_report_is_bounded_and_speaks_for_the_worker_only(): void {
        global $DB;
        $events = ['browser' => ['events' => [['type' => 'seen']]]];
        $mine = json_encode($events + ['server' => ['questionsattempted' => 777], 'fence' => 'forged',
            'replay' => ['class' => 'forged'],
            'primary' => ['status' => 599]]);
        $this->assertTrue($this->call('job_complete', ['status' => 'failed', 'message' => str_repeat('ä', 10000),
            'diagnostics' => $mine] + $this->own)['data']['acknowledged']);
        $row = $DB->get_record('local_catquizlab_attemptlog', ['outcome' => attempt_history::FAILED], '*', MUST_EXIST);
        $this->assertSame(4000 + 8, \core_text::strlen($row->detail));
        $this->assertStringEndsWith(' … [cut]', $row->detail);
        $kept = json_decode($row->diagnosis, true);
        $this->assertSame($events['browser'], $kept['browser']);
        $this->assertSame([2, 'job_complete'], [$kept['server']['questionsattempted'], $kept['server']['source']]);
        $this->assertSame([], array_intersect_key($kept, ['fence' => 1, 'replay' => 1, 'primary' => 1]));
    }

    /**
     * A diagnosis larger than a worker sends one is not kept; that there was one is.
     */
    public function test_a_diagnosis_beyond_the_limit_is_left_out_and_said_to_be(): void {
        global $DB;
        $large = json_encode(['browser' => ['events' => array_fill(0, 100, str_repeat('x', 1000))]]);
        $this->call('job_complete', ['status' => 'failed', 'message' => 'x', 'diagnostics' => $large] + $this->own);
        $kept = json_decode($DB->get_field('local_catquizlab_attemptlog', 'diagnosis', [
            'outcome' => attempt_history::FAILED]), true);
        $this->assertSame(['originalbytes' => strlen($large), 'limit' => 60000, 'structure' => 'dropped'], $kept['truncated']);
        $this->assertArrayNotHasKey('browser', $kept);
    }
}
