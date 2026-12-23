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

/**
 * Deleting things, and not deleting the things next to them.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab;

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\purger;
use local_catquizlab\local\registry;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\purger::class)]
/**
 * Purger tests.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\purger
 */
final class purger_test extends \advanced_testcase {
    /**
     * A run with attempts.
     *
     * @param int $status The run status.
     * @param int $attempts How many attempts.
     * @param int $attemptstatus Their status.
     * @return int The run id.
     */
    protected function make_run(
        int $status = registry::STATUS_READY,
        int $attempts = 2,
        int $attemptstatus = attempt_scheduler::STATUS_QUEUED
    ): int {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $runid = (int) $generator->create_run()->id;
        $DB->set_field('local_catquizlab_run', 'status', $status, ['id' => $runid]);

        for ($i = 0; $i < $attempts; $i++) {
            $DB->insert_record('local_catquizlab_attempt', (object) [
                'runid' => $runid, 'personid' => 0, 'status' => $attemptstatus, 'tries' => 0,
                'nextruntime' => 0, 'timecreated' => time(), 'timemodified' => time(),
            ]);
        }

        return $runid;
    }

    /**
     * Deleting a run takes its rows and leaves its neighbours.
     *
     * @return void
     */
    public function test_deleting_a_run_leaves_the_others(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $doomed = $this->make_run();
        $keep = $this->make_run();

        $result = purger::delete_run($doomed);

        $this->assertTrue($result['ok']);
        $this->assertFalse($DB->record_exists('local_catquizlab_run', ['id' => $doomed]));
        $this->assertSame(0, $DB->count_records('local_catquizlab_attempt', ['runid' => $doomed]));

        // The point of a narrow delete: the run beside it is untouched.
        $this->assertTrue($DB->record_exists('local_catquizlab_run', ['id' => $keep]));
        $this->assertSame(2, $DB->count_records('local_catquizlab_attempt', ['runid' => $keep]));
    }

    /**
     * A run being played is refused, unless forced.
     *
     * @return void
     */
    public function test_a_played_run_is_refused_then_forced(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->make_run(registry::STATUS_RUNNING, 1, attempt_scheduler::STATUS_RUNNING);

        // Deleting under a worker strands the claim it holds.
        $refused = purger::delete_run($runid);
        $this->assertFalse($refused['ok']);
        $this->assertSame('run-is-being-played', $refused['reason']);
        $this->assertTrue($DB->record_exists('local_catquizlab_run', ['id' => $runid]));

        // Forcing exists because a worker can be gone without having said so,
        // and then this is the only way out.
        $forced = purger::delete_run($runid, false, true);
        $this->assertTrue($forced['ok']);
        $this->assertFalse($DB->record_exists('local_catquizlab_run', ['id' => $runid]));
    }

    /**
     * There is one global emergency instrument (#194): "Stop the pipeline" is the global stop; the maintenance actions
     * refuse while execution is not stopped and quiet, and never act as a stop themselves.
     *
     * @covers \local_catquizlab\local\purger::kill_tasks
     * @covers \local_catquizlab\local\purger::kill_workers
     * @return void
     */
    public function test_the_maintenance_actions_refuse_unless_stopped_and_quiet(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->assertFalse(method_exists(purger::class, 'kill_pipeline'), 'no second global emergency mechanism');
        $runid = $this->make_run();
        \local_catquizlab\task\orchestrate_run::queue($runid);
        worker_registry::acquire_slot(1, 'zombie');
        $tasks = $DB->count_records('task_adhoc');

        $this->assertSame(-1, purger::kill_tasks());
        $this->assertSame('not-stopped', purger::kill_workers()['refused']);
        \local_catquizlab\local\global_control::pause(2);
        $this->assertSame(-1, purger::kill_tasks());
        $this->assertSame('not-stopped', purger::kill_workers()['refused']);
        $this->assertSame($tasks, $DB->count_records('task_adhoc'));
        $this->assertTrue($DB->record_exists('local_catquizlab_worker', ['workerid' => 'zombie']));
        $this->assertSame(2, $DB->count_records('local_catquizlab_attempt', ['runid' => $runid,
            'status' => attempt_scheduler::STATUS_QUEUED]), 'nothing closed');
    }

    /**
     * Stopped and quiet: only this plugin's stuck work-building tasks are dropped — not a running one, not one that
     * carries an order, not another plugin's.
     *
     * @covers \local_catquizlab\local\purger::kill_tasks
     * @return void
     */
    public function test_only_our_stuck_work_building_tasks_are_dropped(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->make_run();
        \local_catquizlab\task\orchestrate_run::queue($runid);
        $stuck = (int) $DB->get_field('task_adhoc', 'id', ['classname' => '\local_catquizlab\task\orchestrate_run']);
        $DB->set_field('task_adhoc', 'faildelay', 3600, ['id' => $stuck]);
        $planning = new \local_catquizlab\task\schedule_attempts();
        $planning->set_custom_data(['runid' => $runid]);
        \core\task\manager::queue_adhoc_task($planning);
        $healthy = (int) $DB->get_field('task_adhoc', 'id', ['classname' => '\local_catquizlab\task\schedule_attempts']);
        \local_catquizlab\task\prepare_experiment::queue(1, 0, 1);

        $stranger = new \core\task\asynchronous_backup_task();
        $stranger->set_custom_data(['backupid' => 'abc']);
        \core\task\manager::queue_adhoc_task($stranger);
        $DB->execute('UPDATE {task_adhoc} SET faildelay = 60');
        $DB->set_field('task_adhoc', 'timestarted', time(), ['id' => $healthy]);

        \local_catquizlab\local\global_control::stop(2);
        $before = $DB->count_records('task_adhoc');
        [$insql, $params] = $DB->get_in_or_equal(\local_catquizlab\local\experiment_stop::TASKS);
        $droppable = $DB->count_records_select(
            'task_adhoc',
            "classname {$insql} AND timestarted IS NULL AND faildelay > 0",
            $params
        );
        $this->assertGreaterThan(0, $droppable);
        $this->assertSame($droppable, purger::kill_tasks());
        $before -= $droppable - 1;
        $this->assertSame($before - 1, $DB->count_records('task_adhoc'));
        $this->assertFalse($DB->record_exists('task_adhoc', ['id' => $stuck]));
        $this->assertTrue($DB->record_exists('task_adhoc', ['id' => $healthy]), 'a running task stays');
        $this->assertTrue(
            $DB->record_exists('task_adhoc', ['classname' => '\local_catquizlab\task\prepare_experiment']),
            'an order is not dropped'
        );
        $this->assertTrue($DB->record_exists('task_adhoc', ['classname' => '\core\task\asynchronous_backup_task']));
        $this->assertTrue(
            $DB->record_exists('task_adhoc', ['classname' => '\local_catquizlab\task\global_operation']),
            'the stop\'s own handoff stays'
        );
    }

    /**
     * Stopped and quiet: the registry is cleared generation by generation; a process registered since keeps its row,
     * and no lease of another execution is given back.
     *
     * @covers \local_catquizlab\local\purger::kill_workers
     * @return void
     */
    public function test_clearing_workers_waits_for_quiet_and_keeps_newer_generations(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->make_run(registry::STATUS_RUNNING, 1, attempt_scheduler::STATUS_RUNNING);
        $DB->set_field('local_catquizlab_attempt', 'leaseowner', 'gone', ['runid' => $runid]);
        $DB->set_field('local_catquizlab_attempt', 'executionid', 77, ['runid' => $runid]);
        worker_registry::acquire_slot(1, 'gone');
        worker_registry::acquire_slot(2, 'alive');
        worker_registry::acquire_slot(3, 'lost');
        // Marked crashed by the heartbeat reaper (re-audit 16.12.2026, #194 AK01): nobody saw it end — no end.
        $DB->set_field('local_catquizlab_worker', 'status', worker_registry::STATUS_CRASHED, ['workerid' => 'lost']);
        $DB->set_field('local_catquizlab_worker', 'workerstate', worker_registry::STATE_LOST, ['workerid' => 'lost']);

        $stop = \local_catquizlab\local\global_control::stop(2);
        $this->assertSame(1, $stop['result']['interrupted']);
        // The interrupted execution is not confirmed ended: no maintenance yet.
        $this->assertSame('not-quiet', purger::kill_workers()['refused']);
        // Its process is found gone (the same generation, crashed, its pid gone on its host): confirmed.
        $DB->set_field('local_catquizlab_worker', 'status', worker_registry::STATUS_CRASHED, ['workerid' => 'gone']);
        $DB->set_field('local_catquizlab_worker', 'workerstate', 'stopped:process-gone', ['workerid' => 'gone']);
        $this->assertSame('', \local_catquizlab\local\global_control::maintenance_allowed());

        $result = purger::kill_workers();
        // Only the confirmed-gone row is removed; the running idle worker is asked to end and keeps its row until it
        // reports that it did (re-audit 11.12.2026, #194): no slot is freed under a live process.
        $this->assertSame(1, $result['workers']);
        $this->assertSame(1, $result['alive']);
        $this->assertSame(1, $result['unconfirmed'], 'a crashed row without a seen end is kept, not cleared');
        $this->assertSame(0, $result['attempts'], 'the stop gave the sitting back already; nothing of another');
        $this->assertSame(
            attempt_scheduler::STATUS_QUEUED,
            (int) $DB->get_field_sql('SELECT status FROM {local_catquizlab_attempt} WHERE runid = ?', [$runid])
        );
        $left = $DB->get_records_menu('local_catquizlab_worker', null, 'workerid', 'workerid, stoprequested');
        $this->assertSame(['alive', 'lost'], array_keys($left));
        $this->assertGreaterThan(0, (int) $left['alive']);
        $this->assertGreaterThan(0, (int) $left['lost'], 'asked to end, in case it still runs');

        // It ends and says so: the next clearing removes it. The lost one stays until its end is seen.
        $DB->set_field('local_catquizlab_worker', 'status', worker_registry::STATUS_STOPPED, ['workerid' => 'alive']);
        $this->assertSame(1, purger::kill_workers()['workers']);
        $this->assertSame(['lost'], $DB->get_fieldset_select('local_catquizlab_worker', 'workerid', '1 = 1'));
        // Its own stop report arrives (it was alive after all): now it goes.
        worker_registry::record_stop('lost', 'stop-requested');
        $this->assertSame(1, purger::kill_workers()['workers']);
        $this->assertSame(0, $DB->count_records('local_catquizlab_worker'));
    }

    /**
     * Clearing the task queue is one boundary with the global check (re-audit 11.12.2026, #194): refused while not quiet,
     * nothing deleted then.
     *
     * @return void
     */
    public function test_clearing_tasks_is_refused_until_quiet(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $task = new \local_catquizlab\task\kick_pipeline();
        $task->set_custom_data(['reason' => 'test']);
        \core\task\manager::queue_adhoc_task($task);
        $before = $DB->count_records_select('task_adhoc', $DB->sql_like('classname', ':c'), ['c' => '%local_catquizlab%']);
        $this->assertGreaterThan(0, $before);

        // Running: maintenance is refused outright.
        $this->assertSame(-1, purger::kill_tasks(null));
        $this->assertSame(
            $before,
            $DB->count_records_select('task_adhoc', $DB->sql_like('classname', ':c'), ['c' => '%local_catquizlab%'])
        );

        // Stopped and quiet: allowed.
        \local_catquizlab\local\global_control::stop(2);
        $this->assertGreaterThanOrEqual(0, purger::kill_tasks(null));
    }

    /**
     * Deleting results keeps the run and its traces.
     *
     * @return void
     */
    public function test_deleting_results_keeps_the_run(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->make_run();
        $DB->insert_record('local_catquizlab_result', (object) [
            'runid' => $runid, 'metric' => 'bias', 'value' => 0.5,
            'timecreated' => time(), 'timemodified' => time(),
        ]);

        $this->assertSame(1, purger::delete_results($runid));
        $this->assertTrue($DB->record_exists('local_catquizlab_run', ['id' => $runid]));
        $this->assertSame(2, $DB->count_records('local_catquizlab_attempt', ['runid' => $runid]));
    }

    /**
     * The preview says what would go, before anything goes.
     *
     * @return void
     */
    public function test_the_preview_counts_what_would_be_removed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->make_run(registry::STATUS_READY, 3);
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]);

        $preview = purger::preview_experiment($experimentid);

        // Counting the things that go is something a person can weigh;
        // "this cannot be undone" is not.
        $this->assertTrue($preview['ok']);
        $this->assertSame(1, $preview['counts']['runs']);
        $this->assertSame(3, $preview['counts']['attempts']);
        $this->assertNotSame('', $preview['name']);
    }

    /**
     * A run being played is named before the button, not after — as stopped first, no longer as a blocker (0.7.49).
     *
     * @return void
     */
    public function test_the_preview_names_what_is_stopped_first(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->make_run(registry::STATUS_RUNNING, 1, attempt_scheduler::STATUS_RUNNING);
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]);

        $preview = purger::preview_experiment($experimentid);

        $this->assertTrue($preview['ok']);
        $this->assertSame([], $preview['blockers']);
        $this->assertNotEmpty($preview['stopping']);
        $this->assertStringContainsString((string) $runid, $preview['stopping'][0]);
    }

    /**
     * Deleting a run takes its log with it.
     *
     * @return void
     */
    public function test_deleting_a_run_removes_its_log(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->make_run();
        \local_catquizlab\local\run_log::record($runid, \local_catquizlab\local\run_log::START_REQUESTED);

        purger::delete_run($runid);

        // The log describes a run that no longer exists; keeping it would be a
        // history of something nobody can look at. A reset is the case where it
        // must survive — and does.
        $this->assertSame(0, $DB->count_records('local_catquizlab_runlog', ['runid' => $runid]));
    }

    /**
     * Resetting takes the engine objects with it.
     *
     * @return void
     */
    public function test_reset_leaves_no_engine_objects(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->make_run(registry::STATUS_FAILED, 2);

        // Stand in for what provisioning creates on the engine side.
        $DB->insert_record('local_catquizlab_scalemap', (object) [
            'runid' => $runid, 'level' => \local_catquizlab\local\scale_provisioner::LEVEL_ROOT,
            'catscaleid' => 4242, 'contextid' => 99,
            'categoryindex' => 0, 'subscaleindex' => 0, 'nodekey' => 'n1',
            'timecreated' => time(),
        ]);

        \local_catquizlab\local\run_lifecycle::reset($runid);

        // Clearing the scale map while leaving the scales behind loses the
        // record of which scales belonged to this run — and an engine object
        // nobody owns is not a leftover, it is a scale a later selection can
        // still find.
        $this->assertSame(0, $DB->count_records('local_catquizlab_scalemap', ['runid' => $runid]));
        $this->assertSame(0, $DB->count_records('local_catquizlab_attempt', ['runid' => $runid]));
        $this->assertSame(0, (int) $DB->get_field('local_catquizlab_run', 'testcmid', ['id' => $runid]));
    }

    /**
     * The reset preview names what would go, and what would stay.
     *
     * @return void
     */
    public function test_the_reset_preview_names_both_sides(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->make_run(registry::STATUS_FAILED, 3);
        $preview = \local_catquizlab\local\run_lifecycle::preview_reset($runid);

        $this->assertTrue($preview['ok']);
        $this->assertSame(3, $preview['counts']['attempts']);
        // The log survives on purpose: what went wrong last time is what
        // somebody needs while looking at the next attempt.
        $this->assertContains('log', $preview['keeps']);
        $this->assertContains('seed', $preview['keeps']);
    }

    /**
     * Reset and rerun is one action, not two that can half-happen.
     *
     * @return void
     */
    public function test_reset_and_rerun_restarts_the_run(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->make_run(registry::STATUS_FAILED, 1);

        $result = \local_catquizlab\local\run_lifecycle::reset_and_rerun($runid);

        // A reset that succeeded and a start that was forgotten looked exactly
        // like a run nobody had touched.
        $this->assertArrayHasKey('restarted', $result);
        $this->assertNotSame(
            registry::STATUS_FAILED,
            (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid])
        );
    }

    /**
     * Deleting needs its own authority.
     *
     * @return void
     */
    public function test_purging_is_its_own_capability(): void {
        $this->resetAfterTest();

        $capability = get_capability_info('local/catquizlab:purge');

        // Someone who may start runs and stop workers can do their whole job
        // without ever being able to destroy a measurement.
        $this->assertNotEmpty($capability);
        $this->assertNotSame(0, (int) $capability->riskbitmask & RISK_DATALOSS);

        $context = \context_system::instance();
        $operator = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('local/catquizlab:execute', CAP_ALLOW, $roleid, $context->id);
        role_assign($roleid, $operator->id, $context->id);

        $this->assertTrue(has_capability('local/catquizlab:execute', $context, $operator));
        $this->assertFalse(has_capability('local/catquizlab:purge', $context, $operator));
    }

    /**
     * A worker mid-attempt no longer blocks deleting (0.7.49): the experiment is stopped, then deleted.
     *
     * Refusing used to leave an experiment that could be neither stopped nor deleted: every tick started new
     * workers for its waiting sittings. The stop closes the sitting the worker holds, so no claim is stranded,
     * and the worker hears so at its next heartbeat.
     *
     * @return void
     */
    public function test_a_playing_worker_is_stopped_not_waited_for(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->make_run(registry::STATUS_RUNNING, 0);
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]);

        worker_registry::acquire_slot(1, 'playing');
        $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid' => $runid, 'personid' => 0, 'status' => attempt_scheduler::STATUS_RUNNING,
            'tries' => 1, 'leaseowner' => 'playing', 'leaseexpires' => time() + 3600,
            'nextruntime' => 0, 'timecreated' => time(), 'timemodified' => time(),
        ]);

        $result = purger::delete_experiment($experimentid, true, false);

        $this->assertTrue($result['ok']);
        $this->assertTrue(worker_registry::stop_requested('playing'));
        $this->assertFalse($DB->record_exists('local_catquizlab_experiment', ['id' => $experimentid]));
    }

    /**
     * The typed name confirms as a person reads it (0.7.50): the name typed exactly as shown had been refused when
     * the stored one held a double or protected space.
     *
     * @return void
     */
    public function test_the_typed_name_confirms_as_read(): void {
        $stored = "Experiment 1 (10 scales x 10 subscales x 20 Items @ 200 persons)  (Kopie)";
        $shown = format_string($stored);
        $typed = 'Experiment 1 (10 scales x 10 subscales x 20 Items @ 200 persons) (Kopie)';

        $this->assertTrue(purger::name_confirms($typed, $stored, $shown), 'a doubled space');
        $this->assertTrue(purger::name_confirms($typed, "Experiment 1 (10 scales x 10 subscales x 20 Items @ 200\u{00A0}persons)"
            . " (Kopie)", ''), 'a protected space');
        $this->assertTrue(purger::name_confirms($typed, "Experiment 1 (10 scales x 10 subscales x 20 Items @ 200 per\u{200B}sons)"
            . " (Kopie)", ''), 'a zero-width space');
        $this->assertTrue(purger::name_confirms('  ' . strtoupper($typed) . ' ', $stored, ''), 'case and edges');
        $this->assertTrue(purger::name_confirms('Gruppe A & B', 'x', 'Gruppe A &amp; B'), 'the shown name, as text');
        $this->assertTrue(purger::name_confirms('Gruppe A & B', 'Gruppe A & B', '<span class="multilang">Gruppe A &amp; B</span>'));

        $this->assertFalse(purger::name_confirms($typed . ' x', $stored, $shown), 'another name');
        $this->assertFalse(purger::name_confirms('Experiment 1', $stored, $shown), 'a part of it');
        $this->assertFalse(purger::name_confirms('   ', '', ''), 'nothing');
    }

    /**
     * An experiment is gone only when nothing of it is left (#145, AK1): what is left is found, also by its runs' ids
     * once the runs are gone, and the deletion ends with nothing left.
     *
     * @return void
     */
    public function test_an_experiment_is_gone_only_when_nothing_is_left(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->make_run(registry::STATUS_READY, 3);
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]);
        $left = purger::left_of($experimentid, [$runid]);
        $this->assertSame(1, $left['local_catquizlab_run']);
        $this->assertSame(3, $left['local_catquizlab_attempt']);

        // A row of a run that no longer exists is still found by the run's id.
        $DB->delete_records('local_catquizlab_run', ['id' => $runid]);
        $left = ['local_catquizlab_attempt' => 3, 'local_catquizlab_revision' => 1];
        $this->assertSame($left, purger::left_of($experimentid, [$runid]));
        $DB->delete_records('local_catquizlab_attempt', ['runid' => $runid]);
        $DB->delete_records('local_catquizlab_revision', ['runid' => $runid]);
        $this->assertSame([], purger::left_of($experimentid, [$runid]));

        // The whole path: deleted, and nothing left of it.
        $runid = $this->make_run(registry::STATUS_READY, 2);
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]);
        $result = purger::delete_experiment($experimentid, false, true);
        $this->assertTrue($result['ok']);
        $this->assertFalse($DB->record_exists('local_catquizlab_experiment', ['id' => $experimentid]));
        $this->assertSame([], purger::left_of($experimentid, [$runid]));
    }
}
