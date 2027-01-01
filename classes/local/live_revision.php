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
 * no run that has not finished; for the site also no worker reporting in and no deadline of the load guard ahead, which
 * move nothing of an experiment that has ended. Only a settled scope may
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
     * @return array{revision: string, settled: bool}
     */
    public static function of(int $experimentid, ?int $now = null): array {
        global $DB;

        $now = $now ?? time();
        $scope = $experimentid > 0 ? 'WHERE r.experimentid = :experimentid' : '';
        $and = $experimentid > 0 ? 'AND r.experimentid = :experimentid' : '';
        $params = $experimentid > 0 ? ['experimentid' => $experimentid] : [];
        // The runs with their revision counters (#199 AK05/AK06): every change of a sitting, of its trace or of a run
        // raises one, in the change's own transaction — two within one second are two. It used to be the count and the
        // latest second of every sitting there is.
        $runs = $DB->get_records_sql(
            "SELECT r.status, COUNT(1) AS n, MAX(r.timemodified) AS changed, SUM(COALESCE(v.revision, 0)) AS revisions
               FROM {local_catquizlab_run} r
          LEFT JOIN {local_catquizlab_revision} v ON v.runid = r.id
               {$scope}
           GROUP BY r.status
           ORDER BY r.status",
            $params
        );
        // Whether anything is open: answered at the first one found, by the index over run and status.
        $openstatuses = [attempt_scheduler::STATUS_QUEUED, attempt_scheduler::STATUS_RUNNING,
            attempt_scheduler::STATUS_TRACEPENDING];
        [$insql, $openparams] = $DB->get_in_or_equal($openstatuses, SQL_PARAMS_NAMED, 'open');
        $open = $DB->record_exists_sql(
            "SELECT 1 FROM {local_catquizlab_run} r
              WHERE EXISTS (SELECT 1 FROM {local_catquizlab_attempt} a WHERE a.runid = r.id AND a.status {$insql}) {$and}",
            $params + $openparams
        );
        // Accepted and still in the line: its runs may not even be there yet, and it is about to move (#199, 23.12.2026:
        // a page opened by the start itself was told "nothing in play" and asked again after half a minute).
        $inline = $DB->record_exists_select(
            'local_catquizlab_execqueue',
            'timefinished = 0 AND state IN (:waiting, :active)' . ($experimentid > 0 ? ' AND experimentid = :experimentid' : ''),
            $params + ['waiting' => execution_queue::WAITING, 'active' => execution_queue::RUNNING]
        );
        // The last line of the run log and the last execution event (both append-only): the end of each run's index.
        $lastlog = self::last_of('local_catquizlab_runlog', $experimentid);
        $lasthistory = self::last_of('local_catquizlab_attemptlog', $experimentid);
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
        $guardstate = ['deadlines' => $deadlines, 'released' => $guard['released'] ?? []];

        $moving = 0;
        foreach ($runs as $row) {
            $moving += registry::is_terminal((int) $row->status) ? 0 : (int) $row->n;
        }
        // An aggregate without GROUP BY gives one row; none would be a database that cannot count.
        $workers = $workers ?: (object) ['n' => 0, 'changed' => 0, 'live' => 0];
        $experiments = $experiments ?: (object) ['n' => 0, 'changed' => 0];
        $triple = static fn(\stdClass $r): array => [(int) $r->status, (int) $r->n, (int) $r->changed,
            (int) $r->revisions];
        // An experiment with nothing in play (no sitting open, every run at its end) is not moved by the workers:
        // they serve other experiments (re-audit 2026122200: the global worker state kept a finished experiment's
        // view unsettled and recomputed). The site's scope, and an experiment in play, keep them.
        $finished = $experimentid > 0 && !$open && !$inline && $moving === 0 && $runs !== [];
        $parts = [
            'runs' => array_map($triple, array_values($runs)),
            'log' => $lastlog,
            'history' => $lasthistory,
            'workers' => $finished ? [] : [(int) $workers->n, (int) $workers->changed, (int) $workers->live],
            'experiments' => [(int) $experiments->n, (int) $experiments->changed],
            // The guard's state governs what is played: nothing of a finished experiment is.
            'settings' => hash('sha256', self::settings_fingerprint()
                . ($finished ? '' : (string) json_encode($guardstate))),
        ];

        return ['revision' => substr(hash('sha256', (string) json_encode($parts)), 0, 20),
            'settled' => !$open && !$inline && $moving === 0 && ($finished || (int) $workers->live === 0)
                && ($finished || max($deadlines) <= $now)];
    }

    /**
     * The newest line of a log of the scope: per run the end of its index, not the log read through.
     *
     * @param string $table The log.
     * @param int $experimentid The experiment, or 0 for the site.
     * @return int
     */
    protected static function last_of(string $table, int $experimentid): int {
        global $DB;

        if ($experimentid <= 0) {
            return (int) $DB->get_field_sql('SELECT MAX(id) FROM {' . $table . '}');
        }

        return (int) $DB->get_field_sql(
            'SELECT MAX(last.id)
               FROM (SELECT (SELECT MAX(l.id) FROM {' . $table . '} l WHERE l.runid = r.id) AS id
                       FROM {local_catquizlab_run} r WHERE r.experimentid = :experimentid) last',
            ['experimentid' => $experimentid]
        );
    }

    /**
     * The settings a results view reads (#199 AK05). By name, not "all but what the plugin notes there itself": it keeps
     * its own state beside the settings (the database's facts, the reconciliation's cursor, telemetry), and each note
     * ended every snapshot of the site. A new setting a result reads belongs here; tests/result_snapshots_test.php reads
     * the code for it.
     *
     * @var string[]
     */
    public const RESULT_SETTINGS = ['coverage_warning', 'axisprofiles_exp'];

    /** @var string[] The settings the live view shows or its figures depend on, beside those. */
    public const LIVE_SETTINGS = ['enabled', 'globalcontrol', 'worker_exec_enabled', 'worker_concurrency', 'worker_safety_cap',
        'setup_slots', 'worker_start_stagger', 'worker_max_jobs', 'loadguard_window', 'loadguard_minfailures', 'loadguard_share',
        'loadguard_cooldown', 'retry_spread'];

    /**
     * Settings as one figure: those a view reads, by name.
     *
     * @param bool $results Only what results depend on.
     * @return string
     */
    public static function settings_fingerprint(bool $results = false): string {
        $names = array_merge(self::RESULT_SETTINGS, $results ? [] : self::LIVE_SETTINGS);
        $settings = array_intersect_key((array) get_config('local_catquizlab'), array_flip($names));
        ksort($settings);

        return hash('sha256', (string) json_encode($settings));
    }
}
