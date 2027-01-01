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
use local_catquizlab\external\worker_heartbeat;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\circuit_breaker;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_log;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\circuit_breaker::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\attempt_scheduler::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\job_complete::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\worker_heartbeat::class)]
/**
 * Lease, retry and circuit breaker kept apart from a run's terminal failure (#133).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\circuit_breaker
 * @covers     \local_catquizlab\local\attempt_scheduler
 * @covers     \local_catquizlab\external\job_complete
 * @covers     \local_catquizlab\external\worker_heartbeat
 */
final class run_recovery_test extends \advanced_testcase {
    /**
     * A run with sittings: so many queued, so many failed for good with a cause.
     *
     * @param int $queued Queued sittings.
     * @param int $failed Failed sittings.
     * @param string $cause The failure message of each failed one.
     * @return int The run.
     */
    protected function run_with(int $queued, int $failed, string $cause = '[submit:http_5xx] submit answer 3'): int {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $runid = (int) $run->id;
        run_lifecycle::set_status($runid, registry::STATUS_RUNNING, 'test');
        for ($i = 0; $i < $queued + $failed; $i++) {
            $person = $generator->create_person(['runid' => $runid]);
            $isfailed = $i >= $queued;
            $id = (int) $DB->insert_record('local_catquizlab_attempt', (object) [
                'runid' => $runid, 'personid' => $person->id,
                'status' => $isfailed ? attempt_scheduler::STATUS_FAILED : attempt_scheduler::STATUS_QUEUED,
                'tries' => $isfailed ? attempt_scheduler::MAX_TRIES : 0, 'lasterror' => $isfailed ? $cause : null,
                'timecreated' => time(), 'timemodified' => time() - ($isfailed ? 0 : 60),
            ]);
            if ($isfailed) {
                attempt_history::record($id, attempt_history::FAILED, [
                    'detail' => $cause, 'tryno' => attempt_scheduler::MAX_TRIES,
                ]);
            }
        }

        return $runid;
    }

    /**
     * Run 51: 250 planned, 210 queued, 40 failed, held as failed by an earlier version — migrated, resumed.
     *
     * @return void
     */
    public function test_run_51_is_paused_not_failed_and_resumes_without_losing_history(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->run_with(210, 40);
        // As 0.7.37 held it: failed, by the breaker.
        run_lifecycle::update_run((object) ['id' => $runid, 'status' => registry::STATUS_FAILED,
            'lasterror' => '[submit:http_5xx] submit answer 3'], 'circuit_breaker_tripped');

        // The upgrade turns it into what it was: running, paused, with its cause.
        $this->assertSame(1, circuit_breaker::migrate_failed_held());
        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        $this->assertSame(registry::STATUS_RUNNING, (int) $run->status, 'not terminal');
        $this->assertTrue(circuit_breaker::is_held($run));
        $this->assertSame('circuit_breaker:submit_http_5xx', run_lifecycle::pause_reason($runid));
        $this->assertSame(0, circuit_breaker::migrate_failed_held(), 'once');

        // The queue says what is held and why: 210 held, 40 failed for good, nothing claimable.
        $queue = attempt_scheduler::queue_breakdown((int) $run->experimentid);
        $this->assertSame([210, 40, 0], [$queue['paused'], $queue['failed'], $queue['claimable']]);
        $this->assertStringContainsString('HTTP 5xx', $queue['pausecauses'][0]['line']);
        $this->assertStringContainsString('210', $queue['pausecauses'][0]['line']);
        $this->assertStringContainsString(
            'Paused by the circuit breaker',
            \local_catquizlab\local\run_registry::status_label_of($run)
        );

        // Resumed: the 40 go back with a history row each; their failure history stays.
        $failedbefore = $DB->count_records('local_catquizlab_attemptlog', [
            'runid' => $runid, 'outcome' => attempt_history::FAILED,
        ]);
        $resumed = circuit_breaker::reset_and_continue($runid);
        $this->assertSame(['ok' => true, 'released' => 40], $resumed);
        $this->assertFalse(run_lifecycle::is_paused($runid));
        $this->assertSame(250, $DB->count_records(
            'local_catquizlab_attempt',
            ['runid' => $runid, 'status' => attempt_scheduler::STATUS_QUEUED]
        ));
        $this->assertSame($failedbefore, $DB->count_records(
            'local_catquizlab_attemptlog',
            ['runid' => $runid, 'outcome' => attempt_history::FAILED]
        ), 'failure history kept');
        $this->assertSame(40, $DB->count_records(
            'local_catquizlab_attemptlog',
            ['runid' => $runid, 'outcome' => attempt_history::REQUEUED]
        ));

        // Idempotent: a second press changes nothing and records nothing.
        $logs = $DB->count_records('local_catquizlab_runlog', ['runid' => $runid]);
        $this->assertSame(['ok' => true, 'released' => 0, 'reason' => 'not-held'], circuit_breaker::reset_and_continue($runid));
        $this->assertSame($logs, $DB->count_records('local_catquizlab_runlog', ['runid' => $runid]));

        // Every transition in the run's log, in order.
        // Sorted in SQL: get_fieldset_select() takes no sort (2026120900).
        $events = $DB->get_fieldset_sql('SELECT event FROM {local_catquizlab_runlog} WHERE runid = ? ORDER BY id', [$runid]);
        $this->assertContains(run_log::RUN_AUTOPAUSED, $events);
        $this->assertContains(run_log::RUN_RESUMED, $events);
    }

    /**
     * The breaker pauses by cause; a run held for a capacity cause says so.
     *
     * @return void
     */
    public function test_the_breaker_pauses_by_cause(): void {
        $this->resetAfterTest();

        $runid = $this->run_with(5, circuit_breaker::THRESHOLD, '[submit:connect_timeout] submit answer 2');
        $verdict = circuit_breaker::check($runid);
        $this->assertTrue($verdict['tripped']);
        $this->assertSame(['submit_connect_timeout', 'capacity'], [$verdict['cause'], $verdict['category']]);
        $this->assertTrue(run_lifecycle::is_paused($runid));
        $this->assertFalse(circuit_breaker::check($runid)['tripped'], 'once');
        $this->assertSame('deterministic', circuit_breaker::category('engine_exception'));
    }

    /**
     * A heartbeat keeps the lease of the sitting its worker holds, and tells a worker that lost it.
     *
     * @return void
     */
    public function test_the_heartbeat_renews_the_lease_and_reports_a_lost_one(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->run_with(1, 0);
        $attemptid = (int) $DB->get_field('local_catquizlab_attempt', 'id', ['runid' => $runid]);
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $attemptid, 'tries' => 1, 'executionid' => 1,
            'status' => attempt_scheduler::STATUS_RUNNING, 'leaseowner' => 'w1', 'leaseexpires' => time() + 10]);
        // The lease owner is a registered process (#184): a report of an unknown worker is fenced.
        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_worker('w1');
        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->hand_out($attemptid, 'w1');

        $this->assertTrue(attempt_scheduler::renew_lease('w1', $attemptid, 1));
        $expires = (int) $DB->get_field('local_catquizlab_attempt', 'leaseexpires', ['id' => $attemptid]);
        $this->assertGreaterThan(time() + 200, $expires);
        $this->assertFalse(attempt_scheduler::renew_lease('w2', $attemptid, 1), 'not another worker\'s');
        $this->assertFalse(attempt_scheduler::renew_lease('w1', $attemptid, 2), 'not another execution\'s (#173)');
        $this->assertFalse(attempt_scheduler::renew_lease('w1', $attemptid, 0), 'not without the execution (#173)');

        $reply = worker_heartbeat::execute(
            'w1',
            $attemptid,
            'working',
            '',
            1,
            \local_catquizlab\local\worker_registry::generation_of('w1')
        );
        $this->assertFalse($reply['leaselost']);
        // The sitting went back to the queue: the worker learns it with its next heartbeat.
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_QUEUED, ['id' => $attemptid]);
        $lost = worker_heartbeat::execute(
            'w1',
            $attemptid,
            'working',
            '',
            1,
            \local_catquizlab\local\worker_registry::generation_of('w1')
        );
        $this->assertTrue($lost['leaselost']);
        $this->assertSame('requeued', $lost['leasefate']);
        $this->assertFalse(worker_heartbeat::execute(
            'w1',
            0,
            'waiting',
            '',
            0,
            \local_catquizlab\local\worker_registry::generation_of('w1')
        )['leaselost']);
        $this->assertSame('', worker_heartbeat::execute(
            'w1',
            0,
            'waiting',
            '',
            0,
            \local_catquizlab\local\worker_registry::generation_of('w1')
        )['leasefate']);
    }

    /**
     * An expired lease is requeued with what the server knew, not blindly.
     *
     * @return void
     */
    public function test_an_expired_lease_says_what_the_server_knew(): void {
        global $DB;
        $this->resetAfterTest();

        $runid = $this->run_with(1, 0);
        $attemptid = (int) $DB->get_field('local_catquizlab_attempt', 'id', ['runid' => $runid]);
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $attemptid, 'tries' => 1,
            'status' => attempt_scheduler::STATUS_RUNNING, 'leaseowner' => 'w1', 'leaseexpires' => time() - 5]);
        // The lease owner is a registered process (#184): a report of an unknown worker is fenced.
        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_worker('w1');

        $this->assertSame(1, attempt_scheduler::reclaim_stale($runid, 600));
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $attemptid]
        ));
        $requeued = $DB->get_record('local_catquizlab_attemptlog', ['attemptid' => $attemptid,
            'outcome' => attempt_history::REQUEUED]);
        $this->assertStringContainsString('lease_expired (worker w1; no engine attempt: ', $requeued->detail);
    }

    /**
     * A report from a worker that no longer holds the sitting is kept, not applied.
     *
     * @return void
     */
    public function test_a_late_report_does_not_overwrite_the_next_execution(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->run_with(1, 0);
        $attemptid = (int) $DB->get_field('local_catquizlab_attempt', 'id', ['runid' => $runid]);
        // The second execution holds it now.
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $attemptid, 'tries' => 2, 'executionid' => 2,
            'status' => attempt_scheduler::STATUS_RUNNING, 'leaseowner' => 'w2', 'leaseexpires' => time() + 300]);
        // The lease owner is a registered process (#184): a report of an unknown worker is fenced.
        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_worker('w2');

        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->hand_out($attemptid, 'w1');
        $reply = job_complete::execute($attemptid, 'failed', 1000, 0, '[submit:http_5xx] late', '', 'w1', '', 1);
        $this->assertFalse($reply['acknowledged']);
        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid]);
        $this->assertSame([attempt_scheduler::STATUS_RUNNING, 'w2', 2], [(int) $sitting->status, $sitting->leaseowner,
            (int) $sitting->tries], 'the second execution is untouched');
        $stale = $DB->get_record('local_catquizlab_attemptlog', ['attemptid' => $attemptid, 'outcome' => attempt_history::STALE]);
        $this->assertStringContainsString('report of w1, execution #1 (failed), fenced (other-owner), not applied', $stale->detail);

        // A report without the identity is not taken either (#173): before 0.7.85 one without a worker skipped the check.
        $this->assertFalse(job_complete::execute($attemptid, 'failed', 1000, 0, 'no name')['acknowledged']);
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $attemptid]
        ));

        // The holder's own report is applied as before.
        $this->assertTrue(job_complete::execute($attemptid, 'failed', 1000, 0, 'real failure', '', 'w2', '', 2)['acknowledged']);
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $attemptid]
        ));
    }

    /**
     * Sittings that no run can hand out are counted with their cause, per run: the run's state, and where it failed
     * the reason it failed with (#133 AK2).
     *
     * @return void
     */
    public function test_unclaimable_sittings_name_their_cause_per_run(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();

        // A failed run whose sittings were left queued (as earlier versions left them), with its reason.
        $failed = $this->run_with(7, 0);
        $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $failed]), true) ?: [];
        $manifest['lifecycle']['failedreason'] = 'cat-not-ready: pool too small';
        run_lifecycle::update_run((object) ['id' => $failed, 'status' => registry::STATUS_FAILED,
            'manifestjson' => json_encode($manifest)], 'test');
        $scheduled = $this->run_with(3, 0);
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_SCHEDULED, ['id' => $scheduled]);

        $queue = attempt_scheduler::queue_breakdown();
        $this->assertSame(10, $queue['blocked']);
        $this->assertSame(0, $queue['claimable']);
        $causes = array_column($queue['blockcauses'], null, 'runid');
        $this->assertSame(7, $causes[$failed]['waiting']);
        $this->assertStringStartsWith(get_string('status:failed', 'local_catquizlab') . ': ', $causes[$failed]['cause']);
        $this->assertStringContainsString('pool too small', $causes[$failed]['line']);
        $this->assertSame(get_string('status:scheduled', 'local_catquizlab'), $causes[$scheduled]['cause']);
        $this->assertStringContainsString('3', $causes[$scheduled]['line']);

        // And the progress page lists them under the unclaimable count.
        $PAGE->set_url('/local/catquizlab/runs.php');
        $PAGE->set_context(\context_system::instance());
        $html = $PAGE->get_renderer('core')->render_from_template(
            'local_catquizlab/progress',
            \local_catquizlab\local\progress_view::context(0)
        );
        $this->assertStringContainsString('data-region="catquizlab-blockcauses"', $html);
        $this->assertStringContainsString(s($causes[$failed]['line']), $html);
    }

    /**
     * A resume of the same generation keeps what the engine wrote (#174 AK01, re-audit 03.12.2026 §3.2): the breaker's
     * release removes only the starting abilities an earlier version seeded, not the measured rows of the persons whose
     * sittings go on, and never another run's persons in a context both runs map. RED with user_provisioner.php and
     * circuit_breaker.php of 0.7.95: every row of the run's contexts was deleted.
     *
     * @return void
     */
    public function test_a_resume_keeps_the_engine_state_and_removes_only_old_seeds(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!$DB->get_manager()->table_exists('local_catquiz_personparams')) {
            $this->markTestSkipped('Needs local_catquiz.');
        }
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $runid = $this->run_with(2, 1);
        $own = 7101;
        $sharedctx = 7102;
        $generator->create_root_scale($runid, $own);
        $DB->insert_record('local_catquizlab_scalemap', (object) ['runid' => $runid, 'level' => 1, 'catscaleid' => 2,
            'parentcatscaleid' => 1, 'contextid' => $sharedctx, 'nodekey' => 'sub', 'generation' => 1, 'timecreated' => time()]);
        $other = (int) $generator->create_run()->id;
        $generator->create_root_scale($other, $sharedctx);
        $mine = (int) $DB->get_field_sql('SELECT MIN(id) FROM {local_catquizlab_person} WHERE runid = ?', [$runid]);
        $DB->set_field('local_catquizlab_person', 'moodleuserid', 8001, ['id' => $mine]);
        $theirs = $generator->create_person(['runid' => $other, 'moodleuserid' => 8002]);
        $row = static fn(int $user, int $ctx, bool $seed): \stdClass => (object) ['userid' => $user, 'catscaleid' => 1,
            'contextid' => $ctx, 'attemptid' => $seed ? 0 : 55, 'ability' => $seed ? 0.0 : 0.7,
            'standarderror' => $seed ? null : 0.4, 'status' => $seed ? 0 : 1, 'timecreated' => time(),
            'timemodified' => time()];
        $measured = [$DB->insert_record('local_catquiz_personparams', $row(8001, $own, false)),
            $DB->insert_record('local_catquiz_personparams', $row(8001, $sharedctx, false)),
            $DB->insert_record('local_catquiz_personparams', $row(8002, $sharedctx, false)),
            $DB->insert_record('local_catquiz_personparams', $row(8002, $sharedctx, true))];
        for ($i = 0; $i < 50; $i++) {
            $DB->insert_record('local_catquiz_personparams', $row(9000 + $i, $own, true));
        }
        $DB->insert_record('local_catquiz_personparams', $row(8001, $sharedctx, true));
        run_lifecycle::update_run((object) ['id' => $runid, 'status' => registry::STATUS_FAILED,
            'lasterror' => '[submit:http_5xx] submit answer 3'], 'circuit_breaker_tripped');
        circuit_breaker::migrate_failed_held();

        $this->assertTrue(circuit_breaker::reset_and_continue($runid)['ok']);

        foreach ($measured as $id) {
            $this->assertTrue($DB->record_exists('local_catquiz_personparams', ['id' => $id]), "measured or other run's row {$id}");
        }
        $this->assertSame(
            0,
            $DB->count_records('local_catquiz_personparams', ['contextid' => $own, 'status' => 0]),
            'the old seeds of the run\'s own context are gone'
        );
        $this->assertSame(0, $DB->count_records('local_catquiz_personparams', ['contextid' => $sharedctx, 'userid' => 8001,
            'status' => 0]), 'its own person\'s seed in the shared context too');
        $this->assertSame(4, $DB->count_records('local_catquiz_personparams'));
    }
}
