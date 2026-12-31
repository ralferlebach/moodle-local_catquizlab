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
 * The workers of seeded sittings report that they have ended, after everything was stopped.
 *
 * For actions_matrix.spec.js: cli/seed_progress.php names a worker that has no process. After a stop its own report, late and
 * therefore fenced, is what a resume waits for (global_control::confirmed()); this writes that row as such a report does.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../../config.php');

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\global_control;

global $DB;

$rows = $DB->get_records('local_catquizlab_attemptlog', ['workerid' => 'seed-worker', 'outcome' => attempt_history::INTERRUPTED,
    'reasoncode' => global_control::REASON], 'id', 'id, attemptid, executionid');
foreach ($rows as $row) {
    attempt_history::record((int) $row->attemptid, attempt_history::STALE, ['executionid' => (int) $row->executionid,
        'workerid' => 'seed-worker', 'reasoncode' => 'report_fenced']);
}

echo 'ENDED=' . count($rows) . PHP_EOL;
