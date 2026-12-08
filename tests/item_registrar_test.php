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
 * Tests for the item registrar.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab;

use local_catquizlab\local\cat_item_provisioner;
use local_catquizlab\local\item_registrar;
use local_catquizlab\local\environment;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\item_registrar::class)]
/**
 * Item registrar tests.
 *
 * @covers \local_catquizlab\local\item_registrar
 */
final class item_registrar_test extends \advanced_testcase {
    /**
     * The components as installed again after a test that simulated their absence.
     *
     * @return void
     */
    protected function tearDown(): void {
        \local_catquizlab\local\environment::reset();
        parent::tearDown();
    }

    /**
     * The item-parameter record carries the model and Rasch defaults.
     *
     * @return void
     */
    public function test_build_itemparam(): void {
        $param = item_registrar::build_itemparam(3397, 10, ['difficulty' => 0.75]);
        $this->assertSame(3397, $param['componentid']);
        $this->assertSame('question', $param['componentname']);
        $this->assertSame(10, $param['contextid']);
        $this->assertSame('raschbirnbaum', $param['model']);
        $this->assertEqualsWithDelta(0.75, $param['difficulty'], 1e-9);
        $this->assertEqualsWithDelta(1.0, $param['discrimination'], 1e-9);
        $this->assertEqualsWithDelta(0.0, $param['guessing'], 1e-9);
        // Known ground truth, not an estimate: the engine would otherwise treat
        // the item as a pilot question and learn nothing from it.
        $this->assertSame(item_registrar::STATUS_KNOWN, $param['status']);
    }

    /**
     * Registration is a no-op without the engine.
     *
     * @return void
     */
    public function test_known_parameters_are_not_pilots(): void {
        $this->resetAfterTest();

        // The engine treats an item as a pilot question while its parameter
        // status is below UPDATED_MANUALLY and it has fewer responses than the
        // pilot threshold — and a pilot contributes nothing to the ability
        // estimate. With CALCULATED every lab item counted as a pilot: the
        // engine administered one, learned nothing, and ended the attempt.
        //
        // A lab item is genuinely a manually set parameter: its difficulty is
        // the ground truth the simulation was built from, not an estimate.
        $this->assertSame(4, item_registrar::STATUS_KNOWN);
        $this->assertGreaterThan(item_registrar::STATUS_CALCULATED, item_registrar::STATUS_KNOWN);

        $param = item_registrar::build_itemparam(1, 2, ['difficulty' => 0.5]);
        $this->assertSame(item_registrar::STATUS_KNOWN, $param['status']);
    }

    /**
     * Registration without the engine is refused explicitly.
     *
     * @return void
     */
    public function test_register_requires_engine(): void {
        $this->resetAfterTest();

        // Where the engine is installed, as in CI, the guard runs against a simulated absence instead of being skipped (#140).
        \local_catquizlab\local\environment::simulate_absent(['local_catquiz', 'mod_adaptivequiz']);

        $outcome = item_registrar::register_item(3397, 101, 10, ['difficulty' => 0.5]);

        // A structured refusal, not null: a caller must be able to tell why a
        // registration did not happen, and a bare null said only "something".
        $this->assertFalse($outcome['ok']);
        $this->assertSame(cat_item_provisioner::REASON_NO_ENGINE, $outcome['reason']);
        $this->assertNull($outcome['itemid']);
    }

    /**
     * Polytomous step parameters are stored in the params json.
     *
     * @return void
     */
    public function test_build_itemparam_steps(): void {
        $plain = item_registrar::build_itemparam(1, 10, ['difficulty' => 0.5]);
        $this->assertSame('', $plain['json']);

        $poly = item_registrar::build_itemparam(1, 10, ['difficulty' => 0.5, 'steps' => [-0.5, 0.5, 1.5]]);
        $decoded = json_decode($poly['json'], true);
        $this->assertSame([-0.5, 0.5, 1.5], $decoded['steps']);
    }
}
