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
 * What the plugin holds, as figures by table: the same before and after a request that must change nothing.
 *
 * For actions_matrix.spec.js: the rows, their highest id, the sum of every number and the length of every text, on both
 * databases. Left out is what a page may write while it is only read: its recording, the kept figures, signs of life.
 * Prints one JSON object.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../../config.php');

global $DB;

$aside = ['debug', 'snapshot', 'revision', 'budget', 'provenance', 'exportlog'];
$signs = ['heartbeat', 'timemodified', 'timeaccessed', 'lastseen'];
$out = [];
foreach ($DB->get_tables(false) as $table) {
    if (!str_starts_with($table, 'local_catquizlab_') || in_array(substr($table, 17), $aside, true)) {
        continue;
    }
    $sums = [];
    foreach ($DB->get_columns($table) as $name => $column) {
        if (in_array($name, $signs, true)) {
            continue;
        }
        $sums[] = in_array($column->meta_type, ['C', 'X'], true)
            ? 'SUM(' . $DB->sql_length("COALESCE({$name}, '')") . ") AS s_{$name}"
            : "SUM(COALESCE({$name}, 0)) AS s_{$name}";
    }
    $out[substr($table, 17)] = implode('|', array_map('strval', (array) $DB->get_record_sql(
        'SELECT COUNT(1) AS n, ' . implode(', ', $sums) . ' FROM {' . $table . '}'
    )));
}
$like = $DB->sql_like('classname', '?');
$tasks = ['task_adhoc' => 'id, classname, nextruntime, faildelay',
    'task_scheduled' => 'id, classname, lastruntime, nextruntime, disabled'];
foreach ($tasks as $table => $fields) {
    $out[$table] = md5(json_encode($DB->get_records_select($table, $like, ['%local_catquizlab%'], 'id', $fields)));
}
$settings = $DB->get_records_menu('config_plugins', ['plugin' => 'local_catquizlab'], 'name', 'name, value');
// The load guard: what it decided, not when it last looked.
$guard = json_decode($settings['loadguard'] ?? '', true) ?: [];
$settings['loadguard'] = json_encode(array_intersect_key($guard, array_flip(['until', 'causes', 'released', 'noreleaseuntil'])));
// Figures that are only read: the kept findings and measurements.
$out['settings'] = md5(json_encode(array_diff_key($settings, array_flip(['dbreadiness_facts', 'capacity_seen', 'nativetelemetry',
    'guardmetrics', 'reconcile_cursor']))));

echo json_encode($out) . PHP_EOL;
