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
 * One entry in Moodle's task log of the year 2000 for the browser test of "Delete log entries": it can be told from others.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');

$old = ['component' => 'local_catquizlab', 'classname' => 'seed_log_entry'];
$DB->delete_records('task_log', $old);
$DB->insert_record('task_log', $old + ['type' => 1, 'userid' => 0, 'timestart' => 960000000, 'timeend' => 960000001,
    'dbreads' => 0, 'dbwrites' => 0, 'result' => 0, 'output' => 'seeded']);
