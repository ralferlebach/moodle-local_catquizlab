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
 * Computes the figures of a run another installation sent (#203).
 *
 * Queued with the entry, in one commit: a package that was accepted is computed, whatever happens to the request, and a
 * failure is tried again by Moodle.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hub_compute extends \core\task\adhoc_task {
    /**
     * Human-readable task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:hubcompute', 'local_catquizlab');
    }

    /**
     * Queue it, once per entry.
     *
     * @param int $id The entry.
     * @return void
     */
    public static function queue(int $id): void {
        $task = new self();
        $task->set_custom_data(['id' => $id]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Compute.
     *
     * @return void
     */
    public function execute(): void {
        if (!get_config('local_catquizlab', 'hub_offered')) {
            // Switched off since it was queued (#203). What was received stays, and is computed when it is sent again.
            mtrace('local_catquizlab: ' . get_string('hub:notoffered', 'local_catquizlab'));

            return;
        }
        // A share of the site's capacity for it (#218); without one the task asks again later.
        \local_catquizlab\local\work_budget::task(
            $this,
            \local_catquizlab\local\work_budget::BULK,
            0,
            fn() => $this->work()
        );
    }

    /**
     * Do the work, with its share taken.
     *
     * @return void
     */
    protected function work(): void {
        $id = (int) ($this->get_custom_data()->id ?? 0);
        mtrace('local_catquizlab: received run ' . $id . ': '
            . (\local_catquizlab\local\hub::compute($id) ? 'figures computed.' : 'nothing to compute.'));
    }
}
