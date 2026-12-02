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

namespace local_catquizlab;

use local_catquizlab\local\engine_validity;
use local_catquizlab\local\result_validity;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\result_validity::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\reason_catalog::class)]
/**
 * The one place that decides whether a result may go into the figures (#112).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\result_validity
 * @covers     \local_catquizlab\local\reason_catalog
 */
final class result_validity_test extends \advanced_testcase {
    /** @var array The engine's thresholds of a test that sets none: only the response pattern is checked. */
    protected const THRESHOLDS = ['nmintest' => 0, 'nminscale' => 0, 'semax' => null, 'rootscaleid' => 1];

    /**
     * Evaluate a sitting of a strategy.
     *
     * @param string $strategy The strategy.
     * @param int $played Items played.
     * @param array $with What differs from an ordinary sitting: facts, trace, measure, rule.
     * @return array
     */
    protected function evaluate(string $strategy, int $played, array $with = []): array {
        $trace = ($with['trace'] ?? []) + ['finaltheta' => 0.4, 'stopreason' => '', 'items' => range(1, max(1, $played)),
            'nitems' => $played];
        $facts = ($with['facts'] ?? []) + ['strategy' => $strategy, 'minitems' => 10, 'maxitems' => 30, 'semin' => 0.35,
            'poolsize' => 40, 'played' => $played, 'finalse' => 0.5, 'dropped' => 0, 'enginestatus' => null];
        $measure = array_key_exists('measure', $with) ? $with['measure'] : [
            'scales' => [1 => ['n' => $played, 'fraction' => 0.5, 'se' => (float) $facts['finalse']]],
            'n' => $played, 'fraction' => 0.5, 'engine' => ['valid' => true, 'scales' => []],
        ];

        return result_validity::evaluate_attempt(
            $trace,
            $facts,
            $measure,
            $with['thresholds'] ?? self::THRESHOLDS,
            $with['rule'] ?? engine_validity::RULE_UNIFORM
        );
    }

    /**
     * An adaptive strategy: valid at its target, at its maximum, out of items — not before its minimum.
     *
     * @return void
     */
    public function test_an_adaptive_sitting(): void {
        // The SE target reached after the minimum: the planned end.
        $v = $this->evaluate('fastest', 14, ['facts' => ['finalse' => 0.3]]);
        $this->assertSame([true, 'target_se_reached', []], [$v['valid'], $v['endcode'], $v['reasons']]);
        $this->assertSame([14, 14, 10, true, true, false, 'fastest'], [$v['played_items'], $v['answered_items'],
            $v['required_min_items'], $v['trace_complete'], $v['engine_complete'], $v['technical_failure'], $v['strategy']]);
        $this->assertTrue($v['designstop']);

        // The same SE after seven of ten: the design allows no end there.
        $v = $this->evaluate('fastest', 7, ['facts' => ['finalse' => 0.3]]);
        $this->assertSame([false, 'ended_before_minimum', 'ended_before_minimum'], [$v['valid'], $v['endcode'],
            $v['reasoncode']]);

        // The maximum number of questions: valid.
        $v = $this->evaluate('fastest', 30, ['facts' => ['enginestatus' => 4]]);
        $this->assertSame([true, 'max_items_reached'], [$v['valid'], $v['endcode']]);

        // Out of the pool: not the planned end, and not invalid for that.
        $v = $this->evaluate('fastest', 40, ['facts' => ['enginestatus' => 1, 'maxitems' => 100]]);
        $this->assertSame([true, 'pool_exhausted', false], [$v['valid'], $v['endcode'], $v['designstop']]);
        // Out of eligible questions before the minimum: invalid.
        $v = $this->evaluate('fastest', 6, ['facts' => ['enginestatus' => 1]]);
        $this->assertSame([false, 'no_eligible_item_before_minimum'], [$v['valid'], $v['endcode']]);

        // A time limit: never a result, before or after the minimum (0.7.85, the completion contract: no lab design sets
        // a time limit, so an end by one is the host's, not the design's — docs/dev/host-timeout.md).
        $v = $this->evaluate('fastest', 12, ['facts' => ['enginestatus' => 8]]);
        $this->assertSame([false, 'timeout', ['timeout']], [$v['valid'], $v['endcode'], $v['reasons']]);
        $v = $this->evaluate('fastest', 5, ['facts' => ['enginestatus' => 8]]);
        $this->assertSame([false, 'timeout', ['timeout']], [$v['valid'], $v['endcode'], $v['reasons']]);
    }

    /**
     * A fixed form is complete when it was played in full — whatever ended it.
     *
     * @return void
     */
    public function test_a_fixed_form(): void {
        $v = $this->evaluate('classic', 40);
        $this->assertSame([true, 'fixed_form_complete', 0], [$v['valid'], $v['endcode'], $v['required_min_items']]);
        $this->assertTrue($v['criterionstop']);

        $v = $this->evaluate('classic', 23);
        $this->assertSame([false, 'fixed_form_incomplete', ['fixed_form_incomplete']], [$v['valid'], $v['endcode'],
            $v['reasons']]);
        $this->assertFalse($v['designstop']);

        // Cut off by a time limit: a form not played in full.
        $v = $this->evaluate('classic', 23, ['facts' => ['enginestatus' => 9]]);
        $this->assertSame([false, 'timeout', ['timeout']], [$v['valid'], $v['endcode'], $v['reasons']]);
        // No minimum is asked of a fixed form: its form is its measure.
        $v = $this->evaluate('classic', 4, ['facts' => ['poolsize' => 4]]);
        $this->assertTrue($v['valid']);
        // A run that does not know its pool cannot call a form incomplete.
        $v = $this->evaluate('classic', 23, ['facts' => ['poolsize' => 0]]);
        $this->assertSame('fixed_form_complete', $v['endcode']);
    }

    /**
     * What makes a sitting no result at all, and the engine's definitions on top — for every strategy alike.
     *
     * @return void
     */
    public function test_what_else_makes_a_result_invalid(): void {
        foreach (['fastest', 'allsubs', 'lowestsub', 'highestsub', 'relsubs'] as $strategy) {
            // Without a final ability there is nothing to compare.
            $v = $this->evaluate($strategy, 14, ['trace' => ['finaltheta' => null], 'facts' => ['finalse' => 0.3]]);
            $this->assertSame([false, [result_validity::NO_FINAL_THETA]], [$v['valid'], $v['reasons']], $strategy);

            // The engine ended on an error of its own.
            $v = $this->evaluate($strategy, 14, ['facts' => ['enginestatus' => 3, 'finalse' => 0.3]]);
            $this->assertFalse($v['valid'], $strategy);
            $this->assertContains(result_validity::ENGINE_ERROR, $v['reasons']);
            $this->assertFalse($v['engine_complete']);

            // Every answer correct: no ability is determined — the engine's rule, applied to every strategy.
            $v = $this->evaluate($strategy, 14, ['facts' => ['finalse' => 0.3], 'measure' => [
                'scales' => [1 => ['n' => 14, 'fraction' => 1.0, 'se' => 0.3]], 'n' => 14, 'fraction' => 1.0,
                'engine' => ['valid' => true, 'scales' => []],
            ]]);
            $this->assertSame([false, [engine_validity::FRACTION_ALL_CORRECT]], [$v['valid'], $v['reasons']], $strategy);
            // By the engine's own verdict, which does not check the pattern here, it stands.
            $this->assertTrue($v['enginevalid']);
            $v = $this->evaluate($strategy, 14, ['rule' => engine_validity::RULE_ENGINE, 'facts' => ['finalse' => 0.3],
                'measure' => ['scales' => [1 => ['n' => 14, 'fraction' => 1.0, 'se' => 0.3]], 'n' => 14, 'fraction' => 1.0,
                    'engine' => ['valid' => true, 'scales' => []]]]);
            $this->assertTrue($v['valid'], $strategy);
            $this->assertFalse($v['uniformvalid']);
        }

        // The thresholds are the test's own: SE above its upper bound, fewer answers than its minimum.
        $strict = ['nmintest' => 20, 'nminscale' => 3, 'semax' => 0.4, 'rootscaleid' => 1];
        $v = $this->evaluate('fastest', 14, ['thresholds' => $strict, 'facts' => ['finalse' => 0.5, 'semin' => 0.2]]);
        $this->assertSame([engine_validity::MIN_QUESTIONS, engine_validity::SE_MAX], $v['reasons']);

        // Nothing on record of what was administered, and nothing from the engine: not judgeable.
        $v = result_validity::evaluate_attempt(
            ['finaltheta' => 0.1],
            ['strategy' => 'fastest', 'played' => 0],
            null,
            self::THRESHOLDS
        );
        $this->assertFalse($v['valid']);
        $this->assertFalse($v['trace_complete']);
        $this->assertContains(result_validity::TRACE_INCOMPLETE, $v['reasons']);
        $this->assertContains(engine_validity::NO_ENGINE_DATA, $v['reasons']);
        $this->assertNull($v['answered_items']);
    }

    /**
     * One scale's result: an administered item, a unique mapping, and the engine's definitions.
     *
     * @return void
     */
    public function test_a_scale_result(): void {
        $thresholds = ['nmintest' => 0, 'nminscale' => 3, 'semax' => 0.6, 'rootscaleid' => 1];
        $good = ['n' => 4, 'fraction' => 0.5, 'se' => 0.4];

        $this->assertSame([], result_validity::scale_reasons($good, 4, $thresholds));
        $this->assertSame([engine_validity::N_MIN], result_validity::scale_reasons(['n' => 2] + $good, 2, $thresholds));
        $this->assertSame([engine_validity::SE_MAX], result_validity::scale_reasons(['se' => 0.9] + $good, 4, $thresholds));
        $this->assertSame(
            [engine_validity::FRACTION_ALL_INCORRECT],
            result_validity::scale_reasons(['fraction' => 0.0] + $good, 4, $thresholds)
        );
        // Two engine scales for one subscale of the design: whose estimate would it be?
        $this->assertSame([result_validity::MAPPING_AMBIGUOUS], result_validity::scale_reasons($good, 4, $thresholds, true));
        // The count unknown: not "no item", and not valid.
        $this->assertSame([engine_validity::ITEMS_UNKNOWN], result_validity::scale_reasons(null, null, $thresholds));
        $this->assertSame([engine_validity::ITEMS_UNKNOWN], result_validity::scale_reasons($good, null, $thresholds));
        // Known, and nothing answered on it.
        $this->assertSame([engine_validity::NOT_MEASURED], result_validity::scale_reasons(null, 0, $thresholds));
    }

    /**
     * The engine's newer end codes (status 11, the host's stop code) are read as ends of their own.
     *
     * @return void
     */
    public function test_the_engine_and_host_stop_codes(): void {
        // Status 11, target precision of the main scale (mod_adaptivequiz #20): the planned end.
        $v = $this->evaluate('fastest', 14, ['facts' => ['enginestatus' => 11, 'finalse' => 0.6]]);
        $this->assertSame([true, 'target_se_reached'], [$v['valid'], $v['endcode']]);
        // Without the engine's status, the host's code says the same.
        $v = $this->evaluate('fastest', 14, ['facts' => ['hoststopcode' => 'targetprecision', 'finalse' => 0.6]]);
        $this->assertSame('target_se_reached', $v['endcode']);
        $v = $this->evaluate('fastest', 30, ['facts' => ['hoststopcode' => 'maximumquestions']]);
        $this->assertSame('max_items_reached', $v['endcode']);
        // The host's "no eligible questions" before the minimum is that, not a regular end.
        $v = $this->evaluate('fastest', 6, ['facts' => ['hoststopcode' => 'noeligiblequestions']]);
        $this->assertSame([false, 'no_eligible_item_before_minimum'], [$v['valid'], $v['endcode']]);
        // The engine's number goes first: it tells "before the minimum" apart, the host's code does not.
        $v = $this->evaluate('fastest', 6, ['facts' => ['enginestatus' => 10, 'hoststopcode' => 'noeligiblequestions']]);
        $this->assertSame('no_eligible_item_before_minimum', $v['endcode']);
        // A host code this version does not know decides nothing.
        $v = $this->evaluate('fastest', 14, ['facts' => ['hoststopcode' => 'manual', 'finalse' => 0.3]]);
        $this->assertSame('target_se_reached', $v['endcode']);

        // Status 13 and the host's "scalescomplete" (local_catquiz #172): every measured scale done by its own stop
        // rule after the minimum — a planned end, with an SE above the global target.
        foreach ([['enginestatus' => 13], ['hoststopcode' => 'scalescomplete']] as $facts) {
            $v = $this->evaluate('allsubs', 20, ['facts' => $facts + ['finalse' => 0.5, 'dropped' => 0]]);
            $this->assertSame([true, 'subscale_rule_satisfied'], [$v['valid'], $v['endcode']]);
        }
        // Said before the minimum all the same, it is not a regular end.
        $v = $this->evaluate('allsubs', 6, ['facts' => ['enginestatus' => 13]]);
        $this->assertSame([false, 'ended_before_minimum'], [$v['valid'], $v['endcode']]);
        // The host's own code for running dry before the minimum (adapter #12) is that end.
        $v = $this->evaluate('fastest', 6, ['facts' => ['hoststopcode' => 'noeligiblebeforeminimum']]);
        $this->assertSame([false, 'no_eligible_item_before_minimum'], [$v['valid'], $v['endcode']]);
        // Status 12, the engine's general error: never a valid result, whatever the SE.
        $v = $this->evaluate('fastest', 14, ['facts' => ['enginestatus' => 12, 'finalse' => 0.3]]);
        $this->assertFalse($v['valid']);
        $this->assertContains(result_validity::ENGINE_ERROR, $v['reasons']);
    }

    /**
     * No verdict is not a negative one (re-audit 16.10., AK 7): valid, invalid and unknown apart.
     *
     * @return void
     */
    public function test_unknown_is_not_invalid(): void {
        $noverdict = ['scales' => [1 => ['n' => 14, 'fraction' => 0.5, 'se' => 0.3]], 'n' => 14, 'fraction' => 0.5,
            'engine' => ['valid' => null, 'scales' => [], 'unknown' => engine_validity::UNKNOWN_NO_SCALE_RESULT]];
        $facts = ['facts' => ['finalse' => 0.3]];

        // By the engine's rule: no verdict is unknown, with its cause.
        $v = $this->evaluate('fastest', 14, $facts + ['measure' => $noverdict, 'rule' => engine_validity::RULE_ENGINE]);
        $this->assertSame(
            [false, result_validity::UNKNOWN, engine_validity::UNKNOWN_NO_SCALE_RESULT],
            [$v['valid'], $v['state'], $v['engineunknownreason']]
        );
        // By the uniform rule the same sitting is judged — valid — and the missing engine verdict is still named.
        $v = $this->evaluate('fastest', 14, $facts + ['measure' => $noverdict]);
        $this->assertSame(
            [true, result_validity::VALID, engine_validity::UNKNOWN_NO_SCALE_RESULT],
            [$v['valid'], $v['state'], $v['engineunknownreason']]
        );

        // The engine's "no" is invalid, its "yes" valid; a verdict has no unknown cause.
        $no = ['engine' => ['valid' => false, 'scales' => []]] + $noverdict;
        $v = $this->evaluate('fastest', 14, $facts + ['measure' => $no, 'rule' => engine_validity::RULE_ENGINE]);
        $this->assertSame([result_validity::INVALID, null], [$v['state'], $v['engineunknownreason']]);
        $v = $this->evaluate('fastest', 14, $facts + ['rule' => engine_validity::RULE_ENGINE]);
        $this->assertSame(result_validity::VALID, $v['state']);

        // No engine data at all: by the uniform rule unknown, not invalid — with the cause recorded at collection.
        $v = $this->evaluate('fastest', 14, ['measure' => null, 'facts' => ['finalse' => 0.3,
            'engineunknown' => engine_validity::UNKNOWN_NO_CAT_ATTEMPT]]);
        $this->assertSame([false, result_validity::UNKNOWN, [engine_validity::NO_ENGINE_DATA],
            engine_validity::UNKNOWN_NO_CAT_ATTEMPT], [$v['valid'], $v['state'], $v['reasons'], $v['engineunknownreason']]);
        // A sitting invalid for a reason of its own stays invalid, data or not.
        $v = $this->evaluate('fastest', 6, ['measure' => null, 'facts' => ['finalse' => 0.3]]);
        $this->assertSame(result_validity::INVALID, $v['state']);
        // A cause nobody recorded is said to be that, not guessed.
        $this->assertSame(engine_validity::UNKNOWN_NOT_RECORDED, $v['engineunknownreason']);
    }

    /**
     * The statistical rules and the end of the test, each checkable on its own (#112).
     *
     * A sitting ended before its minimum by the design but statistically sound; a sitting that ended as planned
     * with an SE above the engine's maximum; one with no estimate at all.
     *
     * @return void
     */
    public function test_statistical_validity_is_apart_from_the_end(): void {
        // Ended too early for the design, statistically fine: not valid, statistically valid, the design stop missed.
        $v = $this->evaluate('fastest', 7, ['facts' => ['finalse' => 0.3]]);
        $this->assertSame([false, true, false], [$v['valid'], $v['statisticalvalid'], $v['designstop']]);

        // Ended at its maximum, as planned, but with an SE above the engine's maximum.
        $v = $this->evaluate('fastest', 30, ['facts' => ['finalse' => 0.9], 'thresholds' => ['semax' => 0.5] + self::THRESHOLDS,
            'trace' => ['stopreason' => 'reachedmaximumquestions']]);
        $this->assertFalse($v['statisticalvalid']);
        $this->assertTrue($v['enginefinished']);
        $this->assertFalse($v['valid']);

        // No final estimate: nothing statistical to stand on.
        $v = $this->evaluate('fastest', 14, ['trace' => ['finaltheta' => null], 'facts' => ['finalse' => 0.3]]);
        $this->assertFalse($v['statisticalvalid']);

        // A planned end, statistically sound: everything true.
        $v = $this->evaluate('fastest', 14, ['facts' => ['finalse' => 0.3]]);
        $this->assertSame([true, true, true, true], [$v['valid'], $v['statisticalvalid'], $v['designstop'], $v['enginefinished']]);
    }
}
