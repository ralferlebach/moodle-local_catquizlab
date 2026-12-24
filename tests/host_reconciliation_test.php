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

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\host_reconciliation;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_log;
use local_catquizlab\local\sitting_recovery;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\host_reconciliation::class)]
#[\PHPUnit\Framework\Attributes\CoversMethod(\local_catquizlab\local\attempt_collector::class, 'preview')]
#[\PHPUnit\Framework\Attributes\CoversMethod(\local_catquizlab\local\attempt_scheduler::class, 'retry_or_fail')]
#[\PHPUnit\Framework\Attributes\CoversMethod(\local_catquizlab\local\sitting_recovery::class, 'discard_and_restart')]
/**
 * A sitting failed or queued while the host completed its engine attempt: collected by the server, never played
 * again (order of 01.12.2026 §3; #173, #174, #175, #179).
 *
 * The fixture is CLARA run 128 of 30.11.2026 in small: ten sittings failed after three tries without a trace, each bound
 * to an engine attempt the host completed — nine closed by its time limit, one at the end of the whole form.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\host_reconciliation
 * @covers     \local_catquizlab\local\attempt_collector::preview
 * @covers     \local_catquizlab\local\attempt_scheduler::retry_or_fail
 * @covers     \local_catquizlab\local\sitting_recovery::discard_and_restart
 */
final class host_reconciliation_test extends \advanced_testcase {
    /** @var int The form's size: the classic run plays all of it. */
    protected const FORM = 5;

    /** @var int The adaptive activity's instance id in these fixtures. */
    protected int $instance = 0;

    /** @var int The run. */
    protected int $runid = 0;

    /** @var int The run's test, a course module of mod_adaptivequiz. */
    protected int $cmid = 0;

    /** @var int The run's engine context (scale map). */
    protected int $enginecontext = 0;

    /**
     * A classic run on a form of five items, with its activity and its engine context.
     *
     * @return void
     */
    protected function make_run(): void {
        global $DB;

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('adaptivequiz_attempt') || !$dbman->table_exists('local_catquiz_attempts')) {
            $this->markTestSkipped('Needs mod_adaptivequiz and local_catquiz.');
        }
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['status' => registry::STATUS_RUNNING, 'manifestjson' => json_encode(['config' => [
            'strategy' => ['key' => 'classic'], 'definition' => ['strategy' => 'classic']]])]);
        $this->runid = (int) $run->id;
        // A real activity (0.7.93): a sitting can be started again only in an adaptive quiz that is there.
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $this->instance = (int) $module->id;
        $this->cmid = (int) $module->cmid;
        $DB->set_field('local_catquizlab_run', 'testcmid', $this->cmid, ['id' => $this->runid]);
        $this->enginecontext = (int) $generator->create_root_scale($this->runid)->contextid;
        for ($q = 1; $q <= self::FORM; $q++) {
            $DB->insert_record('local_catquizlab_item', (object) ['runid' => $this->runid, 'itemkey' => 'i' . $q,
                'questionid' => 7000 + $q, 'truedifficulty' => 0.0, 'discrimination' => 1.0, 'timecreated' => time()]);
        }
    }

    /**
     * A sitting failed after three tries, bound to an engine attempt the host completed.
     *
     * @param string $end 'timelimit' (closed by the host's time limit after 3 answers), 'form' (the whole form),
     *     'incomplete' (3 of the form, the engine's "no more questions") or 'unknown' (the whole form, an end nobody knows).
     * @param array $sitting Overrides of the sitting's row.
     * @return array{0: int, 1: int, 2: int} Sitting, engine attempt, user.
     */
    protected function failed_sitting(string $end, array $sitting = []): array {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $user = $this->getDataGenerator()->create_user();
        $person = $generator->create_person(['runid' => $this->runid, 'moodleuserid' => $user->id]);
        $engine = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => $this->instance,
            'userid' => $user->id, 'uniqueid' => 0, 'attemptstate' => 'complete', 'attemptstopcriteria' => '',
            'questionsattempted' => 0, 'timecreated' => time() - 7200, 'timemodified' => time() - 60]);
        $answers = [];
        for ($q = 1; $q <= (in_array($end, ['form', 'unknown'], true) ? self::FORM : 3); $q++) {
            $answers[7000 + $q] = $q % 2 ? 1.0 : 0.0;
        }
        $this->answered($engine, $answers);
        if ($end === 'timelimit') {
            $DB->set_field('adaptivequiz_attempt', 'stopcode', 'timelimit', ['id' => $engine]);
            $DB->set_field('adaptivequiz_attempt', 'attemptstopcriteria', 'Time exceeded', ['id' => $engine]);
        } else if ($end === 'unknown') {
            // The whole form, but an end no code and no known text says (R2-P0-3): not judged.
            $DB->set_field('adaptivequiz_attempt', 'attemptstopcriteria', 'Ende unbekannter Art', ['id' => $engine]);
        } else {
            $DB->set_field('adaptivequiz_attempt', 'attemptstopcriteria', 'No more questions', ['id' => $engine]);
        }
        $DB->insert_record('local_catquiz_attempts', (object) ['userid' => $user->id, 'attemptid' => $engine,
            'component' => 'mod_adaptivequiz', 'instanceid' => $this->instance, 'contextid' => $this->enginecontext,
            // A status the engine does not have, for the end nobody knows (R2-P0-3).
            'status' => $end === 'unknown' ? 99 : 1, 'personability_after_attempt' => 0.25, 'timecreated' => time(),
            'timemodified' => time()]);
        // The person's estimate in the run's engine context: what the guard counts until it goes.
        $DB->insert_record('local_catquiz_personparams', (object) ['userid' => $user->id, 'catscaleid' => 1,
            'contextid' => $this->enginecontext, 'ability' => 0.25, 'timecreated' => time(), 'timemodified' => time()]);
        $id = (int) $DB->insert_record('local_catquizlab_attempt', (object) ($sitting + ['runid' => $this->runid,
            'personid' => $person->id, 'status' => attempt_scheduler::STATUS_FAILED, 'tries' => 3, 'executionid' => 3,
            'engineattemptid' => $engine, 'leaseowner' => null, 'leaseexpires' => 0, 'nextruntime' => 0,
            'lasterror' => 'net::ERR_TIMED_OUT', 'timecreated' => time() - 7200, 'timemodified' => time() - 600]));

        return [$id, $engine, (int) $user->id];
    }

    /**
     * Answered questions in the host attempt's usage, in the run's activity context.
     *
     * @param int $engine The adaptivequiz attempt.
     * @param array $fractions Question id => fraction.
     * @return void
     */
    protected function answered(int $engine, array $fractions): void {
        global $DB;

        $usage = (int) $DB->insert_record('question_usages', (object) [
            'contextid' => \context_module::instance($this->cmid)->id, 'component' => 'mod_adaptivequiz',
            'preferredbehaviour' => 'deferredfeedback']);
        $DB->set_field('adaptivequiz_attempt', 'uniqueid', $usage, ['id' => $engine]);
        $slot = 0;
        foreach ($fractions as $questionid => $fraction) {
            $slot++;
            $qa = (int) $DB->insert_record('question_attempts', (object) ['questionusageid' => $usage, 'slot' => $slot,
                'behaviour' => 'deferredfeedback', 'questionid' => $questionid, 'variant' => 1, 'maxmark' => 1,
                'minfraction' => 0, 'maxfraction' => 1, 'flagged' => 0, 'timemodified' => time()]);
            $DB->insert_record('question_attempt_steps', (object) ['questionattemptid' => $qa, 'sequencenumber' => 0,
                'state' => 'todo', 'timecreated' => time(), 'userid' => 2]);
            $DB->insert_record('question_attempt_steps', (object) ['questionattemptid' => $qa, 'sequencenumber' => 1,
                'state' => $fraction > 0 ? 'gradedright' : 'gradedwrong', 'fraction' => $fraction,
                'timecreated' => time(), 'userid' => 2]);
        }
        $DB->set_field('adaptivequiz_attempt', 'questionsattempted', count($fractions), ['id' => $engine]);
    }

    /**
     * Everything that could change, for "nothing was written".
     *
     * @return array
     */
    protected function footprint(): array {
        global $DB;

        return [
            'sittings' => $DB->get_records(
                'local_catquizlab_attempt',
                ['runid' => $this->runid],
                'id',
                'id, status, tries, tracejson, completionjson, engineattemptid, timemodified'
            ),
            'history' => $DB->count_records('local_catquizlab_attemptlog'),
            'personparams' => $DB->count_records('local_catquiz_personparams'),
            'hosts' => $DB->get_records('adaptivequiz_attempt', null, 'id', 'id, attemptstate, questionsattempted'),
            'retired' => $DB->count_records('local_catquizlab_retired'),
        ];
    }

    /**
     * Run 128 in small: the dry run proposes to collect all ten and writes nothing; applied to the ten approved
     * pairs, one is a result and nine are technical ends, none is played again, and the person parameters go with the
     * trace stored. Applied again: nothing changes.
     *
     * @return void
     */
    public function test_run_128_dry_run_then_the_approved_sittings(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        $sittings = [];
        $sittings[] = $this->failed_sitting('form');
        for ($i = 0; $i < 9; $i++) {
            $sittings[] = $this->failed_sitting('timelimit');
        }

        $before = $this->footprint();
        $dry = host_reconciliation::inventory($this->runid);
        $this->assertEquals($before, $this->footprint(), 'the dry run writes nothing');
        $this->assertCount(10, $dry);
        $verdicts = [];
        foreach ($sittings as [$id, $engine]) {
            $this->assertSame(host_reconciliation::COLLECT, $dry[$id]['action'], 'sitting ' . $id);
            $this->assertSame($engine, $dry[$id]['engineattemptid']);
            $this->assertSame([], $dry[$id]['defects']);
            $verdicts[] = $dry[$id]['verdict'];
        }
        $this->assertSame(['regular' => 1, 'technical' => 9], array_count_values($verdicts));
        $this->assertSame('host_timeout', $dry[$sittings[1][0]]['technical']);

        foreach ($sittings as [$id, $engine]) {
            $result = host_reconciliation::apply($id, $engine, 'CLARA run 128, approved', 2);
            $this->assertTrue($result['ok'] && $result['changed'], json_encode($result));
            $this->assertSame(attempt_scheduler::STATUS_COLLECTED, $result['status']);
            $this->assertSame($dry[$id]['verdict'], $result['verdict'], 'collected as the dry run judged');
        }
        foreach ($sittings as [$id, $engine, $userid]) {
            $row = $DB->get_record('local_catquizlab_attempt', ['id' => $id]);
            $this->assertNotEmpty($row->tracejson, 'the trace is stored');
            $this->assertSame(3, (int) $row->tries, 'not played again');
            $this->assertSame($engine, (int) $row->engineattemptid, 'the same engine attempt');
            $this->assertSame(
                0,
                $DB->count_records('local_catquiz_personparams', ['userid' => $userid]),
                'the estimate went, after the trace was stored'
            );
            // The host's technical end where it was one (#176 AK06), found while collecting; the cleanup's decision
            // (R2-P0-2); then the reconciliation with its outcome and the collection — recorded after it (0.7.93).
            $outcomes = array_column(attempt_history::of_attempt($id), 'outcome');
            $cleanup = \local_catquizlab\local\attempt_collector::CLEANUP_EVENT;
            $expected = $id === $sittings[0][0] ? [$cleanup, attempt_history::HOST_RECONCILED, attempt_history::COLLECTED]
                : [attempt_history::HOST_CLOSED, $cleanup, attempt_history::HOST_RECONCILED, attempt_history::COLLECTED];
            $this->assertSame($expected, array_slice($outcomes, -count($expected)));
        }
        $this->assertSame(
            1,
            $DB->count_records('adaptivequiz_attempt', ['userid' => $sittings[0][2]]),
            'no second engine attempt'
        );
        $this->assertSame(0, $DB->count_records('local_catquizlab_retired'));

        // Results take the regular one only (result_validity, completion contract).
        $regular = $DB->get_records_select('local_catquizlab_attempt', 'runid = :runid AND ' . $DB->sql_like(
            'completionjson',
            ':regular'
        ), ['runid' => $this->runid, 'regular' => '%"class":"regular"%']);
        $this->assertSame([$sittings[0][0]], array_map('intval', array_keys($regular)));

        // Twice: nothing changes.
        $after = $this->footprint();
        foreach ($sittings as [$id, $engine]) {
            $again = host_reconciliation::apply($id, $engine, 'again', 2);
            $this->assertTrue($again['ok']);
            $this->assertFalse($again['changed']);
        }
        $this->assertEquals($after, $this->footprint());
    }

    /**
     * What the server does not collect, and why: each case said, nothing written.
     *
     * @return void
     */
    public function test_what_is_not_collected_and_why(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();

        [$unbound] = $this->failed_sitting('timelimit', ['engineattemptid' => null]);
        [$open, $openengine] = $this->failed_sitting('timelimit');
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'inprogress', ['id' => $openengine]);
        [$foreign, $foreignengine] = $this->failed_sitting('timelimit');
        $DB->set_field('adaptivequiz_attempt', 'userid', $this->getDataGenerator()->create_user()->id, ['id' => $foreignengine]);
        [$otheractivity, $otherengine] = $this->failed_sitting('timelimit');
        $DB->set_field('adaptivequiz_attempt', 'instance', $this->instance + 1, ['id' => $otherengine]);
        [$othercontext, $contextengine] = $this->failed_sitting('timelimit');
        $DB->set_field('question_usages', 'contextid', 1, ['id' => $DB->get_field(
            'adaptivequiz_attempt',
            'uniqueid',
            ['id' => $contextengine]
        )]);
        [$othercomponent, $componentengine] = $this->failed_sitting('timelimit');
        $DB->set_field('question_usages', 'component', 'mod_quiz', ['id' => $DB->get_field(
            'adaptivequiz_attempt',
            'uniqueid',
            ['id' => $componentengine]
        )]);
        [$retired, $retiredengine] = $this->failed_sitting('timelimit');
        $this->assertTrue(sitting_recovery::decide($retired, sitting_recovery::NEW_GENERATION, 'replay', 0, 2)['ok']);
        $DB->set_field('local_catquizlab_attempt', 'engineattemptid', $retiredengine, ['id' => $retired]);
        [$leased] = $this->failed_sitting('timelimit', ['status' => attempt_scheduler::STATUS_RUNNING,
            'leaseowner' => 'w-1', 'leaseexpires' => time() + 300]);
        [$collected] = $this->failed_sitting('timelimit', ['status' => attempt_scheduler::STATUS_COLLECTED]);

        $before = $this->footprint();
        $expected = [
            $unbound => 'not-bound',
            $open => 'engine-not-complete',
            $foreign => 'foreign-user',
            $otheractivity => 'foreign-instance',
            $othercontext => 'quba-foreign-context',
            $othercomponent => 'quba-foreign-component',
            $retired => 'retired-engine-attempt',
            $leased => 'status:' . attempt_scheduler::STATUS_RUNNING,
            $collected => 'status:' . attempt_scheduler::STATUS_COLLECTED,
        ];
        foreach ($expected as $id => $reason) {
            $state = host_reconciliation::assess($id);
            $this->assertSame(host_reconciliation::NONE, $state['action'], 'sitting ' . $id);
            $this->assertSame($reason, $state['reason'], 'sitting ' . $id);
        }
        // Applied anyway, with the bound attempt as "approved": refused, nothing written.
        foreach ([$open => $openengine, $foreign => $foreignengine, $othercontext => $contextengine] as $id => $engine) {
            $this->assertFalse(host_reconciliation::apply($id, $engine, 'try', 2)['changed']);
        }
        $this->assertEquals($before, $this->footprint());
    }

    /**
     * Applied with another engine attempt than the one bound: refused (the operator approved something else).
     *
     * @return void
     */
    public function test_an_unapproved_engine_attempt_is_refused(): void {
        $this->resetAfterTest();
        $this->make_run();
        [$id, $engine] = $this->failed_sitting('form');
        $before = $this->footprint();

        $this->assertSame('not-the-approved-engine-attempt', host_reconciliation::apply($id, $engine + 1, 'x', 2)['reason']);
        $this->assertSame('no-note', host_reconciliation::apply($id, $engine, ' ', 2)['reason']);
        $this->assertEquals($before, $this->footprint());
    }

    /**
     * A failure report while the host completed the attempt (the last answer arrived, its response did not): the retry
     * decision collects it instead of queuing it again; with the attempt still open it is retried as before.
     *
     * @return void
     */
    public function test_the_retry_decision_collects_a_complete_engine_attempt(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        $running = ['status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'leaseowner' => 'w-1',
            'leaseexpires' => time() + 300];
        [$complete, $engine, $userid] = $this->failed_sitting('form', $running);
        [$open, $openengine] = $this->failed_sitting('form', $running);
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'inprogress', ['id' => $openengine]);

        $this->assertSame(attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::retry_or_fail($complete));
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, attempt_scheduler::retry_or_fail($open));

        $row = $DB->get_record('local_catquizlab_attempt', ['id' => $complete]);
        $this->assertSame(1, (int) $row->tries, 'not played again');
        $this->assertSame('regular', json_decode($row->completionjson, true)['class']);
        $this->assertSame(0, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]));
        $last = array_values(array_filter(
            attempt_history::of_attempt($complete),
            static fn(array $r): bool => $r['outcome'] === attempt_history::HOST_RECONCILED
        ));
        $this->assertCount(1, $last);
        $this->assertSame('reconcile-before-retry', $last[0]['reasoncode']);
        $this->assertNotContains(attempt_history::REQUEUED, array_column(attempt_history::of_attempt($complete), 'outcome'));
        // The open one keeps its estimate: it goes on from it (#174).
        $this->assertSame(1, $DB->count_records('local_catquiz_personparams', ['userid' => (int) $DB->get_field(
            'adaptivequiz_attempt',
            'userid',
            ['id' => $openengine]
        )]));
    }

    /**
     * "Discard and start again" (#181 AK06, decision of 30.11.2026): the engine attempt is retired, not deleted, the
     * person's estimate goes, the sitting is queued with its tries cleared and no binding — its next execution starts a
     * new engine attempt. Done twice, nothing changes; refused for a running sitting and where the activity is gone.
     *
     * @return void
     */
    public function test_discard_and_start_again(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        [$id, $engine, $userid] = $this->failed_sitting('timelimit');
        [$running] = $this->failed_sitting('timelimit', ['status' => attempt_scheduler::STATUS_RUNNING,
            'leaseowner' => 'w-1', 'leaseexpires' => time() + 300]);

        $this->assertSame('no-note', sitting_recovery::discard_and_restart($id, ' ')['reason']);
        $done = sitting_recovery::discard_and_restart($id, 'start again', 2);
        $this->assertTrue($done['ok'] && $done['changed']);
        $this->assertSame([$engine], $done['retired']);
        $row = $DB->get_record('local_catquizlab_attempt', ['id' => $id]);
        $this->assertSame(
            [attempt_scheduler::STATUS_QUEUED, 0, null, null],
            [(int) $row->status, (int) $row->tries, $row->engineattemptid, $row->lasterror]
        );
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $engine]), 'the engine attempt stays');
        $this->assertTrue($DB->record_exists('local_catquizlab_retired', ['attemptid' => $id, 'engineattemptid' => $engine]));
        $this->assertSame(0, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]));
        $outcomes = array_column(attempt_history::of_attempt($id), 'outcome');
        $this->assertSame([attempt_history::DECIDED, attempt_history::REQUEUED], array_slice($outcomes, -2));
        // Not collected by the reconciliation now: its engine attempt is retired, and it is not bound any more.
        $this->assertSame('not-bound', host_reconciliation::assess($id)['reason']);

        $again = sitting_recovery::discard_and_restart($id, 'again', 2);
        $this->assertSame([true, false], [$again['ok'], $again['changed']]);
        $this->assertSame(
            'status:' . attempt_scheduler::STATUS_RUNNING,
            sitting_recovery::discard_and_restart($running, 'x', 2)['reason']
        );

        [$other] = $this->failed_sitting('timelimit');
        $DB->delete_records('course_modules', ['id' => $this->cmid]);
        $this->assertSame('not-restartable', sitting_recovery::discard_and_restart($other, 'x', 2)['reason']);
        $this->assertSame(attempt_scheduler::STATUS_FAILED, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $other]
        ));
    }

    /**
     * "Discard and start again" against what the person was shown, and with an engine attempt still open on the host
     * (order of 01.12.2026 §3.1): an engine attempt that came since the confirmation page is refused and nothing is
     * done; the open one is ended by the host's own way for a new start (stop code "restarted"), then retired, and the
     * sitting queued — its next execution cannot continue it. Cut off between the two, the reconciliation does not
     * collect the restarted attempt; discarding again completes the decision.
     *
     * @return void
     */
    public function test_discard_confirms_what_was_shown_and_ends_the_open_host_attempt(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        [$id, $engine, $userid] = $this->failed_sitting('timelimit');
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'inprogress', ['id' => $engine]);
        $DB->set_field('adaptivequiz_attempt', 'stopcode', null, ['id' => $engine]);

        // Shown: nothing (the page was opened before the attempt existed): refused, nothing done.
        $this->assertSame('changed-since-shown', sitting_recovery::discard_and_restart($id, 'x', 2, [])['reason']);
        $this->assertSame('inprogress', $DB->get_field('adaptivequiz_attempt', 'attemptstate', ['id' => $engine]));
        $this->assertFalse($DB->record_exists('local_catquizlab_retired', ['attemptid' => $id]));

        // Cut off after the host ended it: the sweep and the dry run leave it alone.
        $actions = '\\mod_adaptivequiz\\local\\attempt\\resume_actions';
        require_once($GLOBALS['CFG']->dirroot . '/mod/adaptivequiz/locallib.php');
        $done = sitting_recovery::discard_and_restart($id, 'start again', 2, [$engine]);
        $this->assertTrue($done['ok'] && $done['changed'], json_encode($done));
        $this->assertSame([$engine], $done['ended']);
        $this->assertSame([$engine], $done['retired']);
        $host = $DB->get_record('adaptivequiz_attempt', ['id' => $engine], 'attemptstate, stopcode');
        $this->assertSame(['complete', 'restarted'], [$host->attemptstate, $host->stopcode]);
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $id]
        ));

        // The window between: a sitting still failed and bound to an attempt the host ended for a restart.
        [$cut, $cutengine] = $this->failed_sitting('timelimit');
        $DB->set_field('adaptivequiz_attempt', 'stopcode', 'restarted', ['id' => $cutengine]);
        $this->assertSame('host-restarted', host_reconciliation::assess($cut)['reason']);
        $done = sitting_recovery::discard_and_restart($cut, 'again', 2, [$cutengine]);
        $this->assertTrue($done['changed']);
        $this->assertSame([], $done['ended'], 'complete already');
        $this->assertTrue(class_exists($actions));
    }

    /**
     * The sweep: armed on its first run, it leaves everything that exists then alone (historical data: CLI only), by
     * id since 0.7.93 — an old sitting changed later for another reason is still historical (until 0.7.92 the sweep
     * went by the time of the last change and took it). A sitting created after arming, failed while its host
     * completed, is collected on the next tick, once. Arming twice keeps the first cutoff.
     *
     * @return void
     */
    public function test_the_sweep_takes_only_what_failed_since_it_was_armed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        unset_config(host_reconciliation::SINCE, 'local_catquizlab');
        unset_config(host_reconciliation::SINCE_ID, 'local_catquizlab');
        [$historical] = $this->failed_sitting('timelimit');

        $armed = host_reconciliation::sweep(1000000000 + 5000000);
        $this->assertSame(0, $armed['collected']);
        $this->assertSame(1000000000 + 5000000, (int) get_config('local_catquizlab', host_reconciliation::SINCE));
        $this->assertSame($historical, (int) get_config('local_catquizlab', host_reconciliation::SINCE_ID));
        // A concurrent arming (the time set, the id not yet read by it): the cutoff stays.
        [$between] = $this->failed_sitting('timelimit');
        unset_config(host_reconciliation::SINCE, 'local_catquizlab');
        host_reconciliation::sweep();
        $this->assertSame($historical, (int) get_config('local_catquizlab', host_reconciliation::SINCE_ID));
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_COLLECTED, ['id' => $between]);

        // The historical sitting changed later by something else: still historical.
        $DB->set_field('local_catquizlab_attempt', 'timemodified', time(), ['id' => $historical]);
        [$fresh] = $this->failed_sitting('timelimit', ['timemodified' => time() - 10]);
        $swept = host_reconciliation::sweep();
        $this->assertSame([1, 1], [$swept['looked'], $swept['collected']]);
        $this->assertSame(attempt_scheduler::STATUS_COLLECTED, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $fresh]
        ));
        $this->assertSame(attempt_scheduler::STATUS_FAILED, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $historical]
        ), 'historical: left to the CLI');
        $this->assertSame(0, host_reconciliation::sweep()['collected'], 'once');
    }

    /**
     * The production results path after the run 128 reconciliation (order of 01.12.2026 §4.1): the observations the
     * results page, the export and the aggregation read (results_query) hold the ten sittings; one is valid, nine are
     * invalid as technical ends — not by a check of this test's own, by result_validity. The valid-only view holds one.
     *
     * @return void
     */
    public function test_the_results_path_counts_one_result_and_nine_technical_ends(): void {
        $this->resetAfterTest();
        $this->make_run();
        $pairs = [$this->failed_sitting('form')];
        for ($i = 0; $i < 9; $i++) {
            $pairs[] = $this->failed_sitting('timelimit');
        }
        foreach ($pairs as [$id, $engine]) {
            $this->assertTrue(host_reconciliation::apply($id, $engine, 'results path', 2)['changed']);
        }
        \local_catquizlab\local\results_query::reset_caches();
        $all = new \local_catquizlab\local\results_query(['runid' => $this->runid,
            'validity' => \local_catquizlab\local\result_validity::ALL]);
        $rows = iterator_to_array($all->each_observation(), false);
        $this->assertCount(10, $rows);
        $valid = array_values(array_filter($rows, static fn(array $r): bool => !empty($r['valid'])));
        $this->assertCount(1, $valid);
        $reasons = [];
        foreach ($rows as $row) {
            if (empty($row['valid'])) {
                $reasons[] = (string) $row['validityreason'] . ',' . implode(',', (array) ($row['validityreasons'] ?? []));
            }
        }
        $this->assertCount(9, $reasons);
        foreach ($reasons as $reason) {
            $this->assertStringContainsString(\local_catquizlab\local\result_validity::COMPLETION_TECHNICAL, $reason);
        }
        $only = new \local_catquizlab\local\results_query(['runid' => $this->runid,
            'validity' => \local_catquizlab\local\result_validity::VALID]);
        $this->assertCount(1, iterator_to_array($only->each_observation(), false));
    }

    /**
     * Mixed ends through every results path (re-audit 03.12.2026 §3.9, #179 AK03/DoD04): two regular ends (the whole
     * form), two technical (closed by the host's time limit), one incomplete (the engine's "no more questions" after 3 of
     * the form) and one end nobody knows. The selection of all: six observations, each with its class in its reasons;
     * of the valid: the two regular ones; of the invalid: the three technical and incomplete; of the unknown: the one.
     * The export counts six of all and two of the valid, and the CSV of the valid has their two rows. The aggregate:
     * its figures from the two, the share 2 of 6 with the four excluded by reason — the denominator said, not changed.
     * Nothing of the models touched. Written as a golden: the paths were right; no defect found here.
     *
     * @return void
     */
    public function test_mixed_ends_are_counted_alike_in_selection_export_and_aggregate(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        $ends = ['form', 'form', 'timelimit', 'timelimit', 'incomplete', 'unknown'];
        foreach ($ends as $end) {
            [$id, $engine] = $this->failed_sitting($end);
            $this->assertTrue(host_reconciliation::apply($id, $engine, 'mixed golden', 2)['changed'], $end);
        }
        $classes = array_count_values(array_map(
            static fn($r): string => (string) (json_decode((string) $r->completionjson, true)['class'] ?? 'none'),
            $DB->get_records('local_catquizlab_attempt', ['runid' => $this->runid], 'id', 'id, completionjson')
        ));
        ksort($classes);
        $this->assertSame([\local_catquizlab\local\completion_contract::INCOMPLETE => 1,
            \local_catquizlab\local\completion_contract::REGULAR => 2, \local_catquizlab\local\completion_contract::TECHNICAL => 2,
            \local_catquizlab\local\completion_contract::UNKNOWN => 1], $classes);

        \local_catquizlab\local\results_query::reset_caches();
        \local_catquizlab\local\results_export::reset_caches();
        $runid = $this->runid;
        $query = static fn(string $validity) => new \local_catquizlab\local\results_query(['runid' => $runid,
            'validity' => $validity]);
        $rows = iterator_to_array($query(\local_catquizlab\local\result_validity::ALL)->each_observation(), false);
        $this->assertCount(6, $rows);
        $why = [];
        foreach ($rows as $row) {
            if (!empty($row['valid'])) {
                $why[] = 'valid';
                continue;
            }
            // The reason is a list (validity reasons joined by commas): the end's class is one of them.
            $reasons = array_merge(explode(',', (string) $row['validityreason']), (array) ($row['validityreasons'] ?? []));
            foreach (
                [\local_catquizlab\local\result_validity::COMPLETION_TECHNICAL,
                    \local_catquizlab\local\result_validity::COMPLETION_INCOMPLETE,
                    \local_catquizlab\local\result_validity::COMPLETION_UNKNOWN] as $reason
            ) {
                if (in_array($reason, $reasons, true)) {
                    $why[] = $reason;
                    continue 2;
                }
            }
            $why[] = 'other: ' . implode(',', $reasons);
        }
        sort($why);
        $this->assertSame(['completion_incomplete', 'completion_technical', 'completion_technical', 'completion_unknown',
            'valid', 'valid'], $why);
        $this->assertCount(2, iterator_to_array(
            $query(\local_catquizlab\local\result_validity::VALID)->each_observation(),
            false
        ));
        // Invalid: the technical and the incomplete ends; the end nobody knows is data missing — unknown, its own
        // selection. Valid, invalid and unknown add up to all: no observation lost, none counted twice.
        $this->assertCount(3, iterator_to_array(
            $query(\local_catquizlab\local\result_validity::INVALID)->each_observation(),
            false
        ));
        $this->assertCount(1, iterator_to_array(
            $query(\local_catquizlab\local\result_validity::UNKNOWN)->each_observation(),
            false
        ));

        // The export: the same counts at the level of the sittings, and the CSV of the valid has their two rows.
        $level = \local_catquizlab\local\results_export::LEVEL_ATTEMPT;
        $this->assertSame(6, \local_catquizlab\local\results_export::row_count($query('all'), $level));
        $this->assertSame(2, \local_catquizlab\local\results_export::row_count($query('valid'), $level));
        $csv = \local_catquizlab\local\results_export::to_csv(
            \local_catquizlab\local\results_export::dataset($query('valid'), $level)
        );
        $lines = array_values(array_filter(explode("\n", trim($csv)), static fn(string $l): bool => $l !== ''
            && $l[0] !== '#'));
        $this->assertCount(1 + 2, $lines, 'the header and the two valid sittings');

        // The aggregate: figures from the two, the share of all six with the four excluded by their reasons.
        \local_catquizlab\local\result_aggregator::aggregate($this->runid);
        $share = $DB->get_record('local_catquizlab_result', ['runid' => $this->runid, 'metric' => 'validshare',
            'scope' => 'run']);
        $this->assertNotFalse($share);
        $detail = json_decode((string) $share->detailjson, true);
        $this->assertSame([2, 6], [$detail['valid'], $detail['total']]);
        $this->assertSame(4, array_sum(array_map('intval', (array) $detail['excluded'])), json_encode($detail['excluded']));
    }

    /**
     * The dry run is purely read (order of 01.12.2026 §3.1): no database write, no event, no history, for every kind
     * of sitting the inventory looks at.
     *
     * @return void
     */
    public function test_the_dry_run_writes_nothing_and_triggers_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        $this->failed_sitting('form');
        $this->failed_sitting('timelimit');
        [, $foreign] = $this->failed_sitting('timelimit');
        $DB->set_field('adaptivequiz_attempt', 'userid', $this->getDataGenerator()->create_user()->id, ['id' => $foreign]);
        $before = $this->footprint();
        $writes = $DB->perf_get_writes();
        $sink = $this->redirectEvents();
        $inventory = host_reconciliation::inventory($this->runid);
        $this->assertCount(3, $inventory);
        $this->assertSame(0, $sink->count(), 'no event');
        $sink->close();
        $this->assertSame($writes, $DB->perf_get_writes(), 'no write');
        $this->assertEquals($before, $this->footprint());
    }

    /**
     * Arm the sweep now: what exists is historical, what comes after is its.
     *
     * @return void
     */
    protected function arm(): void {
        global $DB;

        set_config(host_reconciliation::SINCE, time() - 3600, 'local_catquizlab');
        set_config(host_reconciliation::SINCE_ID, (int) $DB->get_field_sql(
            'SELECT MAX(id) FROM {local_catquizlab_attempt}'
        ), 'local_catquizlab');
        unset_config(host_reconciliation::CURSOR, 'local_catquizlab');
    }

    /**
     * No starvation (order of 01.12.2026 §3.1): 25 sittings that cannot be collected (another account's engine
     * attempt) ahead of 50 that can. Until 0.7.92 every tick took the same lowest 25 and collected nothing, for good.
     * With the cursor every sitting is looked at in turn: the 50 are collected, the 25 are skipped with their reason
     * and stay as they are.
     *
     * @return void
     */
    public function test_twenty_five_that_cannot_be_collected_do_not_keep_fifty_out(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        $this->arm();
        $blocked = [];
        for ($i = 0; $i < host_reconciliation::SWEEP_LIMIT; $i++) {
            [$id, $engine] = $this->failed_sitting('timelimit', ['timemodified' => time() - 60]);
            $DB->set_field('adaptivequiz_attempt', 'userid', $this->getDataGenerator()->create_user()->id, ['id' => $engine]);
            $blocked[] = $id;
        }
        $good = [];
        for ($i = 0; $i < 50; $i++) {
            $good[] = $this->failed_sitting('timelimit', ['timemodified' => time() - 60])[0];
        }
        $ticks = [];
        $reasons = [];
        for ($t = 0; $t < 5; $t++) {
            $tick = host_reconciliation::sweep();
            $ticks[] = [$tick['looked'], $tick['collected'], count($tick['skipped'])];
            $reasons += $tick['skipped'];
        }
        $this->assertSame([[25, 0, 25], [25, 25, 0], [25, 25, 0], [25, 0, 25], [25, 0, 25]], $ticks);
        [$insql, $params] = $DB->get_in_or_equal($good);
        $this->assertSame(50, $DB->count_records_select(
            'local_catquizlab_attempt',
            "id {$insql} AND status = ?",
            array_merge($params, [attempt_scheduler::STATUS_COLLECTED])
        ));
        [$insql, $params] = $DB->get_in_or_equal($blocked);
        $this->assertSame(25, $DB->count_records_select(
            'local_catquizlab_attempt',
            "id {$insql} AND status = ?",
            array_merge($params, [attempt_scheduler::STATUS_FAILED])
        ));
        $this->assertSame($blocked, array_keys($reasons));
        $this->assertNotContains('', $reasons);
        // Each tick that did or skipped something left one structured event (#176), with ids and codes only.
        $events = $DB->get_records('local_catquizlab_runlog', ['runid' => 0, 'event' => run_log::RECONCILE_SWEEP], 'id');
        $this->assertCount(5, $events);
        $first = json_decode(reset($events)->detail, true);
        $this->assertSame([25, 0, 25], [$first['looked'], $first['collected'], count($first['skipped'])]);
    }

    /**
     * A process that dies after the trace is stored and before the person's engine parameters go (order of 01.12.2026
     * §3.1, #174 AK02, R2-P0-2): the sitting is collected with its trace, the parameters are still there, everything
     * after the trace is pending (7). The sweep resumes it a minute later: the parameters go, once; the run's record of
     * ends and the terminal history row the dead process did not write are written, once. Not while another sitting of
     * the same account sharing a context is open: then the parameters may be that sitting's.
     *
     * @return void
     */
    public function test_a_crash_after_the_trace_leaves_a_cleanup_the_sweep_resumes(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        $this->arm();
        [$id, $engine, $userid] = $this->failed_sitting('form');
        \local_catquizlab\local\attempt_collector::simulate('aftertrace', static function (): void {
            throw new \moodle_exception('process died');
        });
        try {
            host_reconciliation::apply($id, $engine, 'crash test', 2);
            $this->fail('the simulated crash');
        } catch (\moodle_exception $e) {
            $this->assertSame('process died', $e->errorcode);
        } finally {
            \local_catquizlab\local\attempt_collector::simulate('aftertrace', null);
        }
        $row = $DB->get_record('local_catquizlab_attempt', ['id' => $id], 'status, paramcleanup, tracejson');
        $this->assertSame([attempt_scheduler::STATUS_COLLECTED, 7], [(int) $row->status, (int) $row->paramcleanup]);
        $this->assertNotNull($row->tracejson);
        $this->assertSame(1, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]), 'left by the crash');
        $this->assertSame(0, $this->collected_rows($id), 'the dead process wrote no terminal row');

        // Within the minute: not yet (a collector may still be at it).
        $this->assertSame(0, host_reconciliation::sweep()['cleaned']);
        // Another sitting of the same account in play: deferred.
        $other = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $this->runid,
            'personid' => $DB->get_field('local_catquizlab_attempt', 'personid', ['id' => $id]),
            'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'timecreated' => time(), 'timemodified' => time()]);
        $DB->set_field('local_catquizlab_attempt', 'timemodified', time() - 120, ['id' => $id]);
        $this->assertSame(0, host_reconciliation::sweep()['cleaned']);
        $this->assertSame(1, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]), 'deferred');
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_COLLECTED, ['id' => $other]);

        $DB->set_field('local_catquizlab_attempt', 'timemodified', time() - 120, ['id' => $id]);
        $this->assertSame(1, host_reconciliation::sweep()['cleaned']);
        $this->assertSame(0, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]));
        $this->assertSame(0, (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $id]));
        $this->assertSame(1, $this->collected_rows($id), 'the terminal row, written by the sweep');
        $this->assertSame(1, $this->ends_recorded($id), 'the record of ends, once');
        $history = count(attempt_history::of_attempt($id));
        $DB->set_field('local_catquizlab_attempt', 'timemodified', time() - 120, ['id' => $id]);
        $this->assertSame(0, host_reconciliation::sweep()['cleaned'], 'once');
        $this->assertSame($history, count(attempt_history::of_attempt($id)), 'no second history');
        $this->assertSame(attempt_scheduler::STATUS_COLLECTED, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $id]
        ));
    }

    /**
     * The terminal "collected" rows of a sitting.
     *
     * @param int $id The sitting.
     * @return int
     */
    protected function collected_rows(int $id): int {
        global $DB;

        return $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $id, 'outcome' => attempt_history::COLLECTED]);
    }

    /**
     * The sitting's lines in its run's record of ends (moodledata).
     *
     * @param int $id The sitting.
     * @return int
     */
    protected function ends_recorded(int $id): int {
        global $DB;

        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $this->runid]);
        $file = \local_catquizlab\local\artefact_store::run_dir($experimentid, $this->runid) . '/reasons.jsonl';
        if (!is_readable($file)) {
            return 0;
        }
        $n = 0;
        foreach (file($file) as $line) {
            $row = json_decode($line, true);
            $n += (int) ($row['attemptid'] ?? 0) === $id && ($row['outcome'] ?? '') === attempt_history::COLLECTED ? 1 : 0;
        }

        return $n;
    }

    /**
     * R2-P0-2: a process dying at any point after the trace is stored — before the parameters go, after they went,
     * after the record of ends, before its caller wrote the terminal row — leaves what it did not finish pending, and
     * the sweep finishes exactly that: the parameters gone, one record of ends, one terminal row, the flag 0. A second
     * sweep changes nothing. Uninterrupted, the collection leaves nothing to the sweep.
     *
     * @return void
     */
    public function test_every_crash_point_after_the_trace_is_finished_once(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        $this->arm();
        $collector = \local_catquizlab\local\attempt_collector::class;
        foreach (['aftertrace' => 7, 'afterparams' => 6, 'afterartefact' => 4, '' => 0] as $fault => $pending) {
            [$id, $engine, $userid] = $this->failed_sitting('form');
            if ($fault !== '') {
                $collector::simulate($fault, static function (): void {
                    throw new \moodle_exception('process died');
                });
            }
            try {
                host_reconciliation::apply($id, $engine, 'crash at ' . $fault, 2);
                $this->assertSame('', $fault, 'no crash simulated');
            } catch (\moodle_exception $e) {
                $this->assertSame('process died', $e->errorcode);
            } finally {
                if ($fault !== '') {
                    $collector::simulate($fault, null);
                }
            }
            $this->assertSame($pending, (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $id]), $fault);
            $this->assertSame($pending & 1 ? 1 : 0, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]));
            $this->assertSame($pending & 2 ? 0 : 1, $this->ends_recorded($id), $fault . ': record of ends');
            $this->assertSame($pending & 4 ? 0 : 1, $this->collected_rows($id), $fault . ': terminal row');

            $DB->set_field('local_catquizlab_attempt', 'timemodified', time() - 120, ['id' => $id]);
            host_reconciliation::sweep();
            $this->assertSame(0, (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $id]), $fault);
            $this->assertSame(0, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]), $fault);
            $this->assertSame(1, $this->ends_recorded($id), $fault . ': one record of ends');
            $this->assertSame(1, $this->collected_rows($id), $fault . ': one terminal row');
            $this->assertSame(attempt_scheduler::STATUS_COLLECTED, (int) $DB->get_field(
                'local_catquizlab_attempt',
                'status',
                ['id' => $id]
            ));
            $before = [count(attempt_history::of_attempt($id)), $this->ends_recorded($id)];
            $DB->set_field('local_catquizlab_attempt', 'timemodified', time() - 120, ['id' => $id]);
            host_reconciliation::sweep();
            $this->assertSame(
                $before,
                [count(attempt_history::of_attempt($id)), $this->ends_recorded($id)],
                $fault . ': idempotent'
            );
        }
    }

    /**
     * The record of ends is not written — a full disk, a write cut off halfway (#176 AK06/DoD04, re-audit 03.12.2026
     * §3.4): the collection is not finished as documented. Its bit stays, the decision "artefact:not-written" is in the
     * history once, the trace and the result are kept; the sweep writes it once the write works again, and a partial
     * line from the failed write does not count as the line. RED with artefact_store.php and attempt_collector.php of
     * 0.7.95: the bit was cleared whatever the write did.
     *
     * @return void
     */
    public function test_a_failed_write_of_the_record_of_ends_stays_pending_until_it_is_written(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        $this->arm();
        [$id, $engine] = $this->failed_sitting('form');
        $store = \local_catquizlab\local\artefact_store::class;
        // The write is cut off: half a line reaches the file, then the process sees the error.
        $store::simulate('write', static function (string $file, string $line): void {
            check_dir_exists(dirname($file), true, true);
            file_put_contents($file, substr($line, 0, 20), FILE_APPEND);
            throw new \moodle_exception('disk full');
        });
        try {
            host_reconciliation::apply($id, $engine, 'record of ends not written', 2);
        } finally {
            $store::simulate('write', null);
        }
        $this->assertDebuggingCalled();
        $this->assertSame(
            2,
            (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $id]) & 2,
            'the record of ends still pending'
        );
        $this->assertSame(0, $this->ends_recorded($id), 'no complete line');
        $this->assertSame(attempt_scheduler::STATUS_COLLECTED, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $id]
        ), 'the result is kept');
        $this->assertNotEmpty($DB->get_field('local_catquizlab_attempt', 'tracejson', ['id' => $id]));
        $this->assertSame(1, $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $id,
            'reasoncode' => 'artefact:not-written']));

        $DB->set_field('local_catquizlab_attempt', 'timemodified', time() - 120, ['id' => $id]);
        host_reconciliation::sweep();
        $this->assertSame(0, (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $id]));
        $this->assertSame(1, $this->ends_recorded($id), 'one complete line');
        $DB->set_field('local_catquizlab_attempt', 'timemodified', time() - 120, ['id' => $id]);
        host_reconciliation::sweep();
        $this->assertSame(1, $this->ends_recorded($id), 'once');
    }

    /**
     * One line per execution, not per try counter (#176 AK06): a breaker release sets the counter back, and the next
     * execution of the sitting has the counter of an earlier one; its end is still recorded. RED with
     * artefact_store.php of 0.7.95: the line of the earlier execution with the same counter was taken for it.
     *
     * @return void
     */
    public function test_the_record_of_ends_is_kept_per_execution_not_per_try_counter(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        [$id] = $this->failed_sitting('form');
        $store = \local_catquizlab\local\artefact_store::class;
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'tries' => 1, 'executionid' => 501]);
        $store::document_once($id, attempt_history::COLLECTED, 'stop:test');
        $store::document_once($id, attempt_history::COLLECTED, 'stop:test');
        $this->assertSame(1, $this->ends_recorded($id), 'once for the execution');
        // Released, the counter back at 0, played again: its first try is 1 again, its execution a new one.
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'tries' => 1, 'executionid' => 777]);
        $store::document_once($id, attempt_history::COLLECTED, 'stop:test');
        $this->assertSame(2, $this->ends_recorded($id), 'the new execution\'s end recorded too');
        $this->assertSame($store::PRESENT, $store::document_once($id, attempt_history::COLLECTED, 'stop:test'));
    }

    /**
     * A cancelled sitting of the same account can be resumed (#165) and continue from the same person parameters: the
     * cleanup waits for it as long as its run is cancelled and resumable (#174 AK02, re-audit 03.12.2026 §3.2), and only
     * once its experiment is being deleted is it given up for good. RED with attempt_collector.php of 0.7.95: CANCELLED
     * was left out of the open sittings, the parameters went at once.
     *
     * @return void
     */
    public function test_the_cleanup_waits_for_a_cancelled_sitting_that_can_still_be_resumed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        $collector = \local_catquizlab\local\attempt_collector::class;
        [$id, , $userid] = $this->failed_sitting('form');
        $personid = (int) $DB->get_field('local_catquizlab_attempt', 'personid', ['id' => $id]);
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'status' => attempt_scheduler::STATUS_COLLECTED,
            'tracejson' => '{"items":[]}', 'paramcleanup' => 1]);
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $experiment = $generator->create_experiment();
        // The account's other sitting: in a run an operator stopped, of the same contexts.
        $stopped = (int) $generator->create_run(['status' => registry::STATUS_CANCELLED,
            'experimentid' => (int) $experiment->id])->id;
        $contextid = (int) $DB->get_field('local_catquizlab_scalemap', 'contextid', ['runid' => $this->runid], IGNORE_MULTIPLE);
        $generator->create_root_scale($stopped, $contextid);
        $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $stopped, 'personid' => $personid,
            'status' => attempt_scheduler::STATUS_CANCELLED, 'tries' => 1, 'timecreated' => time(), 'timemodified' => time()]);
        $before = $DB->count_records('local_catquiz_personparams', ['userid' => $userid]);
        $this->assertGreaterThan(0, $before);

        $this->assertSame('deferred:account-sitting-open', $collector::cleanup_params($id), 'resumable: wait');
        $this->assertSame($before, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]));

        // Its experiment is being deleted: given up for good, the cleanup goes on.
        $DB->set_field('local_catquizlab_experiment', 'timedeleting', time(), ['id' => $experiment->id]);
        $this->assertSame('done', $collector::cleanup_params($id));
        $this->assertSame(0, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]));
    }

    /**
     * R2-P0-2 (#174 AK02, #178 AK04): the parameters stay while another sitting of the same account whose run shares
     * a context is anything but collected, validated or cancelled — queued, held, waiting for its trace, running — or
     * when that run's scope is unknown; a sitting of the account in a run with other contexts is no reason to wait.
     * Fail-closed: no account, no scope, or the claim lock not free: held, never cleared as done. Each decision is kept
     * once in the history, with what it expected and found.
     *
     * @return void
     */
    public function test_the_cleanup_waits_for_what_may_still_need_the_parameters(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->make_run();
        $collector = \local_catquizlab\local\attempt_collector::class;
        [$id, , $userid] = $this->failed_sitting('form');
        $personid = (int) $DB->get_field('local_catquizlab_attempt', 'personid', ['id' => $id]);
        // Collected, its trace stored, the parameters still to go.
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'status' => attempt_scheduler::STATUS_COLLECTED,
            'tracejson' => '{"items":[]}', 'paramcleanup' => 1]);
        $other = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $this->runid, 'personid' => $personid,
            'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0, 'timecreated' => time(), 'timemodified' => time()]);
        foreach (
            [attempt_scheduler::STATUS_QUEUED, attempt_scheduler::STATUS_FAILED, attempt_scheduler::STATUS_TRACEPENDING,
                attempt_scheduler::STATUS_RUNNING] as $status
        ) {
            $DB->set_field('local_catquizlab_attempt', 'status', $status, ['id' => $other]);
            $this->assertSame('deferred:account-sitting-open', $collector::cleanup_params($id), "other sitting {$status}");
            $this->assertSame(1, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]));
            $this->assertSame(1, (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $id]));
        }
        // A run of other contexts: no reason to wait. A run whose scope is unknown: a reason.
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $elsewhere = (int) $generator->create_run()->id;
        $DB->set_field('local_catquizlab_attempt', 'runid', $elsewhere, ['id' => $other]);
        $this->assertSame('deferred:account-sitting-open', $collector::cleanup_params($id), 'unknown scope');
        $generator->create_root_scale($elsewhere);
        // Fail-closed: the claim lock held elsewhere (two holders in one process need the file lock factory).
        $CFG->lock_factory = '\core\lock\file_lock_factory';
        $claim = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', 0);
        try {
            $this->assertSame('deferred:claim-lock-busy', $collector::cleanup_params($id));
        } finally {
            $claim->release();
        }
        $this->assertSame('done', $collector::cleanup_params($id), 'other contexts');
        $this->assertSame(0, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]));
        $this->assertSame(0, (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $id]));
        // In the order they were written: a select without ORDER BY has none (PostgreSQL returned 'done' first, CI
        // 7351aca, Moodle 4.5, PHP 8.3).
        $decisions = $DB->get_fieldset_sql(
            'SELECT reasoncode FROM {local_catquizlab_attemptlog} WHERE attemptid = :id AND outcome = :o ORDER BY id',
            ['id' => $id, 'o' => $collector::CLEANUP_EVENT]
        );
        $this->assertSame(
            ['deferred:account-sitting-open', 'deferred:claim-lock-busy', 'done'],
            $decisions,
            'each decision once, in order'
        );
        $last = $DB->get_record_select(
            'local_catquizlab_attemptlog',
            'attemptid = :id AND outcome = :o AND reasoncode = :d',
            ['id' => $id, 'o' => $collector::CLEANUP_EVENT, 'd' => 'done']
        );
        $facts = json_decode((string) $last->diagnosis, true)['cleanup'];
        $this->assertSame($userid, $facts['expected']['userid']);
        $this->assertSame([1, 0], [$facts['found']['before'], $facts['found']['after']]);

        // No account, no scope: held, not done.
        [$id2, , $userid2] = $this->failed_sitting('form');
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id2, 'status' => attempt_scheduler::STATUS_COLLECTED,
            'tracejson' => '{"items":[]}', 'paramcleanup' => 1]);
        $DB->set_field('local_catquizlab_person', 'moodleuserid', null, ['id' => $DB->get_field(
            'local_catquizlab_attempt',
            'personid',
            ['id' => $id2]
        )]);
        $this->assertSame('blocked:no-account', $collector::cleanup_params($id2));
        $this->assertSame(1, (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $id2]));
        $DB->set_field('local_catquizlab_person', 'moodleuserid', $userid2, ['id' => $DB->get_field(
            'local_catquizlab_attempt',
            'personid',
            ['id' => $id2]
        )]);
        $DB->set_field('local_catquizlab_scalemap', 'contextid', 0, ['runid' => $this->runid]);
        $this->assertSame('blocked:no-scope', $collector::cleanup_params($id2));
        $this->assertSame(1, $DB->count_records('local_catquiz_personparams', ['userid' => $userid2]));
        $this->assertSame(1, (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $id2]));
    }

    /**
     * R2-P0-2: sittings the cleanup must wait for keep no other out — the sweep takes the oldest first and sends a
     * deferred one to the back of the line. 30 deferred ahead of 5 ready, ten per tick: the 5 are done in the fourth
     * tick — as soon as the 30 ahead of them were each looked at once — and the 30 stay pending.
     *
     * @return void
     */
    public function test_deferred_cleanups_do_not_keep_the_others_waiting(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        $collector = \local_catquizlab\local\attempt_collector::class;
        $deferred = [];
        for ($i = 0; $i < 30; $i++) {
            [$id] = $this->failed_sitting('form');
            $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'status' => attempt_scheduler::STATUS_COLLECTED,
                'tracejson' => '{"items":[]}', 'paramcleanup' => 1, 'timemodified' => time() - 1000 + $i]);
            $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $this->runid,
                'personid' => $DB->get_field('local_catquizlab_attempt', 'personid', ['id' => $id]),
                'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0, 'timecreated' => time(), 'timemodified' => time()]);
            $deferred[] = $id;
        }
        $ready = [];
        for ($i = 0; $i < 5; $i++) {
            [$id] = $this->failed_sitting('form');
            $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'status' => attempt_scheduler::STATUS_COLLECTED,
                'tracejson' => '{"items":[]}', 'paramcleanup' => 1, 'timemodified' => time() - 500 + $i]);
            $ready[] = $id;
        }
        $clock = time();
        [$insql, $params] = $DB->get_in_or_equal($ready);
        for ($tick = 1; $tick <= 3; $tick++) {
            $clock += 120;
            $collector::resume_cleanup($clock, 10);
            $this->assertSame(5, $DB->count_records_select(
                'local_catquizlab_attempt',
                "id {$insql} AND paramcleanup <> 0",
                $params
            ), "tick {$tick}: the 30 older ones first");
        }
        $collector::resume_cleanup($clock + 120, 10);
        $this->assertSame(0, $DB->count_records_select('local_catquizlab_attempt', "id {$insql} AND paramcleanup <> 0", $params));
        [$insql, $params] = $DB->get_in_or_equal($deferred);
        $this->assertSame(30, $DB->count_records_select('local_catquizlab_attempt', "id {$insql} AND paramcleanup = 1", $params));
    }

    /**
     * The normal course: the flag is set with the trace and cleared with the parameters; the reconciliation is
     * recorded after the collection, with its outcome, once.
     *
     * @return void
     */
    public function test_the_flag_is_cleared_and_the_reconciliation_recorded_after_the_collection(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        [$id, $engine, $userid] = $this->failed_sitting('form');
        $this->assertTrue(host_reconciliation::apply($id, $engine, 'normal', 2)['changed']);
        $this->assertSame(0, (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $id]));
        $this->assertSame(0, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]));
        $rows = attempt_history::of_attempt($id);
        $outcomes = array_column($rows, 'outcome');
        $this->assertSame(1, array_count_values($outcomes)[attempt_history::HOST_RECONCILED]);
        $reconciled = array_values(array_filter(
            $rows,
            static fn($r) => $r['outcome'] === attempt_history::HOST_RECONCILED
        ))[0];
        $this->assertSame('collected', $reconciled['diagnosis']['reconciliation']['outcome']);
        $this->assertLessThan(
            array_search(attempt_history::COLLECTED, $outcomes, true),
            array_search(attempt_history::HOST_RECONCILED, $outcomes, true)
        );
    }

    /**
     * A host that cannot be read before a retry decides nothing in favour of playing again (order of 01.12.2026 §3.1):
     * the sitting is held with reason reconcile_unknown, not queued — until 0.7.92 the retry went on.
     *
     * @return void
     */
    public function test_a_host_that_cannot_be_read_is_held_not_played_again(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        [$id] = $this->failed_sitting('timelimit', ['status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1]);
        host_reconciliation::simulate('assess', static function (): void {
            throw new \dml_read_exception('simulated');
        });
        try {
            $this->assertSame(host_reconciliation::UNKNOWN, host_reconciliation::before_retry($id, 'retry'));
            $method = new \ReflectionMethod(attempt_scheduler::class, 'apply_retry');
            $method->setAccessible(true);
            $status = $method->invoke(null, $id, 1, time());
        } finally {
            host_reconciliation::simulate('assess', null);
        }
        $this->assertSame(attempt_scheduler::STATUS_FAILED, $status);
        $this->assertSame(1, (int) $DB->get_field('local_catquizlab_attempt', 'tries', ['id' => $id]));
        $held = array_values(array_filter(
            attempt_history::of_attempt($id),
            static fn($r) => $r['outcome'] === attempt_history::HELD
        ));
        $this->assertCount(1, $held);
        $this->assertSame('reconcile_unknown', $held[0]['reasoncode']);
    }

    /**
     * Fifty failed sittings, their hosts complete: the dry run lists all fifty; the sweep takes them in ticks of
     * SWEEP_LIMIT, each once, and none is played again.
     *
     * @return void
     */
    public function test_fifty_failed_hosts(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        $this->arm();
        $ids = [];
        for ($i = 0; $i < 50; $i++) {
            $ids[] = $this->failed_sitting($i % 10 ? 'timelimit' : 'form', ['timemodified' => time() - 60])[0];
        }

        $dry = host_reconciliation::inventory($this->runid);
        $this->assertCount(50, $dry);
        $this->assertSame([host_reconciliation::COLLECT], array_values(array_unique(array_column($dry, 'action'))));

        $ticks = [];
        do {
            $tick = host_reconciliation::sweep();
            $ticks[] = $tick['collected'];
        } while ($tick['collected'] > 0 && count($ticks) < 5);
        $this->assertSame([host_reconciliation::SWEEP_LIMIT, 50 - host_reconciliation::SWEEP_LIMIT, 0], $ticks);

        [$insql, $params] = $DB->get_in_or_equal($ids);
        $this->assertSame(50, $DB->count_records_select(
            'local_catquizlab_attempt',
            "id {$insql} AND status = ?",
            array_merge($params, [attempt_scheduler::STATUS_COLLECTED])
        ));
        $this->assertSame(
            50,
            $DB->count_records_select('local_catquizlab_attempt', "id {$insql} AND tries = 3", $params),
            'none played again'
        );
        $this->assertSame(5, $DB->count_records_select('local_catquizlab_attempt', "id {$insql} AND "
            . $DB->sql_like('completionjson', '?'), array_merge($params, ['%"class":"regular"%'])), 'five regular ends');
        foreach ($ids as $id) {
            $outcomes = array_count_values(array_column(attempt_history::of_attempt($id), 'outcome'));
            $this->assertSame(1, $outcomes[attempt_history::COLLECTED] ?? 0, 'collected once: ' . $id);
        }
    }

    /**
     * A collection broken off before the trace was stored (the process died after the reconciliation was recorded):
     * the sitting is as before — failed, its estimate kept — and the next call collects it, once.
     *
     * @return void
     */
    public function test_broken_off_before_the_trace_was_stored(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        [$id, $engine, $userid] = $this->failed_sitting('form');
        // What a process that died right after recording the reconciliation leaves behind.
        attempt_history::record($id, attempt_history::HOST_RECONCILED, ['tryno' => 3, 'engineattemptid' => $engine,
            'reasoncode' => 'reconcile-cli', 'executionid' => 0, 'detail' => 'broken off']);
        $this->assertSame(attempt_scheduler::STATUS_FAILED, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $id]
        ));
        $this->assertSame(1, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]), 'estimate kept');
        $this->assertSame(host_reconciliation::COLLECT, host_reconciliation::assess($id)['action']);

        $result = host_reconciliation::apply($id, $engine, 'after the break', 2);
        $this->assertTrue($result['ok'] && $result['changed']);
        $this->assertSame('regular', $result['verdict']);
        $this->assertSame(0, $DB->count_records('local_catquiz_personparams', ['userid' => $userid]));
        $this->assertFalse(host_reconciliation::apply($id, $engine, 'again', 2)['changed']);
        $outcomes = array_count_values(array_column(attempt_history::of_attempt($id), 'outcome'));
        $this->assertSame(1, $outcomes[attempt_history::COLLECTED]);
    }

    /**
     * R2-P0-3 (#179 AK03/DoD04, #180 AK03): one run with a regular end, nine technical ends, a form broken off and an end
     * nobody can classify. Every path that reads results says the same: one result; the others kept for diagnosis,
     * apart, never as results — the results page's selection, the export at sitting and run level as CSV and JSON
     * with its manifest (metadata), the stored run figures (aggregation) and the run's counts on the progress card.
     * The denominators agree: 12 evaluated, 1 valid, 10 invalid (9 technical, 1 incomplete), 1 unknown.
     *
     * @return void
     */
    public function test_every_results_path_says_one_result(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->make_run();
        $pairs = [$this->failed_sitting('form'), $this->failed_sitting('incomplete'), $this->failed_sitting('unknown')];
        for ($i = 0; $i < 9; $i++) {
            $pairs[] = $this->failed_sitting('timelimit');
        }
        foreach ($pairs as [$id, $engine]) {
            $this->assertTrue(host_reconciliation::apply($id, $engine, 'results paths', 2)['changed']);
        }
        $q = \local_catquizlab\local\results_query::class;
        $v = \local_catquizlab\local\result_validity::class;
        $x = \local_catquizlab\local\results_export::class;
        $q::reset_caches();
        $x::reset_caches();
        $rows = fn(string $validity): array => iterator_to_array(
            (new $q(['runid' => $this->runid, 'validity' => $validity]))->each_observation(),
            false
        );
        // The results page's selection.
        $this->assertCount(12, $rows($v::ALL));
        $this->assertCount(1, $rows($v::VALID));
        $this->assertCount(10, $rows($v::INVALID));
        $this->assertCount(1, $rows($v::UNKNOWN));
        // The export, at sitting level, CSV and JSON, and its manifest: the default selection is the valid one.
        $valid = new $q(['runid' => $this->runid, 'validity' => $v::VALID]);
        $all = new $q(['runid' => $this->runid, 'validity' => $v::ALL]);
        $csv = $x::to_csv($x::dataset($valid, $x::LEVEL_ATTEMPT));
        $this->assertCount(2, array_filter(explode("\n", trim($csv))), 'header and one row');
        $json = json_decode($x::to_json($valid, $x::LEVEL_ATTEMPT), true);
        $this->assertCount(1, $json['rows'] ?? $json['data'] ?? []);
        $this->assertSame(1, (int) $json['metadata']['rows']);
        $population = $json['metadata']['population']['attempts'];
        $this->assertSame(
            [12, 12, 1, 10, 1],
            [(int) $population['collected'], (int) $population['evaluated'],
            (int) $population['valid'], (int) $population['invalid'], (int) $population['unknown']],
            'the manifest\'s denominators'
        );
        $this->assertSame($v::VALID, $json['metadata']['population']['validityshown']);
        // All of them, marked: the twelve, each with its validity, the eleven others never as valid.
        $alljson = json_decode($x::to_json($all, $x::LEVEL_ATTEMPT), true);
        $exported = $alljson['rows'] ?? $alljson['data'] ?? [];
        $this->assertCount(12, $exported);
        $this->assertSame(1, count(array_filter($exported, static fn(array $r): bool => !empty($r['valid']))));
        $allpopulation = $alljson['metadata']['population']['attempts'];
        $this->assertSame(
            [12, 12, 1, 10, 1],
            [(int) $allpopulation['collected'], (int) $allpopulation['evaluated'],
            (int) $allpopulation['valid'], (int) $allpopulation['invalid'], (int) $allpopulation['unknown']],
            'the same denominators, whatever the selection'
        );
        $this->assertSame($v::ALL, $alljson['metadata']['population']['validityshown']);
        // The stored run figures are of the one valid sitting.
        \local_catquizlab\local\result_aggregator::aggregate($this->runid);
        $n = $DB->get_field('local_catquizlab_result', 'value', ['runid' => $this->runid, 'scope' => 'run', 'metric' => 'n']);
        $this->assertEquals(1, (float) $n, 'aggregated over the valid sitting only');
        // The run's counts (progress card, run page).
        $figures = \local_catquizlab\local\run_figures::read([$this->runid], time())['runs'][$this->runid];
        $this->assertSame([1, 9, 1, 1], [(int) $figures['regular'], (int) $figures['technical'],
            (int) $figures['incompleteends'], (int) $figures['unclassified']]);
    }
}
