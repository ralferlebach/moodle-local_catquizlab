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
 * Runs what the plugin has queued, for http_checks.py: the pages only ask for it (#205). Included by ask.php.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

return static function (array $about): mixed {
    global $CFG;
    // Since Moodle 5.1 the commands lie beside public/, not in it.
    $root = is_dir($CFG->dirroot . '/admin/cli') ? $CFG->dirroot : dirname($CFG->dirroot);
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/admin/cli/adhoc_task.php') . ' --execute 2>&1', $out);

    return count($out);
};
