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
 * Mass changes of sittings, a packet at a time (#219): put back, released, resumed or closed.
 *
 * Each packet is one read (the sittings with what their history needs), one update and one insert of the history lines,
 * whatever its size. The update names the status it expects; a sitting that changed meanwhile is left as it is.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sitting_packets implements chain_work {
    /** @var string Failed sittings of a run back into the queue. */
    public const REQUEUE = 'requeue_failed';

    /** @var string The same, when a held run is released. */
    public const RELEASE = 'release_failed';

    /** @var string Cancelled sittings back into the queue, when their run is resumed. */
    public const RESUME = 'resume_cancelled';

    /** @var string Waiting sittings closed, when their runs were stopped. */
    public const CLOSE = 'close_queued';

    /** @var string The reason of a sitting whose account a data request took off (privacy provider). */
    public const UNLINKED = 'account_unlinked';

    /** @var int Sittings per packet: well under a second on both databases, and few enough rows locked at once. */
    public const LIMIT = 500;

    /**
     * How a phase is worked.
     *
     * Closing waits neither for a share nor for the end of a pause: a stop is carried out while everything stands still.
     *
     * @param string $phase The phase.
     * @return array{limit: int, atomic: bool, share: string, held: bool}
     */
    public static function terms(string $phase): array {
        $close = $phase === self::CLOSE;

        return ['limit' => self::LIMIT, 'atomic' => true, 'share' => $close ? '' : work_budget::BULK, 'held' => !$close];
    }

    /**
     * Do the next packet.
     *
     * @param \stdClass $chain The chain; its data name the runs (runids) and, for a closing, the reason.
     * @param int $limit The most sittings.
     * @return array{lastid: int, done: int, more: bool}
     */
    public static function packet(\stdClass $chain, int $limit): array {
        global $DB;

        $runids = array_map('intval', (array) ($chain->data['runids'] ?? [(int) $chain->runid]));
        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'run');
        $from = self::from($chain->phase);
        // One whose account a data request took off stays cancelled: there is nobody to play it (#206).
        $playable = $chain->phase === self::RESUME ? "AND COALESCE(a.lasterror, '') <> '" . self::UNLINKED . "'" : '';
        $rows = $DB->get_records_sql(
            "SELECT a.id, a.runid, a.tries, a.executionid, a.lasterror, r.status AS runstatus
               FROM {local_catquizlab_attempt} a
               JOIN {local_catquizlab_run} r ON r.id = a.runid
              WHERE a.runid {$insql} AND a.status = :status AND a.id > :lastid {$playable}
           ORDER BY a.id",
            $params + ['status' => $from, 'lastid' => (int) $chain->lastid],
            0,
            $limit
        );
        if ($rows === []) {
            return ['lastid' => (int) $chain->lastid, 'done' => 0, 'more' => false];
        }
        $lastid = (int) array_key_last($rows);
        $more = count($rows) === $limit;
        if ((int) $chain->packet > 0) {
            // In the background: a run that was resumed after its stop, or stopped after its resume, is not this chain's
            // any more.
            $closes = $chain->phase === self::CLOSE;
            $rows = array_filter(
                $rows,
                static fn(\stdClass $row): bool => ((int) $row->runstatus === registry::STATUS_CANCELLED) === $closes
            );
        }
        if ($rows === []) {
            return ['lastid' => $lastid, 'done' => 0, 'more' => $more];
        }
        [$idsql, $idparams] = $DB->get_in_or_equal(array_keys($rows), SQL_PARAMS_NAMED, 'sitting');
        // Held from here to the commit: what is written about them is what is changed.
        $held = $DB->get_dbfamily() === 'postgres' || $DB->get_dbfamily() === 'mysql' ? ' FOR UPDATE' : '';
        $still = $DB->get_fieldset_sql(
            "SELECT id FROM {local_catquizlab_attempt} WHERE id {$idsql} AND status = :status ORDER BY id{$held}",
            $idparams + ['status' => $from]
        );
        $rows = array_intersect_key($rows, array_flip($still));
        if ($rows === []) {
            return ['lastid' => $lastid, 'done' => 0, 'more' => $more];
        }
        [$idsql, $idparams] = $DB->get_in_or_equal(array_keys($rows), SQL_PARAMS_NAMED, 'sitting');
        $set = ['status' => $chain->phase === self::CLOSE ? attempt_scheduler::STATUS_CANCELLED : attempt_scheduler::STATUS_QUEUED,
            'now' => time()];
        $change = 'lasterror = NULL, nextruntime = 0';
        if ($chain->phase === self::CLOSE) {
            $change = 'lasterror = :reason';
            $set['reason'] = (string) ($chain->data['reason'] ?? experiment_stop::REASON);
        } else if ($chain->phase !== self::RESUME) {
            $change .= ', tries = 0';
        }
        $DB->execute(
            "UPDATE {local_catquizlab_attempt}
                SET status = :status, leaseowner = NULL, leaseexpires = 0, timemodified = :now, {$change}
              WHERE id {$idsql}",
            $set + $idparams
        );
        run_revision::bump(array_map(static fn(\stdClass $row): int => (int) $row->runid, $rows));
        self::write_history($chain, $rows);

        return ['lastid' => $lastid, 'done' => count($rows), 'more' => $more];
    }

    /**
     * Whether no sitting the chain is for was left behind the cursor.
     *
     * @param \stdClass $chain The chain.
     * @return string
     */
    public static function verify(\stdClass $chain): string {
        global $DB;

        if ($chain->phase !== self::CLOSE) {
            // A sitting may fail again while the later ones are put back: that is no gap.
            return '';
        }
        [$insql, $params] = $DB->get_in_or_equal(
            array_map('intval', (array) ($chain->data['runids'] ?? [(int) $chain->runid])),
            SQL_PARAMS_NAMED,
            'run'
        );
        $left = $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {local_catquizlab_attempt} a
               JOIN {local_catquizlab_run} r ON r.id = a.runid
              WHERE a.runid {$insql} AND a.status = :queued AND r.status = :cancelled AND a.id <= :lastid",
            $params + ['queued' => attempt_scheduler::STATUS_QUEUED, 'cancelled' => registry::STATUS_CANCELLED,
                'lastid' => (int) $chain->lastid]
        );

        return $left > 0 ? $left . ' sittings still waiting' : '';
    }

    /**
     * After the last packet: workers are asked for, and a run whose sittings are all over is finished now.
     *
     * @param \stdClass $chain The chain.
     * @return void
     */
    public static function finished(\stdClass $chain): void {
        if ($chain->phase === self::CLOSE || (int) $chain->packet === 0) {
            return;
        }
        \local_catquizlab\task\kick_pipeline::queue_workers('sittings-put-back');
        run_lifecycle::attempt_finished((int) $chain->runid);
    }

    /**
     * The status a phase finds its sittings in.
     *
     * @param string $phase The phase.
     * @return int
     */
    protected static function from(string $phase): int {
        return match ($phase) {
            self::CLOSE => attempt_scheduler::STATUS_QUEUED,
            self::RESUME => attempt_scheduler::STATUS_CANCELLED,
            default => attempt_scheduler::STATUS_FAILED,
        };
    }

    /**
     * One history line per sitting, each with its own diagnosis where that is about to be cleared.
     *
     * @param \stdClass $chain The chain.
     * @param \stdClass[] $rows The sittings as they were.
     * @return void
     */
    protected static function write_history(\stdClass $chain, array $rows): void {
        [$outcome, $code, $detail] = match ($chain->phase) {
            self::CLOSE => [attempt_history::CANCELLED, (string) ($chain->data['reason'] ?? experiment_stop::REASON),
                get_string('history:experimentstopped', 'local_catquizlab')],
            self::RESUME => [attempt_history::RESUMED, experiment_resume::REASON,
                get_string('history:experimentresumed', 'local_catquizlab')],
            self::RELEASE => [attempt_history::REQUEUED, null, get_string('history:breakerreleased', 'local_catquizlab')],
            default => [attempt_history::REQUEUED, null, null],
        };
        attempt_history::record_rows($rows, $outcome, $code, $detail);
    }
}
