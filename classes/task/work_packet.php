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

namespace local_catquizlab\task;

use local_catquizlab\local\global_control;
use local_catquizlab\local\mass_chain;
use local_catquizlab\local\work_budget;

/**
 * One packet of mass work (#219).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class work_packet extends \core\task\adhoc_task {
    /**
     * Human-readable task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:workpacket', 'local_catquizlab');
    }

    /**
     * Do the packet.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        $data = $this->get_custom_data();
        $chainid = (int) ($data->chainid ?? 0);
        \local_catquizlab\local\debug_trace::enter_task(
            '\\local_catquizlab\\task\\work_packet',
            '',
            (int) $this->get_id(),
            (int) $this->get_fail_delay(),
            $this->get_attempts_available()
        );
        $phase = (string) $DB->get_field('local_catquizlab_chain', 'phase', ['id' => $chainid]);
        if (!isset(mass_chain::PHASES[$phase])) {
            return;
        }
        $terms = mass_chain::PHASES[$phase]::terms($phase);
        if ($terms['held'] && global_control::park($this)) {
            return;
        }
        $work = static function () use ($chainid, $data, $phase): void {
            $result = mass_chain::work($chainid, (int) ($data->packet ?? 0));
            mtrace("local_catquizlab: {$phase}, chain {$chainid}, packet " . (int) ($data->packet ?? 0) . ": {$result}.");
        };
        if ($terms['share'] === '') {
            $work();
        } else {
            work_budget::task($this, $terms['share'], 0, $work);
        }
    }
}
