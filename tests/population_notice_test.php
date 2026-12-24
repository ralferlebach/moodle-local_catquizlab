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

use local_catquizlab\local\population_notice;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\population_notice::class)]
/**
 * The warning about the engine's prior population minimum (#193): from the guard's own policy, for 50, another positive
 * value, the default when unset or invalid, a legacy engine and an unreadable one; nothing at 0; the link only for whoever
 * may change the setting; the configuration never changed by reading it.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\population_notice
 */
final class population_notice_test extends \advanced_testcase {
    /**
     * The engine's own policy: its setting decides, and reading it changes nothing.
     *
     * @return void
     */
    public function test_the_engines_setting_decides_and_is_not_changed(): void {
        $this->resetAfterTest();
        if (!class_exists('\\local_catquiz\\local\\population_policy')) {
            $this->markTestSkipped('Needs local_catquiz with population_policy (#181).');
        }
        $this->setAdminUser();
        $cases = ['50' => 50, '120' => 120, '0' => null];
        foreach ($cases as $value => $expected) {
            set_config('population_minimum', $value, 'local_catquiz');
            $notice = population_notice::notice();
            if ($expected === null) {
                $this->assertNull($notice, 'at 0 nothing is said');
                $this->assertSame('', population_notice::render());
            } else {
                $this->assertSame('enabled', $notice['state']);
                $this->assertSame($expected, $notice['threshold']);
                $this->assertStringContainsString((string) $expected, $notice['text']);
                $this->assertStringContainsString('section=local_catquiz_settings', $notice['url']);
                $this->assertStringContainsString('section=local_catquiz_settings', population_notice::render());
            }
            $this->assertSame((string) $value, (string) get_config('local_catquiz', 'population_minimum'), 'read only');
        }
        // Unset or invalid: the engine's default, said as such.
        unset_config('population_minimum', 'local_catquiz');
        $this->assertSame(50, population_notice::notice()['threshold']);
        set_config('population_minimum', 'many', 'local_catquiz');
        $this->assertSame(50, population_notice::notice()['threshold']);
        $this->assertSame('many', get_config('local_catquiz', 'population_minimum'));
        // From 50 to 0: gone at the next reading.
        set_config('population_minimum', '50', 'local_catquiz');
        $this->assertNotNull(population_notice::notice());
        set_config('population_minimum', '0', 'local_catquiz');
        $this->assertNull(population_notice::notice());
    }

    /**
     * A legacy engine and an unreadable policy are explained, not taken as switched off.
     *
     * @return void
     */
    public function test_legacy_and_unknown_are_explained(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $legacy = population_notice::notice(['state' => 'enabled', 'threshold' => 50, 'source' => 'legacy']);
        $this->assertSame(get_string('population:noticelegacy', 'local_catquizlab', 50), $legacy['text']);
        $unknown = population_notice::notice(['state' => 'unknown', 'threshold' => null, 'source' => 'unknown']);
        $this->assertSame('unknown', $unknown['state']);
        $this->assertSame(get_string('population:noticeunknown', 'local_catquizlab'), $unknown['text']);
        $this->assertNull(population_notice::notice(['state' => 'disabled', 'threshold' => 0, 'source' => 'engine:config']));
    }

    /**
     * The link for whoever may change the setting; for anybody else, who to ask.
     *
     * @return void
     */
    public function test_the_link_follows_the_permission(): void {
        $this->resetAfterTest();
        $policy = ['state' => 'enabled', 'threshold' => 50, 'source' => 'engine:config'];
        $this->setAdminUser();
        $this->assertTrue(population_notice::notice($policy)['canconfigure']);
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertFalse(population_notice::notice($policy)['canconfigure']);
        if (class_exists('\\local_catquiz\\local\\population_policy')) {
            set_config('population_minimum', '50', 'local_catquiz');
            $html = population_notice::render();
            $this->assertStringNotContainsString('settings.php', $html);
            $this->assertStringContainsString(get_string('population:noticeaskadmin', 'local_catquizlab'), $html);
        }
    }
}
