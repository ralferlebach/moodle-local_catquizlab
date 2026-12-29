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
 * A sitting that was played to its end and whose collection was lost: failed, bound, without a trace (#205).
 *
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

return static function (array $about): mixed {
    global $DB;
    return $DB->update_record('local_catquizlab_attempt', (object) ['id' => (int) $about[0],
        'status' => \local_catquizlab\local\attempt_scheduler::STATUS_FAILED, 'tracejson' => null, 'tracebytes' => null,
        'digestjson' => null, 'digestbytes' => null, 'completionjson' => null, 'leaseexpires' => 0, 'timemodified' => time()]);
};
