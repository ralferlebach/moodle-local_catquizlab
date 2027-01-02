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

use local_catquizlab\local\course_gate;
use local_catquizlab\local\course_structure;
use local_catquizlab\local\experiment_container;
use local_catquizlab\local\experiment_runner;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\kept_state;
use local_catquizlab\local\mass_chain;
use local_catquizlab\local\remeasure;
use local_catquizlab\local\sitting_lock;
use local_catquizlab\local\work_budget;
use local_catquizlab\local\test_provisioner;

[, $role, $go, $experimentid] = $argv + [null, '', '', 0];
$experimentid = (int) $experimentid;
// Moodle is loaded: who waits for that waits for this marker.
touch($go . '.up.' . getmypid());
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
        case 'gatechange':
            // A change of a course as a setup makes it: a section and a page in one transaction, held before its commit until
            // the marker says how it ends. The course's id is given instead of an experiment's.
            require_once($CFG->dirroot . '/course/lib.php');
            course_gate::$wait = 20;
            while (!file_exists($go . '.change')) {
                usleep(5000);
                clearstatcache();
            }
            course_gate::$step = static function (string $name, \stdClass $gate) use ($go): void {
                $line = json_encode([$name, microtime(true), (int) $gate->generation]) . "\n";
                file_put_contents($go . '.steps', $line, FILE_APPEND);
                if ($name === getenv('CQL_HOLDAT')) {
                    // Held between two steps, until the marker says to go on.
                    touch($go . '.at');
                    for ($i = 0; !file_exists($go . '.on') && $i < 3000; $i++) {
                        usleep(10000);
                        clearstatcache();
                    }
                }
            };
            $transaction = null;
            $out['section'] = course_gate::change($experimentid, 'addsection', static function () use ($experimentid, $go): int {
                global $CFG, $DB;
                $transaction = $DB->start_delegated_transaction();
                $section = course_create_section($experimentid);
                if (getenv('CQL_MODULE')) {
                    // And an activity like the one given, as a setup adds one to the section.
                    require_once($CFG->dirroot . '/course/modlib.php');
                    [$course, $cm] = get_course_and_cm_from_cmid((int) getenv('CQL_MODULE'));
                    [, , , $info] = get_moduleinfo_data($cm->get_course_module_record(true), $course);
                    unset($info->id, $info->instance, $info->coursemodule, $info->update);
                    $info->section = $section->section;
                    $info->frontend = true;
                    add_moduleinfo($info, $course);
                }
                // As Moodle's grade recalculation does: the structure is read while the change is uncommitted.
                get_fast_modinfo($experimentid);
                touch($go . '.inside');
                for ($i = 0; !file_exists($go . '.end') && $i < 3000; $i++) {
                    usleep(10000);
                    clearstatcache();
                }
                if (trim((string) file_get_contents($go . '.end')) === 'rollback') {
                    throw new \moodle_exception('error');
                }
                $transaction->allow_commit();

                return (int) $section->id;
            });
            break;
        case 'looktogether':
            // Wants the structure of a course at the same moment as others, round after round (#217): first as a page of Moodle
            // does, then as the plugin does. What is noted: whether Moodle refused, after which time, and what was seen.
            for ($round = 0; $round < (int) getenv('CQL_ROUNDS'); $round++) {
                touch($go . '.ready' . $round . '.' . getmypid());
                for ($i = 0; !file_exists($go . '.round' . $round) && $i < 20000; $i++) {
                    usleep(1000);
                    clearstatcache();
                }
                \course_modinfo::clear_instance_cache($experimentid);
                time_sleep_until(max(microtime(true) + 0.0001, (float) file_get_contents($go . '.round' . $round)));
                $from = microtime(true);
                $refused = 0;
                try {
                    get_fast_modinfo($experimentid);
                } catch (\moodle_exception $e) {
                    if (!course_structure::is_only_locked($e)) {
                        throw $e;
                    }
                    $refused = 1;
                }
                $waited = (int) round((microtime(true) - $from) * 1000);
                \course_modinfo::clear_instance_cache($experimentid);
                $sections = count(course_structure::of($experimentid)->get_section_info_all());
                $out['rounds'][$round] = [$refused, $refused ? $waited : 0, $sections];
            }
            break;
        case 'gateplay':
            // A worker playing a sitting: it asks before every page, and opens the course's structure as a page does.
            $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $experimentid], '*', MUST_EXIST);
            $run = $DB->get_record('local_catquizlab_run', ['id' => $sitting->runid], 'courseid, testcmid', MUST_EXIST);
            $courseid = (int) $run->courseid;
            $out += ['pages' => [], 'held' => 0, 'errors' => 0, 'refused' => [], 'inarow' => 0];
            $inarow = 0;
            for ($i = 0; !file_exists($go . '.stop') && $i < 3000; $i++) {
                clearstatcache();
                if (course_gate::holds((int) $sitting->runid, (int) $sitting->id, (int) $sitting->executionid)) {
                    $out['held']++;
                    usleep(20000);
                    continue;
                }
                $from = microtime(true);
                \course_modinfo::clear_instance_cache($courseid);
                try {
                    $modinfo = get_fast_modinfo($courseid);
                } catch (\moodle_exception $e) {
                    if (!course_structure::is_only_locked($e)) {
                        throw $e;
                    }
                    // Moodle's error page (#217): the worker asks again whether it may, and opens the page anew.
                    $out['refused'][] = [$from, microtime(true)];
                    $out['inarow'] = max($out['inarow'], ++$inarow);
                    touch($go . '.refused' . $experimentid);
                    usleep(20000);
                    continue;
                }
                $inarow = 0;
                if ((int) $run->testcmid > 0) {
                    // The page of the sitting's own activity: "Invalid course module ID" ends the process, and the test.
                    get_course_and_cm_from_cmid((int) $run->testcmid);
                }
                usleep(30000);
                $stored = $DB->count_records('course_sections', ['course' => $courseid]);
                $out['errors'] += (int) (count($modinfo->get_section_info_all()) > $stored);
                $stored = $DB->count_records('course_modules', ['course' => $courseid]);
                $out['errors'] += (int) (count($modinfo->get_cms()) > $stored);
                $out['pages'][] = [$from, microtime(true)];
                touch($go . '.playing' . $experimentid);
                usleep(20000);
            }
            break;
        case 'share':
            // Heavy work with a share of the site's capacity (#218), as a task does it: asked for until there is one, held for
            // a while, given back. Who holds one when is written down.
            work_budget::$figures = ['processes' => (int) getenv('CQL_PROCESSES'), 'connections' => null, 'throttled' => false];
            $kind = getenv('CQL_KIND') ?: work_budget::BULK;
            $asked = microtime(true);
            while (!work_budget::take($kind, 'probe:' . $experimentid)['ok']) {
                $out['waits'] = ($out['waits'] ?? 0) + 1;
                usleep(20000);
            }
            $from = microtime(true);
            touch($go . '.held' . $experimentid);
            for ($i = 0; getenv('CQL_HOLD') && !file_exists($go . '.end') && $i < 3000; $i++) {
                usleep(10000);
                clearstatcache();
            }
            $DB->execute($DB->get_dbfamily() === 'postgres' ? 'SELECT pg_sleep(0.15)' : 'DO SLEEP(0.15)');
            $out['held'] = [$asked, $from, microtime(true)];
            work_budget::give($kind, 'probe:' . $experimentid);
            break;
        case 'setup':
            // Sets a run up as its tasks do, packet after packet, until it is killed (#219).
            \local_catquizlab\local\run_orchestrator::$people = (int) getenv('CQL_LIMIT');
            do {
                $out = \local_catquizlab\local\run_orchestrator::setup($experimentid) + $out;
            } while (!empty($out['more']));
            break;
        case 'packet':
            // The packet of a chain its task was queued for, and nothing after a step where the process is killed (#219).
            $die = (string) getenv('CQL_DIE');
            mass_chain::$limit = (int) (getenv('CQL_LIMIT') ?: 3);
            mass_chain::$step = static function (string $name) use ($die, $go): void {
                if ($name === $die) {
                    touch($go . '.dead');
                    posix_kill(getmypid(), 9);
                }
            };
            $out['result'] = mass_chain::work($experimentid, (int) getenv('CQL_PACKET'));
            break;
        case 'remeasure':
            // Confirms a new measurement as the page does, with what was shown before the start (#215).
            $out += remeasure::accept(
                remeasure::choice($experimentid),
                (string) getenv('CQL_SHOWN'),
                (string) (getenv('CQL_BATCH') ?: random_string(20)),
                'at the same time',
                2
            );
            break;
        case 'report':
            // A worker's report that its execution failed: it would be tried again (#206).
            $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $experimentid], '*', MUST_EXIST);
            $out += \local_catquizlab\external\job_complete::execute(
                $experimentid,
                'failed',
                1000,
                0,
                'net::ERR_TIMED_OUT',
                '',
                (string) $sitting->leaseowner,
                '',
                (int) $sitting->executionid,
                \local_catquizlab\local\worker_registry::generation_of((string) $sitting->leaseowner)
            );
            break;
        case 'finish':
            // A worker's report that it has finished the sitting, as the engine has it (#221).
            $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $experimentid], '*', MUST_EXIST);
            $worker = (string) (getenv('CQL_WORKER') ?: $sitting->leaseowner);
            $out += \local_catquizlab\external\job_complete::execute(
                $experimentid,
                'finished',
                1000,
                (int) getenv('CQL_ENGINE'),
                '',
                '',
                $worker,
                '',
                (int) $sitting->executionid,
                \local_catquizlab\local\worker_registry::generation_of($worker)
            );
            break;
        case 'renew':
            // A heartbeat that was sent before the lease ran out, and is dealt with only now (#221).
            $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $experimentid], '*', MUST_EXIST);
            $out['renewed'] = \local_catquizlab\local\attempt_scheduler::renew_lease(
                (string) $sitting->leaseowner,
                $experimentid,
                (int) $sitting->executionid,
                (int) $sitting->leaseexpires - 1
            );
            break;
        case 'renewnow':
            // A heartbeat, by the clock.
            $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $experimentid], '*', MUST_EXIST);
            $out['renewed'] = \local_catquizlab\local\attempt_scheduler::renew_lease(
                (string) $sitting->leaseowner,
                $experimentid,
                (int) $sitting->executionid
            );
            break;
        case 'pauserun':
        case 'resumerun':
            // A person holds a run back, or lets it go on.
            $out['changed'] = \local_catquizlab\local\run_lifecycle::set_paused($experimentid, $role === 'pauserun', 'test');
            break;
        case 'stopall':
        case 'continueall':
            // A person stops everything, or has it go on; the administrator's id is given.
            $out += $role === 'stopall' ? \local_catquizlab\local\global_control::pause($experimentid, 'test')
                : \local_catquizlab\local\global_control::resume($experimentid, 'test');
            break;
        case 'incomplete':
            // Confirms that the incomplete sittings of a run are put back, as the page does with what it was shown (#221).
            $batch = (string) (getenv('CQL_BATCH') ?: random_string(20));
            \local_catquizlab\local\incomplete_recovery::$step = static function (string $name) use ($go): void {
                if ($name === getenv('CQL_DIE')) {
                    touch($go . '.dead');
                    posix_kill(getmypid(), 9);
                }
            };
            $out += \local_catquizlab\local\repair_plan::confirm_incomplete($experimentid, (string) getenv('CQL_SHOWN'), $batch);
            break;
        case 'forget':
            // A data request about an account (#206).
            $context = \context_system::instance();
            \local_catquizlab\privacy\provider::delete_data_for_user(new \core_privacy\local\request\approved_contextlist(
                \core_user::get_user($experimentid, '*', MUST_EXIST),
                'local_catquizlab',
                [$context->id]
            ));
            $out['forgotten'] = true;
            break;
        case 'stopsitting':
            // A person stops this one sitting.
            $out += \local_catquizlab\local\sitting_control::stop($experimentid, 2, 'at the same time');
            break;
        case 'holdsitting':
            // Another report of the sitting is being taken in: its lock is held until the marker says so.
            $out['had'] = sitting_lock::run($experimentid, 5, static function () use ($go): void {
                touch($go . '.holding');
                for ($i = 0; !file_exists($go . '.end') && $i < 3000; $i++) {
                    usleep(10000);
                    clearstatcache();
                }
            })[0];
            break;
        case 'closegate':
            // Setups that close the gate of a course at the same moment, again and again: one of them has it, and opens it.
            $gate = new class extends course_gate {
                /**
                 * Close it as change() does, and open it again.
                 *
                 * @param int $courseid The course.
                 * @return int 1 where it was this process that closed it.
                 */
                public static function turn(int $courseid): int {
                    $gate = self::of($courseid);
                    $closed = $gate->state === self::OPEN ? self::closed_by_us($gate, 'addsection', 0) : null;

                    return $closed !== null && self::open($closed, self::CLOSING, []) ? 1 : 0;
                }
            };
            $out['closed'] = 0;
            $begun = (float) file_get_contents($go);
            for ($i = 1; $i <= 80; $i++) {
                time_sleep_until(max($begun + $i * 0.05, microtime(true) + 0.001));
                $out['closed'] += $gate::turn($experimentid);
            }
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
