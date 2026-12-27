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
 * The plugin's own PHPUnit configurations cover exactly what tests/coverage.php declares (#190 AK05, 0.8.0 build 2026120901).
 *
 * moodle-plugin-ci builds a plugin's PHPUnit configuration from tests/coverage.php only when the plugin brings none
 * (TestSuiteInstaller: "Only create the PHPUnit config file (phpunit.xml) if it does not exist"), and Moodle's
 * init.php builds only the top-level configuration. This plugin ships its phpunit.xml, so the coverage cell of the
 * release CI measures with the coverage section written in it. Until build 2026120900 that section was Moodle's
 * default (classes, tests/generator, lib.php ...): the Clover report would have held the test generator and left out
 * cli/, db/ and the pages at the top level, and coverage_check.py would have refused it. This test holds the shipped
 * section to the lists tests/coverage.php gives Moodle's generator.
 *
 * There are two of them since build 2026122500: PHPUnit 9 (Moodle 4.5) reads "coverage" in phpunit.xml, PHPUnit 10 and later
 * "source" in phpunit-11.xml. With the first one the coverage cell on Moodle 5.3 wrote no report and failed on "No filter is
 * configured", with every test passed (release CI run 51655034880).
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class coverage_scope_test extends \basic_testcase {
    /**
     * The two configurations: file and the element that says what is covered.
     *
     * @return array<string, array{string, string}>
     */
    public static function configurations(): array {
        return ['PHPUnit 9' => ['phpunit.xml', 'coverage'], 'PHPUnit 10 and later' => ['phpunit-11.xml', 'source']];
    }

    /**
     * The coverage section of the shipped configuration is the one tests/coverage.php makes.
     *
     * @param string $file The configuration.
     * @param string $section Its element for what is covered.
     * @return void
     * @dataProvider configurations
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('configurations')]
    public function test_the_shipped_configuration_covers_what_coverage_php_declares(string $file, string $section): void {
        $dir = \core_component::get_component_directory('local_catquizlab');
        $info = require($dir . '/tests/coverage.php');
        $this->assertInstanceOf(\phpunit_coverage_info::class, $info);
        $want = ['include' => $info->get_includelists(''), 'exclude' => $info->get_excludelists('')];

        $xml = simplexml_load_file($dir . '/' . $file);
        $this->assertNotFalse($xml, "$file is not readable XML");
        $this->assertTrue(isset($xml->{$section}), "$file has no section $section");
        $got = ['include' => [], 'exclude' => []];
        foreach (array_keys($got) as $part) {
            if (!isset($xml->{$section}->{$part})) {
                continue;
            }
            foreach ($xml->{$section}->{$part}->children() as $node) {
                $attributes = $node->getName() === 'directory' ? ['suffix' => (string) $node['suffix']] : [];
                $got[$part][] = \html_writer::tag($node->getName(), (string) $node, $attributes);
            }
        }
        foreach (array_keys($got) as $part) {
            sort($want[$part]);
            sort($got[$part]);
            $this->assertSame($want[$part], $got[$part], "$section $part of $file differs from tests/coverage.php");
        }
    }

    /**
     * Every productive PHP file the coverage check counts (coverage_check.py: version.php and every *.php at the top
     * level, every *.php below classes/, cli/ and db/) is in the shipped coverage section, and the test generator is not.
     *
     * @param string $file The configuration.
     * @param string $section Its element for what is covered.
     * @return void
     * @dataProvider configurations
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('configurations')]
    public function test_every_productive_file_is_in_the_denominator(string $file, string $section): void {
        $dir = \core_component::get_component_directory('local_catquizlab');
        $xml = simplexml_load_file($dir . '/' . $file);
        $folders = [];
        $files = [];
        foreach ($xml->{$section}->include->children() as $node) {
            if ($node->getName() === 'directory') {
                $folders[] = (string) $node;
            } else {
                $files[] = (string) $node;
            }
        }
        $excluded = [];
        if (isset($xml->{$section}->exclude)) {
            foreach ($xml->{$section}->exclude->children() as $node) {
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

    /**
     * Beside what each PHPUnit version refuses of the other's, the two are the same: tests, constants, settings.
     *
     * @return void
     */
    public function test_both_configurations_run_the_same_tests(): void {
        $dir = \core_component::get_component_directory('local_catquizlab');
        $parts = [];
        foreach (self::configurations() as [$file, $section]) {
            $xml = simplexml_load_file($dir . '/' . $file);
            $this->assertNotFalse($xml, $file);
            $attributes = array_map('strval', iterator_to_array($xml->attributes()));
            foreach (['convertErrorsToExceptions', 'convertNoticesToExceptions', 'convertWarningsToExceptions'] as $name) {
                // PHPUnit 10 always converts.
                $this->assertSame($section === 'coverage' ? 'true' : null, $attributes[$name] ?? null, "$file: $name");
                unset($attributes[$name]);
            }
            unset($attributes['backupStaticAttributes']);
            $this->assertFalse(isset($xml->{$section === 'coverage' ? 'source' : 'coverage'}), "$file has both sections");
            $parts[$file] = [$attributes, $xml->php->asXML(), $xml->testsuites->asXML()];
        }
        $this->assertSame($parts['phpunit.xml'], $parts['phpunit-11.xml']);
    }
}
