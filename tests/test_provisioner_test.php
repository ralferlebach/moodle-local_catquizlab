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
 * Tests for the test provisioner.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab;

use local_catquizlab\local\environment;
use local_catquizlab\local\strategy_catalog;
use local_catquizlab\local\test_provisioner;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\test_provisioner::class)]
/**
 * Test provisioner tests.
 *
 * @covers \local_catquizlab\local\test_provisioner
 */
final class test_provisioner_test extends \advanced_testcase {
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
     * The built settings carry the catquiz fields the engine needs, in the right shape.
     *
     * @return void
     */
    public function test_build_quizsettings(): void {
        $settings = test_provisioner::build_quizsettings('Demo', 1, [2, 3, 88], [
            'minquestions' => 8,
            'maxquestions' => 20,
            'se_min'       => 0.30,
            'teststrategy' => 4,
        ]);

        $this->assertSame('catquiz', $settings['catmodel']);
        $this->assertSame('1', $settings['catquiz_catscales']);
        $this->assertSame('4', $settings['catquiz_selectteststrategy']);
        $this->assertSame(8, $settings['maxquestionsgroup']['catquiz_minquestions']);
        $this->assertSame(20, $settings['maxquestionsgroup']['catquiz_maxquestions']);
        $this->assertEqualsWithDelta(0.30, $settings['catquiz_standarderrorgroup']['catquiz_standarderror_min'], 1e-9);

        // The root scale and each subscale are activated.
        $this->assertSame('1', $settings['catquiz_subscalecheckbox_1']);
        $this->assertSame('1', $settings['catquiz_subscalecheckbox_2']);
        $this->assertSame('1', $settings['catquiz_subscalecheckbox_88']);
        $this->assertArrayNotHasKey('catquiz_subscalecheckbox_99', $settings);
    }

    /**
     * Defaults fill in when options are omitted.
     *
     * @return void
     */
    public function test_build_quizsettings_defaults(): void {
        $settings = test_provisioner::build_quizsettings('Demo', 5, []);
        $this->assertSame(10, $settings['maxquestionsgroup']['catquiz_minquestions']);
        $this->assertSame(15, $settings['maxquestionsgroup']['catquiz_maxquestions']);
        // No silent default 4 any more: an unspecified strategy resolves
        // through the catalogue rather than landing on weakest-subscale by
        // accident (issue #1).
        $this->assertSame(
            (string) strategy_catalog::engine_id('fastest'),
            $settings['catquiz_selectteststrategy']
        );
    }

    /**
     * Creation is a no-op without the engine and host activity.
     *
     * @return void
     */
    public function test_create_requires_engine(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        // Where the engine is installed, as in CI, the guard runs against a simulated absence instead of being skipped (#140).
        \local_catquizlab\local\environment::simulate_absent(['local_catquiz', 'mod_adaptivequiz']);

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();

        $this->assertNull(test_provisioner::create($run->id, 1, [2, 3]));
        $this->assertNull($DB->get_field('local_catquizlab_run', 'testcmid', ['id' => $run->id]));
    }

    /**
     * The PF(t) time-penalty defaults on and can be switched off.
     *
     * @return void
     */
    public function test_timepenalty_toggle(): void {
        $on = test_provisioner::build_quizsettings('T', 1, [2, 3]);
        $this->assertSame('1', $on['catquiz_lasttimeplayedpenalty']);

        $off = test_provisioner::build_quizsettings('T', 1, [2, 3], ['timepenalty' => false]);
        $this->assertSame('0', $off['catquiz_lasttimeplayedpenalty']);
    }
}
