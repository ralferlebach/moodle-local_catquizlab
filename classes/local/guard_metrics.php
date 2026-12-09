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
 * What the load guard counts, taken apart (#189 AK03).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * The load guard's count taken apart (#189 AK03): events, executions and what is not counted, side by side.
 *
 * The guard (worker_capacity::evaluate()) counts EVENTS of the history in its window: capacity events — failed and
 * recovered entries with a capacity cause — against those and the ended entries (collected and failed). That is its
 * semantics and it stays: this class changes no threshold and decides nothing. What it shows, labelled:
 *
 * - events: as the guard counts them. A failed entry with a capacity cause is in both the numerator and the ended
 *   entries — the guard's share F / (E + F) counts it twice in the denominator; several recovered entries of one
 *   execution count several times.
 * - executions: distinct executions (sitting, try, execution id) — ended ones, those with any capacity event, those
 *   that failed for one and those that only recovered. Each execution once.
 * - the alternative share, for comparison only: executions with a capacity event among the executions that ended or
 *   had one. Not used by the guard.
 * - not counted: sittings in play longer than the window (open, no end in the window), and whether the denominator is
 *   small (fewer ended executions than the guard's minimum of failures).
 *
 * Unique persisted answers are not in the lab's history; they are not counted here, and said so (UNKNOWN), rather than
 * estimated from the sittings.
 *
 * Read only on demand (the operations view, a CLI), over the guard's own window (at most an hour, the history's
 * timecreated index) — never per claim or heartbeat. The view takes it through cached() (0.8.0, #189 AK04): centrally at
 * most every TTL seconds, one reader at a time (single flight, the kept count read again under the lock), with when,
 * how long and with how many queries it was taken, and its error; everybody else gets the last count with its age —
 * only for the window it was taken over, and none rather than zeros where there is none (2026120900).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class guard_metrics {
    /** @var int Seconds a count is kept for the view before one reader takes it again (as native_telemetry::TTL). */
    public const TTL = 60;

    /** @var string Status: counted for this window and these thresholds. */
    public const COUNTED = 'counted';

    /** @var string Status: not counted yet (none kept, or another reader is taking the first count). */
    public const NONE = 'none';

    /** @var string Status: the last attempt failed; the count before it for the same window, if any, with its time. */
    public const FAILED = 'failed';

    /** @var string Status: the window changed (a release, the thresholds) and it is not counted for the new one yet. */
    public const CHANGED = 'changed';

    /**
     * @var \Closure|null For tests only: called with 'locked' once the lock is held, before the kept count is read
     *     again, and with 'measure' before the count is taken (a throw there is a failed measurement).
     */
    public static ?\Closure $fault = null;

    /**
     * The window's count for the operations view, taken centrally (0.8.0, #189 AK04): at most every TTL seconds, by one
     * reader (a lock not waited for), kept in the plugin's config with its time, cost and error. The guard and the claim
     * never read it.
     *
     * Kept under a key — window, minimum of failures and the release counted from (its own time, not the guard's rolling
     * window start, 2026120900) — so a count is shown only for the window it was taken over. The reader that gets the lock
     * reads the kept count again under it (another may have taken it meanwhile) and counts only if it is still due.
     * When it was last tried (attempted) and when it was last counted (measured) are kept apart: a failure keeps the
     * count before it, its time and its age, and says so (FAILED); a failure, a busy lock or a changed window with
     * nothing counted for it gives no count at all (metrics null: NONE, CHANGED) — never zeros.
     *
     * @param int $window The guard's window in seconds (worker_capacity::guard_thresholds()['window']).
     * @param int $minfailures The guard's minimum of failures.
     * @param int $released When a person released the throttle (load_guard()['released']['at'], #162); 0 for none.
     *     Counted from when inside the window, as the guard does.
     * @param int|null $now The clock.
     * @return array{status: string, measured: int, attempted: int, age: int, ms: ?float, queries: ?int, error: string,
     *     window: int, since: int, metrics: ?array<mixed>}
     */
    public static function cached(int $window, int $minfailures, int $released = 0, ?int $now = null): array {
        $now = $now ?? time();
        $released = $released > $now - $window && $released <= $now ? $released : 0;
        $key = ['window' => $window, 'minfailures' => $minfailures, 'released' => $released];
        $kept = self::kept();
        if (self::due($kept, $key, $now)) {
            $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_telemetry')->get_lock('guardmetrics', 0);
            if ($lock) {
                try {
                    if (self::$fault) {
                        (self::$fault)('locked');
                    }
                    // Under the lock, from the source: another reader may have counted since the first read.
                    $kept = self::kept();
                    if (self::due($kept, $key, $now)) {
                        $kept = self::measure($kept, $key, $now);
                        set_config('guardmetrics', json_encode($kept), 'local_catquizlab');
                    }
                } finally {
                    $lock->release();
                }
            }
        }

        $same = self::same($kept, $key);
        $measured = $same ? (int) ($kept['measured'] ?? 0) : 0;
        $metrics = $same && $measured > 0 && is_array($kept['metrics'] ?? null) ? $kept['metrics'] : null;
        $error = $same ? (string) ($kept['error'] ?? '') : '';
        if ($kept !== [] && !$same) {
            $status = self::CHANGED;
        } else if ($error !== '') {
            $status = self::FAILED;
        } else {
            $status = $metrics !== null ? self::COUNTED : self::NONE;
        }

        return [
            'status' => $status,
            'measured' => $metrics !== null ? $measured : 0,
            'attempted' => $same ? (int) ($kept['attempted'] ?? 0) : 0,
            'age' => $metrics !== null ? max(0, $now - $measured) : -1,
            'ms' => $same && isset($kept['ms']) && is_numeric($kept['ms']) ? (float) $kept['ms'] : null,
            'queries' => $same && isset($kept['queries']) && is_numeric($kept['queries']) ? (int) $kept['queries'] : null,
            'error' => $error,
            'window' => $window,
            'since' => max($now - $window, $released),
            'metrics' => $metrics,
        ];
    }

    /**
     * The count kept in the plugin's config, read from the database (not the config cache: another process may have
     * written it).
     *
     * @return mixed[] The kept count; [] for none.
     */
    protected static function kept(): array {
        global $DB;

        $value = $DB->get_field('config_plugins', 'value', ['plugin' => 'local_catquizlab', 'name' => 'guardmetrics']);
        $kept = json_decode((string) $value, true);

        return is_array($kept) ? $kept : [];
    }

    /**
     * Whether the kept count was taken under this key.
     *
     * @param mixed[] $kept The kept count.
     * @param int[] $key Window, minimum of failures and release.
     * @return bool
     */
    protected static function same(array $kept, array $key): bool {
        return $kept !== [] && (int) ($kept['window'] ?? 0) === $key['window']
            && (int) ($kept['minfailures'] ?? -1) === $key['minfailures']
            && (int) ($kept['released'] ?? 0) === $key['released'];
    }

    /**
     * Whether a count is due: none for this key, or the last attempt older than the TTL (or in the future).
     *
     * @param mixed[] $kept The kept count.
     * @param int[] $key Window, minimum of failures and release.
     * @param int $now The clock.
     * @return bool
     */
    protected static function due(array $kept, array $key, int $now): bool {
        if (!self::same($kept, $key)) {
            return true;
        }
        $attempted = (int) ($kept['attempted'] ?? ($kept['measured'] ?? 0));

        return $attempted <= $now - self::TTL || $attempted > $now;
    }

    /**
     * Take the count once, under the lock: a success is the new count with its time; a failure keeps the count before
     * it for the same key, with its own time, and says when and why it failed.
     *
     * @param mixed[] $kept The kept count.
     * @param int[] $key Window, minimum of failures and release.
     * @param int $now The clock.
     * @return mixed[] What to keep.
     */
    protected static function measure(array $kept, array $key, int $now): array {
        global $DB;

        $same = self::same($kept, $key);
        $started = microtime(true);
        $queries = $DB->perf_get_queries();
        try {
            if (self::$fault) {
                (self::$fault)('measure');
            }
            $metrics = self::window(max($now - $key['window'], $key['released']), $now, $key['minfailures']);
            $measured = $now;
            $error = '';
        } catch (\Throwable $e) {
            $metrics = $same && is_array($kept['metrics'] ?? null) ? $kept['metrics'] : null;
            $measured = $metrics !== null ? (int) ($kept['measured'] ?? 0) : 0;
            $error = get_class($e);
        }

        return $key + ['measured' => $measured, 'attempted' => $now, 'metrics' => $metrics, 'error' => $error,
            'ms' => round(1000 * (microtime(true) - $started), 1), 'queries' => $DB->perf_get_queries() - $queries];
    }

    /**
     * The window's count, taken apart.
     *
     * @param int $since From (exclusive), as the guard counts: worker_capacity::load_guard()['since'].
     * @param int $now Until.
     * @param int $minfailures The guard's minimum of failures (small denominator below it).
     * @return array{since: int, now: int,
     *     events: array{capacity: int, failedcapacity: int, recoveredcapacity: int, ended: int, share: float},
     *     executions: array{ended: int, withcapacity: int, failedcapacity: int, recoveredonly: int, share: ?float},
     *     open: int, small: bool, answers: string}
     */
    public static function window(int $since, int $now, int $minfailures): array {
        global $DB;

        $rows = $DB->get_recordset_select(
            'local_catquizlab_attemptlog',
            'timecreated > :since AND timecreated <= :now AND outcome IN (:collected, :failed, :recovered)',
            ['since' => $since, 'now' => $now, 'collected' => attempt_history::COLLECTED,
                'failed' => attempt_history::FAILED, 'recovered' => attempt_history::RECOVERED],
            '',
            'id, attemptid, tryno, executionid, outcome, reasoncode'
        );
        $capacity = array_flip(circuit_breaker::CAPACITY_CAUSES);
        $events = ['capacity' => 0, 'failedcapacity' => 0, 'recoveredcapacity' => 0, 'ended' => 0];
        $ended = $withcapacity = $failedcapacity = [];
        foreach ($rows as $row) {
            $execution = (int) $row->attemptid . '/' . (int) $row->tryno . '/' . (int) $row->executionid;
            $iscapacity = isset($capacity[(string) $row->reasoncode]);
            if ($row->outcome === attempt_history::COLLECTED || $row->outcome === attempt_history::FAILED) {
                $events['ended']++;
                $ended[$execution] = true;
            }
            if ($iscapacity && $row->outcome !== attempt_history::COLLECTED) {
                $events['capacity']++;
                $withcapacity[$execution] = true;
                if ($row->outcome === attempt_history::FAILED) {
                    $events['failedcapacity']++;
                    $failedcapacity[$execution] = true;
                } else {
                    $events['recoveredcapacity']++;
                }
            }
        }
        $rows->close();
        // As the guard divides (worker_capacity::evaluate()).
        $events['share'] = round($events['capacity'] / max(1, $events['ended'] + $events['capacity']), 3);
        $all = count($ended + $withcapacity);
        $executions = [
            'ended' => count($ended),
            'withcapacity' => count($withcapacity),
            'failedcapacity' => count($failedcapacity),
            'recoveredonly' => count(array_diff_key($withcapacity, $failedcapacity)),
            'share' => $all > 0 ? round(count($withcapacity) / $all, 3) : null,
        ];
        // In play, and nothing of them in the window — no start, no end, no recovery: in neither count, however long
        // they have been open.
        $open = $DB->count_records_sql(
            'SELECT COUNT(1) FROM {local_catquizlab_attempt} a
              WHERE a.status = :running
                AND NOT EXISTS (SELECT 1 FROM {local_catquizlab_attemptlog} l
                                 WHERE l.attemptid = a.id AND l.timecreated > :since AND l.timecreated <= :now)',
            ['running' => attempt_scheduler::STATUS_RUNNING, 'since' => $since, 'now' => $now]
        );

        return [
            'since' => $since,
            'now' => $now,
            'events' => $events,
            'executions' => $executions,
            'open' => $open,
            'small' => count($ended) < max(1, $minfailures),
            'answers' => native_telemetry::UNKNOWN,
        ];
    }
}
