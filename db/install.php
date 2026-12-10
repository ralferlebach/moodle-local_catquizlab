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
 * Installation of local_catquizlab.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * After the tables: the global execution control's value (#194), the row every admission of new work locks; the worker
 * runtime asked for (#196).
 *
 * @return bool
 */
function xmldb_local_catquizlab_install(): bool {
    set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
    // The worker runtime this release requires (#196), asked for once: a task, nothing installed in this request.
    try {
        \local_catquizlab\local\runtime_installer::request('install');
    } catch (\Throwable $e) {
        debugging('local_catquizlab: worker runtime not requested: ' . $e->getMessage(), DEBUG_DEVELOPER);
    }

    return true;
}
