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
 * Whether a sitting's result may go into the results.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Three questions about a sitting, kept apart (#118).
 *
 * Did the engine finish it? Did it end as the design planned — a stop rule met?
 * And may its result go into the figures? A low standard error after seven of
 * fifteen questions is an engine that finished, a design stop not reached and a
 * result that is not valid: the design does not allow an end there.
 *
 * The one place results ask this: evaluate_attempt() for a sitting,
 * scale_reasons() for one scale's result of it (#112).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class result_validity {
    /** @var string Results of valid sittings only: the default of every aggregated view. */
    public const VALID = 'valid';

    /** @var string Results of invalid sittings only. */
    public const INVALID = 'invalid';

    /** @var string Every collected sitting, marked. */
    public const ALL = 'all';

    /**
     * Results that cannot be judged (re-audit 16.10., AK 7): no verdict is not a negative one.
     *
     * By the engine's rule a sitting without the engine's verdict; by the
     * uniform rule one whose only obstacle is missing data. Kept apart from
     * INVALID in every count, filter and export.
     */
    public const UNKNOWN = 'unknown';

    /** @var string[] Reasons that say only that data is missing — under the uniform rule, unknown rather than invalid. */
    public const DATA_MISSING = [engine_validity::NO_ENGINE_DATA, self::TRACE_INCOMPLETE, self::COMPLETION_UNKNOWN,
        engine_validity::SE_UNVERIFIED, engine_validity::ROOT_UNKNOWN, self::THETA_CONFLICT];

    /**
     * @var string The final θ of the sitting contradicts the engine's result row of its root (#197 AK03,
     * finalthetasource engine-conflict): no estimate is used, and the sitting is not judged.
     */
    public const THETA_CONFLICT = 'theta_conflict';

    /** @var string The completion contract could not decide how the sitting ended: no regular result, not judged. */
    public const COMPLETION_UNKNOWN = 'completion_unknown';

    /** @var string The completion contract found a technical end (host time limit, engine error, closed by somebody). */
    public const COMPLETION_TECHNICAL = 'completion_technical';

    /** @var string The completion contract found an end before the design allowed one (form broken off, minimum). */
    public const COMPLETION_INCOMPLETE = 'completion_incomplete';

    /** @var string No final ability, or not a number. */
    public const NO_FINAL_THETA = 'no_final_theta';

    /** @var string The engine ended the sitting on an error of its own. */
    public const ENGINE_ERROR = 'engine_error';

    /** @var string Nothing recorded of the items the sitting was given. */
    public const TRACE_INCOMPLETE = 'trace_incomplete';

    /** @var string The scale's mapping to a subscale of the design is not unique. */
    public const MAPPING_AMBIGUOUS = 'mapping_ambiguous';

    /** @var string[] The engine's own end codes that are errors, not ends. */
    public const ENGINE_ERRORS = ['errorfetchnextquestion', 'emptyfirstquestionlist', 'errornoitems', 'statusundefined',
        // The engine's general error, a status of its own since local_catquiz 2026111701.
        'error'];

    /**
     * Whether a sitting's result may go into the figures — the one place that decides (#112).
     *
     * Every results view asks here, and nowhere else: the overview, the global
     * and local figures, detection, robustness, comparison, the exports. The
     * rules, each from the effective definition of the run and the engine's own
     * definitions — no number is written down here:
     *
     * - no technical failure (a failed sitting is not collected, and an engine
     *   that ended on an error of its own has not finished a test);
     * - a final ability that is a number;
     * - the items the sitting was given are on record;
     * - an end the design allows: not before the strategy's minimum number of
     *   questions, a fixed form played in full, a time limit only where the
     *   design allowed an end at that point — not valid as such, not invalid as
     *   such; running out of the pool is an end like any other, and so is the
     *   maximum number of questions;
     * - the engine's definitions of a valid result (engine_validity): standard
     *   error within its upper bound, the minimum of answered items, a response
     *   pattern that determines an ability.
     *
     * Two verdicts come of it: the uniform one — every rule for every strategy,
     * the default — and the engine's own, word for word. Which of them decides
     * is the caller's rule.
     *
     * @param mixed[] $trace The sitting's trace.
     * @param mixed[] $facts The run's design and the sitting's end: strategy, minitems, maxitems, semin,
     *      poolsize, played, finalse, dropped, enginestatus, hoststopcode, engineunknown (why the engine
     *      had nothing, as recorded).
     * @param mixed[]|null $measure The engine's measures of the sitting (engine_validity::measure()).
     * @param mixed[] $thresholds The engine's thresholds of the run's test (engine_validity::thresholds()).
     * @param string $rule engine_validity::RULE_UNIFORM or RULE_ENGINE.
     * @return array<mixed> valid, state (VALID, INVALID or UNKNOWN), engineunknownreason, reasoncode (the first
     *      reason), reasons, endcode, played_items, answered_items, required_min_items, trace_complete,
     *      engine_complete, technical_failure, strategy, uniformvalid, enginevalid, enginefinished,
     *      designstop, criterionstop.
     */
    public static function evaluate_attempt(
        array $trace,
        array $facts,
        ?array $measure,
        array $thresholds,
        string $rule = engine_validity::RULE_UNIFORM
    ): array {
        $strategy = (string) ($facts['strategy'] ?? '');
        $played = (int) ($facts['played'] ?? ($trace['nitems'] ?? count((array) ($trace['items'] ?? []))));
        $finalse = $facts['finalse'] ?? null;
        $endcode = reason_catalog::outcome((string) ($trace['stopreason'] ?? ''), $facts);
        $end = self::evaluate($endcode);
        $reasons = $end['valid'] ? [] : [$endcode];

        // The engine's own word on how it ended, where it gave one.
        $status = isset($facts['enginestatus']) && is_numeric($facts['enginestatus']) ? (int) $facts['enginestatus'] : null;
        $enginecode = reason_catalog::engine_code(
            (string) ($trace['stopreason'] ?? ''),
            $status,
            isset($facts['hoststopcode']) && $facts['hoststopcode'] !== '' ? (string) $facts['hoststopcode'] : null
        );
        $enginecomplete = !in_array((string) $enginecode, self::ENGINE_ERRORS, true);
        if (!$enginecomplete) {
            $reasons[] = self::ENGINE_ERROR;
        }

        // The minimum the strategy holds a sitting to — none for a fixed form.
        $minapplies = $strategy === '' || strategy_catalog::uses($strategy, 'globalmin');
        $required = $minapplies ? (int) ($facts['minitems'] ?? 0) : 0;
        $fixedform = $strategy !== '' && strategy_catalog::fixed_form($strategy);
        // A time limit is never an end of a lab design (re-audit 27.11.2026): the lab provisions every test without
        // one (test_provisioner, catquiz_includetimelimit 0), so the host's time limit closes a lab sitting only
        // through the engine's default for tests without one: a technical end, not a result, whatever was played.
        // Until 0.7.84 a timeout above the minimum counted as valid.
        if ($endcode === 'timeout') {
            $reasons[] = 'timeout';
        }
        // The completion contract's verdict, where the sitting has one (collected from 0.7.85 on): only a regular end
        // is a result; a technical, broken-off or undecided one is not, and an undecided one is not judged either.
        $completion = isset($trace['completion']) && is_array($trace['completion']) ? $trace['completion'] : null;
        if (completion_contract::regular($completion) === false) {
            $reasons[] = match ((string) ($completion['class'] ?? '')) {
                completion_contract::TECHNICAL => self::COMPLETION_TECHNICAL,
                completion_contract::INCOMPLETE => self::COMPLETION_INCOMPLETE,
                default => self::COMPLETION_UNKNOWN,
            };
        }

        if (($trace['finalthetasource'] ?? '') === se_source::CONFLICT) {
            $reasons[] = self::THETA_CONFLICT;
        } else if (!isset($trace['finaltheta']) || !is_numeric($trace['finaltheta'])) {
            $reasons[] = self::NO_FINAL_THETA;
        }
        // What was administered, question by question: the local figures and
        // the engine's rules are measured from it.
        $tracecomplete = (array) ($trace['items'] ?? []) !== [] || (array) ($trace['responses'] ?? []) !== []
            || (array) ($trace['progress']['responses'] ?? []) !== [];
        if (!$tracecomplete && $measure === null) {
            $reasons[] = self::TRACE_INCOMPLETE;
        }

        // The engine's definitions, every rule for every strategy.
        // The global SE from the sitting's one verified decision where the caller has it (#197 AK03).
        $statistical = engine_validity::judge_attempt(
            $measure,
            $thresholds,
            is_numeric($finalse) ? (float) $finalse : null,
            isset($facts['sesource']) && is_array($facts['sesource']) ? $facts['sesource'] : null
        );
        $reasons = array_values(array_unique(array_merge($reasons, $statistical)));
        $uniformvalid = $reasons === [];
        $enginevalid = engine_validity::engine_attempt($measure);
        $valid = $rule === engine_validity::RULE_ENGINE ? $enginevalid === true : $uniformvalid;
        // Valid, invalid — or not to be judged, which is neither (AK 7).
        $engineunknown = engine_validity::unknown_reason(
            $measure,
            isset($facts['engineunknown']) ? (string) $facts['engineunknown'] : null
        );
        if ($rule === engine_validity::RULE_ENGINE) {
            $state = $enginevalid === null ? self::UNKNOWN : ($enginevalid ? self::VALID : self::INVALID);
        } else {
            $state = $uniformvalid ? self::VALID
                : (array_diff($reasons, self::DATA_MISSING) === [] ? self::UNKNOWN : self::INVALID);
        }

        return [
            'valid' => $valid,
            'state' => $state,
            // Why the engine gave no verdict, where it gave none: one of engine_validity::UNKNOWN_REASONS.
            'engineunknownreason' => $engineunknown,
            'reasoncode' => $reasons[0] ?? ($valid ? '' : 'engine'),
            'reasons' => $reasons,
            'endcode' => $endcode,
            'played_items' => $played,
            'answered_items' => $measure !== null ? (int) ($measure['n'] ?? 0) : null,
            'required_min_items' => $required,
            'trace_complete' => $tracecomplete,
            'engine_complete' => $enginecomplete,
            // Only collected sittings are evaluated: a sitting that failed
            // technically has no result, and is counted where sittings are.
            'technical_failure' => false,
            'strategy' => $strategy,
            'uniformvalid' => $uniformvalid,
            'enginevalid' => $enginevalid,
            'enginefinished' => $enginecomplete,
            // The statistical rules alone (#112): SE, answered items, response pattern — by the engine's
            // definitions, on an estimate that exists; apart from how the test ended.
            'statisticalvalid' => $statistical === []
                && array_intersect([self::NO_FINAL_THETA, self::THETA_CONFLICT], $reasons) === [],
            'designstop' => $end['designstop'],
            'criterionstop' => $end['criterionstop'],
        ];
    }

    /**
     * Whether one scale's result of a sitting may go into the local figures (#112, section 2).
     *
     * Beyond the sitting being valid — which the caller knows — a scale result
     * needs: at least one item actually administered on the scale, known from
     * the sitting's own steps (#113); a ground truth and an estimate, which is
     * what makes it a row at all; a mapping to one subscale of the design; and
     * the engine's definitions of a valid scale result.
     *
     * @param mixed[]|null $measured The engine's measures of the scale: n, fraction, se.
     * @param int|null $items Items administered on the scale; null where not known.
     * @param mixed[] $thresholds The engine's thresholds of the run's test.
     * @param bool $ambiguous Whether more than one engine scale maps to this subscale.
     * @return string[] Reasons it is not valid; empty when it is.
     */
    public static function scale_reasons(?array $measured, ?int $items, array $thresholds, bool $ambiguous = false): array {
        $reasons = [];
        if ($ambiguous) {
            $reasons[] = self::MAPPING_AMBIGUOUS;
        }
        if ($items === null && $measured === null) {
            // Nothing measured and the count unknown: "no item on this scale"
            // would be a statement nobody can make.
            $reasons[] = engine_validity::ITEMS_UNKNOWN;

            return $reasons;
        }
        if ($items === null) {
            $reasons[] = engine_validity::ITEMS_UNKNOWN;
        }

        return array_values(array_unique(array_merge($reasons, engine_validity::judge_scale($measured, $thresholds))));
    }

    /**
     * Evaluate a collected sitting by its end.
     *
     * @param string $reasoncode Its end, as reason_catalog::outcome() classifies it.
     * @return array{valid: bool, reason: string, enginefinished: bool, designstop: bool, criterionstop: bool}
     */
    public static function evaluate(string $reasoncode): array {
        $invalid = in_array($reasoncode, reason_catalog::INVALID_OUTCOMES, true);

        return [
            'valid' => !$invalid,
            'reason' => $invalid ? $reasoncode : '',
            // A collected sitting is one the engine finished; failures are not collected.
            'enginefinished' => true,
            'designstop' => reason_catalog::is_design_stop($reasoncode),
            // The stop rules' success: a criterion met, not the maximum or exhaustion.
            'criterionstop' => reason_catalog::is_criterion_stop($reasoncode),
        ];
    }
}
