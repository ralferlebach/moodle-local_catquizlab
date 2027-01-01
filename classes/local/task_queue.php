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

namespace local_catquizlab\local;

/**
 * Queue a background task once, and say whether this call queued it — on every supported Moodle alike.
 *
 * Moodle's own check answers differently by version: queue_adhoc_task($task, true) gives false for a task already there
 * on 4.5 and 5.2 and that task's id on 5.3, so its answer does not tell "queued now" from "was there" (CI run
 * 51362231379). It also counts a task that is running: what changed after that one had read its data would be asked for
 * by nobody. Here a task of the same class and data that still waits is enough; a running one is not.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class task_queue {
    /** @var int Seconds to wait for another request that is queueing the same. */
    protected const WAIT = 5;

    /**
     * Queue a task unless the same one already waits.
     *
     * @param \core\task\adhoc_task $task The task, its data set.
     * @return bool Whether this call queued it.
     */
    public static function once(\core\task\adhoc_task $task): bool {
        // Two requests at once: the second looks after the first has queued.
        $factory = \core\lock\lock_config::get_lock_factory('local_catquizlab_taskqueue');
        $lock = $factory->get_lock(hash('sha256', get_class($task) . '|' . $task->get_custom_data_as_string()), self::WAIT);
        try {
            if (self::waits($task)) {
                return false;
            }

            return (int) \core\task\manager::queue_adhoc_task($task) > 0;
        } finally {
            if ($lock !== false) {
                $lock->release();
            }
        }
    }

    /**
     * Whether the same task waits to be run: not one that runs now, nor one Moodle has given up.
     *
     * @param \core\task\adhoc_task $task The task.
     * @return bool
     */
    protected static function waits(\core\task\adhoc_task $task): bool {
        global $DB;

        $data = $task->get_custom_data_as_string();

        return $DB->record_exists_select(
            'task_adhoc',
            'classname = :classname AND ' . $DB->sql_compare_text('customdata', \core_text::strlen($data) + 1) . ' = :data
                AND timestarted IS NULL AND (attemptsavailable IS NULL OR attemptsavailable > 0)',
            ['classname' => '\\' . get_class($task), 'data' => $data]
        );
    }
}
