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

/**
 * The budget check of the editor uses the budgets each cell is actually run with (#191 AK03, DoD01).
 *
 * Shared budgets, then the swept level, the strategy's own budgets, the cell's own budgets, and the strategy's
 * neutralisation — the resolution of sweep::apply_factors(). 9 subscales × 25 items: allsubs with 300–400 / 3–5 is
 * refused (at most 45 can be played, the pool has 225), 27–34 / 3–5 is accepted.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\form\experiment_form
 */
final class effective_budget_test extends \advanced_testcase {
    /**
     * The form data of a 9 × 25 pool (one domain of nine subscales, 25 items each).
     *
     * @param mixed[] $values What differs.
     * @return mixed[]
     */
    protected function values(array $values): array {
        return $values + [
            'name' => 'Effective budgets', 'strategy' => 'classic',
            'poolcategories' => 1, 'poolsubcategories' => 9, 'poolitems' => 25,
            'globalmin' => 27, 'globalmax' => 34, 'subscalemin' => 3, 'subscalemax' => 5,
        ];
    }

    /**
     * Submit the real form and return its validation errors.
     *
     * @param mixed[] $values The form data.
     * @param mixed[] $customdata The form's custom data (an existing experiment for its cells).
     * @return string[]
     */
    protected function errors(array $values, array $customdata = []): array {
        \local_catquizlab\form\experiment_form::mock_submit($this->values($values));
        $form = new \local_catquizlab\form\experiment_form(null, $customdata);
        $form->get_data();
        $property = new \ReflectionProperty(\moodleform::class, '_form');
        $property->setAccessible(true);

        return (array) $property->getValue($form)->_errors;
    }

    /**
     * Whether any error names the feasibility of a budget.
     *
     * @param string[] $errors The errors.
     * @return bool
     */
    protected function budget_refused(array $errors): bool {
        foreach ($errors as $message) {
            if (preg_match('/questions (can be played|in all|per subscale)|needs at least/', $message)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The reported case and its correct counterpart, with allsubs in a mixed sweep.
     *
     * @return void
     */
    public function test_shared_budgets_red_and_green(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $sweep = ['sweepstrategies' => ['classic', 'fastest', 'allsubs']];
        $errors = $this->errors($sweep + ['globalmin' => 300, 'globalmax' => 400]);
        $this->assertArrayHasKey('subscalemax', $errors, json_encode($errors));
        $this->assertStringContainsString('45', $errors['subscalemax']);
        $this->assertArrayHasKey('globalmin', $errors);
        $this->assertStringContainsString('225', $errors['globalmin']);
        // Named by the strategy that cannot meet it, not by the classical test or the CAT.
        $this->assertStringContainsString('Infer all subscales', $errors['subscalemax']);

        $this->assertFalse($this->budget_refused($this->errors($sweep)));
    }

    /**
     * Strategies without subscale budgets are not checked against them; the classical test has no item limit.
     *
     * @return void
     */
    public function test_cat_only_and_classic_only_have_no_subscale_check(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $impossible = ['globalmin' => 30, 'globalmax' => 40, 'subscalemin' => 20, 'subscalemax' => 1];
        $this->assertFalse($this->budget_refused($this->errors($impossible + ['strategy' => 'fastest'])));
        $this->assertFalse($this->budget_refused($this->errors($impossible + ['strategy' => 'classic'])));
        // The same values with allsubs are refused.
        $this->assertTrue($this->budget_refused($this->errors($impossible + ['strategy' => 'allsubs'])));
    }

    /**
     * A swept level is checked as the level it is, on the sweep's field, with the cell it makes.
     *
     * @return void
     */
    public function test_a_swept_level_in_both_directions(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        // The shared budget is impossible, but every cell runs with a swept level that is possible: accepted.
        $errors = $this->errors([
            'strategy' => 'allsubs', 'globalmin' => 300, 'globalmax' => 400, 'sweepglobalbudgets' => "27/34\n30/40",
        ]);
        $this->assertFalse($this->budget_refused($errors), json_encode($errors));

        // A good shared budget with one impossible swept level: refused on the sweep's field, the cell named.
        $errors = $this->errors(['strategy' => 'allsubs', 'sweepglobalbudgets' => "27/34\n300/400"]);
        $this->assertArrayHasKey('sweepglobalbudgets', $errors, json_encode($errors));
        $this->assertArrayNotHasKey('globalmin', $errors);
        $this->assertStringContainsString('300', $errors['sweepglobalbudgets']);
    }

    /**
     * The strategy's own budgets come before the swept level and the shared one, in both directions.
     *
     * @return void
     */
    public function test_a_strategy_override_in_both_directions(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $sweep = ['sweepstrategies' => ['classic', 'allsubs']];
        // Shared impossible for allsubs, its own budget possible: accepted (the classical test has no item limit).
        $errors = $this->errors($sweep + ['globalmin' => 300, 'globalmax' => 400,
            'perstrategy_allsubs_globalmin' => 27, 'perstrategy_allsubs_globalmax' => 34]);
        $this->assertFalse($this->budget_refused($errors), json_encode($errors));

        // Shared possible, its own budget impossible: refused on its own row.
        $errors = $this->errors($sweep + ['perstrategy_allsubs_globalmin' => 300, 'perstrategy_allsubs_globalmax' => 400]);
        $this->assertArrayHasKey('perstrategygroup_allsubs', $errors, json_encode($errors));
        $this->assertArrayNotHasKey('globalmin', $errors);

        // The CAT with the same impossible shared minimum is refused too: it runs with the shared budget.
        $errors = $this->errors(['sweepstrategies' => ['fastest', 'allsubs'], 'globalmin' => 300, 'globalmax' => 400,
            'perstrategy_allsubs_globalmin' => 27, 'perstrategy_allsubs_globalmax' => 34]);
        $this->assertArrayHasKey('globalmin', $errors);
        $this->assertStringContainsString('225', $errors['globalmin']);
        $this->assertArrayNotHasKey('perstrategygroup_allsubs', $errors);
    }

    /**
     * A cell's own budget comes last, in both directions, and the error is on that cell's row.
     *
     * @return void
     */
    public function test_a_cell_override_in_both_directions(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $sweep = ['sweepstrategies' => ['classic', 'allsubs']];
        $definition = \local_catquizlab\form\experiment_form::to_definition($this->values($sweep));
        $normalised = (new \local_catquizlab\local\experiment_definition($definition))->get_normalised();
        $existing = (object) ['id' => 1, 'configjson' => json_encode($normalised)];
        $expansion = \local_catquizlab\local\sweep::expand(\local_catquizlab\local\experiment_service::sweep_spec($normalised));
        $cellkey = '';
        foreach ($expansion['runs'] as $run) {
            if ($run['definition']['strategy'] === 'allsubs') {
                $cellkey = (string) $run['cellkey'];
            }
        }
        $this->assertNotSame('', $cellkey);
        $prefix = \local_catquizlab\form\experiment_form::cell_prefix($cellkey);
        $custom = ['existing' => $existing];

        // Shared possible, the allsubs cell's own minimum impossible: refused on that cell's row.
        $errors = $this->errors($sweep + [$prefix . 'key' => $cellkey, $prefix . 'globalmin' => '300',
            $prefix . 'globalmax' => '400'], $custom);
        $this->assertArrayHasKey($prefix . 'group', $errors, json_encode($errors));
        $this->assertArrayNotHasKey('globalmin', $errors);

        // Shared impossible, the cell's own budget possible: accepted.
        $errors = $this->errors($sweep + ['globalmin' => 300, 'globalmax' => 400, $prefix . 'key' => $cellkey,
            $prefix . 'globalmin' => '27', $prefix . 'globalmax' => '34'], $custom);
        $this->assertFalse($this->budget_refused($errors), json_encode($errors));
    }
}
