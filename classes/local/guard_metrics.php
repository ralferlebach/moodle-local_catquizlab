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
 * Read only on demand (the operations view, a CLI), over the guard's own window — never per claim or heartbeat.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class guard_metrics {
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
