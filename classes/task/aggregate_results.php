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
 * Ad-hoc task that aggregates a run's results.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\task;

use local_catquizlab\local\registry;
use local_catquizlab\local\result_aggregator;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\subscale_evaluator;

/**
 * Computes and persists a run's evaluation results when run by cron.
 *
 * The run id (and optional pool size) travel in the task's custom data. Running
 * the aggregation as a task keeps large evaluations off the web request, so no
 * page can time out while metrics are computed. Aggregation only reads collected
 * traces and writes result rows, so it does not depend on the master switch.
 */
class aggregate_results extends \core\task\adhoc_task {
    /** @var string Results computed again for a run, its status and the line untouched (result_aggregator::queue()). */
    public const MODE_REAGGREGATE = 'reaggregate';

    /** @var \Closure|null Test seam: called with the run id after the results are computed, before their commit. */
    public static ?\Closure $beforecommit = null;

    /**
     * Human-readable task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:aggregateresults', 'local_catquizlab');
    }

    /**
     * Queue the aggregation of a run, once.
     *
     * @param int $runid The run to aggregate.
     * @param int|null $poolsize The pool size for exposure rates, when known.
     * @param string $generation The run's aggregation generation (run_lifecycle::aggregation_generation()), P05.
     * @param string $mode '' for the run's aggregation, MODE_REAGGREGATE for results computed again.
     * @return void
     */
    public static function queue(int $runid, ?int $poolsize = null, string $generation = '', string $mode = ''): void {
        $task = new self();
        $task->set_custom_data(['runid' => $runid, 'poolsize' => $poolsize, 'generation' => $generation]
            + ($mode !== '' ? ['mode' => $mode] : []));
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Aggregate the run's results and finish it.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        // Announce which task this is, and continue the id of the click that
        // queued it: a failure inside a task otherwise reads as a failure from
        // nowhere.
        // Which task row this is, and what it has been through: a failure on a
        // third attempt waiting out an eight-hour delay is a different
        // situation from a first, and the log said the same about both.
        \local_catquizlab\local\debug_trace::enter_task(
            '\\local_catquizlab\\task\\aggregate_results',
            (string) ($this->get_custom_data()->correlationid ?? ''),
            (int) $this->get_id(),
            (int) $this->get_fail_delay(),
            $this->get_attempts_available()
        );

        // A share of the site's capacity for it (#218); without one the task asks again later.
        \local_catquizlab\local\work_budget::task(
            $this,
            \local_catquizlab\local\work_budget::BULK,
            (int) ($this->get_custom_data()->runid ?? 0),
            fn() => $this->work()
        );
    }

    /**
     * Do the work, with its share taken.
     *
     * @return void
     */
    protected function work(): void {
        global $DB;

        $data = $this->get_custom_data();
        $runid = (int) ($data->runid ?? 0);
        if ($runid <= 0) {
            return;
        }
        $poolsize = isset($data->poolsize) ? (int) $data->poolsize : null;

        // Under the run's setup lock, which a reset takes too (P05): no aggregation runs while the run is taken apart,
        // and none after it for what came before. A lock not obtained is not done work: Moodle runs the task again.
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_setup')->get_lock('run_' . $runid, 10);
        if (!$lock) {
            mtrace("local_catquizlab: run {$runid} is being set up or reset; its aggregation is retried later.");
            throw new \moodle_exception('aggregationbusy', 'local_catquizlab', '', $runid);
        }
        try {
            $mode = (string) ($data->mode ?? '');
            $status = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
            if ($mode === self::MODE_REAGGREGATE && $status !== registry::STATUS_AGGREGATING) {
                $this->reaggregate($runid, $poolsize);
                $handon = false;
            } else {
                $handon = $this->aggregate_generation($runid, $poolsize, (string) ($data->generation ?? ''));
            }
        } finally {
            $lock->release();
        }
        if ($handon) {
            // After the run lock is released: the line moves on at once when this was the experiment's last run.
            run_lifecycle::hand_on_if_finished($runid);
        }
    }

    /**
     * Compute a run's results again and replace them, in one commit; the run's status is not touched.
     *
     * @param int $runid The run.
     * @param int|null $poolsize The pool size for exposure rates.
     * @return void
     */
    protected function reaggregate(int $runid, ?int $poolsize): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $count = result_aggregator::aggregate($runid, $poolsize);
        $dpf = subscale_evaluator::evaluate_run($runid);
        $transaction->allow_commit();
        mtrace("local_catquizlab: re-aggregated {$count} result row(s) for run {$runid} (DPF over {$dpf['n']} person(s)).");
    }

    /**
     * Aggregate the run, if it is the generation this task was queued for and still aggregating.
     *
     * A task of an earlier generation, or a second copy of a task queued before 0.7.98 for a run that has a generation
     * now, does nothing. A run already finished or failed by this generation is not aggregated again: only the line
     * is handed on, which a task that died after the commit and before that has not done.
     *
     * @param int $runid The run.
     * @param int|null $poolsize The pool size for exposure rates.
     * @param string $generation The task's aggregation generation.
     * @return bool Whether the run has its end now, and the line may be handed on.
     */
    protected function aggregate_generation(int $runid, ?int $poolsize, string $generation): bool {
        global $DB;

        $status = $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
        $current = run_lifecycle::aggregation_generation($runid);
        if ($status === false || $generation !== $current) {
            mtrace("local_catquizlab: run {$runid}: aggregation task of an earlier generation, nothing done.");

            return false;
        }
        $status = (int) $status;
        if (in_array($status, [registry::STATUS_FINISHED, registry::STATUS_FAILED], true)) {
            return true;
        }
        if ($status !== registry::STATUS_AGGREGATING) {
            mtrace("local_catquizlab: run {$runid} is not aggregating (status {$status}), nothing done.");

            return false;
        }

        // The results, the run's end and the event are one commit: a process that dies before it leaves the run
        // AGGREGATING with its earlier results, never FINISHED with half of them (re-audit 05.12.2026 P05). The
        // aggregation replaces the run's rows (result_aggregator::persist_results()), so the retry writes them again
        // from the same traces. Moodle hands the event to its observers after the commit.
        $transaction = $DB->start_delegated_transaction();
        try {
            $count = result_aggregator::aggregate($runid, $poolsize);
            $dpf = subscale_evaluator::evaluate_run($runid);
            if (self::$beforecommit !== null) {
                (self::$beforecommit)($runid);
            }
            if ($count > 0) {
                run_lifecycle::aggregated($runid, true, '', false);
                \local_catquizlab\event\run_aggregated::create([
                    'objectid' => $runid,
                    'context'  => \context_system::instance(),
                ])->trigger();
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            try {
                $transaction->rollback($e);
            } catch (\Throwable $rolledback) {
                // Rolled back; the cause is $e.
                unset($rolledback);
            }
            // A run whose aggregation threw is not finished, and saying so is
            // the whole point: the alternative is a run that sits in
            // AGGREGATING for ever with nobody able to say why.
            run_lifecycle::aggregated($runid, false, $e->getMessage(), false);
            \local_catquizlab\local\debug_trace::exception(
                \local_catquizlab\local\debug_trace::TASK,
                'aggregation_failed',
                $e,
                $runid
            );
            mtrace('local_catquizlab: aggregation failed for run ' . $runid . ': ' . $e->getMessage());

            return true;
        }

        mtrace("local_catquizlab: aggregated {$count} result row(s) for run {$runid}"
            . " (DPF over {$dpf['n']} person(s)).");

        // The postcondition of aggregating a run: something was written. A run
        // that produced no result row has not been evaluated, whatever the
        // absence of an exception suggests.
        if ($count <= 0) {
            run_lifecycle::aggregated($runid, false, 'aggregation-produced-no-results', false);
            mtrace('local_catquizlab: run ' . $runid . ' produced no result rows.');
        }

        return true;
    }
}
