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
 * Whether a sitting's results are valid, by the CAT engine's own definitions.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * The engine's validity, measured with the engine's functions and judged two ways (#112).
 *
 * The definitions are local_catquiz's, not this plugin's:
 *
 * - SE: a scale is not valid with a standard error above the test's
 *   catquiz_standarderror_max (feedbacksettings::filter_semax);
 * - items per scale: fewer answered productive items than the test's
 *   catquiz_minquestionspersubscale (filter_nminscale);
 * - items per test: fewer than catquiz_minquestions in all (filter_nmintest);
 * - response pattern: only 0 < share of points < 1 — all correct or all wrong
 *   leaves the ability undetermined (the strategies' "fraction" rule);
 * - measured: at least one answered item on the scale in this sitting
 *   (attempt_result_validator, issue #128).
 *
 * The measures are the engine's too: N and the share of points per scale from
 * its progress (answered, pilots excluded, a question counted for its scale and
 * every ancestor), the standard error from its stored result, the thresholds
 * from the settings of the test as it was provisioned.
 *
 * The engine applies these rules per strategy, and not every strategy applies
 * every rule: the classical test, allsubs and relsubs never check the response
 * pattern, fastest never checks the standard error or the items per scale.
 * Two verdicts therefore:
 *
 * - uniform: every rule for every strategy — the default of every figure;
 * - engine: attempt_result_validator's verdict, word for word, beside it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class engine_validity {
    /** @var string Standard error above the bound. */
    public const SE_MAX = 'se_max';

    /** @var string No standard error to check against the bound. */
    public const SE_MISSING = 'se_missing';

    /**
     * @var string The sitting's global standard error has no verified source (#197 AK03): its engine values are
     * ambiguous or contradict each other, or the stored value was never verified. Not judged — not a precision.
     */
    public const SE_UNVERIFIED = 'se_unverified';

    /** @var string The root scale the sitting was measured on is not known (#197 AK03): no root of the run is guessed. */
    public const ROOT_UNKNOWN = 'root_unknown';

    /** @var string Fewer items than the minimum, per scale or per test. */
    public const N_MIN = 'n_min';

    /** @var string All answers correct or all wrong. */
    public const FRACTION = 'fraction';

    /** @var string No answered item on the scale in this sitting. */
    public const NOT_MEASURED = 'not_measured';

    /** @var string Every productive item of the scale answered wrongly (local_catquiz #140). */
    public const FRACTION_ALL_INCORRECT = 'fraction_all_incorrect';

    /** @var string Every productive item of the scale answered correctly (local_catquiz #140). */
    public const FRACTION_ALL_CORRECT = 'fraction_all_correct';

    /** @var string The test ended before its minimum of answered productive questions (local_catquiz #141). */
    public const MIN_QUESTIONS = 'min_questions_not_reached';

    /** @var string Nothing measured on the scale, and whether an item was administered is not known (#113). */
    public const ITEMS_UNKNOWN = 'items_unknown';

    /** @var string The engine's data of the sitting could not be read. */
    public const NO_ENGINE_DATA = 'no_engine_data';

    /** @var string More items administered than the test's maximum (adaptivequizcatmodel_catquiz #8). */
    public const MAX_QUESTIONS_EXCEEDED = 'max_questions_exceeded';

    /** @var string Why no engine verdict (re-audit 16.10., AK 7): the engine has no validator to ask. */
    public const UNKNOWN_ENGINE_UNAVAILABLE = 'engine_unavailable';

    /** @var string Why no engine verdict: the sitting has no engine attempt (never started there). */
    public const UNKNOWN_NO_ENGINE_ATTEMPT = 'no_engine_attempt';

    /** @var string Why no engine verdict: the activity's attempt has no CAT attempt to map it to. */
    public const UNKNOWN_NO_CAT_ATTEMPT = 'no_cat_attempt';

    /** @var string Why no engine verdict: the CAT attempt's progress is gone or unreadable. */
    public const UNKNOWN_NO_PROGRESS = 'no_progress';

    /** @var string Why no engine verdict: the engine's validator gave no scale result. */
    public const UNKNOWN_NO_SCALE_RESULT = 'no_scale_result';

    /** @var string Why no engine verdict: the engine's validator threw. */
    public const UNKNOWN_VALIDATOR_EXCEPTION = 'validator_exception';

    /** @var string Why no engine verdict: collected before the cause was recorded; not known. */
    public const UNKNOWN_NOT_RECORDED = 'not_recorded';

    /** @var string[] Every cause of a missing engine verdict, in the order they are checked. */
    public const UNKNOWN_REASONS = [
        self::UNKNOWN_ENGINE_UNAVAILABLE, self::UNKNOWN_NO_ENGINE_ATTEMPT, self::UNKNOWN_NO_CAT_ATTEMPT,
        self::UNKNOWN_NO_PROGRESS, self::UNKNOWN_NO_SCALE_RESULT, self::UNKNOWN_VALIDATOR_EXCEPTION,
        self::UNKNOWN_NOT_RECORDED,
    ];

    /** @var string The uniform verdict: every rule for every strategy. */
    public const RULE_UNIFORM = 'uniform';

    /** @var string The engine's verdict, word for word. */
    public const RULE_ENGINE = 'engine';

    /**
     * Keep a sitting's measure for its subscales, which are read right after it.
     *
     * @param int $attemptid The sitting.
     * @param mixed[]|null $measure Its measure.
     * @return void
     */
    public static function remember(int $attemptid, ?array $measure): void {
        self::$memo['last'] = [$attemptid, $measure];
    }

    /**
     * A sitting's measure kept by remember(), or false when it is not the one kept.
     *
     * @param int $attemptid The sitting.
     * @return array<mixed>|null|false
     */
    public static function recall(int $attemptid) {
        $last = self::$memo['last'] ?? null;

        return $attemptid > 0 && is_array($last) && $last[0] === $attemptid ? $last[1] : false;
    }

    /**
     * @var array{last?: array{0: int, 1: array<mixed>|null}, questionscales?: array<int, array<int, int[]>>,
     *     thresholds?: array<int, array{nmintest: int, nminscale: int, semax: ?float, rootscaleid: int,
     *     source: string}>, batch?: int[], settings?: array<int, array<mixed>>, design?: array<int, array{0: ?\stdClass, 1: int}>,
     *     configs?: array<int, array<mixed>>} Thresholds, question scales, the last measure and what was read ahead for the
     *     batch in hand, for this request only: static for speed, emptied by begin().
     */
    protected static array $memo = [];

    /**
     * Start afresh: every evaluation (results_query) calls this when it is made.
     *
     * A static map outlived the evaluation it belonged to: between tests run
     * and sitting ids repeat after the database is reset, and the scales of an
     * earlier run with the same id were measured. Moodle's request cache
     * avoided that, but asking it for every sitting cost a fifth more time at
     * fifty thousand sittings; a new evaluation is the moment that matters.
     *
     * @return void
     */
    public static function begin(): void {
        self::$memo = [];
    }

    /**
     * Whether the engine's classes are there to measure with.
     *
     * @return bool
     */
    public static function available(): bool {
        return class_exists(\local_catquiz\teststrategy\progress::class)
            && class_exists(\local_catquiz\local\result\attempt_result_validator::class)
            && method_exists(\local_catquiz\teststrategy\progress::class, 'load_for_reading');
    }

    /**
     * What the engine knows about a sitting: N, share of points and SE per scale, and its own verdict.
     *
     * Kept in the trace at collection, so that results do not ask the engine again.
     *
     * @param int $engineattemptid The adaptivequiz attempt.
     * @return array<mixed>|null scales (catscaleid => n, fraction, se, ability), n, fraction, engine (valid,
     *     scales); null without data.
     */
    public static function measure(int $engineattemptid): ?array {
        global $DB;

        if ($engineattemptid <= 0 || !self::available()) {
            return null;
        }
        // Both spellings of the component: the engine writes 'mod_adaptivequiz'
        // when a sitting starts and 'adaptivequiz' once its result page saved it
        // (catquiz::component_names()).
        [$insql, $params] = $DB->get_in_or_equal(['adaptivequiz', 'mod_adaptivequiz'], SQL_PARAMS_NAMED, 'comp');
        $catattempt = $DB->get_record_select(
            'local_catquiz_attempts',
            "attemptid = :attemptid AND component {$insql}",
            ['attemptid' => $engineattemptid] + $params,
            'id, json',
            IGNORE_MULTIPLE
        );
        if (!$catattempt) {
            return null;
        }
        $data = json_decode((string) $catattempt->json, true);
        $data = is_array($data) ? $data : [];
        $se = is_array($data['se'] ?? null) ? $data['se'] : [];
        $abilities = $data['personabilities_abilities'] ?? $data['customscalefeedback_abilities'] ?? [];
        $abilities = is_array($abilities) ? $abilities : [];

        try {
            $progress = \local_catquiz\teststrategy\progress::load_for_reading((int) $catattempt->id);
        } catch (\Throwable $e) {
            // Not swallowed: unmeasured_reason() names it (no_progress), and the collector keeps that.
            $progress = null;
        }
        if ($progress === null) {
            return null;
        }
        $scaleids = array_map('intval', array_unique(array_merge(
            array_keys((array) $progress->get_playedquestions(true)),
            array_keys($abilities),
            array_keys($se)
        )));
        $scales = [];
        foreach ($scaleids as $scaleid) {
            if ($scaleid <= 0) {
                continue;
            }
            $value = $abilities[$scaleid]['value'] ?? ($abilities[$scaleid] ?? null);
            $scales[$scaleid] = [
                'n' => $progress->get_num_answered_productive_questions($scaleid),
                'fraction' => $progress->get_fraction_for_scale($scaleid),
                'se' => isset($se[$scaleid]) && is_numeric($se[$scaleid]) ? (float) $se[$scaleid] : null,
                'ability' => is_numeric($value) ? (float) $value : null,
            ];
        }

        // The engine's own verdict, word for word.
        $engine = self::verdict(static fn() => \local_catquiz\local\result\attempt_result_validator::validate(
            $engineattemptid
        ));

        return [
            'scales' => $scales,
            'n' => $progress->get_num_answered_productive_questions(),
            'fraction' => $progress->get_fraction_for_scale(),
            'engine' => $engine,
        ];
    }

    /**
     * The engine's verdict from its validator: valid, invalid, or none — and then why (#112).
     *
     * Apart from measure() so that every branch can be run: a verdict, an empty set of scale results (no verdict:
     * no_scale_result) and a validator that throws (no verdict: validator_exception, with the message kept).
     *
     * @param callable $validator Returns the engine's attempt result (attempt_result_validator::validate()).
     * @return array<mixed> valid (true, false or null), scales (scale id => valid, reasons), unknown and exception where null.
     */
    public static function verdict(callable $validator): array {
        $engine = ['valid' => null, 'scales' => []];
        try {
            $result = $validator();
            $engine['valid'] = $result->get_scale_results() === [] ? null : (bool) $result->is_valid();
            // What the engine does not count against a result: not primary, hidden, not reported.
            $ignored = class_exists('\local_catquiz\local\result\scale_result') ? [
                \local_catquiz\local\result\scale_result::REASON_NOT_PRIMARY,
                \local_catquiz\local\result\scale_result::REASON_HIDDEN,
                \local_catquiz\local\result\scale_result::REASON_REPORTING_DISABLED,
            ] : [];
            foreach ($result->get_scale_results() as $scaleid => $scaleresult) {
                $engine['scales'][(int) $scaleid] = [
                    'valid' => $scaleresult->statisticallyvalid && $scaleresult->measuredincurrentattempt,
                    'reasons' => array_values(array_diff((array) $scaleresult->rejectionreasons, $ignored)),
                ];
            }
            if ($engine['valid'] === null) {
                $engine['unknown'] = self::UNKNOWN_NO_SCALE_RESULT;
            }
        } catch (\Throwable $e) {
            // No verdict, and why: the cause stays with the sitting's trace (re-audit 16.10., AK 7).
            $engine = ['valid' => null, 'scales' => [], 'unknown' => self::UNKNOWN_VALIDATOR_EXCEPTION,
                'exception' => \core_text::substr(get_class($e) . ': ' . $e->getMessage(), 0, 300)];
        }

        return $engine;
    }

    /**
     * Why measure() has nothing for a sitting — a code, not a guess (re-audit 16.10., AK 7).
     *
     * Checked in the order measure() needs them: the engine's validator, the
     * activity's attempt, the CAT attempt it maps to, that attempt's progress.
     *
     * @param int $engineattemptid The adaptivequiz attempt.
     * @return string One of UNKNOWN_REASONS.
     */
    public static function unmeasured_reason(int $engineattemptid): string {
        global $DB;

        if (!self::available()) {
            return self::UNKNOWN_ENGINE_UNAVAILABLE;
        }
        if ($engineattemptid <= 0 || !$DB->record_exists('adaptivequiz_attempt', ['id' => $engineattemptid])) {
            return self::UNKNOWN_NO_ENGINE_ATTEMPT;
        }
        [$insql, $params] = $DB->get_in_or_equal(['adaptivequiz', 'mod_adaptivequiz'], SQL_PARAMS_NAMED, 'comp');
        $catattemptid = $DB->get_field_select(
            'local_catquiz_attempts',
            'id',
            "attemptid = :attemptid AND component {$insql}",
            ['attemptid' => $engineattemptid] + $params,
            IGNORE_MULTIPLE
        );
        if (!$catattemptid) {
            return self::UNKNOWN_NO_CAT_ATTEMPT;
        }

        return self::UNKNOWN_NO_PROGRESS;
    }

    /**
     * Why a sitting has no engine verdict; null where it has one.
     *
     * @param mixed[]|null $measure From measure(), measure_from_trace() or the trace.
     * @param string|null $recorded The cause recorded at collection, where measure() had nothing.
     * @return string|null One of UNKNOWN_REASONS, or null.
     */
    public static function unknown_reason(?array $measure, ?string $recorded = null): ?string {
        if (self::engine_attempt($measure) !== null) {
            return null;
        }
        $reason = (string) ($measure['engine']['unknown'] ?? '');
        if ($reason === '' && $recorded !== null && $recorded !== '') {
            $reason = $recorded;
        }

        return in_array($reason, self::UNKNOWN_REASONS, true) ? $reason : self::UNKNOWN_NOT_RECORDED;
    }

    /**
     * The same measures from the sitting's own trace, where the engine has none to read (#112).
     *
     * Same definitions as the engine's: an item counts for the scale it is filed
     * under and every ancestor; the share of points is the mean of the answered
     * items' fractions, clamped to [0, 1]; the SE is the one the trace kept. Pilot
     * items are not known here and count — the engine's measure does not. No
     * engine verdict: there is no engine data to give one.
     *
     * @param mixed[] $trace The sitting's trace.
     * @param int $runid The run.
     * @return array<mixed>|null As measure(), with engine verdict null; null without responses.
     */
    public static function measure_from_trace(array $trace, int $runid): ?array {
        // Plain loops: this runs once for every sitting of a view, fifty
        // thousand times for the largest experiments.
        $map = self::question_scales($runid);
        $sums = [];
        $counts = [];
        $sum = 0.0;
        $n = 0;
        // The responses as the collector keeps them (question id => fraction),
        // or as the engine's progress does (question id => questionid, fraction).
        $responses = (array) ($trace['responses'] ?? []);
        if ($responses === []) {
            foreach ((array) ($trace['progress']['responses'] ?? []) as $questionid => $response) {
                $responses[$questionid] = is_array($response) ? ($response['fraction'] ?? null) : null;
            }
        }
        foreach ($responses as $questionid => $fraction) {
            if ($fraction === null || !is_numeric($fraction)) {
                continue;
            }
            $f = (float) $fraction;
            $f = $f < 0.0 ? 0.0 : ($f > 1.0 ? 1.0 : $f);
            $sum += $f;
            $n++;
            foreach ($map[(int) $questionid] ?? [] as $scaleid) {
                $sums[$scaleid] = ($sums[$scaleid] ?? 0.0) + $f;
                $counts[$scaleid] = ($counts[$scaleid] ?? 0) + 1;
            }
        }
        if ($n === 0) {
            return null;
        }
        // Per scale only what is the engine's of the same attempt (#197 AK02).
        $ses = se_source::scale_map($trace);
        $scales = [];
        foreach ($counts as $scaleid => $count) {
            $se = $ses[$scaleid] ?? null;
            $scales[$scaleid] = [
                'n' => $count,
                'fraction' => $sums[$scaleid] / $count,
                'se' => is_numeric($se) ? (float) $se : null,
                'ability' => null,
            ];
        }

        return [
            'scales' => $scales,
            'n' => $n,
            'fraction' => $sum / $n,
            'engine' => ['valid' => null, 'scales' => []],
            'source' => 'trace',
        ];
    }

    /**
     * Question id => the scale it is filed under and its ancestors, for a run.
     *
     * @param int $runid The run.
     * @return array<int, int[]>
     */
    public static function question_scales(int $runid): array {
        global $DB;

        if (isset(self::$memo['questionscales'][$runid])) {
            return self::$memo['questionscales'][$runid];
        }
        // With the other runs of the batch in hand, once: each run's scales and items were two queries of their own.
        $batch = self::$memo['batch'] ?? [];
        $runids = array_values(array_filter(
            in_array($runid, $batch, true) ? $batch : [$runid],
            static fn(int $id): bool => !isset(self::$memo['questionscales'][$id])
        ));
        $scalesof = array_fill_keys($runids, []);
        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'run');
        $parents = [];
        $scales = $DB->get_records_select(
            'local_catquizlab_scalemap',
            'runid ' . $insql,
            $params,
            'id ASC',
            'id, runid, catscaleid, parentcatscaleid'
        );
        foreach ($scales as $scale) {
            $parents[(int) $scale->runid][(int) $scale->catscaleid] = (int) $scale->parentcatscaleid;
        }
        $items = $DB->get_recordset_select(
            'local_catquizlab_item',
            'runid ' . $insql,
            $params,
            'id ASC',
            'id, runid, questionid, assignedcatscaleid, truecatscaleid'
        );
        foreach ($items as $item) {
            $scaleid = (int) ($item->assignedcatscaleid ?: $item->truecatscaleid);
            $chain = [];
            for ($guard = 0; $scaleid > 0 && $guard < 20; $guard++) {
                $chain[] = $scaleid;
                $scaleid = $parents[(int) $item->runid][$scaleid] ?? 0;
            }
            if ((int) $item->questionid > 0 && $chain !== []) {
                $scalesof[(int) $item->runid][(int) $item->questionid] = $chain;
            }
        }
        $items->close();

        foreach ($scalesof as $id => $scales) {
            self::$memo['questionscales'][$id] = $scales;
        }

        return $scalesof[$runid] ?? [];
    }

    /**
     * Read what the rules need of several runs at once, for a pass that is about to go through their sittings (#199 AK02).
     *
     * @param int[] $runids The runs of the batch in hand.
     * @return void
     */
    public static function preload(array $runids): void {
        global $DB;

        $missing = array_values(array_filter($runids, static fn(int $id): bool => !isset(self::$memo['thresholds'][$id])
            && !isset(self::$memo['settings'][$id])));
        self::$memo['batch'] = $runids;
        if ($missing === []) {
            return;
        }
        $found = provisioning_check::engine_settings_of($missing);
        foreach ($missing as $id) {
            self::$memo['settings'][$id] = $found[$id] ?? [];
        }
        $without = array_values(array_diff($missing, array_keys($found)));
        if ($without !== []) {
            // Their values come from the design: the runs' rows and roots, read together.
            $records = $DB->get_records_list('local_catquizlab_run', 'id', $without);
            [$insql, $params] = $DB->get_in_or_equal($without, SQL_PARAMS_NAMED, 'run');
            $roots = [];
            $rows = $DB->get_records_select(
                'local_catquizlab_scalemap',
                "runid $insql AND parentcatscaleid = 0",
                $params,
                'generation ASC, id DESC',
                'id, runid, catscaleid'
            );
            foreach ($rows as $row) {
                $roots[(int) $row->runid] = (int) $row->catscaleid;
            }
            foreach ($without as $id) {
                self::$memo['design'][$id] = [$records[$id] ?? null, $roots[$id] ?? 0];
            }
        }
    }

    /**
     * Name the runs a pass goes through next: what the rules need of one of them is read for all of them, when it is asked
     * for and not before (#199 AK02).
     *
     * @param int[] $runids The runs.
     * @return void
     */
    public static function ahead(array $runids): void {
        self::$memo['batch'] = $runids;
    }

    /**
     * Why there is nothing to measure for engine attempts without a row of the engine: unmeasured_reason() for many at once.
     *
     * @param int[] $engineattemptids The adaptivequiz attempts, none of them with a CAT attempt.
     * @return array<int, string> Each with one of UNKNOWN_REASONS.
     */
    public static function reasons_without_cat_attempt(array $engineattemptids): array {
        global $DB;

        if ($engineattemptids === []) {
            return [];
        }
        if (!self::available()) {
            return array_fill_keys($engineattemptids, self::UNKNOWN_ENGINE_UNAVAILABLE);
        }
        [$insql, $params] = $DB->get_in_or_equal($engineattemptids, SQL_PARAMS_NAMED, 'att');
        $there = $DB->get_fieldset_select('adaptivequiz_attempt', 'id', "id $insql", $params);

        return array_fill_keys(array_map('intval', $there), self::UNKNOWN_NO_CAT_ATTEMPT)
            + array_fill_keys($engineattemptids, self::UNKNOWN_NO_ENGINE_ATTEMPT);
    }

    /**
     * The thresholds the engine ran the test with: from the settings of the run's test.
     *
     * @param int $runid The run.
     * @return array{nmintest: int, nminscale: int, semax: ?float, rootscaleid: int, source: string}
     */
    public static function thresholds(int $runid): array {
        if (isset(self::$memo['thresholds'][$runid])) {
            return self::$memo['thresholds'][$runid];
        }
        $batch = self::$memo['batch'] ?? [];
        if (!isset(self::$memo['settings'][$runid]) && in_array($runid, $batch, true)) {
            self::preload($batch);
        }
        $settings = self::$memo['settings'][$runid] ?? provisioning_check::engine_settings($runid) ?? [];
        $semax = $settings['catquiz_standarderrorgroup']['catquiz_standarderror_max'] ?? null;
        $thresholds = [
            'nmintest' => (int) ($settings['maxquestionsgroup']['catquiz_minquestions'] ?? 0),
            'nminscale' => (int) ($settings['maxquestionsscalegroup']['catquiz_minquestionspersubscale'] ?? 0),
            'semax' => is_numeric($semax) && (float) $semax > 0 ? (float) $semax : null,
            'rootscaleid' => (int) ($settings['catquiz_catscales'] ?? 0),
            'source' => $settings !== [] ? 'engine' : 'none',
        ];
        // Where the engine's test can no longer be read — deleted, or the engine not there — its settings are the
        // values the run provisioned it with, from the run's own design (#112): the rules were silently not applied
        // at all before, and every sitting passed the minimum and the standard error.
        if ($settings === []) {
            $thresholds = self::thresholds_from_design($runid) ?? $thresholds;
        }
        self::$memo['thresholds'][$runid] = $thresholds;

        return $thresholds;
    }

    /**
     * The thresholds as the run provisioned its engine test with them, from its design: what test_provisioner wrote
     * into the engine's settings. Null for a run without a design.
     *
     * @param int $runid The run.
     * @return array{nmintest: int, nminscale: int, semax: ?float, rootscaleid: int, source: string}|null
     */
    protected static function thresholds_from_design(int $runid): ?array {
        global $DB;

        $ahead = self::$memo['design'][$runid] ?? null;
        $record = $ahead !== null ? $ahead[0] : $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        $root = $ahead !== null ? $ahead[1] : null;
        $configs = self::$memo['configs'] ?? [];
        $definition = $record ? run_registry::definition_for($record, $configs) : [];
        self::$memo['configs'] = $configs;
        if ($definition === []) {
            return null;
        }
        $options = test_provisioner::options_from_definition($definition);
        $strategy = (string) ($definition['strategy'] ?? '');
        $root ??= (int) $DB->get_field_sql('SELECT catscaleid FROM {local_catquizlab_scalemap}
            WHERE runid = ? AND parentcatscaleid = 0 ORDER BY generation DESC', [$runid], IGNORE_MULTIPLE);

        return [
            'nmintest' => strategy_catalog::uses($strategy, 'globalmin') ? (int) $options['minquestions'] : 0,
            'nminscale' => strategy_catalog::uses($strategy, 'subscalemin') ? (int) $options['minquestionspersubscale'] : 0,
            'semax' => strategy_catalog::uses_standard_error($strategy) && is_numeric($options['se_max'])
                && (float) $options['se_max'] > 0 ? (float) $options['se_max'] : null,
            'rootscaleid' => $root,
            'source' => 'definition',
        ];
    }

    /**
     * The uniform verdict on one scale: every rule of the engine.
     *
     * @param mixed[]|null $scale The scale's measures (n, fraction, se); null when the engine has none.
     * @param mixed[] $thresholds From thresholds().
     * @param bool $root Whether it is the test's root scale: then the minimum is the test's.
     * @return string[] Reasons it is not valid; empty when it is.
     */
    public static function judge_scale(?array $scale, array $thresholds, bool $root = false): array {
        if ($scale === null || (int) ($scale['n'] ?? 0) <= 0) {
            return [self::NOT_MEASURED];
        }
        $reasons = [];
        // In the engine's words (local_catquiz #140, #141): the test's minimum
        // is min_questions_not_reached, a subscale's n_min; a share of 0 or 1
        // is all incorrect or all correct.
        $minimum = $root ? (int) $thresholds['nmintest'] : (int) $thresholds['nminscale'];
        if ($minimum > 0 && (int) $scale['n'] < $minimum) {
            $reasons[] = $root ? self::MIN_QUESTIONS : self::N_MIN;
        }
        $fraction = $scale['fraction'] ?? null;
        if ($fraction !== null && (float) $fraction <= 0.0) {
            $reasons[] = self::FRACTION_ALL_INCORRECT;
        } else if ($fraction !== null && (float) $fraction >= 1.0) {
            $reasons[] = self::FRACTION_ALL_CORRECT;
        }
        if ($thresholds['semax'] !== null) {
            // Zero, negative (the engine's -1 for a scale without data) or not finite is missing, not precise (#197).
            if (se_source::usable($scale['se'] ?? null) === null) {
                $reasons[] = self::SE_MISSING;
            } else if ((float) $scale['se'] > (float) $thresholds['semax']) {
                $reasons[] = self::SE_MAX;
            }
        }

        return $reasons;
    }

    /**
     * The uniform verdict on a sitting: its global result — the root scale — by every rule.
     *
     * The global standard error is the sitting's one verified value (#197 AK03, re-audit 2026121701): where the
     * caller passes the decision of se_source::global(), that decision alone counts — its root, its status, its
     * value; a raw value of the engine's measures never stands in for a missing, ambiguous, contradicting or
     * unverified one, and a root that is not known is not replaced by the run's. Without such a decision (the rules
     * judged on measures alone) the measures' root value is read, then $finalse.
     *
     * @param mixed[]|null $measure From measure().
     * @param mixed[] $thresholds From thresholds().
     * @param float|null $finalse The trace's final standard error, where the engine stored none for the root.
     * @param mixed[]|null $sesource The sitting's decision from se_source::global() (se, status, rootscaleid).
     * @return string[] Reasons it is not valid; empty when it is.
     */
    public static function judge_attempt(
        ?array $measure,
        array $thresholds,
        ?float $finalse = null,
        ?array $sesource = null
    ): array {
        if ($measure === null) {
            return [self::NO_ENGINE_DATA];
        }
        $unverified = null;
        if ($sesource !== null) {
            $status = (string) ($sesource['status'] ?? se_source::MISSING);
            $se = in_array($status, se_source::usable_statuses(), true) ? se_source::usable($sesource['se'] ?? null) : null;
            if ((int) ($sesource['rootscaleid'] ?? 0) <= 0 && $se === null) {
                $unverified = self::ROOT_UNKNOWN;
            } else if ($se === null && $status !== se_source::MISSING) {
                $unverified = self::SE_UNVERIFIED;
            }
        } else {
            $scale = $measure['scales'][(int) $thresholds['rootscaleid']] ?? null;
            // A missing, zero, negative (the engine's -1 for a scale without data) or not finite error is no
            // precision (#197 AK03).
            $se = (is_array($scale) ? se_source::usable($scale['se'] ?? null) : null) ?? se_source::usable($finalse);
        }
        // The test as a whole: the engine's own N and share over every answer.
        $reasons = self::judge_scale(
            ['n' => (int) ($measure['n'] ?? 0), 'fraction' => $measure['fraction'] ?? null, 'se' => $se],
            $thresholds,
            true
        );
        // Only where the SE rule applies (a fixed form has no bound): nothing to judge, nothing missing.
        if ($unverified !== null && $thresholds['semax'] !== null) {
            // Not a missing value of a known measurement: one that cannot be judged.
            $reasons = array_values(array_diff($reasons, [self::SE_MISSING]));
            $reasons[] = $unverified;
        }

        return $reasons;
    }

    /**
     * The engine's own verdict on a sitting, word for word; null where it gave none.
     *
     * @param mixed[]|null $measure From measure().
     * @return bool|null
     */
    public static function engine_attempt(?array $measure): ?bool {
        $valid = $measure['engine']['valid'] ?? null;

        return $valid === null ? null : (bool) $valid;
    }

    /**
     * A reason's label.
     *
     * @param string $reason A reason code.
     * @return string
     */
    public static function label(string $reason): string {
        $key = 'validity:reason_' . $reason;

        return get_string_manager()->string_exists($key, 'local_catquizlab') ? get_string($key, 'local_catquizlab') : $reason;
    }

    /**
     * Forget cached thresholds — for tests.
     *
     * @return void
     */
    public static function reset(): void {
        self::$memo = [];
    }
}
