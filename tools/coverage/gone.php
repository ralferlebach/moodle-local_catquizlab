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
 * The simulated workers of the seeded data are gone: their last sign of life and their leases lie long back, as they do
 * minutes after a server lost them (#205). What follows from it is the plugin's own maintenance. Included by ask.php.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

return static function (array $about): mixed {
    global $DB, $CFG;
    $DB->set_field_select('local_catquizlab_worker', 'heartbeat', 1, '1 = 1');
    $DB->set_field_select('local_catquizlab_attempt', 'leaseexpires', 1, 'status = 10');
    $DB->set_field_select('local_catquizlab_attempt', 'timemodified', 1, 'status = 10');
    // An execution a stop interrupted ends with its report, which is refused and kept as the proof of its end (#194).
    foreach ($DB->get_records('local_catquizlab_attemptlog', ['outcome' => 'interrupted'], 'id') as $row) {
        $report = [(int) $row->attemptid, 'failed', (int) $row->tryno, 0, 'ended', '', (string) $row->workerid, '',
            (int) $row->executionid, ''];
        \local_catquizlab\external\job_complete::execute(...$report);
    }
    // Since Moodle 5.1 the commands lie beside public/, not in it.
    $root = is_dir($CFG->dirroot . '/admin/cli') ? $CFG->dirroot : dirname($CFG->dirroot);
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/admin/cli/scheduled_task.php')
        . ' --execute=' . escapeshellarg('\local_catquizlab\task\pipeline_tick') . ' 2>&1', $out);

    return implode("\n", $out);
};
