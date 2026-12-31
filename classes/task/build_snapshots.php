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

use local_catquizlab\local\engine_validity;
use local_catquizlab\local\request_mode;
use local_catquizlab\local\result_snapshots;
use local_catquizlab\local\result_validity;
use local_catquizlab\local\results_query;
use local_catquizlab\local\task_queue;

/**
 * Build the snapshots of a finished experiment's results (#199 AK04).
 *
 * Its data: the experiment and, where a page asked, the selection it showed; otherwise the selections the results page
 * opens with. The observations of every run first, then the aggregates from them. An experiment still playing is built
 * run by run as far as it has finished.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class build_snapshots extends \core\task\adhoc_task {
    /**
     * Queue a build, once: a build of the same selection already waiting does; one that runs now does not, it may have
     * read what changed since.
     *
     * @param int $experimentid The experiment.
     * @param mixed[] $filter The selection, or none for the page's own.
     * @return bool Whether it was queued now.
     */
    public static function queue(int $experimentid, array $filter = []): bool {
        $filter = array_map('strval', array_intersect_key($filter, array_flip(results_query::FILTERS)));
        unset($filter['experimentid']);
        ksort($filter);
        $task = new self();
        $task->set_custom_data(['experimentid' => $experimentid, 'filter' => (object) $filter, 'lang' => current_language()]);

        return task_queue::once($task);
    }

    /**
     * Build.
     *
     * @return void
     */
    public function execute() {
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
        $data = (object) $this->get_custom_data();
        $experimentid = (int) ($data->experimentid ?? 0);
        if ($experimentid <= 0) {
            return;
        }
        $lang = clean_param((string) ($data->lang ?? ''), PARAM_LANG);
        $before = $lang !== '' ? force_current_language($lang) : null;
        try {
            $done = self::build($experimentid, (array) ($data->filter ?? []), self::PACKET_SECONDS);
            if (self::$partial) {
                // Enough for one packet (#219). What is stored is kept whole, run by run; the next task goes on with the
                // first run that has nothing yet, and nothing is shown of the experiment before all of it is there.
                $next = new self();
                $next->set_custom_data(['packet' => (int) ($data->packet ?? 0) + 1] + (array) $data);
                \core\task\manager::queue_adhoc_task($next);
            }
            mtrace(sprintf('Experiment %d: %d snapshot(s) stored.', $experimentid, $done));
        } finally {
            if ($lang !== '') {
                force_current_language((string) $before);
            }
        }
    }

    /** @var int Seconds after which a task leaves the next run to the next packet. */
    protected const PACKET_SECONDS = 60;

    /** @var bool Whether the last build stopped before its end. */
    protected static bool $partial = false;

    /**
     * Build an experiment's snapshots now.
     *
     * @param int $experimentid The experiment.
     * @param string[] $filter The selection, or none for the page's own.
     * @param int $seconds Stop after a run when this time is over, 0 for all in one go; $partial says whether it did.
     * @return int How many entries were stored.
     */
    public static function build(int $experimentid, array $filter = [], int $seconds = 0): int {
        global $DB;

        self::$partial = false;
        $until = $seconds > 0 ? microtime(true) + $seconds : INF;

        raise_memory_limit(MEMORY_EXTRA);
        $before = request_mode::declared();
        // A build reads as a view reads: no measure is written into a trace on the way (that would be a change of the
        // very data it reads, and the build thrown away).
        request_mode::view();
        $stored = result_snapshots::$figures['stored'];
        result_snapshots::afresh();
        try {
            result_snapshots::building(static function () use ($experimentid, $filter, $DB, $until): void {
                $rule = (string) ($filter['validityrule'] ?? engine_validity::RULE_UNIFORM);
                $maps = (new results_query(['experimentid' => $experimentid]))->scale_maps();
                foreach ($DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$experimentid]) as $runid) {
                    if (microtime(true) > $until) {
                        self::$partial = true;

                        return;
                    }
                    if (!result_snapshots::has_blocks((int) $runid, $rule, true)) {
                        result_snapshots::store_blocks(
                            (int) $runid,
                            $experimentid,
                            $rule,
                            static fn(): iterable => results_query::rows_for_blocks((int) $runid, $rule)
                        );
                    }
                    if (result_snapshots::ended([(int) $runid]) === []) {
                        // Still playing: nothing of it can be kept.
                        continue;
                    }
                    // What the run's own page shows of all its sittings, and what the robustness tab compares of them.
                    self::unless_elsewhere(static function () use ($runid, $experimentid, $maps, $rule): void {
                        \local_catquizlab\local\run_contract::observed_of((int) $runid, $experimentid);
                        \local_catquizlab\local\kept_scale_rows::keep(
                            (int) $runid,
                            $experimentid,
                            $maps[(int) $runid] ?? [],
                            $rule
                        );
                    });
                }
                $selections = $filter !== [] ? [$filter] : [['validity' => result_validity::VALID]];
                foreach ($selections as $selection) {
                    self::views(['experimentid' => $experimentid] + $selection + ['validityrule' => $rule]);
                }
            });
        } finally {
            request_mode::reset($before);
        }

        return result_snapshots::$figures['stored'] - $stored;
    }

    /**
     * Build one entry, or leave it to the process that is building it at this moment (#199 AK04): what that one stores is
     * the same, and the other entries need not wait for it.
     *
     * @param callable $build Builds it.
     * @return void
     */
    protected static function unless_elsewhere(callable $build): void {
        try {
            $build();
        } catch (\local_catquizlab\local\snapshot_pending $e) {
            mtrace('An entry is being built by another process and left to it.');
        }
    }

    /**
     * Every aggregate the results page shows of a selection, each asked for as the page asks.
     *
     * @param mixed[] $filter The selection.
     * @return void
     */
    protected static function views(array $filter): void {
        $query = new results_query($filter);
        if ($query->size_check()['toolarge']) {
            return;
        }
        // Read of the whole selection at once: an experiment still playing has nothing of them to keep.
        $scope = array_map('intval', array_keys($query->runs()));
        $whole = result_snapshots::state($scope, (int) $filter['experimentid'])['token'] !== null;
        $asks = [
            static fn(results_query $q): mixed => $q->overview(\local_catquizlab\output\results_page::MAX_POINTS),
            static fn(results_query $q): mixed => $q->validity_counts(),
            static fn(results_query $q): mixed => $q->provenance(),
            static fn(results_query $q): mixed => $q->exposure(),
            static fn(results_query $q): mixed => $q->subscale_store(),
            static fn(results_query $q): mixed => \local_catquizlab\local\analysis_population::funnel($q),
            static fn(results_query $q): mixed => $q->local_deviations(),
        ];
        if ($whole) {
            $asks[] = static fn(results_query $q): mixed => \local_catquizlab\local\mode_detection::analysis_of($q);
            $asks[] = static fn(results_query $q): mixed => \local_catquizlab\local\robustness_analysis::cells_of($q);
        } else {
            // Of the comparison of the modes, what each run that has ended brings to it, the CLASSIC reference included.
            $asks[] = static fn(results_query $q): mixed => \local_catquizlab\local\mode_detection::keep($q);
        }
        $asks[] = static fn(results_query $q): mixed => \local_catquizlab\local\classic_reference::status(
            (int) $filter['experimentid'],
            (string) $filter['validityrule']
        );
        foreach ($asks as $ask) {
            // Each from a query of its own: a page that opens on one tab has made none of the other passes.
            self::unless_elsewhere(static fn(): mixed => $ask(new results_query($filter)));
        }
        \local_catquizlab\local\population_plan::describe((int) $filter['experimentid']);
        \local_catquizlab\local\progress_overview::store((int) $filter['experimentid']);
    }
}
