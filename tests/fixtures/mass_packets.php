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

namespace local_catquizlab;

/**
 * Tests: do what the background does with mass work that is more than one packet (#219).
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait mass_packets {
    /**
     * Run the packets' tasks until none is left.
     *
     * @return int How many packets.
     */
    protected function do_packets(): int {
        global $DB;

        $packets = 0;
        while (($waiting = $DB->count_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\work_packet'])) > 0) {
            $packets += $waiting;
            $this->assertLessThan(500, $packets, 'mass work comes to an end');
            ob_start();
            $this->runAdhocTasks('\\local_catquizlab\\task\\work_packet');
            ob_end_clean();
        }

        return $packets;
    }
}
