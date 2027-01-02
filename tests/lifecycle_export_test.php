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
require_once($CFG->dirroot . '/local/catquizlab/tests/fixtures/engine_world.php');

use local_catquizlab\external\job_claim;
use local_catquizlab\external\job_complete;
use local_catquizlab\external\sitting_bind;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\completion_contract;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\sitting_recovery;
use local_catquizlab\local\log_view;
use local_catquizlab\local\request_trace;
use local_catquizlab\local\worker_registry;
use local_catquizlab\local\worker_report;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\log_view::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\request_trace::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\attempt_collector::class)]
/**
 * Executions correlated across requests and history, and a lifecycle export that is complete (#176).
 *
 * The export of CLARA run 103 held 4962 request lines of 5000; its request lines said attempt 0 and no worker, and
 * which execution a line belonged to was not in it. These tests hold the log to the execution each line belongs to
 * and the lifecycle export to every line, in a stable order, whatever the requests beside it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\log_view
 * @covers     \local_catquizlab\local\request_trace
 * @covers     \local_catquizlab\local\attempt_collector
 */
final class lifecycle_export_test extends \advanced_testcase {
    use \local_catquizlab\tests\engine_world;

    /**
     * Request lines written straight to the day file, as the trace leaves them.
     *
     * @param array[] $requests attemptid, execution, started (float seconds), path.
     * @return void
     */
    protected function write_requests(array $requests): void {
        global $CFG;

        $dir = $CFG->dataroot . '/' . request_trace::DIRECTORY;
        @mkdir($dir, 0777, true);
        foreach ($requests as $r) {
            $line = request_trace::record(['correlationid' => 'c', 'attemptid' => $r['attemptid'], 'execution' => $r['execution'],
                'method' => 'POST', 'path' => $r['path'], 'started' => $r['started']], 200, $r['started'] + 0.02, 0, 0, null, null);
            file_put_contents(
                $dir . '/' . substr($line['time'], 0, 10) . '.jsonl',
                json_encode($line, JSON_UNESCAPED_SLASHES) . "\n",
                FILE_APPEND
            );
        }
    }

    /**
     * The header the worker sends is read as sitting and execution; the old form without an execution is execution 0.
     *
     * @return void
     */
    public function test_the_header_names_sitting_and_execution(): void {
        $this->resetAfterTest();
        $server = ['HTTP_X_CATQUIZLAB_CORRELATION' => 'abc', 'HTTP_X_CATQUIZLAB_ATTEMPT' => '46794.2',
            'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/x', 'REQUEST_TIME_FLOAT' => 1795749022.565];
        request_trace::reset();
        $this->assertTrue(request_trace::begin($server));
        // The handler begin() puts in front of Moodle's belongs to a request, not to the test.
        restore_exception_handler();
        $line = request_trace::record(
            (new \ReflectionProperty(request_trace::class, 'request'))->getValue(),
            200,
            1795749022.6,
            0,
            0,
            null,
            null
        );
        $this->assertSame([46794, 2], [$line['attemptid'], $line['execution']]);
        // UTC, with its milliseconds.
        $this->assertSame('2026-11-27T03:10:22.565Z', $line['time']);
        request_trace::reset();
        $this->assertTrue(request_trace::begin(['HTTP_X_CATQUIZLAB_ATTEMPT' => '46794'] + $server));
        restore_exception_handler();
        $old = (new \ReflectionProperty(request_trace::class, 'request'))->getValue();
        $this->assertSame([46794, 0], [$old['attemptid'], $old['execution']]);
        // From 0.7.85 on the execution's identity is the third part (#173, #176); without it: 0, not made up.
        $this->assertSame(0, $old['executionid']);
        request_trace::reset();
        $this->assertTrue(request_trace::begin(['HTTP_X_CATQUIZLAB_ATTEMPT' => '46794.2.771204'] + $server));
        restore_exception_handler();
        $new = (new \ReflectionProperty(request_trace::class, 'request'))->getValue();
        $this->assertSame([46794, 2, 771204], [$new['attemptid'], $new['execution'], $new['executionid']]);
        $this->assertSame(771204, request_trace::record($new, 200, 1795749022.6, 0, 0, null, null)['executionid']);
        request_trace::reset();
    }

    /**
     * One sitting's whole life in the lifecycle export (#176 AK05, AK06, DoD04): a failure, a reset of its try counter,
     * the host's time limit, a decision for a new generation, a regular end — each execution and generation told apart
     * by its identity, the host's end with its own time beside the lab's.
     *
     * @return void
     */
    public function test_the_lifecycle_of_a_sitting_through_a_reset_a_timeout_and_a_new_generation(): void {
        global $DB;
        $this->resetAfterTest();
        // Two workers take the sitting in turn (#184: an unknown worker past the limit gets nothing).
        set_config('worker_concurrency', 4, 'local_catquizlab');
        $this->setAdminUser();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['status' => registry::STATUS_READY,
            'manifestjson' => json_encode(['config' => ['definition' => ['strategy' => 'fastest']]])]);
        $this->world_activity((int) $run->id);
        $person = $generator->create_person(['runid' => $run->id]);
        $sitting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
            'personid' => $person->id, 'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0, 'nextruntime' => 0,
            'timecreated' => time() - 100, 'timemodified' => time() - 100]);
        $columns = $DB->get_columns('adaptivequiz_attempt');

        // Execution 1: binds generation A, fails on a broken invariant, held; a person puts it back (try counter reset).
        $first = job_claim::execute(
            'w1',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            worker_registry::generation_of('w1')
        );
        [$a, $usagea] = $this->world_engine($sitting, 3, 'inprogress', 4);
        $this->assertTrue(sitting_bind::execute($sitting, $usagea, 'w1', (int) $first['executionid'])['found']);
        job_complete::execute(
            $sitting,
            'failed',
            10,
            0,
            '[guard:budget] x',
            '',
            'w1',
            'budget_violation',
            (int) $first['executionid'],
            worker_registry::generation_of('w1')
        );
        $this->assertSame(1, run_lifecycle::requeue_failed((int) $run->id));

        // Execution 2, try 1 again: the host closes A on its time limit; the report collects it as a technical end.
        $second = job_claim::execute(
            'w1',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            worker_registry::generation_of('w1')
        );
        $this->assertSame(1, (int) $second['execution']);
        $this->assertTrue(sitting_bind::execute($sitting, $usagea, 'w1', (int) $second['executionid'])['found']);
        $DB->update_record('adaptivequiz_attempt', (object) (['id' => $a, 'attemptstate' => 'complete',
            'attemptstopcriteria' => 'attemptclosedbytimelimit'] + (isset($columns['stopcode']) ? ['stopcode' => 'timelimit'] : [])
            + (isset($columns['timefinished']) ? ['timefinished' => time() - 30] : [])));
        job_complete::execute(
            $sitting,
            'finished',
            10,
            $a,
            '',
            '',
            'w1',
            '',
            (int) $second['executionid'],
            worker_registry::generation_of('w1')
        );
        $verdict = json_decode((string) $DB->get_field('local_catquizlab_attempt', 'completionjson', ['id' => $sitting]), true);
        $this->assertSame(
            [completion_contract::TECHNICAL, completion_contract::HOST_TIMEOUT],
            [$verdict['class'], $verdict['technical']]
        );

        // A person decides for a new generation; the sitting is put back; execution 3 binds generation C and ends.
        $this->assertTrue(sitting_recovery::decide($sitting, sitting_recovery::NEW_GENERATION, 'play it again', 0, 2)['ok']);
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $sitting, 'status' => attempt_scheduler::STATUS_QUEUED,
            'nextruntime' => 0]);
        $third = job_claim::execute(
            'w2',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            worker_registry::generation_of('w2')
        );
        [$c, $usagec] = $this->world_engine($sitting, 0, 'inprogress', 1);
        $bound = sitting_bind::execute($sitting, $usagec, 'w2', (int) $third['executionid']);
        $this->assertTrue($bound['found'], $bound['reason']);
        $DB->update_record('adaptivequiz_attempt', (object) ['id' => $c, 'attemptstate' => 'complete',
            'questionsattempted' => 12]);
        job_complete::execute(
            $sitting,
            'finished',
            10,
            $c,
            '',
            '',
            'w2',
            '',
            (int) $third['executionid'],
            worker_registry::generation_of('w2')
        );

        // The export, as cli/export_lifecycle.php writes it.
        $lines = [];
        log_view::stream_lifecycle(['runid' => (int) $run->id, 'channel' => 'attempt'], static function (array $line) use (
            &$lines
        ): void {
            $lines[] = $line;
        });
        $executions = array_map('intval', [$first['executionid'], $second['executionid'], $third['executionid']]);
        $this->assertCount(3, array_unique($executions), 'three executions, three identities');
        $started = array_values(array_filter($lines, static fn($l) => $l['action'] === 'attempt_' . attempt_history::STARTED));
        $this->assertSame($executions, array_map(static fn($l) => $l['executionid'], $started));
        $this->assertSame([1, 1, 2], array_map(static fn($l) => $l['execution'], $started), 'the try numbers repeat');
        // Each generation's baseline from the server, by execution.
        $bounds = array_values(array_filter($lines, static fn($l) => $l['action'] === 'attempt_' . attempt_history::BOUND));
        $this->assertSame(
            [[$executions[0], $a, $usagea], [$executions[1], $a, $usagea], [$executions[2], $c, $usagec]],
            array_map(static fn($l) => [$l['executionid'], $l['server']['engineattemptid'], $l['server']['qubaid']], $bounds)
        );
        // The host's end, once, its time and the lab's apart; the decision, no execution of its own.
        $hostend = array_values(array_filter($lines, static fn($l) => $l['action'] === 'attempt_'
            . attempt_history::HOST_CLOSED));
        $this->assertCount(1, $hostend);
        $this->assertSame(completion_contract::HOST_TIMEOUT, $hostend[0]['hostend']['technical']);
        $this->assertNotEmpty($hostend[0]['hostend']['detectedat']);
        $this->assertArrayHasKey('closedat', $hostend[0]['hostend'], 'null where the host keeps no time, never made up');
        $decided = array_values(array_filter($lines, static fn($l) => $l['action'] === 'attempt_' . attempt_history::DECIDED));
        $this->assertSame([0], array_column($decided, 'executionid'));
        // No secret in any line.
        $this->assertDoesNotMatchRegularExpression('/wstoken|sesskey|password/i', json_encode($lines));
        // Every row of an execution carries it; filtered by it, the export holds that execution alone.
        $only = [];
        log_view::stream_lifecycle(
            ['runid' => (int) $run->id, 'channel' => 'attempt', 'executionid' => $executions[1]],
            static function (array $line) use (&$only): void {
                $only[] = $line;
            }
        );
        $this->assertNotEmpty($only);
        $this->assertSame([$executions[1]], array_values(array_unique(array_column($only, 'executionid'))));
        $this->assertContains('attempt_' . attempt_history::STARTED, array_column($only, 'action'));
    }

    /**
     * The combined lifecycle of #176 DoD04 with #187 and #161 (re-audit 05.12.2026 §4): a server error before a page
     * (its primary error, its class), the host's time limit, a reset and a new generation, the engine hygiene's decision
     * about a failed start, and the run's deletion refused while it is being played — one export, every event with its
     * execution and generation, paged by cursor without a line twice or lost, no secret.
     *
     * @return void
     */
    public function test_the_combined_lifecycle_of_a_server_error_a_timeout_a_generation_the_hygiene_and_a_delete(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('worker_concurrency', 4, 'local_catquizlab');
        $this->setAdminUser();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['status' => registry::STATUS_READY,
            'manifestjson' => json_encode(['config' => ['definition' => ['strategy' => 'fastest']]])]);
        $this->world_activity((int) $run->id);
        $person = $generator->create_person(['runid' => $run->id]);
        $sitting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
            'personid' => $person->id, 'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0, 'nextruntime' => 0,
            'timecreated' => time() - 100, 'timemodified' => time() - 100]);
        $columns = $DB->get_columns('adaptivequiz_attempt');
        $claim = static fn(string $w): array => job_claim::execute(
            $w,
            job_claim::WORKER_CONTRACT,
            worker_registry::generation_of($w)
        );

        // Execution 1: bound to generation A; the server fails the view of the activity (#187), the worker sees no
        // Continue. The primary error decides: transient, retried.
        $first = $claim('w1');
        [$a, $usagea] = $this->world_engine($sitting, 3, 'inprogress', 4);
        $this->assertTrue(sitting_bind::execute($sitting, $usagea, 'w1', (int) $first['executionid'])['found']);
        request_trace::note_primary(request_trace::record(
            // The correlation id the claim gave this execution (bound to it since 2026120900, #187).
            ['correlationid' => (string) $first['correlationid'], 'attemptid' => $sitting,
            'execution' => (int) $first['execution'], 'executionid' => (int) $first['executionid'], 'method' => 'GET',
            'path' => '/mod/adaptivequiz/view.php?id=1&sesskey=abc', 'started' => microtime(true) - 1],
            500,
            microtime(true),
            0,
            0,
            ['class' => 'dml_read_exception', 'errorcode' => 'dmlreadexception',
            'message' => 'password=hunter2'],
            null
        ) + ['userid' => (int) $DB->get_field('local_catquizlab_person', 'moodleuserid', ['id' => $person->id])]);
        // The person's account: a page of the sitting is requested by it, and only a bound account's failure is the
        // primary error (#187 AK02; since 0.8.0 bound when written).
        job_complete::execute(
            $sitting,
            'failed',
            10,
            0,
            '[nav:no-continue] Back at the activity, engine attempt ' . $a
            . ' was in progress and the page offers none to continue.',
            '',
            'w1',
            '',
            (int) $first['executionid'],
            worker_registry::generation_of('w1')
        );
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $sitting]
        ), 'retried');
        $DB->set_field('local_catquizlab_attempt', 'nextruntime', 0, ['id' => $sitting]);

        // Execution 2: the host closes A on its time limit; collected as a technical end.
        $second = $claim('w1');
        $this->assertTrue(sitting_bind::execute($sitting, $usagea, 'w1', (int) $second['executionid'])['found']);
        $DB->update_record('adaptivequiz_attempt', (object) (['id' => $a, 'attemptstate' => 'complete',
            'attemptstopcriteria' => 'attemptclosedbytimelimit']
            + (isset($columns['stopcode']) ? ['stopcode' => 'timelimit'] : [])));
        job_complete::execute(
            $sitting,
            'finished',
            10,
            $a,
            '',
            '',
            'w1',
            '',
            (int) $second['executionid'],
            worker_registry::generation_of('w1')
        );

        // A person decides for a new generation (the retry reset); execution 3 binds C and ends regularly.
        $this->assertTrue(sitting_recovery::decide($sitting, sitting_recovery::NEW_GENERATION, 'play it again', 0, 2)['ok']);
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $sitting, 'status' => attempt_scheduler::STATUS_QUEUED,
            'nextruntime' => 0]);
        $third = $claim('w2');
        // While it is played, the engine hygiene finds an empty start of the person (#178): kept, decided, recorded.
        $empty = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => (int) $DB->get_field_sql(
            'SELECT cm.instance FROM {course_modules} cm JOIN {local_catquizlab_run} r ON r.testcmid = cm.id WHERE r.id = ?',
            [$run->id]
        ), 'userid' => (int) $DB->get_field('local_catquizlab_person', 'moodleuserid', ['id' => $person->id]), 'uniqueid' => 0,
            'attemptstate' => 'inprogress', 'attemptstopcriteria' => '', 'questionsattempted' => 0,
            'timecreated' => time() - 7200, 'timemodified' => time() - 7200]);
        \local_catquizlab\local\engine_hygiene::record_decisions(\local_catquizlab\local\engine_hygiene::inventory(50));

        // The start was execution 3's own: the host finishes it with its usage, the worker binds it, it ends.
        $c = $empty;
        $cmid = (int) $DB->get_field('local_catquizlab_run', 'testcmid', ['id' => $run->id]);
        $usagec = (int) $DB->insert_record('question_usages', (object) ['contextid' => (int) \context_module::instance($cmid)->id,
            'component' => 'mod_adaptivequiz', 'preferredbehaviour' => 'deferredfeedback']);
        $DB->insert_record('question_attempts', (object) ['questionusageid' => $usagec, 'slot' => 1,
            'behaviour' => 'deferredfeedback', 'questionid' => 1, 'variant' => 1, 'maxmark' => 1, 'minfraction' => 0,
            'maxfraction' => 1, 'flagged' => 0, 'timemodified' => time()]);
        $DB->set_field('adaptivequiz_attempt', 'uniqueid', $usagec, ['id' => $c]);
        $bound = sitting_bind::execute($sitting, $usagec, 'w2', (int) $third['executionid']);
        $this->assertTrue($bound['found'], $bound['reason']);
        $DB->update_record('adaptivequiz_attempt', (object) ['id' => $c, 'attemptstate' => 'complete', 'questionsattempted' => 12]);
        job_complete::execute(
            $sitting,
            'finished',
            10,
            $c,
            '',
            '',
            'w2',
            '',
            (int) $third['executionid'],
            worker_registry::generation_of('w2')
        );

        // The export, whole and by cursor.
        $all = [];
        $end = log_view::stream_lifecycle(['runid' => (int) $run->id], static function (array $line) use (&$all): void {
            $all[] = $line;
        });
        $this->assertNull($end['nextcursor']);
        $paged = [];
        $after = '';
        $pages = 0;
        do {
            $page = log_view::stream_lifecycle(['runid' => (int) $run->id, 'after' => $after], static function (array $line) use (
                &$paged
            ): void {
                $paged[] = log_view::cursor_of($line);
            }, 3);
            $after = (string) $page['nextcursor'];
            $pages++;
        } while ($page['nextcursor'] !== null && $pages < 100);
        $this->assertSame(array_map([log_view::class, 'cursor_of'], $all), $paged, 'by cursor: none twice, none lost');
        $this->assertGreaterThan(3, $pages);
        $actions = array_column($all, 'action');
        foreach (
            [attempt_history::FAILED, attempt_history::HOST_CLOSED, attempt_history::DECIDED, attempt_history::HYGIENE_KEPT,
                attempt_history::BOUND] as $outcome
        ) {
            $this->assertContains('attempt_' . $outcome, $actions, $outcome);
        }
        // The regular end of execution 3: collected, or waiting for its trace where the engine keeps none (no engine
        // trace in this world) — either way said, with its execution.
        $ends = array_values(array_filter($all, static fn($l) => in_array($l['action'], ['attempt_' . attempt_history::COLLECTED,
            'attempt_' . attempt_history::TRACE_PENDING], true) && $l['executionid'] === (int) $third['executionid']));
        $this->assertNotEmpty($ends);
        // The failure: its primary error and its class, with its execution.
        $failed = array_values(array_filter($all, static fn($l) => $l['action'] === 'attempt_' . attempt_history::FAILED));
        $this->assertSame([(int) $first['executionid'], 'capacity', 500, 'dmlreadexception'], [$failed[0]['executionid'],
            $failed[0]['category'], $failed[0]['primary']['status'], $failed[0]['primary']['exception']['errorcode']]);
        // Three executions, three identities; each generation's binding by execution.
        $bounds = array_values(array_filter($all, static fn($l) => $l['action'] === 'attempt_' . attempt_history::BOUND));
        $this->assertSame(
            [[(int) $first['executionid'], $a], [(int) $second['executionid'], $a], [(int) $third['executionid'], $c]],
            array_map(static fn($l) => [$l['executionid'], $l['server']['engineattemptid']], $bounds)
        );
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $empty]), 'the hygiene kept the start in progress');
        $kept = array_values(array_filter($all, static fn($l) => $l['action'] === 'attempt_' . attempt_history::HYGIENE_KEPT));
        $this->assertSame([(int) $third['executionid']], array_column($kept, 'executionid'), 'recorded once, for execution 3');

        $this->assertDoesNotMatchRegularExpression('/hunter2|sesskey=abc/', json_encode($all), 'no secret in any line');

        // Issue #161: the deep deletion accepted with its mark and its task in one commit; from then on no sitting of the
        // experiment is handed out, and the lifecycle read after it is the same, complete.
        $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id, 'personid' => $person->id,
            'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0, 'nextruntime' => 0, 'timecreated' => time(),
            'timemodified' => time()]);
        $this->assertSame(['ok' => true, 'reason' => ''], \local_catquizlab\task\delete_experiment::queue(
            (int) $run->experimentid,
            true
        ));
        $this->assertEmpty($claim('w3')['attemptid'] ?? 0, 'nothing handed out of an experiment being deleted');
        $again = [];
        log_view::stream_lifecycle(['runid' => (int) $run->id], static function (array $line) use (&$again): void {
            $again[] = log_view::cursor_of($line);
        });
        $this->assertSame(array_map([log_view::class, 'cursor_of'], $all), array_slice($again, 0, count($all)));
    }

    /**
     * A request line names its execution and the worker that started it; first and second execution are told apart.
     *
     * @return void
     */
    public function test_requests_carry_their_execution_and_its_worker(): void {
        global $DB;
        $this->resetAfterTest();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $person = $generator->create_person(['runid' => $run->id]);
        $sitting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
            'personid' => $person->id, 'status' => 10, 'tries' => 2, 'timecreated' => time(), 'timemodified' => time()]);
        $now = time() - 120;
        foreach ([1 => 'w-first', 2 => 'w-second'] as $tryno => $worker) {
            $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $sitting, 'runid' => $run->id,
                'tryno' => $tryno, 'outcome' => attempt_history::STARTED, 'workerid' => $worker, 'timecreated' => $now]);
        }
        $this->write_requests([
            ['attemptid' => $sitting, 'execution' => 1, 'started' => $now + 1.001, 'path' => '/one'],
            ['attemptid' => $sitting, 'execution' => 2, 'started' => $now + 1.001, 'path' => '/two'],
        ]);

        $lines = log_view::lines(['since' => $now - 10, 'channel' => 'request'], 10);
        $byexecution = array_column($lines, 'workerid', 'execution');
        $this->assertSame(['1' => 'w-first', '2' => 'w-second'], array_map('strval', $byexecution));
        $this->assertSame((int) $run->id, $lines[0]['runid']);

        // Filtered by execution, and by worker: the worker of the execution, not a guess.
        $second = log_view::lines(['since' => $now - 10, 'channel' => 'request', 'execution' => 2], 10);
        $this->assertCount(1, $second);
        $this->assertStringContainsString('/two', $second[0]['text']);
        $first = log_view::lines(['since' => $now - 10, 'channel' => 'request', 'workerid' => 'w-first'], 10);
        $this->assertCount(1, $first);
        $this->assertStringContainsString('/one', $first[0]['text']);
    }

    /**
     * An execution's history row says where it started, what it confirmed, its budget and the server's last word.
     *
     * @return void
     */
    public function test_the_history_line_carries_the_progress(): void {
        $text = log_view::progress_text(json_encode(['progress' => ['baseline' => 264, 'baselinesource' => 'confirmed',
            'answered' => 1264, 'actions' => 1001, 'reconciliations' => 0, 'lastslot' => 1265, 'qubaid' => 4711,
            'budget' => 2500, 'budgetkind' => 'pool', 'serverend' => ['state' => 'inprogress', 'questionsattempted' => 1264,
                'slots' => 1265]]]));
        // The worker's own count and what it saw of the server are said as the worker's (re-audit 27.11.2026, AK02).
        $this->assertSame(' baseline=264(confirmed) answered(worker)=1264 actions=1001 reconciliations=0 lastslot=1265'
            . ' usage=4711 budget=2500(pool) server-as-seen-by-worker=inprogress 1264/1265', $text);
        $this->assertSame('', log_view::progress_text(''));
        $this->assertSame('', log_view::progress_text('{"browser":{}}'));
        // A row that says less, as one written by hand or by an earlier version, is read without a warning (#223).
        $said = log_view::progress_text('{"server":{"found":true}}');
        $this->assertSame(' server=? engine=0 usage=0 answered(server)=0 slots=0 at=? source=?', $said);
        $said = log_view::progress_text('{"progress":{"baseline":1,"serverend":{"found":true}}}');
        $this->assertStringContainsString(' server-as-seen-by-worker= 0/0', $said);

        // The server's own reading, apart from it: engine, usage, its count, slots, state, when and on which path.
        $server = ['at' => '2026-11-27T03:12:44.120Z', 'source' => 'job_complete', 'found' => true, 'reason' => '',
            'engineattemptid' => 1230, 'qubaid' => 960, 'bound' => true, 'state' => 'complete', 'questionsattempted' => 1101,
            'slots' => 1101];
        $both = json_encode(['progress' => ['baseline' => 1049, 'baselinesource' => 'confirmed', 'answered' => 52,
            'serverend' => ['state' => 'complete', 'questionsattempted' => 1101, 'slots' => 1101,
            'source' => 'sitting_state:finish-page']], 'server' => $server]);
        $this->assertStringEndsWith(
            ' server-as-seen-by-worker=complete 1101/1101(sitting_state:finish-page) server=complete'
            . ' engine=1230 usage=960 answered(server)=1101 slots=1101 at=2026-11-27T03:12:44.120Z source=job_complete',
            log_view::progress_text($both)
        );
        $fields = log_view::progress_fields($both);
        $this->assertSame($server, $fields['server']);
        $this->assertSame(52, $fields['worker']['answered']);
        $this->assertSame(['server' => $server], log_view::progress_fields(json_encode(['server' => $server])));
        $this->assertSame([], log_view::progress_fields('{"browser":{}}'));
    }

    /**
     * 6000 lifecycle lines beside 6000 requests: all of them, in order, paged by cursor without a line twice or lost,
     * many of them in the same second.
     *
     * @return void
     */
    public function test_the_lifecycle_export_is_complete_and_paged_by_cursor(): void {
        global $DB;
        $this->resetAfterTest();
        $start = time() - 3600;
        $rows = [];
        for ($i = 0; $i < 6000; $i++) {
            // Ten rows per second: the order within a second is the id's.
            $rows[] = (object) ['attemptid' => 1 + $i % 40, 'runid' => 7, 'tryno' => 1 + $i % 3,
                'outcome' => $i % 2 ? attempt_history::STARTED : attempt_history::FAILED, 'reasoncode' => 'navigation_error',
                'detail' => 'line ' . $i, 'timecreated' => $start + intdiv($i, 10)];
        }
        $DB->insert_records('local_catquizlab_attemptlog', $rows);
        for ($i = 0; $i < 300; $i++) {
            $DB->insert_record('local_catquizlab_runlog', (object) ['runid' => 7, 'attemptno' => 1, 'event' => 'stage',
                'timecreated' => $start + $i, 'timecreatedms' => ($start + $i) * 1000 + 500]);
        }
        $requests = [];
        for ($i = 0; $i < 6000; $i++) {
            $requests[] = ['attemptid' => 1, 'execution' => 1, 'started' => $start + $i / 10, 'path' => '/r' . $i];
        }
        $this->write_requests($requests);

        // Everything at once: 6300 lines, oldest first, none twice.
        $all = [];
        $before = memory_get_usage();
        $end = log_view::stream_lifecycle(['since' => $start - 1, 'runid' => 7], static function (array $line) use (&$all): void {
            $all[] = log_view::cursor_of($line);
        });
        $this->assertSame(6300, $end['count']);
        $this->assertNull($end['nextcursor']);
        $this->assertSame(count($all), count(array_unique($all)));
        $sorted = $all;
        usort($sorted, static function (string $a, string $b): int {
            [$ams, $aseq, $asrc] = explode(':', $a);
            [$bms, $bseq, $bsrc] = explode(':', $b);
            return (int) $ams <=> (int) $bms ?: (int) $aseq <=> (int) $bseq ?: strcmp($asrc, $bsrc);
        });
        $this->assertSame($sorted, $all, 'in the merged order');
        $this->assertLessThan(16 * 1048576, memory_get_usage() - $before, 'streamed, not held');

        // The same in pages of 1000 by cursor: the same lines, none twice, none lost.
        $paged = [];
        $after = '';
        $pages = 0;
        do {
            $page = log_view::stream_lifecycle(
                ['since' => $start - 1, 'runid' => 7, 'after' => $after],
                static function (array $line) use (&$paged): void {
                    $paged[] = log_view::cursor_of($line);
                },
                1000
            );
            $after = (string) $page['nextcursor'];
            $pages++;
        } while ($page['nextcursor'] !== null && $pages < 20);
        $this->assertSame(7, $pages);
        $this->assertSame($all, $paged);

        // The windowed view without requests: its lines are lifecycle lines only.
        $window = log_view::window(['since' => $start - 1, 'runid' => 7, 'lifecycleonly' => 1], 5000);
        $this->assertSame([], array_values(array_filter($window['lines'], static fn($l) => $l['source'] === 'request')));
        $meta = log_view::export_metadata(['since' => $start - 1, 'runid' => 7, 'lifecycleonly' => 1], $window);
        $this->assertTrue($meta['truncated'], '6300 lines do not fit in 5000');
        $this->assertFalse($meta['complete']);
        $this->assertSame(gmdate('Y-m-d\TH:i:s\Z', $start - 1), $meta['requested']['from']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', (string) $meta['covered']['first']);
    }

    /**
     * What a worker said of its browser changes no line of the export, whatever form it has (#233): a report taken today, and a
     * row that an earlier version wrote as it came. The rows themselves are only read.
     */
    public function test_the_browser_part_of_a_report_leaves_the_export_whole(): void {
        global $DB;
        $this->resetAfterTest();
        $recorded = json_decode((string) file_get_contents(__DIR__ . '/fixtures/worker_browser.json'), true);
        $odd = ['MARK', ['MARK' => ['x']]];
        $said = array_values($recorded);
        $right = count($said);
        foreach (['MARK', 7, null, $odd, ['MARK' => $odd], [$odd], [['status' => $odd, 'url' => $odd, 'at' => 'MARK']]] as $wrong) {
            $said[] = ['statuses' => $wrong] + $recorded['ok'];
            $said[] = ['submits' => $wrong] + $recorded['ok'];
            $said[] = ['submits' => ['counts' => $wrong, 'last' => $wrong]] + $recorded['ok'];
            $said[] = ['submits' => ['last' => [['chain' => $wrong, 'state' => $odd, 'context' => $wrong]]]] + $recorded['ok'];
        }
        $said[] = ['events' => []];
        $progress = ['progress' => ['baseline' => 3, 'baselinesource' => 'confirmed', 'answered' => 5]];
        foreach ($said as $i => $browser) {
            $report = ['browser' => $browser] + $progress;
            $taken = worker_report::of($report);
            $this->assertStringNotContainsString('MARK', json_encode(array_diff_key($taken['browser'], ['events' => 1])));
            if ($i < $right) {
                $this->assertSame($report, $taken, 'a real report is kept whole');
            }
            // Even sittings as they are kept today, odd ones as an earlier version kept them.
            foreach ([$taken, $report] as $old => $diagnosis) {
                $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => 2 * $i + $old, 'runid' => 7,
                    'tryno' => 1, 'outcome' => attempt_history::FAILED, 'reasoncode' => 'navigation_error',
                    'timecreated' => time() - 60, 'diagnosis' => json_encode($diagnosis)]);
            }
        }
        $before = $DB->get_records('local_catquizlab_attemptlog', null, 'id');

        $lines = [];
        $all = ['since' => time() - 3600, 'runid' => 7];
        $end = log_view::stream_lifecycle($all, static function (array $line) use (&$lines): void {
            $lines[] = $line;
        });
        $this->assertSame([2 * count($said), null], [$end['count'], $end['nextcursor']], 'every row, to the end');
        foreach ($lines as $line) {
            $this->assertSame($progress['progress'], $line['worker'], 'the other parts of the report');
            $this->assertStringContainsString(' baseline=3(confirmed) answered(worker)=5', $line['text']);
            $this->assertStringNotContainsString('MARK', json_encode($line, JSON_THROW_ON_ERROR));
        }
        $this->assertEquals($before, $DB->get_records('local_catquizlab_attemptlog', null, 'id'), 'only read');
    }
}
