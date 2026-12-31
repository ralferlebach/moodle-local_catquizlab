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

/**
 * What a figure is made of: the sittings and scale results behind it, of all that were planned.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * The population of an analysis, from the plan down to what went in (#115, #112 section 4).
 *
 * A results page can show figures for an experiment of which half never ran:
 * a strategy that failed altogether, a baseline with no valid sitting, twins
 * of whom only some sat every mode. Each figure is a true statement about what
 * it was computed from — and misleading about the design unless that is said.
 *
 * So, for a selection: how many sittings the design planned, how many were
 * scheduled, started, failed technically, collected, and are valid — and why
 * the others are not; per run and per strategy; and where the design has lost
 * something, by name: a cell without a valid sitting, a run below the warning
 * threshold, twins without a valid sitting in every strategy.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class analysis_population {
    /** @var string A run or strategy of the design without a single collected sitting. */
    public const LOSS_NOTHING_COLLECTED = 'nothingcollected';

    /** @var string A run or strategy with collected sittings of which none is valid. */
    public const LOSS_NOTHING_VALID = 'nothingvalid';

    /** @var string A baseline (all sub, classic) without a valid sitting. */
    public const LOSS_BASELINE = 'baselineempty';

    /** @var string A run whose valid sittings are below the warning threshold of what was planned. */
    public const LOSS_COVERAGE = 'coverage';

    /** @var string Twins without a valid sitting in every strategy of the selection. */
    public const LOSS_PAIRS = 'pairs';

    /** @var string Scale results in the figures below the warning threshold of those with an administered item. */
    public const LOSS_SCALES = 'scales';

    /** @var int The default warning threshold in percent. */
    public const DEFAULT_THRESHOLD = 80;

    /**
     * The warning threshold: below this share of what there should be, a loss is said.
     *
     * @return int Percent, 0 to 100.
     */
    public static function threshold(): int {
        $value = get_config('local_catquizlab', 'coverage_warning');

        return $value === false || $value === '' ? self::DEFAULT_THRESHOLD : max(0, min(100, (int) $value));
    }

    /**
     * The sittings of a selection, from the plan to the valid ones.
     *
     * @param results_query $query The selection; read once if it has not been.
     * @return array<mixed> planned, scheduled, started, failed, cancelled, collected, valid, invalid, unknown, unknownreasons,
     *      engine (the engine's verdicts: valid, invalid, unknown), invalidreasons (code => n),
     *      runs (run id => strategy, cellkey, planned, scheduled, started, failed, cancelled, collected, valid),
     *      strategies (strategy => the same, summed), runids, filter, rule, pairs (complete, twins, strategies).
     */
    public static function funnel(results_query $query): array {
        // The filter as this reader gave it: one snapshot serves a default said and the same default left out.
        return ['filter' => $query->get_filter()]
            + $query->snapshot('funnel', [self::threshold()], static fn(): array => self::compute($query));
    }

    /**
     * funnel(), computed.
     *
     * @param results_query $query The selection.
     * @return array<mixed>
     */
    protected static function compute(results_query $query): array {
        global $DB;

        $runs = $query->runs();
        $counts = $query->validity_counts();
        $perrun = [];
        // The runs' rows in one read (#199 AK02: one get_record a run).
        $records = [];
        $configs = [];
        foreach (array_chunk(array_map('intval', array_keys($runs)), 500) as $chunk) {
            $records += $DB->get_records_list('local_catquizlab_run', 'id', $chunk);
        }
        foreach ($runs as $runid => $run) {
            $record = $records[(int) $runid] ?? null;
            $definition = $record ? run_registry::definition_for($record, $configs) : [];
            $perrun[(int) $runid] = [
                'strategy' => (string) $run['strategy'],
                'cellkey' => (string) $run['cellkey'],
                // What the design says; where a run keeps no definition, what was scheduled.
                'planned' => $definition !== [] ? person_generator::planned_count($definition) : null,
                // Failed technically, and apart from it closed by an operator (#166).
                'scheduled' => 0, 'started' => 0, 'failed' => 0, 'cancelled' => 0, 'collected' => 0,
                // Finished without a trace (#138): waiting for it, or — from versions before 0.7.47 — stored as
                // collected without one. Neither is a result; both are said.
                'tracepending' => 0, 'withouttrace' => 0,
                // Collected, and left out of the analyses for their provenance (#168 AK3): another sitting's progress.
                'excluded' => 0,
                'valid' => (int) ($counts['byrun'][$runid]['valid'] ?? 0),
                'evaluated' => (int) ($counts['byrun'][$runid]['total'] ?? 0),
            ];
        }
        if ($perrun !== []) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($perrun), SQL_PARAMS_NAMED, 'run');
            $rows = $DB->get_recordset_sql(
                "SELECT MIN(id) AS id, runid, status,
                        CASE WHEN tries > 0 OR engineattemptid > 0 THEN 1 ELSE 0 END AS begun,
                        CASE WHEN tracejson IS NOT NULL THEN 1 ELSE 0 END AS traced,
                        COUNT(1) AS n
                   FROM {local_catquizlab_attempt}
                  WHERE runid {$insql}
               GROUP BY runid, status,
                        CASE WHEN tries > 0 OR engineattemptid > 0 THEN 1 ELSE 0 END,
                        CASE WHEN tracejson IS NOT NULL THEN 1 ELSE 0 END",
                $params
            );
            foreach ($rows as $row) {
                $runid = (int) $row->runid;
                $n = (int) $row->n;
                $status = (int) $row->status;
                $entry = $perrun[$runid];
                $entry['scheduled'] += $n;
                if ($status !== attempt_scheduler::STATUS_QUEUED || (int) $row->begun === 1) {
                    $entry['started'] += $n;
                }
                if ($status === attempt_scheduler::STATUS_FAILED) {
                    $entry['failed'] += $n;
                }
                if ($status === attempt_scheduler::STATUS_CANCELLED) {
                    $entry['cancelled'] += $n;
                }
                if (
                    in_array($status, [attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED], true)
                    && (int) $row->traced === 1
                ) {
                    $entry['collected'] += $n;
                } else if (in_array($status, [attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED], true)) {
                    $entry['withouttrace'] += $n;
                }
                if ($status === attempt_scheduler::STATUS_TRACEPENDING) {
                    $entry['tracepending'] += $n;
                }
                $perrun[$runid] = $entry;
            }
            $rows->close();
            $excludedbyrun = progress_provenance::excluded_counts(array_keys($perrun));
            foreach (array_keys($perrun) as $runid) {
                $excluded = $excludedbyrun[(int) $runid] ?? 0;
                $entry = $perrun[$runid];
                $entry['excluded'] = $excluded;
                $entry['collected'] -= $excluded;
                $perrun[$runid] = $entry;
            }
        }

        $total = ['planned' => 0, 'scheduled' => 0, 'started' => 0, 'failed' => 0, 'cancelled' => 0, 'collected' => 0,
            'valid' => 0, 'tracepending' => 0, 'withouttrace' => 0, 'excluded' => 0];
        $strategies = [];
        foreach ($perrun as $runid => $run) {
            $planned = $run['planned'] ?? $run['scheduled'];
            $perrun[$runid]['planned'] = $planned;
            $strategy = $run['strategy'];
            $strategies[$strategy] = $strategies[$strategy] ?? ['runs' => 0] + array_fill_keys(array_keys($total), 0);
            $strategies[$strategy]['runs']++;
            foreach (array_keys($total) as $key) {
                $value = $key === 'planned' ? $planned : $run[$key];
                $total[$key] += $value;
                $strategies[$strategy][$key] += $value;
            }
        }
        // The planned runs whose rows are missing (#186 AK05): planned, never scheduled or collected — in the planned
        // count of their strategy and of the whole, said apart as not created.
        $notcreated = $query->notcreated();
        $total['notcreated'] = 0;
        foreach ($notcreated as $cell) {
            $strategy = $cell['strategy'];
            $strategies[$strategy] = $strategies[$strategy] ?? ['runs' => 0] + array_fill_keys(array_keys($total), 0);
            $strategies[$strategy]['notcreated'] = ($strategies[$strategy]['notcreated'] ?? 0) + $cell['sittings'];
            $strategies[$strategy]['planned'] += $cell['sittings'];
            $total['planned'] += $cell['sittings'];
            $total['notcreated'] += $cell['sittings'];
        }
        ksort($strategies);

        return $total + [
            'notcreatedruns' => count($notcreated),
            'invalid' => (int) $counts['invalid'],
            // Not judgeable — no verdict — kept apart from invalid (AK 7).
            'unknown' => (int) ($counts['unknown'] ?? 0),
            'unknownreasons' => (array) ($counts['unknownreasons'] ?? []),
            // The engine's own verdict, whatever rule decides (#112, #115): three counts that add up to evaluated.
            'engine' => [
                'valid' => (int) ($counts['enginevalid'] ?? 0),
                'invalid' => (int) ($counts['engineinvalid'] ?? 0),
                'unknown' => (int) ($counts['engineunknown'] ?? 0),
            ],
            'evaluated' => (int) $counts['total'],
            'invalidreasons' => (array) $counts['invalidreasons'],
            'runs' => $perrun,
            'strategies' => $strategies,
            'runids' => array_keys($perrun),
            'filter' => $query->get_filter(),
            'rule' => (string) ($query->get_filter()['validityrule'] ?? engine_validity::RULE_UNIFORM),
            'pairs' => $query->twin_completeness(),
        ];
    }

    /**
     * Where the design has lost something — each as a code and what it concerns.
     *
     * @param mixed[] $funnel From funnel().
     * @param mixed[]|null $scales A scale coverage (results_query::scale_coverage()), on views made of scale results.
     * @param int|null $threshold The warning threshold in percent; the setting by default.
     * @return array<array<mixed>> Each: code, a (the string's parameters).
     */
    public static function design_loss(array $funnel, ?array $scales = null, ?int $threshold = null): array {
        $threshold = $threshold ?? self::threshold();
        $losses = [];
        $percent = static fn(int $n, int $of): string => $of > 0 ? format_float(100 * $n / $of, 1) : '0';
        foreach ($funnel['strategies'] as $strategy => $s) {
            $label = strategy_catalog::has($strategy) ? strategy_catalog::label($strategy) : $strategy;
            $baseline = in_array(mode_detection::role($strategy), mode_detection::BASELINES, true);
            if ($s['collected'] === 0) {
                $losses[] = ['code' => self::LOSS_NOTHING_COLLECTED, 'a' => ['what' => $label, 'planned' => $s['planned'],
                    'failed' => $s['failed']]];
            } else if ($s['valid'] === 0) {
                $losses[] = ['code' => $baseline ? self::LOSS_BASELINE : self::LOSS_NOTHING_VALID,
                    'a' => ['what' => $label, 'collected' => $s['collected'], 'planned' => $s['planned']]];
            }
        }
        foreach ($funnel['runs'] as $runid => $run) {
            $strategy = $funnel['strategies'][$run['strategy']] ?? null;
            // A strategy lost altogether has been said; a run of it need not be said again.
            if ($strategy !== null && ($strategy['collected'] === 0 || $strategy['valid'] === 0)) {
                continue;
            }
            if ($run['planned'] > 0 && 100 * $run['valid'] < $threshold * $run['planned']) {
                $losses[] = ['code' => self::LOSS_COVERAGE, 'a' => ['run' => $runid, 'cell' => $run['cellkey'],
                    'valid' => $run['valid'], 'planned' => $run['planned'],
                    'percent' => $percent($run['valid'], $run['planned']), 'threshold' => $threshold]];
            }
        }
        $pairs = $funnel['pairs'] ?? null;
        if ($pairs !== null && $pairs['strategies'] > 1 && $pairs['twins'] > 0 && $pairs['complete'] < $pairs['twins']) {
            $losses[] = ['code' => self::LOSS_PAIRS, 'a' => ['complete' => $pairs['complete'], 'twins' => $pairs['twins'],
                'strategies' => $pairs['strategies'], 'percent' => $percent($pairs['complete'], $pairs['twins'])]];
        }
        if ($scales !== null && (int) $scales['measured'] > 0) {
            $valid = (int) ($scales['chain']['valid'] ?? $scales['included']);
            if (100 * $valid < $threshold * (int) $scales['measured']) {
                $losses[] = ['code' => self::LOSS_SCALES, 'a' => ['included' => $valid, 'measured' => $scales['measured'],
                    'percent' => $percent($valid, (int) $scales['measured']), 'threshold' => $threshold]];
            }
        }

        return $losses;
    }

    /**
     * A loss as a sentence.
     *
     * @param mixed[] $loss One of design_loss()'s.
     * @return string
     */
    public static function message(array $loss): string {
        return get_string('population:loss_' . $loss['code'], 'local_catquizlab', (object) $loss['a']);
    }

    /**
     * The population as an export's metadata carries it: counts, reasons, losses — machine-readable.
     *
     * @param results_query $query The selection.
     * @param mixed[]|null $scales A scale coverage, where the export is made of scale results.
     * @return array<mixed>
     */
    public static function metadata(results_query $query, ?array $scales = null): array {
        $funnel = self::funnel($query);
        $out = [
            'attempts' => array_intersect_key($funnel, array_flip(['planned', 'scheduled', 'started', 'failed',
                'cancelled', 'collected', 'evaluated', 'valid', 'invalid', 'unknown', 'tracepending', 'withouttrace',
                'excluded'])),
            'invalidreasons' => $funnel['invalidreasons'],
            // Not judgeable is not invalid (#112 AK 7); an export of 250 unknown sittings says so (#115).
            'engineverdicts' => $funnel['engine'] + ['unknownreasons' => $funnel['unknownreasons']],
            'validityrule' => $funnel['rule'],
            'validityshown' => (string) ($funnel['filter']['validity'] ?? result_validity::VALID),
            'strategies' => $funnel['strategies'],
            'runs' => $funnel['runs'],
            'runids' => $funnel['runids'],
            'twins' => $funnel['pairs'],
            'warningthreshold' => self::threshold(),
            // Sittings measured again (#215), once each in every figure above: by how they ended the first time.
            'remeasured' => array_count_values(array_column(remeasure::of_sittings($funnel['runids']), 'originalend')),
            'designloss' => array_map(
                static fn(array $loss): array => ['code' => $loss['code']] + $loss['a'],
                self::design_loss($funnel, $scales)
            ),
        ];
        if ($scales !== null) {
            $out['scales'] = [
                'withadministereditem' => (int) $scales['measured'],
                'fromvalidattempts' => (int) ($scales['chain']['fromvalid'] ?? 0),
                'withtruthandestimate' => (int) ($scales['chain']['paired'] ?? 0),
                'valid' => (int) ($scales['chain']['valid'] ?? 0),
                'included' => (int) $scales['included'],
                'withstandarderror' => (int) ($scales['chain']['withse'] ?? 0),
                'unknownitemcount' => (int) $scales['unknownitems'],
                'estimatedwithoutitem' => (int) $scales['withoutitems'],
                'excluded' => ['frominvalidattempt' => (int) $scales['frominvalid'],
                    'unestimated' => (int) $scales['unestimated']] + (array) $scales['reasons'],
                'itemcountsources' => (array) $scales['sources'],
                'itemcountdiagnosis' => (array) $scales['diagnosis'],
            ];
        }

        return $out;
    }
}
