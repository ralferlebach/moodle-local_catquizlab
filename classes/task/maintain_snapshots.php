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

use local_catquizlab\local\registry;
use local_catquizlab\local\result_snapshots;
use local_catquizlab\local\run_revision;
use local_catquizlab\local\worker_registry;

/**
 * Keep the snapshots of finished results in order (#199 AK04): every run has its counter, nothing is kept that no page
 * can use, the size allowed is held, and finished experiments get theirs — one experiment after the other, and only
 * while no worker plays.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class maintain_snapshots extends \core\task\scheduled_task {
    /** @var int Seconds of building per run of the task. */
    protected const BUDGET = 300;

    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task:maintainsnapshots', 'local_catquizlab');
    }

    /**
     * Keep them in order.
     *
     * @return void
     */
    public function execute() {
        global $DB;

        $started = run_revision::start_missing();
        $cleaned = result_snapshots::clean();
        mtrace(sprintf(
            '%d counter(s) started, %d entr(ies) out of use and %d above the size taken out, %d bytes kept.',
            $started,
            $cleaned['stale'],
            $cleaned['evicted'],
            $cleaned['bytes']
        ));
        if ($cleaned['evicted'] > 0) {
            // Full: what was taken out just now is not built again at once.
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal([registry::STATUS_FINISHED], SQL_PARAMS_NAMED, 'st');
        // Finished runs without any stored block: their experiments, the newest first.
        $experiments = array_keys($DB->get_records_sql(
            "SELECT r.experimentid
               FROM {local_catquizlab_run} r
          LEFT JOIN {local_catquizlab_snapshot} s ON s.runid = r.id AND s.name = 'blocks'
              WHERE r.status $insql AND s.id IS NULL
           GROUP BY r.experimentid
           ORDER BY r.experimentid DESC",
            $params,
            0,
            20
        ));
        $until = time() + self::BUDGET;
        foreach ($experiments as $experimentid) {
            if (time() >= $until || worker_registry::summary()['live'] > 0) {
                mtrace('Stopped: ' . (time() >= $until ? 'time is up.' : 'workers play.'));
                return;
            }
            mtrace(sprintf('Experiment %d: %d stored.', $experimentid, build_snapshots::build((int) $experimentid)));
        }
    }
}
