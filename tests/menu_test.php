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

use local_catquizlab\output\menu;

#[\PHPUnit\Framework\Attributes\CoversClass(menu::class)]
/**
 * Select boxes put out every label as text (#223).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\output\menu
 */
final class menu_test extends \basic_testcase {
    /**
     * Labels, group labels, values and the entry for nothing: none of them is markup, and each is there as typed.
     */
    public function test_labels_are_text(): void {
        $name = 'A & B <b>"bold"</b>';
        $box = new \DOMDocument();
        $box->loadHTML('<?xml encoding="utf-8"?>' . menu::select(
            [7 => $name, '<i>' => 'θ ≥ 1', 8 => [$name => [9 => $name]]],
            'box',
            7,
            ['' => $name],
            ['id' => 'x', 'aria-label' => $name]
        ));
        $seen = [];
        foreach ($box->getElementsByTagName('option') as $option) {
            $seen[$option->getAttribute('value')] = $option->textContent;
        }
        $this->assertSame(['' => $name, 7 => $name, '<i>' => 'θ ≥ 1', 9 => $name], $seen);
        $this->assertSame($name, $box->getElementsByTagName('optgroup')->item(0)->getAttribute('label'));
        $this->assertSame($name, $box->getElementsByTagName('select')->item(0)->getAttribute('aria-label'));
        $this->assertSame(0, $box->getElementsByTagName('b')->length);
        $this->assertSame('7', (new \DOMXPath($box))->query('//option[@selected]')->item(0)->getAttribute('value'));
    }

    /**
     * A box for several takes several.
     */
    public function test_several_chosen(): void {
        $box = menu::select([1 => 'one', 2 => 'two', 3 => 'three'], 'box[]', [1, 3], false, ['multiple' => 'multiple']);
        $this->assertSame(2, substr_count($box, 'selected="selected"'));
    }

    /**
     * Without an entry for nothing chosen, and with Moodle's own one.
     */
    public function test_nothing_chosen(): void {
        $this->assertSame(1, substr_count(menu::select([1 => 'one'], 'box'), '<option'));
        $this->assertStringContainsString(
            get_string('choosedots'),
            menu::select([1 => 'one'], 'box', '', ['' => 'choosedots'])
        );
    }
}
