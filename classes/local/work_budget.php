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

namespace local_catquizlab\local;

/**
 * Shares of the site's capacity for the lab's heavy background work (#218): taken before a start and before every further
 * packet, given back in between.
 *
 * What the kinds need, and what bounds them:
 *
 * | Work | Needs | Bound | Not needed |
 * |---|---|---|---|
 * | setup of a run | a cron process, database writes, the course (course_gate) | setup | a worker: its sittings come later |
 * | mass work (planning, aggregation, snapshots, exports) | a cron process, database reads and writes | bulk | a worker |
 * | a sitting | a worker slot with its browser, web requests | worker_capacity, worker_registry | a cron process |
 * | closing, cleaning up, control | a cron process | none: this is what the reserve is for | |
 *
 * All that takes a share together stays below the number of processes Moodle runs ad-hoc tasks with, by one where there is
 * more than one: a stop, a clean-up or a collection always finds a process. While the load guard throttles the workers one
 * share is left; while the database is nearly out of connections there is none.
 *
 * A share is a row and a numbered lock held by the database connection of its holder. The lock is the proof: a holder that
 * has died gives it back with its connection, and only then is the row taken away. No time-out decides that. Shares are
 * given out under one admission lock, so two that ask for the last one at the same moment do not both get it.
 *
 * Who gets none is not refused: it waits, its place kept by when it first asked. It is asked again at growing, scattered
 * intervals, and the one that waits longest at once when a share is given back.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class work_budget {
    /** @var string Setting up a run. */
    public const SETUP = 'setup';

    /** @var string Mass work on what is stored. */
    public const BULK = 'bulk';

    /** @var string[] What share every kind of work takes from. */
    public const KINDS = [self::SETUP, self::BULK];

    /** @var string A setup's reason for not having started. */
    public const REASON = 'capacity_wait';

    /** @var float The share of the database's connections in use from which nothing more is begun. */
    public const CONNECTIONS = 0.85;

    /** @var int The first interval, in seconds, after which is asked again; doubled up to the longest. */
    public const FIRST_WAIT = 15;

    /** @var int The longest interval. */
    public const LONGEST_WAIT = 120;

    /** @var int Seconds after its time from which one that waits is no longer waited for by those behind it. */
    protected const OVERDUE = 120;

    /** @var int Seconds after its time from which a row that waits is taken away: its work has ended otherwise. */
    protected const FORGET = 7200;

    /** @var array<string, array{lock: \core\lock\lock, id: int}> What this process holds: kind|object => share. */
    protected static array $mine = [];

    /** @var array<string, mixed>|null Tests: the figures the limits are made of. */
    public static ?array $figures = null;

    /** @var array{0: int, 1: float|null}|null The last reading of the connections, with its time. */
    protected static ?array $reading = null;

    /**
     * The limits in force now, and what they are made of.
     *
     * @return array{setup: int, bulk: int, total: int, by: string, processes: int, configured: int, reserve: int,
     *     connections: float|null, throttled: bool}
     */
    public static function limits(): array {
        $figures = (self::$figures ?? []) + ['processes' => null, 'setup' => null, 'connections' => null, 'throttled' => null];
        $processes = max(1, (int) ($figures['processes'] ?? (get_config('core', 'task_adhoc_concurrency_limit') ?: 3)));
        $reserve = $processes > 1 ? 1 : 0;
        $total = $processes - $reserve;
        $configured = max(0, (int) ($figures['setup'] ?? get_config('local_catquizlab', 'setup_slots')));
        $throttled = (bool) ($figures['throttled'] ?? worker_capacity::load_guard()['throttled']);
        $connections = array_key_exists('connections', self::$figures ?? []) ? $figures['connections'] : self::connections();
        $by = $configured > 0 && $configured <= $total ? 'configured' : 'processes';
        $setup = $configured > 0 ? min($configured, $total) : min(2, $total);
        if ($throttled && $total > 1) {
            [$total, $setup, $by] = [1, 1, 'loadguard'];
        }
        if ($connections !== null && $connections >= self::CONNECTIONS) {
            [$total, $setup, $by] = [0, 0, 'dbconnections'];
        }

        return ['setup' => $setup, 'bulk' => $total, 'total' => $total, 'by' => $by, 'processes' => $processes,
            'configured' => $configured, 'reserve' => $reserve, 'connections' => $connections, 'throttled' => $throttled];
    }

    /**
     * The share of the database's connections in use, read at most every ten seconds.
     *
     * Everybody's connections count, not only this site's: the limit is the server's.
     *
     * @return float|null Null where it cannot be read; then it decides nothing.
     */
    protected static function connections(): ?float {
        global $DB;

        if (self::$reading !== null && self::$reading[0] > time() - 10) {
            return self::$reading[1];
        }
        $share = null;
        $family = $DB->get_dbfamily();
        // Within somebody else's transaction a failed reading would end it in PostgreSQL.
        if (!$DB->is_transaction_started()) {
            try {
                if ($family === 'postgres') {
                    $row = $DB->get_record_sql("SELECT (SELECT COUNT(1) FROM pg_stat_activity) AS used, "
                        . "current_setting('max_connections') AS allowed");
                    $share = $row ? (int) $row->used / max(1, (int) $row->allowed) : null;
                } else if ($family === 'mysql') {
                    $used = $DB->get_record_sql("SHOW GLOBAL STATUS LIKE 'Threads_connected'");
                    $allowed = $DB->get_record_sql("SHOW GLOBAL VARIABLES LIKE 'max_connections'");
                    $share = $used && $allowed ? (int) $used->value / max(1, (int) $allowed->value) : null;
                }
            } catch (\dml_exception $e) {
                debug_trace::exception(debug_trace::LIFECYCLE, 'budget_connections', $e, 0);
            }
        }
        self::$reading = [time(), $share];

        return $share;
    }

    /**
     * Take a share, or a place among those that wait for one.
     *
     * @param string $kind SETUP or BULK.
     * @param string $object What the work is for.
     * @param int $runid The run, or 0.
     * @return array{ok: bool, reason: string, retryin: int, since: int} retryin: seconds after which to ask again.
     */
    public static function take(string $kind, string $object, int $runid = 0): array {
        global $DB;

        $granted = ['ok' => true, 'reason' => '', 'retryin' => 0, 'since' => 0];
        if (isset(self::$mine[$kind . '|' . $object])) {
            throw new \coding_exception('This share is held already: ' . $kind . ' ' . $object);
        }
        if (self::$mine !== []) {
            // A part of work that has its share: it does not wait for a second one while it holds the first.
            return $granted;
        }
        $limits = self::limits();
        $admission = self::factory()->get_lock('admission', 5);
        if (!$admission) {
            return self::wait($kind, $object, $runid, 'admission');
        }
        try {
            self::reconcile($kind, $object);
            $held = $DB->get_records('local_catquizlab_budget', ['state' => 'held'], '', 'id, kind, slot, object');
            foreach ($held as $row) {
                if ($row->kind === $kind && $row->object === $object) {
                    return self::wait($kind, $object, $runid, 'same');
                }
            }
            $ofkind = count(array_filter($held, static fn(\stdClass $row): bool => $row->kind === $kind));
            $free = min((int) $limits[$kind] - $ofkind, (int) $limits['total'] - count($held));
            if ($free <= 0) {
                return self::wait($kind, $object, $runid, $limits['total'] === 0 ? $limits['by'] : 'full');
            }
            $mine = $DB->get_record('local_catquizlab_budget', ['kind' => $kind, 'object' => $object]);
            $before = self::before($mine ?: null, $kind);
            if ($before >= $free || self::others($mine ?: null, $kind, $limits, $held) >= $limits['total'] - count($held)) {
                return self::wait($kind, $object, $runid, 'turn');
            }
            $taken = array_map(static fn(\stdClass $row): int => (int) $row->slot, $held);
            $lock = null;
            for ($slot = 1; $slot <= 1000 && $lock === null; $slot++) {
                $lock = in_array($slot, $taken, true) ? null : (self::factory()->get_lock('share' . $slot, 0) ?: null);
            }
            if ($lock === null) {
                return self::wait($kind, $object, $runid, 'full');
            }
            $row = ['kind' => $kind, 'object' => $object, 'state' => 'held', 'slot' => $slot - 1, 'owner' => self::owner(),
                'reason' => null, 'runid' => $runid, 'taskid' => 0, 'nextcheck' => 0, 'timechanged' => time()];
            if ($mine) {
                $id = (int) $mine->id;
                $granted['since'] = (int) $mine->timecreated;
                $DB->update_record('local_catquizlab_budget', (object) ($row + ['id' => $id]));
            } else {
                $id = (int) $DB->insert_record('local_catquizlab_budget', (object) ($row + ['checks' => 0,
                    'timecreated' => time()]));
            }
            self::$mine[$kind . '|' . $object] = ['lock' => $lock, 'id' => $id];

            return $granted;
        } finally {
            $admission->release();
        }
    }

    /**
     * Give a share back; the one that has waited longest is asked again at once.
     *
     * @param string $kind SETUP or BULK.
     * @param string $object What the work was for.
     * @return void
     */
    public static function give(string $kind, string $object): void {
        global $DB;

        $share = self::$mine[$kind . '|' . $object] ?? null;
        if ($share === null) {
            return;
        }
        $DB->delete_records('local_catquizlab_budget', ['id' => $share['id']]);
        unset(self::$mine[$kind . '|' . $object]);
        $share['lock']->release();
        self::wake();
    }

    /**
     * Do work with a share, and give the share back whatever becomes of the work.
     *
     * @param string $kind SETUP or BULK.
     * @param string $object What the work is for.
     * @param int $runid The run, or 0.
     * @param callable $work The work.
     * @param callable $later Called instead with take()'s answer where there is no share; returns the id of the task that
     *     asks again, or 0.
     * @return mixed What the work, or $later, returned.
     */
    public static function with(string $kind, string $object, int $runid, callable $work, callable $later): mixed {
        $share = self::take($kind, $object, $runid);
        if (!$share['ok']) {
            $taskid = $later($share);
            self::asked_by($kind, $object, (int) $taskid);

            return $taskid;
        }
        try {
            return $work();
        } finally {
            self::give($kind, $object);
        }
    }

    /**
     * Which task asks again for one that waits, so that it can be woken.
     *
     * @param string $kind SETUP or BULK.
     * @param string $object What the work is for.
     * @param int $taskid The task.
     * @return void
     */
    public static function asked_by(string $kind, string $object, int $taskid): void {
        global $DB;

        $DB->set_field('local_catquizlab_budget', 'taskid', $taskid, ['kind' => $kind, 'object' => $object,
            'state' => 'waiting']);
    }

    /**
     * One that waits no longer: its work was stopped or done otherwise.
     *
     * @param string $kind SETUP or BULK.
     * @param string $object What the work was for.
     * @return void
     */
    public static function forget(string $kind, string $object): void {
        global $DB;

        $DB->delete_records('local_catquizlab_budget', ['kind' => $kind, 'object' => $object, 'state' => 'waiting']);
    }

    /**
     * Take away the shares whose holders are gone, and the places nobody asks for any more.
     *
     * @param string $kind With $object: not this one, which the caller is about to take.
     * @param string $object See $kind.
     * @return int How many shares were taken back.
     */
    public static function reconcile(string $kind = '', string $object = ''): int {
        global $DB;

        $back = 0;
        foreach ($DB->get_records('local_catquizlab_budget', ['state' => 'held']) as $row) {
            if (isset(self::$mine[$row->kind . '|' . $row->object])) {
                continue;
            }
            $lock = self::factory()->get_lock('share' . $row->slot, 0);
            if (!$lock) {
                // Its holder's connection is there: at work, however long it takes.
                continue;
            }
            // The lock was to be had: whoever held it has gone. Where the site's locks outlive their process they end by
            // time, so the process is asked for as well.
            $dead = self::factory()->supports_auto_release() || !course_gate::may_live((string) $row->owner);
            if ($dead) {
                $back += (int) $DB->record_exists('local_catquizlab_budget', ['id' => $row->id, 'state' => 'held',
                    'owner' => $row->owner]);
                $DB->delete_records('local_catquizlab_budget', ['id' => $row->id, 'state' => 'held', 'owner' => $row->owner]);
                run_log::record((int) $row->runid, run_log::SHARE_TAKEN_BACK, ['kind' => $row->kind, 'object' => $row->object,
                    'heldfor' => time() - (int) $row->timechanged]);
            }
            $lock->release();
        }
        $DB->delete_records_select(
            'local_catquizlab_budget',
            'state = :waiting AND nextcheck < :old AND NOT (kind = :kind AND object = :object)',
            ['waiting' => 'waiting', 'old' => time() - self::FORGET, 'kind' => $kind, 'object' => $object]
        );
        if ($back > 0) {
            self::wake();
        }

        return $back;
    }

    /**
     * What holds shares and what waits, for the live overview.
     *
     * @return array{limits: array<string, mixed>, held: array<int, array<string, mixed>>,
     *     waiting: array<int, array<string, mixed>>, waitingtotal: int}
     */
    public static function view(): array {
        global $DB;

        // Held ones first ("held" before "waiting"), each by its place; the rest is only counted.
        $rows = $DB->get_records('local_catquizlab_budget', null, 'state, timecreated, id', '*', 0, 40);
        $out = ['held' => [], 'waiting' => []];
        foreach ($rows as $row) {
            $out[$row->state][] = ['kind' => (string) $row->kind, 'object' => (string) $row->object, 'runid' => (int) $row->runid,
                'reason' => (string) $row->reason,
                'since' => (int) ($row->state === 'held' ? $row->timechanged : $row->timecreated),
                'nextcheck' => (int) $row->nextcheck, 'checks' => (int) $row->checks];
        }

        return ['limits' => self::limits(), 'held' => $out['held'], 'waiting' => $out['waiting'],
            'waitingtotal' => count($rows) < 40 ? count($out['waiting'])
                : $DB->count_records('local_catquizlab_budget', ['state' => 'waiting'])];
    }

    /**
     * How many of its kind wait before one, and will ask again soon.
     *
     * @param \stdClass|null $mine Its own row, or null for one that asks for the first time.
     * @param string $kind SETUP or BULK.
     * @return int
     */
    protected static function before(?\stdClass $mine, string $kind): int {
        global $DB;

        $sql = 'state = :waiting AND kind = :kind AND nextcheck > :overdue';
        $params = ['waiting' => 'waiting', 'kind' => $kind, 'overdue' => time() - self::OVERDUE];
        if ($mine !== null) {
            $sql .= ' AND (timecreated < :mine OR timecreated = :mine2 AND id < :id)';
            $params += ['mine' => $mine->timecreated, 'mine2' => $mine->timecreated, 'id' => $mine->id];
        }

        return $DB->count_records_select('local_catquizlab_budget', $sql, $params);
    }

    /**
     * How many of all kinds waited longer and could take a share now.
     *
     * Those whose own kind has none left are not counted: a share they cannot use would lie idle.
     *
     * @param \stdClass|null $mine Its own row, or null for one that asks for the first time.
     * @param string $kind SETUP or BULK.
     * @param mixed[] $limits limits().
     * @param \stdClass[] $held The shares held.
     * @return int
     */
    protected static function others(?\stdClass $mine, string $kind, array $limits, array $held): int {
        $before = 0;
        foreach (self::KINDS as $each) {
            $ofkind = count(array_filter($held, static fn(\stdClass $row): bool => $row->kind === $each));
            $before += min(self::before($mine, $each), max(0, $limits[$each] - $ofkind));
        }

        return $before;
    }

    /**
     * Do the work of a task with a share; without one a copy of the task asks again, and this one ends.
     *
     * @param \core\task\adhoc_task $task The task.
     * @param string $kind SETUP or BULK.
     * @param int $runid The run, or 0.
     * @param callable $work The work.
     * @return bool Whether it was done now.
     */
    public static function task(\core\task\adhoc_task $task, string $kind, int $runid, callable $work): bool {
        global $DB;

        $data = (array) ($task->get_custom_data() ?? []);
        $waits = (int) ($data['waits'] ?? 0);
        unset($data['waits']);
        $name = (new \ReflectionClass($task))->getShortName();
        $object = $name . ':' . substr(hash('sha256', (string) json_encode($data)), 0, 24);
        $other = (int) $DB->get_field('local_catquizlab_budget', 'taskid', ['kind' => $kind, 'object' => $object,
            'state' => 'waiting']);
        if (
            $other > 0 && $other !== (int) $task->get_id()
                && $DB->record_exists('task_adhoc', ['id' => $other, 'timestarted' => null])
        ) {
            mtrace("local_catquizlab: {$name}: the same work waits for its turn already; nothing done.");

            return false;
        }
        $done = false;
        self::with(
            $kind,
            $object,
            $runid,
            static function () use ($work, &$done): void {
                $work();
                $done = true;
            },
            static function (array $share) use ($task, $data, $waits, $name): int {
                $copy = clone $task;
                $copy->set_id(null);
                // Its own data tell it from this task, whose row is still there.
                $copy->set_custom_data($data + ['waits' => $waits + 1]);
                $copy->set_next_run_time(time() + $share['retryin']);
                $copy->set_fail_delay(0);
                mtrace("local_catquizlab: {$name} waits for its turn ({$share['reason']}); asked again in {$share['retryin']} s.");

                return (int) \core\task\manager::queue_adhoc_task($copy);
            }
        );

        return $done;
    }

    /**
     * Keep a place among those that wait.
     *
     * @param string $kind SETUP or BULK.
     * @param string $object What the work is for.
     * @param int $runid The run, or 0.
     * @param string $reason Why it waits: full, turn, same, admission, loadguard or dbconnections.
     * @return array{ok: bool, reason: string, retryin: int, since: int}
     */
    protected static function wait(string $kind, string $object, int $runid, string $reason): array {
        global $DB;

        $row = $DB->get_record('local_catquizlab_budget', ['kind' => $kind, 'object' => $object]) ?: null;
        $checks = $row ? (int) $row->checks + 1 : 1;
        $base = (int) min(self::LONGEST_WAIT, self::FIRST_WAIT * 2 ** min(6, $checks - 1));
        // Scattered over half the interval again: those that were turned away together do not come back together.
        $retryin = $base + random_int(0, intdiv($base, 2));
        if ($row && $row->state === 'held') {
            // The same work is being done by another process; its row is that one's.
            return ['ok' => false, 'reason' => $reason, 'retryin' => $retryin, 'since' => (int) $row->timecreated];
        }
        $now = time();
        $values = ['state' => 'waiting', 'reason' => $reason, 'runid' => $runid, 'checks' => $checks,
            'nextcheck' => $now + $retryin, 'timechanged' => $now];
        if ($row) {
            $DB->update_record('local_catquizlab_budget', (object) ($values + ['id' => $row->id]));
        } else {
            $DB->insert_record('local_catquizlab_budget', (object) ($values + ['kind' => $kind, 'object' => $object,
                'slot' => 0, 'taskid' => 0, 'timecreated' => $now]));
        }

        return ['ok' => false, 'reason' => $reason, 'retryin' => $retryin, 'since' => (int) ($row->timecreated ?? $now)];
    }

    /**
     * Bring forward the task of the one that has waited longest, of each kind.
     *
     * @return void
     */
    protected static function wake(): void {
        global $DB;

        foreach (self::KINDS as $kind) {
            $rows = $DB->get_records_select(
                'local_catquizlab_budget',
                'state = ? AND kind = ? AND taskid > 0',
                ['waiting', $kind],
                'timecreated, id',
                'id, taskid',
                0,
                1
            );
            foreach ($rows as $row) {
                $DB->set_field_select(
                    'task_adhoc',
                    'nextruntime',
                    time(),
                    'id = ? AND timestarted IS NULL AND nextruntime > ? AND nextruntime < ?',
                    [$row->taskid, time(), global_control::PARKED]
                );
                $DB->set_field('local_catquizlab_budget', 'nextcheck', time(), ['id' => $row->id]);
            }
        }
    }

    /**
     * This process.
     *
     * @return string
     */
    protected static function owner(): string {
        return gethostname() . '|' . getmypid() . '|' . random_string(12);
    }

    /**
     * The locks of the shares.
     *
     * @return \core\lock\lock_factory
     */
    protected static function factory(): \core\lock\lock_factory {
        return \core\lock\lock_config::get_lock_factory('local_catquizlab_budget');
    }
}
