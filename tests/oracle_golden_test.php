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

use local_catquizlab\local\model_catalog;
use local_catquizlab\local\person_generator;
use local_catquizlab\local\item_identity;
use local_catquizlab\local\seed_domains;
use local_catquizlab\local\twin_response;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\twin_response::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\response_oracle::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\seed_domains::class)]
/**
 * The oracle's decisions against a golden file (#183 AK03/DoD02, approved 21.12.2026).
 *
 * The oracle answers from seeds alone: a change to how a seed is derived, to the random number it gives, to a model's
 * probabilities or to the rule that turns them into an answer would change every experiment's ground truth without any
 * test failing that checks only properties. The golden file pins the decisions themselves — the seed, the common random
 * number, the true probabilities, the category and the score — for both RNG schemas, two master seeds, two
 * replications, two twins, every model family of the catalogue (dichotomous 1PL/2PL/3PL, PCM, GPCM, GRM, GGRM) and a
 * hierarchical ability profile. The file is the same on every Moodle line and engine set the CI runs PHPUnit on, so the
 * decisions are shown unchanged on both engine branches.
 *
 * Beside the file, the pairing and retry contract: a twin answers an item alike in every run and strategy of its
 * replication (common random numbers), the same presentation asked again gives the same answer however often and in
 * whatever order it is asked (a retry or a late answer changes nothing), a repeated presentation and another
 * replication draw anew, and schema 1 keeps its per-run seeds.
 *
 * To write the file anew after an intended change of the oracle: CATQUIZLAB_ORACLE_GOLDEN_WRITE=1, then review the
 * diff — every changed line is a changed ground truth.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\twin_response
 * @covers     \local_catquizlab\local\response_oracle
 * @covers     \local_catquizlab\local\seed_domains
 */
final class oracle_golden_test extends \basic_testcase {
    /** @var string The golden file. */
    private const GOLDEN = __DIR__ . '/fixtures/oracle_golden.json';

    /**
     * The items: one per model of the catalogue, with parameters that give every category a real probability.
     *
     * @return array<string, mixed[]>
     */
    private static function items(): array {
        return [
            '1pl' => ['model' => '1pl', 'difficulty' => 0.3],
            '2pl' => ['model' => '2pl', 'difficulty' => -0.4, 'discrimination' => 1.7],
            '3pl' => ['model' => '3pl', 'difficulty' => 0.8, 'discrimination' => 1.2, 'guessing' => 0.2],
            'pcm' => ['model' => 'pcm', 'difficulty' => 0.0, 'steps' => [-1.0, 0.2, 1.1]],
            'gpcm' => ['model' => 'gpcm', 'difficulty' => 0.0, 'discrimination' => 1.4, 'steps' => [-0.8, 0.5]],
            'grm' => ['model' => 'grm', 'difficulty' => 0.0, 'steps' => [-1.2, -0.1, 0.9, 1.6]],
            'ggrm' => ['model' => 'ggrm', 'difficulty' => 0.0, 'discrimination' => 0.8, 'steps' => [-0.5, 0.7]],
        ];
    }

    /**
     * A person with a hierarchical profile: global, category and subscale abilities differ, so the scale the item asks
     * for shows in the decision.
     *
     * @param int $replication The replication.
     * @param int $index The twin index.
     * @return \stdClass
     */
    private static function person(int $replication, int $index): \stdClass {
        $shift = 0.35 * $index - 0.2;
        $profile = ['global' => 0.1 + $shift, 'categories' => [
            ['index' => 1, 'theta' => -0.6 + $shift, 'subscales' => [
                ['index' => 1, 'theta' => -0.9 + $shift], ['index' => 2, 'theta' => 0.4 + $shift]]],
            ['index' => 2, 'theta' => 1.1 + $shift, 'subscales' => [['index' => 1, 'theta' => 1.5 + $shift]]],
        ]];

        return (object) ['id' => 100 + $index, 'twinid' => person_generator::twin_id($replication, $index),
            'profilejson' => json_encode($profile)];
    }

    /**
     * A run of a given RNG schema.
     *
     * @param int $id The run id.
     * @param int $master The master seed.
     * @param int $replication The replication.
     * @param int $schema 1 or 2.
     * @return \stdClass
     */
    private static function labrun(int $id, int $master, int $replication, int $schema): \stdClass {
        $manifest = $schema >= 2
            ? ['config' => ['seeds' => seed_domains::manifest_block($master, $replication, 'normal', 'none', 'base')]]
            : ['config' => ['seeds' => []]];

        return (object) ['id' => $id, 'masterseed' => $master, 'replication' => $replication,
            'manifestjson' => json_encode($manifest)];
    }

    /**
     * The item's ground truth row, as the materialiser stores it.
     *
     * @param int $replication The replication.
     * @param string $name The item's name in items().
     * @param int $ordinal Its place, for the key.
     * @param int $category Its category (1-based).
     * @param int $subscale Its subscale (1-based).
     * @return \stdClass
     */
    private static function truth(int $replication, string $name, int $ordinal, int $category, int $subscale): \stdClass {
        $item = self::items()[$name];

        return (object) [
            'itemkey' => item_identity::key($replication, 'default', $category, $subscale, $ordinal),
            'truecategory' => $category, 'truesubscale' => $subscale,
            'truedifficulty' => (float) $item['difficulty'], 'discrimination' => (float) ($item['discrimination'] ?? 1.0),
            'guessing' => (float) ($item['guessing'] ?? 0.0), 'model' => $name,
            'stepsjson' => isset($item['steps']) ? json_encode($item['steps']) : '',
        ];
    }

    /**
     * Every decision of the grid, keyed.
     *
     * @return array<string, mixed[]>
     */
    private static function decisions(): array {
        $out = [];
        $ordinal = 0;
        foreach ([1, 20261221] as $master) {
            foreach ([1, 2] as $replication) {
                foreach ([1, 2] as $schema) {
                    $run = self::labrun(7000 + $replication, $master, $replication, $schema);
                    foreach ([0, 1] as $twin) {
                        $person = self::person($replication, $twin);
                        foreach (array_keys(self::items()) as $i => $name) {
                            [$category, $subscale] = [[1, 1], [1, 2], [2, 1]][$i % 3];
                            $truth = self::truth($replication, $name, ++$ordinal % 50, $category, $subscale);
                            $d = twin_response::draw(
                                $run,
                                $person,
                                json_decode($person->profilejson, true),
                                $truth,
                                [],
                                9000 + $i
                            );
                            $out["m{$master}-r{$replication}-s{$schema}-t{$twin}-{$name}"] = [
                                'seed' => $d['seed'], 'schema' => $d['schema'], 'ability' => round($d['ability'], 12),
                                'uniform' => round($d['uniform'], 15),
                                'probabilities' => array_map(
                                    static fn(float $p): float => round($p, 12),
                                    $d['probabilities']
                                ),
                                'category' => $d['category'], 'choice' => $d['choice'], 'fraction' => $d['fraction'],
                                'polytomous' => $d['polytomous'],
                            ];
                        }
                    }
                }
            }
        }

        return $out;
    }

    /**
     * The decisions are those of the golden file, exactly.
     *
     * @return void
     */
    public function test_the_decisions_are_the_golden_ones(): void {
        $decisions = self::decisions();
        if (getenv('CATQUIZLAB_ORACLE_GOLDEN_WRITE')) {
            file_put_contents(self::GOLDEN, json_encode(
                ['about' => 'local_catquizlab oracle decisions, '
                . 'tests/oracle_golden_test.php (#183 AK03/DoD02)', 'decisions' => $decisions],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            ) . "\n");
        }
        $golden = json_decode((string) file_get_contents(self::GOLDEN), true);
        $this->assertIsArray($golden);
        $this->assertSame(array_keys($golden['decisions']), array_keys($decisions));
        foreach ($decisions as $key => $d) {
            $g = $golden['decisions'][$key];
            foreach (['seed', 'schema', 'category', 'choice', 'polytomous'] as $field) {
                $this->assertSame($g[$field], $d[$field], "{$key}: {$field}");
            }
            $this->assertEqualsWithDelta($g['fraction'], $d['fraction'], 1e-12, "{$key}: fraction");
            $this->assertEqualsWithDelta($g['ability'], $d['ability'], 1e-12, "{$key}: ability");
            $this->assertEqualsWithDelta($g['uniform'], $d['uniform'], 1e-15, "{$key}: uniform");
            $this->assertCount(count($g['probabilities']), $d['probabilities'], "{$key}: categories");
            foreach ($g['probabilities'] as $k => $p) {
                $this->assertEqualsWithDelta($p, $d['probabilities'][$k], 1e-12, "{$key}: P({$k})");
            }
        }
        // The grid covers what it is meant to: every model family, both answer families, both schemas, and answers
        // of more than one category for every polytomous model.
        $models = array_map(static fn(string $k): string => substr($k, strrpos($k, '-') + 1), array_keys($decisions));
        $this->assertSame(array_keys(self::items()), array_values(array_unique($models)));
        foreach (array_keys(self::items()) as $name) {
            $this->assertTrue(model_catalog::has($name), $name);
            $categories = [];
            foreach ($decisions as $key => $d) {
                if (str_ends_with($key, '-' . $name)) {
                    $categories[$d['category']] = true;
                }
            }
            $this->assertGreaterThan(1, count($categories), "{$name}: only one category ever drawn");
        }
    }

    /**
     * A twin answers an item alike in every run and strategy of its replication; another twin and another replication
     * draw anew; schema 1 keeps the seed of its run.
     *
     * @return void
     */
    public function test_twins_pair_and_replications_differ(): void {
        $truth = self::truth(1, '2pl', 7, 1, 1);
        $twin = self::person(1, 0);
        $a = twin_response::seed(self::labrun(11, 42, 1, 2), $twin, $truth, 501);
        $b = twin_response::seed(self::labrun(12, 42, 1, 2), $twin, $truth, 777);
        $this->assertSame($a, $b, 'the same twin, the same item, another run, strategy and question id');
        $this->assertNotSame($a['seed'], twin_response::seed(self::labrun(11, 42, 1, 2), self::person(1, 1), $truth, 501)['seed']);
        $other = self::truth(2, '2pl', 7, 1, 1);
        $this->assertNotSame($a['seed'], twin_response::seed(self::labrun(11, 42, 2, 2), self::person(2, 0), $other, 501)['seed']);
        $this->assertNotSame(
            twin_response::seed(self::labrun(11, 42, 1, 1), $twin, $truth, 501)['seed'],
            twin_response::seed(self::labrun(12, 42, 1, 1), $twin, $truth, 501)['seed'],
            'schema 1 seeds by run'
        );
        $this->assertSame(1, twin_response::seed(self::labrun(11, 42, 1, 1), $twin, $truth, 501)['schema']);
    }

    /**
     * Asked again, the oracle gives the same answer: a retry, a reload, a late answer or another order of the requests
     * changes no decision, as nothing is drawn from a stream; a repeated presentation of the item draws anew.
     *
     * @return void
     */
    public function test_a_retry_changes_no_answer(): void {
        $run = self::labrun(21, 20261221, 1, 2);
        $person = self::person(1, 1);
        $profile = json_decode($person->profilejson, true);
        $truths = [];
        foreach (array_keys(self::items()) as $i => $name) {
            $truths[$name] = self::truth(1, $name, 30 + $i, 2, 1);
        }
        $first = [];
        foreach ($truths as $name => $truth) {
            $first[$name] = twin_response::draw($run, $person, $profile, $truth, [], 1);
        }
        // Asked again, in reverse and each three times, with draws for other people in between.
        foreach (array_reverse($truths, true) as $name => $truth) {
            for ($k = 0; $k < 3; $k++) {
                twin_response::draw($run, self::person(1, 0), $profile, $truth, [], 1);
                $this->assertSame($first[$name], twin_response::draw($run, $person, $profile, $truth, [], 1), $name);
            }
        }
        // A second presentation of an item is another draw (seed_domains::response_crn presentation 2).
        $truth = $truths['2pl'];
        $this->assertNotSame(
            seed_domains::response_crn(20261221, 1, $person->twinid, $truth->itemkey, 1),
            seed_domains::response_crn(20261221, 1, $person->twinid, $truth->itemkey, 2)
        );
        $this->assertSame(
            seed_domains::response_crn(20261221, 1, $person->twinid, $truth->itemkey, 2),
            seed_domains::response_crn(20261221, 1, $person->twinid, $truth->itemkey, 2)
        );
    }
}
