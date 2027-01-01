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

use local_catquizlab\local\run_log;
use local_catquizlab\local\worker_launcher;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_registry::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\system_health::class)]
/**
 * Registrations of before 2026122100 without a pid, after the upgrade (#184 DoD04).
 *
 * Until 2026122100 the launcher recorded no pid: a worker it started has a generation and no pid. Those rows are the
 * legacy state an upgrade finds — possibly while their processes play. The state is made here as the launcher of
 * before made it: plan_launch() registers, no record_process(). Checked: a live one plays on untouched (no pid given
 * to it, no stop, its slot its own) and may be drained by an operator; a lost one keeps its slot refused — no pid is
 * taken from a process that carries its worker id — until its end is proven, by the host's boot after its last sign
 * of life or by an operator's audited confirmation naming its generation; a newer process under the same id is never
 * confirmed by the old fingerprint; a pid of before a boot (which may now name an unrelated process) is ended by the
 * boot, one after it stays alive. RED with the classes of 2026122100: legacy_rows(), confirm_legacy_end(),
 * drain_legacy() and the boot proof did not exist, and a lost row without a pid kept its slot refused for good.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\worker_registry
 * @covers     \local_catquizlab\local\system_health
 */
final class worker_legacy_test extends \advanced_testcase {
    /** @var int[] Processes this test started, killed at the end whatever happened. */
    protected array $started = [];

    protected function tearDown(): void {
        foreach ($this->started as $pid) {
            @posix_kill($pid, 9);
        }
        $this->started = [];
        worker_registry::simulate('boottime', null);
        parent::tearDown();
    }

    /**
     * A registration as the launcher of before 2026122100 left it: planned, its generation written, no pid.
     *
     * @param string $prefix The worker id prefix.
     * @return array{workerid: string, generation: string, fingerprint: string}
     */
    protected function legacy_registration(string $prefix = 'cqllegacy'): array {
        global $DB;

        set_config('worker_start_stagger', 0, 'local_catquizlab');
        $plan = worker_launcher::plan_launch(1, 1, $prefix);
        $this->assertNotNull($plan);
        $this->assertCount(1, $plan['planned']);
        ['workerid' => $workerid, 'generation' => $generation] = $plan['planned'][0];
        $this->assertNull($DB->get_field('local_catquizlab_worker', 'pid', ['workerid' => $workerid]));
        $DB->set_field('local_catquizlab_worker', 'status', worker_registry::STATUS_RUNNING, ['workerid' => $workerid]);

        return ['workerid' => $workerid, 'generation' => $generation,
            'fingerprint' => worker_registry::fingerprint($generation)];
    }

    /**
     * A registration's row, as the test reads it.
     *
     * @param string $workerid The worker.
     * @return \stdClass
     */
    protected function row(string $workerid): \stdClass {
        global $DB;

        return $DB->get_record('local_catquizlab_worker', ['workerid' => $workerid], '*', MUST_EXIST);
    }

    /**
     * A live legacy registration: listed as draining, left as it is by the reaper, its slot its own, not confirmable;
     * drained only on an operator's word naming its generation, and given again after its own stop report.
     *
     * @return void
     */
    public function test_a_live_legacy_registration_plays_on_untouched(): void {
        $this->resetAfterTest();
        ['workerid' => $workerid, 'generation' => $generation, 'fingerprint' => $fp] = $this->legacy_registration();
        $before = $this->row($workerid);

        $rows = worker_registry::legacy_rows();
        $this->assertCount(1, $rows);
        $this->assertSame(
            ['workerid' => $workerid, 'generation' => $fp, 'state' => 'draining'],
            array_intersect_key($rows[0], array_flip(['workerid', 'state', 'generation']))
        );
        $this->assertSame(1, worker_registry::summary()['legacydraining']);

        worker_registry::reap();
        $after = $this->row($workerid);
        foreach (['status', 'pid', 'generation', 'workerstate', 'stoprequested', 'heartbeat', 'timestarted'] as $field) {
            $this->assertSame($before->$field, $after->$field, "the reaper leaves a live legacy process' $field");
        }
        $this->assertSame([], worker_launcher::plan_launch(1, 1, 'cqllegacy')['planned'], 'its slot is its own');
        $this->assertSame('heartbeat-fresh', worker_registry::confirm_legacy_end($workerid, $fp, 2, 'gone?'));
        $this->assertSame((int) $before->stoprequested, (int) $this->row($workerid)->stoprequested);

        // The drain: only on its own fingerprint, once.
        $this->assertSame('generation-changed', worker_registry::drain_legacy($workerid, 'not-its-fingerprint'));
        $this->assertSame('', worker_registry::drain_legacy($workerid, $fp));
        $this->assertGreaterThan(0, (int) $this->row($workerid)->stoprequested);
        $this->assertSame('already-asked', worker_registry::drain_legacy($workerid, $fp));
        $this->assertNull($this->row($workerid)->pid, 'no pid given to it');

        // Its own stop report ends it: listed no more, its slot given again.
        worker_registry::record_stop($workerid, 'stop-requested', $generation);
        $this->assertSame([], worker_registry::legacy_rows());
        $again = worker_launcher::plan_launch(1, 1, 'cqllegacy');
        $this->assertCount(1, $again['planned']);
        $this->assertNotSame($generation, $again['planned'][0]['generation']);
    }

    /**
     * A lost legacy registration: its slot refused, no pid taken from a process carrying its worker id, confirmable
     * only with a note and its own fingerprint, audited; then its slot is given again, and the new process gets its
     * pid as every new process does — and the old fingerprint confirms nothing of it.
     *
     * @return void
     */
    public function test_a_lost_legacy_registration_waits_for_a_proven_end(): void {
        global $DB;
        $this->resetAfterTest();
        ['workerid' => $workerid, 'fingerprint' => $fp] = $this->legacy_registration();
        // A process on this host that carries the worker id: what a name match would take for it.
        if (function_exists('posix_kill') && is_readable('/proc/self/stat')) {
            $pid = worker_launcher::spawn(
                'env CATQUIZLAB_WORKER_ID=' . escapeshellarg($workerid) . ' sleep 60',
                make_request_directory() . '/standin.log'
            );
            $this->started[] = $pid;
        }
        $DB->set_field(
            'local_catquizlab_worker',
            'heartbeat',
            time() - worker_registry::HEARTBEAT_TIMEOUT - 5,
            ['workerid' => $workerid]
        );
        $this->assertSame('not-lost', worker_registry::confirm_legacy_end($workerid, $fp, 2, 'gone'));

        worker_registry::reap();
        $row = $this->row($workerid);
        $this->assertSame(worker_registry::STATE_LOST, (string) $row->workerstate);
        $this->assertNull($row->pid, 'no pid taken from the process list');
        $this->assertSame([], worker_launcher::plan_launch(1, 1, 'cqllegacy')['planned'], 'its slot stays refused');
        $this->assertSame('lost', worker_registry::legacy_rows()[0]['state']);
        $this->assertSame(1, worker_registry::summary()['legacylost']);
        $health = array_column(\local_catquizlab\local\system_health::health()['checks'], null, 'id');
        $this->assertSame(
            \local_catquizlab\local\system_health::WARN,
            $health['workerlegacy']['status'] ?? null,
            'the system status says it'
        );
        $this->assertSame('not-live', worker_registry::drain_legacy($workerid, $fp));

        $this->assertSame('note-missing', worker_registry::confirm_legacy_end($workerid, $fp, 2, '  '));
        $this->assertSame('generation-changed', worker_registry::confirm_legacy_end($workerid, 'other', 2, 'gone'));
        $this->assertSame(worker_registry::STATE_LOST, (string) $this->row($workerid)->workerstate);
        $this->assertSame('', worker_registry::confirm_legacy_end($workerid, $fp, 2, 'host checked: no node process'));
        $row = $this->row($workerid);
        $this->assertSame(worker_registry::STATE_OPERATOR_CONFIRMED, (string) $row->workerstate);
        $this->assertTrue(worker_registry::ended($row));
        $this->assertSame([], worker_registry::legacy_rows());
        $this->assertSame('already-ended', worker_registry::confirm_legacy_end($workerid, $fp, 2, 'again'));
        $audit = $DB->get_records('local_catquizlab_runlog', ['event' => run_log::WORKER_REAPED], 'id DESC', 'id, detail');
        $detail = json_decode((string) reset($audit)->detail, true);
        $this->assertSame(['workerid' => $workerid, 'generation' => $fp, 'why' => 'operator-confirmed', 'user' => 2,
            'note' => 'host checked: no node process'], array_intersect_key(
                $detail,
                array_flip(['workerid', 'generation', 'why', 'user', 'note'])
            ));
        // Re-audit 2026122200: the entry is of the row the fence confirmed — its slot and its process —, written under
        // the fence (one entry), not of a row read again after it.
        $this->assertSame([(int) $row->slot, (int) $row->timestarted], [(int) $detail['slot'], (int) $detail['process']]);
        $confirmed = array_filter($audit, static fn(\stdClass $r): bool =>
            (json_decode((string) $r->detail, true)['why'] ?? '') === 'operator-confirmed');
        $this->assertCount(1, $confirmed, 'one confirmation, one entry');

        // Given again, to a new generation, whose process gets its pid as every new process does.
        $again = worker_launcher::plan_launch(1, 1, 'cqllegacy');
        $this->assertCount(1, $again['planned']);
        $this->assertSame($workerid, $again['planned'][0]['workerid']);
        $this->assertTrue(worker_registry::record_process($workerid, $again['planned'][0]['generation'], 4242));
        $this->assertSame('pid-recorded', worker_registry::confirm_legacy_end($workerid, $fp, 2, 'old one'));
        $DB->set_field('local_catquizlab_worker', 'pid', null, ['workerid' => $workerid]);
        $this->assertSame('generation-changed', worker_registry::confirm_legacy_end($workerid, $fp, 2, 'old one'));
    }

    /**
     * The cases of the boot proof: what it ends, and what it leaves.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function boot_cases(): array {
        return [
            'no pid, last sign of life before the boot' => ['before', true],
            'no pid, on another host' => ['otherhost', false],
            'no pid, last sign of life within the margin of the boot' => ['margin', false],
            'no pid, no boot time readable' => ['noboot', false],
            'a pid alive now, its process of before the boot (reused)' => ['pidbefore', true],
            'a pid alive now, its process of after the boot' => ['pidafter', false],
        ];
    }

    /**
     * The host's boot after a lost process's last sign of life proves its end — with or without a pid; nothing else
     * does here.
     *
     * @dataProvider boot_cases
     * @param string $case The case.
     * @param bool $ended Whether its end is proven.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('boot_cases')]
    public function test_the_hosts_boot_proves_the_end(string $case, bool $ended): void {
        global $DB;
        $this->resetAfterTest();
        ['workerid' => $workerid] = $this->legacy_registration();
        $now = time();
        $boot = $now - 600;
        $last = in_array($case, ['margin'], true) ? $boot - 60 : ($case === 'pidafter' ? $boot + 60 : $boot - 3600);
        $fields = ['heartbeat' => $last, 'timestarted' => $last];
        if ($case === 'otherhost') {
            $fields['hostname'] = 'another-host.invalid';
        }
        if (in_array($case, ['pidbefore', 'pidafter'], true)) {
            // A pid that answers: this test's own process.
            $fields['pid'] = getmypid();
        }
        foreach ($fields as $field => $value) {
            $DB->set_field('local_catquizlab_worker', $field, $value, ['workerid' => $workerid]);
        }
        worker_registry::simulate('boottime', static fn(): int => $case === 'noboot' ? 0 : $boot);

        // The first pass marks it lost (heartbeat), the next one looks for the proof of its end — as two ticks do.
        worker_registry::reap();
        $this->assertSame(worker_registry::STATE_LOST, (string) $this->row($workerid)->workerstate);
        worker_registry::reap();
        $row = $this->row($workerid);
        $this->assertSame((int) worker_registry::STATUS_CRASHED, (int) $row->status);
        $this->assertSame(
            $ended ? worker_registry::STATE_HOST_REBOOTED : worker_registry::STATE_LOST,
            (string) $row->workerstate,
            $case
        );
        $this->assertSame($ended, worker_registry::ended($row));
        $this->assertSame(
            array_key_exists('pid', $fields) ? getmypid() : null,
            $row->pid === null ? null : (int) $row->pid,
            'no pid written, none taken away'
        );
        if ($ended) {
            $audit = $DB->get_records('local_catquizlab_runlog', ['event' => run_log::WORKER_REAPED], 'id DESC', 'id, detail');
            $detail = json_decode((string) reset($audit)->detail, true);
            $this->assertSame(
                ['workerid' => $workerid, 'why' => 'host-rebooted', 'boot' => $boot],
                array_intersect_key($detail, array_flip(['workerid', 'why', 'boot']))
            );
        }
    }
}
