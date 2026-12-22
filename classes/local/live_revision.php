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
 * A cheap signal of whether the operations view of a scope can have changed (#199 AK06).
 *
 * The live poll computed the whole view every two seconds — snapshot, run figures, queue, verdict, rendered cards —
 * also for an experiment that had long finished. Here a handful of grouped counts says what the view is drawn from:
 * the sittings of the scope by status with their latest change, the runs by status with theirs, the newest entries
 * of the run log and of the sittings' execution history, the workers' latest change, the experiment rows and the
 * plugin's settings (not the caches the view stamps on every computation). The same figures give the same revision;
 * any change to them gives another. "Settled": nothing in play — no sitting queued, playing or waiting for its trace,
 * no run that has not finished, no worker reporting in, no deadline of the load guard ahead. Only a settled scope may
 * be answered "unchanged": while anything is in play the view moves with the clock (forecasts, guard, recovery), and
 * it is computed in full.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class live_revision {
    /**
     * The revision of a scope and whether it is settled.
     *
     * @param int $experimentid The experiment, or 0 for the site.
     * @param int|null $now The clock.
     * @return array{revision: string, settled: bool, sittings: array<int, int>}
     */
    public static function of(int $experimentid, ?int $now = null): array {
        global $DB;

        $now = $now ?? time();
        $scope = $experimentid > 0 ? 'WHERE r.experimentid = :experimentid' : '';
        $params = $experimentid > 0 ? ['experimentid' => $experimentid] : [];
        $sittings = $DB->get_records_sql(
            "SELECT a.status, COUNT(1) AS n, MAX(a.timemodified) AS changed
               FROM {local_catquizlab_attempt} a
               JOIN {local_catquizlab_run} r ON r.id = a.runid
               {$scope}
           GROUP BY a.status
           ORDER BY a.status",
            $params
        );
        $runs = $DB->get_records_sql(
            "SELECT r.status, COUNT(1) AS n, MAX(r.timemodified) AS changed
               FROM {local_catquizlab_run} r
               {$scope}
           GROUP BY r.status
           ORDER BY r.status",
            $params
        );
        $lastlog = (int) $DB->get_field_sql(
            "SELECT MAX(l.id) FROM {local_catquizlab_runlog} l"
                . ($experimentid > 0 ? ' JOIN {local_catquizlab_run} r ON r.id = l.runid WHERE r.experimentid = :experimentid'
                    : ''),
            $params
        );
        // Every execution event of the scope's sittings (append-only): a change that leaves timemodified as it was.
        $lasthistory = (int) $DB->get_field_sql(
            "SELECT MAX(h.id) FROM {local_catquizlab_attemptlog} h"
                . ($experimentid > 0 ? ' JOIN {local_catquizlab_run} r ON r.id = h.runid WHERE r.experimentid = :experimentid'
                    : ''),
            $params
        );
        $workers = $DB->get_record_sql(
            'SELECT COUNT(1) AS n, MAX(timemodified) AS changed,
                    SUM(CASE WHEN status IN (:starting, :running) AND heartbeat >= :cutoff THEN 1 ELSE 0 END) AS live
               FROM {local_catquizlab_worker}',
            ['starting' => worker_registry::STATUS_STARTING, 'running' => worker_registry::STATUS_RUNNING,
                'cutoff' => $now - worker_registry::HEARTBEAT_TIMEOUT]
        );
        $experiments = $DB->get_record_sql(
            'SELECT COUNT(1) AS n, MAX(timemodified) AS changed FROM {local_catquizlab_experiment}'
                . ($experimentid > 0 ? ' WHERE id = :experimentid' : ''),
            $params
        );

        // The settings the view reads (holds, limits), cached by Moodle: no query here. Not the caches the view writes
        // itself on every computation — the load guard's last check and the preflight results, stamped with the time
        // they were taken (they follow from the history above and the clock). The guard's deadlines are kept: while one
        // lies ahead the view changes with the clock, and the scope is not settled.
        $settings = (array) get_config('local_catquizlab');
        $guard = json_decode((string) ($settings['loadguard'] ?? ''), true);
        $guard = is_array($guard) ? $guard : [];
        $deadlines = [(int) ($guard['until'] ?? 0), (int) ($guard['noreleaseuntil'] ?? 0)];
        $settings = array_filter($settings, static fn(string $key): bool => $key !== 'loadguard'
            && !str_starts_with($key, 'preflight_'), ARRAY_FILTER_USE_KEY);
        ksort($settings);
        $settings['loadguard'] = ['deadlines' => $deadlines, 'released' => $guard['released'] ?? []];

        $bystatus = [];
        $open = 0;
        foreach ($sittings as $row) {
            $bystatus[(int) $row->status] = (int) $row->n;
            $openstatuses = [attempt_scheduler::STATUS_QUEUED, attempt_scheduler::STATUS_RUNNING,
                attempt_scheduler::STATUS_TRACEPENDING];
            if (in_array((int) $row->status, $openstatuses, true)) {
                $open += (int) $row->n;
            }
        }
        $moving = 0;
        foreach ($runs as $row) {
            $moving += registry::is_terminal((int) $row->status) ? 0 : (int) $row->n;
        }
        // An aggregate without GROUP BY gives one row; none would be a database that cannot count.
        $workers = $workers ?: (object) ['n' => 0, 'changed' => 0, 'live' => 0];
        $experiments = $experiments ?: (object) ['n' => 0, 'changed' => 0];
        $triple = static fn(\stdClass $r): array => [(int) $r->status, (int) $r->n, (int) $r->changed];
        // An experiment with nothing in play (no sitting open, every run at its end) is not moved by the workers:
        // they serve other experiments (re-audit 2026122200: the global worker state kept a finished experiment's
        // view unsettled and recomputed). The site's scope, and an experiment in play, keep them.
        $finished = $experimentid > 0 && $open === 0 && $moving === 0 && $bystatus !== [];
        $parts = [
            'sittings' => array_map($triple, array_values($sittings)),
            'runs' => array_map($triple, array_values($runs)),
            'log' => $lastlog,
            'history' => $lasthistory,
            'workers' => $finished ? [] : [(int) $workers->n, (int) $workers->changed, (int) $workers->live],
            'experiments' => [(int) $experiments->n, (int) $experiments->changed],
            'settings' => hash('sha256', (string) json_encode($settings)),
        ];

        return ['revision' => substr(hash('sha256', (string) json_encode($parts)), 0, 20),
            'settled' => $open === 0 && $moving === 0 && ($finished || (int) $workers->live === 0)
                && max($deadlines) <= $now,
            'sittings' => $bystatus];
    }
}
