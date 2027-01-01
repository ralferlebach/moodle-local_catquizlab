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
 * Ad-hoc task that launches the local Puppeteer worker (E3.2 exec variant).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\task;

use local_catquizlab\local\worker_launcher;

/**
 * Launches the exec-variant worker to drain the attempt queue on this host.
 *
 * Respects the master switch and the exec-worker setting; it is a no-op unless
 * both are on and the worker is configured.
 */
class dispatch_worker extends \core\task\adhoc_task {
    /**
     * Human-readable task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:dispatchworker', 'local_catquizlab');
    }

    /**
     * Launch the worker.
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
            '\\local_catquizlab\\task\\dispatch_worker',
            (string) ($this->get_custom_data()->correlationid ?? ''),
            (int) $this->get_id(),
            (int) $this->get_fail_delay(),
            $this->get_attempts_available()
        );
        // The global control (#194): paused, stopped or resuming, no worker is started. Nothing is lost by ending here:
        // the resume asks for workers itself (kick_pipeline, queued in its commit). The binding check is the slot
        // reservation's own (launch_pool()).
        if (\local_catquizlab\local\global_control::idle()) {
            return;
        }

        if (!get_config('local_catquizlab', 'enabled')) {
            return;
        }

        $result = worker_launcher::launch_pool(worker_launcher::config_from_settings());
        if ($result['launched'] === 0 && $result['reason'] !== '') {
            // Disabled, not configured or nothing to do: said, never a silent null (launch_pool()).
            mtrace('local_catquizlab: exec worker not launched: ' . $result['reason'] . '.');
            return;
        }
        mtrace("local_catquizlab: exec worker pool ({$result['launched']}) finished; foreground exit code {$result['exitcode']}.");
    }
}
