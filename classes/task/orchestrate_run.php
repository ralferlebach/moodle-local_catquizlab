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
 * Ad-hoc task that sets up a run end to end (E7).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\task;

use local_catquizlab\local\run_orchestrator;

/**
 * Sets up a run's scales, items, test, people and attempts off the web request.
 */
class orchestrate_run extends \core\task\adhoc_task {
    /**
     * Human-readable task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:orchestraterun', 'local_catquizlab');
    }

    /**
     * Run the setup.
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
            '\\local_catquizlab\\task\\orchestrate_run',
            (string) ($this->get_custom_data()->correlationid ?? ''),
            (int) $this->get_id(),
            (int) $this->get_fail_delay(),
            $this->get_attempts_available()
        );
        // The global control (#194): paused, stopped or resuming, this task begins nothing. It is parked once — a copy
        // due far ahead, checked under the fence row in the same commit — and a resume brings it forward in its own
        // commit (global_control::park()); no waiting cycle, no retry, nothing lost.
        if (\local_catquizlab\local\global_control::park($this)) {
            return;
        }

        $data = $this->get_custom_data();
        $runid = (int) ($data->runid ?? 0);
        if ($runid <= 0) {
            return;
        }
        $options = isset($data->options) ? (array) $data->options : [];

        // The generation of the start that queued this task (P03); '' for a task queued before 0.7.98.
        $generation = (string) ($data->generation ?? '');
        $result = run_orchestrator::setup($runid, $options, $generation);
        if (($result['reason'] ?? '') === run_orchestrator::REASON_SETUP_IN_PROGRESS) {
            // Another process holds the setup lock (P03): this task's work is not done, so it is not ended as done.
            // Moodle runs it again with its own bounded retry; the next run finds the run set up, stopped, reset or
            // still being set up, and decides from that.
            mtrace("local_catquizlab: run {$runid} is being set up by another process; retried later.");
            throw new \moodle_exception('setupbusy', 'local_catquizlab', '', $runid);
        }
        if (!empty($result['waits'])) {
            // No share of the site's capacity free (#218): not a failure and no try used up. Asked again, sooner when a
            // share is given back.
            $retryin = (int) ($result['retryin'] ?? 60);
            $taskid = self::queue($runid, $options, (int) ($data->retry ?? 0), time() + $retryin, $generation, [
                'waits' => (int) ($data->waits ?? 0) + 1, 'packet' => (int) ($data->packet ?? 0)]);
            \local_catquizlab\local\work_budget::asked_by(\local_catquizlab\local\work_budget::SETUP, 'run:' . $runid, $taskid);
            mtrace("local_catquizlab: run {$runid} setup waits for its turn; asked again in {$retryin} s.");

            return;
        }
        if (!empty($result['partial'])) {
            // One packet of the setup is confirmed (#219): the next one is another task's, which takes its share anew.
            $packet = (int) ($data->packet ?? 0) + 1;
            self::queue($runid, $options, (int) ($data->retry ?? 0), 0, $generation, ['packet' => $packet]);
            mtrace("local_catquizlab: run {$runid} setup: packet {$packet} done, the next one is queued.");

            return;
        }
        if (!empty($result['concurrent'])) {
            // Another process holds or finished this run's setup: its outcome is
            // that one's to report, not this task's (#116).
            mtrace("local_catquizlab: run {$runid} setup skipped: " . ($result['reason'] ?? '') . '.');
            return;
        }

        if (!empty($result['transient'])) {
            // The engine could not answer, for now (#186 AK03): the setup is asked again later, a bounded number of
            // times (run_orchestrator::TRANSIENT_SETUP_RETRIES); the run stays scheduled and its pool is checked again,
            // not built again. Distinct custom data, so that this task's own row does not count as the copy.
            // A transient answer always carries both (run_orchestrator::setup_locked()).
            $retry = (int) ($result['retry'] ?? 0);
            $retryin = (int) ($result['retryin'] ?? 0);
            self::queue($runid, $options, $retry, time() + $retryin, $generation);
            mtrace("local_catquizlab: run {$runid} setup: transient engine answer, retry {$retry} in {$retryin} s.");

            return;
        }

        // One place decides what the run's state is now — run_lifecycle::provisioned(), called by the setup under its
        // lock (P03); the task only reports what happened.
        if (empty($result['published'])) {
            \local_catquizlab\local\run_lifecycle::provisioned(
                $runid,
                !empty($result['ok']),
                (string) ($result['reason'] ?? '')
            );
        }
        // The task's end apart from the setup's (#186): a task that ends normally may report a failed setup, never a
        // setup that did not happen as "skipped".
        $status = $result['ok'] ? 'ok' : ('FAILED (not retried automatically): ' . ($result['reason'] ?? 'unknown'));
        mtrace("local_catquizlab: run {$runid} setup {$status}.");
    }

    /**
     * Queue a setup for a run.
     *
     * @param int $runid The run.
     * @param mixed[] $options Setup options.
     * @param int $retry The transient retry this is, 0 for a first setup.
     * @param int $at When, 0 for now.
     * @param string $generation The run's setup generation (run_lifecycle::setup_generation()), P03.
     * @param int[] $marks What tells this task from the one before: how often it has waited for its turn (waits, #218), and
     *     the packets done (packet, #219).
     * @return int The task's id, 0 when the same one was queued already.
     */
    public static function queue(
        int $runid,
        array $options = [],
        int $retry = 0,
        int $at = 0,
        string $generation = '',
        array $marks = []
    ): int {
        $task = new self();
        $task->set_custom_data(['runid' => $runid, 'options' => $options, 'generation' => $generation]
            + ($retry > 0 ? ['retry' => $retry] : []) + array_filter($marks));
        if ($at > 0) {
            $task->set_next_run_time($at);
        }

        return (int) \core\task\manager::queue_adhoc_task($task, true);
    }
}
