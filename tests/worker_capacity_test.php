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

use local_catquizlab\external\job_claim;
use local_catquizlab\external\worker_heartbeat;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\run_log;
use local_catquizlab\local\worker_capacity;
use local_catquizlab\local\worker_launcher;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_capacity::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_launcher::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_registry::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\job_claim::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\worker_heartbeat::class)]
/**
 * Worker limit enforced by draining, safety cap, load guard, process uptime (#124).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\worker_capacity
 * @covers     \local_catquizlab\local\worker_launcher
 * @covers     \local_catquizlab\local\worker_registry
 * @covers     \local_catquizlab\external\job_claim
 * @covers     \local_catquizlab\external\worker_heartbeat
 */
final class worker_capacity_test extends \advanced_testcase {
    /**
     * Live workers in slots 1..$n, each playing nothing.
     *
     * @param int $n How many.
     * @return void
     */
    protected function live_workers(int $n): void {
        for ($slot = 1; $slot <= $n; $slot++) {
            worker_registry::acquire_slot($slot, 'w-' . $slot);
            worker_registry::heartbeat('w-' . $slot);
        }
    }

    /**
     * Installation-level log events, in order.
     *
     * @return string[]
     */
    protected function installation_events(): array {
        global $DB;

        // The capacity's own events: the workers' lifecycle (worker_registered, worker_reaped; R2 #184 AK06) is in the
        // same log and has its own test (worker_lifecycle_test).
        // In the order they were written: by their time in milliseconds, then by id (0.7.97 release CI, PHPUnit
        // 4.5/pgsql on 05.12.2026, read "released" before "throttled"). get_fieldset_select() takes no sort: the order
        // given to it until 0.8.0 was silently dropped, and CI 48176487119 (5.3/PHP 8.4/pgsql) read them reversed
        // again (2026120900). Sorted in SQL.
        return array_values($DB->get_fieldset_sql(
            "SELECT event
               FROM {local_catquizlab_runlog}
              WHERE runid = 0 AND event NOT IN ('worker_registered', 'worker_reaped')
           ORDER BY timecreatedms ASC, id ASC"
        ));
    }

    /**
     * 60 → 50: the ten above drain, get no new claim, are told to stop; nothing new starts until they are gone.
     *
     * @return void
     */
    public function test_lowering_the_limit_drains_without_aborting(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        set_config('worker_concurrency', 60, 'local_catquizlab');
        $this->live_workers(60);
        $this->assertSame(0, worker_capacity::note_change(), 'nothing above 60');

        set_config('worker_concurrency', 50, 'local_catquizlab');
        $this->assertSame(10, worker_capacity::note_change());
        $this->assertSame([run_log::CAPACITY_CHANGED, run_log::WORKERS_DRAINING], $this->installation_events());
        $this->assertSame(0, worker_capacity::note_change(), 'idempotent: asked once');
        $this->assertCount(2, $this->installation_events());

        // The ten above: no new claim, a stop at their next heartbeat — after their sitting.
        $this->assertFalse(worker_capacity::may_claim('w-55'));
        $this->assertTrue(worker_capacity::may_claim('w-10'));
        $this->assertTrue(worker_heartbeat::execute(
            'w-55',
            0,
            'working',
            '',
            0,
            \local_catquizlab\local\worker_registry::generation_of('w-55')
        )['stop']);
        $this->assertFalse(worker_heartbeat::execute(
            'w-10',
            0,
            'working',
            '',
            0,
            \local_catquizlab\local\worker_registry::generation_of('w-10')
        )['stop']);
        $claim = job_claim::execute(
            'w-55',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-55')
        );
        $this->assertFalse($claim['hasjob']);
        $this->assertSame(get_string('job:draining', 'local_catquizlab'), $claim['message']);

        // The snapshot says so: 50 in force, 60 live, 10 draining, no free slot.
        $snapshot = worker_capacity::snapshot();
        $this->assertSame([50, 60, 10, 10, 0], [$snapshot['limit'], $snapshot['live'], $snapshot['draining'],
            $snapshot['above'], $snapshot['free']]);
        $this->assertStringContainsString('10 draining', $snapshot['text']['line']);
        // What a slot costs the web server, said beside the figures (#124).
        $this->assertStringContainsString('MaxRequestWorkers', $snapshot['text']['slots']);
        $this->assertStringContainsString('never raises', $snapshot['text']['slots']);

        // While they drain, nothing starts: 60 live against 50.
        $this->assertSame([], worker_launcher::slots_to_start(50, 50));
        // The ten finish and stop: still 50 live, still nothing.
        for ($slot = 51; $slot <= 60; $slot++) {
            worker_registry::record_stop('w-' . $slot, 'stop-requested');
        }
        $this->assertSame([], worker_launcher::slots_to_start(50, 50));
        $this->assertSame(50, count(worker_registry::live()), 'at most 50 after draining');
        // Five below the limit stop: five slots to fill, the lowest.
        for ($slot = 1; $slot <= 5; $slot++) {
            worker_registry::record_stop('w-' . $slot, 'queue-empty');
        }
        $this->assertSame([1, 2, 3, 4, 5], worker_launcher::slots_to_start(50, 50));

        // A restarted identity is a new process: not draining any more, uptime from now.
        $DB->set_field('local_catquizlab_worker', 'timecreated', time() - 86400, ['workerid' => 'w-3']);
        worker_registry::acquire_slot(3, 'w-3');
        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => 'w-3']);
        $this->assertGreaterThanOrEqual(time() - 1, (int) $row->timestarted);
        $this->assertSame(0, (int) $row->stoprequested);
    }

    /**
     * The safety cap wins over a larger configured value, and drains like a lowered limit.
     *
     * @return void
     */
    public function test_the_safety_cap(): void {
        $this->resetAfterTest();

        set_config('worker_concurrency', 50, 'local_catquizlab');
        $this->live_workers(30);
        worker_capacity::note_change();
        set_config('worker_safety_cap', 20, 'local_catquizlab');

        $effective = worker_capacity::effective();
        $this->assertSame([20, 'cap'], [$effective['limit'], $effective['by']]);
        $this->assertSame(10, worker_capacity::note_change());
        $snapshot = worker_capacity::snapshot();
        $this->assertStringContainsString('safety cap of 20', $snapshot['text']['why']);
        // The configured value stays as it was saved.
        $this->assertSame('50', get_config('local_catquizlab', 'worker_concurrency'));
        $this->assertSame(20, worker_launcher::config_from_settings()['concurrency']);
    }

    /**
     * The guard's thresholds are settings, read on the next evaluation, held to a range; 0 failures switches it off.
     *
     * @return void
     */
    public function test_the_load_guard_thresholds_are_settings(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('worker_concurrency', 40, 'local_catquizlab');
        $now = time();
        $row = static function (string $outcome, string $code, int $at) use ($DB): void {
            $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => 1, 'runid' => 1, 'tryno' => 1,
                'outcome' => $outcome, 'reasoncode' => $code, 'timecreated' => $at]);
        };
        // Three 5xx among ten executions: below the defaults (5 failures, 20 %).
        for ($i = 0; $i < 7; $i++) {
            $row(attempt_history::COLLECTED, '', $now - 10);
        }
        for ($i = 0; $i < 3; $i++) {
            $row(attempt_history::FAILED, 'submit_http_5xx', $now - 10);
        }
        $defaults = worker_capacity::guard_thresholds();
        $this->assertSame([300, 5, 0.2, 600, true], [$defaults['window'], $defaults['minfailures'], $defaults['share'],
            $defaults['cooldown'], $defaults['enabled']]);
        $this->assertFalse(worker_capacity::load_guard($now)['throttled']);

        // Stricter: three failures and 22 % are enough (3 of 13 = 23 %) — without a restart, at the next evaluation.
        set_config('loadguard_minfailures', 3, 'local_catquizlab');
        set_config('loadguard_share', 22, 'local_catquizlab');
        set_config('loadguard_cooldown', 120, 'local_catquizlab');
        $guard = worker_capacity::load_guard($now + 31);
        $this->assertTrue($guard['throttled']);
        $this->assertSame(20, $guard['limit']);
        $this->assertSame($now + 31 + 120, $guard['until'], 'held for the configured time');

        // Switched off: no throttle on the same failures.
        set_config('loadguard_minfailures', 0, 'local_catquizlab');
        set_config('loadguard', '', 'local_catquizlab');
        $this->assertFalse(worker_capacity::guard_thresholds()['enabled']);
        $this->assertFalse(worker_capacity::load_guard($now + 62)['throttled']);

        // Out of range: held to it.
        set_config('loadguard_window', 5, 'local_catquizlab');
        set_config('loadguard_share', 900, 'local_catquizlab');
        set_config('loadguard_cooldown', 999999, 'local_catquizlab');
        $held = worker_capacity::guard_thresholds();
        $this->assertSame([60, 1.0, 7200], [$held['window'], $held['share'], $held['cooldown']]);
    }

    /**
     * Rising capacity failures halve the limit for a cooldown, logged once; the release is logged too.
     *
     * @return void
     */
    public function test_the_load_guard(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('worker_concurrency', 40, 'local_catquizlab');
        $now = time();
        $row = static function (string $outcome, string $code, int $at) use ($DB): void {
            $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => 1, 'runid' => 1, 'tryno' => 1,
                'outcome' => $outcome, 'reasoncode' => $code, 'timecreated' => $at]);
        };
        // Below the threshold: four 5xx among twenty executions.
        for ($i = 0; $i < 16; $i++) {
            $row(attempt_history::COLLECTED, '', $now - 10);
        }
        for ($i = 0; $i < 4; $i++) {
            $row(attempt_history::FAILED, 'submit_http_5xx', $now - 10);
        }
        $this->assertFalse(worker_capacity::load_guard($now)['throttled']);

        // Three more, two of them recovered by reconciliation: 7 of 23 — throttled.
        $row(attempt_history::FAILED, 'submit_connect_timeout', $now - 5);
        $row(attempt_history::RECOVERED, 'submit_http_5xx', $now - 5);
        $row(attempt_history::RECOVERED, 'submit_connect_failed', $now - 5);
        // Within the 30 s cache: the old verdict.
        $this->assertFalse(worker_capacity::load_guard($now + 10)['throttled']);
        $guard = worker_capacity::load_guard($now + 31);
        $this->assertTrue($guard['throttled']);
        $this->assertSame(20, $guard['limit']);
        $this->assertSame(7, $guard['failures']);
        $effective = worker_capacity::effective($now + 31);
        $this->assertSame([20, 'loadguard'], [$effective['limit'], $effective['by']]);
        $this->assertSame([run_log::LOAD_THROTTLED], $this->installation_events());

        // Deterministic causes do not count: it is the server's load that is guarded.
        $this->assertNotContains('submit_http_404', array_keys($guard['causes']));

        // The window empties, the cooldown runs out: released, said once.
        $later = $now + 31 + worker_capacity::GUARD_COOLDOWN + 1;
        $this->assertFalse(worker_capacity::load_guard($later)['throttled']);
        $this->assertSame(40, worker_capacity::effective($later)['limit']);
        $this->assertSame([run_log::LOAD_THROTTLED, run_log::LOAD_RELEASED], $this->installation_events());
        worker_capacity::load_guard($later + 60);
        $this->assertCount(2, $this->installation_events());
    }

    /**
     * The installation's events are readable in the logs, as warnings where they hold something back.
     *
     * @return void
     */
    public function test_the_events_are_in_the_log(): void {
        $this->resetAfterTest();

        set_config('worker_concurrency', 4, 'local_catquizlab');
        $this->live_workers(4);
        worker_capacity::note_change();
        set_config('worker_concurrency', 2, 'local_catquizlab');
        worker_capacity::note_change();

        $lines = \local_catquizlab\local\log_view::lines(['since' => 0, 'channel' => 'lifecycle'], 10);
        $texts = array_column($lines, 'text');
        $this->assertNotEmpty(preg_grep('/^installation capacity_changed .*"from":4,"to":2/', $texts));
        $draining = array_values(array_filter($lines, static fn(array $l): bool => str_contains($l['text'], 'workers_draining')));
        $this->assertSame(\local_catquizlab\local\log_view::WARNING, $draining[0]['severity']);
    }

    /**
     * Draining loses no sitting and plays none twice; after a throttle the relaunch is staggered (#124, #120).
     *
     * Three workers each hold a sitting; the limit goes to 2. The worker above it keeps its lease and its sitting to
     * the end — renewing works, the reaper leaves it, nobody else is handed it — and claims nothing new. While the
     * load guard holds the limit down, no slot opens; once released, the workers that start again are planned one
     * after another, after the one still waiting.
     *
     * @return void
     */
    public function test_draining_is_lease_safe_and_the_relaunch_is_staggered(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $DB->set_field('local_catquizlab_run', 'status', \local_catquizlab\local\registry::STATUS_READY, ['id' => $run->id]);
        set_config('worker_concurrency', 3, 'local_catquizlab');
        $this->live_workers(3);
        $held = [];
        for ($slot = 1; $slot <= 3; $slot++) {
            $person = $generator->create_person(['runid' => $run->id]);
            $held[$slot] = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
                'personid' => $person->id, 'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'executionid' => 1,
                'leaseowner' => 'w-' . $slot, 'leaseexpires' => time() + 120,
                'timecreated' => time(), 'timemodified' => time()]);
        }
        // One more sitting waits in the queue.
        $waiting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
            'personid' => $generator->create_person(['runid' => $run->id])->id, 'status' => attempt_scheduler::STATUS_QUEUED,
            'tries' => 0, 'timecreated' => time(), 'timemodified' => time()]);

        set_config('worker_concurrency', 2, 'local_catquizlab');
        $this->assertSame(1, worker_capacity::note_change());

        // The draining worker keeps its sitting: the lease renews, the reaper leaves it alone.
        $this->assertTrue(attempt_scheduler::renew_lease('w-3', $held[3], 1));
        $this->assertSame(0, attempt_scheduler::reclaim_stale(null, 600));
        $this->assertSame('w-3', (string) $DB->get_field('local_catquizlab_attempt', 'leaseowner', ['id' => $held[3]]));
        // It takes nothing new; the queued sitting goes to a worker below the limit, and only once.
        $this->assertFalse(job_claim::execute(
            'w-3',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-3')
        )['hasjob']);
        $claim = job_claim::execute(
            'w-1',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-1')
        );
        $this->assertTrue($claim['hasjob']);
        $this->assertSame($waiting, (int) $claim['attemptid']);
        $this->assertFalse(job_claim::execute(
            'w-2',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-2')
        )['hasjob'], 'nothing is handed out twice');
        // Every sitting has exactly one owner.
        $owners = $DB->get_records_menu('local_catquizlab_attempt', ['runid' => $run->id], 'id', 'id, leaseowner');
        $this->assertSame(
            [$held[1] => 'w-1', $held[2] => 'w-2', $held[3] => 'w-3', $waiting => 'w-1'],
            array_map('strval', $owners)
        );

        // It finishes and stops: its sitting stays its own result, no lease released into the queue.
        worker_registry::record_stop('w-3', 'stop-requested');
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $held[3]]
        ), 'a clean stop does not requeue a sitting it reported');
        $this->assertCount(2, worker_registry::live());

        // The load guard halves the limit: 2 → 1. Two live: no slot opens.
        set_config('loadguard', json_encode(['checked' => time(), 'until' => time() + 300, 'failures' => 9,
            'executions' => 10, 'share' => 0.5, 'causes' => []]), 'local_catquizlab');
        $limit = worker_capacity::effective()['limit'];
        $this->assertSame(1, $limit);
        $this->assertSame([], worker_launcher::slots_to_start($limit, $limit));

        // Released, and both stopped: the relaunch is planned after the one still waiting, the interval apart.
        set_config('loadguard', json_encode(['checked' => time(), 'until' => 0]), 'local_catquizlab');
        worker_registry::record_stop('w-1', 'queue-empty');
        worker_registry::record_stop('w-2', 'queue-empty');
        $this->assertSame([1, 2], worker_launcher::slots_to_start(2, 2));
        worker_registry::acquire_slot(5, 'w-waiting');
        worker_registry::plan_start('w-waiting', time() + 100);
        $stagger = worker_launcher::start_stagger();
        $starts = worker_launcher::plan_starts(2, $stagger, time(), worker_registry::last_planned_start());
        $this->assertSame([time() + 100 + $stagger, time() + 100 + 2 * $stagger], $starts);
    }

    /**
     * The planned start is the server's (order of 01.12.2026 §2.2, #184): a worker asking before it gets no sitting,
     * is told how long (admission, nextdue at most about a minute), and no try is spent; at its start it gets the
     * sitting. Until 0.7.92 the claim did not look at the start at all: a worker whose own delay was capped at an hour
     * claimed hours before its planned start.
     *
     * @return void
     */
    public function test_no_claim_before_the_planned_start(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $DB->set_field('local_catquizlab_run', 'status', \local_catquizlab\local\registry::STATUS_READY, ['id' => $run->id]);
        set_config('worker_concurrency', 2, 'local_catquizlab');
        $this->live_workers(2);
        $waiting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
            'personid' => $generator->create_person(['runid' => $run->id])->id, 'status' => attempt_scheduler::STATUS_QUEUED,
            'tries' => 0, 'timecreated' => time(), 'timemodified' => time()]);
        worker_registry::plan_start('w-1', time() + 9490);

        $early = job_claim::execute(
            'w-1',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-1')
        );
        $this->assertFalse($early['hasjob']);
        $this->assertGreaterThan(9400, $early['admission']);
        $this->assertLessThanOrEqual(65, $early['nextdue']);
        $this->assertGreaterThan(0, $early['nextdue']);
        $this->assertSame(attempt_scheduler::STATUS_QUEUED, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $waiting]
        ));
        $this->assertSame(0, (int) $DB->get_field('local_catquizlab_attempt', 'tries', ['id' => $waiting]));

        // Its start reached: it gets the sitting.
        worker_registry::plan_start('w-1', time() - 1);
        $claim = job_claim::execute(
            'w-1',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of('w-1')
        );
        $this->assertTrue($claim['hasjob']);
        $this->assertSame($waiting, (int) $claim['attemptid']);
        $this->assertSame(0, (int) ($claim['admission'] ?? 0));
    }
}
