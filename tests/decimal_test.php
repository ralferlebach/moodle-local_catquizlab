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

namespace local_catquizlab;

use local_catquizlab\form\experiment_form;
use local_catquizlab\local\decimal;
use local_catquizlab\local\lognormal;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\decimal::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\form\experiment_form::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\lognormal::class)]
/**
 * Decimals in the editor and the defaults of a new experiment (#192): a point or a comma read unambiguously, as the
 * editor's script reads them (the same fixture); nothing unreadable becomes 0; numbers shown in the person's language
 * without rounding; μlog 0.1, σlog 0.3 and 1000 DigiTwins for a new experiment, and a stored one keeping its own.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\decimal
 * @covers     \local_catquizlab\form\experiment_form
 * @covers     \local_catquizlab\local\lognormal
 */
final class decimal_test extends \advanced_testcase {
    /**
     * Every case of the shared fixture.
     *
     * @return void
     */
    public function test_the_server_reads_what_the_editor_reads(): void {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/decimal_parity.json'), true);
        $this->assertGreaterThanOrEqual(20, count($fixture['cases']));
        foreach ($fixture['cases'] as $case) {
            $got = decimal::parse($case['raw']);
            if ($case['value'] === null || $case['value'] === false) {
                $this->assertSame($case['value'], $got, '"' . $case['raw'] . '"');
            } else {
                $this->assertEqualsWithDelta((float) $case['value'], $got, 1e-15, '"' . $case['raw'] . '"');
                $this->assertIsFloat($got);
            }
        }
    }

    /**
     * Shown in the language's way, digits unchanged; integers stay integers; ambiguous input is left as typed.
     *
     * @return void
     */
    public function test_numbers_are_shown_in_the_language_without_rounding(): void {
        $this->assertSame('0,1', decimal::to_locale('0.1', ','));
        $this->assertSame('0.12345678901', decimal::to_locale('0,12345678901', '.'));
        $this->assertSame('-2,5', decimal::to_locale('-2.5', ','));
        $this->assertSame('1.000,5', decimal::to_locale('1.000,5', ','));
        $this->assertSame('abc', decimal::to_locale('abc', ','));
        $this->assertSame('40', decimal::localise(40));
        $this->assertSame('0.123456789', decimal::localise(0.123456789), 'no rounding to a fixed number of places');
    }

    /**
     * A new experiment: μlog 0.1, σlog 0.3, E(a) = exp(0.145), 1000 DigiTwins; a stored one keeps its numbers.
     *
     * @return void
     */
    public function test_the_defaults_of_a_new_experiment_and_stored_ones_unchanged(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->assertSame(0.1, lognormal::DEFAULT_MU);
        $this->assertSame(0.3, lognormal::DEFAULT_SIGMA);
        $this->assertEqualsWithDelta(1.156040, lognormal::expected(0.1, 0.3), 1e-6);
        $this->assertEqualsWithDelta(exp(0.145), lognormal::expected(0.1, 0.3), 1e-15);

        $form = new experiment_form(null, ['id' => 0]);
        $mform = (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);
        $this->assertSame('0.1', $mform->getElementValue('lognormalmu'));
        $this->assertSame('0.3', $mform->getElementValue('lognormalsigma'));
        $this->assertSame('1.15604', $mform->getElementValue('lognormalmean'));
        $this->assertSame('1000', (string) $mform->getElementValue('personcount'));
        $this->assertSame(1000, experiment_form::DEFAULT_PERSONS);

        // A stored definition with its own numbers: opened, copied or imported, they are what it says.
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $definition = \local_catquizlab\local\experiment_definition::example_baseline();
        $definition['persons']['count'] = 37;
        $definition['modelparams']['discrimination'] = ['dist' => 'lognormal', 'meanlog' => 0.0, 'sdlog' => 0.25];
        $data = experiment_form::to_form_data($definition, 0);
        $this->assertSame(37, (int) $data['personcount']);
        $this->assertEqualsWithDelta(0.0, decimal::parse($data['lognormalmu']), 1e-12);
        $this->assertEqualsWithDelta(0.25, decimal::parse($data['lognormalsigma']), 1e-12);
        unset($generator);
    }

    /**
     * Typed with the other mark, a decimal is the same number; an ambiguous one is refused on its field, never 0.
     *
     * @return void
     */
    public function test_the_other_mark_is_read_and_ambiguity_refused(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        experiment_form::mock_submit(['abilitymean' => '0,5', 'abilitysd' => '1.000,5', 'semin' => '0,3', 'catsd' => '0,2',
            'subsd' => '1,2,3']);
        $form = new experiment_form(null, ['id' => 0]);
        // As get_data() does: the definition finished (the marks made the language's), then validated.
        $this->assertFalse($form->is_validated());
        $mform = (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);
        $values = $mform->exportValues();
        $this->assertSame(0.5, $values['abilitymean']);
        $this->assertSame(0.3, $values['semin']);
        $this->assertFalse($values['abilitysd'], 'ambiguous: not a number');
        $errors = $form->validation($values + ['name' => 'D', 'model' => '2pl'], []);
        $this->assertSame(get_string('form:notanumber', 'local_catquizlab'), $errors['abilitysd']);
        $this->assertSame(get_string('form:notanumber', 'local_catquizlab'), $errors['subsd']);
        $this->assertArrayNotHasKey('catsd', $errors);
        $this->assertArrayNotHasKey('abilitymean', $errors);
    }

    /**
     * Levels and per-cell budgets: decimals with either mark, stored locale neutral and shown again unchanged.
     *
     * @return void
     */
    public function test_levels_and_cell_budgets_round_trip(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $parsed = experiment_form::parse_levels("0,3/0,6\n0.25/0.5", 'se');
        $this->assertSame([], $parsed['errors']);
        $this->assertSame([['min' => 0.3, 'max' => 0.6], ['min' => 0.25, 'max' => 0.5]], $parsed['levels']);
        $definition = \local_catquizlab\local\experiment_definition::example_baseline();
        $definition['sweep']['factors']['se'] = $parsed['levels'];
        $data = experiment_form::to_form_data($definition, 0);
        $this->assertSame("0.3/0.6\n0.25/0.5", $data['sweepse']);
        $this->assertSame($parsed['levels'], experiment_form::parse_levels($data['sweepse'], 'se')['levels']);
        $json = json_encode($parsed['levels']);
        $this->assertStringNotContainsString(',3', $json, 'JSON is locale neutral');
    }
    /**
     * A cell's own SE budget (re-audit 16.12.2026, #192 DoD01): typed with either mark, stored locale neutral, shown again
     * unchanged; a value below the float range ("1e-999") is refused on the cell's row and in a swept SE level — never
     * stored as 0.
     *
     * @return void
     */
    public function test_a_cell_se_budget_round_trips_and_an_underflow_is_refused(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $values = ['name' => 'SE cells', 'strategy' => 'fastest', 'poolcategories' => 1, 'poolsubcategories' => 9,
            'poolitems' => 25, 'globalmin' => 27, 'globalmax' => 34, 'semin' => '0.35', 'semax' => '0.75',
            'sweepglobalbudgets' => "27/34\n30/34"];
        $normalised = (new \local_catquizlab\local\experiment_definition(experiment_form::to_definition($values)))
            ->get_normalised();
        $expansion = \local_catquizlab\local\sweep::expand(\local_catquizlab\local\experiment_service::sweep_spec($normalised));
        $cellkey = (string) $expansion['runs'][0]['cellkey'];
        $prefix = experiment_form::cell_prefix($cellkey);

        $definition = experiment_form::to_definition($values + [$prefix . 'key' => $cellkey, $prefix . 'semin' => '0,3',
            $prefix . 'semax' => '0.6']);
        $this->assertSame(['min' => 0.3, 'max' => 0.6], $definition['budgetsbycell'][$cellkey]['se']);
        $this->assertStringNotContainsString('0,3', json_encode($definition), 'JSON is locale neutral');
        $saved = (new \local_catquizlab\local\experiment_definition($definition))->get_normalised();
        $data = experiment_form::to_form_data($saved, 0);
        $this->assertSame('0.3', $data[$prefix . 'semin']);
        $this->assertSame('0.6', $data[$prefix . 'semax']);
        $this->assertSame(['min' => 0.3, 'max' => 0.6], experiment_form::to_definition($values + $data
            + [$prefix . 'key' => $cellkey])['budgetsbycell'][$cellkey]['se'], 'unchanged a second time');

        // Below the float range: no number, on the cell's row and in a swept level.
        $this->assertFalse(decimal::parse('1e-999'));
        $this->assertNotSame([], experiment_form::parse_levels("1e-999/0,5", 'se')['errors']);
        experiment_form::mock_submit($values + [$prefix . 'key' => $cellkey, $prefix . 'semin' => '1e-999',
            $prefix . 'semax' => '0,6']);
        $form = new experiment_form(null, ['existing' => (object) ['id' => 1, 'configjson' => json_encode($normalised)]]);
        $this->assertNull($form->get_data());
        $errors = (array) (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form)->_errors;
        $this->assertNotEmpty(
            array_filter(array_keys($errors), static fn($k): bool => str_starts_with((string) $k, $prefix)),
            json_encode($errors)
        );
    }
}
