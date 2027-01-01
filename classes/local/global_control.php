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
 * Global execution control (#194): pause, controlled stop and resume of all execution, the one global switch.
 *
 * The mode is one configuration value, {mode, seq, opid} — the fence row. It is not read as a cached value where work is
 * admitted: every admission of new work (a claim, the line's turn, a run's setup and its stages, the sittings' planning,
 * a worker's slot, the adoption of an unknown process, the runs of a sweep) calls admit() inside the very transaction
 * that writes the admission. admit() reads the row with a shared locking read (FOR SHARE / LOCK IN SHARE MODE); a change
 * of the mode takes the row with an exclusive locking read (FOR UPDATE) in its own transaction. Locking reads return the
 * latest committed version on MariaDB/MySQL and PostgreSQL alike (Moodle runs both at READ COMMITTED; a locking read does
 * not use an older snapshot), shared locks do not wait for each other, and an exclusive one waits for every admission
 * in flight and blocks new ones until it commits. So an admission either committed before the change — admitted, and
 * runs out at its safe boundary — or sees the change. No lock is held across setup, a browser start or the network.
 *
 * Modes:
 * - running: nothing held back;
 * - paused: no new work is admitted; sittings being played run to their end, a setup stops at its next stage
 *   boundary; collection, aggregation and exports go on. New experiment orders are accepted into the line, not carried
 *   out. Shown as "pausing" while sittings are being played;
 * - stopped: as paused, and every sitting being played is interrupted (stop()): its execution is fenced and the sitting
 *   goes back to the line — nothing is cancelled, no run, line entry or task changes, so the order of the line, experiments
 *   without runs, partly prepared ones, pending setups and runs held or stopped on their own are as they were. New start
 *   orders are refused. Shown as "stopping" while the stop's operation is open;
 * - resuming: still no admission; the operation hands the held work back (resume());
 * - blocked: the value cannot be read or is inconsistent: no admission (fail closed). A resume alone does not lift it —
 *   a stop establishes a known state first.
 *
 * Every pause, stop and resume is an operation: one row of local_catquizlab_globalop (the audit, pruned to the newest
 * HISTORY rows), carried out by the request and, should that process die, by its ad-hoc task global_operation —
 * serialised by the operation's lock, finished by a compare-and-set on its state. An operation of an older sequence
 * number never writes over a newer one.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class global_control {
    /** @var string The configuration key of the fence row. */
    public const CONFIG = 'globalcontrol';
    /** @var string Nothing held back. */
    public const RUNNING = 'running';
    /** @var string No new work; work being played runs out. */
    public const PAUSED = 'paused';
    /** @var string No new work; work being played is interrupted. */
    public const STOPPED = 'stopped';
    /** @var string A resume handing the held work back: still no admission. */
    public const RESUMING = 'resuming';
    /** @var string The value cannot be read or is inconsistent. */
    public const BLOCKED = 'blocked';
    /** @var string Shown while sittings are still being played under a pause. */
    public const PAUSING = 'pausing';
    /** @var string Shown while a stop's operation is open. */
    public const STOPPING = 'stopping';
    /** @var string The reason a stop gives the sittings it interrupts, in their history. */
    public const REASON = 'global_stop';
    /** @var int Operations kept in the audit table. */
    public const HISTORY = 500;
    /** @var int When a parked task is due: far beyond any run; a resume brings it forward (park()). */
    public const PARKED = 2000000000;
    /** @var int The version whose install and upgrade write the fence row: from it on, a missing row is damage. */
    public const INTRODUCED = 2026120902;
    /** @var string[] The modes a stored value may have. */
    protected const MODES = [self::RUNNING, self::PAUSED, self::STOPPED, self::RESUMING];

    /** @var \Closure|null Test hook inside an operation, after its first commit (crash and interleaving tests). */
    public static ?\Closure $afterfirstcommit = null;

    /** @var \Closure|null Test hook: called inside the first commit, the fence row locked and written (the race regression). */
    public static ?\Closure $beforefirstcommit = null;

    /**
     * The fence row as it is now (a plain read: the latest committed value at READ COMMITTED). Not an admission: where
     * work is admitted, admit() is called inside the admitting transaction.
     *
     * @return array{mode: string, seq: int, opid: int}
     */
    public static function state(): array {
        global $DB;

        return self::parse($DB->get_field('config_plugins', 'value', ['plugin' => 'local_catquizlab', 'name' => self::CONFIG]));
    }

    /**
     * The stored value, read and checked.
     *
     * @param mixed $raw The value, false when there is no row.
     * @return array{mode: string, seq: int, opid: int}
     */
    protected static function parse($raw): array {
        global $DB;

        if ($raw === false || $raw === null) {
            // No row. Only a site whose upgrade step has not run yet has none — nothing was ever held there. Once the
            // installed version includes the control (install and upgrade write the row), a missing row is a damaged
            // configuration: fail closed (re-audit 11.12.2026, #194).
            if ((int) get_config('local_catquizlab', 'version') >= self::INTRODUCED) {
                return ['mode' => self::BLOCKED, 'seq' => 0, 'opid' => 0];
            }

            return ['mode' => self::RUNNING, 'seq' => 0, 'opid' => 0];
        }
        $state = json_decode((string) $raw, true);
        $valid = is_array($state) && in_array($state['mode'] ?? null, self::MODES, true)
            && is_int($state['seq'] ?? null) && is_int($state['opid'] ?? null) && $state['seq'] >= 0 && $state['opid'] >= 0;
        if (!$valid) {
            return ['mode' => self::BLOCKED, 'seq' => is_array($state) ? (int) ($state['seq'] ?? 0) : 0, 'opid' => 0];
        }
        // A held mode names the operation that set it, of the same sequence number. One that is missing or of another
        // sequence is an inconsistent history: fail closed. Read only while something is held — the running site's
        // admission (every claim) costs no second query.
        if ($state['mode'] !== self::RUNNING) {
            $opseq = $state['opid'] > 0
                ? $DB->get_field('local_catquizlab_globalop', 'seq', ['id' => $state['opid']]) : false;
            if ($opseq === false || (int) $opseq !== $state['seq']) {
                return ['mode' => self::BLOCKED, 'seq' => $state['seq'], 'opid' => 0];
            }
        }

        return ['mode' => $state['mode'], 'seq' => $state['seq'], 'opid' => $state['opid']];
    }

    /**
     * The mode now: running, paused, stopped, resuming or blocked.
     *
     * @return string
     */
    public static function mode(): string {
        return self::state()['mode'];
    }

    /**
     * Whether new work may be admitted now — a hint for the interface and for early refusals; the binding answer is
     * admit()'s, in the admitting transaction.
     *
     * @return bool
     */
    public static function allows_new_work(): bool {
        return self::mode() === self::RUNNING;
    }

    /**
     * Whether a request to start an experiment is refused (stopped, resuming, blocked). A pause accepts it into the line.
     *
     * @return bool
     */
    public static function refuses_requests(): bool {
        return in_array(self::mode(), [self::STOPPED, self::RESUMING, self::BLOCKED], true);
    }

    /**
     * Why new work may not begin, as a short code; '' while it may.
     *
     * @param string|null $mode The mode, or null for the current one.
     * @return string global-paused, global-stopped, global-resuming, global-blocked or ''.
     */
    public static function hold_reason(?string $mode = null): string {
        $mode = $mode ?? self::mode();

        return $mode === self::RUNNING ? '' : 'global-' . $mode;
    }

    /**
     * The binding admission check (#194 AK05): inside the transaction that writes the admission, a shared locking read
     * of the fence row. Shared locks do not wait for one another, so admissions do not queue behind each other; a change
     * of the mode waits for the admissions in flight and every later one sees it.
     *
     * @return string '' when new work may be admitted; else the hold reason (global-paused, ...).
     */
    public static function admit(): string {
        return self::hold_reason(self::locked(false)['mode']);
    }

    /**
     * admit() in a transaction of its own, for a safe boundary of work admitted before (a setup's next stage): '' when
     * it may go on.
     *
     * @return string
     */
    public static function admits_now(): string {
        global $DB;

        // Inside a transaction already (a caller's, or the test suite's on PostgreSQL), the locking read belongs to it:
        // a delegated transaction would be the same one, and committing it after an inner rollback is not allowed.
        if ($DB->is_transaction_started()) {
            return self::admit();
        }
        $transaction = $DB->start_delegated_transaction();
        $hold = self::admit();
        $transaction->allow_commit();

        return $hold;
    }

    /**
     * The fence row read with a locking read, inside a transaction.
     *
     * @param bool $exclusive FOR UPDATE (a change of the mode) or shared (an admission).
     * @return array{mode: string, seq: int, opid: int}
     */
    protected static function locked(bool $exclusive): array {
        global $DB;

        if (!$DB->is_transaction_started()) {
            throw new \coding_exception('global_control: the fence row is read with a lock only inside a transaction');
        }
        $params = ['plugin' => 'local_catquizlab', 'name' => self::CONFIG];
        $sql = 'SELECT value FROM {config_plugins} WHERE plugin = :plugin AND name = :name';
        switch ($DB->get_dbfamily()) {
            case 'postgres':
                $sql .= $exclusive ? ' FOR UPDATE' : ' FOR SHARE';
                break;
            case 'mysql':
                $sql .= $exclusive ? ' FOR UPDATE' : ' LOCK IN SHARE MODE';
                break;
            default:
                // No portable locking read: an exclusive no-op update takes the row, a read follows.
                $DB->execute('UPDATE {config_plugins} SET value = value WHERE plugin = :plugin AND name = :name', $params);
        }

        return self::parse($DB->get_field_sql($sql, $params));
    }

    /**
     * Park a task that would begin new work while new work is not admitted (#194, no waiting cycle): a copy of it,
     * marked with a token of its own, is queued due at PARKED; resume() brings every parked copy forward in its own
     * commit. Parking is itself checked under the fence: in the same transaction, against the mode a resume changes —
     * a park and a resume cannot cross, a copy is never left parked behind a resume.
     *
     * @param \core\task\adhoc_task $task The task being executed.
     * @return bool Whether it was parked (the caller returns); false: work is admitted, the task does its work.
     */
    public static function park(\core\task\adhoc_task $task): bool {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $hold = self::admit();
        if ($hold === '') {
            $transaction->allow_commit();

            return false;
        }
        $data = (array) ($task->get_custom_data() ?? []);
        unset($data['globalparked']);
        // A stable key (re-audit 11.12.2026): the task's class, its order and the sequence number of the hold. The same
        // task run again — after a crash between this commit and its end — parks the same copy, which Moodle's own
        // check for an existing task finds: never a second one.
        $state = self::state();
        $data['globalparked'] = hash('sha256', get_class($task) . "\0" . json_encode($data) . "\0" . $state['seq']);
        $copy = clone $task;
        $copy->set_id(null);
        $copy->set_custom_data($data);
        $copy->set_next_run_time(self::PARKED);
        $copy->set_fail_delay(0);
        \core\task\manager::queue_adhoc_task($copy, true);
        $transaction->allow_commit();
        mtrace('local_catquizlab: ' . get_class($task) . ' parked (' . $hold . '); a resume carries it out.');

        return true;
    }

    /**
     * Whether a task may end without doing anything while new work is not admitted, its intent being kept elsewhere: a
     * worker dispatch (the resume asks for workers again) — never one that carries an order.
     *
     * @return bool Whether to return.
     */
    public static function idle(): bool {
        return !self::allows_new_work();
    }

    /**
     * Whether the destructive maintenance actions (drop stuck tasks, clear the worker registry) may run now (#194): only
     * while all execution is stopped, the stop's operation is done, no sitting is being played and no interruption is
     * still unconfirmed within its request bound. '' when they may; else why not.
     *
     * @return string
     */
    public static function maintenance_allowed(): string {
        return self::maintenance_check(self::state());
    }

    /**
     * Carry out a destructive maintenance action in one boundary with its admission (re-audit 11.12.2026): the fence
     * row held exclusively for the whole action, so a resume — which takes the same row exclusively — cannot commit
     * between the check and the change. The caller takes any Moodle lock it needs before (lock order: claim lock, then
     * the fence row, as a claim does).
     *
     * @param \Closure $action What to do; returns its result array.
     * @return array<string, mixed> The action's result, or ['refused' => why].
     */
    public static function maintenance(\Closure $action): array {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $why = self::maintenance_check(self::locked(true));
        if ($why !== '') {
            $transaction->allow_commit();

            return ['refused' => $why];
        }
        $result = $action();
        $transaction->allow_commit();

        return $result;
    }

    /**
     * maintenance_allowed() for a state already read.
     *
     * @param mixed[] $state The fence row as state() reads it: mode, seq, opid.
     * @return string '' or why not.
     */
    protected static function maintenance_check(array $state): string {
        global $DB;

        if ($state['mode'] !== self::STOPPED) {
            return 'not-stopped';
        }
        $opstate = '';
        if ($state['opid'] > 0) {
            $opstate = (string) $DB->get_field('local_catquizlab_globalop', 'state', ['id' => $state['opid']]);
        }
        if ($opstate === 'open') {
            return 'stop-open';
        }
        if ($DB->record_exists('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_RUNNING])) {
            return 'playing';
        }
        if (self::quiet($state['seq'])['requested'] > 0) {
            return 'not-quiet';
        }

        return '';
    }

    /**
     * What the control sees now: mode, phase, the open operation and the work it concerns.
     *
     * @return array{mode: string, phase: string, seq: int, op: ?\stdClass, playing: int, queued: int,
     *     interrupted: array<string, int>, recent: \stdClass[]}
     */
    public static function overview(): array {
        global $DB;

        $state = self::state();
        $op = $state['opid'] > 0 ? ($DB->get_record('local_catquizlab_globalop', ['id' => $state['opid']]) ?: null) : null;
        $playing = $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_RUNNING]);
        $queued = $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_QUEUED]);
        $phase = $state['mode'];
        $interrupted = $state['mode'] === self::STOPPED || $state['mode'] === self::RESUMING ? self::quiet($state['seq']) : [];
        if ($state['mode'] === self::PAUSED && $playing > 0) {
            $phase = self::PAUSING;
        } else if (
            $state['mode'] === self::STOPPED
            && ($op === null || $op->state === 'open' || ($interrupted['requested'] ?? 0) > 0
                || ($interrupted['unsettled'] ?? 0) > 0)
        ) {
            // Stopped means confirmed quiet (re-audit 11.12.2026): while an interrupted execution's end is not confirmed
            // — its own fenced report or its process found gone — the stop is still under way, whatever the time.
            $phase = self::STOPPING;
        }

        return ['mode' => $state['mode'], 'phase' => $phase, 'seq' => $state['seq'], 'op' => $op, 'playing' => $playing,
            'queued' => $queued, 'interrupted' => $interrupted,
            'recent' => array_values($DB->get_records('local_catquizlab_globalop', null, 'id DESC', '*', 0, 5))];
    }

    /**
     * What a stop would do, before it is done (#194 AK03).
     *
     * @return array{experiments: int, runs: int, running: int, queued: int, workers: int, tasks: int}
     */
    public static function stop_preview(): array {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal([execution_queue::WAITING, execution_queue::RUNNING], SQL_PARAMS_NAMED, 'q');
        $experiments = $DB->count_records_select('local_catquizlab_execqueue', 'state ' . $insql, $params);
        $running = $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_RUNNING]);
        $queued = $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_QUEUED]);
        $workers = (int) $DB->count_records_sql(
            'SELECT COUNT(DISTINCT leaseowner) FROM {local_catquizlab_attempt} WHERE status = :running AND leaseowner IS NOT NULL',
            ['running' => attempt_scheduler::STATUS_RUNNING]
        );
        [$cls, $cparams] = $DB->get_in_or_equal(self::HELD_TASKS, SQL_PARAMS_NAMED, 'c');
        $tasks = $DB->count_records_select('task_adhoc', 'classname ' . $cls, $cparams);
        $live = ['s' => registry::STATUS_SCHEDULED, 'r' => registry::STATUS_READY, 'p' => registry::STATUS_RUNNING];
        $runs = $DB->count_records_select('local_catquizlab_run', 'status IN (:s, :r, :p)', $live);

        return ['experiments' => $experiments, 'runs' => $runs, 'running' => $running, 'queued' => $queued,
            'workers' => $workers, 'tasks' => $tasks];
    }

    /** @var string[] The tasks a pause or stop holds back (parked when they start; brought forward by a resume). */
    public const HELD_TASKS = [
        '\\local_catquizlab\\task\\prepare_experiment',
        '\\local_catquizlab\\task\\orchestrate_run',
        '\\local_catquizlab\\task\\schedule_attempts',
        '\\local_catquizlab\\task\\work_packet',
    ];

    /**
     * Pause all execution.
     *
     * @param int $userid The operator.
     * @param string $reason Why.
     * @return array{changed: bool, mode: string, reason: string, opid: int}
     */
    public static function pause(int $userid, string $reason = ''): array {
        return self::begin('pause', $userid, $reason);
    }

    /**
     * Stop all execution: no admission from its first commit on, then every sitting being played interrupted.
     * Idempotent: a stop while one is open carries that one on.
     *
     * @param int $userid The operator.
     * @param string $reason Why.
     * @return array{changed: bool, mode: string, reason: string, opid: int, result?: array<string, mixed>}
     */
    public static function stop(int $userid, string $reason = ''): array {
        $begun = self::begin('stop', $userid, $reason);
        if ($begun['opid'] > 0) {
            $begun['result'] = self::carry_out($begun['opid'], false);
        }

        return $begun;
    }

    /**
     * Resume all execution, explicitly: first "resuming" (still no admission), then — in one commit with the mode
     * running — every parked task brought forward, every scheduled run's setup handoff made sure of, and the line and
     * the workers asked for through a queued task (durable: a process dying after that commit loses no handoff).
     *
     * Refused from blocked (a stop establishes a known state first) and while a stop's interruptions are not settled.
     *
     * @param int $userid The operator.
     * @param string $reason Why.
     * @return array{changed: bool, mode: string, reason: string, opid: int, result?: array<string, mixed>}
     */
    public static function resume(int $userid, string $reason = ''): array {
        $begun = self::begin('resume', $userid, $reason);
        if ($begun['opid'] > 0) {
            $begun['result'] = self::carry_out($begun['opid'], false);
        }

        return $begun;
    }

    /**
     * The first commit of an operation: the mode, under the exclusive lock of the fence row, with the operation's row
     * and its task (the durable handoff). A pause is complete with it.
     *
     * @param string $kind pause, stop or resume.
     * @param int $userid The operator.
     * @param string $reason Why.
     * @return array{changed: bool, mode: string, reason: string, opid: int}
     */
    protected static function begin(string $kind, int $userid, string $reason): array {
        global $DB;

        $reason = \core_text::substr(trim($reason), 0, 255);
        $transaction = $DB->start_delegated_transaction();
        $state = self::locked(true);
        $open = $state['opid'] > 0 ? $DB->get_record('local_catquizlab_globalop', ['id' => $state['opid']]) : false;
        $isopen = $open && $open->state === 'open';
        $refuse = static function (string $why) use ($transaction, $state): array {
            $transaction->allow_commit();

            return ['changed' => false, 'mode' => $state['mode'], 'reason' => $why, 'opid' => 0];
        };
        switch ($kind) {
            case 'pause':
                if ($state['mode'] === self::PAUSED) {
                    return $refuse('unchanged');
                }
                if ($state['mode'] !== self::RUNNING) {
                    return $refuse(self::hold_reason($state['mode']));
                }
                $to = self::PAUSED;
                break;
            case 'stop':
                if ($state['mode'] === self::STOPPED && $isopen && $open->kind === 'stop') {
                    // The stop in force, interrupted half way: carried on, not begun again.
                    $transaction->allow_commit();

                    return ['changed' => false, 'mode' => self::STOPPED, 'reason' => 'continued', 'opid' => (int) $open->id];
                }
                if ($state['mode'] === self::STOPPED) {
                    return $refuse('unchanged');
                }
                $to = self::STOPPED;
                break;
            case 'resume':
                if ($state['mode'] === self::RESUMING && $isopen && $open->kind === 'resume') {
                    $transaction->allow_commit();

                    return ['changed' => false, 'mode' => self::RESUMING, 'reason' => 'continued', 'opid' => (int) $open->id];
                }
                if ($state['mode'] === self::RUNNING) {
                    return $refuse('unchanged');
                }
                if ($state['mode'] === self::BLOCKED) {
                    // An unknown or inconsistent history is not declared harmless by a resume: a stop first.
                    return $refuse('global-blocked');
                }
                if ($state['mode'] === self::STOPPED) {
                    if ($isopen) {
                        return $refuse('stop-open');
                    }
                    $quiet = self::quiet($state['seq']);
                    if ($quiet['requested'] > 0) {
                        return $refuse('not-quiet');
                    }
                    if ($quiet['unsettled'] > 0) {
                        // Past the request bound without evidence of its end: time is no proof that an older request
                        // has finished (re-audit 11.12.2026). Blocked until the process is found gone — the
                        // maintenance action "stop the workers" settles it — or its report arrives.
                        return $refuse('unsettled');
                    }
                }
                $to = self::RESUMING;
                break;
            default:
                throw new \coding_exception('global_control: unknown operation ' . $kind);
        }
        if ($isopen) {
            // A newer operation supersedes an open one of an older number; that one's process finds it so and stops.
            $DB->set_field('local_catquizlab_globalop', 'state', 'superseded', ['id' => $open->id, 'state' => 'open']);
        }
        $seq = $state['seq'] + 1;
        $opid = (int) $DB->insert_record('local_catquizlab_globalop', (object) [
            'seq' => $seq, 'kind' => $kind, 'state' => $kind === 'pause' ? 'done' : 'open', 'userid' => $userid,
            'reason' => $reason, 'result' => json_encode(['from' => $state['mode']]), 'timecreated' => time(),
            'timefinished' => $kind === 'pause' ? time() : 0,
        ]);
        self::write(['mode' => $to, 'seq' => $seq, 'opid' => $opid]);
        if ($kind !== 'pause') {
            $task = new \local_catquizlab\task\global_operation();
            $task->set_custom_data(['opid' => $opid]);
            \core\task\manager::queue_adhoc_task($task, false);
        }
        if (self::$beforefirstcommit !== null) {
            (self::$beforefirstcommit)($opid);
        }
        $transaction->allow_commit();
        self::after_commit($opid, $kind, $userid, $reason, ['from' => $state['mode'], 'seq' => $seq]);
        if (self::$afterfirstcommit !== null) {
            (self::$afterfirstcommit)($opid);
        }

        return ['changed' => true, 'mode' => $to, 'reason' => '', 'opid' => $kind === 'pause' ? 0 : $opid];
    }

    /**
     * Carry out an open operation, once at a time: by its request, or by its task when the request did not finish it.
     *
     * @param int $opid The operation.
     * @param bool $task Called by the task: a lock not had is retried by Moodle (an exception), not given up.
     * @return array<string, mixed> What it did; 'busy' when another process is at it.
     */
    public static function carry_out(int $opid, bool $task): array {
        global $DB;

        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_globalop')->get_lock('op' . $opid, $task ? 5 : 0);
        if (!$lock) {
            if ($task) {
                throw new \moodle_exception('global:busy', 'local_catquizlab');
            }

            return ['state' => 'busy'];
        }
        try {
            $op = $DB->get_record('local_catquizlab_globalop', ['id' => $opid]);
            if (!$op || $op->state !== 'open') {
                return ['state' => $op ? (string) $op->state : 'missing'];
            }
            if ($op->kind === 'stop') {
                return self::finish_stop($op);
            }
            if ($op->kind === 'resume') {
                return self::finish_resume($op);
            }

            return ['state' => 'unknown'];
        } finally {
            $lock->release();
        }
    }

    /**
     * The stop's second part: every sitting being played interrupted — under its sitting's lock, by a compare-and-set on
     * exactly the execution that held it, back to the line with its engine attempt and its answers; then the operation
     * done (a compare-and-set on its state and the fence row's operation).
     *
     * @param \stdClass $op The operation.
     * @return array<string, mixed>
     */
    protected static function finish_stop(\stdClass $op): array {
        global $DB;

        $interrupted = 0;
        $busy = 0;
        $runningnow = ['status' => attempt_scheduler::STATUS_RUNNING];
        $rows = $DB->get_records('local_catquizlab_attempt', $runningnow, 'id ASC', 'id, executionid, leaseowner');
        foreach ($rows as $row) {
            [$had, $done] = sitting_lock::run((int) $row->id, 5, static fn(): bool => self::interrupt($row, (int) $op->seq));
            if (!$had) {
                $busy++;
            } else if ($done) {
                $interrupted++;
            }
        }
        $result = ['interrupted' => $interrupted, 'busy' => $busy];
        if ($busy > 0) {
            // A sitting whose lock another process held: the operation stays open, its task tries again.
            $DB->set_field('local_catquizlab_globalop', 'error', 'busy:' . $busy, ['id' => $op->id]);

            return ['state' => 'open'] + $result;
        }
        self::close($op, $result);

        return ['state' => 'done'] + $result;
    }

    /**
     * Interrupt one sitting's execution, under its lock: only if exactly the execution read still holds it.
     *
     * @param \stdClass $row id, executionid, leaseowner as read.
     * @param int $seq The stop's sequence number.
     * @return bool Whether it was interrupted.
     */
    protected static function interrupt(\stdClass $row, int $seq): bool {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $now = $DB->get_record('local_catquizlab_attempt', ['id' => $row->id], 'id, status, executionid, leaseowner');
        $same = $now && (int) $now->status === attempt_scheduler::STATUS_RUNNING
            && (int) $now->executionid === (int) $row->executionid
            && (string) $now->leaseowner === (string) $row->leaseowner;
        if (!$same) {
            // Ended, reported or taken by another execution meanwhile: not this stop's to change.
            $transaction->allow_commit();

            return false;
        }
        $generation = $row->leaseowner !== null
            ? (string) ($DB->get_field('local_catquizlab_worker', 'generation', ['workerid' => $row->leaseowner]) ?: '') : '';
        $DB->update_record('local_catquizlab_attempt', (object) [
            'id' => $row->id, 'status' => attempt_scheduler::STATUS_QUEUED, 'leaseowner' => null, 'leaseexpires' => 0,
            'nextruntime' => 0, 'lasterror' => '[global:interrupted] ' . self::REASON, 'timemodified' => time(),
        ]);
        run_revision::bump_attempts((int) $row->id);
        attempt_history::record((int) $row->id, attempt_history::INTERRUPTED, [
            'workerid' => $row->leaseowner, 'executionid' => (int) $row->executionid, 'reasoncode' => self::REASON,
            'detail' => get_string('history:globalinterrupted', 'local_catquizlab'),
            'extra' => ['global' => ['seq' => $seq, 'generation' => worker_registry::fingerprint($generation)]],
        ]);
        $transaction->allow_commit();

        return true;
    }

    /**
     * The interruptions of a stop and how far each has settled (#194, actual quiet):
     * - requested: the execution was fenced; nothing has confirmed it ended, and a request it began may still commit;
     * - confirmed: its own report arrived after the interruption (fenced, not applied), or its process was found gone;
     * - reconciled: the sitting was taken up again — only through the host reconciliation at its claim.
     *
     * None of these proves that a server-side request the execution began has finished: an unsettled one stays
     * "requested", and a sitting of it is handed out again only through host_reconciliation (job_claim), never before.
     * A resume waits for none to be "requested" that is younger than its execution's request bound; older ones remain
     * marked and go through the same reconciliation.
     *
     * @param int $seq The stop's sequence number.
     * @return array{interrupted: int, requested: int, confirmed: int, unsettled: int}
     */
    public static function quiet(int $seq): array {
        global $DB;

        $out = ['interrupted' => 0, 'requested' => 0, 'confirmed' => 0, 'unsettled' => 0];
        $where = ['o' => attempt_history::INTERRUPTED, 'r' => self::REASON];
        $fields = 'id, attemptid, executionid, workerid, diagnosis, timecreated';
        $select = 'outcome = :o AND reasoncode = :r';
        $rows = $DB->get_records_select('local_catquizlab_attemptlog', $select, $where, 'id ASC', $fields);
        $now = time();
        foreach ($rows as $row) {
            $diag = json_decode((string) $row->diagnosis, true) ?: [];
            if ((int) ($diag['global']['seq'] ?? 0) !== $seq) {
                continue;
            }
            $out['interrupted']++;
            if (self::confirmed($row, (string) ($diag['global']['generation'] ?? ''))) {
                $out['confirmed']++;
            } else if ($now - (int) $row->timecreated < self::REQUEST_BOUND) {
                $out['requested']++;
            } else {
                $out['unsettled']++;
            }
        }

        return $out;
    }

    /** @var string[] The reason codes of a stale history row that confirm an execution ended (#194 AK01). */
    public const ENDING_STALE = ['report_fenced', 'worker_gone'];

    /** @var int Seconds an answer request begun before an interruption can take, as the worker bounds it (2 × NAV_TIMEOUT + 5 s, worker/run_attempt.js), with a margin. */
    public const REQUEST_BOUND = 120;

    /**
     * Whether the end of an interrupted execution is confirmed: its own report (fenced) after the interruption, or its
     * process found gone (registry: crashed or stopped, the same generation).
     *
     * @param \stdClass $row The interruption's history row.
     * @param string $generation The fingerprint of the generation that held it.
     * @return bool
     */
    protected static function confirmed(\stdClass $row, string $generation): bool {
        global $DB;

        // Only a stale row that says the execution ended (re-audit 16.12.2026, #194 AK01): its own completion report,
        // fenced (report_fenced), or an end kept by the purger (worker_gone). A fenced bind (bind_fenced) is the
        // execution starting something, and a stale row without a reason says nothing about its end.
        [$rsql, $rparams] = $DB->get_in_or_equal(self::ENDING_STALE, SQL_PARAMS_NAMED, 'rc');
        $later = ['a' => $row->attemptid, 'e' => $row->executionid, 'o' => attempt_history::STALE, 'id' => $row->id]
            + $rparams;
        $select = "attemptid = :a AND executionid = :e AND outcome = :o AND id > :id AND reasoncode {$rsql}";
        if ($DB->record_exists_select('local_catquizlab_attemptlog', $select, $later)) {
            return true;
        }
        if ((string) $row->workerid === '' || $generation === '') {
            return false;
        }
        $worker = $DB->get_record(
            'local_catquizlab_worker',
            ['workerid' => $row->workerid],
            'status, workerstate, generation, timemodified'
        );

        // The registry's end, as the purger reads it (worker_registry::ended()): a row the heartbeat reaper marked
        // crashed is no end — the process may still run. An end seen of this very generation is final, also one seen
        // before the stop (E2E of 16.12.2026: a worker ended by its fatal error before the stop left its sitting playing
        // until the lease ran out, and the stop counted it unsettled for good — no resume). A generation is never
        // given again, so its seen end cannot be undone by a later process.
        return $worker && worker_registry::fingerprint((string) $worker->generation) === $generation
            && worker_registry::ended($worker);
    }

    /**
     * Keep the confirmation a gone worker's row carries before the row goes (re-audit 11.12.2026, #194): for every
     * execution of this worker a stop interrupted and nobody confirmed yet, a history row that says it ended (its
     * process found gone). Without it, removing the row would turn a confirmed end back into an unanswered one.
     * Called only for a row whose process is confirmed gone (stopped or crashed, of the generation the stop named).
     *
     * @param string $workerid The worker whose row is about to be removed.
     * @return int Confirmations written.
     */
    public static function keep_confirmations(string $workerid): int {
        global $DB;

        $rows = $DB->get_records_select(
            'local_catquizlab_attemptlog',
            'workerid = :w AND outcome = :i AND reasoncode IN (:r, :s)',
            ['w' => $workerid, 'i' => attempt_history::INTERRUPTED, 'r' => self::REASON, 's' => sitting_control::REASON],
            'id',
            'id, attemptid, executionid, workerid, diagnosis, timecreated'
        );
        $written = 0;
        foreach ($rows as $row) {
            $diag = json_decode((string) $row->diagnosis, true) ?: [];
            $generation = (string) ($diag['global']['generation'] ?? '');
            // Kept already only where a later row says the execution ended (re-audit rev2 16.12.2026, #194 AK01): a
            // fenced bind or a stale row without a reason is no end, and skipping for it lost the only proof with the
            // worker's row — the resume stayed refused for good after maintenance.
            [$rsql, $rparams] = $DB->get_in_or_equal(self::ENDING_STALE, SQL_PARAMS_NAMED, 'kc');
            $later = ['a' => $row->attemptid, 'e' => $row->executionid, 'o' => attempt_history::STALE, 'id' => $row->id]
                + $rparams;
            if (
                $DB->record_exists_select(
                    'local_catquizlab_attemptlog',
                    "attemptid = :a AND executionid = :e AND outcome = :o AND id > :id AND reasoncode {$rsql}",
                    $later
                )
            ) {
                continue;
            }
            if (!self::confirmed($row, $generation)) {
                continue;
            }
            attempt_history::record((int) $row->attemptid, attempt_history::STALE, [
                'executionid' => (int) $row->executionid,
                'workerid'    => $workerid,
                'reasoncode'  => 'worker_gone',
                'detail'      => 'process found gone; its row removed by maintenance',
            ]);
            $written++;
        }

        return $written;
    }

    /**
     * Whether the end of the execution a stop interrupted for this sitting is confirmed (its fenced report, or its
     * process found gone): only then may the sitting be handed out again (re-audit 11.12.2026, #194).
     *
     * @param int $attemptid The sitting.
     * @return bool True also when it was not interrupted.
     */
    public static function settled(int $attemptid): bool {
        global $DB;

        // Interrupted by the stop of everything, or by a person who stopped this one sitting: the same fence.
        $params = ['a' => $attemptid, 'i' => attempt_history::INTERRUPTED, 'r' => self::REASON, 's' => sitting_control::REASON];
        $rows = $DB->get_records_select(
            'local_catquizlab_attemptlog',
            'attemptid = :a AND outcome = :i AND reasoncode IN (:r, :s)',
            $params,
            'id DESC',
            'id, attemptid, executionid, workerid, diagnosis, timecreated',
            0,
            1
        );
        if ($rows === []) {
            return true;
        }
        $row = reset($rows);
        $diag = json_decode((string) $row->diagnosis, true) ?: [];

        return self::confirmed($row, (string) ($diag['global']['generation'] ?? ''));
    }

    /**
     * Whether a sitting was interrupted by a stop and not taken up again since: its next claim goes through the host
     * reconciliation first (job_claim), whatever the stop's state.
     *
     * @param int $attemptid The sitting.
     * @return bool
     */
    public static function interrupted(int $attemptid): bool {
        global $DB;

        $params = ['a' => $attemptid, 'i' => attempt_history::INTERRUPTED, 's' => attempt_history::STARTED];
        $select = 'attemptid = :a AND outcome IN (:i, :s)';
        $last = $DB->get_records_select('local_catquizlab_attemptlog', $select, $params, 'id DESC', 'id, outcome', 0, 1);

        return $last !== [] && reset($last)->outcome === attempt_history::INTERRUPTED;
    }

    /**
     * The resume's second part, one commit under the exclusive lock of the fence row: every parked task brought forward,
     * every scheduled run's setup handoff made sure of, the workers and the line asked for through a queued task, the
     * mode running and the operation done. After the commit, the same once more at once for speed — the queued task is
     * the handoff that cannot be lost.
     *
     * @param \stdClass $op The operation.
     * @return array<string, mixed>
     */
    protected static function finish_resume(\stdClass $op): array {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $state = self::locked(true);
        if ($state['opid'] !== (int) $op->id || $state['mode'] !== self::RESUMING) {
            // A newer operation took over: this one changes nothing.
            $DB->set_field('local_catquizlab_globalop', 'state', 'superseded', ['id' => $op->id, 'state' => 'open']);
            $transaction->allow_commit();

            return ['state' => 'superseded'];
        }
        $unparked = 0;
        foreach (self::HELD_TASKS as $class) {
            foreach (\core\task\manager::get_adhoc_tasks($class) as $task) {
                if ($task->get_next_run_time() < self::PARKED) {
                    continue;
                }
                $task->set_next_run_time(time());
                \core\task\manager::reschedule_or_queue_adhoc_task($task);
                $unparked++;
            }
        }
        $setups = 0;
        $scheduled = $DB->get_fieldset_select('local_catquizlab_run', 'id', 'status = :s', ['s' => registry::STATUS_SCHEDULED]);
        foreach ($scheduled as $runid) {
            $setups += experiment_continue::ensure_setup_task((int) $runid) ? 1 : 0;
        }
        \local_catquizlab\task\kick_pipeline::queue_workers('global-resume');
        self::write(['mode' => self::RUNNING, 'seq' => $state['seq'], 'opid' => (int) $op->id]);
        $result = ['unparked' => $unparked, 'setups' => $setups];
        self::close($op, $result);
        $transaction->allow_commit();
        self::purge_cache();
        // At once as well; the queued task above is what a process dying here would leave.
        execution_queue::advance_now('global-resume');

        return ['state' => 'done'] + $result;
    }

    /**
     * Mark an operation done (a compare-and-set on its state), with its result; prune the audit to HISTORY rows.
     *
     * @param \stdClass $op The operation.
     * @param mixed[] $result Counts.
     * @return void
     */
    protected static function close(\stdClass $op, array $result): void {
        global $DB;

        $before = json_decode((string) $op->result, true) ?: [];
        // Found by its id, not by an index on what is compared (COALESCE): see course_gate::closed_by_us().
        $DB->execute(
            "UPDATE {local_catquizlab_globalop} SET state = :done, result = :result, error = NULL, timefinished = :now
              WHERE id = :id AND COALESCE(state, '') = :open",
            ['done' => 'done', 'result' => json_encode($before + $result), 'now' => time(), 'id' => $op->id, 'open' => 'open']
        );
        $edge = $DB->get_records('local_catquizlab_globalop', null, 'id DESC', 'id', self::HISTORY - 1, 1);
        $keep = $edge === [] ? 0 : (int) reset($edge)->id;
        if ($keep > 0) {
            $old = ['keep' => $keep, 'open' => 'open'];
            $DB->delete_records_select('local_catquizlab_globalop', 'id < :keep AND state <> :open', $old);
        }
        \local_catquizlab\event\global_control_changed::create([
            'context' => \context_system::instance(),
            'objectid' => (int) $op->id,
            'other' => ['kind' => (string) $op->kind, 'step' => 'done', 'result' => $result],
        ])->trigger();
    }

    /**
     * Write the fence row (inside the transaction that holds its exclusive lock). The configuration cache is purged
     * after the commit (purge_cache()): a purge inside the transaction could be refilled from the old value before it.
     *
     * @param mixed[] $state The state.
     * @return void
     */
    protected static function write(array $state): void {
        global $DB;

        $value = json_encode(['mode' => $state['mode'], 'seq' => $state['seq'], 'opid' => $state['opid']]);
        $id = $DB->get_field('config_plugins', 'id', ['plugin' => 'local_catquizlab', 'name' => self::CONFIG]);
        if ($id === false) {
            $DB->insert_record('config_plugins', (object) ['plugin' => 'local_catquizlab', 'name' => self::CONFIG,
                'value' => $value]);
        } else {
            $DB->set_field('config_plugins', 'value', $value, ['id' => $id]);
        }
    }

    /**
     * Drop the configuration cache of this plugin, after a commit that changed the fence row.
     *
     * @return void
     */
    protected static function purge_cache(): void {
        \cache_helper::invalidate_by_definition('core', 'config', [], 'local_catquizlab');
    }

    /**
     * After the first commit: the cache, and the Moodle event (operator, time, reason, result; no content).
     *
     * @param int $opid The operation.
     * @param string $kind pause, stop or resume.
     * @param int $userid The operator.
     * @param string $reason Why.
     * @param mixed[] $result Counts.
     * @return void
     */
    protected static function after_commit(int $opid, string $kind, int $userid, string $reason, array $result): void {
        self::purge_cache();
        \local_catquizlab\event\global_control_changed::create([
            'context' => \context_system::instance(),
            'objectid' => $opid,
            'userid' => $userid,
            'other' => ['kind' => $kind, 'step' => 'requested', 'reason' => $reason, 'result' => $result],
        ])->trigger();
    }
}
