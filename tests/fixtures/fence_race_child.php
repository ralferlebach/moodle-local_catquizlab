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
 * One side of the fence race (#194 DoD01/02): a separate process on the PHPUnit database, started by
 * fence_race_test. It plays one role and prints what it saw as one JSON line.
 *
 * Roles: stop-holding (a stop that holds the fence row's exclusive lock inside its first commit), enqueue (a start order
 * sent while that lock is held), admit-holding (an admission that holds the shared lock), stop-after (a stop sent while
 * that one is held), admit-parallel (an admission beside another).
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

use local_catquizlab\local\execution_queue;
use local_catquizlab\local\global_control;

[, $role, $dir, $experimentid, $holdms] = $argv + [null, '', '', 0, 1500];
$experimentid = (int) $experimentid;
$holdms = (int) $holdms;
$now = static fn(): float => microtime(true);
$await = static function (string $marker): void {
    $until = microtime(true) + 20;
    while (!file_exists($marker)) {
        if (microtime(true) > $until) {
            fwrite(STDERR, 'no ' . $marker);
            exit(2);
        }
        usleep(10000);
    }
};
// A wait that would never end fails the test instead of hanging it.
if ($DB->get_dbfamily() === 'postgres') {
    $DB->execute("SET lock_timeout = '20s'");
} else if ($DB->get_dbfamily() === 'mysql') {
    $DB->execute('SET SESSION innodb_lock_wait_timeout = 20');
}
$admin = (int) get_admin()->id;
$out = ['role' => $role, 'db' => $DB->get_dbfamily()];

switch ($role) {
    case 'stop-holding':
        global_control::$beforefirstcommit = static function () use ($dir, $holdms, $now, &$out): void {
            $out['locked'] = $now();
            touch($dir . '/stop-locked');
            usleep($holdms * 1000);
            $out['commit'] = $now();
        };
        $out['result'] = global_control::stop($admin, 'race')['mode'];
        break;
    case 'enqueue':
        $await($dir . '/stop-locked');
        $t0 = $now();
        $result = execution_queue::enqueue($experimentid);
        $out += ['sent' => $t0, 'answered' => $now(), 'ok' => $result['ok'], 'reason' => $result['reason'] ?? ''];
        break;
    case 'admit-holding':
        $transaction = $DB->start_delegated_transaction();
        $out['hold'] = global_control::admit();
        $out['locked'] = $now();
        touch($dir . '/admit-locked');
        usleep($holdms * 1000);
        $out['commit'] = $now();
        $transaction->allow_commit();
        break;
    case 'stop-after':
        $await($dir . '/admit-locked');
        $t0 = $now();
        $result = global_control::stop($admin, 'race');
        $out += ['sent' => $t0, 'answered' => $now(), 'mode' => $result['mode']];
        break;
    case 'admit-parallel':
        $await($dir . '/go');
        $transaction = $DB->start_delegated_transaction();
        $t0 = $now();
        $out['hold'] = global_control::admit();
        $out += ['sent' => $t0, 'admitted' => $now()];
        usleep($holdms * 1000);
        $transaction->allow_commit();
        break;
    default:
        fwrite(STDERR, 'unknown role ' . $role);
        exit(2);
}
echo json_encode($out), "\n";
