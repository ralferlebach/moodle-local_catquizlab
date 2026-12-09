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

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * The plugin's own phpunit.xml covers exactly what tests/coverage.php declares (#190 AK05, 0.8.0 build 2026120901).
 *
 * moodle-plugin-ci builds a plugin's PHPUnit configuration from tests/coverage.php only when the plugin brings none
 * (TestSuiteInstaller: "Only create the PHPUnit config file (phpunit.xml) if it does not exist"), and Moodle's
 * init.php builds only the top-level configuration. This plugin ships its phpunit.xml, so the coverage cell of the
 * release CI measures with the coverage section written in it. Until build 2026120900 that section was Moodle's
 * default (classes, tests/generator, lib.php ...): the Clover report would have held the test generator and left out
 * cli/, db/ and the pages at the top level, and coverage_check.py would have refused it. This test holds the shipped
 * section to the lists tests/coverage.php gives Moodle's generator.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class coverage_scope_test extends \basic_testcase {
    /**
     * The coverage section of the shipped phpunit.xml is the one tests/coverage.php makes.
     *
     * @return void
     */
    public function test_the_shipped_configuration_covers_what_coverage_php_declares(): void {
        $dir = \core_component::get_component_directory('local_catquizlab');
        $info = require($dir . '/tests/coverage.php');
        $this->assertInstanceOf(\phpunit_coverage_info::class, $info);
        $want = ['include' => $info->get_includelists(''), 'exclude' => $info->get_excludelists('')];

        $xml = simplexml_load_file($dir . '/phpunit.xml');
        $this->assertNotFalse($xml, 'phpunit.xml is not readable XML');
        $this->assertTrue(isset($xml->coverage), 'phpunit.xml has no coverage section');
        $got = ['include' => [], 'exclude' => []];
        foreach (array_keys($got) as $part) {
            if (!isset($xml->coverage->{$part})) {
                continue;
            }
            foreach ($xml->coverage->{$part}->children() as $node) {
                $attributes = $node->getName() === 'directory' ? ['suffix' => (string) $node['suffix']] : [];
                $got[$part][] = \html_writer::tag($node->getName(), (string) $node, $attributes);
            }
        }
        foreach (array_keys($got) as $part) {
            sort($want[$part]);
            sort($got[$part]);
            $this->assertSame($want[$part], $got[$part], "coverage $part of phpunit.xml differs from tests/coverage.php");
        }
    }

    /**
     * Every productive PHP file the coverage check counts (coverage_check.py: version.php and every *.php at the top
     * level, every *.php below classes/, cli/ and db/) is in the shipped coverage section, and the test generator is not.
     *
     * @return void
     */
    public function test_every_productive_file_is_in_the_denominator(): void {
        $dir = \core_component::get_component_directory('local_catquizlab');
        $xml = simplexml_load_file($dir . '/phpunit.xml');
        $folders = [];
        $files = [];
        foreach ($xml->coverage->include->children() as $node) {
            if ($node->getName() === 'directory') {
                $folders[] = (string) $node;
            } else {
                $files[] = (string) $node;
            }
        }
        $excluded = [];
        if (isset($xml->coverage->exclude)) {
            foreach ($xml->coverage->exclude->children() as $node) {
                $excluded[] = (string) $node;
            }
        }
        foreach (glob($dir . '/*.php') as $path) {
            $this->assertContains(basename($path), $files, basename($path) . ' is not in the coverage section');
        }
        foreach (['classes', 'cli', 'db'] as $folder) {
            $this->assertContains($folder, $folders, "$folder/ is not in the coverage section");
        }
        $this->assertContains('tests/generator', $excluded, 'the test generator would count as productive code');
    }
}
