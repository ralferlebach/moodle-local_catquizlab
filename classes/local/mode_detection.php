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
 * What each targeted mode finds, against the ground truth and beside the baselines.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Mode-specific detection (#114).
 *
 * "Deficit detection" was one tab and one set of figures for strategies that
 * are after different things: the weakest subscales (lowestsub), the strongest
 * (highestsub), the relevant ones (relsubs), all of them (allsubs), or none in
 * particular (classic). Pooled, the figures meant nothing. Here every targeted
 * mode is evaluated on its own, for what it is after:
 *
 * - **deficit oriented** — the true targets are the subscales with
 *   Δs,true ≤ −threshold;
 * - **strength oriented** — those with Δs,true ≥ +threshold;
 * - **relevant scales** — the scales relevant for the person's competence
 *   band, which is what the engine's strategy is after ("Skalen im
 *   Kompetenzbereich abprüfen"). Which scales those are for a simulated person
 *   is not defined here yet: until it is, this mode has no set of true targets,
 *   and so no recall, precision or ranking — only its local recovery, and that
 *   beside the baselines.
 *
 * The quality of a mode is measured against the simulated ground truth, always.
 * allsubs and classic are **modes to compare with, not a truth**: they answer
 * how much of the same local information a broader or a classical test gets
 * for the same people. So the comparison is paired wherever the same simulated
 * person sat both: the twin of a person in the baseline's run, never another
 * person in its place — and only the scales with a valid result in both
 * sittings go into a paired difference.
 *
 * Only valid sittings and valid scale results enter (#112), and every figure
 * carries what it is made of: sittings, pairs, scale results — against all
 * there were.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mode_detection {
    /** @var string The mode after the relevant scales. */
    public const RELEVANT = 'relevant';

    /** @var string The mode after the deficits. */
    public const DEFICIT = 'deficit';

    /** @var string The mode after the strengths. */
    public const STRENGTH = 'strength';

    /** @var string The baseline that covers every subscale. */
    public const ALLSUBS = 'allsubs';

    /** @var string The classical test as a baseline. */
    public const CLASSIC = 'classic';

    /** @var array<string, string> Strategy => its role here. A strategy without an entry has none, and is not shown. */
    public const ROLES = [
        'relsubs'    => self::RELEVANT,
        'lowestsub'  => self::DEFICIT,
        'highestsub' => self::STRENGTH,
        'allsubs'    => self::ALLSUBS,
        'classic'    => self::CLASSIC,
    ];

    /** @var string[] The targeted modes, in the order they are shown. */
    public const TARGETS = [self::RELEVANT, self::DEFICIT, self::STRENGTH];

    /** @var string[] The modes whose true targets are defined: a scale of a person is one, or is not. */
    public const DEFINED_TARGETS = [self::DEFICIT, self::STRENGTH];

    /**
     * Whether a mode's true targets are defined, so that finding them can be measured.
     *
     * @param string $target One of TARGETS.
     * @return bool
     */
    public static function has_targets(string $target): bool {
        return in_array($target, self::DEFINED_TARGETS, true);
    }

    /** @var string[] The baselines. */
    public const BASELINES = [self::ALLSUBS, self::CLASSIC];

    /** @var int[] The k of the top-k measures. */
    public const TOPK = [1, 3, 5];

    /** @var string[] What makes two sittings sittings of the same simulated person under the same conditions. */
    public const PAIR_ON = ['experimentid', 'tier', 'model', 'variant', 'strength', 'stratum', 'severity', 'twinid'];

    /**
     * The role of a strategy, or null where it has none.
     *
     * @param string $strategy The strategy key.
     * @return string|null
     */
    public static function role(string $strategy): ?string {
        return self::ROLES[$strategy] ?? null;
    }

    /**
     * Whether a deviation is a target of a mode.
     *
     * @param float $delta A local deviation, true or estimated.
     * @param string $target One of TARGETS.
     * @param float $threshold The threshold in logits.
     * @return bool
     */
    public static function is_target(float $delta, string $target, float $threshold): bool {
        $threshold = abs($threshold);
        if ($target === self::STRENGTH) {
            return $delta >= $threshold;
        }
        if ($target === self::DEFICIT) {
            return $delta <= -$threshold;
        }

        // No definition, no target: nothing is called one by guesswork.
        return false;
    }

    /**
     * A deviation as a mode ranks it: the lowest value is the strongest target.
     *
     * @param float $delta A local deviation.
     * @param string $target One of TARGETS.
     * @return float
     */
    public static function oriented(float $delta, string $target): float {
        return $target === self::STRENGTH ? -$delta : $delta;
    }

    /**
     * The key two sittings share when they are of the same simulated person under the same conditions.
     *
     * Everything but the strategy — and the budget, which a strategy may have
     * of its own. Empty where the sitting has no twin: it cannot be paired.
     *
     * @param mixed[] $observation An observation.
     * @return string
     */
    public static function pair_key(array $observation): string {
        if ((string) ($observation['twinid'] ?? '') === '') {
            return '';
        }
        $parts = [];
        foreach (self::PAIR_ON as $field) {
            $parts[] = (string) ($observation[$field] ?? '');
        }

        return implode('|', $parts);
    }

    /**
     * The key of the same twin under the same conditions in another experiment: a reference's, as its target names it.
     *
     * @param string $pairkey A key of pair_key().
     * @param int $experimentid The other experiment.
     * @return string
     */
    public static function key_in(string $pairkey, int $experimentid): string {
        // The experiment comes first in PAIR_ON.
        return $experimentid . substr($pairkey, (int) strpos($pairkey, '|'));
    }

    /**
     * What one sitting contributes: compact, because fifty thousand of them are held at once.
     *
     * @param mixed[] $observation An observation of every validity, with its detail (profile, trace).
     * @param mixed[] $scalemapindex Engine scale id => "category:subscale".
     * @param string $rule engine_validity::RULE_UNIFORM or RULE_ENGINE.
     * @param float $threshold The threshold in logits.
     * @return array<mixed>|null role, strategy, pairkey, valid, attemptid, twinid, withitems, truth (per target: number of true
     *      targets), scales (subscale key => [true deviation, estimated deviation]) — of valid scale results;
     *      null for a strategy without a role.
     */
    public static function sitting(
        array $observation,
        array $scalemapindex,
        string $rule = engine_validity::RULE_UNIFORM,
        float $threshold = local_analysis::DEFAULT_DEFICIT_THRESHOLD
    ): ?array {
        $role = self::role((string) ($observation['strategy'] ?? ''));
        if ($role === null) {
            return null;
        }
        $valid = !array_key_exists('valid', $observation) || (bool) $observation['valid'];
        $truth = array_fill_keys(self::TARGETS, 0);
        $profile = subscale_evaluator::profile_subscales((array) ($observation['profile'] ?? []));
        $global = (float) $profile['global'];
        foreach ($profile['subscales'] as $truetheta) {
            foreach (self::TARGETS as $target) {
                $truth[$target] += self::is_target((float) $truetheta - $global, $target, $threshold) ? 1 : 0;
            }
        }

        $withitems = 0;
        $scales = [];
        local_analysis::$unestimated = 0;
        foreach (local_analysis::subscale_rows($observation, $scalemapindex) as $row) {
            if ($row['items'] === null || (int) $row['items'] <= 0) {
                continue;
            }
            $withitems++;
            if ($valid && local_analysis::row_is_valid($row, $rule)) {
                $scales[$row['key']] = [(float) $row['truedelta'], (float) $row['estdelta']];
            }
        }
        $included = count($scales);
        // Scales with an item but no estimate belong to what there was.
        $withitems += local_analysis::$unestimated;

        return [
            'role' => $role,
            'strategy' => (string) $observation['strategy'],
            'pairkey' => self::pair_key($observation),
            'valid' => $valid,
            'attemptid' => (int) ($observation['attemptid'] ?? 0),
            'runid' => (int) ($observation['runid'] ?? 0),
            // Who the point is (#144 AK6): the simulated person, the same in both sittings of a pair.
            'twinid' => (string) ($observation['twinid'] ?? ''),
            'withitems' => $withitems,
            'truth' => $truth,
            'included' => $included,
            // Packed: a baseline covers every subscale, and all of its sittings are held to be paired.
            'scales' => self::pack_scales($scales),
        ];
    }

    /**
     * Scale results as one string: twenty bytes each instead of an array each.
     *
     * @param mixed[] $scales Subscale key "category:subscale" => [true deviation, estimated deviation].
     * @return string
     */
    public static function pack_scales(array $scales): string {
        $packed = '';
        foreach ($scales as $key => [$true, $est]) {
            [$category, $subscale] = array_map('intval', explode(':', (string) $key) + [0, 0]);
            $packed .= pack('Vee', $category * 100000 + $subscale, $true, $est);
        }

        return $packed;
    }

    /**
     * The scale results of a sitting again.
     *
     * @param string|mixed[] $packed From pack_scales(); an array is returned as it is.
     * @return array<mixed> Subscale key => [true deviation, estimated deviation].
     */
    public static function unpack_scales($packed): array {
        if (is_array($packed)) {
            return $packed;
        }
        $scales = [];
        for ($offset = 0, $length = strlen($packed); $offset < $length; $offset += 20) {
            $part = unpack('Vkey/etrue/eest', $packed, $offset);
            if ($part === false) {
                throw new \coding_exception('mode_detection: packed scales cut short at byte ' . $offset);
            }
            $scales[intdiv($part['key'], 100000) . ':' . ($part['key'] % 100000)] = [$part['true'], $part['est']];
        }

        return $scales;
    }

    /**
     * Evaluate every targeted mode, and compare it with every baseline.
     *
     * @param iterable $sittings Results of sitting(); nulls are skipped. (Shape: iterable<mixed>.)
     * @param float $threshold The threshold in logits.
     * @return array<mixed> roles (role => sittings, valid, withitems, included), targets (target => own, baselines),
     *      threshold, unassigned.
     */
    public static function analyse(
        iterable $sittings,
        float $threshold = local_analysis::DEFAULT_DEFICIT_THRESHOLD
    ): array {
        $byrole = [];
        $counts = [];
        foreach ($sittings as $sitting) {
            if ($sitting === null) {
                continue;
            }
            $role = $sitting['role'];
            $counts[$role] = $counts[$role] ?? ['sittings' => 0, 'valid' => 0, 'withitems' => 0, 'included' => 0,
                'strategy' => $sitting['strategy']];
            $counts[$role]['sittings']++;
            $counts[$role]['withitems'] += $sitting['withitems'];
            if (!$sitting['valid']) {
                continue;
            }
            $counts[$role]['valid']++;
            $counts[$role]['included'] += (int) ($sitting['included'] ?? count(self::unpack_scales($sitting['scales'])));
            $byrole[$role][] = $sitting;
        }

        $targets = [];
        foreach (self::TARGETS as $target) {
            if (empty($counts[$target])) {
                continue;
            }
            $own = $byrole[$target] ?? [];
            $entry = [
                'target' => $target,
                'own' => self::evaluate($own, $target, $threshold) + ['counts' => $counts[$target]],
                'baselines' => [],
            ];
            foreach (self::BASELINES as $baseline) {
                if (empty($counts[$baseline])) {
                    // Not driven in this selection: said, not shown as an empty table.
                    $entry['baselines'][$baseline] = ['available' => false];
                    continue;
                }
                $entry['baselines'][$baseline] = ['available' => true, 'counts' => $counts[$baseline]]
                    + self::compare($own, $byrole[$baseline] ?? [], $target, $threshold);
            }
            $targets[$target] = $entry;
        }

        return [
            'roles' => $counts,
            'targets' => $targets,
            'threshold' => abs($threshold),
        ];
    }

    /**
     * A set of sittings against the ground truth, for one mode's targets.
     *
     * @param mixed[] $sittings Valid sittings.
     * @param string $target One of TARGETS: whose targets are looked for.
     * @param float $threshold The threshold in logits.
     * @param mixed[]|null $onlyscales Sitting index => the scale keys to use; all valid ones by default.
     * @return array<mixed> sittings, scales, truetargets, targetscovered, tp, fp, fn, precision, recall, f1, bias, rmse,
     *      mae, correlation, targetrmse, targetn, spearman, ranked, topk (k => agreement, ndcg).
     */
    public static function evaluate(array $sittings, string $target, float $threshold, ?array $onlyscales = null): array {
        $defined = self::has_targets($target);
        $n = 0;
        $se = $sae = $serr = 0.0;
        $sx = $sy = $sxx = $syy = $sxy = 0.0;
        $tse = 0.0;
        $tn = 0;
        $tp = $fp = 0;
        $truetargets = 0;
        $covered = 0;
        $spearman = [];
        $topk = [];
        foreach ($sittings as $index => $sitting) {
            $truetargets += (int) $sitting['truth'][$target];
            $scales = self::unpack_scales($sitting['scales']);
            if ($onlyscales !== null) {
                $scales = array_intersect_key($scales, array_flip($onlyscales[$index] ?? []));
            }
            $true = [];
            $est = [];
            foreach ($scales as [$truedelta, $estdelta]) {
                $error = $estdelta - $truedelta;
                $n++;
                $serr += $error;
                $se += $error * $error;
                $sae += abs($error);
                $sx += $truedelta;
                $sy += $estdelta;
                $sxx += $truedelta * $truedelta;
                $syy += $estdelta * $estdelta;
                $sxy += $truedelta * $estdelta;
                $istarget = self::is_target($truedelta, $target, $threshold);
                $detected = self::is_target($estdelta, $target, $threshold);
                if ($istarget) {
                    $covered++;
                    $tn++;
                    $tse += $error * $error;
                }
                $tp += $istarget && $detected ? 1 : 0;
                $fp += !$istarget && $detected ? 1 : 0;
                $true[] = self::oriented($truedelta, $target);
                $est[] = self::oriented($estdelta, $target);
            }
            if ($defined && count($true) >= 2) {
                $rho = diagnostics::spearman($true, $est);
                if ($rho !== null) {
                    $spearman[] = $rho;
                }
                foreach (self::TOPK as $k) {
                    if ($k > count($true)) {
                        continue;
                    }
                    $topk[$k]['agreement'][] = (float) diagnostics::topk_agreement($true, $est, $k)['fraction'];
                    $topk[$k]['ndcg'][] = diagnostics::ndcg_at_k($true, $est, $k);
                }
            }
        }
        // A true target without a valid result was not found: it counts against the recall.
        $fn = max(0, $truetargets - $tp);
        $precision = ($tp + $fp) > 0 ? $tp / ($tp + $fp) : null;
        $recall = $truetargets > 0 ? $tp / $truetargets : null;
        $varx = $n > 1 ? $sxx - $sx * $sx / $n : 0.0;
        $vary = $n > 1 ? $syy - $sy * $sy / $n : 0.0;
        $mean = static fn(array $values): ?float => $values === [] ? null : round(array_sum($values) / count($values), 6);
        $ranking = [];
        foreach ($topk as $k => $measures) {
            $ranking[$k] = ['agreement' => $mean($measures['agreement']), 'ndcg' => $mean($measures['ndcg']),
                'n' => count($measures['agreement'])];
        }
        ksort($ranking);

        return [
            'sittings' => count($sittings),
            'scales' => $n,
            // The denominator of every figure below (#114): the scale results with an administered item in these
            // sittings — so that "n of N" can be said beside each metric, not only n.
            'withitems' => array_sum(array_map(static fn(array $sitting): int => (int) ($sitting['withitems'] ?? 0), $sittings)),
            // Null throughout where the mode's true targets are not defined: not zero.
            'truetargets' => $defined ? $truetargets : null,
            'targetscovered' => $defined ? $covered : null,
            'tp' => $defined ? $tp : null, 'fp' => $defined ? $fp : null, 'fn' => $defined ? $fn : null,
            'precision' => $precision === null || !$defined ? null : round($precision, 6),
            'recall' => $recall === null || !$defined ? null : round($recall, 6),
            'f1' => $defined && $precision !== null && $recall !== null && ($precision + $recall) > 0
                ? round(2 * $precision * $recall / ($precision + $recall), 6) : null,
            'bias' => $n > 0 ? round($serr / $n, 6) : null,
            'rmse' => $n > 0 ? round(sqrt($se / $n), 6) : null,
            'mae' => $n > 0 ? round($sae / $n, 6) : null,
            'correlation' => $varx > 1e-12 && $vary > 1e-12
                ? round(($sxy - $sx * $sy / $n) / sqrt($varx * $vary), 6) : null,
            'targetrmse' => $defined && $tn > 0 ? round(sqrt($tse / $tn), 6) : null,
            'targetn' => $defined ? $tn : 0,
            'spearman' => $mean($spearman),
            'ranked' => count($spearman),
            'topk' => $ranking,
        ];
    }

    /**
     * A targeted mode beside a baseline: paired over the same simulated people where there are any.
     *
     * @param mixed[] $own The mode's valid sittings.
     * @param mixed[] $baseline The baseline's valid sittings.
     * @param string $target One of TARGETS.
     * @param float $threshold The threshold in logits.
     * @return array<mixed> paired (bool), pairs, pairable (the mode's sittings that could have a twin), ambiguous,
     *      commonscales, pairwithitems, mode and baseline (evaluate() of each side on the pairs), common (each side on the scales
     *      valid in both: mode, baseline), points (one per twin and common subscale: x the baseline's signed local
     *      error Δ̂ − Δ, y the mode's; #144), personpoints (x baseline, y mode: mean absolute local error per person
     *      on the common scales), meandifference (mode − baseline of the personpoints), unpaired (the baseline's own
     *      figures, where nothing pairs).
     */
    public static function compare(array $own, array $baseline, string $target, float $threshold): array {
        // The baseline's sittings by person. A second sitting of the same person in the same conditions is not a
        // second twin, and which of the two is the one is not guessed (#198 AK04: no first- or last-wins): the person
        // has no baseline sitting then, and the pair is counted as ambiguous.
        $bykey = [];
        $doubled = [];
        $ambiguous = 0;
        foreach ($baseline as $sitting) {
            if ($sitting['pairkey'] === '') {
                continue;
            }
            if (isset($bykey[$sitting['pairkey']]) || isset($doubled[$sitting['pairkey']])) {
                $ambiguous++;
                $doubled[$sitting['pairkey']] = true;
                unset($bykey[$sitting['pairkey']]);
                continue;
            }
            $bykey[$sitting['pairkey']] = $sitting;
        }
        $excluded = [];

        $modeside = [];
        $baseside = [];
        $common = [];
        $points = [];
        $scalepoints = [];
        $pairable = 0;
        $seen = [];
        // The mode's sittings by key too: a twin that sat the mode twice in the same conditions pairs with neither
        // (re-audit 2026122200 AK04: the first one used to stay paired).
        $times = [];
        foreach ($own as $sitting) {
            if ($sitting['pairkey'] !== '') {
                $times[$sitting['pairkey']] = ($times[$sitting['pairkey']] ?? 0) + 1;
            }
        }
        foreach ($own as $sitting) {
            $key = $sitting['pairkey'];
            if ($key === '') {
                continue;
            }
            if (($times[$key] ?? 0) > 1) {
                if (!isset($seen[$key])) {
                    $ambiguous += $times[$key];
                    $excluded[] = ['attemptid' => $sitting['attemptid'], 'reason' => 'twin-sat-' . $times[$key] . '-times'];
                }
                $seen[$key] = true;
                continue;
            }
            $seen[$key] = true;
            $pairable++;
            if (!isset($bykey[$key])) {
                // No twin in the baseline: not replaced by somebody else.
                continue;
            }
            $twin = $bykey[$key];
            if (($twin['role'] ?? '') === self::CLASSIC && !empty($sitting['noclassic'])) {
                // The reference and this sitting disagree on an item both answered (#198): no pair, said.
                $excluded[] = ['attemptid' => $sitting['attemptid'], 'reason' => (string) $sitting['noclassic']];
                continue;
            }
            $index = count($modeside);
            $modeside[] = $sitting;
            $baseside[] = $twin;
            $ownscales = self::unpack_scales($sitting['scales']);
            $twinscales = self::unpack_scales($twin['scales']);
            $shared = array_keys(array_intersect_key($ownscales, $twinscales));
            $common[$index] = $shared;
            if ($shared !== []) {
                $own1 = 0.0;
                $base1 = 0.0;
                foreach ($shared as $scale) {
                    $own1 += abs($ownscales[$scale][1] - $ownscales[$scale][0]);
                    $base1 += abs($twinscales[$scale][1] - $twinscales[$scale][0]);
                    // The plot (#144): one point per twin and common subscale, the signed errors as they are —
                    // a baseline 0.4 too low and a mode 0.4 too high is (−0.4; +0.4), not (0.4; 0.4).
                    $scalepoints[] = [
                        'x' => $twinscales[$scale][1] - $twinscales[$scale][0],
                        'y' => $ownscales[$scale][1] - $ownscales[$scale][0],
                        'scale' => (string) $scale,
                        'truedelta' => $ownscales[$scale][0],
                        'estbaseline' => $twinscales[$scale][1],
                        'estmode' => $ownscales[$scale][1],
                        'truebaseline' => $twinscales[$scale][0],
                        'attemptid' => $sitting['attemptid'], 'twin' => $twin['attemptid'],
                        'twinid' => (string) ($sitting['twinid'] ?? ''),
                    ];
                }
                // Per person, the mean absolute error: what the table's mean difference is computed from, as before.
                $points[] = ['x' => $base1 / count($shared), 'y' => $own1 / count($shared), 'n' => count($shared),
                    'attemptid' => $sitting['attemptid'], 'twin' => $twin['attemptid']];
            }
        }

        $pairs = count($modeside);
        if ($pairs === 0) {
            return [
                'paired' => false, 'pairs' => 0, 'pairable' => $pairable, 'ambiguous' => $ambiguous,
                'excluded' => $excluded, 'commonscales' => 0,
                'points' => [], 'personpoints' => [], 'meandifference' => null,
                // Nothing pairs: the baseline's own sittings, which are other people — and said to be.
                'unpaired' => self::evaluate($baseline, $target, $threshold),
            ];
        }
        $differences = array_map(static fn(array $point): float => $point['y'] - $point['x'], $points);

        return [
            'paired' => true,
            'pairs' => $pairs,
            'pairable' => $pairable,
            'ambiguous' => $ambiguous,
            'excluded' => $excluded,
            'commonscales' => array_sum(array_map('count', $common)),
            // What the mode's paired sittings had: every scale result with an administered item.
            'pairwithitems' => array_sum(array_column($modeside, 'withitems')),
            'mode' => self::evaluate($modeside, $target, $threshold),
            'baseline' => self::evaluate($baseside, $target, $threshold),
            'common' => [
                'mode' => self::evaluate($modeside, $target, $threshold, $common),
                'baseline' => self::evaluate($baseside, $target, $threshold, $common),
            ],
            // One per twin and common subscale, signed (#144); n_plot = commonscales.
            'points' => $scalepoints,
            // One per person, mean absolute: the basis of the mean difference in the tables, unchanged.
            'personpoints' => $points,
            'meandifference' => $differences === [] ? null : round(array_sum($differences) / count($differences), 6),
            'differences' => results_query::describe_values($differences),
        ];
    }

    /**
     * analyse() of a selection, from its snapshot where its runs have finished (#199 AK04).
     *
     * @param results_query $query The selection.
     * @return array<mixed>
     */
    public static function analysis_of(results_query $query): array {
        return $query->snapshot('modes', [], static fn(): array => self::analyse(self::sittings($query)));
    }

    /**
     * The sittings of a selection, read once: every validity, so that what went in can be said against all.
     *
     * @param results_query $query The selection.
     * @param float $threshold The threshold in logits.
     * @return \Generator<array<mixed>|null>
     */
    public static function sittings(
        results_query $query,
        float $threshold = local_analysis::DEFAULT_DEFICIT_THRESHOLD
    ): \Generator {
        $filter = $query->get_filter();
        $rule = (string) ($filter['validityrule'] ?? engine_validity::RULE_UNIFORM);
        $reference = self::reference_of($filter, $rule, $threshold);
        $wanted = [];
        foreach (self::own_sittings($query, $rule, $threshold, $reference !== null) as $sitting) {
            if ($reference !== null && in_array($sitting['role'], self::TARGETS, true)) {
                $wanted[(string) $sitting['pairkey']] = true;
                // The pair with the reference holds only for a twin compatible in this run, whose answers are keyed
                // once and whose common items carry the reference's scores (#198; the pair list's own rule).
                $problem = classic_reference::pair_problem($reference, $sitting);
                if ($problem !== null) {
                    $sitting['noclassic'] = $problem;
                }
            }
            yield $sitting;
        }
        // The CLASSIC reference of another experiment, keyed as this experiment's twins (#198): its sittings are read
        // from the source, never copied; a target's own classical sitting of the same twin makes the pair ambiguous.
        // Only those of the twins this selection holds a targeted sitting of (re-audit 2026122200 AK04): a filtered
        // selection gets no reference sittings of conditions or twins it does not show.
        foreach ($reference['sittings'] ?? [] as $key => $sitting) {
            if (isset($wanted[(string) $key])) {
                yield $sitting;
            }
        }
    }

    /**
     * The sittings of the selection's own runs: of a run that has ended as they were kept, of the others read now (#199
     * AK04: until 24.12.2026 one run still playing had every sitting of the experiment read again by every view).
     *
     * @param results_query $query The selection.
     * @param string $rule The validity rule.
     * @param float $threshold The threshold in logits.
     * @param bool $checked Whether each targeted sitting is checked for a pair with a reference ("own").
     * @return \Generator<array<mixed>>
     */
    protected static function own_sittings(results_query $query, string $rule, float $threshold, bool $checked): \Generator {
        $all = new results_query(['validity' => result_validity::ALL, 'validityrule' => $rule] + $query->get_filter());
        // A strategy without a role has no sitting here: its runs are not read.
        $experiments = array_map(static fn(array $run): int => (int) $run['experimentid'], array_filter(
            $all->runs(),
            static fn(array $run): bool => self::role((string) $run['strategy']) !== null
        ));
        foreach (array_chunk($experiments, pair_facts::RUNS, true) as $chunk) {
            foreach (pair_facts::mode_sittings($all, $chunk, $checked ? 'target' : '', $rule, $threshold) as $run) {
                yield from $run['sittings'];
            }
        }
    }

    /**
     * Keep what the comparison takes from each run that has ended, while others of the experiment still play (a build).
     *
     * @param results_query $query The selection.
     * @return int How many sittings it has.
     */
    public static function keep(results_query $query): int {
        $n = 0;
        foreach (self::sittings($query) as $sitting) {
            $n += $sitting === null ? 0 : 1;
        }

        return $n;
    }

    /**
     * The checked CLASSIC reference of a selection, or null: only a selection of exactly one experiment has one, so
     * that two campaigns compared with one reference stay two contrasts and no CLASSIC sitting counts twice (#198).
     *
     * @param mixed[] $filter The selection's filter.
     * @param string $rule The validity rule.
     * @param float $threshold The threshold in logits.
     * @return array<mixed>|null classic_reference::sittings() of the experiment, when it is active and current.
     */
    public static function reference_of(array $filter, string $rule, float $threshold): ?array {
        $experimentid = (int) ($filter['experimentid'] ?? 0);
        if ($experimentid <= 0) {
            return null;
        }
        $reference = classic_reference::sittings($experimentid, $rule, $threshold);

        return $reference['active'] && $reference['current'] ? $reference : null;
    }

    /**
     * The strategies of a selection that have no role here, so that their absence is said.
     *
     * @param results_query $query The selection.
     * @return string[] Strategy keys.
     */
    public static function unassigned(results_query $query): array {
        return array_values(array_filter(
            array_keys($query->available('strategy')),
            static fn(string $strategy): bool => self::role($strategy) === null
        ));
    }

    /**
     * Every scale result behind the figures, one row each — for the export.
     *
     * @param results_query $query The selection.
     * @param float $threshold The threshold in logits.
     * @return array{columns: string[], rows: \Generator}
     */
    public static function export(
        results_query $query,
        float $threshold = local_analysis::DEFAULT_DEFICIT_THRESHOLD
    ): array {
        $columns = [
            'mode', 'strategy', 'runid', 'attemptid', 'personid', 'twinid', 'pairkey',
            'attemptvalid', 'validityreason', 'category', 'subscale', 'items', 'itemssource',
            'scalevalid', 'scalereasons', 'enginescalevalid', 'included',
            'truedelta', 'estdelta', 'error', 'localse', 'threshold',
            'truedeficit', 'estdeficit', 'truestrength', 'eststrength',
            'baseline_allsubs', 'baseline_classic', 'baseline_classic_experiment', 'baseline_classic_status',
            'baseline_classic_reason', 'baseline_classic_assignment',
        ];
        $rows = (static function () use ($query, $threshold): \Generator {
            $filter = $query->get_filter();
            $rule = (string) ($filter['validityrule'] ?? engine_validity::RULE_UNIFORM);
            $all = new results_query(['validity' => result_validity::ALL] + $filter);
            $maps = $all->scale_maps();
            // First the twins each baseline has a valid sitting of: one, or none (two are ambiguous, #198 AK04 —
            // the last one used to stand); and the CLASSIC reference of another experiment, where one is assigned.
            $twins = [self::ALLSUBS => [], self::CLASSIC => []];
            $sources = [];
            $add = static function (string $role, string $key, int $attemptid, int $experimentid) use (&$twins, &$sources): void {
                if (array_key_exists($key, $twins[$role])) {
                    $twins[$role][$key] = null;
                    return;
                }
                $twins[$role][$key] = $attemptid;
                $sources[$role][$key] = $experimentid;
            };
            // The selection's own sittings, for the one decision (classic_reference::decide()).
            $tally = classic_reference::tally();
            foreach ($all->each_observation() as $observation) {
                $role = self::role((string) $observation['strategy']);
                if ($role !== null) {
                    classic_reference::count($tally, ['role' => $role, 'pairkey' => self::pair_key($observation),
                        'valid' => $observation['valid']]);
                }
                if (in_array($role, self::BASELINES, true) && $observation['valid']) {
                    $add(
                        $role,
                        self::pair_key($observation),
                        (int) $observation['attemptid'],
                        (int) $observation['experimentid']
                    );
                }
            }
            $reference = classic_reference::sittings((int) ($filter['experimentid'] ?? 0), $rule, $threshold);
            // What keeps a sitting out of a pair on its own account, as the pair list and the dashboard say it.
            $own = [];
            foreach ($reference['current'] ? self::own_sittings($query, $rule, $threshold, true) : [] as $sitting) {
                $own[(int) $sitting['attemptid']] = $sitting['own'];
            }
            foreach ($reference['current'] ? $reference['sittings'] : [] as $key => $sitting) {
                $add(
                    self::CLASSIC,
                    (string) $key,
                    (int) $sitting['attemptid'],
                    (int) $sitting['reference']['sourceexperimentid']
                );
            }
            foreach ($all->each_observation() as $observation) {
                $role = self::role((string) $observation['strategy']);
                $map = $maps[$observation['runid']] ?? [];
                if ($role === null || $map === []) {
                    continue;
                }
                $pairkey = self::pair_key($observation);
                $full = $observation + results_query::detail($observation);
                // The reference's CLASSIC sitting of this twin is its baseline only where the pair holds — the rule of
                // the dashboard and the pair list (re-audit 2026122200 AK05: the export named it regardless).
                $classic = $pairkey !== '' ? ($twins[self::CLASSIC][$pairkey] ?? null) : null;
                $allsubs = $pairkey !== '' ? ($twins[self::ALLSUBS][$pairkey] ?? null) : null;
                $classicstatus = '';
                $classicreason = '';
                if (in_array($role, self::TARGETS, true)) {
                    $sitting = ['role' => $role, 'pairkey' => $pairkey, 'runid' => $observation['runid'],
                        'twinid' => $observation['twinid'], 'valid' => $observation['valid'],
                        'own' => $own[(int) $observation['attemptid']] ?? null];
                    $sitting['noclassic'] = $reference['current'] ? classic_reference::pair_problem($reference, $sitting)
                        : null;
                    [$classicstatus, $classicreason] = classic_reference::decide($reference, $sitting, $tally);
                    if ($classicstatus === classic_reference::EXCLUDED) {
                        $classic = null;
                    }
                    // Not valid, or the twin sat the mode twice: no partner in the other baseline either, as on the dashboard.
                    if (!$observation['valid'] || ($tally['times'][$role . '|' . $pairkey] ?? 0) > 1) {
                        $allsubs = null;
                    }
                }
                foreach (local_analysis::subscale_rows($full, $map) as $row) {
                    $true = (float) $row['truedelta'];
                    $est = (float) $row['estdelta'];
                    $included = $observation['valid'] && local_analysis::row_is_valid($row, $rule);
                    yield [
                        'mode' => $role,
                        'strategy' => $observation['strategy'],
                        'runid' => $observation['runid'],
                        'attemptid' => $observation['attemptid'],
                        'personid' => $observation['personid'],
                        'twinid' => $observation['twinid'],
                        'pairkey' => $pairkey,
                        'attemptvalid' => (int) $observation['valid'],
                        'validityreason' => (string) ($observation['validityreason'] ?? ''),
                        'category' => $row['category'],
                        'subscale' => $row['subscale'],
                        'items' => $row['items'],
                        'itemssource' => $row['itemssource'],
                        'scalevalid' => (int) $row['scalevalid'],
                        'scalereasons' => implode(',', (array) $row['scalereasons']),
                        'enginescalevalid' => $row['enginescalevalid'] === null ? null : (int) $row['enginescalevalid'],
                        'included' => (int) $included,
                        'truedelta' => $row['truedelta'],
                        'estdelta' => $row['estdelta'],
                        'error' => $row['error'],
                        'localse' => $row['localse'],
                        'threshold' => abs($threshold),
                        'truedeficit' => (int) self::is_target($true, self::DEFICIT, $threshold),
                        'estdeficit' => $row['estdelta'] === null ? null : (int) self::is_target($est, self::DEFICIT, $threshold),
                        'truestrength' => (int) self::is_target($true, self::STRENGTH, $threshold),
                        'eststrength' => $row['estdelta'] === null ? null
                            : (int) self::is_target($est, self::STRENGTH, $threshold),
                        // The twin's sitting in each baseline, where it has a valid one.
                        'baseline_allsubs' => $allsubs,
                        'baseline_classic' => $classic,
                        // Where the CLASSIC sitting is from: this experiment, or the assigned reference (#198 AK05).
                        'baseline_classic_experiment' => $classic !== null ? ($sources[self::CLASSIC][$pairkey] ?? null)
                            : null,
                        // The pair list's decision on this sitting and its reason (classic_reference::decide()), and
                        // the fingerprint of the assignment it was made under.
                        'baseline_classic_status' => $classicstatus,
                        'baseline_classic_reason' => $classicreason,
                        'baseline_classic_assignment' => $classic !== null && $classicstatus === classic_reference::PAIRED
                            ? (string) ($reference['assignment']->compathash ?? '') : '',
                    ];
                }
            }
        })();

        return ['columns' => $columns, 'rows' => $rows];
    }

    /** @var string[] The columns of the paired subscale points (#144). */
    public const POINT_COLUMNS = ['mode', 'baseline', 'attemptid', 'twinattemptid', 'scale', 'truedelta',
        'truedeltabaseline', 'estdeltabaseline', 'estdeltamode', 'errorbaseline', 'errormode'];

    /**
     * The points of every paired comparison as rows: exactly what the plots draw, one per twin and common subscale.
     *
     * @param mixed[] $analysis From analyse().
     * @return array{columns: string[], rows: array<array<mixed>>}
     */
    public static function point_rows(array $analysis): array {
        $rows = [];
        foreach ($analysis['targets'] as $target => $entry) {
            foreach ($entry['baselines'] as $baseline => $comparison) {
                if (empty($comparison['available']) || empty($comparison['paired'])) {
                    continue;
                }
                foreach ($comparison['points'] as $point) {
                    $rows[] = [
                        'mode' => $target, 'baseline' => $baseline, 'attemptid' => $point['attemptid'],
                        'twinattemptid' => $point['twin'], 'scale' => $point['scale'],
                        'truedelta' => $point['truedelta'], 'truedeltabaseline' => $point['truebaseline'],
                        'estdeltabaseline' => $point['estbaseline'], 'estdeltamode' => $point['estmode'],
                        'errorbaseline' => round($point['x'], 6), 'errormode' => round($point['y'], 6),
                    ];
                }
            }
        }

        return ['columns' => self::POINT_COLUMNS, 'rows' => $rows];
    }

    /**
     * The summary as rows: every mode against the truth, and each side of every comparison — for the export.
     *
     * @param mixed[] $analysis From analyse().
     * @return array{columns: string[], rows: array<array<mixed>>}
     */
    public static function summary_rows(array $analysis): array {
        $columns = ['mode', 'compared', 'baseline', 'pairing', 'sittings', 'sittingsall', 'pairs', 'pairable',
            'scales', 'scaleswithitems', 'truetargets', 'targetscovered', 'correlation', 'bias', 'rmse', 'mae',
            'targetrmse', 'recall', 'precision', 'f1', 'spearman', 'top1', 'top3', 'ndcg3', 'meandifference',
            'threshold'];
        $rows = [];
        $threshold = $analysis['threshold'];
        $row = static function (
            string $mode,
            string $compared,
            string $baseline,
            string $pairing,
            array $e,
            array $extra
        ) use ($threshold): array {
            return [
                'mode' => $mode, 'compared' => $compared, 'baseline' => $baseline, 'pairing' => $pairing,
                'sittings' => $e['sittings'] ?? null, 'sittingsall' => $extra['sittingsall'] ?? null,
                'pairs' => $extra['pairs'] ?? null, 'pairable' => $extra['pairable'] ?? null,
                'scales' => $e['scales'] ?? null, 'scaleswithitems' => $extra['withitems'] ?? ($e['withitems'] ?? null),
                'truetargets' => $e['truetargets'] ?? null, 'targetscovered' => $e['targetscovered'] ?? null,
                'correlation' => $e['correlation'] ?? null, 'bias' => $e['bias'] ?? null, 'rmse' => $e['rmse'] ?? null,
                'mae' => $e['mae'] ?? null, 'targetrmse' => $e['targetrmse'] ?? null, 'recall' => $e['recall'] ?? null,
                'precision' => $e['precision'] ?? null, 'f1' => $e['f1'] ?? null, 'spearman' => $e['spearman'] ?? null,
                'top1' => $e['topk'][1]['agreement'] ?? null, 'top3' => $e['topk'][3]['agreement'] ?? null,
                'ndcg3' => $e['topk'][3]['ndcg'] ?? null, 'meandifference' => $extra['meandifference'] ?? null,
                'threshold' => $threshold,
            ];
        };
        foreach ($analysis['targets'] as $target => $entry) {
            $rows[] = $row($target, $target, '', 'truth', $entry['own'], [
                'sittingsall' => $entry['own']['counts']['sittings'], 'withitems' => $entry['own']['counts']['withitems'],
            ]);
            foreach ($entry['baselines'] as $baseline => $comparison) {
                if (empty($comparison['available'])) {
                    $rows[] = $row($target, $baseline, $baseline, 'notavailable', [], []);
                    continue;
                }
                if (!$comparison['paired']) {
                    $rows[] = $row($target, $baseline, $baseline, 'unpaired', $comparison['unpaired'], [
                        'pairs' => 0, 'pairable' => $comparison['pairable'],
                        'sittingsall' => $comparison['counts']['sittings'],
                    ]);
                    continue;
                }
                $extra = ['pairs' => $comparison['pairs'], 'pairable' => $comparison['pairable']];
                $rows[] = $row($target, $target, $baseline, 'paired', $comparison['mode'], $extra);
                $rows[] = $row($target, $baseline, $baseline, 'paired', $comparison['baseline'], $extra);
                $rows[] = $row($target, $target, $baseline, 'pairedcommonscales', $comparison['common']['mode'], $extra
                    + ['meandifference' => $comparison['meandifference']]);
                $rows[] = $row($target, $baseline, $baseline, 'pairedcommonscales', $comparison['common']['baseline'], $extra);
            }
        }

        return ['columns' => $columns, 'rows' => $rows];
    }
}
