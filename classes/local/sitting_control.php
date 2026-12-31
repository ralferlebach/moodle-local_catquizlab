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
 * One sitting stopped and put back by a person, apart from its run and its experiment (Entwurf 01 of 30.12.2026).
 *
 * A stop takes one sitting out of the work and touches nothing else: its execution is fenced as a global stop fences it
 * (the worker learns it at its next heartbeat and takes other work), its engine attempt, its answers and its history stay,
 * and it is held until a person puts it back. It counts as held, not as failed: no try is used, and the circuit breaker does
 * not read it as the run failing. Put back, it goes on in the same engine attempt, and not before the end of the execution
 * that was fenced is known (global_control::settled(), asked by the claim).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class sitting_control {
    /** @var string The reason, in the sitting's history. */
    public const REASON = 'sitting_stopped';

    /** @var string What the sitting's error field says while it is stopped: the same in every language. */
    public const MARK = '[operator:stopped] ' . self::REASON;

    /** @var int Seconds a decision waits for a report about the sitting that is being taken in, and for a claim. */
    protected const WAIT = 10;

    /** @var int Seconds after which a sitting whose stopped execution has not been seen to end is asked about again. */
    public const ASK_AGAIN = 15;

    /**
     * Stop one sitting.
     *
     * @param int $attemptid The sitting.
     * @param int $userid Who decided.
     * @param string $note Why, in the person's words.
     * @param int|null $execution The execution that was shown; another one now is another state than the one decided about.
     *     Null: not asked.
     * @return array{ok: bool, reason: string, was: string} reason: '', gone, busy, over (nothing to stop any more) or
     *     changed-since-shown. was: queued or running.
     */
    public static function stop(int $attemptid, int $userid, string $note = '', ?int $execution = null): array {
        return self::alone($attemptid, static function (\stdClass $sitting) use ($note, $execution): array {
            global $DB;

            $running = (int) $sitting->status === attempt_scheduler::STATUS_RUNNING;
            if (!$running && (int) $sitting->status !== attempt_scheduler::STATUS_QUEUED) {
                return ['ok' => false, 'reason' => 'over', 'was' => ''];
            }
            if ($execution !== null && $execution !== ($running ? (int) $sitting->executionid : 0)) {
                return ['ok' => false, 'reason' => 'changed-since-shown', 'was' => ''];
            }
            $detail = get_string('history:sittingstopped', 'local_catquizlab', trim($note) === '' ? '–' : trim($note));
            if ($running) {
                $generation = (string) ($sitting->leaseowner === null ? '' : $DB->get_field(
                    'local_catquizlab_worker',
                    'generation',
                    ['workerid' => $sitting->leaseowner]
                ));
                attempt_history::record((int) $sitting->id, attempt_history::INTERRUPTED, [
                    'workerid' => $sitting->leaseowner, 'executionid' => (int) $sitting->executionid,
                    'reasoncode' => self::REASON, 'detail' => $detail,
                    'extra' => ['global' => ['seq' => 0, 'generation' => worker_registry::fingerprint($generation)]],
                ]);
            }
            $DB->update_record('local_catquizlab_attempt', (object) [
                'id' => $sitting->id, 'status' => attempt_scheduler::STATUS_FAILED, 'leaseowner' => null, 'leaseexpires' => 0,
                'nextruntime' => 0, 'lasterror' => self::MARK, 'timemodified' => time(),
            ]);
            attempt_history::record((int) $sitting->id, attempt_history::HELD, [
                'tryno' => (int) $sitting->tries, 'reasoncode' => self::REASON, 'detail' => $detail,
            ]);
            run_revision::bump_attempts((int) $sitting->id);

            return ['ok' => true, 'reason' => '', 'was' => $running ? 'running' : 'queued'];
        }, static function (\stdClass $sitting, string $was) use ($userid): void {
            self::said($sitting, $userid, 'stopped', $was);
            run_lifecycle::attempt_finished((int) $sitting->runid);
        });
    }

    /**
     * Put one failed or stopped sitting back in the queue, with its three tries.
     *
     * @param int $attemptid The sitting.
     * @param int $userid Who decided.
     * @return array{ok: bool, reason: string, was: string} reason: '', gone, busy, notfailed or a hold of all execution.
     */
    public static function requeue(int $attemptid, int $userid): array {
        return self::alone($attemptid, static function (\stdClass $sitting): array {
            global $DB;

            if ((int) $sitting->status !== attempt_scheduler::STATUS_FAILED) {
                return ['ok' => false, 'reason' => 'notfailed', 'was' => ''];
            }
            attempt_history::record((int) $sitting->id, attempt_history::REQUEUED, [
                'detail' => (string) $sitting->lasterror,
            ]);
            $DB->update_record('local_catquizlab_attempt', (object) [
                'id' => $sitting->id, 'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0, 'nextruntime' => 0,
                'lasterror' => null, 'leaseowner' => null, 'leaseexpires' => 0, 'timemodified' => time(),
            ]);
            run_revision::bump_attempts((int) $sitting->id);

            return ['ok' => true, 'reason' => '', 'was' => 'failed'];
        }, static function (\stdClass $sitting, string $was) use ($userid): void {
            self::said($sitting, $userid, 'requeued', $was);
            run_lifecycle::reopen_for_work((int) $sitting->runid);
        });
    }

    /**
     * Let a sitting wait whose stopped execution has not been seen to end, when it was stopped on its own: the claim that
     * found it goes on to the next one. After a global stop the line itself waits instead (#194).
     *
     * @param int $attemptid The sitting; the caller holds the claim lock.
     * @return bool Whether it was postponed.
     */
    public static function postpone(int $attemptid): bool {
        global $DB;

        $last = $DB->get_records_select(
            'local_catquizlab_attemptlog',
            'attemptid = :a AND outcome = :i',
            ['a' => $attemptid, 'i' => attempt_history::INTERRUPTED],
            'id DESC',
            'id, reasoncode',
            0,
            1
        );
        if ($last === [] || reset($last)->reasoncode !== self::REASON) {
            return false;
        }
        $DB->set_field('local_catquizlab_attempt', 'nextruntime', time() + self::ASK_AGAIN, ['id' => $attemptid]);
        run_revision::bump_attempts($attemptid);

        return true;
    }

    /**
     * Who decided what, in the site's log: the lab's own history holds no name.
     *
     * @param \stdClass $sitting The sitting as it was.
     * @param int $userid Who.
     * @param string $decision What: stopped or requeued.
     * @param string $was The state before it.
     * @return void
     */
    protected static function said(\stdClass $sitting, int $userid, string $decision, string $was): void {
        \local_catquizlab\event\sitting_controlled::create(['objectid' => (int) $sitting->id, 'userid' => $userid,
            'context' => \context_system::instance(), 'other' => ['decision' => $decision, 'was' => $was,
                'runid' => (int) $sitting->runid]])->trigger();
    }

    /**
     * Whether a sitting's error field says that a person stopped it.
     *
     * @param string|null $lasterror The field.
     * @return bool
     */
    public static function is_stopped(?string $lasterror): bool {
        return $lasterror === self::MARK;
    }

    /**
     * Decide about one sitting while nobody else does: neither a report about it nor a claim comes in between.
     *
     * @param int $attemptid The sitting.
     * @param \Closure $decide Given the sitting as it is under the locks.
     * @param \Closure $after What follows for its run, after the locks are free: the sitting as it was, and its state.
     * @return array{ok: bool, reason: string, was: string}
     */
    protected static function alone(int $attemptid, \Closure $decide, \Closure $after): array {
        global $DB;

        $sitting = null;
        // The sitting first, then the claim: the order of every other holder of both (#206).
        [$had, $done] = sitting_lock::run($attemptid, self::WAIT, static function () use ($DB, $attemptid, $decide, &$sitting) {
            $claim = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', self::WAIT);
            if (!$claim) {
                return null;
            }
            try {
                $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid]) ?: null;
                if ($sitting === null) {
                    return ['ok' => false, 'reason' => 'gone', 'was' => ''];
                }
                $transaction = $DB->start_delegated_transaction();
                $done = $decide($sitting);
                $transaction->allow_commit();

                return $done;
            } finally {
                $claim->release();
            }
        });
        if (!$had || $done === null) {
            return ['ok' => false, 'reason' => 'busy', 'was' => ''];
        }
        if ($done['ok']) {
            $after($sitting, $done['was']);
        }

        return $done;
    }
}
