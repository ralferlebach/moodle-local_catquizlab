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
 * Mass work in packets (#219): one row per object, phase and generation, with the cursor, how much is done and of how much.
 *
 * A task does one packet. Its key is the chain and the packet's number: a task delivered twice, a late one, or one of a chain
 * that was superseded finds another number and does nothing. The packet and the cursor behind it are one commit; only then
 * is the next packet's task queued. A process that dies between the two leaves a chain without a task: the tick queues it
 * (close_gaps()). A packet that fails is tried again from the same cursor, at growing intervals, and never skipped; after
 * TRIES failures the chain stands still, says why, and a person has it go on.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mass_chain {
    /** @var string It is worked on. */
    public const RUNNING = 'running';

    /** @var string Every packet is confirmed and what must hold holds. */
    public const DONE = 'done';

    /** @var string It stands still after repeated failures. */
    public const FAILED = 'failed';

    /** @var string Another generation has taken its place. */
    public const SUPERSEDED = 'superseded';

    /** @var int Failures of one packet after which the chain stands still. */
    public const TRIES = 6;

    /** @var int Seconds without a task after which the tick queues the next packet. */
    protected const GAP = 60;

    /** @var array<string, class-string<chain_work>> Which class does a phase. */
    public const PHASES = [
        sitting_packets::REQUEUE => sitting_packets::class,
        sitting_packets::RELEASE => sitting_packets::class,
        sitting_packets::RESUME => sitting_packets::class,
        sitting_packets::CLOSE => sitting_packets::class,
        run_packets::RELEASE_HELD => run_packets::class,
        run_packets::START_DRAFTS => run_packets::class,
        run_packets::COLLECT => run_packets::class,
        remeasure::PHASE => remeasure::class,
        incomplete_recovery::PHASE => incomplete_recovery::class,
        log_cleanup::PHASE => log_cleanup::class,
    ];

    /** @var int|null Tests: records per packet. */
    public static ?int $limit = null;

    /** @var callable|null Tests: called with a step's name (begun, worked, committed, queued) and the chain. */
    public static $step = null;

    /**
     * Begin a chain and do its first packet here; the rest is the background's.
     *
     * What fits into one packet is done when this returns, as if there were no chain.
     *
     * @param string $phase One of PHASES.
     * @param string $object What it is done to.
     * @param string $generation Which occasion; '' for a new one.
     * @param mixed[] $data What the work needs.
     * @param int $runid The run, or 0.
     * @param int|null $total Records in all, or null where not known.
     * @param string $unit What is counted: sittings, runs.
     * @param bool $now Whether the first packet is done here.
     * @return \stdClass The chain as it stands.
     */
    public static function begin(
        string $phase,
        string $object,
        string $generation = '',
        array $data = [],
        int $runid = 0,
        ?int $total = null,
        string $unit = 'sittings',
        bool $now = true
    ): \stdClass {
        global $DB, $USER;

        if (!isset(self::PHASES[$phase])) {
            throw new \coding_exception('No such mass work: ' . $phase);
        }
        $limit = self::$limit ?? self::PHASES[$phase]::terms($phase)['limit'];
        if ($now && $generation === '' && $total !== null && $total < $limit) {
            $chain = self::at_once($phase, $object, $data, $runid, $total, $unit);
            if ($chain !== null) {
                return $chain;
            }
        }
        $generation = $generation !== '' ? $generation : random_string(20);
        $key = ['object' => $object, 'phase' => $phase, 'generation' => $generation];
        $chain = $DB->get_record('local_catquizlab_chain', $key);
        if (!$chain) {
            // Of the occasions before, one still at work is taken over by this one: the records it has not come to are this
            // one's to find.
            self::supersede($object, $phase);
            $row = (object) ($key + ['state' => self::RUNNING, 'packet' => 0, 'lastid' => 0, 'done' => 0, 'total' => $total,
                'unit' => $unit, 'tries' => 0, 'taskid' => 0, 'runid' => $runid, 'data' => json_encode($data),
                'userid' => (int) ($USER->id ?? 0), 'maxms' => 0, 'maxqueries' => 0, 'maxmemory' => 0,
                'timecreated' => time(), 'timechanged' => time()]);
            try {
                $row->id = $DB->insert_record('local_catquizlab_chain', $row);
            } catch (\dml_write_exception $e) {
                // The same occasion twice at once: the other one's row is there. In a transaction there is no going on.
                if ($DB->is_transaction_started()) {
                    throw $e;
                }
            }
            $chain = $DB->get_record('local_catquizlab_chain', $key, '*', MUST_EXIST);
        }
        self::step('begun', $chain);
        if ($now) {
            self::work((int) $chain->id, (int) $chain->packet, true);
        } else {
            self::hand_on((int) $chain->id);
        }

        return $DB->get_record('local_catquizlab_chain', ['id' => $chain->id], '*', MUST_EXIST);
    }

    /**
     * Do work that fits into one packet, without a row: there is nothing to come back to.
     *
     * @param string $phase One of PHASES.
     * @param string $object What it is done to.
     * @param mixed[] $data What the work needs.
     * @param int $runid The run, or 0.
     * @param int $total Records in all.
     * @param string $unit What is counted.
     * @return \stdClass|null The chain as it would stand, or null where more was found than fits.
     */
    protected static function at_once(
        string $phase,
        string $object,
        array $data,
        int $runid,
        int $total,
        string $unit
    ): ?\stdClass {
        global $DB;

        $class = self::PHASES[$phase];
        $terms = $class::terms($phase);
        $limit = self::$limit ?? $terms['limit'];
        self::supersede($object, $phase);
        $chain = (object) ['id' => 0, 'object' => $object, 'phase' => $phase, 'generation' => '', 'state' => self::RUNNING,
            'packet' => 0, 'lastid' => 0, 'done' => 0, 'total' => $total, 'unit' => $unit, 'tries' => 0, 'taskid' => 0,
            'runid' => $runid, 'data' => $data, 'carry' => []];
        $transaction = $terms['atomic'] ? $DB->start_delegated_transaction() : null;
        try {
            $result = $class::packet($chain, $limit);
        } catch (\Throwable $e) {
            // Undone as a whole, by whoever began it.
            $transaction?->rollback($e);
            throw $e;
        }
        $transaction?->allow_commit();
        [$chain->lastid, $chain->done] = [(int) $result['lastid'], (int) $result['done']];
        $chain->carry = json_encode((array) ($result['carry'] ?? []));
        $chain->data = json_encode($data);
        if ($result['more']) {
            // More came while it was done: another occasion takes the rest, from the beginning.
            return null;
        }
        $chain->state = self::DONE;

        return $chain;
    }

    /**
     * Have the occasions before of a piece of work stop: what they have not come to is the next one's.
     *
     * @param string $object What it is done to.
     * @param string $phase One of PHASES.
     * @return void
     */
    protected static function supersede(string $object, string $phase): void {
        global $DB;

        $DB->execute(
            'UPDATE {local_catquizlab_chain} SET state = :superseded, timechanged = :now
              WHERE object = :object AND phase = :phase AND state IN (:running, :failed)',
            ['object' => $object, 'phase' => $phase, 'superseded' => self::SUPERSEDED, 'now' => time(),
                'running' => self::RUNNING, 'failed' => self::FAILED]
        );
    }

    /**
     * Do one packet of a chain, if it is the next one.
     *
     * @param int $chainid The chain.
     * @param int $packet The packet's number.
     * @param bool $throw Whether a failure is the caller's to see, instead of tried again in the background.
     * @return string done, more, stale or failed.
     */
    public static function work(int $chainid, int $packet, bool $throw = false): string {
        global $DB;

        $chain = $DB->get_record('local_catquizlab_chain', ['id' => $chainid]);
        if (!$chain || $chain->state !== self::RUNNING || (int) $chain->packet !== $packet) {
            return 'stale';
        }
        $class = self::PHASES[$chain->phase];
        $terms = $class::terms($chain->phase);
        $limit = self::$limit ?? $terms['limit'];
        $begun = microtime(true);
        $queries = $DB->perf_get_queries();
        $memory = memory_get_usage();
        $outer = $DB->is_transaction_started();
        // Work that takes locks of its own is not done in a transaction; two of the same packet are kept apart by a lock.
        $lock = null;
        if (!$terms['atomic']) {
            $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_chain')->get_lock('c' . $chainid, 0);
            if (!$lock) {
                return 'stale';
            }
        }
        try {
            $transaction = $terms['atomic'] ? $DB->start_delegated_transaction() : null;
            if ($transaction !== null) {
                $chain = self::locked($chainid);
            } else {
                $chain = $DB->get_record('local_catquizlab_chain', ['id' => $chainid]);
            }
            if (!$chain || $chain->state !== self::RUNNING || (int) $chain->packet !== $packet) {
                $transaction?->allow_commit();

                return 'stale';
            }
            $chain->data = (array) json_decode((string) $chain->data, true);
            $chain->carry = (array) json_decode((string) $chain->carry, true);
            $result = $class::packet($chain, $limit);
            self::step('worked', $chain);
            $chain->lastid = (int) $result['lastid'];
            $chain->done = (int) $chain->done + (int) $result['done'];
            $chain->carry = (array) ($result['carry'] ?? $chain->carry);
            if (!$result['more']) {
                $not = $class::verify($chain);
                if ($not !== '') {
                    throw new \moodle_exception('chain:notverified', 'local_catquizlab', '', $not);
                }
            }
            $transaction ??= $DB->start_delegated_transaction();
            $confirmed = [
                'id' => $chainid, 'packet' => $packet + 1, 'lastid' => $chain->lastid, 'done' => $chain->done,
                'carry' => json_encode($chain->carry), 'tries' => 0, 'error' => null, 'taskid' => 0,
                'state' => $result['more'] ? self::RUNNING : self::DONE,
                'maxms' => max((int) $chain->maxms, (int) round((microtime(true) - $begun) * 1000)),
                'maxqueries' => max((int) $chain->maxqueries, $DB->perf_get_queries() - $queries),
                'maxmemory' => max((int) $chain->maxmemory, memory_get_usage() - $memory),
                'timechanged' => time(),
            ];
            $DB->update_record('local_catquizlab_chain', (object) $confirmed);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            if ($outer || $throw && $packet === 0) {
                // Part of a bigger transaction, or of a request that says what went wrong: undone there. Nothing began.
                if (!$outer) {
                    $DB->force_transaction_rollback();
                    $DB->delete_records('local_catquizlab_chain', ['id' => $chainid, 'packet' => 0]);
                }
                throw $e;
            }
            $DB->force_transaction_rollback();

            return self::failed($chainid, $packet, $e);
        } finally {
            $lock?->release();
        }
        self::step('committed', $chain);
        if ($result['more']) {
            self::hand_on($chainid);

            return 'more';
        }
        $class::finished($chain);

        return 'done';
    }

    /**
     * Have a chain that stands still go on, from the packet that failed.
     *
     * @param int $chainid The chain.
     * @return bool Whether it stood still.
     */
    public static function go_on(int $chainid): bool {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $chain = self::locked($chainid);
        $stood = $chain !== null && $chain->state === self::FAILED;
        if ($stood) {
            $DB->update_record('local_catquizlab_chain', (object) ['id' => $chainid, 'state' => self::RUNNING, 'tries' => 0,
                'taskid' => 0, 'timechanged' => time()]);
        }
        $transaction->allow_commit();
        if ($stood) {
            self::hand_on($chainid);
        }

        return $stood;
    }

    /**
     * Queue the next packet of chains that have no task: their process died after a commit.
     *
     * @return int How many.
     */
    public static function close_gaps(): int {
        global $DB;

        $gaps = $DB->get_fieldset_sql(
            'SELECT c.id
               FROM {local_catquizlab_chain} c
          LEFT JOIN {task_adhoc} t ON t.id = c.taskid
              WHERE c.state = :running AND c.timechanged < :since AND t.id IS NULL
           ORDER BY c.id',
            ['running' => self::RUNNING, 'since' => time() - self::GAP]
        );
        $queued = 0;
        foreach ($gaps as $id) {
            $queued += (int) self::hand_on((int) $id);
        }
        // What is done or superseded is kept for a week, for the live overview and the diagnosis.
        $DB->delete_records_select(
            'local_catquizlab_chain',
            'state IN (?, ?) AND timechanged < ?',
            [self::DONE, self::SUPERSEDED, time() - WEEKSECS]
        );

        return $queued;
    }

    /**
     * Whether mass work on a run is not done yet: its figures are not final.
     *
     * @param int $runid The run.
     * @return bool
     */
    public static function open_for_run(int $runid): bool {
        global $DB;

        return $DB->record_exists_select('local_catquizlab_chain', 'runid = ? AND state IN (?, ?)', [$runid, self::RUNNING,
            self::FAILED]);
    }

    /**
     * The chains at work or standing still, for the live overview.
     *
     * @param int $most The most rows.
     * @return array<int, array<string, mixed>>
     */
    public static function view(int $most = 20): array {
        global $DB;

        $rows = $DB->get_records_select(
            'local_catquizlab_chain',
            'state IN (?, ?)',
            [self::RUNNING, self::FAILED],
            'id',
            'id, object, phase, state, packet, done, total, unit, tries, runid, data, error, timecreated, timechanged',
            0,
            $most
        );

        return array_map(
            static fn(\stdClass $row): array => ['id' => (int) $row->id, 'object' => (string) $row->object,
            'phase' => (string) $row->phase, 'state' => (string) $row->state, 'packet' => (int) $row->packet,
            'done' => (int) $row->done, 'total' => $row->total === null ? null : (int) $row->total,
            'unit' => (string) $row->unit, 'tries' => (int) $row->tries, 'runid' => (int) $row->runid,
            // The runs it goes over, where it is of several.
            'runids' => array_map('intval', (array) (json_decode((string) $row->data, true)['runids'] ?? [])),
            'error' => (string) $row->error, 'since' => (int) $row->timecreated, 'last' => (int) $row->timechanged],
            array_values($rows)
        );
    }

    /**
     * Keep why a packet failed, and try it again later.
     *
     * @param int $chainid The chain.
     * @param int $packet The packet.
     * @param \Throwable $e Why.
     * @return string failed, or stale where the chain has gone on without it.
     */
    protected static function failed(int $chainid, int $packet, \Throwable $e): string {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $chain = self::locked($chainid);
        if (!$chain || $chain->state !== self::RUNNING || (int) $chain->packet !== $packet) {
            $transaction->allow_commit();

            return 'stale';
        }
        $tries = (int) $chain->tries + 1;
        $DB->update_record('local_catquizlab_chain', (object) ['id' => $chainid, 'tries' => $tries, 'taskid' => 0,
            'state' => $tries >= self::TRIES ? self::FAILED : self::RUNNING,
            'error' => \core_text::substr($e->getMessage(), 0, 1000), 'timechanged' => time()]);
        $transaction->allow_commit();
        debug_trace::exception(debug_trace::TASK, 'packet_failed', $e, (int) $chain->runid);
        if ($tries < self::TRIES) {
            self::hand_on($chainid, (int) (30 * 2 ** ($tries - 1)) + random_int(0, 15));
        }

        return 'failed';
    }

    /**
     * Queue the next packet's task, if the chain has none.
     *
     * @param int $chainid The chain.
     * @param int $after Seconds from now.
     * @return bool Whether one was queued.
     */
    protected static function hand_on(int $chainid, int $after = 0): bool {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $chain = self::locked($chainid);
        $queued = false;
        if ($chain && $chain->state === self::RUNNING && self::task_of($chain) === 0) {
            // The task and that the chain has one are one commit: of two that hand on at once one finds it done.
            $task = new \local_catquizlab\task\work_packet();
            $task->set_custom_data(['chainid' => $chainid, 'packet' => (int) $chain->packet, 'try' => (int) $chain->tries]);
            if ($after > 0) {
                $task->set_next_run_time(time() + $after);
            }
            $DB->set_field('local_catquizlab_chain', 'taskid', (int) \core\task\manager::queue_adhoc_task($task), [
                'id' => $chainid]);
            $queued = true;
        }
        $transaction->allow_commit();
        if ($chain) {
            self::step('queued', $chain);
        }

        return $queued;
    }

    /**
     * The task that waits to do a chain's next packet: also one that was put off or parked, which has another number.
     *
     * @param \stdClass $chain The chain.
     * @return int Its id, or 0.
     */
    protected static function task_of(\stdClass $chain): int {
        global $DB;

        $rows = $DB->get_records_select(
            'task_adhoc',
            'classname = :class AND ' . $DB->sql_like('customdata', ':data'),
            ['class' => '\\local_catquizlab\\task\\work_packet', 'data' => '%"chainid":' . (int) $chain->id . ',%'],
            'id',
            'id, customdata'
        );
        foreach ($rows as $row) {
            $data = json_decode((string) $row->customdata, true) ?: [];
            if ((int) ($data['packet'] ?? -1) === (int) $chain->packet && (int) ($data['try'] ?? -1) === (int) $chain->tries) {
                return (int) $row->id;
            }
        }

        return 0;
    }

    /**
     * A chain's row, held until the transaction ends.
     *
     * @param int $chainid The chain.
     * @return \stdClass|null
     */
    protected static function locked(int $chainid): ?\stdClass {
        global $DB;

        $sql = 'SELECT * FROM {local_catquizlab_chain} WHERE id = :id';
        $sql .= in_array($DB->get_dbfamily(), ['postgres', 'mysql'], true) ? ' FOR UPDATE' : '';

        return $DB->get_record_sql($sql, ['id' => $chainid]) ?: null;
    }

    /**
     * Tests: a step of a chain has been reached.
     *
     * @param string $name The step.
     * @param \stdClass $chain The chain.
     * @return void
     */
    protected static function step(string $name, \stdClass $chain): void {
        if (self::$step !== null) {
            (self::$step)($name, $chain);
        }
    }
}
