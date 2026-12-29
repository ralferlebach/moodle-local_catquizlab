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
 * Tests for the worker limit's change callback in the admin settings (found by Psalm, #190 AK01).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab;

use local_catquizlab\local\run_log;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_capacity::class)]
/**
 * The change callback of the worker limit and its cap.
 *
 * @covers \local_catquizlab\local\worker_capacity
 */
final class capacity_settings_callback_test extends \advanced_testcase {
    /**
     * Both capacity settings name a callback Moodle can call without this plugin's lib.php: with warm caches Moodle
     * saves the settings on a request that has not loaded it (shown by a fresh-process probe, see the #190 evidence),
     * and a function there was then not called. PHPUnit itself loads lib.php, so this checks the callback's kind.
     *
     * @return void
     */
    public function test_the_capacity_settings_callback_needs_no_lib_php(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $root = admin_get_root(true, true);
        foreach (['worker_concurrency', 'worker_safety_cap'] as $name) {
            $setting = null;
            foreach ($root->search($name) as $found) {
                foreach ($found->settings as $candidate) {
                    if ($candidate->plugin === 'local_catquizlab' && $candidate->name === $name) {
                        $setting = $candidate;
                    }
                }
            }
            $this->assertNotNull($setting, $name);
            $callback = $setting->updatedcallback;
            $this->assertIsArray($callback, "$name: a class method, loaded by the class loader");
            $this->assertTrue(class_exists($callback[0]) && method_exists($callback[0], $callback[1]), $name);
        }
    }

    /**
     * The settings are built where they are shown, searched or saved — not for the menu of every administration page.
     *
     * @return void
     */
    public function test_the_settings_are_built_only_where_they_are_shown(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $section = \local_catquizlab\local\registry::SETTINGS_SECTION;
        $menu = admin_get_root(true, false)->locate($section);
        $this->assertInstanceOf(\admin_settingpage::class, $menu, 'still in the menu');
        $this->assertCount(0, (array) $menu->settings);
        $page = admin_get_root(true, true)->locate($section);
        $this->assertGreaterThan(30, count((array) $page->settings));
    }

    /**
     * Saving a lower worker limit in the admin settings notes the change at once and logs it (#124).
     *
     * @return void
     */
    public function test_saving_the_limit_notes_the_change(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('worker_concurrency', 4, 'local_catquizlab');
        set_config('capacity_seen', '4|' . \local_catquizlab\local\worker_capacity::safety_cap(), 'local_catquizlab');

        $count = admin_write_settings((object) ['s_local_catquizlab_worker_concurrency' => '2']);

        $this->assertSame(1, $count);
        $this->assertSame('2', (string) get_config('local_catquizlab', 'worker_concurrency'));
        $this->assertStringStartsWith('2|', (string) get_config('local_catquizlab', 'capacity_seen'));
        $this->assertTrue($DB->record_exists('local_catquizlab_runlog', ['event' => run_log::CAPACITY_CHANGED]));
    }
}
