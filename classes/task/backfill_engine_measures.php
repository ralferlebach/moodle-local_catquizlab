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

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\engine_validity;
use local_catquizlab\local\trace_digest;

/**
 * The engine's validity measures of sittings collected before they were kept in their trace (#112), written here.
 *
 * The results used to write them while they were viewed (results_query::engine_measure()): a view changed the data it
 * showed (#199, re-audit 2026122200). A view now keeps the measure for itself; this task writes it once, a share at a
 * time, oldest first, and queues itself again while sittings are left. Queued by the upgrade to 2026122201.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backfill_engine_measures extends \core\task\adhoc_task {
    /** @var array<string, callable> What a test does at a named moment. */
    public static array $faults = [];

    /** @var int Sittings looked at per run of the task. */
    public const SHARE = 2000;

    /**
     * Look at a share, write what is missing, queue the rest.
     *
     * @return void
     */
    public function execute(): void {
        $after = (int) (($this->get_custom_data()->after ?? 0));
        [$written, $last] = self::fill($after, self::SHARE);
        mtrace('local_catquizlab: engine measures written for ' . $written . ' sitting(s), up to sitting ' . $last . '.');
        if ($last > $after) {
            $next = new self();
            $next->set_custom_data(['after' => $last]);
            \core\task\manager::queue_adhoc_task($next);
        }
    }

    /**
     * Write the measure of every collected sitting after $after (by id) whose trace has none, at most $limit looked at.
     *
     * @param int $after The last sitting looked at before.
     * @param int $limit How many to look at.
     * @return int[] [written, the last sitting looked at]
     */
    public static function fill(int $after, int $limit): array {
        global $DB;

        $rows = $DB->get_records_select(
            'local_catquizlab_attempt',
            'id > :after AND engineattemptid > 0 AND status IN (:collected, :validated)',
            ['after' => $after, 'collected' => attempt_scheduler::STATUS_COLLECTED,
                'validated' => attempt_scheduler::STATUS_VALIDATED],
            'id ASC',
            'id, engineattemptid, digestjson',
            0,
            $limit
        );
        $written = 0;
        $last = $after;
        foreach ($rows as $row) {
            $last = (int) $row->id;
            $digest = json_decode((string) ($row->digestjson ?? ''), true);
            if (is_array($digest) && array_key_exists('enginevalidity', $digest)) {
                continue;
            }
            $read = (string) $DB->get_field('local_catquizlab_attempt', 'tracejson', ['id' => $row->id]);
            $trace = json_decode($read, true);
            if (!is_array($trace) || array_key_exists('enginevalidity', $trace)) {
                continue;
            }
            $measure = engine_validity::measure((int) $row->engineattemptid);
            if ($measure === null) {
                continue;
            }
            $trace['enginevalidity'] = $measure;
            if (isset(self::$faults['beforewrite'])) {
                (self::$faults['beforewrite'])((int) $row->id);
            }
            // Only onto the trace the measure was added to: collected or corrected meanwhile, that one stays.
            $written += trace_digest::replace_if_unchanged((int) $row->id, $read, (string) json_encode($trace)) ? 1 : 0;
        }

        return [$written, $last];
    }
}
