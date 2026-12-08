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

/**
 * Coverage scope for this plugin.
 *
 * Every productive PHP file of the plugin is in the denominator, the untested ones too (#190 AK05): version.php and
 * every other *.php at the plugin's top level, and every *.php below classes/, cli/ and db/. The same scope as
 * .github/scripts/coverage_check.py, which fails a report that misses one of these files or holds any other
 * (Moodle core, tests/, tests/generator/, lang/, tools/, worker/).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Deliberately the global class name: on Moodle 4.5 that IS the class, and on 5.x it is a
// maintained alias for \core\test\phpunit\coverage_info. The namespaced name does not exist on
// 4.5, so using it breaks PHPUnit initialisation on a supported version.

/**
 * Coverage scope definition for this plugin.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
return new class extends \phpunit_coverage_info {
    /** @var array Directories whose files are included in coverage. */
    protected $includelistfolders = [
        'classes',
        'cli',
        'db',
    ];

    /** @var array Individual files included in coverage: every top-level *.php, set in the constructor. */
    protected $includelistfiles = [];

    /** @var array Directories excluded: Moodle includes tests/generator by default, it is test code. */
    protected $excludelistfolders = [
        'tests/generator',
    ];

    /**
     * Lists the top-level files from the plugin directory, so that a new page is in the denominator without an edit here.
     */
    public function __construct() {
        $files = glob(dirname(__DIR__) . '/*.php');
        $this->includelistfiles = array_map('basename', $files === false ? [] : $files);
        sort($this->includelistfiles);
    }
};
