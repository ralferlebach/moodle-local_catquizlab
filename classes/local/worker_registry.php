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

namespace local_catquizlab\local;

/**
 * The worker instances of this installation, and what they are doing.
 *
 * Without this table a worker exists only as an operating-system process.
 * Nothing can then say how many are running, whether a slot is already taken,
 * or when one last reported in — which is how a site configured for one job at
 * a time ended up with two claimed attempts and no way to see it.
 *
 * Two ideas carry the whole class:
 *
 * A **slot** is a concurrency place. `worker_concurrency = 1` means one live
 * worker installation-wide, not one job per process, and the slot is what makes
 * that checkable. Claiming a slot is an insert against a unique index, so two
 * simultaneous attempts to fill the same slot cannot both win — the database
 * decides, not a read-then-write in PHP that two processes can interleave.
 *
 * A **heartbeat** is the difference between slow and gone. A worker that is
 * merely busy keeps reporting; one whose process died stops. Recovery keys on
 * that rather than on how long an attempt has been running, because a long
 * attempt and a lost one look identical from the outside otherwise.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class worker_registry {
    /**
     * @var array<string, callable> Faults a test injects (order of 01.12.2026 §2.2): 'afterread' runs in reap() after
     *     a dead worker's row was read and before it is marked (a process that registers again in between);
     *     'deadafterread' the same in reap_dead_processes() (#184, re-audit 08.12.2026); 'registerwait' returns the
     *     seconds a registration waits for the claim lock instead of REGISTER_LOCK_WAIT (0.8.0); 'beforeregisterlock'
     *     runs in register() after its first look and before the claim lock, 'afterregister' after the lock is let go
     *     and before the executions held before are released (2026120900, #184 AK04).
     */
    protected static array $faults = [];

    /**
     * Inject a fault, for a test. Refused outside PHPUnit and Behat.
     *
     * @param string $fault 'afterread', 'deadafterread', 'registerwait', 'beforeregisterlock', 'afterregister' or 'boottime'.
     * @param callable|null $fn What happens there; null takes the fault away.
     * @return void
     */
    public static function simulate(string $fault, ?callable $fn): void {
        if (!(defined('PHPUNIT_TEST') && PHPUNIT_TEST) && !(defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING)) {
            throw new \coding_exception('simulate() is for tests only.');
        }
        if ($fn === null) {
            unset(self::$faults[$fault]);
        } else {
            self::$faults[$fault] = $fn;
        }
    }

    /**
     * @var int Seconds a registration waits for the claim lock (0.8.0, #184 AK01/AK02; every registration from 2026120900):
     *     as long as a claim may wait for it (job_claim::LOCK_TIMEOUT).
     */
    public const REGISTER_LOCK_WAIT = 10;

    /** @var int The worker has registered but not yet reported working. */
    public const STATUS_STARTING = 0;

    /** @var int The worker is alive and reporting. */
    public const STATUS_RUNNING = 10;

    /** @var int The worker finished its jobs and released its slot. */
    public const STATUS_STOPPED = 20;

    /** @var int The worker stopped reporting without releasing its slot. */
    public const STATUS_CRASHED = 30;

    /**
     * @var string The state of a row the heartbeat reaper marked crashed (re-audit 16.12.2026, #194 AK01): its process
     *     stopped reporting, nobody saw it end — it may still be running and still commit. Not an end (ended()) until
     *     its own stop report or a process check on its host (reap_dead_processes()) says so.
     */
    public const STATE_LOST = 'lost:heartbeat';

    /** @var string The end of a lost process proven by its host's boot after its last sign of life (#184 DoD04). */
    public const STATE_HOST_REBOOTED = 'stopped:host-rebooted';

    /** @var string The end of a lost process without a pid, confirmed by an operator on the command line (#184 DoD04). */
    public const STATE_OPERATOR_CONFIRMED = 'stopped:operator-confirmed';

    /** @var int Seconds a last sign of life has to lie before the boot to count as before it (clock steps at boot). */
    public const BOOT_MARGIN = 120;

    /**
     * Whether this worker has reported since it was started.
     *
     * The slot is taken the moment a launch is attempted, so its existence
     * proves nothing. A heartbeat is the worker itself saying it is up, which
     * is the only evidence that distinguishes a running process from a shell
     * command that returned.
     *
     * @param string $workerid The worker.
     * @param string|null $generation The generation the launcher's plan gave the process; null for any.
     * @return bool
     */
    public static function has_reported(string $workerid, ?string $generation = null): bool {
        global $DB;

        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => $workerid], 'id, status, generation');

        // Not the heartbeat: acquiring the slot writes one, so its presence
        // only proves that a launch was attempted. The status leaving STARTING
        // is the worker itself saying it is up, which is the thing a shell
        // command returning cannot fake.
        // And only the process the launcher started (re-audit 16.12.2026, #184 AK04): with the generation of its plan,
        // a report under the same worker id by another process — one adopted into the slot, one of an earlier plan —
        // is not this process's handshake.
        return $row && (int) $row->status !== self::STATUS_STARTING
            && ($generation === null || (string) ($row->generation ?? '') === $generation);
    }

    /**
     * How long a worker may go quiet before it counts as gone.
     *
     * Generous on purpose: a worker playing one long attempt must not be
     * declared dead, and the cost of waiting is a slot that stays busy for a
     * few minutes. Declaring a live worker crashed is the more expensive
     * mistake — its attempt would be handed to a second worker and played
     * twice.
     *
     * @var int
     */
    public const HEARTBEAT_TIMEOUT = 300;

    /**
     * Take a concurrency slot, or come back empty-handed.
     *
     * @param int $slot The slot to occupy.
     * @param string $workerid The instance identity.
     * @param int|null $pid The operating-system process, when known.
     * @return int|null The registry row id, or null when the slot is taken.
     */
    public static function acquire_slot(int $slot, string $workerid, ?int $pid = null): ?int {
        $registered = self::register($slot, $workerid, $pid, false);

        return $registered === null ? null : $registered['id'];
    }

    /**
     * Register a process in a slot (2026120900, #184 AK01/AK02/AK04, re-audit 0.8.0): everything it decides on is read and
     * written under the claim lock, in one critical section — whether the identity is still what was read, whether the
     * slot is free, for an adoption whether a live process holds the identity, the exact executions the process before
     * it holds, and the new generation with, for an adoption, its admission. Nothing is decided from a read before the
     * lock. The executions held before are released after the lock is let go (no sitting lock under the claim lock,
     * docs/dev/sperren-reihenfolge.md), each under its sitting lock and only while that same execution still holds it:
     * a claim of the new process — even in the same second — is never among them. Until 0.8.0 the release asked for
     * every execution of the worker id that started no later than the registration's second.
     *
     * @param int $slot The slot to occupy.
     * @param string $workerid The instance identity.
     * @param int|null $pid The operating-system process, when known.
     * @param bool $adopt An adoption (adopt()): refused while a live process with a generation holds the identity, and
     *     admitted — running, its planned start now — in the same write.
     * @return array{id: int, generation: string}|null The row and the new generation, or null when refused.
     */
    protected static function register(int $slot, string $workerid, ?int $pid, bool $adopt): ?array {
        global $DB;

        // Anything that stopped reporting first: a crashed worker holds its
        // slot for ever otherwise, and the installation quietly loses capacity.
        self::reap();

        // A worker restarting into its own slot is not a collision. Without
        // this exception a restarted worker could not come back until its own
        // heartbeat lapsed, which is the opposite of what a restart is for. Asked here only to spare the lock a
        // registration that cannot succeed; asked again under it.
        if (self::slot_is_busy($slot, $workerid)) {
            return null;
        }
        if (isset(self::$faults['beforeregisterlock'])) {
            (self::$faults['beforeregisterlock'])($workerid);
        }

        $wait = isset(self::$faults['registerwait']) ? (int) (self::$faults['registerwait'])() : self::REGISTER_LOCK_WAIT;
        $claimlock = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', $wait);
        if (!$claimlock) {
            run_log::record(0, run_log::WORKER_REFUSED, ['workerid' => $workerid, 'state' => 'claim-lock-busy',
                'slot' => $slot]);

            return null;
        }
        $now = time();
        $id = 0;
        $held = [];
        $refused = '';
        $existing = null;
        $before = null;
        // The new process's generation, made once: written below and said, as its fingerprint, in the event.
        $generation = random_string(32);
        $transaction = null;
        try {
            // The registration and its admission in one transaction (#194 AK05, #196): a new generation is new work —
            // the fence row's shared lock here; and its runtime is the released one, bound by the server, or none.
            $transaction = $DB->start_delegated_transaction();
            $hold = global_control::admit();
            $runtime = runtime_generation::released();
            // Under the lock (2026120900): the identity, the slot and what held the slot before, as they are now.
            $existing = $DB->get_record('local_catquizlab_worker', ['workerid' => $workerid]) ?: null;
            if ($hold !== '') {
                $refused = $hold;
            } else if ($runtime === '' || runtime_generation::switch_pending()) {
                $refused = 'runtime-not-released';
            } else if (self::slot_is_busy($slot, $workerid, $now)) {
                $refused = 'slot-busy';
            } else if (
                $adopt && $existing && (string) ($existing->generation ?? '') !== ''
                && in_array((int) $existing->status, [self::STATUS_STARTING, self::STATUS_RUNNING], true)
                && (int) $existing->heartbeat >= $now - self::HEARTBEAT_TIMEOUT
            ) {
                // Not the identity of a live process (#184 AK01/AK02, re-audit 08.12.2026): a call without a generation
                // — an earlier process, a pre-0.7.98 worker, a direct API call — would fence the live process out and
                // void its lease. Refused; the live process goes on. Only a free identity is adopted.
                $refused = 'live-generation';
            } else if (
                $existing && (string) ($existing->generation ?? '') !== '' && !self::ended($existing)
                && in_array((int) $existing->status, [self::STATUS_CRASHED, self::STATUS_STOPPED], true)
            ) {
                // Not over a process presumed lost (re-audit rev2 16.12.2026, #184/#196): the stable slot identity of a
                // generation the heartbeat reaper marked lost — its end not seen, its Node perhaps still answering — is
                // given to no new process, by a start or an adoption. Overwriting it voided the old generation's lease
                // while it could still play, and took its runtime from the runtimes in use (remove_unused()). Given
                // again once its end is seen: its own stop report, or its pid found gone on its host
                // (reap_dead_processes()). A restart of an identity the registry has as running stays what it was: the
                // running process is fenced out by the new generation (#184).
                $refused = 'previous-generation-unconfirmed';
            }
            if ($refused === '') {
                // What held this slot before (R2 #184 AK06): another identity, in whatever state the registry has it.
                $before = $DB->get_records_select(
                    'local_catquizlab_worker',
                    'slot = :slot AND workerid <> :self',
                    ['slot' => $slot, 'self' => $workerid],
                    'timemodified DESC',
                    'id, workerid, status, heartbeat',
                    0,
                    1
                );
                $before = $before === [] ? null : reset($before);
                $admission = ($adopt
                    // Admitted now, and said so (#184 AK01): running, its planned start this moment, not "none".
                    ? ['status' => self::STATUS_RUNNING, 'startsat' => $now]
                    : ['status' => self::STATUS_STARTING])
                    // The runtime this generation runs on, as the server released it (#196).
                    + ['runtimefp' => $runtime];
                if ($existing) {
                    // Exactly what the process before holds (2026120900): its claims are committed under this lock, so the set
                    // read here is complete, and none of the new process's claims can be in it.
                    $held = attempt_scheduler::held_leases($workerid);
                    // The same identity restarting. Reuse the row rather than failing, so a restarted worker does not
                    // need a different name each time.
                    $DB->update_record('local_catquizlab_worker', (object) ([
                        'id'           => $existing->id,
                        'slot'         => $slot,
                        'pid'           => $pid,
                        'hostname'      => self::host(),
                        'lasterror'     => null,
                        // Everything that belonged to the process that used this identity before. A stop asked of it is
                        // not a stop asked of this one, and it was granted at the first heartbeat — which is why a worker
                        // with 250 attempts waiting played exactly one and finished.
                        'stoprequested' => 0,
                        'currentattempt' => 0,
                        'workerstate'   => 'starting',
                        'heartbeat'     => $now,
                        // A new process: its uptime starts here, not at the identity's first appearance (#124).
                        'timestarted'   => $now,
                        // And its own generation (#184): every call of the process before it is refused from now on.
                        'generation'    => $generation,
                        'timemodified'  => $now,
                    ] + $admission));
                    $id = (int) $existing->id;
                } else {
                    try {
                        $id = (int) $DB->insert_record('local_catquizlab_worker', (object) ([
                            'workerid'     => $workerid,
                            'slot'         => $slot,
                            'pid'          => $pid,
                            'hostname'     => self::host(),
                            'jobsdone'      => 0,
                            'stoprequested' => 0,
                            'currentattempt' => 0,
                            'workerstate'   => 'starting',
                            'heartbeat'     => $now,
                            'timestarted'   => $now,
                            'generation'    => $generation,
                            'timecreated'   => $now,
                            'timemodified'  => $now,
                        ] + $admission));
                    } catch (\dml_exception $e) {
                        // The unique index refused it: another process filled this identity between the check and the
                        // insert. Losing that race is the correct outcome, not an error.
                        $refused = 'identity-taken';
                    }
                }
            }
            if ($refused === 'identity-taken') {
                // A failed insert leaves the transaction unusable on PostgreSQL: rolled back, nothing of it kept.
                try {
                    $transaction->rollback(new \dml_exception('identitytaken'));
                } catch (\dml_exception $ignored) {
                    $transaction = null;
                }
            } else {
                $transaction->allow_commit();
            }
            $transaction = null;
        } catch (\Throwable $e) {
            if ($transaction !== null) {
                $transaction->rollback($e);
            }
            throw $e;
        } finally {
            $claimlock->release();
        }
        if ($refused !== '') {
            if ($refused === 'live-generation' || $refused === 'previous-generation-unconfirmed') {
                debug_trace::record(debug_trace::WORKER, 'adoption_refused', ['workerid' => $workerid,
                    'why' => $refused], 'refused');
                run_log::record(0, run_log::WORKER_REFUSED, ['workerid' => $workerid, 'state' => $refused,
                    'slot' => (int) ($existing->slot ?? 0),
                    'generation' => self::fingerprint((string) ($existing->generation ?? ''))]);
            }

            return null;
        }
        $restart = $existing !== null;
        run_log::record(0, run_log::WORKER_REGISTERED, [
            'workerid' => $workerid, 'slot' => $slot, 'row' => $id, 'process' => $now, 'pid' => $pid,
            'generation' => self::fingerprint($generation),
            'previousgeneration' => $restart ? self::fingerprint((string) ($existing->generation ?? '')) : null,
            'restart' => $restart,
            'previousprocess' => $restart ? (int) $existing->timestarted : null,
            'previousstatus' => $restart ? (int) $existing->status : null,
            'replaces' => $before === null ? null : ['workerid' => (string) $before->workerid,
                'status' => (int) $before->status, 'heartbeatage' => $now - (int) $before->heartbeat],
            'adopted' => $adopt,
            'heldbefore' => count($held),
        ]);
        if (isset(self::$faults['afterregister'])) {
            (self::$faults['afterregister'])($workerid);
        }
        // What the process before held under this identity is not this process's (#184): a sitting it was playing goes
        // back to the queue now, its execution void, rather than being renewed by the new process's heartbeat under the
        // same worker id. Only the executions read under the lock above (2026120900).
        if ($held !== []) {
            attempt_scheduler::release_held($workerid, $held);
        }

        return ['id' => $id, 'generation' => $generation];
    }

    /**
     * Whether a live worker already occupies a slot.
     *
     * @param int $slot The slot.
     * @param string|null $exceptworkerid An instance that does not count against itself.
     * @param int|null $now The clock (register() asks again under the claim lock with its own, 2026120900).
     * @return bool
     */
    public static function slot_is_busy(int $slot, ?string $exceptworkerid = null, ?int $now = null): bool {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal(
            [self::STATUS_STARTING, self::STATUS_RUNNING],
            SQL_PARAMS_NAMED,
            'st'
        );
        $params['slot'] = $slot;
        $params['cutoff'] = ($now ?? time()) - self::HEARTBEAT_TIMEOUT;

        $where = 'slot = :slot AND status ' . $insql . ' AND heartbeat >= :cutoff';
        if ($exceptworkerid !== null) {
            $where .= ' AND workerid <> :self';
            $params['self'] = $exceptworkerid;
        }

        return $DB->record_exists_select('local_catquizlab_worker', $where, $params);
    }

    /**
     * Report that a worker is alive, and optionally that it finished a job.
     *
     * @param string $workerid The instance.
     * @param int $jobsdone Jobs completed since the last report.
     * @param string|null $generation The process's generation (#184); null when the caller has checked it already.
     * @return bool Whether the worker is registered (and, with a generation, the call is its current process's).
     */
    public static function heartbeat(string $workerid, int $jobsdone = 0, ?string $generation = null): bool {
        global $DB;

        return self::fenced($workerid, $generation, static function (\stdClass $worker) use ($DB, $jobsdone): bool {
            $now = time();
            $DB->update_record('local_catquizlab_worker', (object) [
                'id'           => $worker->id,
                'status'       => self::STATUS_RUNNING,
                'jobsdone'     => (int) $worker->jobsdone + max(0, $jobsdone),
                'heartbeat'    => $now,
                'timemodified' => $now,
            ]);

            return true;
        });
    }

    /**
     * The runtime the registered process of a worker id runs on, as the server bound it (#196); '' when unbound.
     *
     * @param string $workerid The worker.
     * @return string
     */
    public static function runtime_of(string $workerid): string {
        global $DB;

        return (string) ($DB->get_field('local_catquizlab_worker', 'runtimefp', ['workerid' => $workerid]) ?: '');
    }

    /**
     * Whether the registry has a row for a worker id.
     *
     * @param string $workerid The worker.
     * @return bool
     */
    public static function exists(string $workerid): bool {
        global $DB;

        return $DB->record_exists('local_catquizlab_worker', ['workerid' => $workerid]);
    }

    /**
     * A generation as the diagnostics say it (#184 AK05/AK06, re-audit 08.12.2026): a short fingerprint, the same for
     * the same process in every event, page and export — never the generation itself, which a worker presents as its
     * credential to the server, and never the operating system's pid, which the next process may reuse.
     *
     * @param string $generation The generation; '' for a process registered before 0.7.98.
     * @return string 12 hexadecimal characters, or '' for none.
     */
    public static function fingerprint(string $generation): string {
        return $generation === '' ? '' : substr(hash('sha256', 'catquizlab-generation:' . $generation), 0, 12);
    }

    /**
     * The generation of the process that holds a worker identity now (#184): '' for none, or for a process registered
     * before 0.7.98.
     *
     * @param string $workerid The worker.
     * @return string
     */
    public static function generation_of(string $workerid): string {
        global $DB;

        return (string) ($DB->get_field('local_catquizlab_worker', 'generation', ['workerid' => $workerid]) ?: '');
    }

    /**
     * Record the operating-system process the launcher started for a generation (build 2026122100, #151/#184/#196): the
     * one way its end can be seen when it ends without a stop report — killed, out of memory, the host's OOM killer.
     * Until then a launcher-started worker had no pid: once the heartbeat reaper marked it lost, nothing could confirm
     * its end (reap_dead_processes() and confirm_lost() look only at rows with a pid), and its slot was refused to every
     * later start for good ("previous-generation-unconfirmed"; the worker E2E "one start, then nobody" stalled there).
     * Only for the same generation, on this host, and only while no pid is recorded: a later process of the same worker
     * id is not touched, and a pid once recorded is not replaced.
     *
     * @param string $workerid The worker.
     * @param string $generation The generation it was started with.
     * @param int $pid The process.
     * @return bool Whether it was recorded.
     */
    public static function record_process(string $workerid, string $generation, int $pid): bool {
        global $DB;

        $host = self::host() ?? '';
        if ($pid <= 0 || $generation === '' || $host === '') {
            return false;
        }
        $DB->execute(
            "UPDATE {local_catquizlab_worker}
                SET pid = :pid
              WHERE workerid = :workerid AND COALESCE(generation, '') = :generation AND hostname = :host
                    AND (pid IS NULL OR pid = 0)",
            ['pid' => $pid, 'workerid' => $workerid, 'generation' => $generation, 'host' => $host]
        );

        return (int) $DB->get_field_select(
            'local_catquizlab_worker',
            'pid',
            "workerid = :workerid AND COALESCE(generation, '') = :generation",
            ['workerid' => $workerid, 'generation' => $generation]
        ) === $pid;
    }

    /**
     * Change a worker's row only for its current process (#184, re-audit 05.12.2026): the row is locked first — an
     * update that changes nothing takes the row lock, held to the end of the outermost transaction —, then its
     * generation is compared, then the change is made. A call of an earlier process of the same worker id, or one
     * that names no generation where the row has one, changes nothing.
     *
     * @param string $workerid The worker.
     * @param string|null $generation The caller's generation; null for a caller that is not a worker process (the
     *     server's own reaper, launcher and stop), which acts on whichever process holds the row.
     * @param \Closure $change Given the locked row; returns what the caller returns.
     * @return bool false when the row is missing or the generation is not the current one.
     */
    public static function fenced(string $workerid, ?string $generation, \Closure $change): bool {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $DB->execute(
                'UPDATE {local_catquizlab_worker} SET status = status WHERE workerid = :workerid',
                ['workerid' => $workerid]
            );
            $worker = $DB->get_record('local_catquizlab_worker', ['workerid' => $workerid]);
            if (!$worker || ($generation !== null && (string) ($worker->generation ?? '') !== $generation)) {
                $transaction->allow_commit();

                return false;
            }
            $result = (bool) $change($worker);
            $transaction->allow_commit();

            return $result;
        } catch (\Throwable $e) {
            $transaction->rollback($e);
            throw $e;
        }
    }

    /**
     * Ask one worker process to finish its sitting and stop (an explicit scale-down, worker_capacity::drain()), only if
     * the row still holds the process read: its generation and its process start unchanged, live, and not asked yet
     * (#184, re-audit 08.12.2026 — until 0.7.98 the request was written by row id, and a process registered under the
     * same worker id in between was asked instead).
     *
     * @param \stdClass $worker The row as read (id, generation, timestarted).
     * @param int $now The clock.
     * @return bool Whether this call asked it.
     */
    public static function ask_to_stop(\stdClass $worker, int $now): bool {
        global $DB;

        $DB->execute(
            "UPDATE {local_catquizlab_worker}
                SET stoprequested = :now, timemodified = :modified
              WHERE id = :id AND stoprequested = 0 AND timestarted = :started AND COALESCE(generation, '') = :generation
                    AND status IN (:starting, :running)",
            ['now' => $now, 'modified' => $now, 'id' => $worker->id, 'started' => (int) ($worker->timestarted ?? 0),
                'generation' => (string) ($worker->generation ?? ''),
                'starting' => self::STATUS_STARTING, 'running' => self::STATUS_RUNNING]
        );
        $row = $DB->get_record('local_catquizlab_worker', ['id' => $worker->id], 'id, stoprequested, timestarted, generation');

        return $row && (int) $row->stoprequested === $now && (int) $row->timestarted === (int) ($worker->timestarted ?? 0)
            && (string) ($row->generation ?? '') === (string) ($worker->generation ?? '');
    }

    /**
     * Whether a registry row says its process has ended (re-audit 16.12.2026, #194 AK01): stopped (its own report, or
     * the launcher's for a process that never reported), or crashed with an end someone saw — its own fatal-error
     * report, or its pid found gone on its host. A row the heartbeat reaper marked (STATE_LOST) is no end: the process
     * may still run. global_control (confirmed()) and the purger (kill_workers()) read the same answer.
     *
     * @param \stdClass $worker The row: status, workerstate.
     * @return bool
     */
    public static function ended(\stdClass $worker): bool {
        $state = (string) ($worker->workerstate ?? '');
        if ((int) $worker->status === self::STATUS_STOPPED) {
            return $state !== self::STATE_LOST;
        }

        return (int) $worker->status === self::STATUS_CRASHED && ($state === 'stopped' || str_starts_with($state, 'stopped:'));
    }

    /**
     * Whether the process of a registry row is known to be over: it says so (ended()), or it is gone from this host and nobody
     * has written that down yet.
     *
     * @param \stdClass $worker The row: status, workerstate, pid, hostname.
     * @return bool
     */
    public static function is_over(\stdClass $worker): bool {
        return self::ended($worker) || ((int) $worker->pid > 0 && self::host() !== null && $worker->hostname === self::host()
            && function_exists('posix_kill') && !self::process_alive((int) $worker->pid));
    }

    /**
     * Release slots whose process no longer exists on this host.
     *
     * Only this host, and only where a pid was recorded: a pid from another
     * machine says nothing here, and killing a slot whose worker is alive
     * elsewhere would be worse than waiting.
     *
     * @return int How many were released.
     */
    public static function reap_dead_processes(): int {
        global $DB;

        if (!function_exists('posix_kill')) {
            return 0;
        }

        $host = self::host() ?? '';
        if ($host === '') {
            return 0;
        }

        [$insql, $params] = $DB->get_in_or_equal(
            [self::STATUS_STARTING, self::STATUS_RUNNING],
            SQL_PARAMS_NAMED,
            'st'
        );
        $params['host'] = $host;

        $released = 0;
        $rows = $DB->get_records_select(
            'local_catquizlab_worker',
            'status ' . $insql . ' AND hostname = :host AND pid IS NOT NULL AND pid > 0',
            $params
        );

        foreach ($rows as $row) {
            if (self::process_alive((int) $row->pid)) {
                continue;
            }

            if (isset(self::$faults['deadafterread'])) {
                (self::$faults['deadafterread'])($row);
            }
            // Only the process read (#184, re-audit 08.12.2026): the row, its pid, its process start and its generation
            // as they were read. Until 0.7.98 the update named the row id alone, so a process registered under the same
            // worker id between the read and the write — a new pid, a new generation — was marked crashed instead.
            $DB->execute(
                "UPDATE {local_catquizlab_worker}
                    SET status = :crashed, workerstate = :state, lasterror = :error, currentattempt = 0,
                        timemodified = :now
                  WHERE id = :id AND pid = :pid AND timestarted = :started
                        AND COALESCE(generation, '') = :generation
                        AND status IN (:starting, :running)",
                ['crashed' => self::STATUS_CRASHED, 'state' => 'stopped:process-gone',
                    'error' => get_string('worker:processgone', 'local_catquizlab', $row->pid), 'now' => time(),
                    'id' => $row->id, 'pid' => (int) $row->pid, 'started' => (int) ($row->timestarted ?? 0),
                    'generation' => (string) ($row->generation ?? ''),
                    'starting' => self::STATUS_STARTING, 'running' => self::STATUS_RUNNING]
            );
            $after = $DB->get_record('local_catquizlab_worker', ['id' => $row->id], 'id, status, pid, timestarted, generation');
            if (
                !$after || (int) $after->status !== self::STATUS_CRASHED || (int) $after->pid !== (int) $row->pid
                || (int) $after->timestarted !== (int) ($row->timestarted ?? 0)
                || (string) ($after->generation ?? '') !== (string) ($row->generation ?? '')
            ) {
                continue;
            }
            $released++;
            run_log::record(0, run_log::WORKER_REAPED, ['workerid' => (string) $row->workerid, 'slot' => (int) $row->slot,
                'process' => (int) ($row->timestarted ?? 0), 'generation' => self::fingerprint((string) ($row->generation ?? '')),
                'why' => 'process-gone', 'pid' => (int) $row->pid,
                'heartbeatage' => time() - (int) $row->heartbeat, 'leases' => 0]);
        }
        self::confirm_lost($host);
        self::confirm_rebooted($host);

        return $released;
    }

    /**
     * Whether a process on this host still runs (build 2026122100).
     *
     * Signal 0 asks whether the process exists without touching it; EPERM (errno 1) means it exists but belongs to
     * another user: alive, and not ours to declare dead. A zombie has ended: it runs nothing and answers nobody, it
     * only waits for its parent to collect it. A worker killed after its launching shell exited is reparented, and
     * where the reaper of last resort does not collect (a container whose first process is not an init) it stays a
     * zombie for good — signal 0 succeeds on it, and its slot would never be given again.
     *
     * @param int $pid The process.
     * @return bool
     */
    public static function process_alive(int $pid): bool {
        if ($pid <= 0) {
            return false;
        }
        if (!@posix_kill($pid, 0)) {
            return posix_get_last_error() === 1;
        }
        // The state follows the last ')' (the command name may hold one itself).
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        $close = is_string($stat) ? strrpos($stat, ')') : false;
        if ($close !== false) {
            $state = substr(ltrim(substr($stat, $close + 1)), 0, 1);
            return !in_array($state, ['Z', 'X', 'x'], true);
        }

        return true;
    }

    /**
     * The rows the heartbeat reaper marked (STATE_LOST) of this host whose process is gone: their end confirmed
     * (re-audit 16.12.2026, #194 AK01). Only the row as read — same pid, process start and generation, still lost; a
     * pid alive, or another user's, stays lost.
     *
     * @param string $host This host.
     * @return int Rows confirmed.
     */
    protected static function confirm_lost(string $host): int {
        global $DB;

        $rows = $DB->get_records_select(
            'local_catquizlab_worker',
            'status = :crashed AND workerstate = :lost AND hostname = :host AND pid IS NOT NULL AND pid > 0',
            ['crashed' => self::STATUS_CRASHED, 'lost' => self::STATE_LOST, 'host' => $host],
            '',
            'id, workerid, pid, timestarted, generation'
        );
        $confirmed = 0;
        foreach ($rows as $row) {
            if (self::process_alive((int) $row->pid)) {
                continue;
            }
            $DB->execute(
                "UPDATE {local_catquizlab_worker}
                    SET workerstate = :state, timemodified = :now
                  WHERE id = :id AND pid = :pid AND timestarted = :started AND COALESCE(generation, '') = :generation
                        AND status = :crashed AND workerstate = :lost",
                ['state' => 'stopped:process-gone', 'now' => time(), 'id' => $row->id, 'pid' => (int) $row->pid,
                    'started' => (int) ($row->timestarted ?? 0), 'generation' => (string) ($row->generation ?? ''),
                    'crashed' => self::STATUS_CRASHED, 'lost' => self::STATE_LOST]
            );
            $confirmed++;
        }

        return $confirmed;
    }

    /**
     * The rows of this host the heartbeat reaper marked (STATE_LOST) whose last sign of life lies before the host's
     * last boot: their end proven, pid or none (#184 DoD04). A process does not outlive its kernel; every process alive
     * now was started after the boot. This is the one proof of an end that a registration of before 2026122100 —
     * started by the launcher, no pid recorded — can get without a person: confirm_lost() needs a pid, and a pid of
     * before a boot may now name an unrelated process. No boot time readable (no /proc/stat), or a sign of life within
     * BOOT_MARGIN of it: nothing proven, nothing changed. Only the row as read: same process start, generation and
     * heartbeat, still lost.
     *
     * @param string $host This host.
     * @return int Rows confirmed.
     */
    protected static function confirm_rebooted(string $host): int {
        global $DB;

        $boot = self::boot_time();
        if ($boot <= 0) {
            return 0;
        }
        $rows = $DB->get_records_select(
            'local_catquizlab_worker',
            'status = :crashed AND workerstate = :lost AND hostname = :host AND heartbeat < :before AND timestarted < :since',
            ['crashed' => self::STATUS_CRASHED, 'lost' => self::STATE_LOST, 'host' => $host,
                'before' => $boot - self::BOOT_MARGIN, 'since' => $boot - self::BOOT_MARGIN],
            '',
            'id, workerid, slot, pid, heartbeat, timestarted, generation'
        );
        $confirmed = 0;
        foreach ($rows as $row) {
            $DB->execute(
                "UPDATE {local_catquizlab_worker}
                    SET workerstate = :state, timemodified = :now
                  WHERE id = :id AND COALESCE(heartbeat, 0) = :heartbeat AND timestarted = :started
                        AND COALESCE(generation, '') = :generation AND status = :crashed AND workerstate = :lost",
                ['state' => self::STATE_HOST_REBOOTED, 'now' => time(), 'id' => $row->id,
                    'heartbeat' => (int) $row->heartbeat, 'started' => (int) $row->timestarted,
                    'generation' => (string) ($row->generation ?? ''), 'crashed' => self::STATUS_CRASHED,
                    'lost' => self::STATE_LOST]
            );
            $state = (string) $DB->get_field('local_catquizlab_worker', 'workerstate', ['id' => $row->id]);
            if ($state !== self::STATE_HOST_REBOOTED) {
                continue;
            }
            $confirmed++;
            run_log::record(0, run_log::WORKER_REAPED, ['workerid' => (string) $row->workerid, 'slot' => (int) $row->slot,
                'process' => (int) $row->timestarted, 'generation' => self::fingerprint((string) ($row->generation ?? '')),
                'why' => 'host-rebooted', 'pid' => $row->pid === null ? null : (int) $row->pid, 'boot' => $boot,
                'heartbeatage' => time() - (int) $row->heartbeat, 'leases' => 0]);
        }

        return $confirmed;
    }

    /**
     * When this host last booted (Unix time, /proc/stat "btime"); 0 where it cannot be read.
     *
     * @return int
     */
    public static function boot_time(): int {
        if (isset(self::$faults['boottime'])) {
            return (int) (self::$faults['boottime'])();
        }
        $stat = @file_get_contents('/proc/stat');
        if (is_string($stat) && preg_match('/^btime\s+(\d+)$/m', $stat, $m)) {
            return (int) $m[1];
        }

        return 0;
    }

    /**
     * The registrations of before 2026122100 that hold an identity the registry cannot release on its own (#184 DoD04):
     * a generation, no pid, not ended. Started by the launcher before spawn() recorded the process, they are given no
     * pid afterwards — not from a process list, not from a name: nothing proves which process is theirs. Each in one
     * state: "draining" (up, heartbeat fresh: it plays on and ends by its own report — the slot stays its own, nothing
     * is changed), "lost" (marked lost or about to be: its slot is refused to every new process until its end is
     * proven — the host's boot after its last sign of life, automatically, or an operator's confirmation, cli/
     * worker_legacy.php).
     *
     * @param int|null $now The clock.
     * @param \stdClass[]|null $rows The registry's rows when the caller has read them already (summary()).
     * @return array<array{workerid: string, slot: int, hostname: string, generation: string, state: string,
     *     heartbeatage: int, currentattempt: int, stoprequested: bool}>
     */
    public static function legacy_rows(?int $now = null, ?array $rows = null): array {
        global $DB;

        $now = $now ?? time();
        $rows = $rows ?? $DB->get_records_select(
            'local_catquizlab_worker',
            "(pid IS NULL OR pid = 0) AND COALESCE(generation, '') <> '' AND status IN (:starting, :running, :crashed)",
            ['starting' => self::STATUS_STARTING, 'running' => self::STATUS_RUNNING, 'crashed' => self::STATUS_CRASHED],
            'slot ASC, workerid ASC'
        );
        $out = [];
        foreach ($rows as $row) {
            if (
                (int) ($row->pid ?? 0) > 0 || (string) ($row->generation ?? '') === '' || self::ended($row)
                || !in_array((int) $row->status, [self::STATUS_STARTING, self::STATUS_RUNNING, self::STATUS_CRASHED], true)
            ) {
                continue;
            }
            $up = in_array((int) $row->status, [self::STATUS_STARTING, self::STATUS_RUNNING], true);
            $fresh = $up && (int) $row->heartbeat >= $now - self::HEARTBEAT_TIMEOUT;
            if (!$up && (string) ($row->workerstate ?? '') !== self::STATE_LOST) {
                // Crashed by its own report without "stopped": not a lost process, nothing for this path.
                continue;
            }
            $out[] = ['workerid' => (string) $row->workerid, 'slot' => (int) $row->slot,
                'hostname' => (string) ($row->hostname ?? ''), 'generation' => self::fingerprint((string) $row->generation),
                'state' => $fresh ? 'draining' : 'lost', 'heartbeatage' => $now - (int) $row->heartbeat,
                'currentattempt' => (int) ($row->currentattempt ?? 0), 'stoprequested' => (int) ($row->stoprequested ?? 0) > 0];
        }

        return $out;
    }

    /**
     * An operator's confirmation that a lost registration without a pid has ended (#184 DoD04): its identity and slot
     * given again. Only the process the operator saw: named by its worker id and generation fingerprint (cli/
     * worker_legacy.php --list); refused when its heartbeat is fresh, a pid is recorded (the registry decides those
     * itself), it has ended already, or another process holds the identity now. Audited: who, when, why, in the run log.
     * Nothing else of the row changes; what it held was given back when it was marked lost (reap()).
     *
     * @param string $workerid The worker.
     * @param string $fingerprint Its generation's fingerprint, as listed.
     * @param int $userid Who confirms.
     * @param string $note Why (required).
     * @param int|null $now The clock.
     * @return string '' when confirmed, else why not: missing, pid-recorded, generation-changed, heartbeat-fresh,
     *     already-ended, not-lost, note-missing.
     */
    public static function confirm_legacy_end(
        string $workerid,
        string $fingerprint,
        int $userid,
        string $note,
        ?int $now = null
    ): string {
        global $DB;

        $now = $now ?? time();
        if (trim($note) === '') {
            return 'note-missing';
        }
        $why = 'missing';
        // The row as the fence saw it when it confirmed (re-audit 2026122200): the audit entry is of that generation,
        // never of a row read again after the fence — a slot taken over meanwhile would be logged under its name.
        $seen = null;
        $done = self::fenced($workerid, null, static function (\stdClass $row) use (
            $DB,
            $fingerprint,
            $now,
            $userid,
            $note,
            &$why,
            &$seen
        ): bool {
            if ((int) ($row->pid ?? 0) > 0) {
                $why = 'pid-recorded';
            } else if ((string) ($row->generation ?? '') === '' || self::fingerprint((string) $row->generation) !== $fingerprint) {
                $why = 'generation-changed';
            } else if (self::ended($row)) {
                $why = 'already-ended';
            } else if (
                in_array((int) $row->status, [self::STATUS_STARTING, self::STATUS_RUNNING], true)
                && (int) $row->heartbeat >= $now - self::HEARTBEAT_TIMEOUT
            ) {
                $why = 'heartbeat-fresh';
            } else if ((int) $row->status !== self::STATUS_CRASHED || (string) ($row->workerstate ?? '') !== self::STATE_LOST) {
                // Up with a stale heartbeat: the reaper marks it lost (and gives back what it held) first.
                $why = 'not-lost';
            } else {
                $DB->update_record('local_catquizlab_worker', (object) ['id' => $row->id,
                    'workerstate' => self::STATE_OPERATOR_CONFIRMED, 'timemodified' => $now]);
                // Logged under the fence, from the row it holds: no other registration can take the slot between the
                // confirmation and its audit entry.
                run_log::record(0, run_log::WORKER_REAPED, ['workerid' => (string) $row->workerid,
                    'slot' => (int) $row->slot, 'process' => (int) $row->timestarted, 'generation' => $fingerprint,
                    'why' => 'operator-confirmed', 'pid' => null, 'user' => $userid, 'note' => trim($note),
                    'heartbeatage' => $now - (int) $row->heartbeat, 'leases' => 0]);
                $seen = clone $row;
                $why = '';
            }

            return $why === '';
        });

        return $done && $seen !== null ? '' : ($why === '' ? 'missing' : $why);
    }

    /**
     * Ask a live registration without a pid to finish its sitting and stop (#184 DoD04): the drain an operator may
     * choose for a legacy process instead of waiting for its own end. Named by worker id and generation fingerprint;
     * only while it is up with a fresh heartbeat. It is asked, not killed: its claim stays its own until it reports.
     *
     * @param string $workerid The worker.
     * @param string $fingerprint Its generation's fingerprint, as listed.
     * @param int|null $now The clock.
     * @return string '' when asked, else why not: missing, pid-recorded, generation-changed, not-live, already-asked.
     */
    public static function drain_legacy(string $workerid, string $fingerprint, ?int $now = null): string {
        global $DB;

        $now = $now ?? time();
        $row = $DB->get_record('local_catquizlab_worker', ['workerid' => $workerid]);
        if (!$row) {
            return 'missing';
        }
        if ((int) ($row->pid ?? 0) > 0) {
            return 'pid-recorded';
        }
        if ((string) ($row->generation ?? '') === '' || self::fingerprint((string) $row->generation) !== $fingerprint) {
            return 'generation-changed';
        }
        if (
            !in_array((int) $row->status, [self::STATUS_STARTING, self::STATUS_RUNNING], true)
            || (int) $row->heartbeat < $now - self::HEARTBEAT_TIMEOUT
        ) {
            return 'not-live';
        }
        if ((int) $row->stoprequested > 0) {
            return 'already-asked';
        }

        return self::ask_to_stop($row, $now) ? '' : 'generation-changed';
    }

    /**
     * Give a worker the registry did not start a slot of its own.
     *
     * @param string $workerid The worker.
     * @return bool Whether a slot was free for it.
     */
    public static function adopt(string $workerid): bool {
        return self::adopt_generation($workerid) !== null;
    }

    /**
     * Give a worker the registry did not start a slot of its own, and say the generation it was given (2026120900, #184
     * AK01/AK02): the one written under the claim lock with its admission — not read again afterwards, when another
     * process may have registered under the same id. Refused while a live process with a generation holds the identity
     * (decided under the lock, register()).
     *
     * @param string $workerid The worker.
     * @return string|null The new generation, or null when refused or no slot was free.
     */
    public static function adopt_generation(string $workerid): ?string {
        // Within the effective limit (#124): a worker started by hand is not a
        // way past the safety cap or the load guard.
        $concurrency = worker_capacity::effective()['limit'];

        for ($slot = 1; $slot <= $concurrency; $slot++) {
            $registered = self::register($slot, $workerid, null, true);
            if ($registered !== null) {
                return $registered['generation'];
            }
            if (self::refused_live($workerid)) {
                // A live process holds the identity: no other slot changes that.
                return null;
            }
        }

        return null;
    }

    /**
     * Whether the identity is held by a live process with a generation (the adoption's refusal, register()).
     *
     * @param string $workerid The worker.
     * @return bool
     */
    protected static function refused_live(string $workerid): bool {
        global $DB;

        $holder = $DB->get_record('local_catquizlab_worker', ['workerid' => $workerid], 'id, status, heartbeat, generation');

        return $holder && (string) ($holder->generation ?? '') !== ''
            && in_array((int) $holder->status, [self::STATUS_STARTING, self::STATUS_RUNNING], true)
            && (int) $holder->heartbeat >= time() - self::HEARTBEAT_TIMEOUT;
    }

    /**
     * Keep why a worker stopped, where the interface and the log can read it.
     *
     * A fatal error is an error; the other three are a worker doing what it
     * was told. Recording them the same way — as a stopped worker — is what
     * made "finished; played 1 attempt" alarming and routine at once.
     *
     * @param string $workerid The worker.
     * @param string $reason queue-empty, max-jobs, stop-requested or fatal-error.
     * @param string|null $generation The stopping process's generation (#184); null for the server's own record.
     * @return void
     */
    public static function record_stop(string $workerid, string $reason, ?string $generation = null): void {
        global $DB;

        $fatal = $reason === 'fatal-error';
        // An earlier process saying it stops does not stop the current one (#184).
        $stop = static function (\stdClass $worker) use ($DB, $fatal, $reason): bool {
            $DB->update_record('local_catquizlab_worker', (object) [
                'id'           => $worker->id,
                'status'       => $fatal ? self::STATUS_CRASHED : self::STATUS_STOPPED,
                'workerstate'  => 'stopped' . ($reason !== '' ? ':' . $reason : ''),
                'lasterror'    => $fatal ? 'fatal-error' : $worker->lasterror,
                'currentattempt' => 0,
                'timemodified' => time(),
            ]);

            return true;
        };
        $stopped = null;
        $stop = static function (\stdClass $worker) use ($stop, &$stopped): bool {
            $stopped = $worker;

            return $stop($worker);
        };
        if (!self::fenced($workerid, $generation, $stop) || $stopped === null) {
            return;
        }
        // Machine-readable (#184 AK06, re-audit 08.12.2026): which process stopped, why, after how long, in which slot.
        run_log::record(0, run_log::WORKER_STOPPED, ['workerid' => $workerid, 'slot' => (int) $stopped->slot,
            'process' => (int) ($stopped->timestarted ?? 0),
            'generation' => self::fingerprint((string) ($stopped->generation ?? '')),
            'reason' => $reason, 'fatal' => $fatal, 'uptime' => time() - (int) ($stopped->timestarted ?? time()),
            'jobsdone' => (int) ($stopped->jobsdone ?? 0), 'asked' => (int) ($stopped->stoprequested ?? 0) > 0]);

        debug_trace::record(
            debug_trace::WORKER,
            'worker_stopped',
            ['workerid' => $workerid, 'reason' => $reason],
            $fatal ? 'error' : 'ok'
        );
    }

    /**
     * Whether a worker's departure leaves work with nobody to do it.
     *
     * A rotation limit is a resource setting — how many sittings one browser
     * process plays before it is replaced. It says nothing about the
     * experiment, and letting it stop one is letting an implementation detail
     * decide a scientific run.
     *
     * @return array{needed: bool, claimable: int, live: int}
     */
    public static function replacement_needed(): array {
        $breakdown = attempt_scheduler::queue_breakdown();
        $live = self::summary()['live'];

        return [
            'needed'    => $breakdown['claimable'] > 0 && $live === 0,
            'claimable' => (int) $breakdown['claimable'],
            'live'      => (int) $live,
        ];
    }

    /**
     * Record a worker's own report: alive, and what it is doing.
     *
     * @param string $workerid The instance.
     * @param int $attemptid The attempt being played, or 0.
     * @param string $state working, idle or stopping.
     * @param string|null $generation The reporting process's generation (#184); null for the server's own report.
     * @return bool Whether the registry knows this worker (and, with a generation, this is its current process).
     */
    public static function report(
        string $workerid,
        int $attemptid = 0,
        string $state = 'working',
        ?string $generation = null
    ): bool {
        return self::fenced($workerid, $generation, static function (\stdClass $worker) use ($attemptid, $state): bool {
            return self::report_locked($worker, $attemptid, $state);
        });
    }

    /**
     * A worker's report, written to its locked row.
     *
     * @param \stdClass $worker The row.
     * @param int $attemptid The attempt being played, or 0.
     * @param string $state working, idle or stopping.
     * @return bool true.
     */
    protected static function report_locked(\stdClass $worker, int $attemptid, string $state): bool {
        global $DB;

        $now = time();
        $DB->update_record('local_catquizlab_worker', (object) [
            'id'             => $worker->id,
            // A worker reporting that it is stopping is not a worker running.
            // Recording it as RUNNING left a finished process showing as idle
            // and live, its slot apparently taken — so the next start could be
            // refused with all-slots-busy by a process that had already exited.
            'status'         => $state === 'stopping' || $state === 'stopped'
                ? self::STATUS_STOPPED
                : self::STATUS_RUNNING,
            'workerstate'    => $state,
            // Nothing is being played by a worker on its way out.
            'currentattempt' => in_array($state, ['stopping', 'stopped'], true)
                ? 0
                : max(0, $attemptid),
            'heartbeat'      => $now,
            'timemodified'   => $now,
        ]);

        return true;
    }

    /**
     * Whether somebody has asked this worker to stop.
     *
     * @param string $workerid The instance.
     * @return bool
     */
    public static function stop_requested(string $workerid): bool {
        global $DB;

        return (int) $DB->get_field(
            'local_catquizlab_worker',
            'stoprequested',
            ['workerid' => $workerid]
        ) > 0;
    }

    /**
     * Ask a worker to finish its attempt and exit.
     *
     * Not a kill: the worker is in the middle of playing an attempt through a
     * browser, and ending the process there leaves a claim with nobody to
     * finish it — the state the leases exist to prevent. It reads this at its
     * next heartbeat.
     *
     * @param string $workerid The instance.
     * @return bool Whether the request was recorded.
     */
    public static function request_stop(string $workerid): bool {
        global $DB;

        $worker = $DB->get_record('local_catquizlab_worker', ['workerid' => $workerid]);
        if (!$worker) {
            return false;
        }

        $DB->set_field('local_catquizlab_worker', 'stoprequested', time(), ['id' => $worker->id]);

        return true;
    }

    /**
     * Release a slot when a worker finishes on its own terms.
     *
     * @param string $workerid The instance.
     * @param string $error The reason, when it stopped because of one.
     * @param string|null $generation Only this process's slot (#184): a launcher releasing the slot of a process that never
     *     reported does not release a process that registered under the same id meanwhile. null for any.
     * @return void
     */
    public static function release(string $workerid, string $error = '', ?string $generation = null): void {
        global $DB;

        self::fenced($workerid, $generation, static function (\stdClass $worker) use ($DB, $error): bool {
            $now = time();
            $DB->update_record('local_catquizlab_worker', (object) [
                'id'           => $worker->id,
                'status'       => $error !== '' ? self::STATUS_CRASHED : self::STATUS_STOPPED,
                // Its own end, or the launcher's for a process that never reported: an end (ended()).
                'workerstate'  => 'stopped:released',
                'lasterror'    => $error !== '' ? $error : null,
                'currentattempt' => 0,
                'heartbeat'    => $now,
                'timemodified' => $now,
            ]);

            return true;
        });
    }

    /**
     * Mark workers that stopped reporting, and free what they held.
     *
     * @return array{workers: int, attempts: int} What was recovered.
     */
    public static function reap(): array {
        global $DB;

        $now = time();
        // A worker whose process is gone, whatever its heartbeat says. Waiting
        // out the five-minute timeout meant a crashed worker held the only
        // slot while the page reported "1 worker running" and the tick answered
        // "all-slots-busy" — both true of the row, neither true of the machine.
        self::reap_dead_processes();

        $cutoff = $now - self::HEARTBEAT_TIMEOUT;

        [$insql, $params] = $DB->get_in_or_equal(
            [self::STATUS_STARTING, self::STATUS_RUNNING],
            SQL_PARAMS_NAMED,
            'st'
        );
        $params['cutoff'] = $cutoff;

        $dead = $DB->get_records_select(
            'local_catquizlab_worker',
            'status ' . $insql . ' AND heartbeat < :cutoff',
            $params,
            '',
            'id, workerid, heartbeat, slot, timestarted, generation'
        );

        $attempts = 0;
        $factory = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim');
        foreach ($dead as $worker) {
            if (isset(self::$faults['afterread'])) {
                (self::$faults['afterread'])($worker);
            }
            // Under the claim lock (re-audit 11.12.2026, #184): the executions this process holds, read as an exact set,
            // and its row marked crashed in the same section — only the row as read, of the same generation. A
            // registration or claim cannot come between the two; a process that registered again under the same worker
            // id since is not marked, and nothing of it is released. Busy lock: the next tick tries again.
            $lock = $factory->get_lock('claim', 5);
            if (!$lock) {
                continue;
            }
            try {
                $held = attempt_scheduler::held_leases((string) $worker->workerid);
                $DB->execute(
                    "UPDATE {local_catquizlab_worker}
                        SET status = :crashed, workerstate = :lost, lasterror = :error, currentattempt = 0,
                        timemodified = :now
                      WHERE id = :id AND COALESCE(heartbeat, 0) = :heartbeat AND timestarted = :started
                            AND COALESCE(generation, '') = :generation AND status IN (:starting, :running)",
                    ['crashed' => self::STATUS_CRASHED, 'lost' => self::STATE_LOST,
                        'error' => get_string('worker:heartbeatlost', 'local_catquizlab', self::HEARTBEAT_TIMEOUT),
                        'now' => $now, 'id' => $worker->id, 'heartbeat' => (int) $worker->heartbeat,
                        'started' => (int) $worker->timestarted, 'generation' => (string) ($worker->generation ?? ''),
                        'starting' => self::STATUS_STARTING, 'running' => self::STATUS_RUNNING]
                );
                $row = $DB->get_record(
                    'local_catquizlab_worker',
                    ['id' => $worker->id],
                    'id, status, heartbeat, timestarted, generation'
                );
            } finally {
                $lock->release();
            }
            if (
                !$row || (int) $row->status !== self::STATUS_CRASHED || (int) $row->heartbeat !== (int) $worker->heartbeat
                || (int) $row->timestarted !== (int) $worker->timestarted
                || (string) ($row->generation ?? '') !== (string) ($worker->generation ?? '')
            ) {
                continue;
            }

            // Whatever it was holding goes back into the queue: exactly the executions read under the lock, each only
            // while the same execution of this worker id still holds it (no time heuristic).
            $released = attempt_scheduler::release_held((string) $worker->workerid, $held);
            $attempts += $released;
            run_log::record(0, run_log::WORKER_REAPED, ['workerid' => (string) $worker->workerid, 'slot' => (int) $worker->slot,
                'process' => (int) $worker->timestarted, 'generation' => self::fingerprint((string) ($worker->generation ?? '')),
                'why' => 'heartbeat', 'heartbeatage' => $now - (int) $worker->heartbeat,
                'limit' => self::HEARTBEAT_TIMEOUT, 'leases' => $released]);
        }

        // A stopped or crashed worker plays nothing. Rows that stopped before 0.7.69 kept the sitting they last held
        // (#124: six crashed workers on CLARA, no sitting running anywhere); the interface read them as working.
        [$stoppedsql, $stoppedparams] = $DB->get_in_or_equal(
            [self::STATUS_STOPPED, self::STATUS_CRASHED],
            SQL_PARAMS_NAMED,
            'gone'
        );
        $DB->set_field_select(
            'local_catquizlab_worker',
            'currentattempt',
            0,
            'status ' . $stoppedsql . ' AND currentattempt <> 0',
            $stoppedparams
        );

        return ['workers' => count($dead), 'attempts' => $attempts];
    }

    /**
     * The live workers, for the interface and for capacity decisions.
     *
     * @return array[] One entry per worker, most recently active first.
     */
    /**
     * A worker state in words.
     *
     * @param int $status One of the STATUS_ constants.
     * @return string
     */
    public static function status_label(int $status): string {
        $keys = [
            self::STATUS_STARTING => 'worker:statestarting',
            self::STATUS_RUNNING  => 'worker:staterunning',
            self::STATUS_STOPPED  => 'worker:statestopped',
            self::STATUS_CRASHED  => 'worker:statecrashed',
        ];

        return get_string($keys[$status] ?? 'worker:stateunknown', 'local_catquizlab');
    }

    /**
     * Every worker the registry knows, newest first.
     *
     * Not only the live ones. A central operations view that shows live
     * workers only cannot answer "what happened to the worker that was
     * running my experiment": a crash and an orderly stop look identical from
     * there, namely absent.
     *
     * @param int $limit How many to return.
     * @return \stdClass[]
     */
    public static function recent(int $limit = 20): array {
        global $DB;

        return array_values($DB->get_records(
            'local_catquizlab_worker',
            null,
            'timemodified DESC, id DESC',
            '*',
            0,
            $limit
        ));
    }

    /**
     * The workers that are reporting in and doing work.
     *
     * @return \stdClass[]
     */
    public static function live(): array {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal(
            [self::STATUS_STARTING, self::STATUS_RUNNING],
            SQL_PARAMS_NAMED,
            'st'
        );
        $params['cutoff'] = time() - self::HEARTBEAT_TIMEOUT;

        return array_values($DB->get_records_select(
            'local_catquizlab_worker',
            'status ' . $insql . ' AND heartbeat >= :cutoff',
            $params,
            'heartbeat DESC'
        ));
    }

    /**
     * When the last worker still coming up is planned to begin (#120).
     *
     * A second press of "start workers", or the pipeline's next tick, continues
     * the stagger after the workers already waiting rather than beside them.
     *
     * @return int Unix time, or 0 where no live worker has a planned start.
     */
    public static function last_planned_start(): int {
        $latest = 0;
        foreach (self::live() as $worker) {
            $latest = max($latest, (int) ($worker->startsat ?? 0));
        }

        return $latest;
    }

    /**
     * The starts still planned: of live workers that have not begun (#184).
     *
     * @param int|null $now The clock (a test clock, R2 #184 DoD01).
     * @return int[] Unix times.
     */
    public static function planned_starts(?int $now = null): array {
        $now = $now ?? time();
        $out = [];
        foreach (self::live() as $worker) {
            // A worker asked to stop before it began will not begin: its window is free (R2, #184 AK03).
            if (
                (int) ($worker->startsat ?? 0) > $now && (int) ($worker->currentattempt ?? 0) === 0
                    && (int) ($worker->stoprequested ?? 0) === 0
            ) {
                $out[] = (int) $worker->startsat;
            }
        }

        return $out;
    }

    /**
     * Note when a worker will begin to claim work (#120).
     *
     * @param string $workerid The instance.
     * @param int $startsat Unix time; 0 for at once.
     * @return void
     */
    public static function plan_start(string $workerid, int $startsat): void {
        global $DB;

        $DB->set_field('local_catquizlab_worker', 'startsat', max(0, $startsat), ['workerid' => $workerid]);
    }

    /**
     * How long a worker still waits for its staggered start (#120).
     *
     * @param \stdClass $worker A registry row.
     * @param int|null $now The time to measure from; now by default.
     * @return int Seconds; 0 once it has begun, or where it is not live.
     */
    public static function waits_for(\stdClass $worker, ?int $now = null): int {
        $now = $now ?? time();
        if (!in_array((int) $worker->status, [self::STATUS_STARTING, self::STATUS_RUNNING], true)) {
            return 0;
        }
        if ((int) ($worker->currentattempt ?? 0) > 0 || (int) $worker->heartbeat < $now - self::HEARTBEAT_TIMEOUT) {
            return 0;
        }

        return max(0, (int) ($worker->startsat ?? 0) - $now);
    }

    /**
     * How many slots are free for the configured concurrency.
     *
     * @param int $concurrency The configured number of slots.
     * @return int[] The free slot numbers, lowest first.
     */
    public static function free_slots(int $concurrency): array {
        self::reap();

        $free = [];
        for ($slot = 1; $slot <= max(0, $concurrency); $slot++) {
            if (!self::slot_is_busy($slot)) {
                $free[] = $slot;
            }
        }

        return $free;
    }

    /**
     * A summary of the worker fleet, for the operations view.
     *
     * The states apart (order of 01.12.2026 §2.2, #184): playing (holds a sitting), waiting (its planned start ahead,
     * which the server holds), draining (asked to stop — above the limit too, note_change() asks it — finishing what it
     * plays), ready (may claim now), stale (registered as up but no heartbeat for HEARTBEAT_TIMEOUT: not counted as a
     * worker, not yet reaped) — and when the next waiting worker may claim, and the oldest heartbeat of the live ones.
     * Until 0.7.92 a stale row was counted with the crashed ones and the playing ones were not said apart. One read of
     * the registry, no configuration read.
     *
     * @param int|null $now The clock (default: now).
     * @return array{live: int, starting: int, waiting: int, crashed: int, stopped: int, jobsdone: int, lasterror: ?string,
     *     playing: int, ready: int, guardwaiting: int, draining: int, stale: int, nextadmission: int, heartbeatage: int,
     *     lastplanned: int, playingdraining: int, early: int, orphanleases: int, legacydraining: int, legacylost: int}
     */
    public static function summary(?int $now = null): array {
        global $DB;

        $rows = $DB->get_records('local_catquizlab_worker');
        $now = $now ?? time();
        $cutoff = $now - self::HEARTBEAT_TIMEOUT;
        // The limit in force, once: the same reading admission() decides by.
        $limit = worker_capacity::effective($now)['limit'];

        // Starting is counted separately from live so a caller can tell a
        // worker coming up from one already playing — the difference between a
        // planned rotation and a stall.
        $summary = [
            'live'      => 0,
            'starting'  => 0,
            // Up, but not yet claiming: the staggered start is still ahead (#120).
            'waiting'   => 0,
            'crashed'   => 0,
            'stopped'   => 0,
            'jobsdone'  => 0,
            'lasterror' => null,
            'playing'   => 0,
            'ready'     => 0,
            // Live, not playing, not asked to stop, start reached — but in a slot above a throttle of the load guard: it
            // waits for the guard (admission "guard"), it is not ready (#184 AK05, re-audit 08.12.2026).
            'guardwaiting' => 0,
            'draining'  => 0,
            'stale'     => 0,
            // Seconds until the next waiting worker may claim (0: none waiting); the oldest live heartbeat's age.
            'nextadmission' => 0,
            'heartbeatage' => 0,
            // The last planned start of a waiting worker (Unix time, 0: none) (#184 AK05).
            'lastplanned' => 0,
            // Overlaps said as such (R2, #184 AK03): of the playing, those asked to stop (they finish their sitting
            // first) and those that began before their planned start (a worker of before 0.7.93, CLARA 30.11.2026).
            'playingdraining' => 0,
            'early' => 0,
            // Sittings in play whose lease holder is no live worker: held by a process the registry no longer knows
            // (CLARA 30.11.2026: 18); the reaper or the lease's end hands them back.
            'orphanleases' => 0,
            // Registrations of before 2026122100 without a pid (#184 DoD04): live and left to end by themselves, and
            // lost ones whose slot stays refused until their end is proven (legacy_rows()).
            'legacydraining' => 0,
            'legacylost' => 0,
        ];
        foreach ($rows as $row) {
            $summary['jobsdone'] += (int) $row->jobsdone;
            $up = in_array((int) $row->status, [self::STATUS_STARTING, self::STATUS_RUNNING], true);
            $alive = $up && (int) $row->heartbeat >= $cutoff;

            if ($alive) {
                $summary['live']++;
                $summary['heartbeatage'] = max($summary['heartbeatage'], $now - (int) $row->heartbeat);

                if ((int) $row->status === self::STATUS_STARTING) {
                    $summary['starting']++;
                }
                // Each live worker in one state (R2, #184 AK03): playing, draining (asked to stop, not playing),
                // waiting for its start, or ready; the overlaps of the playing (asked to stop, begun early) counted apart.
                $wait = self::waits_for($row, $now);
                if ((int) ($row->currentattempt ?? 0) > 0) {
                    $summary['playing']++;
                    $summary['playingdraining'] += (int) ($row->stoprequested ?? 0) > 0 ? 1 : 0;
                    $summary['early'] += (int) ($row->startsat ?? 0) > $now ? 1 : 0;
                } else if ((int) ($row->stoprequested ?? 0) > 0) {
                    // Asked to stop — by a person, or by note_change() for a slot above the limit (#124).
                    $summary['draining']++;
                } else if ($wait > 0) {
                    $summary['waiting']++;
                    $summary['nextadmission'] = $summary['nextadmission'] === 0 ? $wait : min($summary['nextadmission'], $wait);
                    $summary['lastplanned'] = max($summary['lastplanned'], (int) ($row->startsat ?? 0));
                } else if ((int) $row->slot > $limit) {
                    $summary['guardwaiting']++;
                } else {
                    $summary['ready']++;
                }
            } else if ($up) {
                // Registered as up, no sign of life: not a worker any more, not reaped yet.
                $summary['stale']++;
                $summary['crashed']++;
            } else if ((int) $row->status === self::STATUS_STOPPED) {
                $summary['stopped']++;
            } else {
                $summary['crashed']++;
            }

            if (!empty($row->lasterror) && $summary['lasterror'] === null) {
                $summary['lasterror'] = (string) $row->lasterror;
            }
        }
        foreach (self::legacy_rows($now, $rows) as $legacy) {
            $summary[$legacy['state'] === 'draining' ? 'legacydraining' : 'legacylost']++;
        }
        $live = [];
        foreach ($rows as $row) {
            $up = in_array((int) $row->status, [self::STATUS_STARTING, self::STATUS_RUNNING], true);
            if ($up && (int) $row->heartbeat >= $cutoff) {
                $live[] = (string) $row->workerid;
            }
        }
        if ($live === []) {
            $summary['orphanleases'] = $DB->count_records_select(
                'local_catquizlab_attempt',
                'status = :running AND leaseowner IS NOT NULL',
                ['running' => attempt_scheduler::STATUS_RUNNING]
            );
        } else {
            [$insql, $params] = $DB->get_in_or_equal($live, SQL_PARAMS_NAMED, 'lw', false);
            $summary['orphanleases'] = $DB->count_records_select(
                'local_catquizlab_attempt',
                "status = :running AND leaseowner IS NOT NULL AND leaseowner {$insql}",
                $params + ['running' => attempt_scheduler::STATUS_RUNNING]
            );
        }

        return $summary;
    }

    /**
     * This machine's name, as the registry keeps it: null where the system does not say one.
     *
     * @return string|null
     */
    public static function host(): ?string {
        $host = gethostname();

        return $host === false || $host === '' ? null : $host;
    }
}
