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

namespace local_catquizlab\local;

/**
 * Putting the incomplete sittings of a run back: exactly those a person was shown and confirmed (#221), in packets (#219).
 *
 * Incomplete means failed, held on a lease that has run out, or waiting out a delay. assess() reads them, a packet's worth at a
 * time, and gives a fingerprint of the selection: each sitting with its state, its execution, its lease and its account.
 * accept() reads them again under the run's lock; only when the fingerprint is the same are they written down, one row each in
 * local_catquizlab_recovery. What is carried out goes by these rows alone, so a sitting that becomes due later is never added.
 *
 * Right before a sitting is changed it is read again: failed and delayed ones with their rows locked until the commit, one on a
 * lapsed lease under the sitting's own lock, as every other path that ends a sitting. One that is no longer as it was confirmed
 * stays as it is, and its row says so. Change, history and row are one commit: a packet that comes again finds them done.
 *
 * A lease that has run out is no proof that its worker has ended. Such a sitting is taken back only where the worker's process is
 * known to have ended; the others are left to the automatic recovery, and named.
 *
 * @package    local_catquizlab
 * @copyright  2027 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class incomplete_recovery implements chain_work {
    /** @var string The mass work (mass_chain). */
    public const PHASE = 'requeue_incomplete';

    /** @var string Confirmed, and not carried out yet. */
    public const APPROVED = 'approved';

    /** @var string Its sitting was changed; the outcome says how. */
    public const CHANGED = 'changed';

    /** @var string Its sitting was left as it is; the outcome says why. */
    public const LEFT = 'left';

    /** @var string A failed sitting, back in the queue. */
    public const REQUEUED = 'requeued';

    /** @var string A sitting of a worker that has ended, back in the queue. */
    public const RELEASED = 'released';

    /** @var string A delayed sitting, due at once. */
    public const HURRIED = 'hurried';

    /** @var string The engine had it complete: collected instead of played again. */
    public const COLLECTED = 'collected';

    /** @var string Left: another state, execution, lease or account than was confirmed. */
    public const OTHER = 'other';

    /** @var string Left: the run was stopped. */
    public const STOPPED = 'stopped';

    /** @var string Left: somebody else is ending it at this moment. */
    public const BUSY = 'busy';

    /** @var string Left: nobody has seen its worker's process end. */
    public const UNPROVEN = 'unproven';

    /** @var string Not offered: put back again and again, and failed each time. */
    public const FUTILE = 'futile';

    /** @var string Not offered: confirmed already, and waiting for its packet. */
    public const WAITING = 'waiting';

    /** @var string Not offered: more than one confirmation takes. */
    public const BEYOND = 'beyond';

    /** @var int Sittings per packet. */
    public const LIMIT = 500;

    /** @var int The most sittings of one confirmation: the largest run planned so far. */
    public const MOST = 2500;

    /** @var int Seconds a confirmation waits for another one of the same run. */
    protected const WAIT = 5;

    /** @var callable|null Tests: called with a step's name (shown, read, held) and what it is about. */
    public static $step = null;

    /**
     * How a packet is worked: with commits and locks of its own.
     *
     * @param string $phase The phase.
     * @return array{limit: int, atomic: bool, share: string, held: bool}
     */
    public static function terms(string $phase): array {
        return ['limit' => self::LIMIT, 'atomic' => false, 'share' => work_budget::BULK, 'held' => true];
    }

    /**
     * What a confirmation would reach now, and the fingerprint of it. Reads only, LIMIT sittings at a time.
     *
     * @param int $runid The run.
     * @param callable|null $take Given each set of sittings that would be put back.
     * @return array{eligible: int, first: int[], causes: array<string, int>, left: array<string, int>, fingerprint: string}
     */
    public static function assess(int $runid, ?callable $take = null): array {
        global $DB;

        $out = ['eligible' => 0, 'first' => [], 'causes' => [], 'left' => []];
        $hash = hash_init('sha256');
        $lastid = 0;
        $now = time();
        $most = self::MOST;
        // What is confirmed already, read before the sittings are. The other way round a packet that was done in between had its
        // sittings read as they stood before it and no longer as waiting: the same selection was confirmed once more, and the
        // second person was told that it was taken, although all of it was done (#221).
        $waiting = array_flip($DB->get_fieldset_select(
            'local_catquizlab_recovery',
            'attemptid',
            'runid = ? AND state = ?',
            [$runid, self::APPROVED]
        ));
        do {
            $rows = self::candidates($runid, $now, $lastid, self::LIMIT);
            self::step('looked', $runid);
            $more = count($rows) === self::LIMIT;
            $lastid = $rows === [] ? $lastid : array_key_last($rows);
            $before = $out['eligible'];
            $offered = [];
            foreach (self::classified($rows, $waiting) as $row) {
                if ($row->why === '' && $before + count($offered) >= $most) {
                    $row->why = self::BEYOND;
                }
                if ($row->why !== '') {
                    $out['left'][$row->why] = ($out['left'][$row->why] ?? 0) + 1;
                    hash_update($hash, $row->id . ':' . $row->why . "\n");
                    continue;
                }
                hash_update($hash, $row->id . ':' . $row->mark . "\n");
                if (count($out['first']) < 20) {
                    $out['first'][] = (int) $row->id;
                }
                $cause = self::cause($row);
                $out['causes'][$cause] = ($out['causes'][$cause] ?? 0) + 1;
                $offered[] = $row;
            }
            $out['eligible'] = $before + count($offered);
            if ($take !== null && $offered !== []) {
                $take($offered);
            }
        } while ($more && $out['eligible'] < $most);
        if ($more) {
            // Counted, not read: they are for the next confirmation.
            [$where, $params] = self::incomplete_sql($runid, $now);
            $rest = $DB->count_records_sql("SELECT COUNT(1) FROM {local_catquizlab_attempt} a WHERE {$where} AND a.id > :lastid", [
                'lastid' => $lastid] + $params);
            if ($rest > 0) {
                $out['left'][self::BEYOND] = ($out['left'][self::BEYOND] ?? 0) + $rest;
            }
        }
        ksort($out['left']);
        $out['fingerprint'] = hash_final($hash);

        return $out;
    }

    /**
     * Carry a confirmation out: for exactly what was shown, or not at all.
     *
     * Two confirmations of a run come after each other. Sent twice, the same one (batch) changes nothing and is answered with
     * what it did.
     *
     * @param int $runid The run.
     * @param callable $isshown Given what there is now (assess()): whether it is what the person was shown.
     * @param string $batch The confirmation's own token.
     * @param int $userid Who confirms.
     * @return array{ok: bool, reason: string, batch: string}
     */
    public static function accept(int $runid, callable $isshown, string $batch, int $userid): array {
        global $DB;

        $answer = static fn(string $why, bool $ok = false): array => ['ok' => $ok, 'reason' => $why, 'batch' => $batch];
        if (!preg_match('/^[A-Za-z0-9]{20}$/', $batch)) {
            return $answer('no-batch');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_recovery')->get_lock('r' . $runid, self::WAIT);
        if (!$lock) {
            return $answer('busy');
        }
        try {
            $had = $DB->get_records('local_catquizlab_recovery', ['batch' => $batch], '', 'id, runid, userid', 0, 1);
            if ($had !== []) {
                $had = reset($had);

                return (int) $had->runid === $runid && (int) $had->userid === $userid ? $answer('already', true)
                    : $answer('no-batch');
            }
            if (!global_control::allows_new_work()) {
                return $answer(global_control::hold_reason());
            }
            $approved = [];
            $now = self::assess($runid, static function (array $rows) use (&$approved, $batch, $userid): void {
                foreach ($rows as $row) {
                    $approved[] = (object) ['runid' => (int) $row->runid, 'attemptid' => (int) $row->id, 'batch' => $batch,
                        'userid' => $userid, 'oldstatus' => (int) $row->status, 'oldexecutionid' => (int) $row->executionid,
                        'oldleaseexpires' => (int) $row->leaseexpires, 'mark' => $row->mark, 'state' => self::APPROVED,
                        'outcome' => '', 'timecreated' => time(), 'timedone' => 0];
                }
            });
            if (!$isshown($now) || $approved === []) {
                return $answer('changed');
            }
            self::step('shown', $runid);
            $transaction = $DB->start_delegated_transaction();
            try {
                foreach (array_chunk($approved, self::LIMIT) as $chunk) {
                    $DB->insert_records('local_catquizlab_recovery', $chunk);
                }
                // One chain per run: it takes over what an earlier confirmation still has open.
                $chain = mass_chain::begin(self::PHASE, 'run:' . $runid, $batch, [], $runid, $DB->count_records(
                    'local_catquizlab_recovery',
                    ['runid' => $runid, 'state' => self::APPROVED]
                ), 'sittings', false);
                // The fence last, as everywhere: a stop that came in between takes all of it back.
                $hold = global_control::admit();
                if ($hold !== '') {
                    throw new \moodle_exception('recovery:held', 'local_catquizlab', '', $hold, $hold);
                }
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                try {
                    $transaction->rollback($e);
                } catch (\Throwable $e) {
                    if ($e instanceof \moodle_exception && $e->errorcode === 'recovery:held') {
                        return $answer((string) $e->debuginfo);
                    }
                    throw $e;
                }
                throw $e;
            }
        } finally {
            $lock->release();
        }
        // The first packet here and now: what fits into one is done when the page comes back, and its task finds nothing.
        mass_chain::work((int) $chain->id, (int) $chain->packet);

        return $answer('', true);
    }

    /**
     * What became of a confirmation, or of everything confirmed for a run since a time.
     *
     * @param int $runid The run.
     * @param string $batch The confirmation; '' for the last one.
     * @return array{changed: array<string, int>, left: array<string, int>, waiting: int, when: int}|null Null where there is none.
     */
    public static function outcome(int $runid, string $batch = ''): ?array {
        global $DB;

        if ($batch === '') {
            $last = $DB->get_records('local_catquizlab_recovery', ['runid' => $runid], 'id DESC', 'id, batch', 0, 1);
            $batch = (string) (reset($last)->batch ?? '');
        }
        $rows = $batch === '' ? [] : $DB->get_recordset_sql(
            'SELECT state, outcome, COUNT(1) AS n, MIN(timecreated) AS since
               FROM {local_catquizlab_recovery}
              WHERE runid = ? AND batch = ?
           GROUP BY state, outcome
           ORDER BY state, outcome',
            [$runid, $batch]
        );
        $done = [self::CHANGED => [], self::LEFT => []];
        [$waiting, $when] = [0, 0];
        foreach ($rows as $row) {
            $when = (int) $row->since;
            if ($row->state === self::APPROVED) {
                $waiting += (int) $row->n;
            } else {
                $done[(string) $row->state][(string) $row->outcome] = (int) $row->n;
            }
        }
        if ($rows instanceof \moodle_recordset) {
            $rows->close();
        }

        return $when === 0 ? null
            : ['changed' => $done[self::CHANGED], 'left' => $done[self::LEFT], 'waiting' => $waiting, 'when' => $when];
    }

    /**
     * The same in words: what was changed, what was left and why, what still waits.
     *
     * @param mixed[] $outcome As outcome() gives it: changed, left, waiting, when.
     * @return string
     */
    public static function in_words(array $outcome): string {
        $said = [];
        foreach ($outcome['changed'] as $how => $n) {
            $said[] = get_string('recovery:changed_' . $how, 'local_catquizlab', $n);
        }
        if ($said === []) {
            $said[] = get_string('recovery:nothing', 'local_catquizlab');
        }
        foreach ($outcome['left'] as $why => $n) {
            $said[] = get_string('recovery:left', 'local_catquizlab', (object) ['n' => $n, 'why' => self::why($why)]);
        }
        if ($outcome['waiting'] > 0) {
            $said[] = get_string('recovery:waiting', 'local_catquizlab', $outcome['waiting']);
        }

        return implode(' ', $said);
    }

    /**
     * Why a sitting is not put back, in words.
     *
     * @param string $why One of the reasons above.
     * @return string
     */
    public static function why(string $why): string {
        return get_string('recovery:why_' . $why, 'local_catquizlab', $why === self::BEYOND ? self::MOST
            : run_lifecycle::MAX_FUTILE_RETRIES);
    }

    /**
     * Whether a run has confirmed sittings that are not back in the queue yet: it is not over.
     *
     * @param int $runid The run.
     * @return bool
     */
    public static function waiting(int $runid): bool {
        global $DB;

        return $DB->record_exists('local_catquizlab_recovery', ['runid' => $runid, 'state' => self::APPROVED]);
    }

    /**
     * Do the next packet: the run's confirmed sittings after the cursor.
     *
     * @param \stdClass $chain The chain.
     * @param int $limit The most sittings.
     * @return array{lastid: int, done: int, more: bool}
     */
    public static function packet(\stdClass $chain, int $limit): array {
        global $DB;

        $runid = (int) $chain->runid;
        $rows = $DB->get_records_select(
            'local_catquizlab_recovery',
            'runid = :runid AND id > :lastid AND state = :approved',
            ['runid' => $runid, 'lastid' => (int) $chain->lastid, 'approved' => self::APPROVED],
            'id',
            '*',
            0,
            $limit
        );
        self::step('read', $runid);
        $lastid = (int) $chain->lastid;
        $more = count($rows) === $limit;
        $held = array_filter($rows, static fn(\stdClass $r): bool => (int) $r->oldstatus === attempt_scheduler::STATUS_RUNNING);
        if (!global_control::allows_new_work()) {
            // The next packet waits until the pause is over, and begins with the same sittings.
            return ['lastid' => $lastid, 'done' => 0, 'more' => true];
        }
        $go = self::put_back($runid, array_diff_key($rows, $held));
        foreach ($go ? $held : [] as $row) {
            $go = $go && self::take_back($row);
        }
        if (!$go) {
            return ['lastid' => $lastid, 'done' => 0, 'more' => true];
        }
        $lastid = $rows === [] ? $lastid : (int) array_key_last($rows);
        // By what is left, so that those an earlier try of this packet has done already are counted too.
        $left = $DB->count_records('local_catquizlab_recovery', ['runid' => $runid, 'state' => self::APPROVED]);

        return ['lastid' => $lastid, 'done' => max(0, (int) $chain->total - $left - (int) $chain->done), 'more' => $more];
    }

    /**
     * Whether no confirmed sitting was left behind the cursor.
     *
     * @param \stdClass $chain The chain.
     * @return string
     */
    public static function verify(\stdClass $chain): string {
        global $DB;

        $left = $DB->count_records_select(
            'local_catquizlab_recovery',
            'runid = ? AND state = ? AND id <= ?',
            [(int) $chain->runid, self::APPROVED, (int) $chain->lastid]
        );

        return $left > 0 ? $left . ' confirmed sittings left' : '';
    }

    /**
     * After the last packet: the run's own record of it, and its end where nothing of it is open any more.
     *
     * @param \stdClass $chain The chain.
     * @return void
     */
    public static function finished(\stdClass $chain): void {
        $done = self::outcome((int) $chain->runid, (string) $chain->generation);
        if ($done !== null) {
            run_log::record((int) $chain->runid, run_log::RUN_RESUMED, $done['changed'] + ['left' => $done['left']]);
        }
        run_lifecycle::attempt_finished((int) $chain->runid);
    }

    /**
     * Failed and delayed sittings: back in the queue, or due at once. One commit for all of them.
     *
     * @param int $runid The run.
     * @param \stdClass[] $rows The confirmed rows, by id.
     * @return bool False where all execution was halted meanwhile: nothing was done.
     */
    protected static function put_back(int $runid, array $rows): bool {
        global $DB;

        if ($rows === []) {
            return true;
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            // Held from here to the commit: the site's fence, the run, the confirmed rows, the sittings. What is read is changed.
            if (global_control::admit() !== '') {
                $transaction->allow_commit();

                return false;
            }
            $held = self::for_update();
            $stopped = self::is_stopped($runid, $held);
            [$insql, $params] = $DB->get_in_or_equal(array_keys($rows), SQL_PARAMS_NAMED, 'row');
            $still = $DB->get_fieldset_sql(
                "SELECT id FROM {local_catquizlab_recovery} WHERE id {$insql} AND state = :approved ORDER BY id{$held}",
                $params + ['approved' => self::APPROVED]
            );
            $rows = array_intersect_key($rows, array_flip($still));
            if ($rows !== []) {
                [$insql, $params] = $DB->get_in_or_equal(
                    array_map(static fn(\stdClass $r): int => (int) $r->attemptid, $rows),
                    SQL_PARAMS_NAMED,
                    'sitting'
                );
                $DB->get_fieldset_sql("SELECT id FROM {local_catquizlab_attempt} WHERE id {$insql} ORDER BY id{$held}", $params);
                self::step('held', $runid);
                $sittings = self::sittings("a.id {$insql}", $params);
                $of = [];
                foreach ($rows as $row) {
                    $sitting = $sittings[(int) $row->attemptid] ?? null;
                    $of[match (true) {
                        $stopped => self::STOPPED,
                        $sitting === null || (int) $sitting->runid !== $runid || $sitting->mark !== $row->mark => self::OTHER,
                        (int) $sitting->status === attempt_scheduler::STATUS_FAILED => self::REQUEUED,
                        default => self::HURRIED,
                    }][(int) $row->id] = (int) $row->attemptid;
                }
                foreach ($of as $outcome => $ids) {
                    self::change($outcome, array_intersect_key($sittings, array_flip($ids)));
                    self::done(array_keys($ids), $outcome);
                }
                if (isset($of[self::REQUEUED]) || isset($of[self::HURRIED])) {
                    run_revision::bump($runid);
                    run_lifecycle::reopen_for_work($runid);
                }
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        return true;
    }

    /**
     * Write the change of failed or delayed sittings, with a history line each.
     *
     * @param string $outcome REQUEUED or HURRIED; anything else changes nothing.
     * @param \stdClass[] $sittings The sittings as they are.
     * @return void
     */
    protected static function change(string $outcome, array $sittings): void {
        global $DB;

        if (!in_array($outcome, [self::REQUEUED, self::HURRIED], true)) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($sittings), SQL_PARAMS_NAMED, 'sitting');
        if ($outcome === self::HURRIED) {
            $DB->execute("UPDATE {local_catquizlab_attempt} SET nextruntime = 0 WHERE id {$insql}", $params);

            return;
        }
        $DB->execute(
            "UPDATE {local_catquizlab_attempt}
                SET status = :queued, tries = 0, nextruntime = 0, lasterror = NULL, leaseowner = NULL, leaseexpires = 0,
                    timemodified = :now
              WHERE id {$insql}",
            $params + ['queued' => attempt_scheduler::STATUS_QUEUED, 'now' => time()]
        );
        attempt_history::record_rows($sittings, attempt_history::REQUEUED, null, null);
    }

    /**
     * A sitting whose lease has run out and whose worker has ended: under its lock, as its report and its heartbeat would be.
     *
     * @param \stdClass $row The confirmed row.
     * @return bool False where all execution was halted meanwhile: nothing was done.
     */
    protected static function take_back(\stdClass $row): bool {
        $id = (int) $row->attemptid;
        [$had, $went] = sitting_lock::run($id, 0, static function () use ($row, $id): bool {
            global $DB;

            if ($DB->get_field('local_catquizlab_recovery', 'state', ['id' => $row->id]) !== self::APPROVED) {
                return true;
            }
            self::step('held', $id);
            $sitting = self::sittings('a.id = :id', ['id' => $id])[$id] ?? null;
            if ($sitting === null) {
                self::done([(int) $row->id], self::OTHER);

                return true;
            }
            $why = match (true) {
                (int) $sitting->runid !== (int) $row->runid || $sitting->mark !== $row->mark
                    || !lease_fence::lapsed($sitting) => self::OTHER,
                self::is_stopped((int) $row->runid) => self::STOPPED,
                !in_array($id, self::proven([$sitting]), true) => self::UNPROVEN,
                default => '',
            };
            if ($why !== '' || attempt_scheduler::collect_ended($sitting, \local_catquizlab\external\sitting_state::state($id))) {
                self::done([(int) $row->id], $why !== '' ? $why : self::COLLECTED);

                return true;
            }

            return self::release($row, $sitting);
        });
        if (!$had) {
            // Its report or its heartbeat is being dealt with: whatever comes of that, it is another sitting then.
            self::done([(int) $row->id], self::BUSY);
        }

        return !$had || $went;
    }

    /**
     * Put a sitting of an ended worker back, with the sitting's lock held: one commit with its history and its row.
     *
     * @param \stdClass $row The confirmed row.
     * @param \stdClass $sitting The sitting as it is.
     * @return bool False where all execution was halted meanwhile.
     */
    protected static function release(\stdClass $row, \stdClass $sitting): bool {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $go = global_control::admit() === '';
            if ($go && self::is_stopped((int) $row->runid, self::for_update())) {
                self::done([(int) $row->id], self::STOPPED);
            } else if ($go) {
                attempt_scheduler::record_lost_execution(
                    (int) $sitting->id,
                    (int) $sitting->tries,
                    (string) $sitting->leaseowner,
                    attempt_scheduler::WORKER_GONE
                );
                attempt_history::record((int) $sitting->id, attempt_history::REQUEUED, [
                    'detail' => get_string('attempt:leaseexpired', 'local_catquizlab')]);
                $DB->update_record('local_catquizlab_attempt', (object) ['id' => $sitting->id,
                    'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0, 'nextruntime' => 0, 'lasterror' => null,
                    'leaseowner' => null, 'leaseexpires' => 0, 'timemodified' => time()]);
                self::done([(int) $row->id], self::RELEASED);
                run_revision::bump((int) $row->runid);
                run_lifecycle::reopen_for_work((int) $row->runid);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
            throw $e;
        }

        return $go;
    }

    /**
     * Write down what became of confirmed rows, once.
     *
     * @param int[] $ids The rows.
     * @param string $outcome The outcome.
     * @return void
     */
    protected static function done(array $ids, string $outcome): void {
        global $DB;

        $changed = in_array($outcome, [self::REQUEUED, self::RELEASED, self::HURRIED, self::COLLECTED], true);
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'row');
        $DB->execute(
            "UPDATE {local_catquizlab_recovery} SET state = :state, outcome = :outcome, timedone = :now
              WHERE id {$insql} AND COALESCE(state, '') = :approved",
            $params + ['state' => $changed ? self::CHANGED : self::LEFT, 'outcome' => $outcome, 'now' => time(),
                'approved' => self::APPROVED]
        );
    }

    /**
     * What makes a sitting incomplete.
     *
     * @param int $runid The run.
     * @param int $now The clock.
     * @return array{0: string, 1: array<string, int>}
     */
    protected static function incomplete_sql(int $runid, int $now): array {
        return ['a.runid = :runid AND (a.status = :failed
                OR (a.status = :running AND a.leaseexpires > 0 AND a.leaseexpires < :now1)
                OR (a.status = :queued AND a.nextruntime > :now2))', ['runid' => $runid,
            'failed' => attempt_scheduler::STATUS_FAILED, 'running' => attempt_scheduler::STATUS_RUNNING,
            'queued' => attempt_scheduler::STATUS_QUEUED, 'now1' => $now, 'now2' => $now]];
    }

    /**
     * The next incomplete sittings of a run.
     *
     * @param int $runid The run.
     * @param int $now The clock.
     * @param int $lastid After this one.
     * @param int $limit The most.
     * @return array<int, \stdClass>
     */
    protected static function candidates(int $runid, int $now, int $lastid, int $limit): array {
        [$where, $params] = self::incomplete_sql($runid, $now);

        return self::sittings("{$where} AND a.id > :lastid", $params + ['lastid' => $lastid], $limit);
    }

    /**
     * Sittings with the mark of how they stand.
     *
     * @param string $where The condition, on a.
     * @param mixed[] $params Its values.
     * @param int $limit The most, or 0.
     * @return array<int, \stdClass>
     */
    protected static function sittings(string $where, array $params, int $limit = 0): array {
        global $DB;

        $rows = $DB->get_records_sql(
            "SELECT a.id, a.runid, a.status, a.tries, a.executionid, a.leaseowner, a.leaseexpires, a.nextruntime, a.lasterror,
                    a.engineattemptid, a.timemodified, p.moodleuserid
               FROM {local_catquizlab_attempt} a
          LEFT JOIN {local_catquizlab_person} p ON p.id = a.personid
              WHERE {$where}
           ORDER BY a.id",
            $params,
            0,
            $limit
        );
        foreach ($rows as $row) {
            // As long as the column takes: it tells states apart, and keeps nothing secret.
            $row->mark = substr(hash('sha256', (string) json_encode([(int) $row->status, (int) $row->tries, (int) $row->executionid,
                (string) $row->leaseowner, (int) $row->leaseexpires, (int) $row->nextruntime, (string) $row->lasterror,
                (int) $row->engineattemptid, (int) $row->timemodified, (int) $row->moodleuserid])), 0, 40);
        }

        return $rows;
    }

    /**
     * Sittings, each with why it is not offered ('' where it is). Two reads, however many they are.
     *
     * @param \stdClass[] $rows The sittings of one run, by id.
     * @param int[] $waiting The run's sittings that were confirmed already when these were read, as keys.
     * @return array<int, \stdClass>
     */
    protected static function classified(array $rows, array $waiting): array {
        if ($rows === []) {
            return [];
        }
        $stopped = self::is_stopped((int) reset($rows)->runid);
        $over = array_filter($rows, static fn(\stdClass $r): bool => (int) $r->status !== attempt_scheduler::STATUS_QUEUED);
        $futile = attempt_history::futile_retries_of(array_keys($over));
        $proven = self::proven($rows);
        foreach ($rows as $id => $row) {
            $row->why = match (true) {
                isset($waiting[$id]) => self::WAITING,
                $stopped => self::STOPPED,
                ($futile[$id] ?? 0) >= run_lifecycle::MAX_FUTILE_RETRIES => self::FUTILE,
                (int) $row->status === attempt_scheduler::STATUS_RUNNING && !in_array($id, $proven, true) => self::UNPROVEN,
                default => '',
            };
        }

        return $rows;
    }

    /**
     * The sittings among these whose execution has ended for certain.
     *
     * The registry has one row per worker, of the process that runs under its name now. It tells of an execution only if that
     * process is the one that began it, and it has ended: it said so, or its process was found gone on its own host.
     *
     * @param \stdClass[] $sittings The sittings.
     * @return int[] Their ids.
     */
    protected static function proven(array $sittings): array {
        global $DB;

        $running = array_filter($sittings, static fn(\stdClass $s): bool => (string) $s->leaseowner !== ''
            && (int) $s->executionid > 0 && (int) $s->status === attempt_scheduler::STATUS_RUNNING);
        if ($running === []) {
            return [];
        }
        $workers = [];
        foreach (
            $DB->get_records_list('local_catquizlab_worker', 'workerid', array_unique(array_map(
                static fn(\stdClass $s): string => (string) $s->leaseowner,
                $running
            )), '', 'id, workerid, status, workerstate, pid, hostname, timestarted') as $worker
        ) {
            $workers[(string) $worker->workerid] = $worker;
        }
        $begun = $DB->get_records_list('local_catquizlab_attemptlog', 'id', array_map(
            static fn(\stdClass $s): int => (int) $s->executionid,
            $running
        ), '', 'id, workerid, timecreated');
        $out = [];
        foreach ($running as $sitting) {
            $worker = $workers[(string) $sitting->leaseowner] ?? null;
            $execution = $begun[(int) $sitting->executionid] ?? null;
            if (
                $worker !== null && $execution !== null && (string) $execution->workerid === (string) $worker->workerid
                && (int) $worker->timestarted <= (int) $execution->timecreated && worker_registry::is_over($worker)
            ) {
                $out[] = (int) $sitting->id;
            }
        }

        return $out;
    }

    /**
     * Whether a run was stopped.
     *
     * @param int $runid The run.
     * @param string $held for_update() to have it stay as it is until the commit.
     * @return bool
     */
    protected static function is_stopped(int $runid, string $held = ''): bool {
        global $DB;

        return (int) $DB->get_field_sql("SELECT status FROM {local_catquizlab_run} WHERE id = ?{$held}", [$runid])
            === registry::STATUS_CANCELLED;
    }

    /**
     * What keeps the rows a statement reads from being changed by anybody else until the commit.
     *
     * @return string
     */
    protected static function for_update(): string {
        global $DB;

        return in_array($DB->get_dbfamily(), ['postgres', 'mysql'], true) ? ' FOR UPDATE' : '';
    }

    /**
     * Why a sitting is incomplete.
     *
     * @param \stdClass $row The sitting.
     * @return string
     */
    protected static function cause(\stdClass $row): string {
        return match ((int) $row->status) {
            attempt_scheduler::STATUS_QUEUED => get_string('repair:cause_delay', 'local_catquizlab'),
            attempt_scheduler::STATUS_RUNNING => get_string('attempt:leaseexpired', 'local_catquizlab'),
            default => repair_plan::cause_of($row->lasterror),
        };
    }

    /**
     * Tell a test where the work has come to.
     *
     * @param string $name The step.
     * @param int $about The run or the sitting.
     * @return void
     */
    protected static function step(string $name, int $about): void {
        if (self::$step !== null) {
            (self::$step)($name, $about);
        }
    }
}
