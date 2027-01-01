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
 * The runs of a progress snapshot as the level below their experiment: each with its state, why, and what can be done.
 *
 * The page and the poll take a run's card from here, so they cannot say or offer something different.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class run_levels {
    /** @var int Runs of an experiment shown at once; the others are one click away. */
    public const SHOWN = 10;

    /**
     * The snapshots with the card of each of their runs, from one reading for all of them.
     *
     * @param mixed[] $snapshots Each with runs, as live_progress makes them.
     * @return array<int|string, array<string, mixed>> The same, each run with cardhtml, and shownruns, restruns, resttext.
     */
    public static function add(array $snapshots): array {
        global $DB;

        $ids = [];
        foreach ($snapshots as $snapshot) {
            array_push($ids, ...array_map('intval', array_column($snapshot['runs'], 'runid')));
        }
        $records = $ids === [] ? [] : $DB->get_records_list('local_catquizlab_run', 'id', $ids);
        $figures = run_figures::read($ids, time());
        $queue = $ids === [] ? [] : attempt_scheduler::queue_breakdown();
        foreach ($snapshots as $key => $snapshot) {
            foreach ($snapshot['runs'] as $i => $run) {
                $id = (int) $run['runid'];
                $snapshots[$key]['runs'][$i]['cardhtml'] = isset($records[$id])
                    ? self::card($records[$id], $figures['runs'][$id], $figures['workers'], $queue) : '';
            }
            $runs = array_values($snapshots[$key]['runs']);
            $rest = array_slice($runs, self::SHOWN);
            $snapshots[$key] = ['shownruns' => array_slice($runs, 0, self::SHOWN), 'restruns' => $rest, 'hasrest' => $rest !== [],
                'resttext' => get_string('runs:showmore', 'local_catquizlab', count($rest))] + $snapshots[$key];
        }

        return $snapshots;
    }

    /**
     * A run's state in words, why, and its bar of actions.
     *
     * @param \stdClass $run The run's record.
     * @param mixed[] $figures Its entry of run_figures::read().
     * @param mixed[] $fleet worker_registry::summary().
     * @param mixed[] $queue attempt_scheduler::queue_breakdown() of the site.
     * @return string
     */
    public static function card(\stdClass $run, array $figures, array $fleet, array $queue): string {
        global $OUTPUT;

        $card = status_report::run($run, $figures, $fleet, $queue);
        // The run's own actions are its bar's; what the installation needs for it is said here.
        if (($card['action']['command'] ?? '') !== 'startworkers') {
            $card['action'] = null;
        }

        return $OUTPUT->render_from_template('local_catquizlab/statuscard', $card)
            . object_actions::render(object_actions::run($run, (int) $figures['failed']));
    }
}
