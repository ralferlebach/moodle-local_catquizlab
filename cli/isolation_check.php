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
 * What a measurement's one-shot call needs to know about the site before it starts (2026120900, #181/#185 C and D on an
 * isolated development site): read only, no password printed.
 *
 *     php local/catquizlab/cli/isolation_check.php     config.php only (no database): the site's and PHPUnit's
 *                                                      database, prefix, dataroot and URL; the test-site flag
 *
 * What the site's database says (plugin and engine versions, the worker's Node path, experiments in progress) is
 * cli/isolation_site.php.
 *
 * One JSON object on stdout. The one-shot scripts (cli/oneshot_c_suite.sh, cli/oneshot_d_eta.sh) compare it with the
 * research instance's identity and refuse to start on any overlap.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
define('ABORT_AFTER_CONFIG', true);

require(__DIR__ . '/../../../config.php');

$dboptions = (array) ($CFG->dboptions ?? []);
$phpunitoptions = isset($CFG->phpunit_dboptions) ? (array) $CFG->phpunit_dboptions : $dboptions;
$out = [
    'site' => [
        'dbtype' => (string) $CFG->dbtype,
        'dbhost' => (string) $CFG->dbhost,
        'dbport' => (string) ($dboptions['dbport'] ?? ''),
        'dbname' => (string) $CFG->dbname,
        'prefix' => (string) $CFG->prefix,
        'dataroot' => (string) $CFG->dataroot,
        'wwwroot' => (string) $CFG->wwwroot,
    ],
    'phpunit' => [
        'dbtype' => (string) ($CFG->phpunit_dbtype ?? $CFG->dbtype),
        'dbhost' => (string) ($CFG->phpunit_dbhost ?? $CFG->dbhost),
        'dbport' => (string) ($phpunitoptions['dbport'] ?? ''),
        'dbname' => (string) ($CFG->phpunit_dbname ?? $CFG->dbname),
        'prefix' => (string) ($CFG->phpunit_prefix ?? ''),
        'dataroot' => (string) ($CFG->phpunit_dataroot ?? ''),
    ],
    'testfaults' => !empty($CFG->local_catquizlab_testfaults),
];

echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
