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
 * English written from the right, as a language of its own (en_rtl), for the interface tests (#208).
 *
 * A real one — Arabic, Hebrew — is downloaded from moodle.org; what decides the direction is one string of the language's
 * configuration. With it Moodle mirrors the page and serves the mirrored style sheet, and the texts stay readable for
 * whoever looks at a failed test.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../../config.php');

$target = $CFG->dataroot . '/lang/en_rtl';
check_dir_exists($target);
file_put_contents($target . '/langconfig.php', "<?php\n\$string['parentlanguage'] = 'en';\n\$string['thisdirection'] = 'rtl';\n"
    . "\$string['thislanguage'] = 'English (right to left)';\n");
get_string_manager()->reset_caches();
