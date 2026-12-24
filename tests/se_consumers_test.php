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

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\engine_validity;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\local_analysis;
use local_catquizlab\local\registry;
use local_catquizlab\local\result_validity;
use local_catquizlab\local\results_export;
use local_catquizlab\local\results_query;
use local_catquizlab\local\scale_provisioner;
use local_catquizlab\local\se_source;
use local_catquizlab\local\subscale_evaluator;
use local_catquizlab\local\trace_digest;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\results_query::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\result_validity::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\engine_validity::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\se_source::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\local_analysis::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\subscale_evaluator::class)]
/**
 * Every consumer reads the sitting's one verified decision (#197 AK03, re-audit 2026121701).
 *
 * Six sittings of one run. The engine's measures hold a usable root error of 0.35 for the run's current root, and the
 * trace a stored 0.35 — raw values that must not stand in where the sitting's decision says otherwise:
 *
 * | | kind | row SE | row θ | state | reason |
 * |---|---|---|---|---|---|
 * | V | verified, the run's root | 0.35 | θ | valid | – |
 * | P | verified, measured on the root of an earlier generation (run provisioned again) | 0.35 | θ | valid | – |
 * | C | the engine's values contradict each other (engine-conflict) | – | θ | unknown | se_unverified |
 * | M | the engine kept no root error (missing) | – | θ | invalid | se_missing |
 * | R | older trace with scales of both generations: its root not known, none in its measures | – | θ | unknown | root_unknown |
 * | T | the final θ contradicts the engine's root row | 0.35 | – | unknown | theta_conflict |
 *
 * Checked in the results rows, the validity counts and filters, and the attempt export.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\results_query
 * @covers     \local_catquizlab\local\result_validity
 * @covers     \local_catquizlab\local\engine_validity
 * @covers     \local_catquizlab\local\se_source
 * @covers     \local_catquizlab\local\local_analysis
 * @covers     \local_catquizlab\local\subscale_evaluator
 */
final class se_consumers_test extends \advanced_testcase {
    /** @var array<string, array{0: ?float, 1: bool, 2: string, 3: string}> Kind => [row SE, θ kept, state, reason]. */
    private const EXPECTED = [
        'V' => [0.35, true, result_validity::VALID, ''],
        'P' => [0.35, true, result_validity::VALID, ''],
        'C' => [null, true, result_validity::UNKNOWN, engine_validity::SE_UNVERIFIED],
        'M' => [null, true, result_validity::INVALID, engine_validity::SE_MISSING],
        'R' => [null, true, result_validity::UNKNOWN, engine_validity::ROOT_UNKNOWN],
        'T' => [0.35, false, result_validity::UNKNOWN, result_validity::THETA_CONFLICT],
    ];

    /**
     * Forget what a test read.
     *
     * @return void
     */
    protected function tearDown(): void {
        results_query::reset_caches();
        results_export::reset_caches();
        engine_validity::reset();
        se_source::reset_caches();
        parent::tearDown();
    }

    /**
     * The run and its six sittings.
     *
     * @return array{0: int, 1: array<int, string>} The run, the kind of each sitting by its id.
     */
    private function fixture(): array {
        global $DB;

        $definition = experiment_definition::example_baseline();
        $definition['name'] = 'SE consumers';
        $definition['strategy'] = 'fastest';
        $definition['persons']['count'] = 6;
        $definition['pool']['scales'] = ['categories' => 1, 'subcategories' => 2, 'itemspersubscale' => 10];
        $definition['budgets'] = ['global' => ['minitems' => 4, 'maxitems' => 20],
            'subscale' => ['minitems' => 1, 'maxitems' => 10], 'se' => ['min' => 0.3, 'max' => 0.5]];
        $experimentid = (int) experiment_service::save($definition)['id'];
        experiment_service::create_sweep($experimentid);
        $run = $DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC', '*', 0, 1);
        $run = reset($run);
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_FINISHED, ['id' => $run->id]);
        $base = (int) $run->id * 100;
        // Two generations: the run's current root ($base, generation 2), and the root it had before ($base + 50).
        foreach ([[$base + 50, 1], [$base, 2]] as [$root, $generation]) {
            $DB->insert_record('local_catquizlab_scalemap', (object) ['runid' => $run->id,
                'level' => scale_provisioner::LEVEL_ROOT, 'catscaleid' => $root, 'parentcatscaleid' => 0, 'contextid' => 1,
                'nodekey' => 'root', 'generation' => $generation, 'name' => 'Root', 'timecreated' => time()]);
            foreach ([1, 2] as $s) {
                $DB->insert_record('local_catquizlab_scalemap', (object) ['runid' => $run->id,
                    'level' => scale_provisioner::LEVEL_SUBSCALE, 'catscaleid' => $root + $s, 'parentcatscaleid' => $root,
                    'contextid' => 1, 'nodekey' => 'c1s' . $s, 'generation' => $generation, 'categoryindex' => 1,
                    'subscaleindex' => $s, 'name' => 'S' . $s, 'timecreated' => time()]);
            }
        }
        $kinds = [];
        foreach (array_keys(self::EXPECTED) as $index => $kind) {
            $global = round(-1 + 0.3 * $index, 2);
            $personid = $DB->insert_record('local_catquizlab_person', (object) ['runid' => $run->id,
                'twinid' => sprintf('r001-t%05d', $index + 1), 'twinindex' => $index + 1, 'stratum' => 'subscalevariation',
                'severity' => 'medium', 'abilityglobal' => $global, 'profilejson' => json_encode(['global' => $global,
                    'categories' => [['index' => 1, 'theta' => $global, 'subscales' => [
                        ['index' => 1, 'theta' => $global], ['index' => 2, 'theta' => $global]]]]]),
                'timecreated' => time(), 'timemodified' => time()]);
            $root = $kind === 'P' ? $base + 50 : $base;
            // R: an older trace whose scales belong to both generations — two roots, so none is known.
            $subscales = $kind === 'R' ? [$base + 1, $base + 51] : [$root + 1, $root + 2];
            $responses = [];
            foreach (range(1, 8) as $k) {
                $responses[$base * 100 + $k] = (float) ($k % 2);
            }
            // The engine's measures: 0.35 at the run's current root in every sitting, the raw value no decision may
            // be replaced by; P's own (earlier) root holds 0.35 as well, the current one 2.0 for it.
            $scales = [$base => ['n' => 8, 'fraction' => 0.5, 'se' => $kind === 'P' ? 2.0 : 0.35]];
            if ($kind === 'P') {
                $scales[$base + 50] = ['n' => 8, 'fraction' => 0.5, 'se' => 0.35];
            }
            // Every subscale measured, and valid by the engine's own verdict (re-audit 2026121702: an engine-valid scale
            // of a sitting whose global θ contradicts the engine).
            $scales += array_fill_keys($subscales, ['n' => 4, 'fraction' => 0.5, 'se' => 0.45]);
            if ($kind === 'R') {
                // No root among its measures: the stored 0.35 was the fallback the rules read before (re-audit 2026121701).
                $scales = array_fill_keys($subscales, ['n' => 4, 'fraction' => 0.5, 'se' => 0.45]);
            }
            $trace = ['finaltheta' => $global + 0.05, 'finalse' => 0.35, 'items' => array_keys($responses),
                'responses' => $responses, 'nitems' => 8, 'stopreason' => 'Reached maximum number of questions',
                'hoststopcode' => 'maximumquestions', 'scaleabilities' => array_fill_keys($subscales, $global),
                'scalestandarderrors' => array_fill_keys($subscales, 0.45),
                'enginevalidity' => ['source' => 'engine', 'n' => 8, 'fraction' => 0.5, 'scales' => $scales,
                    'engine' => ['valid' => true, 'scales' => array_fill_keys($subscales, ['valid' => true, 'reasons' => []])]]];
            if ($kind !== 'R') {
                $trace += ['rootscaleid' => $root, 'finalsesource' => match ($kind) {
                    'C' => se_source::CONFLICT, 'M' => se_source::MISSING, default => se_source::ENGINE_ROOT,
                }, 'scalesesource' => array_fill_keys($subscales, se_source::ENGINE_SCALE),
                    'finalthetasource' => $kind === 'T' ? se_source::CONFLICT : se_source::ENGINE_ROOT];
            }
            if ($kind === 'C' || $kind === 'M') {
                unset($trace['finalse']);
            }
            $json = json_encode($trace);
            $id = $DB->insert_record('local_catquizlab_attempt', (object) (['runid' => $run->id, 'personid' => $personid,
                'tries' => 1, 'runtimems' => 60000, 'timecreated' => time(), 'timemodified' => time(), 'engineattemptid' => 0,
                'status' => attempt_scheduler::STATUS_COLLECTED, 'tracejson' => $json, 'tracebytes' => strlen($json)]
                + trace_digest::fields($json)));
            $kinds[(int) $id] = $kind;
        }

        return [(int) $run->id, $kinds];
    }

    /**
     * Rows, states and reasons, kind by kind; the raw root value of the measures moves none of them.
     *
     * @return void
     */
    public function test_rows_states_and_reasons(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$runid, $kinds] = $this->fixture();

        $seen = [];
        foreach ((new results_query(['runid' => $runid, 'validity' => result_validity::ALL]))->each_observation() as $row) {
            $kind = $kinds[(int) $row['attemptid']];
            [$se, $theta, $state, $reason] = self::EXPECTED[$kind];
            $seen[] = $kind;
            $this->assertSame($se, $row['se'], "SE of $kind");
            $this->assertSame($theta, $row['esttheta'] !== null, "θ of $kind");
            $this->assertSame($state, $row['validitystate'], "state of $kind: " . $row['validityreason']);
            if ($reason !== '') {
                $this->assertContains($reason, explode(',', (string) $row['validityreason']), "reason of $kind");
            }
            if ($kind !== 'M') {
                $this->assertNotContains(engine_validity::SE_MISSING, explode(',', (string) $row['validityreason']));
            }
        }
        sort($seen);
        $this->assertSame(['C', 'M', 'P', 'R', 'T', 'V'], $seen);
    }

    /**
     * Counts, filters and the export: the valid figures hold only the two verified sittings; the unknown ones are
     * neither valid nor invalid; the export's error column is empty where the decision has no value.
     *
     * @return void
     */
    public function test_counts_filters_and_export(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$runid, $kinds] = $this->fixture();

        $counts = (new results_query(['runid' => $runid, 'validity' => result_validity::ALL]))->validity_counts();
        $this->assertSame(6, (int) $counts['total']);
        $this->assertSame(2, (int) $counts['valid']);
        $this->assertSame(1, (int) $counts['invalid']);
        $this->assertSame(3, (int) $counts['unknown']);
        foreach (
            [result_validity::VALID => ['P', 'V'], result_validity::INVALID => ['M'],
            result_validity::UNKNOWN => ['C', 'R', 'T']] as $filter => $expected
        ) {
            results_query::reset_caches();
            $got = [];
            foreach ((new results_query(['runid' => $runid, 'validity' => $filter]))->each_observation() as $row) {
                $got[] = $kinds[(int) $row['attemptid']];
            }
            sort($got);
            $this->assertSame($expected, $got, "filter $filter");
        }

        results_query::reset_caches();
        $dataset = results_export::dataset(
            new results_query(['runid' => $runid, 'validity' => result_validity::ALL]),
            results_export::LEVEL_ATTEMPT
        );
        foreach ($dataset['rows'] as $row) {
            $kind = $kinds[(int) $row['attemptid']];
            $expected = self::EXPECTED[$kind][0];
            $this->assertSame($expected === null, $row['se'] === null || $row['se'] === '', "export SE of $kind");
        }
    }

    /**
     * The rule itself: the decision counts, the raw root value of the measures never stands in; without an SE bound
     * (a fixed form) there is nothing to judge and nothing missing.
     *
     * @return void
     */
    public function test_the_rule_reads_the_decision(): void {
        $thresholds = ['nmintest' => 0, 'nminscale' => 0, 'semax' => 0.5, 'rootscaleid' => 10, 'source' => 'engine'];
        $measure = ['n' => 8, 'fraction' => 0.5, 'scales' => [10 => ['n' => 8, 'fraction' => 0.5, 'se' => 0.35]]];
        $decision = static fn(string $status, ?float $se, int $root = 10): array => ['status' => $status, 'se' => $se,
            'rootscaleid' => $root];

        $this->assertSame([], engine_validity::judge_attempt(
            $measure,
            $thresholds,
            0.35,
            $decision(se_source::ENGINE_ROOT, 0.35)
        ));
        $this->assertSame([engine_validity::SE_MAX], engine_validity::judge_attempt(
            $measure,
            $thresholds,
            0.9,
            $decision(se_source::VERIFIED_ROOT, 0.9)
        ));
        $this->assertSame([engine_validity::SE_UNVERIFIED], engine_validity::judge_attempt(
            $measure,
            $thresholds,
            0.35,
            $decision(se_source::CONFLICT, null)
        ));
        $this->assertSame([engine_validity::SE_UNVERIFIED], engine_validity::judge_attempt(
            $measure,
            $thresholds,
            0.35,
            $decision(se_source::UNVERIFIED, 0.35)
        ));
        $this->assertSame([engine_validity::SE_MISSING], engine_validity::judge_attempt(
            $measure,
            $thresholds,
            null,
            $decision(se_source::MISSING, null)
        ));
        $this->assertSame([engine_validity::ROOT_UNKNOWN], engine_validity::judge_attempt(
            $measure,
            $thresholds,
            0.35,
            $decision(se_source::UNVERIFIED, null, 0)
        ));
        // Another root than the run's: its own value counts (0.35), not the run root's.
        $this->assertSame([], engine_validity::judge_attempt(
            ['scales' => [10 => ['n' => 8, 'se' => 2.0]]] + $measure,
            $thresholds,
            0.35,
            $decision(se_source::ENGINE_ROOT, 0.35, 60)
        ));
        // A fixed form: no SE bound.
        $fixed = ['semax' => null] + $thresholds;
        $this->assertSame([], engine_validity::judge_attempt($measure, $fixed, null, $decision(se_source::MISSING, null, 0)));
        $this->assertSame([], engine_validity::judge_attempt($measure, $fixed, null, $decision(se_source::CONFLICT, null)));
    }

    /**
     * The engine scale of a subscale key is the one the sitting estimated, in whatever order the database lists a run's
     * two generations of scales (CI 50873200366, Moodle 4.5 PHP 8.2 pgsql: array_flip() took the earlier generation in
     * one cell, and T's engine verdict was null).
     *
     * @return void
     */
    public function test_the_engine_scale_is_the_sittings_own_in_any_order(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$runid, $kinds] = $this->fixture();
        $t = (int) array_search('T', $kinds, true);
        $observation = null;
        foreach ((new results_query(['runid' => $runid, 'validity' => result_validity::ALL]))->each_observation() as $o) {
            if ((int) $o['attemptid'] === $t) {
                $observation = $o + results_query::detail($o);
            }
        }
        $this->assertNotNull($observation);
        $map = (new results_query(['runid' => $runid]))->scale_maps()[$runid];
        // Both generations map onto the same keys: the database may list either first (CI 50873200366).
        foreach (['as listed' => $map, 'reversed' => array_reverse($map, true)] as $order => $index) {
            $rows = local_analysis::subscale_rows($observation, $index);
            $this->assertCount(2, $rows, $order);
            foreach ($rows as $row) {
                $this->assertTrue($row['enginescalevalid'], "$order: the engine's verdict on the sitting's own scale");
                $this->assertArrayHasKey($row['catscaleid'], (array) $observation['trace']['scaleabilities'], $order);
            }
        }
        // And the map itself comes in one order, by id.
        $ids = array_keys($DB->get_records('local_catquizlab_scalemap', ['runid' => $runid,
            'level' => \local_catquizlab\local\scale_provisioner::LEVEL_SUBSCALE], 'id ASC', 'catscaleid'));
        $this->assertSame($ids, array_keys($map));
    }

    /**
     * The local consumers (re-audit 2026121702): the sitting whose final θ contradicts the engine (T) keeps its
     * subscale estimates and the engine's verdict on them, but has no deviation — none in the rows, the spread, the
     * valid figures by either rule, or the deficit evaluation; counted apart with its reason. Not measured against 0,
     * not against the mean of its subscales.
     *
     * @return void
     */
    public function test_local_consumers_without_a_global_reference(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$runid, $kinds] = $this->fixture();
        $t = (int) array_search('T', $kinds, true);
        $v = (int) array_search('V', $kinds, true);

        $byattempt = [];
        foreach (
            (new results_query(['runid' => $runid, 'validity' => result_validity::ALL]))
                ->each_subscale_observation() as $row
        ) {
            $byattempt[(int) $row['attemptid']][] = $row;
        }
        $this->assertCount(2, $byattempt[$t]);
        foreach ($byattempt[$t] as $row) {
            $this->assertNull($row['estdelta']);
            $this->assertNull($row['error']);
            $this->assertNull($row['within1se']);
            $this->assertSame(result_validity::THETA_CONFLICT, $row['referencereason']);
            $this->assertSame(result_validity::UNKNOWN, $row['validitystate']);
            $this->assertFalse($row['valid']);
            // Its own estimate and the engine's verdict stay.
            $this->assertIsFloat($row['esttheta']);
            $this->assertTrue($row['enginescalevalid']);
            $this->assertFalse(local_analysis::row_is_valid($row, engine_validity::RULE_UNIFORM));
            $this->assertFalse(local_analysis::row_is_valid($row, engine_validity::RULE_ENGINE));
        }
        foreach ($byattempt[$v] as $row) {
            $this->assertEqualsWithDelta(-0.05, $row['estdelta'], 1e-6);
            $this->assertNull($row['referencereason']);
        }

        results_query::reset_caches();
        $coverage = (new results_query(['runid' => $runid, 'validity' => result_validity::ALL]))->scale_coverage();
        $this->assertSame(2, (int) $coverage['unknownreference']);
        $this->assertSame(2, (int) $coverage['reasons'][result_validity::THETA_CONFLICT]);
        $spreadall = 0;
        foreach ($coverage['spread'] as $sets) {
            $spreadall += (int) ($sets['all']['n'] ?? 0);
        }
        // Every scale result with a reference is in the spread, T's two are not.
        $withreference = 0;
        foreach ($byattempt as $rows) {
            foreach ($rows as $row) {
                $withreference += $row['estdelta'] === null ? 0 : 1;
            }
        }
        $this->assertGreaterThan(0, $withreference);
        $this->assertSame($withreference, $spreadall);

        foreach ([engine_validity::RULE_UNIFORM, engine_validity::RULE_ENGINE] as $rule) {
            results_query::reset_caches();
            $ids = [];
            foreach (
                (new results_query(['runid' => $runid, 'validity' => result_validity::VALID, 'validityrule' => $rule]))
                    ->each_subscale_observation() as $row
            ) {
                $ids[] = (int) $row['attemptid'];
            }
            $this->assertNotContains($t, $ids, "valid local rows, rule $rule");
        }

        // The ranking of a sitting's subscales: T's rows cannot be ranked.
        $this->assertNull(local_analysis::ranking($byattempt[$t], 'fastest'));
        $this->assertNotNull(local_analysis::ranking($byattempt[$v], 'fastest'));

        // The deficit evaluation: T out, counted; the others measured against their own final θ.
        $summary = subscale_evaluator::evaluate_run($runid);
        $this->assertSame(1, $summary['unknownreference']);
        $this->assertSame(0, $summary['meanreference']);
    }

    /**
     * The older trace without any final θ keeps its reference: the mean of its subscale estimates, said apart.
     *
     * @return void
     */
    public function test_older_traces_keep_the_mean_reference(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        [$runid, $kinds] = $this->fixture();
        $v = (int) array_search('V', $kinds, true);
        $trace = json_decode((string) $DB->get_field('local_catquizlab_attempt', 'tracejson', ['id' => $v]), true);
        unset($trace['finaltheta'], $trace['finalthetasource']);
        $json = json_encode($trace);
        $DB->update_record('local_catquizlab_attempt', (object) (['id' => $v, 'tracejson' => $json,
            'tracebytes' => strlen($json)] + trace_digest::fields($json)));

        $summary = subscale_evaluator::evaluate_run($runid);
        $this->assertSame(1, $summary['meanreference']);
        $this->assertSame(1, $summary['unknownreference']);
        $this->assertGreaterThan(0, $summary['n']);
    }
}
