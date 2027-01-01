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
 * Answers questions about a measured site, one JSON line each, while its pages are being checked (#205).
 *
 *   {"sql": "SELECT …", "params": []}  the rows (read only)
 *   {"state": true}                    a digest per table of everything a refused request must not change
 *   {"run": "file.php"}                runs a file beside this one, for what no page does; prints what it returns
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// A script of the repository, started from the command line with the site it is given.
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
define('CLI_SCRIPT', true);
$given = getopt('', ['config:']);
require($given['config']);
$admin = get_admin();
if (!$admin instanceof stdClass) {
    throw new RuntimeException('No administrator');
}
\core\session\manager::set_user($admin);

// Logs, clocks and counters: they say that somebody asked, not that something changed.
$skipped = ['logstore_standard_log', 'sessions', 'local_catquizlab_debug', 'upgrade_log', 'task_log', 'config_log',
    'user_devices', 'local_catquizlab_snapshot', 'cache_flags', 'user_preferences', 'user_lastaccess', 'task_scheduled', 'lock_db',
    'config_plugins'];
while (($line = fgets(STDIN)) !== false) {
    $asked = json_decode($line, true);
    try {
        if (isset($asked['sql'])) {
            if (!preg_match('/^\s*SELECT\s/i', $asked['sql'])) {
                throw new RuntimeException('only SELECT');
            }
            $rows = $DB->get_recordset_sql($asked['sql'], $asked['params'] ?? []);
            $answer = [];
            foreach ($rows as $row) {
                $answer[] = $row;
            }
            $rows->close();
        } else if (isset($asked['run'])) {
            // The file and, behind blanks, what it is about.
            $about = explode(' ', $asked['run']);
            $answer = (require(__DIR__ . '/' . basename((string) array_shift($about))))($about);
        } else {
            $answer = [];
            foreach ($DB->get_tables(false) as $table) {
                if (in_array($table, $skipped, true)) {
                    continue;
                }
                $hash = hash_init('md5');
                $rows = $DB->get_recordset($table, null, 'id');
                foreach ($rows as $row) {
                    if ($table === 'user') {
                        unset($row->lastaccess, $row->lastlogin, $row->currentlogin, $row->lastip, $row->firstaccess);
                    }
                    if ($table === 'config' && preg_match('/rev$|^(scheduled|lastcron|cron)/', $row->name)) {
                        continue;
                    }
                    hash_update($hash, (string) json_encode($row));
                }
                $rows->close();
                $answer[$table] = hash_final($hash);
            }
            // By name, so that a difference says which setting it is.
            $kept = '/^(loadguard$|preflight_|dbreadiness_facts|guardmetrics|nativetelemetry|reconcile_|lastcron)/';
            foreach ($DB->get_records('config_plugins', null, 'plugin, name', 'id, plugin, name, value') as $row) {
                if (!preg_match($kept, $row->name) && !str_starts_with($row->plugin, 'tool_')) {
                    $answer['setting ' . $row->plugin . ' ' . $row->name] = md5((string) $row->value);
                }
            }
        }
        echo json_encode(['ok' => $answer]) . "\n";
    } catch (Throwable $e) {
        echo json_encode(['error' => get_class($e) . ': ' . $e->getMessage()]) . "\n";
    }
    flush();
}
