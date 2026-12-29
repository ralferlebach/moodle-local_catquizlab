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
 * Two workers as builds before 2026122100 registered them, without the number of their process: one lost, one alive (#205).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

return static function (array $about): mixed {
    global $DB;
    $row = ['generation' => 'before-the-numbers', 'pid' => null, 'hostname' => gethostname(), 'currentattempt' => 0,
        'timecreated' => time(), 'timemodified' => time()];
    $DB->insert_record('local_catquizlab_worker', (object) ($row + ['workerid' => 'checklost', 'slot' => 91,
        'status' => \local_catquizlab\local\worker_registry::STATUS_CRASHED,
        'workerstate' => \local_catquizlab\local\worker_registry::STATE_LOST, 'heartbeat' => time() - 900]));
    return $DB->insert_record('local_catquizlab_worker', (object) ($row + ['workerid' => 'checkalive', 'slot' => 92,
        'status' => \local_catquizlab\local\worker_registry::STATUS_RUNNING, 'heartbeat' => time() + 600]));
};
