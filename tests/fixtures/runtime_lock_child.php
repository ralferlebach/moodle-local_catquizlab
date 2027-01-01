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
 * A second process holding the runtime preparation's lock (#196 DoD01, concurrent upgrades), started by
 * runtime_installer_test: it takes the lock, says so with a marker file and holds it for the given milliseconds.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
// phpcs:disable moodle.Files.RequireLogin.Missing

// Run by its test on the command line only: reached over the web, a request without an account would run it.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('PHPUNIT_UTIL', true);
// Composer's autoloader: beside the plugin's Moodle root up to 5.0, one level above it (the root of the checkout) since
// 5.1, where the web root is public/.
$cqlautoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
if (!is_readable($cqlautoload)) {
    $cqlautoload = dirname(__DIR__, 5) . '/vendor/autoload.php';
}
require_once($cqlautoload);
require(dirname(__DIR__, 4) . '/lib/phpunit/bootstrap.php');

[, $marker, $holdms] = $argv + [null, '', 2000];
$lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_runtime')->get_lock('upgrade', 5);
if (!$lock) {
    exit(3);
}
touch($marker);
usleep((int) $holdms * 1000);
$lock->release();
