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
 * Tests for the declarative experiment definition and its validator.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab;

use local_catquizlab\local\experiment_definition;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\experiment_definition::class)]
/**
 * Experiment definition validator tests.
 *
 * @covers \local_catquizlab\local\experiment_definition
 */
final class experiment_definition_test extends \advanced_testcase {
    /**
     * The bundled baseline example validates cleanly.
     *
     * @return void
     */
    public function test_example_baseline_is_valid(): void {
        $def = new experiment_definition(experiment_definition::example_baseline());
        $result = $def->validate();

        $this->assertTrue($result['valid'], 'Baseline example should validate. Errors: '
            . implode('; ', $result['errors']));
        $this->assertSame([], $result['errors']);
    }

    /**
     * A definition round-trips through JSON.
     *
     * @return void
     */
    public function test_from_json_roundtrip(): void {
        $json = json_encode(experiment_definition::example_baseline());
        $def = experiment_definition::from_json($json);

        $this->assertTrue($def->validate()['valid']);
    }

    /**
     * Non-JSON input is rejected with a clear exception.
     *
     * @return void
     */
    public function test_from_json_rejects_garbage(): void {
        $this->expectException(\invalid_parameter_exception::class);
        experiment_definition::from_json('not json at all');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('defect_provider')]
    /**
     * Each individual defect is reported.
     *
     * @dataProvider defect_provider
     * @param callable $mutate Applies one defect to the baseline.
     * @return void
     */
    public function test_defects_are_detected(callable $mutate): void {
        $data = experiment_definition::example_baseline();
        $mutate($data);

        $result = (new experiment_definition($data))->validate();
        $this->assertFalse($result['valid']);
        $this->assertNotEmpty($result['errors']);
    }

    /**
     * One-defect mutations of the baseline, each of which must fail validation.
     *
     * @return array
     */
    public static function defect_provider(): array {
        return [
            'missing name'        => [function (array &$d): void {
                unset($d['name']);
            }],
            'blank name'          => [function (array &$d): void {
                $d['name'] = '   ';
            }],
            'bad tier'            => [function (array &$d): void {
                $d['tier'] = 'silver';
            }],
            'bad model'           => [function (array &$d): void {
                $d['model'] = 'quantum';
            }],
            'bad strategy'        => [function (array &$d): void {
                $d['strategy'] = 'vibes';
            }],
            'zero replications'   => [function (array &$d): void {
                $d['replications'] = 0;
            }],
            'seed not int'        => [function (array &$d): void {
                $d['seed'] = 'abc';
            }],
            'missing pool'        => [function (array &$d): void {
                unset($d['pool']);
            }],
            'bad variant'         => [function (array &$d): void {
                $d['pool']['variant'] = 'wobbly';
            }],
            'missing scales'      => [function (array &$d): void {
                unset($d['pool']['scales']);
            }],
            'missing template'    => [function (array &$d): void {
                unset($d['pool']['questiontemplate']);
            }],
            'missing itemnaming'  => [function (array &$d): void {
                unset($d['pool']['itemnaming']);
            }],
            'missing persons'     => [function (array &$d): void {
                unset($d['persons']);
            }],
            'bad stratum'         => [function (array &$d): void {
                $d['persons']['stratum'] = 'lazy';
            }],
            'missing personnaming' => [function (array &$d): void {
                unset($d['persons']['naming']);
            }],
            'min gt max'          => [function (array &$d): void {
                $d['budgets']['minitems'] = 300;
            }],
            'no courses'          => [function (array &$d): void {
                $d['courses'] = [];
            }],
            'no tests'            => [function (array &$d): void {
                unset($d['tests']);
            }],
            'text as a budget the strategy does not read' => [function (array &$d): void {
                $d['budgets']['subscale']['minitems'] = 'three';
            }],
            'text as an error bound' => [function (array &$d): void {
                $d['budgets']['se']['max'] = 'one';
            }],
            'text as a delay'     => [function (array &$d): void {
                $d['timing']['faildelay'] = 'soon';
            }],
            'a number without end' => [function (array &$d): void {
                $d['budgets']['se']['min'] = INF;
            }],
            'an endless number as text, read by the strategy' => [function (array &$d): void {
                $d['budgets']['global']['maxitems'] = '1e999';
            }],
            'an endless number as text, read by nobody' => [function (array &$d): void {
                $d['budgets']['subscale']['maxitems'] = '1e999';
            }],
            'an endless error bound as text' => [function (array &$d): void {
                $d['budgets']['se']['max'] = '-1e999';
            }],
            'an endless cell budget as text' => [function (array &$d): void {
                $d['budgetsbycell'] = ['classic' => ['subscale' => ['maxitems' => '1e999']]];
            }],
            'an endless factor as text' => [function (array &$d): void {
                $d['sweep'] = ['factors' => ['globalbudget' => [10, '1e400']]];
            }],
            'an endless delay as text' => [function (array &$d): void {
                $d['timing']['spacingseconds'] = ' 1e999';
            }],
            'more runs than can be' => [function (array &$d): void {
                $d['replications'] = experiment_definition::MAX_RUNS + 1;
            }],
            'more cells than can be' => [function (array &$d): void {
                $d['sweep'] = ['maxcells' => 1, 'factors' => array_fill_keys(
                    ['stratum', 'severity', 'variant', 'model'],
                    range(1, 20)
                )];
            }],
        ];
    }

    /**
     * The largest plan there can be is taken, with an unlimited maximum and values left empty.
     *
     * @return void
     */
    public function test_the_largest_plan(): void {
        $data = experiment_definition::example_baseline();
        $data['replications'] = experiment_definition::MAX_RUNS;
        $data['budgets']['subscale'] = ['minitems' => '', 'maxitems' => experiment_definition::UNLIMITED];
        $this->assertSame([], (new experiment_definition($data))->validate()['errors']);
    }

    /**
     * What a number may look like: finite, as number or as text, empty, unlimited; and a name that reads like an endless one.
     *
     * @return array<string, array{mixed, mixed, mixed}>
     */
    public static function finite_values(): array {
        return [
            'whole numbers'   => [3, 4, 1.0],
            'numbers as text' => ['3', '4', '0.9'],
            'the largest there is, as text' => ['3', '1e308', '1.0'],
            'the largest there is' => [3, PHP_INT_MAX, 1],
            'empty'           => ['', '', ''],
            'nothing'         => [null, null, null],
            'unlimited'       => ['', experiment_definition::UNLIMITED, '1.0'],
            'unlimited as the engine says it' => [1, experiment_definition::ENGINE_UNLIMITED, '1.0'],
        ];
    }

    /**
     * Every finite, empty or unlimited value of a budget nobody reads stays what it was (#231).
     *
     * @dataProvider finite_values
     * @param mixed $min The smallest number of questions per subscale.
     * @param mixed $max The largest.
     * @param mixed $error The largest standard error.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('finite_values')]
    public function test_finite_values_are_taken(mixed $min, mixed $max, mixed $error): void {
        $data = experiment_definition::example_baseline();
        $data['name'] = '1e999';
        $data['tags'] = ['1e999'];
        $data['courses'][0]['shortname'] = '1e999';
        $data['budgets']['subscale'] = ['minitems' => $min, 'maxitems' => $max];
        $data['budgets']['se']['max'] = $error;
        $definition = new experiment_definition($data);
        $this->assertSame([], $definition->validate()['errors']);
        $this->assertSame($data, $definition->get_raw());
        $this->assertIsString(json_encode($definition->get_normalised(), JSON_THROW_ON_ERROR));
    }

    /**
     * An endless number is named with its field, whether it came as a number or as text, and once.
     *
     * @return void
     */
    public function test_an_endless_number_is_said_with_its_field(): void {
        foreach (['1e999', '-1e999', '1E+400', INF, NAN] as $endless) {
            $data = experiment_definition::example_baseline();
            $data['budgets']['subscale']['maxitems'] = $endless;
            $this->assertSame(
                [get_string('def:numeric', 'local_catquizlab', 'budgets.subscale.maxitems')],
                (new experiment_definition($data))->validate()['errors']
            );
        }
        // And as a file brings it.
        $data = json_decode('{"budgets":{"se":{"max":1e999},"subscale":{"maxitems":"1e999"}}}', true);
        $said = (new experiment_definition(array_replace_recursive(experiment_definition::example_baseline(), $data)))
            ->validate()['errors'];
        $this->assertCount(2, $said);
    }

    /**
     * Defaults are filled for a sparse definition.
     *
     * @return void
     */
    public function test_apply_defaults(): void {
        $normalised = experiment_definition::apply_defaults(['name' => 'x']);

        $this->assertSame('baseline', $normalised['tier']);
        // The engine-side name is accepted on input but normalised away: the
        // public key is what the rest of the pipeline reads (issue #3).
        $this->assertSame('2pl', $normalised['model']);
        $this->assertSame('raschbirnbaum', $normalised['enginemodel']);
        $this->assertSame(1, $normalised['replications']);
        $this->assertSame(10, $normalised['pool']['scales']['categories']);
        $this->assertSame(250, $normalised['budgets']['maxitems']);
        $this->assertSame(250, $normalised['budgets']['global']['maxitems']);
        $this->assertSame(0.35, $normalised['budgets']['se']['min']);
        $this->assertSame(60, $normalised['timing']['faildelay']);
    }
}
