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
 * Result aggregator: turn a run's attempt traces into stored metric rows.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Computes a run's evaluation results from its collected attempts and stores them.
 *
 * It reads the attempts that carry a trace, pairs each with its person's
 * ground-truth ability, computes the {@see metrics} summary and writes one
 * result row per scalar metric (plus an exposure detail row) at run scope. A
 * recompute is idempotent: existing run-scope results are replaced. This is the
 * bridge between evaluation (E4) and export (E6): it needs no engine — it parses
 * the trace JSON the collect step stores — so it is fully testable with synthetic
 * traces.
 *
 * The expected trace shape is a JSON object with 'finaltheta' (float), 'finalse'
 * (float) and 'items' (list of question identifiers); the per-subscale
 * diagnostics aggregation follows once traces carry subscale estimates.
 */
class result_aggregator {
    /**
     * Compute and persist the run-scope results of a run.
     *
     * @param int $runid The run to aggregate.
     * @param int|null $poolsize Total pool items, for exposure (optional).
     * @return int The number of result rows written.
     */
    public static function aggregate(int $runid, ?int $poolsize = null): int {
        global $DB;

        $rows = self::rows(self::observations($runid), $poolsize);
        $now = time();
        $DB->delete_records('local_catquizlab_result', ['runid' => $runid]);
        foreach ($rows as $row) {
            $DB->insert_record('local_catquizlab_result', (object) ($row + ['runid' => $runid, 'timecreated' => $now]));
        }

        return count($rows);
    }

    /**
     * Read stored results of a run as flat rows ready for export.
     *
     * @param int $runid The run.
     * @return array<mixed> List of rows (metric, scope, value, detail).
     */
    public static function results(int $runid): array {
        global $DB;

        $rows = $DB->get_records('local_catquizlab_result', ['runid' => $runid], 'metric ASC, scope ASC');
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'metric' => $row->metric,
                'scope'  => $row->scope,
                'value'  => $row->value,
                'detail' => $row->detailjson,
            ];
        }
        return $out;
    }

    /**
     * Queue the ad-hoc task that aggregates a run's results.
     *
     * @param int $runid The run to aggregate.
     * @param int|null $poolsize Total pool items, for exposure (optional).
     * @return void
     */
    public static function queue(int $runid, ?int $poolsize = null): void {
        // A re-aggregation (P05): the run's results are computed again from its traces and replaced in one commit; its
        // status, its generation and the line are left as they are. A run that is aggregating is aggregated by its own
        // generation's task, as if queued by the lifecycle.
        \local_catquizlab\task\aggregate_results::queue(
            $runid,
            $poolsize,
            run_lifecycle::aggregation_generation($runid),
            \local_catquizlab\task\aggregate_results::MODE_REAGGREGATE
        );
    }

    /**
     * What the figures of a run are computed from: its sittings, each with how it ended and whether it counts.
     *
     * Decided where the engine is; a hub computes from it without the engine (#203).
     *
     * @param int $runid The run.
     * @return array<mixed> Attempts with truetheta, esttheta, se, nitems, items and stratum.
     */
    public static function observations(int $runid): array {
        // From the one place every view reads (#118): the same end, the same
        // validity, from the engine's code and the run's design — not from a
        // list of English stop texts, which "You ran out of questions" and
        // "Keine weiteren Fragen" both passed by.
        $query = new results_query(['runid' => $runid, 'validity' => result_validity::ALL]);
        $attempts = [];
        foreach ($query->each_observation() as $row) {
            $attempts[] = [
                'attemptid'   => (int) $row['attemptid'],
                'truetheta'   => (float) $row['truetheta'],
                'esttheta'    => (float) $row['esttheta'],
                'se'          => $row['se'],
                'nitems'      => (int) $row['nitems'],
                'items'       => (array) ($row['items'] ?? []),
                // The person's stratum, as before: a run's people need not share one.
                'stratum'     => (string) ($row['personstratum'] !== '' ? $row['personstratum'] : $row['stratum']),
                'stopreason'  => (string) $row['endreasoncode'],
                'stopreached' => (bool) $row['stopreached'],
                'valid'       => (bool) $row['valid'],
                'runtimems'   => (int) ($row['runtimems'] ?? 0),
            ];
        }

        return $attempts;
    }

    /**
     * The result rows of a list of sittings: run-scope and per-stratum-scope metrics. Reads and writes nothing.
     *
     * @param mixed[] $attempts The sittings (observations()).
     * @param int|null $poolsize Total pool items, for exposure.
     * @return array<int, array{metric: string, scope: string, value: float|int|null, detailjson: string|null}>
     */
    public static function rows(array $attempts, ?int $poolsize = null): array {
        // Figures from valid sittings only; the process — how many stopped as
        // planned, why the others ended, how many were valid — from all (#118).
        $valid = array_values(array_filter($attempts, static fn(array $a): bool => !empty($a['valid'])));
        $rows = array_merge(
            self::scope_rows('run', metrics::summarise($valid, $poolsize)),
            self::process_rows('run', $attempts)
        );

        $bystratum = [];
        foreach ($attempts as $attempt) {
            $bystratum[$attempt['stratum'] ?? 'unknown'][] = $attempt;
        }
        foreach ($bystratum as $stratum => $group) {
            $validgroup = array_values(array_filter($group, static fn(array $a): bool => !empty($a['valid'])));
            $rows = array_merge(
                $rows,
                self::scope_rows('stratum:' . $stratum, metrics::summarise($validgroup, $poolsize)),
                self::process_rows('stratum:' . $stratum, $group)
            );
        }

        return $rows;
    }

    /**
     * The process outcomes of a scope: stop-rule success and runtime.
     *
     * Both are primary outcomes of the design rather than diagnostics. A stop
     * rule that never bites and one that always does are different procedures,
     * and the computational cost is what makes a strategy usable in practice.
     *
     * @param string $scope The aggregation scope.
     * @param mixed[] $attempts The attempts of that scope.
     * @return array<int, array{metric: string, scope: string, value: float|int|null, detailjson: string|null}>
     */
    protected static function process_rows(string $scope, array $attempts): array {
        $n = count($attempts);
        if ($n === 0) {
            return [];
        }
        $rows = [];

        $stopped = 0;
        $runtimes = [];
        $reasons = [];
        foreach ($attempts as $attempt) {
            if (!empty($attempt['stopreached'])) {
                $stopped++;
            }
            if (($attempt['runtimems'] ?? 0) > 0) {
                $runtimes[] = (int) $attempt['runtimems'];
            }
            $reason = (string) ($attempt['stopreason'] ?? '');
            if ($reason !== '') {
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            }
        }

        // The success rate, plus the reasons behind it: a rate of 0.6 says
        // nothing about whether the other 40% ran out of items or were cut
        // short by another criterion.
        $rows[] = self::row(
            'stopsuccess',
            $scope,
            round($stopped / $n, 6),
            json_encode($reasons, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );

        $mean = $runtimes === [] ? null : round(array_sum($runtimes) / count($runtimes), 3);
        $rows[] = self::row('runtimems', $scope, $mean);

        // The share of valid sittings, and why the others are not (#118).
        $validcount = count(array_filter($attempts, static fn(array $a): bool => !empty($a['valid'])));
        $excluded = [];
        foreach ($attempts as $attempt) {
            if (empty($attempt['valid'])) {
                $excluded[$attempt['stopreason']] = ($excluded[$attempt['stopreason']] ?? 0) + 1;
            }
        }
        $rows[] = self::row(
            'validshare',
            $scope,
            round($validcount / $n, 6),
            json_encode(
                ['valid' => $validcount, 'total' => $n, 'excluded' => $excluded],
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            )
        );

        return $rows;
    }

    /**
     * The scalar metric rows (plus an exposure detail row) of one scope.
     *
     * @param string $scope The aggregation scope (run, stratum:name).
     * @param mixed[] $summary The {@see metrics::summarise()} output.
     * @return array<int, array{metric: string, scope: string, value: float|int|null, detailjson: string|null}>
     */
    protected static function scope_rows(string $scope, array $summary): array {
        $recovery = $summary['abilityrecovery'];
        $efficiency = $summary['efficiency'];
        $scalars = [
            'n'           => $recovery['n'],
            'bias'        => $recovery['bias'],
            'rmse'        => $recovery['rmse'],
            'mae'         => $recovery['mae'],
            'correlation' => $recovery['correlation'],
            'meanlength'  => $efficiency['meanlength'],
            'minlength'   => $efficiency['minlength'],
            'maxlength'   => $efficiency['maxlength'],
            'meanse'      => $efficiency['meanse'],
        ];

        $rows = [];
        foreach ($scalars as $metric => $value) {
            $rows[] = self::row($metric, $scope, $value);
        }
        $rows[] = self::row(
            'exposure',
            $scope,
            $summary['exposure']['maxrate'],
            json_encode($summary['exposure'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );

        // Exposure concentration as a figure of its own: a mean rate cannot
        // tell an evenly used pool from one where a tenth of the items carry
        // every test, and it is the second that the design cares about.
        $concentration = $summary['exposure']['concentration'] ?? [];
        foreach (['gini' => 'concentration', 'hhi' => 'concentrationhhi'] as $key => $metric) {
            $rows[] = self::row($metric, $scope, $concentration[$key] ?? null);
        }

        return $rows;
    }

    /**
     * One result row.
     *
     * @param string $metric The metric key.
     * @param string $scope The aggregation scope.
     * @param float|int|null $value The scalar value.
     * @param string|null $detailjson Optional structured detail.
     * @return array{metric: string, scope: string, value: float|int|null, detailjson: string|null}
     */
    protected static function row(string $metric, string $scope, $value, ?string $detailjson = null): array {
        return ['metric' => $metric, 'scope' => $scope, 'value' => $value, 'detailjson' => $detailjson];
    }
}
