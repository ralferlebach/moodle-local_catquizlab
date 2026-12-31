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
 * Ad-hoc task that prepares a started experiment at its turn in the line (#151).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\task;

use local_catquizlab\local\execution_queue;
use local_catquizlab\local\experiment_runner;

/**
 * Prepares an experiment off the web request: its runs, and every draft run started with its own setup task.
 *
 * Queued by the execution line when the experiment reaches its front (execution_queue::advance()), and again on
 * every tick while the experiment has runs to create or start — a task that failed for good, or never ran, is
 * replaced. Runs as the person who started the experiment, so that the run's checks ask about their rights.
 *
 * Safe to run again and twice at once: under a lock per experiment, it creates runs only when there are none and
 * starts only draft runs.
 */
class prepare_experiment extends \core\task\adhoc_task {
    /** @var string The experiment's preparation: its runs created and started. */
    public const MODE_PREPARE = '';

    /** @var string A Continue whose request did not finish it (experiment_continue::continue_work()). */
    public const MODE_CONTINUE = 'continue';

    /** @var string A Resume whose request did not finish it (experiment_resume::resume_work()). */
    public const MODE_RESUME = 'resume';

    /**
     * Human-readable task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:prepareexperiment', 'local_catquizlab');
    }

    /**
     * Prepare the experiment.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        $data = $this->get_custom_data();
        $experimentid = (int) ($data->experimentid ?? 0);
        \local_catquizlab\local\debug_trace::enter_task(
            '\\local_catquizlab\\task\\prepare_experiment',
            (string) ($data->correlationid ?? ''),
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
        if ($experimentid <= 0 || !$DB->record_exists('local_catquizlab_experiment', ['id' => $experimentid])) {
            return;
        }
        if ((int) $DB->get_field('local_catquizlab_experiment', 'timedeleting', ['id' => $experimentid]) > 0) {
            mtrace("local_catquizlab: experiment {$experimentid} is being deleted; nothing done.");
            return;
        }
        // The line entry it was queued for is its generation (re-audit 05.12.2026 P06/P07): stopped, deleted, taken
        // out or started again meanwhile, the experiment has another entry or none, and this task does nothing. A task
        // queued before 0.7.98 names no entry: it is not taken as one for the current entry — it queues the task of
        // that entry instead, so that no work is lost and none is done twice.
        $entry = execution_queue::entry_of($experimentid);
        $mode = (string) ($data->mode ?? self::MODE_PREPARE);
        if (!isset($data->entryid)) {
            if ($entry !== null && $entry->state === execution_queue::RUNNING && $mode === self::MODE_PREPARE) {
                self::queue($experimentid, (int) $entry->userid, (int) $entry->id);
            }
            mtrace("local_catquizlab: experiment {$experimentid}: a task without its line entry; replaced, nothing done.");
            return;
        }
        if ($entry === null || (int) $entry->id !== (int) $data->entryid) {
            mtrace("local_catquizlab: experiment {$experimentid} is no longer in the line as it was; nothing done.");
            return;
        }
        // The order's intent (#186) is the authority, the task only carries it out: a Continue or Resume its request
        // did itself is marked done, and this task ends without doing it again.
        if (in_array($mode, [self::MODE_CONTINUE, self::MODE_RESUME], true) && empty($entry->intent)) {
            mtrace("local_catquizlab: experiment {$experimentid}: its {$mode} was carried out already; nothing to do.");
            return;
        }
        if ($mode === self::MODE_CONTINUE) {
            $done = \local_catquizlab\local\experiment_continue::continue_work($experimentid);
            if (!empty($done['ok'])) {
                execution_queue::intent_done((int) $entry->id);
            }
            mtrace("local_catquizlab: experiment {$experimentid} continued by its task: "
                . ($done['ok'] ? 'ok' : (string) $done['reason']) . '.');
            return;
        }
        if ($mode === self::MODE_RESUME) {
            $done = \local_catquizlab\local\experiment_resume::resume_work($experimentid, (int) ($data->onlyrunid ?? 0));
            if (!empty($done['ok']) || in_array((string) ($done['reason'] ?? ''), ['nothing', 'allblocked'], true)) {
                execution_queue::intent_done((int) $entry->id);
            }
            mtrace("local_catquizlab: experiment {$experimentid} resumed by its task: "
                . ($done['ok'] ? 'ok' : (string) $done['reason']) . '.');
            return;
        }
        // Only while the line holds it: waiting, it is prepared when its turn comes.
        if ($entry->state !== execution_queue::RUNNING) {
            mtrace("local_catquizlab: experiment {$experimentid} is not at the front of the line; not prepared.");
            return;
        }

        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_prepare')->get_lock('experiment' . $experimentid, 0);
        if (!$lock) {
            // Another one is at it (#186, re-audit 05.12.2026 P07): this task is not done, it is retried by Moodle with
            // its own backoff — not acknowledged as done for a tick to find out later that work was left.
            mtrace("local_catquizlab: experiment {$experimentid} is being prepared already; retried later.");
            throw new \moodle_exception('preparebusy', 'local_catquizlab', '', $experimentid);
        }
        try {
            $result = experiment_runner::prepare_in_background($experimentid);
        } catch (\Throwable $e) {
            execution_queue::note_preparation($experimentid, execution_queue::PREPARING . ': ' . $e->getMessage());
            \local_catquizlab\local\debug_trace::record('task', 'prepare_failed', [
                'experimentid' => $experimentid, 'error' => \core_text::substr($e->getMessage(), 0, 1000),
            ]);
            throw $e;
        } finally {
            $lock->release();
        }

        // What it did, where the line shows it: preparing, or what it waits for.
        execution_queue::note_preparation(
            $experimentid,
            $result['ok'] ? execution_queue::PREPARING : execution_queue::PREPARING . ': ' . $result['reason']
        );
        \local_catquizlab\local\debug_trace::record('task', 'prepare_experiment', ['experimentid' => $experimentid] + $result);
        $later = (int) ($result['later'] ?? 0);
        mtrace("local_catquizlab: experiment {$experimentid} prepared in the background: {$result['created']} run(s) created, "
            . "{$result['started']} started, {$result['blocked']} not started" . ($result['reason'] !== ''
                ? " ({$result['reason']})" : '')
            . ($later > 0 ? ", {$later} follow in packets" : '') . '.');
        // Interrupted, not refused (P07): a lock another process held while runs were created — retried by Moodle. A
        // definition or a prerequisite that refuses is said in the line (note_preparation above), not retried.
        if (!$result['ok'] && $result['reason'] === 'create: busy') {
            throw new \moodle_exception('preparebusy', 'local_catquizlab', '', $experimentid);
        }
    }

    /**
     * Queue the preparation of an experiment, once: a task already waiting for it is not doubled.
     *
     * @param int $experimentid The experiment.
     * @param int $userid Who started it; the task runs as them.
     * @param int $entryid Its line entry (execution_queue::entry_of()), the generation the task works for; 0 for the
     *     current one.
     * @param string $mode MODE_PREPARE, MODE_CONTINUE or MODE_RESUME.
     * @param int $onlyrunid For MODE_RESUME: the one run to resume, 0 for all.
     * @return int The task's id, 0 when the same task was queued already.
     */
    public static function queue(
        int $experimentid,
        int $userid = 0,
        int $entryid = 0,
        string $mode = self::MODE_PREPARE,
        int $onlyrunid = 0
    ): int {
        if ($entryid <= 0) {
            $entry = execution_queue::entry_of($experimentid);
            $entryid = $entry !== null ? (int) $entry->id : 0;
        }
        $task = new self();
        $task->set_custom_data(['experimentid' => $experimentid, 'entryid' => $entryid]
            + ($mode !== self::MODE_PREPARE ? ['mode' => $mode] : [])
            + ($onlyrunid > 0 ? ['onlyrunid' => $onlyrunid] : []));
        $user = $userid > 0 ? \core_user::get_user($userid, 'id, deleted, suspended') : false;
        if ($user instanceof \stdClass && empty($user->deleted) && empty($user->suspended)) {
            $task->set_userid($userid);
        }

        return (int) \core\task\manager::queue_adhoc_task($task, true);
    }
}
