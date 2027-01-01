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
 * Ad-hoc task that collects a run's attempt traces from the engine.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\task;

use local_catquizlab\local\attempt_collector;

/**
 * Copies finished engine attempts of a run into lab traces off the web request.
 *
 * The worker already triggers per-attempt collection on completion; this task
 * collects a whole run in the background — useful for re-collection or when a
 * completion did not carry the engine attempt id. The run id travels in the
 * task's custom data. Collection reads engine tables, so it is a no-op (zero
 * collected) when the engine is absent.
 */
class collect_attempts extends \core\task\adhoc_task {
    /**
     * Human-readable task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:collectattempts', 'local_catquizlab');
    }

    /**
     * Collect the attempts of the run named in the custom data.
     *
     * @return void
     */
    public function execute(): void {
        // Announce which task this is, and continue the id of the click that
        // queued it: a failure inside a task otherwise reads as a failure from
        // nowhere.
        // Which task row this is, and what it has been through: a failure on a
        // third attempt waiting out an eight-hour delay is a different
        // situation from a first, and the log said the same about both.
        \local_catquizlab\local\debug_trace::enter_task(
            '\\local_catquizlab\\task\\collect_attempts',
            (string) ($this->get_custom_data()->correlationid ?? ''),
            (int) $this->get_id(),
            (int) $this->get_fail_delay(),
            $this->get_attempts_available()
        );

        $data = $this->get_custom_data();
        $runid = (int) ($data->runid ?? 0);
        if ($runid <= 0) {
            return;
        }

        // A packet here, the rest in the background (#219). The task is the occasion: run again, it goes on with its chain.
        $chain = \local_catquizlab\local\mass_chain::begin(
            \local_catquizlab\local\run_packets::COLLECT,
            'run:' . $runid,
            (int) $this->get_id() > 0 ? 'task' . (int) $this->get_id() : '',
            [],
            $runid,
            \local_catquizlab\local\attempt_collector::collectable($runid)
        );
        $carry = (array) json_decode((string) $chain->carry, true);
        mtrace(
            'local_catquizlab: collected ' . (int) ($carry['collected'] ?? 0) . '/' . (int) $chain->total
            . " attempt(s) for run {$runid}" . ($chain->state === \local_catquizlab\local\mass_chain::DONE ? '.' : ' so far.')
        );
    }
}
