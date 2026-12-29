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

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Every box that scrolls sideways can be scrolled from the keyboard and has a name (#208, WCAG 2.1.1).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class scrolling_boxes_test extends \basic_testcase {
    /**
     * The delivered files of a kind.
     *
     * @param string $extension php or mustache.
     * @return string[] Path below the plugin to content.
     */
    private function files(string $extension): array {
        $root = dirname(__DIR__);
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $path = substr($f->getPathname(), strlen($root) + 1);
            if ($f->getExtension() === $extension && !preg_match('~^(tests|worker|tools|cli|lang)/|node_modules|^\.~', $path)) {
                $files[$path] = file_get_contents($f->getPathname());
            }
        }

        return $files;
    }

    /**
     * No page writes a table past the one place that makes its box reachable.
     */
    public function test_tables_come_from_one_place(): void {
        $past = [];
        foreach ($this->files('php') as $path => $code) {
            if ($path !== 'classes/output/accessible_table.php' && str_contains($code, 'html_writer::table(')) {
                $past[] = $path;
            }
        }
        $this->assertSame([], $past);
    }

    /**
     * A box of its own takes the focus and says what it holds.
     */
    public function test_every_box_is_reachable_and_named(): void {
        $found = 0;
        foreach ($this->files('mustache') as $path => $html) {
            preg_match_all('~<div[^>]*class="[^"]*table-responsive.*?>\n~', $html, $boxes);
            foreach ($boxes[0] as $box) {
                $found++;
                foreach (['tabindex="0"', 'role="region"', 'aria-label="'] as $part) {
                    $this->assertStringContainsString($part, $box, $path);
                }
            }
        }
        foreach ($this->files('mustache') as $path => $html) {
            preg_match_all('~<\w+[^>]*overflow(?:-[xy])?: ?auto[^>]*>~', $html, $boxes);
            foreach ($boxes[0] as $box) {
                $found++;
                $this->assertStringContainsString('tabindex="0"', $box, $path);
                $this->assertStringContainsString('aria-label="', $box, $path);
            }
        }
        $this->assertGreaterThanOrEqual(4, $found);
        foreach ($this->files('php') as $path => $code) {
            foreach (array_slice(explode("'table-responsive", $code), 1) as $after) {
                $this->assertStringContainsString("'tabindex' => '0'", substr($after, 0, 200), $path);
            }
            // Program output in a box of limited height, which scrolls as soon as there is enough of it.
            foreach (array_slice(preg_split('/overflow: ?auto/', $code) ?: [], 1) as $after) {
                $found++;
                $this->assertStringContainsString("'tabindex' => '0'", substr($after, 0, 300), $path);
            }
        }
    }
}
