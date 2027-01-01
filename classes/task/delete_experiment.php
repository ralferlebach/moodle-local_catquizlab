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
 * Ad-hoc task that deletes an experiment off the web request (0.7.49).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\task;

use local_catquizlab\local\purger;

/**
 * Deletes an experiment in the background.
 *
 * Deleting deeply is slow by nature, not by a loop of the lab's: every simulated account goes through core's
 * delete_user() (about 80–125 queries each) and every generated question through question_delete_question()
 * (about 30). Six runs of 2000 people and 2500 items are some 1.5 million queries — minutes, which a web request
 * did not survive. The click now stops the experiment at once and leaves the deleting to this task.
 *
 * Safe to run again: what is already gone is skipped, so a task that died half way finishes on its retry.
 */
class delete_experiment extends \core\task\adhoc_task {
    /**
     * Human-readable task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:deleteexperiment', 'local_catquizlab');
    }

    /**
     * Delete the experiment.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        \local_catquizlab\local\debug_trace::enter_task(
            '\\local_catquizlab\\task\\delete_experiment',
            (string) ($this->get_custom_data()->correlationid ?? ''),
            (int) $this->get_id(),
            (int) $this->get_fail_delay(),
            $this->get_attempts_available()
        );

        $data = $this->get_custom_data();
        $experimentid = (int) ($data->experimentid ?? 0);
        if ($experimentid <= 0) {
            return;
        }

        // One deletion of an experiment at a time (P08): a second task — queued before 0.7.98, or by hand — waits for
        // Moodle's retry instead of running against the first.
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_delete')->get_lock('e' . $experimentid, 0);
        if (!$lock) {
            mtrace("local_catquizlab: experiment {$experimentid} is being deleted by another task; retried later.");
            throw new \moodle_exception('deletebusy', 'local_catquizlab', '', $experimentid);
        }
        try {
            $this->delete_locked($experimentid, !empty($data->deep));
        } finally {
            $lock->release();
        }
    }

    /**
     * Delete the experiment, with its deletion lock held.
     *
     * @param int $experimentid The experiment.
     * @param bool $deep Whether the engine objects go with it.
     * @return void
     */
    protected function delete_locked(int $experimentid, bool $deep): void {
        global $DB;

        $started = microtime(true);
        \local_catquizlab\local\deletion_log::event($experimentid, 'started', ['deep' => $deep,
            'taskid' => (int) $this->get_id()]);
        try {
            $result = purger::delete_experiment($experimentid, $deep, true, true);
        } catch (\local_catquizlab\local\purge_blocked $e) {
            // Not this run's alone, or not deletable by the adapter's contract (#161): said where the experiment is
            // listed, and not retried — a retry finds the same rows. The experiment stays "being deleted" with the
            // reason, not in a loop.
            self::record_error($experimentid, 'blocked: ' . $e->getMessage());
            \local_catquizlab\local\deletion_log::event($experimentid, 'blocked', ['error' => \core_text::substr(
                $e->getMessage(),
                0,
                1000
            ), 'retried' => false, 'runid' => $e->runid, 'why' => $e->why, 'instances' => $e->instances]);
            mtrace("local_catquizlab: experiment {$experimentid} not deleted, blocked: {$e->why}.");
            return;
        } catch (\Throwable $e) {
            // Said where the experiment is listed (0.7.50): a delete that failed had left the experiment looking
            // untouched, the reason only in the task log. Moodle retries the task; the list says so meanwhile.
            self::record_error($experimentid, $e->getMessage());
            \local_catquizlab\local\deletion_log::event($experimentid, 'failed', ['error' => \core_text::substr(
                $e->getMessage(),
                0,
                1000
            ), 'retried' => true, 'runid' => $e instanceof \local_catquizlab\local\purge_incomplete ? $e->runid : null]);
            throw $e;
        }
        if (!$result['ok']) {
            // Gone already (a second task, or a delete from the console): nothing left to do. Anything else is not done
            // (#161, re-audit 05.12.2026 P08): said where the experiment is listed and retried by Moodle, not
            // acknowledged as a finished task while the experiment stays "being deleted".
            if (
                $result['reason'] === 'experiment-not-found'
                    && !$DB->record_exists('local_catquizlab_experiment', ['id' => $experimentid])
            ) {
                mtrace("local_catquizlab: experiment {$experimentid} not deleted: {$result['reason']}.");
                return;
            }
            self::record_error($experimentid, (string) $result['reason']);
            \local_catquizlab\local\deletion_log::event($experimentid, 'failed', [
                'error' => \core_text::substr((string) $result['reason'], 0, 1000), 'retried' => true,
            ]);
            throw new \moodle_exception('deletefailed', 'local_catquizlab', '', (string) $result['reason']);
        }
        $removed = (array) ($this->get_custom_data()->removed ?? []);
        foreach ($result['removed'] as $key => $count) {
            $removed[$key] = (int) ($removed[$key] ?? 0) + (int) $count;
        }
        $result['removed'] = $removed;
        if (!empty($result['partial'])) {
            // One packet (#219): one run, or a part of its accounts. The next one is another task's, so that other work gets
            // its turn; a process that dies before that is found by close_gaps().
            $task = new self();
            $task->set_custom_data(['packet' => (int) ($this->get_custom_data()->packet ?? 0) + 1, 'removed' => $removed]
                + (array) $this->get_custom_data());
            if ((int) $this->get_userid() > 0) {
                $task->set_userid((int) $this->get_userid());
            }
            \core\task\manager::queue_adhoc_task($task);
            mtrace("local_catquizlab: experiment {$experimentid}: a packet deleted, " . (int) ($result['left'] ?? 0)
                . ' run(s) left.');

            return;
        }
        mtrace("local_catquizlab: experiment {$experimentid} deleted in " . round(microtime(true) - $started, 1) . ' s: '
            . purger::counts_line($result['removed']) . '.');
    }

    /**
     * Accept the deletion of an experiment: the mark and the task that acts on it, in one commit.
     *
     * A deletion already accepted with the same depth is that deletion: nothing is queued again, and the answer says
     * so. One of the other depth is refused — two deletions of one experiment would run against each other, and which
     * depth won would be chance (#161, re-audit 05.12.2026 P08). From the commit on, no sitting of the experiment is
     * handed out (job_claim), not only from when the task runs.
     *
     * @param int $experimentid The experiment.
     * @param bool $deep Whether the engine objects go with it.
     * @return array{ok: bool, reason: string} reason: '' (accepted), 'already-queued', 'conflicting-depth' or
     *     'experiment-not-found'.
     */
    public static function queue(int $experimentid, bool $deep): array {
        global $DB, $USER;

        $transaction = $DB->start_delegated_transaction();
        // The experiment's row locked first: two clicks at once are taken one after the other.
        $DB->execute(
            'UPDATE {local_catquizlab_experiment} SET timedeleting = timedeleting WHERE id = :id',
            ['id' => $experimentid]
        );
        if (!$DB->record_exists('local_catquizlab_experiment', ['id' => $experimentid])) {
            $transaction->allow_commit();

            return ['ok' => false, 'reason' => 'experiment-not-found'];
        }
        $existing = self::queued_depth($experimentid);
        if ($existing !== null) {
            $transaction->allow_commit();
            if ($existing !== $deep) {
                \local_catquizlab\local\deletion_log::event($experimentid, 'refused', ['deep' => $deep,
                    'queued' => $existing, 'userid' => (int) ($USER->id ?? 0)]);

                return ['ok' => false, 'reason' => 'conflicting-depth'];
            }

            return ['ok' => true, 'reason' => 'already-queued'];
        }

        // The experiment itself says it is being deleted (0.7.50), from the click on: the list read this off the
        // task queue before, and an experiment whose task had failed or gone looked as if nothing had happened.
        // The mark and the task that acts on it are one transition (#161, re-audit 05.12.2026 P08): no experiment marked
        // "being deleted" without its task, none deleted without its mark.
        $DB->update_record('local_catquizlab_experiment', (object) [
            'id' => $experimentid, 'timedeleting' => time(), 'deleteerror' => null,
        ]);
        \local_catquizlab\local\deletion_log::event($experimentid, 'queued', ['deep' => $deep,
            'userid' => (int) ($USER->id ?? 0)]);

        $task = new self();
        $task->set_custom_data([
            'experimentid' => $experimentid,
            'deep' => $deep,
            'correlationid' => \local_catquizlab\local\debug_trace::correlation_id(),
        ]);
        // Run as whoever asked for it, so the log names them.
        if ((int) ($USER->id ?? 0) > 0) {
            $task->set_userid((int) $USER->id);
        }
        \core\task\manager::queue_adhoc_task($task, true);
        $transaction->allow_commit();

        return ['ok' => true, 'reason' => ''];
    }

    /**
     * Queue the deletion of experiments that are being deleted and have no task: its process died between two packets.
     *
     * One that said why it could not go on is a person's to look at.
     *
     * @return int How many.
     */
    public static function close_gaps(): int {
        global $DB;

        $marked = $DB->get_records_select(
            'local_catquizlab_experiment',
            'timedeleting > 0 AND timedeleting < ? AND deleteerror IS NULL',
            [time() - 300],
            'id',
            'id, timedeleting'
        );
        $gaps = array_diff(array_map('intval', array_keys($marked)), self::pending());
        foreach ($gaps as $id) {
            // How deep is in the deletion's log; without it nothing is assumed that would delete more than was asked for.
            $deep = \local_catquizlab\local\deletion_log::asked_deep($id);
            if ($deep === null) {
                continue;
            }
            $task = new self();
            $task->set_custom_data(['experimentid' => $id, 'deep' => $deep]);
            \core\task\manager::queue_adhoc_task($task);
        }

        return count($gaps);
    }

    /**
     * The depth of the deletion task queued for an experiment, or null when none is.
     *
     * @param int $experimentid The experiment.
     * @return bool|null
     */
    public static function queued_depth(int $experimentid): ?bool {
        global $DB;

        foreach ($DB->get_records('task_adhoc', ['classname' => '\\' . self::class], 'id', 'id, customdata') as $row) {
            $data = json_decode((string) $row->customdata, true) ?: [];
            if ((int) ($data['experimentid'] ?? 0) === $experimentid) {
                return !empty($data['deep']);
            }
        }

        return null;
    }

    /**
     * Keep why deleting an experiment failed, where the list can show it.
     *
     * @param int $experimentid The experiment.
     * @param string $message The error.
     * @return void
     */
    protected static function record_error(int $experimentid, string $message): void {
        global $DB;

        try {
            // Written inside a transaction the failure left open, it goes when the task runner rolls that back; the
            // stop rolls its own back (0.7.50), the deleting itself works outside one.
            if ($DB->record_exists('local_catquizlab_experiment', ['id' => $experimentid])) {
                $DB->set_field('local_catquizlab_experiment', 'deleteerror', \core_text::substr($message, 0, 1000), [
                    'id' => $experimentid,
                ]);
            }
        } catch (\Throwable $ignored) {
            // The database is what failed; the task log keeps the error.
            unset($ignored);
        }
    }

    /**
     * Where the experiments being deleted stand.
     *
     * An experiment is being deleted from the confirmation on (its timedeleting), or while a task for it waits —
     * the latter also for one queued by 0.7.49, before the experiment kept the state itself.
     *
     * @return array<int, array{since: int, error: string, pending: bool}> By experiment id.
     */
    public static function states(): array {
        global $DB;

        $states = [];
        $pending = array_flip(self::pending());
        $rows = $DB->get_records_select(
            'local_catquizlab_experiment',
            'timedeleting > 0',
            null,
            '',
            'id, timedeleting, deleteerror'
        );
        foreach ($rows as $row) {
            $states[(int) $row->id] = [
                'since' => (int) $row->timedeleting,
                'error' => (string) ($row->deleteerror ?? ''),
                'pending' => isset($pending[(int) $row->id]),
            ];
        }
        foreach (array_keys($pending) as $id) {
            $states[$id] ??= ['since' => 0, 'error' => '', 'pending' => true];
        }

        return $states;
    }

    /**
     * The experiments waiting to be deleted.
     *
     * @return int[] Their ids.
     */
    public static function pending(): array {
        global $DB;

        $ids = [];
        $rows = $DB->get_records('task_adhoc', ['classname' => '\\' . self::class], '', 'id, customdata');
        foreach ($rows as $row) {
            $id = (int) (json_decode((string) $row->customdata, true)['experimentid'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }
}
