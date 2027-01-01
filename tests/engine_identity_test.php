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

use local_catquizlab\external\job_complete;
use local_catquizlab\external\sitting_bind;
use local_catquizlab\external\sitting_state;
use local_catquizlab\external\worker_heartbeat;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\engine_identity;
use local_catquizlab\local\lease_fence;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\engine_identity::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\sitting_bind::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\sitting_state::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\job_complete::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\worker_heartbeat::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\lease_fence::class)]
/**
 * A sitting's engine attempt and question usage, bound and checked (#173).
 *
 * Until 0.7.83 every reader took the newest activity attempt of the person's account on the run's activity: the
 * worker's starting count, the reconciliation, the engine attempt of a finished report. These tests hold the
 * readers to the sitting's own attempt and refuse what is not it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\engine_identity
 * @covers     \local_catquizlab\external\sitting_bind
 * @covers     \local_catquizlab\external\sitting_state
 * @covers     \local_catquizlab\external\job_complete
 * @covers     \local_catquizlab\external\worker_heartbeat
 * @covers     \local_catquizlab\local\lease_fence
 */
final class engine_identity_test extends \advanced_testcase {
    /** @var int The activity instance of the fixture. */
    protected const INSTANCE = 4713;

    /** @var int The fixture's course module (its context is the usages' context, R2-P0-1). */
    protected int $cmid = 0;

    /**
     * A running sitting held by worker "w1", with an activity and an account; no engine attempt yet.
     *
     * @return array{0: int, 1: int, 2: int} The sitting, its account, its run.
     */
    protected function sitting(): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            $this->markTestSkipped('Needs mod_adaptivequiz.');
        }
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        // A stand-in adaptive quiz the claim can bind to (#187): its course module and an instance row of that id.
        $record = ['id' => self::INSTANCE];
        foreach ($DB->get_columns('adaptivequiz') as $name => $column) {
            if ($name !== 'id' && $column->not_null && !$column->has_default) {
                $record[$name] = in_array($column->meta_type, ['I', 'N', 'R'], true) ? 0 : '';
            }
        }
        $record['course'] = $course->id;
        if (!$DB->record_exists('adaptivequiz', ['id' => self::INSTANCE])) {
            $DB->import_record('adaptivequiz', (object) $record);
        }
        $cmid = (int) $DB->insert_record('course_modules', (object) ['course' => $course->id,
            'module' => (int) $DB->get_field('modules', 'id', ['name' => 'adaptivequiz']),
            'instance' => self::INSTANCE, 'section' => 0, 'added' => time()]);
        // The full binding (#187): course module, its course and the instance recorded with the run.
        $DB->update_record('local_catquizlab_run', (object) ['id' => $run->id, 'testcmid' => $cmid,
            'courseid' => (int) $course->id, 'testinstance' => self::INSTANCE]);
        $this->cmid = $cmid;
        // Its root scale's context: the stand-in activity is no CAT test whose context the population guard could read
        // (#174 AK04).
        $DB->insert_record('local_catquizlab_scalemap', (object) ['runid' => $run->id, 'catscaleid' => 1,
            'parentcatscaleid' => 0, 'contextid' => 1000000 + (int) $run->id, 'level' => 0, 'nodekey' => 'root',
            'generation' => 1, 'name' => 'root', 'timecreated' => time(), 'timemodified' => time()]);
        $person = $generator->create_person(['runid' => $run->id, 'moodleuserid' => $user->id]);
        $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
            'personid' => $person->id, 'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'executionid' => 1,
            'leaseowner' => 'w1', 'leaseexpires' => time() + 600, 'timecreated' => time(), 'timemodified' => time()]);
        // The lease owner is a registered process (#184): a report of an unknown worker is fenced.
        $generator->create_worker('w1', random_string(32));

        return [$attemptid, (int) $user->id, (int) $run->id];
    }

    /**
     * An activity attempt with its usage and presented slots.
     *
     * @param int $userid Its account.
     * @param int $answered questionsattempted.
     * @param int $presented Slots in its usage.
     * @param string $state attemptstate.
     * @param int $instance The activity instance.
     * @return array{0: int, 1: int} The attempt and its usage.
     */
    protected function engine(
        int $userid,
        int $answered,
        int $presented,
        string $state = 'inprogress',
        int $instance = self::INSTANCE
    ): array {
        global $DB;

        // The usage lies in the activity's context, as the host makes it; another activity's usage in another one.
        $contextid = $instance === self::INSTANCE && $this->cmid > 0 ? (int) \context_module::instance($this->cmid)->id : 1;
        $usage = (int) $DB->insert_record('question_usages', (object) ['contextid' => $contextid,
            'component' => 'mod_adaptivequiz', 'preferredbehaviour' => 'deferredfeedback']);
        $engine = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => $instance, 'userid' => $userid,
            'uniqueid' => $usage, 'attemptstate' => $state, 'attemptstopcriteria' => '', 'questionsattempted' => $answered,
            'timecreated' => time(), 'timemodified' => time()]);
        for ($slot = 1; $slot <= $presented; $slot++) {
            $DB->insert_record('question_attempts', (object) ['questionusageid' => $usage, 'slot' => $slot,
                'behaviour' => 'deferredfeedback', 'questionid' => $slot, 'variant' => 1, 'maxmark' => 1, 'minfraction' => 0,
                'maxfraction' => 1, 'flagged' => 0, 'timemodified' => time()]);
        }

        return [$engine, $usage];
    }

    /**
     * Not bound: the account's only attempt is the sitting's; a second makes it ambiguous, never "the newest".
     *
     * @return void
     */
    public function test_unbound_is_resolved_only_when_unambiguous(): void {
        $this->resetAfterTest();
        [$attemptid, $userid] = $this->sitting();

        $this->assertSame(engine_identity::NO_ENGINE_ATTEMPT, sitting_state::state($attemptid)['reason']);
        [$first, $usage] = $this->engine($userid, 264, 265);
        $state = sitting_state::state($attemptid);
        $this->assertTrue($state['found']);
        $this->assertFalse($state['bound']);
        $this->assertSame([$first, $usage, 264, 265], [$state['engineattemptid'], $state['qubaid'],
            $state['questionsattempted'], $state['slots']]);

        // A second attempt of the same account: 0.7.83 took it as the sitting's because it was newer.
        $this->engine($userid, 0, 1);
        $state = sitting_state::state($attemptid);
        $this->assertFalse($state['found']);
        $this->assertSame(engine_identity::AMBIGUOUS, $state['reason']);
        $this->assertSame(0, $state['questionsattempted'], 'no count stands in for an answer');
    }

    /**
     * Bound: the bound attempt is read whatever else exists; another usage is refused.
     *
     * @return void
     */
    public function test_bound_is_read_and_another_usage_refused(): void {
        global $DB;
        $this->resetAfterTest();
        [$attemptid, $userid] = $this->sitting();
        [$engine, $usage] = $this->engine($userid, 3, 4);

        $bound = engine_identity::bind($attemptid, $usage, 'w1', 1);
        $this->assertTrue($bound['found']);
        $this->assertTrue($bound['newly']);
        $this->assertSame($engine, (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $attemptid]));

        // A newer attempt appears (a restart by somebody, a second browser): the binding holds.
        [, $otherusage] = $this->engine($userid, 0, 1);
        $state = sitting_state::state($attemptid);
        $this->assertTrue($state['bound']);
        $this->assertSame($engine, $state['engineattemptid']);
        $this->assertSame(engine_identity::QUBA_MISMATCH, sitting_state::state($attemptid, $otherusage)['reason']);
        $this->assertTrue(sitting_state::state($attemptid, $usage)['found']);

        // Binding the other usage is refused and changes nothing.
        $refused = engine_identity::bind($attemptid, $otherusage, 'w1', 1);
        $this->assertFalse($refused['found']);
        $this->assertSame(engine_identity::IDENTITY_MISMATCH, $refused['reason']);
        $this->assertSame($engine, (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $attemptid]));

        // Confirming the same usage again is not a new binding.
        $again = engine_identity::bind($attemptid, $usage, 'w1', 1);
        $this->assertTrue($again['found']);
        $this->assertFalse($again['newly']);
    }

    /**
     * The usage shown, read without a lease (#173 DoD05): a usage behind which no activity attempt is (run 120's orphan),
     * another account's, another activity's, the account's own — said as bind() says it, and nothing written.
     *
     * @return void
     */
    public function test_the_usage_shown_is_said_without_a_lease_and_nothing_is_written(): void {
        global $DB;
        $this->resetAfterTest();
        [$attemptid, $userid] = $this->sitting();
        [, $usage] = $this->engine($userid, 0, 1);
        $stranger = (int) $this->getDataGenerator()->create_user()->id;
        [, $strangerusage] = $this->engine($stranger, 0, 1);
        [, $otheractivity] = $this->engine($userid, 0, 1, 'inprogress', self::INSTANCE + 1);
        // A usage of the activity with no activity attempt behind it: the activity attempt is missing, not foreign.
        $orphan = (int) $DB->insert_record('question_usages', (object) ['contextid' => (int) \context_module::instance(
            $this->cmid
        )->id, 'component' => 'mod_adaptivequiz', 'preferredbehaviour' => 'deferredfeedback']);
        // Not held by anyone: shown() needs no lease.
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $attemptid, 'status' => attempt_scheduler::STATUS_FAILED,
            'leaseowner' => null, 'leaseexpires' => 0]);
        $before = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid]);

        $this->assertSame(engine_identity::ENGINE_ATTEMPT_MISSING, engine_identity::shown($attemptid, $orphan));
        $this->assertSame(engine_identity::ENGINE_ATTEMPT_MISSING, engine_identity::shown($attemptid, 0));
        $this->assertSame(engine_identity::FOREIGN_USER, engine_identity::shown($attemptid, $strangerusage));
        $this->assertSame(engine_identity::FOREIGN_INSTANCE, engine_identity::shown($attemptid, $otheractivity));
        $this->assertSame('', engine_identity::shown($attemptid, $usage));
        $this->assertSame(engine_identity::SITTING_NOT_FOUND, engine_identity::shown($attemptid + 1000, $usage));
        $this->assertEquals($before, $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid]));
        $this->assertSame(0, $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $attemptid]));
    }

    /**
     * Only the lease holder binds; a usage of another account or activity is foreign; two attempts are ambiguous.
     *
     * @return void
     */
    public function test_binding_is_refused_without_the_lease_or_for_a_foreign_usage(): void {
        global $DB;
        $this->resetAfterTest();
        [$attemptid, $userid] = $this->sitting();
        [, $usage] = $this->engine($userid, 0, 1);
        $stranger = (int) $this->getDataGenerator()->create_user()->id;
        [, $strangerusage] = $this->engine($stranger, 0, 1);
        [, $otheractivity] = $this->engine($userid, 0, 1, 'inprogress', self::INSTANCE + 1);

        $this->assertSame(engine_identity::NOT_LEASE_HOLDER, engine_identity::bind($attemptid, $usage, 'w2', 1)['reason']);
        $this->assertSame(engine_identity::NOT_LEASE_HOLDER, engine_identity::bind($attemptid, $usage, '', 1)['reason']);
        // Which way the usage shown is not the account's on the activity, said apart (#173 AK09; until 0.7.88 all three
        // were "foreign-usage").
        $this->assertSame(engine_identity::FOREIGN_USER, engine_identity::bind($attemptid, $strangerusage, 'w1', 1)['reason']);
        $this->assertSame(
            engine_identity::FOREIGN_INSTANCE,
            engine_identity::bind($attemptid, $otheractivity, 'w1', 1)['reason']
        );
        $this->assertSame(
            engine_identity::ENGINE_ATTEMPT_MISSING,
            engine_identity::bind($attemptid, 999999, 'w1', 1)['reason']
        );

        // A second attempt of the account on the activity beside the one shown: not bound.
        $this->engine($userid, 2, 3);
        $this->assertSame(engine_identity::AMBIGUOUS, engine_identity::bind($attemptid, $usage, 'w1', 1)['reason']);
        $this->assertEmpty($DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $attemptid]));

        // A stale execution (the sitting went back to the queue) may not bind either.
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_QUEUED, ['id' => $attemptid]);
        $this->assertSame(engine_identity::NOT_LEASE_HOLDER, engine_identity::bind($attemptid, $usage, 'w1', 1)['reason']);
    }

    /**
     * A bound attempt that is gone, of another account or activity, or without its usage is said as such — never a
     * fresh start, never found (#173 AK09).
     *
     * @return void
     */
    public function test_a_broken_binding_is_said(): void {
        global $DB;
        $this->resetAfterTest();
        [$attemptid, $userid] = $this->sitting();
        $stranger = (int) $this->getDataGenerator()->create_user()->id;
        [$foreign] = $this->engine($stranger, 5, 6);
        $DB->set_field('local_catquizlab_attempt', 'engineattemptid', $foreign, ['id' => $attemptid]);
        $this->assertSame(engine_identity::FOREIGN_USER, sitting_state::state($attemptid)['reason']);
        $DB->set_field('adaptivequiz_attempt', 'userid', $userid, ['id' => $foreign]);
        $DB->set_field('adaptivequiz_attempt', 'instance', self::INSTANCE + 1, ['id' => $foreign]);
        $this->assertSame(engine_identity::FOREIGN_INSTANCE, sitting_state::state($attemptid)['reason']);
        $DB->set_field('local_catquizlab_attempt', 'engineattemptid', 99999, ['id' => $attemptid]);
        $this->assertSame(engine_identity::ENGINE_ATTEMPT_MISSING, sitting_state::state($attemptid)['reason']);
        // An attempt without its question usage is not found either (#173 AK09): nothing to count or continue.
        [$nousage, $usage] = $this->engine($userid, 2, 2);
        $DB->delete_records('question_usages', ['id' => $usage]);
        $DB->set_field('local_catquizlab_attempt', 'engineattemptid', $nousage, ['id' => $attemptid]);
        $state = sitting_state::state($attemptid);
        $this->assertFalse((bool) $state['found']);
        $this->assertSame(engine_identity::QUBA_MISSING, $state['reason']);
        // A count that is not a non-negative whole number is not one.
        [$engine] = $this->engine($userid, 0, 1);
        $DB->set_field('local_catquizlab_attempt', 'engineattemptid', $engine, ['id' => $attemptid]);
        $DB->set_field('adaptivequiz_attempt', 'questionsattempted', -1, ['id' => $engine]);
        $this->assertSame(engine_identity::INVALID_COUNT, sitting_state::state($attemptid)['reason']);
    }

    /**
     * The web service: binds once, records it once, and says busy rather than guess when the sitting is locked.
     *
     * @return void
     */
    public function test_the_web_service_binds_once_and_records_it(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid] = $this->sitting();
        [$engine, $usage] = $this->engine($userid, 0, 1);

        $first = sitting_bind::execute($attemptid, $usage, 'w1', 1);
        $second = sitting_bind::execute($attemptid, $usage, 'w1', 1);
        $this->assertTrue($first['newly']);
        $this->assertFalse($second['newly']);
        $this->assertSame($engine, $second['engineattemptid']);
        $bound = array_filter(attempt_history::of_attempt($attemptid), static fn($r) => $r['outcome'] === attempt_history::BOUND);
        $this->assertCount(1, $bound);

        // Held by another process: busy, not an answer about the identity. A lock factory that keeps two holders
        // apart within one process (database advisory locks are re-entrant per connection, and a test has only one).
        $CFG->lock_factory = '\core\lock\file_lock_factory';
        \local_catquizlab\local\sitting_lock::$maxwait = 0;
        $lock = \local_catquizlab\local\sitting_lock::acquire($attemptid, 0);
        try {
            $this->assertSame('busy', sitting_bind::execute($attemptid, $usage, 'w1', 1)['reason']);
        } finally {
            $lock->release();
            \local_catquizlab\local\sitting_lock::$maxwait = null;
        }
    }

    /**
     * A finished report naming another attempt than the bound one is never collected as reported: while the bound
     * attempt is still in progress on the host the sitting is held with the reason; when the host has completed the
     * bound attempt, the server takes that one — its own, read on the server — instead of holding it (host
     * reconciliation, order of 01.12.2026 §3.1), and the report's attempt is still not collected.
     *
     * Until 0.7.93 the fixture's usages lay in no activity context, so the reconciliation refused them and the second
     * case looked like the first; with the usages where the host puts them (R2-P0-1) the two are said apart.
     *
     * @return void
     */
    public function test_a_finished_report_of_another_attempt_is_not_collected(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $stranger = (int) $this->getDataGenerator()->create_user()->id;
        foreach (['inprogress', 'complete'] as $hoststate) {
            [$attemptid, $userid] = $this->sitting();
            // Bound while the host had it in progress (a first binding is made only then, R2-P0-1).
            [$engine, $usage] = $this->engine($userid, 12, 12);
            $this->assertTrue(engine_identity::bind($attemptid, $usage, 'w1', 1)['newly']);
            $DB->set_field('adaptivequiz_attempt', 'attemptstate', $hoststate, ['id' => $engine]);
            [$foreign] = $this->engine($stranger, 12, 12, 'complete');

            $answer = job_complete::execute(
                $attemptid,
                'finished',
                1000,
                $foreign,
                '',
                '',
                'w1',
                '',
                1,
                worker_registry::generation_of('w1')
            );
            $this->assertDebuggingCalled();
            $this->assertTrue($answer['acknowledged']);
            $row = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid]);
            $this->assertSame($engine, (int) $row->engineattemptid, 'the binding is kept');
            $outcomes = array_column(attempt_history::of_attempt($attemptid), 'reasoncode', 'outcome');
            $this->assertSame('identity_mismatch', $outcomes[attempt_history::FAILED]);
            $this->assertArrayNotHasKey(attempt_history::COLLECTED, $outcomes, 'the reported attempt is not collected');
            if ($hoststate === 'inprogress') {
                $this->assertSame(attempt_scheduler::STATUS_FAILED, (int) $row->status, 'held, not collected');
                $this->assertStringContainsString('[identity:identity-mismatch]', (string) $row->lasterror);
                $this->assertSame('identity_mismatch', $outcomes[attempt_history::HELD]);
            } else {
                // Its own complete attempt, taken by the server; the fixture has no trace, so it waits for it.
                $this->assertSame(attempt_scheduler::STATUS_TRACEPENDING, (int) $row->status);
                $this->assertArrayHasKey(attempt_history::HOST_RECONCILED, $outcomes);
                $this->assertArrayNotHasKey(attempt_history::HELD, $outcomes);
                $reconciled = $DB->get_record('local_catquizlab_attemptlog', ['attemptid' => $attemptid,
                    'outcome' => attempt_history::HOST_RECONCILED]);
                $this->assertSame($engine, (int) $reconciled->engineattemptid, 'the bound attempt, not the reported one');
            }
        }
    }

    /**
     * Two unbound attempts and a finished report without an id: not the newest, but held as ambiguous.
     *
     * @return void
     */
    public function test_a_finished_report_with_two_unbound_attempts_is_held(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid] = $this->sitting();
        $this->engine($userid, 12, 12, 'complete');
        $this->engine($userid, 3, 4);

        job_complete::execute($attemptid, 'finished', 1000, 0, '', '', 'w1', '', 1, worker_registry::generation_of('w1'));
        $this->assertDebuggingCalled();
        $row = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid]);
        $this->assertSame(attempt_scheduler::STATUS_FAILED, (int) $row->status);
        $this->assertEmpty($row->engineattemptid);
        $this->assertStringContainsString('[identity:ambiguous-engine-attempt]', (string) $row->lasterror);
    }

    /**
     * The sitting's row as the fence reads it.
     *
     * @param int $attemptid The sitting.
     * @return \stdClass
     */
    protected function row(int $attemptid): \stdClass {
        global $DB;

        return $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid]);
    }

    /**
     * The history's outcomes of a sitting, oldest first.
     *
     * @param int $attemptid The sitting.
     * @return string[]
     */
    protected function outcomes(int $attemptid): array {
        return array_column(attempt_history::of_attempt($attemptid), 'outcome');
    }

    /**
     * The fence itself: worker, execution, status and lease, each refused on its own (#173, re-audit 27.11.2026).
     *
     * @return void
     */
    public function test_the_fence_names_each_reason(): void {
        $now = 1000000;
        $holder = (object) ['status' => attempt_scheduler::STATUS_RUNNING, 'leaseowner' => 'w1', 'executionid' => 2,
            'tries' => 1, 'leaseexpires' => $now + 10];
        $this->assertSame(lease_fence::HOLDS, lease_fence::check($holder, 'w1', 2, $now));
        $this->assertSame(lease_fence::HOLDS, lease_fence::check(
            (object) (['leaseexpires' => $now] + (array) $holder),
            'w1',
            2,
            $now
        ), 'the last second of a lease is still the lease');
        $this->assertSame(lease_fence::NO_IDENTITY, lease_fence::check($holder, '', 2, $now));
        $this->assertSame(lease_fence::NO_IDENTITY, lease_fence::check($holder, 'w1', 0, $now));
        $this->assertSame(lease_fence::OTHER_OWNER, lease_fence::check($holder, 'w2', 2, $now));
        $this->assertSame(lease_fence::OTHER_EXECUTION, lease_fence::check($holder, 'w1', 1, $now));
        $this->assertSame(lease_fence::OTHER_EXECUTION, lease_fence::check($holder, 'w1', 3, $now));
        $this->assertSame(lease_fence::EXPIRED, lease_fence::check($holder, 'w1', 2, $now + 11));
        $this->assertSame(lease_fence::EXPIRED, lease_fence::check(
            (object) (['leaseexpires' => 0] + (array) $holder),
            'w1',
            2,
            $now
        ), 'a running sitting without a lease time holds nothing');
        foreach (
            [attempt_scheduler::STATUS_QUEUED, attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_FAILED,
                attempt_scheduler::STATUS_TRACEPENDING] as $status
        ) {
            $this->assertSame(lease_fence::NOT_RUNNING, lease_fence::check(
                (object) (['status' => $status] + (array) $holder),
                'w1',
                2,
                $now
            ));
        }
        $this->assertTrue(lease_fence::lapsed($holder, $now + 11));
        $this->assertFalse(lease_fence::lapsed($holder, $now));
    }

    /**
     * Same worker name, claim 1 run out, claim 2 holding: execution 1's bind, heartbeat and report change nothing.
     *
     * @return void
     */
    public function test_an_old_execution_of_the_same_worker_is_fenced(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid] = $this->sitting();
        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->hand_out($attemptid, 'w1');
        [$engine, $usage] = $this->engine($userid, 40, 41);
        $this->assertTrue(engine_identity::bind($attemptid, $usage, 'w1', 1)['found']);
        // Claim 1's lease ran out, the recovery handed the sitting back, and worker "w1" — started again under the
        // same name — claimed it as execution 2.
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $attemptid, 'tries' => 2, 'executionid' => 2,
            'status' => attempt_scheduler::STATUS_RUNNING, 'leaseowner' => 'w1', 'leaseexpires' => time() + 300]);
        $before = $this->row($attemptid);
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'complete', ['id' => $engine]);

        // Execution 1, late: its bind is fenced and binds nothing.
        [, $other] = $this->engine($userid, 0, 1);
        $bind = sitting_bind::execute($attemptid, $other, 'w1', 1);
        $this->assertSame(engine_identity::NOT_LEASE_HOLDER, $bind['reason']);
        $this->assertSame(lease_fence::OTHER_EXECUTION, $bind['fence']);
        // Its heartbeat renews nothing and says the lease is lost.
        $leased = time() + 30;
        $DB->set_field('local_catquizlab_attempt', 'leaseexpires', $leased, ['id' => $attemptid]);
        $beat = worker_heartbeat::execute(
            'w1',
            $attemptid,
            'working',
            '',
            1,
            worker_registry::generation_of('w1')
        );
        $this->assertTrue($beat['leaselost']);
        $this->assertSame('taken', $beat['leasefate']);
        $this->assertSame($leased, (int) $this->row($attemptid)->leaseexpires, 'execution 2\'s lease is untouched');
        $DB->set_field('local_catquizlab_attempt', 'leaseexpires', $before->leaseexpires, ['id' => $attemptid]);
        // Its finished report: kept, not applied — no status, no trace, no binding changed.
        $report = job_complete::execute(
            $attemptid,
            'finished',
            9000,
            $engine,
            '',
            '',
            'w1',
            '',
            1,
            worker_registry::generation_of('w1')
        );
        $this->assertFalse($report['acknowledged']);
        $this->assertSame(lease_fence::OTHER_EXECUTION, $report['fence']);
        $this->assertSame('', $report['recovered'], 'execution 2 holds a live lease: nothing for the server to do');
        $after = $this->row($attemptid);
        foreach (
            ['status', 'leaseowner', 'leaseexpires', 'tries', 'executionid', 'engineattemptid', 'tracejson',
                'runtimems'] as $field
        ) {
            $this->assertEquals($before->$field, $after->$field, $field);
        }
        // And its failure report the same.
        $this->assertFalse(job_complete::execute(
            $attemptid,
            'failed',
            9000,
            0,
            'boom',
            '',
            'w1',
            '',
            1,
            worker_registry::generation_of('w1')
        )['acknowledged']);
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, (int) $this->row($attemptid)->status);
        $stale = array_values(array_filter(
            attempt_history::of_attempt($attemptid),
            static fn($r) => $r['outcome'] === attempt_history::STALE
        ));
        $this->assertSame(
            ['bind_fenced', 'report_fenced'],
            array_column($stale, 'reasoncode'),
            'its bind and its first report kept as stale, the second report says nothing new (#223)'
        );
        $this->assertNotContains(attempt_history::COLLECTED, $this->outcomes($attemptid));
        $this->assertNotContains(attempt_history::FAILED, $this->outcomes($attemptid));

        // Execution 2, the holder, renews and reports.
        $this->assertFalse(worker_heartbeat::execute(
            'w1',
            $attemptid,
            'working',
            '',
            2,
            worker_registry::generation_of('w1')
        )['leaselost']);
        $this->assertTrue(job_complete::execute(
            $attemptid,
            'finished',
            9000,
            $engine,
            '',
            '',
            'w1',
            '',
            2,
            worker_registry::generation_of('w1')
        )['acknowledged']);
        $this->assertContains(
            (int) $this->row($attemptid)->status,
            [attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_TRACEPENDING]
        );
    }

    /**
     * A lease run out and not yet handed back: the holder's own calls are fenced, and its report has the server do what
     * the recovery would — collect a complete attempt, hand an unfinished one back.
     *
     * @return void
     */
    public function test_an_expired_lease_without_the_recovery_is_fenced(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid] = $this->sitting();
        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->hand_out($attemptid, 'w1');
        [$engine, $usage] = $this->engine($userid, 12, 12);
        engine_identity::bind($attemptid, $usage, 'w1', 1);
        // One instant, held: a second time() may fall into the next second (gate 503/mariadb, 0.7.85).
        $expired = time() - 5;
        $DB->set_field('local_catquizlab_attempt', 'leaseexpires', $expired, ['id' => $attemptid]);

        // No renewal of a lease that ran out, though nobody has handed the sitting back yet.
        $beat = worker_heartbeat::execute(
            'w1',
            $attemptid,
            'working',
            '',
            1,
            worker_registry::generation_of('w1')
        );
        $this->assertTrue($beat['leaselost']);
        $this->assertSame('expired', $beat['leasefate']);
        $this->assertSame($expired, (int) $this->row($attemptid)->leaseexpires);
        $this->assertSame(lease_fence::EXPIRED, sitting_bind::execute($attemptid, $usage, 'w1', 1)['fence']);

        // Unfinished: the report's "finished" is not taken; the server hands it back for a retry, as the recovery would.
        $report = job_complete::execute(
            $attemptid,
            'finished',
            9000,
            $engine,
            '',
            '',
            'w1',
            '',
            1,
            worker_registry::generation_of('w1')
        );
        $this->assertFalse($report['acknowledged']);
        $this->assertSame(lease_fence::EXPIRED, $report['fence']);
        $this->assertSame('reclaimed', $report['recovered']);
        $row = $this->row($attemptid);
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, (int) $row->status);
        $this->assertEmpty($row->leaseowner);
        $this->assertNull($row->tracejson);

        // Claimed again, the lease runs out again — and this time the engine attempt is complete: collected from the
        // server, not played again.
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $attemptid, 'tries' => 2, 'executionid' => 2,
            'status' => attempt_scheduler::STATUS_RUNNING, 'leaseowner' => 'w1', 'leaseexpires' => time() - 1]);
        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->hand_out($attemptid, 'w1', 2);
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'complete', ['id' => $engine]);
        $report = job_complete::execute(
            $attemptid,
            'failed',
            9000,
            0,
            'lost',
            '',
            'w1',
            '',
            2,
            worker_registry::generation_of('w1')
        );
        $this->assertSame('reclaimed', $report['recovered']);
        $this->assertContains(
            (int) $this->row($attemptid)->status,
            [attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_TRACEPENDING]
        );
        $this->assertSame($engine, (int) $this->row($attemptid)->engineattemptid);
    }

    /**
     * A call without the identity (no worker, no execution) is fenced, also when the sitting is otherwise in order.
     *
     * @return void
     */
    public function test_a_call_without_the_identity_is_fenced(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid] = $this->sitting();
        [$engine, $usage] = $this->engine($userid, 12, 12, 'complete');
        $this->assertSame(lease_fence::NO_IDENTITY, sitting_bind::execute($attemptid, $usage, 'w1')['fence']);
        $this->assertSame(lease_fence::NO_IDENTITY, sitting_bind::execute($attemptid, $usage, '', 1)['fence']);
        $this->assertTrue(worker_heartbeat::execute(
            'w1',
            $attemptid,
            'working',
            '',
            0,
            worker_registry::generation_of('w1')
        )['leaselost'], 'no execution, no renewal');

        foreach ([['', 1], ['w1', 0], ['', 0]] as [$worker, $execution]) {
            // The current process's generation where a worker is named: what is missing here is the execution.
            $generation = $worker === '' ? '' : worker_registry::generation_of($worker);
            $report = job_complete::execute($attemptid, 'finished', 1000, $engine, '', '', $worker, '', $execution, $generation);
            $this->assertFalse($report['acknowledged']);
            $this->assertSame(lease_fence::NO_IDENTITY, $report['fence']);
            $this->assertSame('', $report['recovered']);
            $this->assertSame(attempt_scheduler::STATUS_RUNNING, (int) $this->row($attemptid)->status);
        }
        $this->assertEmpty($this->row($attemptid)->engineattemptid, 'nothing bound');
    }

    /**
     * The same complete report twice: collected once; the second is fenced (the sitting is no longer running) and the
     * server finds nothing to do.
     *
     * @return void
     */
    public function test_a_repeated_complete_report_collects_once(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid] = $this->sitting();
        [$engine, $usage] = $this->engine($userid, 12, 12, 'complete');
        engine_identity::bind($attemptid, $usage, 'w1', 1);

        $first = job_complete::execute(
            $attemptid,
            'finished',
            1000,
            $engine,
            '',
            '',
            'w1',
            '',
            1,
            worker_registry::generation_of('w1')
        );
        $this->assertTrue($first['acknowledged']);
        $status = (int) $this->row($attemptid)->status;
        $second = job_complete::execute(
            $attemptid,
            'finished',
            1000,
            $engine,
            '',
            '',
            'w1',
            '',
            1,
            worker_registry::generation_of('w1')
        );
        $this->assertFalse($second['acknowledged']);
        $this->assertSame(lease_fence::NOT_RUNNING, $second['fence']);
        $this->assertSame('', $second['recovered']);
        $this->assertSame($status, (int) $this->row($attemptid)->status);
        $ends = array_filter($this->outcomes($attemptid), static fn($o) => in_array($o, [attempt_history::COLLECTED,
            attempt_history::TRACE_PENDING], true));
        $this->assertCount(1, $ends, 'one end, not two');
    }

    /**
     * Back in the queue, its own attempt complete (the old execution's last answer was stored after the recovery had
     * looked): a late report — whatever it names — has the server collect from its own state, once.
     *
     * @return void
     */
    public function test_a_late_report_after_the_requeue_is_recovered_from_the_server_once(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid] = $this->sitting();
        [$engine, $usage] = $this->engine($userid, 12, 12);
        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->hand_out($attemptid, 'w1');
        engine_identity::bind($attemptid, $usage, 'w1', 1);
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $attemptid,
            'status' => attempt_scheduler::STATUS_QUEUED, 'leaseowner' => null, 'leaseexpires' => 0]);

        // Still in progress on the server: the late report changes nothing, the sitting waits for its next claim.
        $stale = job_complete::execute(
            $attemptid,
            'finished',
            1000,
            $engine,
            '',
            '',
            'w1',
            '',
            1,
            worker_registry::generation_of('w1')
        );
        $this->assertSame(lease_fence::NOT_RUNNING, $stale['fence']);
        $this->assertSame('', $stale['recovered']);
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, (int) $this->row($attemptid)->status);

        // Complete on the server now. A report naming another attempt does not choose it: the server collects the
        // sitting's own.
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'complete', ['id' => $engine]);
        $late = job_complete::execute(
            $attemptid,
            'finished',
            1000,
            $engine + 1000,
            '',
            '',
            'w1',
            '',
            1,
            worker_registry::generation_of('w1')
        );
        $this->assertFalse($late['acknowledged']);
        $this->assertContains($late['recovered'], ['collected', 'tracepending']);
        $row = $this->row($attemptid);
        $this->assertSame($engine, (int) $row->engineattemptid);
        $this->assertNull($row->runtimems, 'nothing of the fenced report is taken over');
        $again = job_complete::execute(
            $attemptid,
            'finished',
            1000,
            $engine,
            '',
            '',
            'w1',
            '',
            1,
            worker_registry::generation_of('w1')
        );
        $this->assertSame('', $again['recovered'], 'idempotent');
        $ends = array_filter($this->outcomes($attemptid), static fn($o) => in_array($o, [attempt_history::COLLECTED,
            attempt_history::TRACE_PENDING], true));
        $this->assertCount(1, $ends);
        // The server's own reading is kept with the end (#176 AK02).
        $end = array_values(array_filter(
            attempt_history::of_attempt($attemptid),
            static fn($r) => in_array($r['outcome'], [attempt_history::COLLECTED, attempt_history::TRACE_PENDING], true)
        ))[0];
        $server = $end['diagnosis']['server'];
        $this->assertSame(['fenced-report-recovery', $engine, $usage, 'complete', 12, 12], [$server['source'],
            $server['engineattemptid'], $server['qubaid'], $server['state'], $server['questionsattempted'],
            $server['slots']]);
    }

    /**
     * Fail-closed collection: a sitting whose owner or activity cannot be established, or whose attempt is not complete
     * on the server, is not collected — it is held with the reason.
     *
     * @return void
     */
    public function test_collection_is_fail_closed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        // The finished report of an attempt the engine has not completed.
        [$attemptid, $userid] = $this->sitting();
        [$engine, $usage] = $this->engine($userid, 12, 12);
        engine_identity::bind($attemptid, $usage, 'w1', 1);
        job_complete::execute($attemptid, 'finished', 1000, $engine, '', '', 'w1', '', 1, worker_registry::generation_of('w1'));
        $this->assertDebuggingCalled();
        $row = $this->row($attemptid);
        $this->assertSame(attempt_scheduler::STATUS_FAILED, (int) $row->status);
        $this->assertStringContainsString('[identity:' . engine_identity::NOT_COMPLETE . ']', (string) $row->lasterror);
        $this->assertNull($row->tracejson);

        // A sitting without an account: 0.7.84 collected the reported attempt unchecked.
        [$orphan, $orphanuser] = $this->sitting();
        [$orphanengine] = $this->engine($orphanuser, 12, 12, 'complete');
        $DB->set_field(
            'local_catquizlab_person',
            'moodleuserid',
            0,
            ['id' => (int) $DB->get_field('local_catquizlab_attempt', 'personid', ['id' => $orphan])]
        );
        job_complete::execute($orphan, 'finished', 1000, $orphanengine, '', '', 'w1', '', 1, worker_registry::generation_of('w1'));
        $this->assertDebuggingCalled();
        $row = $this->row($orphan);
        $this->assertSame(attempt_scheduler::STATUS_FAILED, (int) $row->status);
        $this->assertStringContainsString('[identity:' . engine_identity::SITTING_INCOMPLETE . ']', (string) $row->lasterror);
        $this->assertEmpty($row->engineattemptid);

        // A run without its activity.
        [$noactivity, $user3, $run3] = $this->sitting();
        [$engine3] = $this->engine($user3, 12, 12, 'complete');
        $DB->set_field('local_catquizlab_run', 'testcmid', 0, ['id' => $run3]);
        job_complete::execute($noactivity, 'finished', 1000, $engine3, '', '', 'w1', '', 1, worker_registry::generation_of('w1'));
        $this->assertDebuggingCalled();
        $this->assertSame(attempt_scheduler::STATUS_FAILED, (int) $this->row($noactivity)->status);
        $this->assertEmpty($this->row($noactivity)->engineattemptid);
    }

    /**
     * The worker's calls need the worker capability; without it nothing is bound, renewed or reported.
     *
     * @return void
     */
    public function test_the_calls_need_the_worker_capability(): void {
        $this->resetAfterTest();
        [$attemptid, $userid] = $this->sitting();
        [, $usage] = $this->engine($userid, 0, 1);
        $this->setUser($this->getDataGenerator()->create_user());
        $calls = [
            static fn() => sitting_bind::execute($attemptid, $usage, 'w1', 1),
            static fn() => job_complete::execute(
                $attemptid,
                'failed',
                0,
                0,
                'x',
                '',
                'w1',
                '',
                1,
                worker_registry::generation_of('w1')
            ),
            static fn() => worker_heartbeat::execute(
                'w1',
                $attemptid,
                'working',
                '',
                1,
                worker_registry::generation_of('w1')
            ),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('called without the capability');
            } catch (\required_capability_exception $e) {
                $this->assertSame('nopermissions', $e->errorcode);
            }
        }
        $this->assertEmpty($this->row($attemptid)->engineattemptid);
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, (int) $this->row($attemptid)->status);
    }

    /**
     * A report while another process holds the sitting's lock: busy, nothing applied.
     *
     * @return void
     */
    public function test_a_report_waits_for_the_sittings_lock(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid] = $this->sitting();
        [$engine, $usage] = $this->engine($userid, 12, 12, 'complete');
        engine_identity::bind($attemptid, $usage, 'w1', 1);
        $CFG->lock_factory = '\core\lock\file_lock_factory';
        \local_catquizlab\local\sitting_lock::$maxwait = 0;
        $lock = \local_catquizlab\local\sitting_lock::acquire($attemptid, 0);
        try {
            $busy = job_complete::execute(
                $attemptid,
                'finished',
                1000,
                $engine,
                '',
                '',
                'w1',
                '',
                1,
                worker_registry::generation_of('w1')
            );
            $this->assertFalse($busy['acknowledged']);
            $this->assertSame(get_string('job:busy', 'local_catquizlab'), $busy['message']);
            $this->assertSame(attempt_scheduler::STATUS_RUNNING, (int) $this->row($attemptid)->status);
        } finally {
            $lock->release();
            \local_catquizlab\local\sitting_lock::$maxwait = null;
        }
        $this->assertTrue(job_complete::execute(
            $attemptid,
            'finished',
            1000,
            $engine,
            '',
            '',
            'w1',
            '',
            1,
            worker_registry::generation_of('w1')
        )['acknowledged']);
    }

    /**
     * A worker of contract 1 — no execution on its calls — is handed no sitting.
     *
     * @return void
     */
    public function test_a_worker_of_the_old_contract_gets_no_sitting(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $answer = \local_catquizlab\external\job_claim::execute('w-old', 1);
        $this->assertFalse($answer['hasjob']);
        $this->assertSame(get_string('job:outdatedworker', 'local_catquizlab', 7), $answer['message']);
        $this->assertSame('contract', $answer['refusal']);
        $this->assertSame(7, \local_catquizlab\external\job_claim::WORKER_CONTRACT);
        // A worker of contract 2 (0.7.92, without the planned start of the server) drains: nothing new.
        $answer = \local_catquizlab\external\job_claim::execute('w-old', 2);
        $this->assertSame([false, 'contract'], [$answer['hasjob'], $answer['refusal']]);
        // Nor does one of contract 3 (before 0.7.98, without its process generation, #184).
        $answer = \local_catquizlab\external\job_claim::execute('w-old', 3);
        $this->assertSame([false, 'contract'], [$answer['hasjob'], $answer['refusal']]);
        // Nor one of contract 5, which does not hold when the course is changed (#217).
        $answer = \local_catquizlab\external\job_claim::execute('w-old', 5);
        $this->assertSame([false, 'contract'], [$answer['hasjob'], $answer['refusal']]);
    }

    /**
     * A reset retry counter repeats try numbers, never the execution's identity (#173 AK07): the old execution's
     * calls stay fenced although its try number is the new one's.
     *
     * @return void
     */
    public function test_a_reset_retry_counter_does_not_reuse_the_execution_identity(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid, $runid] = $this->sitting();
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $attemptid, 'status' => attempt_scheduler::STATUS_QUEUED,
            'tries' => 0, 'executionid' => 0, 'leaseowner' => null, 'leaseexpires' => 0, 'nextruntime' => 0]);
        $DB->set_field('local_catquizlab_run', 'status', \local_catquizlab\local\registry::STATUS_READY, ['id' => $runid]);
        [, $usage] = $this->engine($userid, 0, 1);

        $first = \local_catquizlab\external\job_claim::execute(
            'w1',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            worker_registry::generation_of('w1')
        );
        $this->assertSame($attemptid, (int) $first['attemptid']);
        $this->assertSame(1, (int) $first['execution']);
        // Bound to its activity before it was handed out, and the history says to which (#187).
        $started = json_decode((string) $DB->get_field(
            'local_catquizlab_attemptlog',
            'diagnosis',
            ['id' => (int) $first['executionid']]
        ), true);
        $this->assertSame($this->cmid, (int) $started['binding']['cmid']);
        $this->assertSame($this->cmid, (int) $first['quizcmid']);
        $this->assertTrue(sitting_bind::execute($attemptid, $usage, 'w1', (int) $first['executionid'])['found']);
        // A broken invariant: held; a person puts it back, which clears the try counter.
        job_complete::execute(
            $attemptid,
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
        $this->assertSame(attempt_scheduler::STATUS_FAILED, (int) $this->row($attemptid)->status);
        $this->assertSame(1, \local_catquizlab\local\run_lifecycle::requeue_failed($runid));
        $this->assertSame(0, (int) $this->row($attemptid)->tries, 'the counter was reset');

        $second = \local_catquizlab\external\job_claim::execute(
            'w1',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            worker_registry::generation_of('w1')
        );
        $this->assertSame($attemptid, (int) $second['attemptid']);
        $this->assertSame(1, (int) $second['execution'], 'the same try number again');
        $this->assertNotSame((int) $first['executionid'], (int) $second['executionid'], 'never the same identity');
        $this->assertGreaterThan((int) $first['executionid'], (int) $second['executionid']);

        // Execution one, late, with the same worker name and the same try number: fenced.
        $this->assertSame(lease_fence::OTHER_EXECUTION, sitting_bind::execute(
            $attemptid,
            $usage,
            'w1',
            (int) $first['executionid']
        )['fence']);
        $late = job_complete::execute(
            $attemptid,
            'failed',
            10,
            0,
            'late',
            '',
            'w1',
            '',
            (int) $first['executionid'],
            worker_registry::generation_of('w1')
        );
        $this->assertSame(lease_fence::OTHER_EXECUTION, $late['fence']);
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, (int) $this->row($attemptid)->status);
        $this->assertSame((int) $second['executionid'], (int) $this->row($attemptid)->executionid);

        // The history tells the two executions apart by their identity, though their try numbers are the same.
        $started = array_values($DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $attemptid,
            'outcome' => attempt_history::STARTED], 'id ASC', 'id, tryno, executionid'));
        $this->assertSame([1, 1], array_map(static fn($r) => (int) $r->tryno, $started));
        $this->assertSame(
            [(int) $first['executionid'], (int) $second['executionid']],
            array_map(static fn($r) => (int) $r->executionid, $started)
        );
        $this->assertSame(
            [(int) $first['executionid'], (int) $second['executionid']],
            array_map(static fn($r) => (int) $r->id, $started),
            'the identity is the STARTED row'
        );
    }

    /**
     * A server that cannot be asked has decided nothing (#173 AK09): "lookup-failed", not found — transient, never
     * an identity problem; the worker retries it as "[state:unavailable]".
     *
     * @return void
     */
    public function test_a_database_that_cannot_be_asked_is_transient(): void {
        $unreachable = new class extends engine_identity {
            /**
             * The database fails.
             *
             * @param int $sittingid The sitting.
             * @param int $qubaid The usage.
             * @return array
             */
            protected static function resolve_unguarded(int $sittingid, int $qubaid): array {
                throw new \dml_read_exception('connection lost');
            }
        };
        $answer = $unreachable::resolve(1, 2);
        $this->assertFalse($answer['found']);
        $this->assertSame(engine_identity::LOOKUP_FAILED, $answer['reason']);
        $this->assertSame(
            'state_unavailable',
            \local_catquizlab\local\reason_catalog::failure('[state:unavailable] Before the start, the server does not know')
        );
    }

    /**
     * What a first binding of the sitting writes, read back: the sitting, its history, the account's activity attempts.
     *
     * @param int $attemptid The sitting.
     * @return string A fingerprint.
     */
    protected function fingerprint(int $attemptid): string {
        global $DB;

        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid]);
        $hosts = $DB->get_records(
            'adaptivequiz_attempt',
            null,
            'id',
            'id, userid, instance, uniqueid, attemptstate, questionsattempted'
        );
        $log = $DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $attemptid], 'id', 'id, outcome');

        return sha1(json_encode([$sitting, $hosts, $log]));
    }

    /**
     * R2-P0-1 (#173 AK09): everything a binding asserts is checked before it is written. A usage of another component,
     * in another context, an attempt without its usage, with a broken count, or one the host no longer has in progress
     * is refused with its own reason, and nothing changes — until 0.7.93 the binding was written first and the usage
     * checked after.
     *
     * @return void
     */
    public function test_a_first_binding_is_checked_whole_before_it_is_written(): void {
        global $DB;
        $this->resetAfterTest();
        [$attemptid, $userid] = $this->sitting();
        $cases = [
            'component' => static function (int $engine, int $usage) use ($DB): void {
                $DB->set_field('question_usages', 'component', 'mod_quiz', ['id' => $usage]);
            },
            'context' => static function (int $engine, int $usage) use ($DB): void {
                $DB->set_field('question_usages', 'contextid', 1, ['id' => $usage]);
            },
            'quba' => static function (int $engine, int $usage) use ($DB): void {
                $DB->delete_records('question_attempts', ['questionusageid' => $usage]);
                $DB->delete_records('question_usages', ['id' => $usage]);
            },
            'count' => static function (int $engine, int $usage) use ($DB): void {
                $DB->set_field('adaptivequiz_attempt', 'questionsattempted', -1, ['id' => $engine]);
            },
            'complete' => static function (int $engine, int $usage) use ($DB): void {
                $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'complete', ['id' => $engine]);
            },
        ];
        $expected = ['component' => engine_identity::QUBA_FOREIGN_COMPONENT, 'context' => engine_identity::QUBA_FOREIGN_CONTEXT,
            'quba' => engine_identity::QUBA_MISSING, 'count' => engine_identity::INVALID_COUNT,
            'complete' => engine_identity::HOST_NOT_IN_PROGRESS];
        foreach ($cases as $name => $break) {
            [$engine, $usage] = $this->engine($userid, 0, 1);
            $break($engine, $usage);
            $before = $this->fingerprint($attemptid);
            $answer = engine_identity::bind($attemptid, $usage, 'w1', 1);
            $this->assertFalse($answer['found'], $name);
            $this->assertFalse($answer['newly'], $name);
            $this->assertSame($expected[$name], $answer['reason'], $name);
            $this->assertSame($before, $this->fingerprint($attemptid), "{$name}: nothing written");
            $this->assertSame(0, (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $attemptid]));
            // The next case starts from the account's only attempt again.
            $DB->delete_records('question_attempts', ['questionusageid' => $usage]);
            $DB->delete_records('question_usages', ['id' => $usage]);
            $DB->delete_records('adaptivequiz_attempt', ['id' => $engine]);
        }
        // The whole attempt, checked the same way, is bound.
        [$engine, $usage] = $this->engine($userid, 0, 1);
        $answer = engine_identity::bind($attemptid, $usage, 'w1', 1);
        $this->assertTrue($answer['newly']);
        $this->assertSame($engine, (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $attemptid]));
    }

    /**
     * R2-P0-1: between the checks and the write another writer binds the sitting, takes its execution, or the database
     * fails. The write is conditional on the sitting as checked: another binding stays and is said (bind-lost), a lost
     * lease is said as the fence, a failed write is unknown and transient — never a success.
     *
     * @return void
     */
    public function test_a_change_between_the_checks_and_the_write_is_never_a_binding(): void {
        global $DB;
        $this->resetAfterTest();
        [$attemptid, $userid] = $this->sitting();
        [$engine, $usage] = $this->engine($userid, 0, 1);
        try {
            // Another binding made in between (a writer outside the lock).
            engine_identity::simulate('beforebind', static function (int $id) use ($DB): void {
                $DB->set_field('local_catquizlab_attempt', 'engineattemptid', 424242, ['id' => $id]);
            });
            $answer = engine_identity::bind($attemptid, $usage, 'w1', 1);
            $this->assertSame(engine_identity::BIND_LOST, $answer['reason']);
            $this->assertFalse($answer['newly']);
            $this->assertSame(424242, (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $attemptid]));
            $DB->set_field('local_catquizlab_attempt', 'engineattemptid', 0, ['id' => $attemptid]);

            // The execution taken over in between (a reclaim): the fence, nothing bound.
            engine_identity::simulate('beforebind', static function (int $id) use ($DB): void {
                $DB->set_field('local_catquizlab_attempt', 'executionid', 2, ['id' => $id]);
            });
            $answer = engine_identity::bind($attemptid, $usage, 'w1', 1);
            $this->assertSame(engine_identity::NOT_LEASE_HOLDER, $answer['reason']);
            $this->assertSame(lease_fence::OTHER_EXECUTION, $answer['fence']);
            $this->assertSame(0, (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $attemptid]));
            $DB->set_field('local_catquizlab_attempt', 'executionid', 1, ['id' => $attemptid]);

            // The database failing on a read before the write: decided nothing; on the write: unknown.
            engine_identity::simulate('beforebind', static function (): void {
                throw new \dml_read_exception('simulated');
            });
            $this->assertSame(engine_identity::LOOKUP_FAILED, engine_identity::bind($attemptid, $usage, 'w1', 1)['reason']);
            engine_identity::simulate('beforebind', null);
            engine_identity::simulate('bindwrite', static function (): void {
                throw new \dml_write_exception('simulated');
            });
            $answer = engine_identity::bind($attemptid, $usage, 'w1', 1);
            $this->assertSame(engine_identity::BIND_WRITE_UNKNOWN, $answer['reason']);
            $this->assertFalse($answer['found']);
            $this->assertSame(0, (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $attemptid]));
        } finally {
            engine_identity::simulate('beforebind', null);
            engine_identity::simulate('bindwrite', null);
        }
        // Afterwards the same call binds.
        $this->assertTrue(engine_identity::bind($attemptid, $usage, 'w1', 1)['newly']);
        $this->assertSame($engine, (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $attemptid]));
    }

    /**
     * R2-P0-1: the web service keeps a refusal in the history with its reason code — once per execution and reason —
     * and a transient one not at all.
     *
     * @return void
     */
    public function test_the_web_service_keeps_a_refusal_once(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid] = $this->sitting();
        [, $usage] = $this->engine($userid, 0, 1);
        $DB->set_field('question_usages', 'component', 'mod_quiz', ['id' => $usage]);
        $this->assertSame(engine_identity::QUBA_FOREIGN_COMPONENT, sitting_bind::execute($attemptid, $usage, 'w1', 1)['reason']);
        sitting_bind::execute($attemptid, $usage, 'w1', 1);
        $refused = array_values(array_filter(
            attempt_history::of_attempt($attemptid),
            static fn($r) => $r['outcome'] === attempt_history::BIND_REFUSED
        ));
        $this->assertCount(1, $refused);
        $this->assertSame(engine_identity::QUBA_FOREIGN_COMPONENT, $DB->get_field(
            'local_catquizlab_attemptlog',
            'reasoncode',
            ['attemptid' => $attemptid, 'outcome' => attempt_history::BIND_REFUSED]
        ));
        $this->assertSame(0, (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $attemptid]));
        try {
            engine_identity::simulate('beforebind', static function (): void {
                throw new \dml_read_exception('simulated');
            });
            $DB->set_field('question_usages', 'component', 'mod_adaptivequiz', ['id' => $usage]);
            $this->assertSame(engine_identity::LOOKUP_FAILED, sitting_bind::execute($attemptid, $usage, 'w1', 1)['reason']);
        } finally {
            engine_identity::simulate('beforebind', null);
        }
        $this->assertSame(1, $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $attemptid,
            'outcome' => attempt_history::BIND_REFUSED]));
    }

    /**
     * CLARA run 135 (05.12.2026, #187): a page that did not offer the sitting's attempt, or answered with a 5xx, while
     * the server has that attempt in progress, is navigation — retried with backoff — not an identity verdict that holds
     * the sitting and, three in a row, pauses the run. What repeats whatever the load (4xx, error page, redirect) is
     * deterministic. An attempt that is not the sitting's stays an identity verdict.
     */
    public function test_a_page_without_the_attempt_is_navigation_not_identity(): void {
        $cases = [
            '[nav:no-continue] Back at the activity, engine attempt 36829 was in progress and the page offers none to '
                . 'continue; the server now: inprogress (usage 34906, 10 answered).' => 'navigation_error',
            '[nav:http-500] Opening https://x/mod/adaptivequiz/view.php answered HTTP 500. Nothing clicked.' => 'http_error',
            '[nav:error-page] The activity page is Moodle\'s error page: Ungültige Kursmodul-ID. Nothing clicked.'
                => 'submit_moodle_error_page',
            '[nav:elsewhere] Expected the activity page of course module 5, landed on /my/?id=.'
                => 'submit_unexpected_redirect',
            // A missing permission and a course module that is not there have codes of their own since 0.7.98 (#187).
            '[nav:http-403] Opening https://x/mod/adaptivequiz/view.php answered HTTP 403. Nothing clicked.'
                => 'permission_denied',
            '[nav:http-410] Opening https://x/mod/adaptivequiz/view.php answered HTTP 410. Nothing clicked.'
                => 'submit_http_4xx',
            '[nav:unreachable] Could not open https://x/mod/adaptivequiz/view.php: net::ERR_CONNECTION_RESET'
                => 'navigation_error',
            '[identity:usage-mismatch] Before going back in, the server does not know this sitting\'s attempt.'
                => 'identity_mismatch',
        ];
        foreach ($cases as $message => $code) {
            $this->assertSame($code, local\reason_catalog::failure($message), $message);
            $this->assertSame($code, local\reason_catalog::reported('', $message), $message);
        }
        $this->assertSame('capacity', local\circuit_breaker::category('navigation_error'));
        $this->assertSame('capacity', local\circuit_breaker::category('http_error'));
        $this->assertNotContains('navigation_error', local\circuit_breaker::HOLD_CAUSES);
        $this->assertNotContains('http_error', local\circuit_breaker::HOLD_CAUSES);
        // Permission, an invalid course module, a lost session: the same whatever the load — the breaker's
        // deterministic class, not a hold of the sitting (only a broken invariant holds it).
        foreach (['submit_http_4xx', 'submit_moodle_error_page', 'submit_unexpected_redirect'] as $code) {
            $this->assertSame('deterministic', local\circuit_breaker::category($code), $code);
            $this->assertNotContains($code, local\circuit_breaker::HOLD_CAUSES, $code);
        }
    }
}
