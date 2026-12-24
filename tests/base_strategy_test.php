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

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\form\experiment_form::class)]
/**
 * The base strategy is the author's (#191 AK01): kept with a sweep of strategies, through save, reload and copy; never
 * replaced by "fastest" because it was not sent; a missing or unknown one is an error on its field.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\form\experiment_form
 */
final class base_strategy_test extends \advanced_testcase {
    /**
     * CLASSIC as the base, five adaptive strategies in the sweep: the base is kept, the runs are the sweep's.
     *
     * @return void
     */
    public function test_the_base_strategy_survives_a_sweep_and_a_reload(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $definition = \local_catquizlab\local\experiment_definition::example_baseline();
        $definition['strategy'] = 'classic';
        $definition['sweep']['factors']['strategy'] = ['fastest', 'allsubs'];
        $data = experiment_form::to_form_data($definition, 0);
        $this->assertSame('classic', $data['strategy']);
        $this->assertSame(['fastest', 'allsubs'], array_values($data['sweepstrategies']));

        // Saved again from the form as it is sent (the base strategy is no longer disabled, so it is sent).
        $again = experiment_form::to_definition($data);
        $this->assertSame('classic', $again['strategy'], 'not replaced by fastest');
        $this->assertSame(['fastest', 'allsubs'], array_values($again['sweep']['factors']['strategy']));
        // Copy and reload: the same.
        $this->assertSame('classic', experiment_form::to_form_data($again, 0)['strategy']);
    }

    /**
     * Not sent, or not a strategy: an error on the field, never a silent default.
     *
     * @return void
     */
    public function test_a_missing_or_unknown_base_strategy_is_refused(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $form = new experiment_form(null, ['id' => 0]);
        $base = ['name' => 'S', 'model' => '2pl', 'sweepstrategies' => ['fastest']];
        $missing = get_string('form:strategymissing', 'local_catquizlab');
        $this->assertSame($missing, $form->validation($base, [])['strategy'] ?? null);
        $this->assertSame($missing, $form->validation($base + ['strategy' => 'nonsense'], [])['strategy'] ?? null);
        $this->assertArrayNotHasKey('strategy', $form->validation($base + ['strategy' => 'classic'], []));
    }
}
