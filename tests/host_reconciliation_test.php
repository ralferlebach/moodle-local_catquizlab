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
use local_catquizlab\local\sitting_recovery;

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
        $course = $this->getDataGenerator()->create_course();
        $this->instance = 920000 + $this->runid;
        $this->cmid = (int) $DB->insert_record('course_modules', (object) ['course' => $course->id,
            'module' => (int) $DB->get_field('modules', 'id', ['name' => 'adaptivequiz']), 'instance' => $this->instance,
            'section' => 0, 'added' => time()]);
        \context_module::instance($this->cmid);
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
     * @param string $end 'timelimit' (closed by the host's time limit after 3 answers) or 'form' (the whole form).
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
        for ($q = 1; $q <= ($end === 'form' ? self::FORM : 3); $q++) {
            $answers[7000 + $q] = $q % 2 ? 1.0 : 0.0;
        }
        $this->answered($engine, $answers);
        if ($end === 'timelimit') {
            $DB->set_field('adaptivequiz_attempt', 'stopcode', 'timelimit', ['id' => $engine]);
            $DB->set_field('adaptivequiz_attempt', 'attemptstopcriteria', 'Time exceeded', ['id' => $engine]);
        } else {
            $DB->set_field('adaptivequiz_attempt', 'attemptstopcriteria', 'No more questions', ['id' => $engine]);
        }
        $DB->insert_record('local_catquiz_attempts', (object) ['userid' => $user->id, 'attemptid' => $engine,
            'component' => 'mod_adaptivequiz', 'instanceid' => $this->instance, 'contextid' => $this->enginecontext,
            'status' => 1, 'personability_after_attempt' => 0.25, 'timecreated' => time(), 'timemodified' => time()]);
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
            // The reconciliation, the host's technical end where it was one (#176 AK06), the collection.
            $outcomes = array_column(attempt_history::of_attempt($id), 'outcome');
            $expected = $id === $sittings[0][0] ? [attempt_history::HOST_RECONCILED, attempt_history::COLLECTED]
                : [attempt_history::HOST_RECONCILED, attempt_history::HOST_CLOSED, attempt_history::COLLECTED];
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
     * The sweep: armed on its first run, it leaves everything older alone (historical data: CLI only); a sitting failed
     * after that while its host completed is collected on the next tick, once.
     *
     * @return void
     */
    public function test_the_sweep_takes_only_what_failed_since_it_was_armed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        unset_config(host_reconciliation::SINCE, 'local_catquizlab');
        [$historical] = $this->failed_sitting('timelimit');

        $armed = host_reconciliation::sweep(1000000000 + 5000000);
        $this->assertSame(0, $armed['collected']);
        $this->assertSame(1000000000 + 5000000, (int) get_config('local_catquizlab', host_reconciliation::SINCE));

        set_config(host_reconciliation::SINCE, time() - 300, 'local_catquizlab');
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
     * Fifty failed sittings, their hosts complete: the dry run lists all fifty; the sweep takes them in ticks of
     * SWEEP_LIMIT, each once, and none is played again.
     *
     * @return void
     */
    public function test_fifty_failed_hosts(): void {
        global $DB;
        $this->resetAfterTest();
        $this->make_run();
        set_config(host_reconciliation::SINCE, time() - 3600, 'local_catquizlab');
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
}
