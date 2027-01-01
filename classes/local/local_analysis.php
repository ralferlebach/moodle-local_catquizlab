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
 * Local diagnostic analysis: recovery of subscale-level deviations.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Turns attempts into local diagnostic observations and their summaries.
 *
 * The quantity of interest is the deviation, not the absolute subscale ability:
 *
 *     Δ_s^true = θ_s^true − θ_g^true      Δ̂_s = θ̂_s − θ̂_g
 *
 * That distinction matters. A test that estimates every subscale one logit too
 * high has recovered the local structure perfectly and the global level badly;
 * comparing absolute abilities would blame the local diagnostics for a global
 * offset. Subscales here are content groups within one unidimensional frame,
 * not independent latent dimensions, so the deviation is what the DPF signal is
 * about.
 *
 * Where the engine did not report a per-scale standard error, the agreement
 * measures are reported as unavailable rather than computed against a stand-in.
 */
class local_analysis {
    /** @var float A deviation of at least this size counts as a deficit. */
    public const DEFAULT_DEFICIT_THRESHOLD = 0.5;

    /** @var int[] The k values the top-k measures are reported at. */
    public const TOPK = [1, 3, 5, 10];

    /**
     * Per-subscale observations for one attempt.
     *
     * @param mixed[] $observation One row from {@see results_query::observations()}.
     * @param mixed[] $scalemapindex Engine scale id => "category:subscale".
     * @return array<array<mixed>> One row per aligned subscale, empty when nothing aligns.
     */
    public static function subscale_rows(array $observation, array $scalemapindex): array {
        $profile = (array) ($observation['profile'] ?? []);
        $trace = (array) ($observation['trace'] ?? []);

        $truth = subscale_evaluator::profile_subscales($profile);
        $estimates = subscale_evaluator::estimate_subscales(
            (array) ($trace['scaleabilities'] ?? []),
            $scalemapindex
        );
        // The engine's per-scale errors of the same attempt only (#197 AK02): a missing one stays missing.
        $ses = self::map_by_subscale(se_source::scale_map($trace), $scalemapindex);
        // Validity per scale by the engine's definitions (#112): from the
        // engine's measures where the trace keeps them, from the trace's own
        // responses otherwise.
        $runid = (int) ($observation['runid'] ?? 0);
        // The items administered on each scale (#113): from the sitting's own
        // steps — or unknown, which is not zero.
        $exposure = $observation['exposure'] ?? scale_exposure::reconstruct($trace, $runid);
        $measure = engine_validity::recall((int) ($observation['attemptid'] ?? 0));
        if ($measure === false) {
            $measure = $trace['enginevalidity'] ?? engine_validity::measure_from_trace($trace, $runid);
        }
        // The engine's measures, or none: what is not an array has none of them.
        $measure = is_array($measure) ? $measure : [];
        $thresholds = engine_validity::thresholds($runid);
        // The engine scale of each subscale key: the one this sitting estimated, where a run has two generations of
        // scales (CI 50873200366, Moodle 4.5 PHP 8.2 pgsql: array_flip() took whichever row the database listed last,
        // the earlier generation in one cell, and the engine's verdict on the sitting's own scale was lost). Without
        // such a choice, the last listed as before — scale_maps() lists by id, the later generation last.
        $used = (array) ($trace['scaleabilities'] ?? []);
        $scaleids = [];
        foreach ($scalemapindex as $mapped => $mappedkey) {
            $current = $scaleids[$mappedkey] ?? null;
            if ($current === null || !array_key_exists($current, $used) || array_key_exists($mapped, $used)) {
                $scaleids[$mappedkey] = $mapped;
            }
        }
        // More than one engine scale for one subscale of the design: whose
        // estimate would it be?
        $keycounts = array_count_values($scalemapindex);

        $trueglobal = (float) $truth['global'];
        // The global reference of every local deviation: the final θ from the same decision as the results row
        // (#197 AK03, re-audit 2026121702). Where it is not known — contradicting the engine's root row, or none —
        // there is no deviation, no error and no coverage: they stay empty and say why, never measured against 0.
        $estglobal = se_source::theta($trace);
        if ($estglobal === null && !isset($trace['finaltheta']) && is_numeric($observation['esttheta'] ?? null)) {
            $estglobal = (float) $observation['esttheta'];
        }
        $reference = $estglobal !== null ? null : (($trace['finalthetasource'] ?? '') === se_source::CONFLICT
            ? result_validity::THETA_CONFLICT : result_validity::NO_FINAL_THETA);

        $rows = [];
        foreach ($truth['subscales'] as $key => $truetheta) {
            $catscaleid = (int) ($scaleids[$key] ?? 0);
            $measured = $measure['scales'][$catscaleid] ?? null;
            $itemcount = scale_exposure::items($exposure, $catscaleid);
            if (!isset($estimates[$key])) {
                // Not estimated: no row for the figures — but counted where it
                // had an item, as part of the denominator of what went in
                // (#112). An unknown count is not an item, and not none (#113).
                if ($itemcount !== null && $itemcount > 0) {
                    self::$unestimated++;
                }
                continue;
            }
            // Whether this scale result may go into the figures, decided
            // where every such decision is (#112).
            $reasons = result_validity::scale_reasons($measured, $itemcount, $thresholds, ($keycounts[$key] ?? 0) > 1);
            $enginescale = $measure['engine']['scales'][$catscaleid] ?? null;
            $enginescale = is_array($enginescale) ? $enginescale : null;
            [$category, $subscale] = array_map('intval', explode(':', $key));
            $esttheta = (float) $estimates[$key];
            $truedelta = $truetheta - $trueglobal;
            $estdelta = $estglobal === null ? null : $esttheta - $estglobal;
            $error = $estdelta === null ? null : $estdelta - $truedelta;
            $se = $ses[$key] ?? null;

            $rows[] = [
                'attemptid'   => $observation['attemptid'] ?? 0,
                'runid'       => $observation['runid'] ?? 0,
                'personid'    => $observation['personid'] ?? 0,
                'twinid'      => $observation['twinid'] ?? '',
                'strategy'    => $observation['strategy'] ?? '',
                'variant'     => $observation['variant'] ?? '',
                'stratum'     => $observation['stratum'] ?? '',
                'severity'    => $observation['severity'] ?? '',
                'tier'        => $observation['tier'] ?? '',
                'key'         => $key,
                'category'    => $category,
                'subscale'    => $subscale,
                'truetheta'   => round($truetheta, 6),
                'esttheta'    => round($esttheta, 6),
                'truedelta'   => round($truedelta, 6),
                'estdelta'    => $estdelta === null ? null : round($estdelta, 6),
                'error'       => $error === null ? null : round($error, 6),
                // Why there is no deviation: the sitting's global reference is not known (#197 AK03).
                'referencereason' => $reference,
                'localse'     => $se === null ? null : round($se, 6),
                // The items administered on the scale, from the sitting's own
                // steps (#113): null where that is not known, 0 only where it
                // is certain. The trace's questionsperscale was empty, so this
                // used to be 0 for every scale.
                'items'       => $itemcount,
                'itemssource' => $exposure['source'],
                'itemsreason' => $exposure['reason'],
                'itemclass'   => scale_exposure::class_of($itemcount),
                // What the engine counts for its rules: answered, without pilot items.
                'itemsanswered' => $measured !== null && isset($measured['n']) ? (int) $measured['n'] : null,
                'catscaleid'  => $catscaleid,
                'fraction'    => $measured['fraction'] ?? null,
                'scalevalid'  => $reasons === [],
                'scalereasons' => $reasons,
                'enginescalevalid' => $enginescale === null ? null : (bool) $enginescale['valid'],
                // The engine's own reasons, word for word (max_questions_exceeded among them; #136 AK 5).
                'enginescalereasons' => array_values(array_map('strval', (array) ($enginescale['reasons'] ?? []))),
                'within1se'   => $se === null || $error === null ? null : abs($error) <= $se,
                'within2se'   => $se === null || $error === null ? null : abs($error) <= 2 * $se,
            ];
        }

        return $rows;
    }

    /**
     * The scale results of a sitting that may go into a local figure (#112).
     *
     * One rule for every view that computes from scale results — the local
     * recovery, detection, robustness, the comparison of modes: the sitting is
     * valid (the caller's observation says so), at least one item was actually
     * administered on the scale, there is a truth and an estimate, the mapping
     * is unique, and the scale result is valid — by the uniform rules or by the
     * engine's own verdict, as the view's rule says.
     *
     * @param mixed[] $observation An observation with its detail (profile, trace).
     * @param mixed[] $scalemapindex Engine scale id => "category:subscale".
     * @param string $rule engine_validity::RULE_UNIFORM or RULE_ENGINE.
     * @return array<array<mixed>> The rows of subscale_rows() that are valid; none for a sitting that is not.
     */
    public static function valid_rows(
        array $observation,
        array $scalemapindex,
        string $rule = engine_validity::RULE_UNIFORM
    ): array {
        if (array_key_exists('valid', $observation) && !$observation['valid']) {
            return [];
        }
        $valid = [];
        foreach (self::subscale_rows($observation, $scalemapindex) as $row) {
            if (self::row_is_valid($row, $rule)) {
                $valid[] = $row;
            }
        }

        return $valid;
    }

    /**
     * Whether a scale result is valid by the rule asked for, and has an administered item.
     *
     * @param mixed[] $row A row of subscale_rows().
     * @param string $rule engine_validity::RULE_UNIFORM or RULE_ENGINE.
     * @return bool
     */
    public static function row_is_valid(array $row, string $rule = engine_validity::RULE_UNIFORM): bool {
        if ($row['items'] === null || (int) $row['items'] <= 0) {
            return false;
        }
        // Without the sitting's global reference there is no deviation to put in any figure, by either rule
        // (#197 AK03): the scale's own estimate and the engine's verdict stay in the row.
        if (array_key_exists('estdelta', $row) && $row['estdelta'] === null) {
            return false;
        }

        return $rule === engine_validity::RULE_ENGINE ? $row['enginescalevalid'] === true : (bool) $row['scalevalid'];
    }

    /** @var int Scales with an answered item but no estimate, counted by subscale_rows() since the last reset. */
    public static int $unestimated = 0;

    /**
     * Per-subscale observations across a set of attempts.
     *
     * @param iterable $observations Rows, or a stream of rows, from {@see results_query::each_observation()}.
     *     (Shape: iterable<mixed>.)
     * @param mixed[] $scalemaps Run id => engine scale id => "category:subscale".
     * @return array<array<mixed>> All subscale observations.
     */
    public static function rows(iterable $observations, array $scalemaps): array {
        return iterator_to_array(self::each_row($observations, $scalemaps), false);
    }

    /**
     * The subscale observations, one at a time.
     *
     * The profile and the trace are fetched per observation: since 0.6.79
     * they are not part of the observation row, and passing the row on its
     * own gave every sitting an empty profile — the subscale tab and the
     * subscale export were empty on real data from then until this.
     *
     * @param iterable $observations Rows or a stream of rows. (Shape: iterable<mixed>.)
     * @param mixed[] $scalemaps Run id => engine scale id => "category:subscale".
     * @return \Generator<array<mixed>>
     */
    public static function each_row(iterable $observations, array $scalemaps): \Generator {
        foreach ($observations as $observation) {
            $map = $scalemaps[$observation['runid']] ?? [];
            if ($map === []) {
                continue;
            }
            $full = $observation + results_query::detail($observation);
            foreach (self::subscale_rows($full, $map) as $row) {
                yield $row;
            }
        }
    }

    /**
     * The local recovery by how many items the scale was given (#113).
     *
     * Whether a poor local estimate simply rests on too little asked there can
     * be looked at with this: the error, the standard error and the correlation
     * of true and estimated deviation, per class of item count. The classes do
     * not say what is enough — they are for the diagnosis, not for a verdict.
     *
     * @param iterable $rows Subscale observations. (Shape: iterable<mixed>.)
     * @return array<array<mixed>> One row per class of scale_exposure::CLASSES and one for an unknown count,
     *      each: class, label, and summarise()'s measures; classes without a row are left out.
     */
    public static function by_item_class(iterable $rows): array {
        $groups = self::summarise_groups(
            $rows,
            static fn(array $row): string => (string) ($row['itemclass'] ?? scale_exposure::class_of($row['items'] ?? null))
        );
        $out = [];
        foreach (array_merge(array_column(scale_exposure::CLASSES, 'key'), [scale_exposure::CLASS_UNKNOWN]) as $key) {
            if (($groups[$key]['n'] ?? 0) === 0) {
                continue;
            }
            $out[] = ['class' => $key, 'label' => scale_exposure::class_label($key)] + $groups[$key];
        }

        return $out;
    }

    /**
     * Summarise the local recovery of a set of subscale observations.
     *
     * @param iterable $rows Subscale observations. (Shape: iterable<mixed>.)
     * @return array<mixed> The summary: n, bias, rmse, correlation, agreement, mean local SE.
     */
    public static function summarise(iterable $rows): array {
        return self::summarise_groups($rows, static fn(array $row): string => '')[''] ?? self::summary_of(self::sums());
    }

    /**
     * Summarise rows by group in one reading of them (#147): what {@see summarise()} gives for each group's rows,
     * computed from the same numbers in the same order, without holding the rows.
     *
     * @param iterable $rows Subscale observations. (Shape: iterable<mixed>.)
     * @param callable $groupof Row => its group.
     * @return array<string, array<mixed>> Group => summary, in the order first seen.
     */
    public static function summarise_groups(iterable $rows, callable $groupof): array {
        $sums = [];
        foreach ($rows as $row) {
            // No global reference, no deviation (#197 AK03): such a row is in no summary (counted where coverage is).
            if (array_key_exists('estdelta', $row) && $row['estdelta'] === null) {
                continue;
            }
            $group = (string) $groupof($row);
            $sums[$group] = $sums[$group] ?? self::sums();
            $sums[$group]['errors'][] = (float) $row['error'];
            $sums[$group]['truedeltas'][] = (float) $row['truedelta'];
            $sums[$group]['estdeltas'][] = (float) $row['estdelta'];
            if ($row['localse'] !== null) {
                $sums[$group]['ses'][] = (float) $row['localse'];
                $sums[$group]['withse']++;
                $sums[$group]['within1'] += $row['within1se'] ? 1 : 0;
                $sums[$group]['within2'] += $row['within2se'] ? 1 : 0;
            }
        }

        return array_map(static fn(array $sum): array => self::summary_of($sum), $sums);
    }

    /**
     * What a group's summary is made of, before any row.
     *
     * @return array<mixed>
     */
    protected static function sums(): array {
        return ['errors' => [], 'truedeltas' => [], 'estdeltas' => [], 'ses' => [], 'within1' => 0, 'within2' => 0,
            'withse' => 0];
    }

    /**
     * The summary of what was gathered for a group.
     *
     * @param mixed[] $sums What {@see sums()} started and the rows filled in.
     * @return array<mixed>
     */
    protected static function summary_of(array $sums): array {
        ['errors' => $errors, 'truedeltas' => $truedeltas, 'estdeltas' => $estdeltas, 'ses' => $ses,
            'within1' => $within1, 'within2' => $within2, 'withse' => $withse] = $sums;

        $n = count($errors);
        if ($n === 0) {
            return [
                'n' => 0, 'bias' => null, 'rmse' => null, 'mae' => null,
                'correlation' => null, 'meanse' => null,
                'within1se' => null, 'within2se' => null, 'nwithse' => 0,
            ];
        }

        $bias = array_sum($errors) / $n;
        $rmse = sqrt(array_sum(array_map(static fn(float $e): float => $e * $e, $errors)) / $n);

        return [
            'n'           => $n,
            'bias'        => round($bias, 6),
            'rmse'        => round($rmse, 6),
            'mae'         => round(array_sum(array_map('abs', $errors)) / $n, 6),
            'correlation' => self::correlation($truedeltas, $estdeltas),
            'meanse'      => $ses === [] ? null : round(array_sum($ses) / count($ses), 6),
            // Reported as null rather than zero when no standard error was
            // recorded: "we could not measure this" and "it never agreed" are
            // different statements.
            'within1se'   => $withse > 0 ? round($within1 / $withse, 6) : null,
            'within2se'   => $withse > 0 ? round($within2 / $withse, 6) : null,
            'nwithse'     => $withse,
        ];
    }

    /**
     * Group subscale observations and summarise each group.
     *
     * @param iterable $rows Subscale observations. (Shape: iterable<mixed>.)
     * @param string $groupby A field of the observations, e.g. 'key' or 'category'.
     * @return array<array<mixed>> One row per group.
     */
    public static function group(iterable $rows, string $groupby): array {
        $groups = self::summarise_groups($rows, static fn(array $row): string => (string) $row[$groupby]);
        ksort($groups, SORT_NATURAL);

        $out = [];
        foreach ($groups as $key => $summary) {
            $out[] = array_merge(['group' => $key], $summary);
        }

        return $out;
    }

    /**
     * Ranking measures for one attempt: did the strategy find the right subscales?
     *
     * @param mixed[] $rows The attempt's subscale observations.
     * @param string $strategy The strategy key, which decides what "first" means.
     * @param float $threshold The deficit threshold in logits.
     * @return array<mixed>|null The measures, or null with fewer than two subscales.
     */
    public static function ranking(array $rows, string $strategy, float $threshold = self::DEFAULT_DEFICIT_THRESHOLD): ?array {
        // Only deviations against a known global reference can be ranked (#197 AK03).
        $rows = array_values(array_filter($rows, static fn(array $r): bool => !array_key_exists('estdelta', $r)
            || $r['estdelta'] !== null));
        if (count($rows) < 2) {
            return null;
        }

        // For a strengths strategy the interesting end of the scale is the top,
        // so the sign is flipped and every measure below reads the same way.
        $sign = self::orientation($strategy);
        $truevalues = [];
        $estvalues = [];
        foreach ($rows as $row) {
            $truevalues[] = $sign * (float) $row['truedelta'];
            $estvalues[] = $sign * (float) $row['estdelta'];
        }

        // Rank 1 is the strongest deficit, so the target is the *lowest* value;
        // negating turns "lowest first" into the "highest first" convention the
        // ranking helpers use.
        $trueranked = array_map(static fn(float $v): float => -$v, $truevalues);
        $estranked = array_map(static fn(float $v): float => -$v, $estvalues);

        $truelabels = diagnostics::deficit_labels($truevalues, -abs($threshold));
        $estlabels = diagnostics::deficit_labels($estvalues, -abs($threshold));
        $confusion = diagnostics::confusion($truelabels, $estlabels);

        $topk = [];
        foreach (self::TOPK as $k) {
            if ($k > count($rows)) {
                continue;
            }
            $pr = diagnostics::precision_recall_at_k($truelabels, $estranked, $k);
            $topk[$k] = [
                'agreement' => diagnostics::topk_agreement($trueranked, $estranked, $k)['fraction'],
                'precision' => $pr['precision'],
                'recall'    => $pr['recall'],
                'ndcg'      => diagnostics::ndcg_at_k($trueranked, $estranked, $k),
            ];
        }

        return [
            'n'          => count($rows),
            'spearman'   => diagnostics::spearman($trueranked, $estranked),
            'topk'       => $topk,
            'confusion'  => $confusion,
            'rankerror'  => self::mean_rank_error($trueranked, $estranked),
        ];
    }

    /**
     * Aggregate ranking measures across attempts.
     *
     * @param mixed[] $rankings Results of {@see self::ranking()}, nulls filtered out.
     * @return array<mixed> The aggregate: spearman, rank error, per-k measures and the pooled confusion matrix.
     */
    public static function aggregate_ranking(array $rankings): array {
        $rankings = array_values(array_filter($rankings));
        if ($rankings === []) {
            return ['n' => 0, 'spearman' => null, 'rankerror' => null, 'topk' => [], 'confusion' => null];
        }

        $spearman = [];
        $rankerror = [];
        $bykey = [];
        $confusion = ['tp' => 0, 'fp' => 0, 'fn' => 0, 'tn' => 0];

        foreach ($rankings as $ranking) {
            if ($ranking['spearman'] !== null) {
                $spearman[] = (float) $ranking['spearman'];
            }
            if ($ranking['rankerror'] !== null) {
                $rankerror[] = (float) $ranking['rankerror'];
            }
            foreach ($ranking['topk'] as $k => $measures) {
                foreach ($measures as $name => $value) {
                    if ($value !== null) {
                        $bykey[$k][$name][] = (float) $value;
                    }
                }
            }
            foreach ($confusion as $cell => $unused) {
                $confusion[$cell] += (int) ($ranking['confusion'][$cell] ?? 0);
            }
        }

        $topk = [];
        foreach ($bykey as $k => $measures) {
            foreach ($measures as $name => $values) {
                $topk[$k][$name] = results_query::describe_values($values);
            }
        }
        ksort($topk);

        return [
            'n'         => count($rankings),
            'spearman'  => results_query::describe_values($spearman),
            'rankerror' => results_query::describe_values($rankerror),
            'topk'      => $topk,
            'confusion' => $confusion + self::confusion_rates($confusion),
        ];
    }

    /**
     * Precision, recall and specificity of a pooled confusion matrix.
     *
     * @param mixed[] $confusion With tp, fp, fn and tn.
     * @return array{precision: float|null, recall: float|null, specificity: float|null, accuracy: float|null}
     */
    public static function confusion_rates(array $confusion): array {
        $tp = (int) ($confusion['tp'] ?? 0);
        $fp = (int) ($confusion['fp'] ?? 0);
        $fn = (int) ($confusion['fn'] ?? 0);
        $tn = (int) ($confusion['tn'] ?? 0);
        $total = $tp + $fp + $fn + $tn;

        return [
            'precision'   => ($tp + $fp) > 0 ? round($tp / ($tp + $fp), 6) : null,
            'recall'      => ($tp + $fn) > 0 ? round($tp / ($tp + $fn), 6) : null,
            'specificity' => ($tn + $fp) > 0 ? round($tn / ($tn + $fp), 6) : null,
            'accuracy'    => $total > 0 ? round(($tp + $tn) / $total, 6) : null,
        ];
    }

    /**
     * Which end of the deviation scale a strategy is aiming at.
     *
     * @param string $strategy The strategy key.
     * @return float 1.0 when low deviations are the target, -1.0 when high ones are.
     */
    public static function orientation(string $strategy): float {
        return $strategy === 'highestsub' ? -1.0 : 1.0;
    }

    /**
     * Re-key a per-engine-scale map onto subscale keys.
     *
     * @param mixed[] $values Engine scale id => value.
     * @param mixed[] $scalemapindex Engine scale id => "category:subscale".
     * @return array<string, float>
     */
    protected static function map_by_subscale(array $values, array $scalemapindex): array {
        $out = [];
        foreach ($values as $scaleid => $value) {
            $key = $scalemapindex[(int) $scaleid] ?? null;
            if ($key !== null && is_numeric($value)) {
                $out[$key] = (float) $value;
            }
        }

        return $out;
    }

    /**
     * The mean absolute difference between true and estimated rank.
     *
     * @param mixed[] $truevalues True values, higher is first.
     * @param mixed[] $estvalues Estimated values, higher is first.
     * @return float|null
     */
    protected static function mean_rank_error(array $truevalues, array $estvalues): ?float {
        $n = count($truevalues);
        if ($n < 2) {
            return null;
        }
        $trueranks = self::ranks($truevalues);
        $estranks = self::ranks($estvalues);

        $sum = 0.0;
        foreach ($trueranks as $index => $rank) {
            $sum += abs($rank - $estranks[$index]);
        }

        return round($sum / $n, 6);
    }

    /**
     * Ranks of a list, 1 for the highest value.
     *
     * @param mixed[] $values The values.
     * @return array<int, int> Index => rank.
     */
    protected static function ranks(array $values): array {
        $order = array_keys($values);
        usort($order, static fn(int $a, int $b): int => $values[$b] <=> $values[$a]);

        $ranks = [];
        foreach ($order as $position => $index) {
            $ranks[$index] = $position + 1;
        }
        ksort($ranks);

        return $ranks;
    }

    /**
     * Pearson correlation of two equally long lists.
     *
     * @param mixed[] $a First list.
     * @param mixed[] $b Second list.
     * @return float|null Null when it is undefined.
     */
    protected static function correlation(array $a, array $b): ?float {
        $n = count($a);
        if ($n < 2 || $n !== count($b)) {
            return null;
        }
        $meana = array_sum($a) / $n;
        $meanb = array_sum($b) / $n;

        $cov = 0.0;
        $va = 0.0;
        $vb = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $da = $a[$i] - $meana;
            $db = $b[$i] - $meanb;
            $cov += $da * $db;
            $va += $da * $da;
            $vb += $db * $db;
        }
        if ($va <= 0.0 || $vb <= 0.0) {
            return null;
        }

        return round($cov / sqrt($va * $vb), 6);
    }
}
