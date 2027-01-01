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

namespace local_catquizlab\task;

/**
 * The durable handoff of a global stop or resume (#194): queued in the operation's first commit, so that a request that
 * dies before it finished the operation loses nothing. Carries out what is left, under the operation's lock (the request
 * and this task never at once); an operation already done or superseded is nothing to do. A lock not had is retried by
 * Moodle (an exception), never given up; this task is not taken back by anybody, it ends on its own.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class global_operation extends \core\task\adhoc_task {
    /**
     * Human-readable task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:globaloperation', 'local_catquizlab');
    }

    /**
     * Carry out what is left of the operation.
     *
     * @return void
     */
    public function execute(): void {
        $opid = (int) ($this->get_custom_data()->opid ?? 0);
        if ($opid <= 0) {
            return;
        }
        $done = \local_catquizlab\local\global_control::carry_out($opid, true);
        mtrace('local_catquizlab: global operation ' . $opid . ': ' . (string) ($done['state'] ?? '') . '.');
        if (($done['state'] ?? '') === 'open') {
            // Interrupted sittings whose lock another process held: Moodle runs this task again with its own backoff.
            throw new \moodle_exception('global:busy', 'local_catquizlab');
        }
    }
}
