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
 * Robustness: how far a disturbed pool moves the outcomes.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Compares each pool variant against the ideal pool.
 *
 * A robustness figure is a difference, and a difference is only meaningful if
 * everything except the disturbance is held constant. So the reference is not
 * "all ideal-pool runs" but the ideal-pool runs that share the same tier,
 * strategy, model, stratum and severity as the cell being judged. Comparing a
 * shifted pool under one strategy against an ideal pool under another would
 * report the strategy difference as a robustness effect.
 *
 * Cells with no matching reference are reported as having none, rather than
 * being silently compared against whatever was nearest.
 */
class robustness_analysis {
    /** @var string The variant every other variant is measured against. */
    public const REFERENCE_VARIANT = 'ideal';

    /** @var string[] The coordinates that must match between a cell and its reference. */
    public const MATCH_ON = ['tier', 'strategy', 'model', 'stratum', 'severity'];

    /**
     * The global outcomes robustness is reported on.
     *
     * @return array<string, string> Metric key => language string key.
     */
    public static function global_metrics(): array {
        return [
            'rmse'          => 'metric:rmse',
            'bias'          => 'metric:bias',
            'correlation'   => 'metric:correlation',
            'se'            => 'metric:se',
            'nitems'        => 'metric:testlength',
            'stopsuccess'   => 'metric:stopsuccess',
            'runtimems'     => 'metric:runtime',
        ];
    }

    /**
     * The local outcomes robustness is reported on.
     *
     * @return array<string, string> Metric key => language string key.
     */
    public static function local_metrics(): array {
        return [
            'localrmse'   => 'metric:localrmse',
            'localbias'   => 'metric:localbias',
            'within1se'   => 'metric:within1se',
            'within2se'   => 'metric:within2se',
            'spearman'    => 'metric:spearman',
            'top3'        => 'metric:top3',
            'ndcg3'       => 'metric:ndcg3',
        ];
    }

    /** @var string The rule the local outcomes of the cells being computed are valid by. */
    protected static string $rule = engine_validity::RULE_UNIFORM;

    /**
     * cells() of a selection, from its snapshot where its runs have finished (#199 AK04).
     *
     * @param results_query $query The selection.
     * @return array<mixed>|null Null where the selection has no observation.
     */
    public static function cells_of(results_query $query): ?array {
        return $query->snapshot('robustness', [], static function () use ($query): ?array {
            // Without their item lists, which no figure here reads (#147): six hundred items of nine thousand sittings
            // were most of what this tab held. Of a sitting of an ended run only what the figures read: its scale
            // results are stored with its run (kept_scale_rows).
            $rule = (string) ($query->get_filter()['validityrule'] ?? engine_validity::RULE_UNIFORM);
            $maps = $query->scale_maps();
            $kept = new kept_scale_rows(array_map(
                static fn(array $run): int => (int) $run['experimentid'],
                $query->runs()
            ), $maps, $rule);
            $fields = array_flip(self::FIELDS);
            $grouped = [];
            foreach ($query->each_observation() as $observation) {
                unset($observation['items']);
                $key = self::cell_key($observation);
                // The first says what the cell is.
                $grouped[$key][] = isset($grouped[$key]) && $kept->has((int) $observation['runid'])
                    ? array_intersect_key($observation, $fields) : $observation;
            }
            self::$rule = $rule;

            return $grouped === [] ? null : self::compare($grouped, $maps, $kept);
        });
    }

    /** @var string[] What the figures of a cell read of a sitting beside its scale results. */
    protected const FIELDS = ['runid', 'attemptid', 'personid', 'valid', 'strategy', 'error', 'stopreached', 'truetheta',
        'esttheta', 'se', 'nitems', 'runtimems', 'twinid', 'replication'];

    /**
     * Compute the outcomes of every cell, and the deltas against its reference.
     *
     * @param mixed[] $observations Rows from {@see results_query::observations()}.
     * @param mixed[] $scalemaps Run id => scale map, for the local outcomes.
     * @param string $rule Which verdict decides a scale result's validity: uniform rules or the engine's own.
     * @return array<array<mixed>> One row per cell, with 'outcomes', 'deltas' and 'reference'.
     */
    public static function cells(
        array $observations,
        array $scalemaps = [],
        string $rule = engine_validity::RULE_UNIFORM
    ): array {
        self::$rule = $rule;
        $grouped = [];
        foreach ($observations as $observation) {
            $grouped[self::cell_key($observation)][] = $observation;
        }

        return self::compare($grouped, $scalemaps);
    }

    /**
     * The cells of grouped observations, each beside its reference.
     *
     * @param mixed[] $grouped Cell key => its observations.
     * @param mixed[] $scalemaps Run id => scale map.
     * @param kept_scale_rows|null $kept The scale results of the runs that have ended, where they are stored.
     * @return array<array<mixed>>
     */
    protected static function compare(array $grouped, array $scalemaps, ?kept_scale_rows $kept = null): array {
        $cells = [];
        foreach ($grouped as $key => $members) {
            $first = $members[0];
            $cells[$key] = [
                'key'         => $key,
                'variant'     => $first['variant'],
                'strength'    => $first['strength'] ?? null,
                'tier'        => $first['tier'],
                'strategy'    => $first['strategy'],
                'model'       => $first['model'],
                'stratum'     => $first['stratum'],
                'severity'    => $first['severity'],
                'n'           => count($members),
                'outcomes'    => self::outcomes($members, $scalemaps, $kept),
                'deltas'      => [],
                'reference'   => null,
                'isreference' => $first['variant'] === self::REFERENCE_VARIANT,
            ];
        }

        // Index the references by everything except the variant and its strength.
        $references = [];
        foreach ($cells as $cell) {
            if ($cell['isreference']) {
                $references[self::reference_key($cell)] = $cell;
            }
        }

        foreach ($cells as $key => $cell) {
            if ($cell['isreference']) {
                continue;
            }
            $reference = $references[self::reference_key($cell)] ?? null;
            if ($reference === null) {
                // Without a matching ideal-pool cell there is nothing to
                // subtract; inventing a reference would fabricate the effect.
                continue;
            }
            $cells[$key]['reference'] = $reference['key'];
            $cells[$key]['deltas'] = self::deltas($cell['outcomes'], $reference['outcomes']);
        }

        return array_values($cells);
    }

    /**
     * The outcomes of one cell.
     *
     * @param mixed[] $members The cell's observations.
     * @param mixed[] $scalemaps Run id => scale map.
     * @param kept_scale_rows|null $kept The scale results of the runs that have ended, where they are stored.
     * @return array<string, float|null> Metric key => value.
     */
    public static function outcomes(array $members, array $scalemaps = [], ?kept_scale_rows $kept = null): array {
        $errors = [];
        $stopped = 0;
        foreach ($members as $member) {
            // No estimate, no error (#156 AK7): never an error of minus the true ability.
            if (isset($member['error']) && is_numeric($member['error'])) {
                $errors[] = (float) $member['error'];
            }
            $stopped += $member['stopreached'] ? 1 : 0;
        }
        $n = max(1, count($members));

        $outcomes = [
            'rmse'        => $errors === [] ? null : round(
                sqrt(array_sum(array_map(static fn(float $e): float => $e * $e, $errors)) / count($errors)),
                6
            ),
            'bias'        => results_query::summarise($members, 'error')['mean'],
            'correlation' => metrics::ability_recovery($members)['correlation'],
            'se'          => results_query::summarise($members, 'se')['mean'],
            'nitems'      => results_query::summarise($members, 'nitems')['mean'],
            'stopsuccess' => round($stopped / $n, 6),
            'runtimems'   => results_query::summarise($members, 'runtimems')['mean'],
        ];

        return $outcomes + self::local_outcomes($members, $scalemaps, $kept);
    }

    /**
     * The local outcomes of one cell.
     *
     * @param mixed[] $members The cell's observations.
     * @param mixed[] $scalemaps Run id => scale map.
     * @param kept_scale_rows|null $kept The scale results of the runs that have ended, where they are stored.
     * @return array<string, float|null>
     */
    protected static function local_outcomes(array $members, array $scalemaps, ?kept_scale_rows $kept = null): array {
        $empty = [
            'localn' => 0,
            'localrmse' => null, 'localbias' => null,
            'within1se' => null, 'within2se' => null,
            'spearman'  => null, 'top3' => null, 'ndcg3' => null,
        ];
        if ($scalemaps === []) {
            return $empty;
        }

        // Read as they are summarised, not held (#147): a cell of nine thousand sittings of twenty subscales held a
        // hundred and eighty thousand rows. Their digests and profiles fetched two hundred sittings at a time, not one
        // query each.
        $rankings = [];
        $rows = (static function () use ($members, $scalemaps, $kept, &$rankings): \Generator {
            foreach (array_chunk($members, 200) as $chunk) {
                results_query::prefetch(array_values(array_filter(
                    $chunk,
                    static fn(array $m): bool => $kept === null || !$kept->has((int) $m['runid'])
                )));
                foreach ($chunk as $member) {
                    $map = $scalemaps[$member['runid']] ?? [];
                    if ($map === []) {
                        continue;
                    }
                    // Valid scale results of valid sittings only, as every local figure (#112).
                    $valid = $kept !== null && $kept->has((int) $member['runid']) ? $kept->of($member)
                        : local_analysis::valid_rows($member + results_query::detail($member), $map, self::$rule);
                    yield from $valid;
                    $ranking = local_analysis::ranking($valid, (string) $member['strategy']);
                    if ($ranking !== null) {
                        $rankings[] = $ranking;
                    }
                }
            }
            results_query::prefetch([]);
        })();
        $summary = local_analysis::summarise($rows);

        if ($summary['n'] === 0) {
            return $empty;
        }
        $aggregate = local_analysis::aggregate_ranking($rankings);

        return [
            // How many valid scale results the local figures of the cell are made of.
            'localn'    => $summary['n'],
            'localrmse' => $summary['rmse'],
            'localbias' => $summary['bias'],
            'within1se' => $summary['within1se'],
            'within2se' => $summary['within2se'],
            'spearman'  => $aggregate['spearman']['mean'] ?? null,
            'top3'      => $aggregate['topk'][3]['agreement']['mean'] ?? null,
            'ndcg3'     => $aggregate['topk'][3]['ndcg']['mean'] ?? null,
        ];
    }

    /**
     * The differences between a cell's outcomes and its reference's.
     *
     * @param mixed[] $outcomes The cell's outcomes.
     * @param mixed[] $reference The reference's outcomes.
     * @return array<string, float|null>
     */
    public static function deltas(array $outcomes, array $reference): array {
        $deltas = [];
        foreach ($outcomes as $metric => $value) {
            $base = $reference[$metric] ?? null;
            $deltas[$metric] = ($value === null || $base === null) ? null : round($value - $base, 6);
        }

        return $deltas;
    }

    /**
     * Whether a larger value of a metric is a better outcome.
     *
     * The robustness view has to colour a delta as improvement or degradation,
     * and the direction is not the same for every metric: more error is worse,
     * more agreement is better, and a longer test is a cost rather than a
     * defect.
     *
     * @param string $metric The metric key.
     * @return int 1 when higher is better, -1 when lower is better, 0 when it is neutral.
     */
    public static function direction(string $metric): int {
        $higherisbetter = ['correlation', 'stopsuccess', 'within1se', 'within2se', 'spearman', 'top3', 'ndcg3'];
        $lowerisbetter = ['rmse', 'se', 'localrmse'];

        if (in_array($metric, $higherisbetter, true)) {
            return 1;
        }
        if (in_array($metric, $lowerisbetter, true)) {
            return -1;
        }

        // Bias, test length and runtime are costs or signed quantities: a
        // reader has to see the number, not a verdict.
        return 0;
    }

    /**
     * Cells of one variant, ordered by disturbance strength.
     *
     * @param mixed[] $cells Rows from {@see self::cells()}.
     * @param string $variant The variant.
     * @return array<array<mixed>> The cells, ascending by strength.
     */
    public static function by_strength(array $cells, string $variant): array {
        $selected = array_values(array_filter(
            $cells,
            static fn(array $cell): bool => $cell['variant'] === $variant && $cell['strength'] !== null
        ));
        usort($selected, static fn(array $a, array $b): int => $a['strength'] <=> $b['strength']);

        return $selected;
    }

    /**
     * The variants present, excluding the reference.
     *
     * @param mixed[] $cells Rows from {@see self::cells()}.
     * @return string[]
     */
    public static function variants(array $cells): array {
        $variants = [];
        foreach ($cells as $cell) {
            if (!$cell['isreference']) {
                $variants[$cell['variant']] = true;
            }
        }
        ksort($variants);

        return array_keys($variants);
    }

    /**
     * The identifying key of a cell.
     *
     * @param mixed[] $observation An observation.
     * @return string
     */
    protected static function cell_key(array $observation): string {
        $parts = [];
        foreach (self::MATCH_ON as $field) {
            $parts[] = (string) ($observation[$field] ?? '');
        }
        $parts[] = (string) ($observation['variant'] ?? '');
        $parts[] = (string) ($observation['strength'] ?? '');

        return implode('|', $parts);
    }

    /**
     * The key a cell looks its reference up by: everything but the disturbance.
     *
     * @param mixed[] $cell A cell.
     * @return string
     */
    protected static function reference_key(array $cell): string {
        $parts = [];
        foreach (self::MATCH_ON as $field) {
            $parts[] = (string) ($cell[$field] ?? '');
        }

        return implode('|', $parts);
    }
}
