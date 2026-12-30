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
 * One of several processes doing the same thing at once (#186 AK02/AK03, finding of 09.12.2026), started by
 * concurrent_setup_test on the PHPUnit database: waits for the go marker, then plays its role and prints what it got as
 * one JSON line. Roles: create_sweep, create_missing_runs, provision, start, keep, addactivity, holdcourse, addwhileheld (the last
 * three with a course module to copy instead of an experiment).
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

use local_catquizlab\local\experiment_container;
use local_catquizlab\local\experiment_runner;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\kept_state;
use local_catquizlab\local\test_provisioner;

[, $role, $go, $experimentid] = $argv + [null, '', '', 0];
$experimentid = (int) $experimentid;
$until = microtime(true) + 30;
while (!file_exists($go)) {
    if (microtime(true) > $until) {
        fwrite(STDERR, 'no go');
        exit(2);
    }
    usleep(5000);
}
\core\session\manager::set_user(get_admin());
$out = ['role' => $role];
try {
    switch ($role) {
        case 'create_sweep':
            $out += experiment_service::create_sweep($experimentid);
            break;
        case 'create_missing_runs':
            $out += experiment_service::create_missing_runs($experimentid);
            break;
        case 'provision':
            $out += experiment_container::provision($experimentid);
            break;
        case 'start':
            $out += experiment_runner::start($experimentid);
            break;
        case 'holdcourse':
            // As another setup does while it adds its activity.
            $courseid = (int) $DB->get_field('course_modules', 'course', ['id' => $experimentid]);
            $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_section')->get_lock('course' . $courseid, 5);
            sleep(4);
            $lock->release();
            break;
        case 'addwhileheld':
            sleep(1);
            test_provisioner::$busywait = 0;
            // Goes on as the next one.
        case 'addactivity':
            require_once($CFG->dirroot . '/course/lib.php');
            require_once($CFG->dirroot . '/course/modlib.php');
            [$course, $cm] = get_course_and_cm_from_cmid($experimentid);
            [, , , $info] = get_moduleinfo_data($cm->get_course_module_record(true), $course);
            unset($info->id, $info->instance, $info->coursemodule, $info->update);
            $info->section = $cm->sectionnum;
            $out['cmid'] = (int) test_provisioner::add_activity($info, $course)->coursemodule;
            break;
        case 'keep':
            // Many keys nobody has written yet, in the same order in every process: they meet at some of them.
            for ($i = 0; $i < 150; $i++) {
                kept_state::put('keptput' . $i, getmypid());
                $out['once'][] = kept_state::once('keptonce' . $i, getmypid());
            }
            break;
        default:
            fwrite(STDERR, 'unknown role ' . $role);
            exit(2);
    }
} catch (\moodle_exception $e) {
    $out['exception'] = $e->errorcode;
    $out['class'] = get_class($e);
    $out['debuginfo'] = substr((string) $e->debuginfo, 0, 600);
    $out['at'] = $e->getFile() . ':' . $e->getLine();
    $out['trace'] = array_slice(array_map(static fn($f) => basename($f['file'] ?? '') . ':' . ($f['line'] ?? 0)
        . ' ' . ($f['function'] ?? ''), $e->getTrace()), 0, 12);
}
echo json_encode($out), "\n";
