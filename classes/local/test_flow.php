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
 * The course of a single test, and whether its precision target was reachable.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Reconstructs what happened during one attempt, step by step.
 *
 * Two sources feed this, and they carry different things.
 *
 * debug_info on the engine's attempt row is a list of per-step snapshots, so it
 * holds the ability trajectory: what the estimate was after each response. That
 * is what the ability curve is drawn from.
 *
 * The progress snapshot holds the scale lifecycle — which scales were active,
 * dropped or locked — and the item sequence, but only the *final* ability per
 * scale rather than a path: progress::update_ability() overwrites the value
 * each time. So progress cannot supply the trajectory, and debug_info cannot
 * supply the lifecycle; the view needs both and says which parts it is missing.
 *
 * The feasibility part answers a question a stop rule cannot answer for itself:
 * an SE target of 0.3 demands an information of 1/0.3² ≈ 11.1, and if the item
 * budget cannot deliver that much information, the test was going to end on
 * exhaustion no matter how good the selection was. Reporting such a run as a
 * stop-rule failure would blame the strategy for an arithmetic impossibility.
 */
class test_flow {
    /** @var string The step series has the ability trajectory from debug_info. */
    public const SOURCE_PROGRESS = 'progress';

    /** @var string The step series has the items but no ability trajectory. */
    public const SOURCE_DEBUG = 'debug';

    /** @var string Neither source was available. */
    public const SOURCE_NONE = 'none';

    /**
     * The information a precision target demands.
     *
     * From SE = 1/sqrt(I), so I = 1/SE².
     *
     * @param float $se The target standard error.
     * @return float|null The required test information, or null for a non-positive target.
     */
    public static function required_information(float $se): ?float {
        if ($se <= 0.0) {
            return null;
        }

        return round(1.0 / ($se * $se), 6);
    }

    /**
     * The standard error a given amount of information yields.
     *
     * @param float $information The test information.
     * @return float|null The standard error, or null for non-positive information.
     */
    public static function standard_error(float $information): ?float {
        if ($information <= 0.0) {
            return null;
        }

        return round(1.0 / sqrt($information), 6);
    }

    /**
     * The step series of one attempt.
     *
     * @param mixed[] $observation One row from {@see results_query::observations()}.
     * @return array{source: string, steps: array<array<mixed>>, scales: array<mixed>, final: array<mixed>,
     *     scalestates: array<array<mixed>>|null}
     */
    public static function steps(array $observation): array {
        $trace = (array) ($observation['trace'] ?? []);
        $progress = (array) ($trace['progress'] ?? []);
        $path = (array) ($trace['abilitypath'] ?? []);

        // The item sequence: from the progress snapshot when it survived, from
        // the trace's item list otherwise.
        $played = array_values((array) ($progress['playedquestions'] ?? []));
        $items = array_values((array) ($trace['items'] ?? []));

        if ($played === [] && $items === []) {
            return ['source' => self::SOURCE_NONE, 'steps' => [], 'scales' => [], 'final' => [], 'scalestates' => null];
        }

        $count = $played !== [] ? count($played) : count($items);
        // Which scales were active, locked or dropped after each step — where
        // the engine recorded their changes (#106); null where it did not.
        $states = scale_states::by_step($trace, $count);
        // The responses by question, once (#147): looked up for every step, they were searched for every step.
        $responseindex = self::response_index((array) ($progress['responses'] ?? []));
        $steps = [];
        for ($index = 0; $index < $count; $index++) {
            $question = $played[$index] ?? null;
            $counts = $states === null ? null : scale_states::counts($states[$index + 1] ?? []);
            $questionid = $question !== null
                ? (int) ($question['id'] ?? $question['questionid'] ?? 0)
                : (int) ($items[$index] ?? 0);
            // The engine's record of the answer, where it kept one: slot, time, state and what was answered (#156).
            $response = $responseindex[(string) $questionid] ?? null;
            $response = is_array($response) ? $response : [];
            $steps[] = [
                'step'       => $index + 1,
                'questionid' => $questionid,
                'slot'       => isset($response['slot']) && is_numeric($response['slot']) ? (int) $response['slot'] : null,
                'time'       => isset($response['timecreated']) && is_numeric($response['timecreated'])
                    ? (int) $response['timecreated'] : null,
                'state'      => isset($response['state']) ? (string) $response['state'] : null,
                'responsesummary' => isset($response['responsesummary']) ? (string) $response['responsesummary'] : null,
                'scaleid'    => $question !== null ? (int) ($question['catscaleid'] ?? 0) : 0,
                // The score is kept with the responses, not with the question:
                // read from the question alone, it was always empty (#106).
                'fraction'   => self::score_of($question, $progress, $responseindex),
                'ability'    => self::ability_at($path, $index),
                // How many scales had an estimate after this step: what the
                // engine's ability path records.
                'scalesestimated' => isset($path[$index]['abilities']) ? count((array) $path[$index]['abilities']) : null,
                // And how many were active, locked or dropped after it.
                'activescales'  => $counts === null ? null : $counts[scale_states::ACTIVE],
                'lockedscales'  => $counts === null ? null : $counts[scale_states::LOCKED],
                'droppedscales' => $counts === null ? null : $counts[scale_states::DROPPED],
            ];
        }
        $runid = (int) ($observation['runid'] ?? 0);
        $rootscaleid = $runid > 0 ? (int) engine_validity::thresholds($runid)['rootscaleid'] : 0;
        $metrics = self::information_path($steps, $played, $trace, $rootscaleid);

        $scales = [];
        if ($progress !== []) {
            $scales = [
                'active'  => array_values((array) ($progress['activescales'] ?? [])),
                'dropped' => array_values((array) ($progress['droppedscales'] ?? [])),
                'locked'  => array_values((array) ($progress['lockedscales'] ?? [])),
                // Question ids per scale. Since local_catquiz#143 (progressformat 2) the engine
                // stores the ids itself; older snapshots hold the full questions.
                'peritem' => array_map(
                    static fn($entries): array => array_map(
                        static fn($entry): int => (int) (is_array($entry) ? ($entry['id'] ?? 0) : $entry),
                        array_values((array) $entries)
                    ),
                    (array) ($progress['playedquestionsbyscale'] ?? [])
                ),
            ];
        } else {
            $scales = ['peritem' => (array) ($trace['questionsperscale'] ?? [])];
        }

        return [
            // The trajectory is what distinguishes a full flow from a bare item
            // list, so it decides which source the view reports.
            'source' => $path !== [] ? self::SOURCE_PROGRESS : self::SOURCE_DEBUG,
            'steps'  => $metrics['steps'],
            'scales' => $scales,
            // Step => scale => state, or null where the engine recorded no changes.
            'scalestates' => $states,
            'final'  => $metrics['final'],
        ];
    }

    /** @var array<int, int> Root engine scale by run, for this request. */
    protected static array $roots = [];

    /**
     * Forget what this request read.
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$roots = [];
    }

    /** @var string[] The metrics a trace can be compared by (#109). */
    public const METRICS = ['ability', 'se', 'ti', 'tiatn', 'tiremainingmin', 'tiremaining', 'scales', 'activescales'];

    /**
     * TI@n and the remaining potential per step, from the engine.
     *
     * TI@n: the information of the n most informative items of the run's pool
     * at the estimate after step n — the most n items could contribute there.
     * Beside the information of the n items actually played ('ti'), it says
     * how close the item selection came to that. Remaining TI (max): what the
     * items not yet played could still add, as the engine's own
     * test-information filter computes it. Both null where the engine or the
     * pool is not there.
     *
     * @param mixed[] $flow What steps() returned.
     * @param mixed[] $trace The collected trace.
     * @param int $runid The run.
     * @param int $maxitems The run's maximum number of questions, -1 for none.
     * @return array<mixed> The flow, its steps with tiatn and tiremaining.
     */
    public static function with_engine_information(array $flow, array $trace, int $runid, int $maxitems = -1): array {
        global $DB;

        $played = array_values((array) ($trace['progress']['playedquestions'] ?? []));
        $model = (string) ($played[0]['model'] ?? '');
        // Once per run, not once per sitting (#156 DoD3): an export of nine thousand sittings asked nine thousand times.
        if (!array_key_exists($runid, self::$roots)) {
            self::$roots[$runid] = (int) $DB->get_field_sql(
                'SELECT catscaleid FROM {local_catquizlab_scalemap} WHERE runid = ? AND parentcatscaleid = 0
              ORDER BY generation DESC',
                [$runid],
                IGNORE_MULTIPLE
            );
        }
        $root = self::$roots[$runid];
        $pool = engine_information::pool($runid, $root, $model);
        $poolsize = $pool === null ? 0 : count($pool);

        // The items played so far, carried from step to step rather than
        // rebuilt at each one: rebuilding is quadratic in the test length.
        $ids = [];
        foreach ($flow['steps'] as $index => $step) {
            $flow['steps'][$index]['tiatn'] = null;
            $flow['steps'][$index]['tiremaining'] = null;
            $flow['steps'][$index]['tiremainingmin'] = null;
            if (isset($played[$index])) {
                $ids[] = (int) ($played[$index]['componentid'] ?? $played[$index]['id'] ?? 0);
            }
            if ($pool === null || $step['ability'] === null) {
                continue;
            }
            $n = (int) $step['step'];
            $allowed = $maxitems < 0 ? $poolsize - $n : $maxitems - $n;
            // One pass over the pool for both values: the engine's arithmetic,
            // computed once per step (#99).
            $metrics = engine_information::step((float) $step['ability'], $pool, $n, $ids, $allowed);
            $flow['steps'][$index]['tiatn'] = $metrics['tiatn'];
            $flow['steps'][$index]['tiremaining'] = $metrics['remaining'];
            $flow['steps'][$index]['tiremainingmin'] = $metrics['remainingmin'];
        }
        $last = $flow['steps'] === [] ? [] : $flow['steps'][count($flow['steps']) - 1];
        $flow['final']['tiatn'] = $last['tiatn'] ?? null;
        $flow['final']['poolsize'] = $poolsize;

        return $flow;
    }

    /**
     * One metric of one sitting, step by step, globally or for one scale (#109).
     *
     * For a scale: its estimate after each step from the ability path, and
     * its test information from the items in its subtree at that estimate —
     * the engine's own arithmetic, checked on the last step against the
     * standard error the engine reports for the scale (a leaf from its own
     * items, a parent from all items below it). Where the check fails the
     * scale's SE and information are null. Which scales were active at a given
     * step the engine does not record: that metric has no per-step values for
     * a scale.
     *
     * @param mixed[] $flow What steps() returned.
     * @param mixed[] $trace The collected trace.
     * @param string $metric One of METRICS.
     * @param int $scaleid 0 for the global ability, else a catscale id.
     * @param int[] $subtree The scale and every scale below it.
     * @param int $runid The run, for the engine's item pool (TI@n of a scale).
     * @param int $subscalemax The run's questions per subscale, -1 for no limit.
     * @return array{points: array<array<mixed>>, consistent: bool, status: string, course: array<mixed>|null}
     *     course: the scale's state step by step (null for the global ability, or where the engine recorded none).
     */
    public static function series(
        array $flow,
        array $trace,
        string $metric,
        int $scaleid = 0,
        array $subtree = [],
        int $runid = 0,
        int $subscalemax = -1
    ): array {
        $points = [];
        if ($scaleid === 0) {
            $field = ['ability' => 'ability', 'se' => 'se', 'ti' => 'ti', 'tiatn' => 'tiatn',
                'tiremainingmin' => 'tiremainingmin', 'tiremaining' => 'tiremaining',
                'scales' => 'scalesestimated', 'activescales' => 'activescales'][$metric] ?? 'ability';
            foreach ($flow['steps'] as $step) {
                $points[] = ['x' => $step['step'], 'y' => $step[$field] ?? null];
            }
            return ['points' => $points, 'consistent' => (bool) ($flow['final']['consistent'] ?? false), 'status' => '',
                'course' => null];
        }

        $path = array_values((array) ($trace['abilitypath'] ?? []));
        $played = array_values((array) ($trace['progress']['playedquestions'] ?? []));
        $subtree = array_map('intval', $subtree === [] ? [$scaleid] : $subtree);
        $values = [];
        foreach ($flow['steps'] as $index => $step) {
            $abilities = (array) ($path[$index]['abilities'] ?? []);
            $theta = isset($abilities[$scaleid]) ? (float) $abilities[$scaleid] : null;
            $ti = null;
            if ($theta !== null) {
                $ti = 0.0;
                for ($j = 0; $j <= $index && $j < count($played); $j++) {
                    if (!in_array((int) ($played[$j]['catscaleid'] ?? 0), $subtree, true)) {
                        continue;
                    }
                    $information = self::item_information((array) $played[$j], $theta);
                    if ($information === null) {
                        $ti = null;
                        break;
                    }
                    $ti += $information;
                }
            }
            $values[] = ['step' => $step['step'], 'theta' => $theta, 'ti' => $ti,
                'se' => ($ti !== null && $ti > 0) ? 1.0 / sqrt($ti) : null];
        }

        // The engine's own error of this scale, of the same attempt (#197 AK02); a missing one is no comparison.
        $engine = se_source::scale_map($trace)[$scaleid] ?? null;
        $last = $values === [] ? null : $values[count($values) - 1];
        $consistent = is_numeric($engine) && $last !== null && $last['se'] !== null
            && abs($last['se'] - (float) $engine) / max((float) $engine, 1e-9) < 0.01;

        $scalepool = (in_array($metric, ['tiatn', 'tiremaining', 'tiremainingmin'], true) && $runid > 0 && $played !== [])
            ? engine_information::pool($runid, $scaleid, (string) ($played[0]['model'] ?? ''))
            : null;
        // What may still be played on this scale (#109): a single subscale is
        // bounded by the questions per subscale; a category of several is not
        // bounded by one number, and the rest of its items is what remains.
        $poolsize = $scalepool === null ? 0 : count($scalepool);
        $bounded = count($subtree) === 1 && $subscalemax > 0;
        $inscale = 0;
        $scaleplayed = [];
        foreach ($values as $index => $value) {
            if (isset($played[$index]) && in_array((int) ($played[$index]['catscaleid'] ?? 0), $subtree, true)) {
                $inscale++;
                $scaleplayed[] = (int) ($played[$index]['componentid'] ?? $played[$index]['id'] ?? 0);
            }
            $metrics = ($scalepool !== null && $value['theta'] !== null && $inscale > 0)
                ? engine_information::step(
                    $value['theta'],
                    $scalepool,
                    $inscale,
                    $scaleplayed,
                    $bounded ? $subscalemax - $inscale : $poolsize - $inscale
                )
                : ['tiatn' => null, 'remaining' => null, 'remainingmin' => null];
            $values[$index]['tiatn'] = $metrics['tiatn'];
            $values[$index]['tiremaining'] = $metrics['remaining'];
            $values[$index]['tiremainingmin'] = $metrics['remainingmin'];
        }

        foreach ($values as $value) {
            $y = null;
            if (in_array($metric, ['tiatn', 'tiremaining', 'tiremainingmin'], true)) {
                $y = $value[$metric] ?? null;
            } else if ($metric === 'ability') {
                $y = $value['theta'];
            } else if ($metric === 'se' && $consistent) {
                $y = $value['se'];
            } else if ($metric === 'ti' && $consistent) {
                $y = $value['ti'];
            }
            // For one scale, "active scales" is whether it was active after the step.
            if ($metric === 'activescales') {
                $states = $flow['scalestates'][$value['step']] ?? null;
                $y = $states === null ? null : (int) (($states[$scaleid] ?? '') === scale_states::ACTIVE);
            }
            $points[] = ['x' => $value['step'], 'y' => $y];
        }

        $progress = (array) ($trace['progress'] ?? []);
        $status = '';
        foreach (['active' => 'activescales', 'dropped' => 'droppedscales', 'locked' => 'lockedscales'] as $label => $key) {
            if (in_array($scaleid, array_map('intval', (array) ($progress[$key] ?? [])), true)) {
                $status = $label;
            }
        }

        return ['points' => $points, 'consistent' => $consistent, 'status' => $status,
            // The scale's state from step to step, where the engine recorded it.
            'course' => isset($flow['scalestates']) && is_array($flow['scalestates'])
                ? scale_states::course($flow['scalestates'], $scaleid)
                : null];
    }

    /**
     * The engine's responses by question id, the first one found for each — as {@see score_of()} finds them by
     * searching: by the response's key, or by its questionid.
     *
     * @param mixed[] $responses The engine's responses.
     * @return array<string, mixed>
     */
    protected static function response_index(array $responses): array {
        $index = [];
        foreach ($responses as $key => $response) {
            $ids = array_unique([(string) $key, (string) (is_array($response) ? ($response['questionid'] ?? '') : '')]);
            foreach ($ids as $id) {
                if ($id !== '' && !array_key_exists($id, $index)) {
                    $index[$id] = $response;
                }
            }
        }

        return $index;
    }

    /**
     * The score of a played question, from wherever the engine kept it.
     *
     * @param mixed[]|null $question The played question.
     * @param mixed[] $progress The progress snapshot.
     * @param mixed[]|null $responseindex Its responses by question id, from {@see response_index()}.
     * @return float|null
     */
    protected static function score_of(?array $question, array $progress, ?array $responseindex = null): ?float {
        if ($question === null) {
            return null;
        }
        if (isset($question['fraction']) && is_numeric($question['fraction'])) {
            return (float) $question['fraction'];
        }
        $id = (string) ($question['id'] ?? $question['questionid'] ?? '');
        if ($responseindex !== null) {
            $response = $responseindex[$id] ?? null;
            return isset($response['fraction']) && is_numeric($response['fraction']) ? (float) $response['fraction'] : null;
        }
        foreach ((array) ($progress['responses'] ?? []) as $key => $response) {
            if ((string) $key === $id || (string) ($response['questionid'] ?? '') === $id) {
                return isset($response['fraction']) && is_numeric($response['fraction']) ? (float) $response['fraction'] : null;
            }
        }

        return null;
    }

    /**
     * Test information and standard error after every step (#106).
     *
     * The engine keeps the item parameters of every question played and the
     * estimate after every step, but neither the information nor the standard
     * error per step. Both follow from those: TI@n is the sum of the item
     * informations at the estimate after step n, and SE = 1/√TI@n. Whether this
     * is the engine's own arithmetic is checked on the last step against the
     * information and standard error the engine does report; where they do not
     * agree — a model whose information is not computed here, a missing
     * estimate — every computed value is withheld (null, shown as N/A) rather
     * than shown unconfirmed.
     *
     * @param mixed[][] $steps The steps built so far.
     * @param mixed[][] $played The played questions, in order, with their parameters.
     * @param mixed[] $trace The collected trace.
     * @param int $rootscaleid The root scale of the run's test, for the engine's global standard error (#197).
     * @return array{steps: array<array<mixed>>, final: array<mixed>}
     */
    public static function information_path(array $steps, array $played, array $trace, int $rootscaleid = 0): array {
        $enginetime = isset($trace['information']) && is_numeric($trace['information']) ? (float) $trace['information'] : null;
        $enginese = se_source::global($trace, $rootscaleid)['se'];

        // Each item's parameters read once (#147): the sum below is over every item played so far at every step's
        // ability, six hundred times six hundred for a long sitting, and reading them each time was most of a step
        // export's time. The same arithmetic, in the same order.
        $parameters = [];
        foreach ($played as $j => $question) {
            $parameters[$j] = self::item_parameters((array) $question);
        }
        foreach ($steps as $index => $step) {
            $ti = null;
            if ($step['ability'] !== null && count($played) > $index) {
                $ti = 0.0;
                $theta = (float) $step['ability'];
                for ($j = 0; $j <= $index; $j++) {
                    if ($parameters[$j] === null) {
                        $ti = null;
                        break;
                    }
                    // The arithmetic of information_at(), written out: called a few hundred thousand times per sitting.
                    [$a, $b, $c] = $parameters[$j];
                    $p = $c + (1.0 - $c) / (1.0 + exp(-$a * ($theta - $b)));
                    $ti += ($p <= 0.0 || $p >= 1.0) ? 0.0 : $a * $a * (($p - $c) ** 2 / (1.0 - $c) ** 2) * ((1.0 - $p) / $p);
                }
            }
            $steps[$index]['ti'] = $ti;
            $steps[$index]['se'] = ($ti !== null && $ti > 0) ? 1.0 / sqrt($ti) : null;
        }

        $last = $steps === [] ? null : $steps[count($steps) - 1];
        $computed = $last['ti'] ?? null;
        $consistent = $computed !== null && $enginetime !== null && $enginetime > 0
            && abs($computed - $enginetime) / $enginetime < 0.001;

        if (!$consistent) {
            foreach ($steps as $index => $step) {
                $steps[$index]['ti'] = null;
                $steps[$index]['se'] = null;
            }
        }

        return [
            'steps' => $steps,
            'final' => [
                'ti'         => $consistent ? $computed : $enginetime,
                'se'         => $enginese ?? ($consistent ? 1.0 / sqrt((float) $computed) : null),
                'engine_ti'  => $enginetime,
                'engine_se'  => $enginese,
                'consistent' => $consistent,
            ],
        ];
    }

    /**
     * Fisher information of a dichotomous logistic item at an ability.
     *
     * For the models whose parameters are a, b and c — Rasch, Birnbaum (2PL)
     * and their three-parameter form: I = a² · ((P − c)² / (1 − c)²) · (1 − P) / P.
     * Anything else returns null and is not guessed at.
     *
     * @param mixed[] $question A played question with model, discrimination, difficulty, guessing.
     * @param float $theta The ability.
     * @return float|null
     */
    public static function item_information(array $question, float $theta): ?float {
        $parameters = self::item_parameters($question);

        return $parameters === null ? null : self::information_at($parameters, $theta);
    }

    /**
     * An item's discrimination, difficulty and guessing, as {@see item_information()} reads them; null for a model it
     * does not compute. Read once per item where the information is computed at many abilities (#147).
     *
     * @param mixed[] $question A played question from the engine's progress.
     * @return float[]|null [a, b, c].
     */
    public static function item_parameters(array $question): ?array {
        $model = (string) ($question['model'] ?? '');
        if (!in_array($model, ['rasch', 'raschbirnbaum', 'mixedraschbirnbaum'], true)) {
            return null;
        }
        $a = $model === 'rasch' ? 1.0 : (float) ($question['discrimination'] ?? 1.0);
        $b = (float) ($question['difficulty'] ?? 0.0);
        $c = $model === 'mixedraschbirnbaum' ? (float) ($question['guessing'] ?? 0.0) : 0.0;
        if ($c < 0.0 || $c >= 1.0) {
            return null;
        }

        return [$a, $b, $c];
    }

    /**
     * An item's information at an ability, from {@see item_parameters()}.
     *
     * @param float[] $parameters [a, b, c].
     * @param float $theta The ability.
     * @return float
     */
    public static function information_at(array $parameters, float $theta): float {
        [$a, $b, $c] = $parameters;
        $p = $c + (1.0 - $c) / (1.0 + exp(-$a * ($theta - $b)));
        if ($p <= 0.0 || $p >= 1.0) {
            return 0.0;
        }

        return $a * $a * (($p - $c) ** 2 / (1.0 - $c) ** 2) * ((1.0 - $p) / $p);
    }

    /**
     * Whether an attempt's precision target was reachable within its budget.
     *
     * The judgement rests on the information the administered items actually
     * carried. Where that is not recorded, the verdict is 'unknown' rather than
     * a guess: declaring a target infeasible on no evidence would excuse a
     * strategy that simply chose badly.
     *
     * @param mixed[] $observation One row from {@see results_query::observations()}.
     * @param mixed[] $cat The run's effective CAT parameters from its manifest.
     * @return array{verdict: string, required: float|null, achieved: float|null,
     *               setarget: float|null, seachieved: float|null, maxitems: int|null}
     */
    public static function feasibility(array $observation, array $cat): array {
        $setarget = isset($cat['se']['min']) ? (float) $cat['se']['min'] : null;
        $maxitems = isset($cat['budgets']['global']['maxitems'])
            ? (int) $cat['budgets']['global']['maxitems']
            : null;
        $required = $setarget === null ? null : self::required_information($setarget);

        $seachieved = $observation['se'] ?? null;
        $achieved = ($seachieved !== null && $seachieved > 0)
            ? round(1.0 / ($seachieved * $seachieved), 6)
            : null;

        $verdict = 'unknown';
        if ($required !== null && $achieved !== null) {
            if ($achieved >= $required) {
                $verdict = 'reached';
            } else if (!empty($observation['stopreached'])) {
                // The engine stopped on a criterion of its own while short of
                // the target: another criterion bit first.
                $verdict = 'stoppedearly';
            } else if ($maxitems !== null && (int) $observation['nitems'] >= $maxitems) {
                // The budget ran out before the target was met. Whether more
                // items would have helped is a separate question; what is
                // certain is that the run had no more to give.
                $verdict = 'budgetexhausted';
            } else {
                $verdict = 'missed';
            }
        }

        return [
            'verdict'    => $verdict,
            'required'   => $required,
            'achieved'   => $achieved,
            'setarget'   => $setarget,
            'seachieved' => $seachieved === null ? null : round((float) $seachieved, 6),
            'maxitems'   => $maxitems,
        ];
    }

    /**
     * Summarise the feasibility verdicts across a set of attempts.
     *
     * @param mixed[] $verdicts Results of {@see self::feasibility()}.
     * @return array<string, int> Verdict => count, plus 'n'.
     */
    public static function summarise_feasibility(array $verdicts): array {
        $counts = [
            'reached' => 0, 'stoppedearly' => 0,
            'budgetexhausted' => 0, 'missed' => 0, 'unknown' => 0,
        ];
        foreach ($verdicts as $verdict) {
            $key = $verdict['verdict'] ?? 'unknown';
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        $counts['n'] = count($verdicts);

        return $counts;
    }

    /**
     * The item budget an SE target implies, given a typical item information.
     *
     * A rough planning figure rather than a prediction: real items differ in
     * information and the estimate moves as the test proceeds. It answers "is
     * this target within an order of magnitude of the budget", which is what a
     * reader needs before blaming a strategy.
     *
     * @param float $setarget The target standard error.
     * @param float $iteminformation The typical information of one item.
     * @return int|null The implied number of items, or null when it is undefined.
     */
    public static function implied_items(float $setarget, float $iteminformation): ?int {
        $required = self::required_information($setarget);
        if ($required === null || $iteminformation <= 0.0) {
            return null;
        }

        return (int) ceil($required / $iteminformation);
    }

    /**
     * The ability estimate recorded after a given step.
     *
     * The path holds one snapshot per step, each a map of scale id to ability.
     * The figure shown is the one for the broadest scale in that snapshot,
     * which is the global estimate the engine was working with at the time.
     *
     * @param mixed[] $path The ability path from debug_info.
     * @param int $index The zero-based step index.
     * @return float|null Null when that step recorded nothing.
     */
    protected static function ability_at(array $path, int $index): ?float {
        $snapshot = $path[$index]['abilities'] ?? null;
        if (!is_array($snapshot) || $snapshot === []) {
            return null;
        }

        // The root scale has the lowest id of the run's scales, being created
        // first; taking the first entry keeps this independent of ordering.
        foreach ($snapshot as $ability) {
            if (is_numeric($ability)) {
                return round((float) $ability, 6);
            }
        }

        return null;
    }
}
