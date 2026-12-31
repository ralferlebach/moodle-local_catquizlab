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
 * The experiments of the overview as levels: each with what can be done with it, open ones with their runs (Entwurf 01).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class experiment_levels {
    /**
     * The overview with the bar of each experiment on the page, and the cards of the runs of those still open.
     *
     * @param mixed[] $overview progress_overview::build().
     * @return array<string, mixed>
     */
    public static function add(array $overview): array {
        $open = array_filter($overview['experiments'], static fn(array $e): bool => !empty($e['open']));
        $overview['experiments'] = array_replace($overview['experiments'], run_levels::add($open));
        $cases = remeasure::candidates_of(array_map('intval', array_column($overview['experiments'], 'experimentid')));
        foreach ($overview['experiments'] as $i => $snapshot) {
            $id = (int) $snapshot['experimentid'];
            $runner = null;
            $next = null;
            // One that is over has nothing to start, stop or continue: what it has are its results and its cases.
            if ($snapshot['state'] !== live_progress::FINISHED) {
                $runner = experiment_runner::state($id);
                $queued = execution_queue::state_of($id);
                $next = experiment_status::next(
                    experiment_status::phase($snapshot, $runner, $queued, (int) $runner['runs']['held']),
                    $id,
                    $runner,
                    $queued
                );
            }
            $overview['experiments'][$i]['actionshtml'] = object_actions::render(object_actions::experiment(
                (object) ['id' => $id, 'name' => $snapshot['name']],
                $runner,
                $next,
                $cases[$id] ?? 0,
                (int) $snapshot['done']
            ));
        }

        return $overview;
    }
}
