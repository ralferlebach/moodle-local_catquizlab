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
 * Subscale evaluator: per-subscale DPF diagnostics against the ground truth.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Evaluates how well the CAT engine recovers a person's subscale profile (DPF).
 *
 * The collect step stores the engine's per-scale ability estimates on the trace
 * (scaleabilities); the scale map links each engine scale to a profile subscale;
 * and the person's ground-truth profile holds the true subscale abilities. This
 * class aligns estimate and truth per subscale and runs the {@see diagnostics}
 * measures — a deficit being a subscale below the person's global level (the DPF
 * definition). {@see self::evaluate_person()} is pure and testable;
 * {@see self::evaluate_run()} aggregates across a run and stores dpf_* result rows.
 */
class subscale_evaluator {
    /** @var int[] The k values every evaluation reports at once. */
    public const TOPK_VALUES = [1, 3, 5, 10];

    /**
     * Flatten a person's profile into a subscale map plus the global ability.
     *
     * @param mixed[] $profile The decoded profilejson.
     * @return array{global: float, subscales: array<string, float>} keyed "category:subscale".
     */
    public static function profile_subscales(array $profile): array {
        $subscales = [];
        foreach ($profile['categories'] ?? [] as $category) {
            $c = (int) ($category['index'] ?? 0);
            foreach ($category['subscales'] ?? [] as $subscale) {
                $s = (int) ($subscale['index'] ?? 0);
                $subscales[$c . ':' . $s] = (float) ($subscale['theta'] ?? 0.0);
            }
        }
        return ['global' => (float) ($profile['global'] ?? 0.0), 'subscales' => $subscales];
    }

    /**
     * Map engine ability estimates to profile subscale keys via the scale map.
     *
     * @param mixed[] $scaleabilities Map of engine catscale id to estimated ability.
     * @param mixed[] $scalemapindex Map of engine catscale id to "category:subscale".
     * @return array<string, float> Estimated ability keyed "category:subscale".
     */
    public static function estimate_subscales(array $scaleabilities, array $scalemapindex): array {
        $estimates = [];
        foreach ($scaleabilities as $catscaleid => $ability) {
            $key = $scalemapindex[(int) $catscaleid] ?? null;
            if ($key !== null) {
                $estimates[$key] = (float) $ability;
            }
        }
        return $estimates;
    }

    /**
     * Evaluate one person's subscale recovery.
     *
     * @param mixed[] $profile The person's decoded profile.
     * @param mixed[] $scaleabilities The trace's per-scale ability estimates.
     * @param mixed[] $scalemapindex The engine-scale to subscale-key map.
     * @param mixed[] $options 'threshold' (deficit reference; defaults to global) and 'topk'.
     * @return array<mixed>|null The person's diagnostics, or null with fewer than two aligned subscales.
     */
    public static function evaluate_person(
        array $profile,
        array $scaleabilities,
        array $scalemapindex,
        array $options = []
    ): ?array {
        $truth = self::profile_subscales($profile);
        $estmap = self::estimate_subscales($scaleabilities, $scalemapindex);

        $keys = array_values(array_intersect(array_keys($truth['subscales']), array_keys($estmap)));
        sort($keys);
        if (count($keys) < 2) {
            return null;
        }

        $true = [];
        $est = [];
        foreach ($keys as $key) {
            $true[] = $truth['subscales'][$key];
            $est[] = $estmap[$key];
        }

        // Two reference systems, deliberately kept apart. The true labels are
        // built from ground truth; the estimated labels must be built from the
        // estimate alone. Classifying the estimate against the true global
        // ability — as this did — hands ground truth to the diagnostic output
        // being evaluated, so the measured detection quality is partly the
        // simulation telling itself the answer.
        $trueglobal = (float) $truth['global'];
        $estglobal = isset($options['estglobal'])
            ? (float) $options['estglobal']
            : self::estimated_global($est);

        $truedeltas = array_map(static fn(float $v): float => $v - $trueglobal, $true);
        $estdeltas = array_map(static fn(float $v): float => $v - $estglobal, $est);

        // A deficit is a deviation below the person's own global level, so the
        // threshold applies to the deviation and is the same on both sides.
        $threshold = -abs((float) ($options['threshold'] ?? 0.0));
        $k = (int) ($options['topk'] ?? 3);
        $truelabels = diagnostics::deficit_labels($truedeltas, $threshold);
        $estlabels = diagnostics::deficit_labels($estdeltas, $threshold);
        $confusion = diagnostics::confusion($truelabels, $estlabels);
        $pr = diagnostics::precision_recall_at_k($truelabels, $estdeltas, $k);

        // Several k at once: a strategy that finds the single worst subscale
        // and one that finds the worst five are different achievements, and a
        // single configured k hides which of the two happened.
        $perk = [];
        foreach (self::TOPK_VALUES as $kvalue) {
            if ($kvalue > count($truedeltas)) {
                continue;
            }
            $rates = diagnostics::precision_recall_at_k($truelabels, $estdeltas, $kvalue);
            $perk['topk' . $kvalue] = diagnostics::topk_agreement($truedeltas, $estdeltas, $kvalue)['fraction'];
            $perk['ndcg' . $kvalue] = diagnostics::ndcg_at_k($truedeltas, $estdeltas, $kvalue);
            $perk['precision' . $kvalue] = $rates['precision'];
            $perk['recall' . $kvalue] = $rates['recall'];
        }

        return $perk + [
            'spearman'   => diagnostics::spearman($truedeltas, $estdeltas),
            'topk'       => diagnostics::topk_agreement($truedeltas, $estdeltas, $k)['fraction'],
            'ndcg'       => diagnostics::ndcg_at_k($truedeltas, $estdeltas, $k),
            'confusion'  => [$confusion['tp'], $confusion['fp'], $confusion['fn'], $confusion['tn']],
            'precision'  => $pr['precision'],
            'recall'     => $pr['recall'],
            // Persisted so the two reference systems can be checked after the
            // fact rather than taken on trust.
            'truedeltas' => array_map(static fn(float $v): float => round($v, 6), $truedeltas),
            'estdeltas'  => array_map(static fn(float $v): float => round($v, 6), $estdeltas),
        ];
    }

    /**
     * The estimated global ability a set of subscale estimates implies.
     *
     * Used when the caller does not supply the engine's own global estimate.
     * The mean of the estimated subscale abilities is an estimate-only
     * reference — the point is that no ground-truth value enters here.
     *
     * @param mixed[] $estimates The estimated subscale abilities.
     * @return float
     */
    protected static function estimated_global(array $estimates): float {
        $n = count($estimates);

        return $n > 0 ? array_sum($estimates) / $n : 0.0;
    }

    /**
     * Evaluate a run's subscale recovery and store dpf_* result rows.
     *
     * @param int $runid The run.
     * @param mixed[] $options See evaluate_person.
     * @return array<mixed> The aggregated DPF summary.
     */
    public static function evaluate_run(int $runid, array $options = []): array {
        // In batches bounded by bytes (#147): the whole run at once was more than a request's memory for long
        // sittings, and on MySQL/MariaDB the driver holds a whole result in PHP's memory.
        $rows = (static function () use ($runid): \Generator {
            $batches = trace_reader::batches(
                'a.runid = :runid AND a.tracejson IS NOT NULL',
                ['runid' => $runid],
                'a.id, ' . trace_reader::digest_fields('a') . ', p.profilejson',
                'JOIN {local_catquizlab_person} p ON p.id = a.personid',
                true
            );
            foreach ($batches as $batch) {
                foreach ($batch as $row) {
                    yield $row;
                    $row->tracejson = null;
                    $row->digestjson = null;
                }
            }
        })();
        $summary = self::summarise($rows, self::scalemap_index($runid), $options);
        self::persist($runid, $summary);

        return $summary;
    }

    /**
     * The diagnostics of a list of sittings. Reads and writes nothing.
     *
     * @param iterable $rows The sittings, each with its trace or digest and the person's profile (JSON). (Shape: iterable<mixed>.)
     * @param string[] $scalemapindex Engine scale => "category:subscale".
     * @param mixed[] $options See evaluate_person.
     * @return array<mixed> The aggregated DPF summary.
     */
    public static function summarise(iterable $rows, array $scalemapindex, array $options = []): array {
        $people = [];
        // Sittings whose global reference is not known (#197 AK03): no deviation, no person in the figures; and
        // older traces without a final θ, measured against the mean of their subscale estimates, said apart.
        $unknownreference = 0;
        $meanreference = 0;
        foreach ($rows as $row) {
            // The digest is enough: the end estimates per scale (#147).
            $trace = trace_digest::decode($row);
            $profile = json_decode((string) $row->profilejson, true);
            $scaleabilities = isset($trace['scaleabilities']) ? $trace['scaleabilities'] : [];

            // The engine's own global estimate is the right reference for the
            // estimated deviations. Falling back to the mean of the subscale
            // estimates keeps this working for traces that predate it, and
            // still uses no ground truth.
            $peroptions = $options;
            // The final θ from the same decision as the results row (#197 AK03). One that contradicts the engine is
            // not replaced by the mean of the subscale estimates: that fallback is for traces without a final θ.
            $finaltheta = se_source::theta($trace);
            if ($finaltheta !== null) {
                $peroptions['estglobal'] = $finaltheta;
            } else if (($trace['finalthetasource'] ?? '') === se_source::CONFLICT) {
                $unknownreference++;
                continue;
            } else {
                $meanreference++;
            }

            $result = self::evaluate_person((array) $profile, (array) $scaleabilities, $scalemapindex, $peroptions);
            if ($result !== null) {
                $people[] = $result;
            }
        }

        return self::aggregate($people) + ['unknownreference' => $unknownreference, 'meanreference' => $meanreference];
    }

    /**
     * Build the engine-scale to subscale-key map for a run.
     *
     * @param int $runid The run.
     * @return array<int, string>
     */
    protected static function scalemap_index(int $runid): array {
        global $DB;

        $rows = $DB->get_records(
            'local_catquizlab_scalemap',
            ['runid' => $runid, 'level' => scale_provisioner::LEVEL_SUBSCALE],
            '',
            'id, catscaleid, categoryindex, subscaleindex'
        );

        $index = [];
        foreach ($rows as $row) {
            if ($row->categoryindex !== null && $row->subscaleindex !== null) {
                $index[(int) $row->catscaleid] = (int) $row->categoryindex . ':' . (int) $row->subscaleindex;
            }
        }
        return $index;
    }

    /**
     * Aggregate per-person diagnostics into a run summary.
     *
     * @param mixed[] $people The per-person diagnostics.
     * @return array<mixed>
     */
    protected static function aggregate(array $people): array {
        $confusion = self::pool_confusion($people);
        $precision = self::rate($confusion['tp'], $confusion['fp']);
        $recall = self::rate($confusion['tp'], $confusion['fn']);
        $f1 = self::f1($precision, $recall);

        // The recovery of the local deviations themselves, not only their
        // ranking. A strategy can order the subscales correctly and still get
        // every deviation wrong by a logit, and the article asks for both.
        $errors = [];
        foreach ($people as $person) {
            foreach ($person['truedeltas'] ?? [] as $index => $truedelta) {
                $estdelta = $person['estdeltas'][$index] ?? null;
                if ($estdelta !== null) {
                    $errors[] = (float) $estdelta - (float) $truedelta;
                }
            }
        }
        $localn = count($errors);
        $localbias = $localn > 0 ? array_sum($errors) / $localn : null;
        $localrmse = $localn > 0
            ? sqrt(array_sum(array_map(static fn(float $e): float => $e * $e, $errors)) / $localn)
            : null;

        $multik = [];
        foreach (self::TOPK_VALUES as $k) {
            $agreement = self::mean(array_column($people, 'topk' . $k));
            $ndcg = self::mean(array_column($people, 'ndcg' . $k));
            $precisionk = self::mean(array_column($people, 'precision' . $k));
            $recallk = self::mean(array_column($people, 'recall' . $k));
            if ($agreement === null && $ndcg === null) {
                // Fewer subscales than k: reporting a value would invent one.
                continue;
            }
            $multik[$k] = [
                'topk'      => $agreement,
                'ndcg'      => $ndcg,
                'precision' => $precisionk,
                'recall'    => $recallk,
            ];
        }

        return [
            'n'         => count($people),
            'spearman'  => self::mean(array_column($people, 'spearman')),
            'topk'      => self::mean(array_column($people, 'topk')),
            'ndcg'      => self::mean(array_column($people, 'ndcg')),
            'precision' => $precision === null ? null : round($precision, 6),
            'recall'    => $recall === null ? null : round($recall, 6),
            'f1'        => $f1 === null ? null : round($f1, 6),
            'confusion' => $confusion,
            'localn'    => $localn,
            'localbias' => $localbias === null ? null : round($localbias, 6),
            'localrmse' => $localrmse === null ? null : round($localrmse, 6),
            'multik'    => $multik,
        ];
    }

    /**
     * Pool the per-person confusion counts.
     *
     * @param mixed[] $people The per-person diagnostics.
     * @return array{tp: int, fp: int, fn: int, tn: int}
     */
    protected static function pool_confusion(array $people): array {
        $totals = ['tp' => 0, 'fp' => 0, 'fn' => 0, 'tn' => 0];
        foreach ($people as $person) {
            [$tp, $fp, $fn, $tn] = $person['confusion'];
            $totals['tp'] += $tp;
            $totals['fp'] += $fp;
            $totals['fn'] += $fn;
            $totals['tn'] += $tn;
        }
        return $totals;
    }

    /**
     * A hit rate tp / (tp + other), or null when the denominator is zero.
     *
     * @param int $tp True positives.
     * @param int $other The complementary count (fp for precision, fn for recall).
     * @return float|null
     */
    protected static function rate(int $tp, int $other): ?float {
        return ($tp + $other) > 0 ? $tp / ($tp + $other) : null;
    }

    /**
     * The harmonic mean of precision and recall, or null when undefined.
     *
     * @param float|null $precision Precision.
     * @param float|null $recall Recall.
     * @return float|null
     */
    protected static function f1(?float $precision, ?float $recall): ?float {
        if ($precision === null || $recall === null || ($precision + $recall) <= 0.0) {
            return null;
        }
        return 2.0 * $precision * $recall / ($precision + $recall);
    }

    /**
     * Mean of the non-null numeric values.
     *
     * @param mixed[] $values The values.
     * @return float|null
     */
    protected static function mean(array $values): ?float {
        $values = array_values(array_filter($values, static fn($v) => $v !== null));
        if ($values === []) {
            return null;
        }
        return round(array_sum($values) / count($values), 6);
    }

    /**
     * Persist the DPF summary as dpf_* result rows at run scope.
     *
     * @param int $runid The run.
     * @param mixed[] $summary The aggregated summary.
     * @return void
     */
    protected static function persist(int $runid, array $summary): void {
        global $DB;

        $now = time();
        $DB->delete_records('local_catquizlab_result', ['runid' => $runid, 'scope' => 'dpf']);
        foreach (self::rows($summary) as $row) {
            $DB->insert_record('local_catquizlab_result', (object) ($row + ['runid' => $runid, 'timecreated' => $now]));
        }
    }

    /**
     * The result rows of a DPF summary.
     *
     * @param mixed[] $summary The aggregated summary.
     * @return array<int, array{metric: string, scope: string, value: float|int|null, detailjson: string|null}>
     */
    public static function rows(array $summary): array {
        $scalars = [
            'dpf_n'         => $summary['n'],
            'dpf_spearman'  => $summary['spearman'],
            'dpf_topk'      => $summary['topk'],
            'dpf_ndcg'      => $summary['ndcg'],
            'dpf_precision' => $summary['precision'],
            'dpf_recall'    => $summary['recall'],
            'dpf_f1'        => $summary['f1'],
            'dpf_localn'    => $summary['localn'],
            'dpf_localbias' => $summary['localbias'],
            'dpf_localrmse' => $summary['localrmse'],
            // The denominators beside the figures (#197 AK03): without a global reference, and with the mean of the
            // subscale estimates as the reference of an older trace.
            'dpf_unknownreference' => $summary['unknownreference'] ?? 0,
            'dpf_meanreference' => $summary['meanreference'] ?? 0,
        ];
        foreach ($summary['multik'] as $k => $measures) {
            foreach ($measures as $name => $value) {
                $scalars['dpf_' . $name . '_k' . $k] = $value;
            }
        }
        $rows = [];
        foreach ($scalars as $metric => $value) {
            $rows[] = ['metric' => $metric, 'scope' => 'dpf', 'value' => $value, 'detailjson' => null];
        }
        $rows[] = ['metric' => 'dpf_confusion', 'scope' => 'dpf', 'value' => null,
            'detailjson' => json_encode($summary['confusion'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];

        return $rows;
    }
}
