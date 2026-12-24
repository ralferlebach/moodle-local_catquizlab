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
 * Engine attempts without a question usage: an inventory, read only (#178, re-audit 27.11.2026).
 *
 * When the CAT selection fails before item one, mod_adaptivequiz leaves its attempt row behind: inprogress, uniqueid 0.
 * Until 0.7.84 this class deleted every such row of the lab's persons, from the pipeline tick (scheduled and ad hoc)
 * and from the operations page. But a regular start passes through the same state: the host writes its attempt with
 * uniqueid 0 (attempt.php of the pinned host, 529–545), and only later saves the question usage and links it
 * (cat_session.php 294–298). A tick between the two deleted a live attempt — CLARA, run 120, sitting 46856: the CAT
 * attempt 27988 and the usage 27579 of host attempt 29477 stayed, the host attempt was gone, the worker found a usage of
 * nobody's attempt (foreign-usage) and the sitting was held. Selecting by uniqueid 0 and deleting by id, without an age,
 * a lease, the sitting, a second look or the engine's lock, cannot tell a dead start from a live one.
 *
 * So nothing is deleted any more by the lab itself. What remains is the inventory: each such attempt with whose it is
 * (person, run, activity), whether a sitting of that person is being played on that activity now (a start in progress),
 * its age — and the decision, which is always "kept". A clean-up can come back only with the engine's own lifecycle
 * contract (the host closing or rolling back a start that failed, mod_adaptivequiz #27) and an official deletion over
 * every table involved. Since 0.7.95 (mod_adaptivequiz #27, 2026120200) the host has that contract:
 * abort_failed_starts() hands the attempts of no sitting being played to lifecycle::abort_initialization(), which
 * removes only a start whose first binding failed for a technical reason and keeps every other one.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class engine_hygiene {
    /** @var string Decision: kept — nothing is deleted (#178). */
    public const KEPT = 'kept';

    /** @var string A sitting of the person is being played on this activity: a start in progress. */
    public const INITIALISING = 'initialising';

    /** @var string No sitting of the person is being played on this activity: a start that may have failed. */
    public const NOT_PLAYED = 'not-played';

    /**
     * Count the engine attempts without a question usage of the lab's persons.
     *
     * @return int
     */
    public static function count_empty_attempts(): int {
        global $DB;

        if (!self::table_available()) {
            return 0;
        }

        return (int) $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {adaptivequiz_attempt} aa
              WHERE aa.uniqueid = 0 AND aa.attemptstate = 'inprogress'
                    AND EXISTS (SELECT 1 FROM {local_catquizlab_person} p WHERE p.moodleuserid = aa.userid)"
        );
    }

    /**
     * The inventory: every such attempt, whose it is, whether a start is in progress, and the decision (kept).
     *
     * @param int $limit How many to list (the counts are of all).
     * @param int|null $now The clock.
     * @return array{count: int, initialising: int, notplayed: int, rows: array<array<mixed>>, decision: string}
     */
    public static function inventory(int $limit = 50, ?int $now = null): array {
        global $DB;

        $now = $now ?? time();
        $out = ['count' => 0, 'initialising' => 0, 'notplayed' => 0, 'rows' => [], 'decision' => self::KEPT];
        if (!self::table_available()) {
            return $out;
        }
        // One statement for all of them, with whether a sitting of the account on that activity is being played; the
        // sittings themselves only for those listed (no query per attempt beyond the limit). Listed first: the starts
        // being played, then the newest — rows left long ago (foreign, kept) must not keep a new start out of the
        // limit, which is what an oldest-first list did once twenty such rows lay about (#178, 03.12.2026).
        $rows = $DB->get_recordset_sql(
            "SELECT aa.id, aa.userid, aa.instance, aa.timecreated,
                    CASE WHEN EXISTS (SELECT 1
                                        FROM {local_catquizlab_attempt} a
                                        JOIN {local_catquizlab_person} p ON p.id = a.personid
                                        JOIN {local_catquizlab_run} r ON r.id = a.runid
                                        JOIN {course_modules} cm ON cm.id = r.testcmid
                                       WHERE p.moodleuserid = aa.userid AND cm.instance = aa.instance
                                             AND a.status = :running)
                         THEN 1 ELSE 0 END AS playing
               FROM {adaptivequiz_attempt} aa
              WHERE aa.uniqueid = 0 AND aa.attemptstate = 'inprogress'
                    AND EXISTS (SELECT 1 FROM {local_catquizlab_person} p WHERE p.moodleuserid = aa.userid)
           ORDER BY playing DESC, aa.id DESC",
            ['running' => attempt_scheduler::STATUS_RUNNING]
        );
        foreach ($rows as $row) {
            $state = (int) $row->playing === 1 ? self::INITIALISING : self::NOT_PLAYED;
            $out['count']++;
            $out[$state === self::INITIALISING ? 'initialising' : 'notplayed']++;
            if (count($out['rows']) >= $limit) {
                continue;
            }
            // Whose: the sittings of this account on runs whose activity is this instance.
            $sittings = $DB->get_records_sql(
                "SELECT a.id, a.runid, a.status, a.executionid
                   FROM {local_catquizlab_attempt} a
                   JOIN {local_catquizlab_person} p ON p.id = a.personid
                   JOIN {local_catquizlab_run} r ON r.id = a.runid
                   JOIN {course_modules} cm ON cm.id = r.testcmid
                  WHERE p.moodleuserid = :userid AND cm.instance = :instance",
                ['userid' => (int) $row->userid, 'instance' => (int) $row->instance]
            );
            $playing = array_filter($sittings, static fn($s): bool => (int) $s->status === attempt_scheduler::STATUS_RUNNING);
            $owner = self::owner((int) $row->userid, (int) $row->instance);
            $out['rows'][] = [
                'attemptid' => (int) $row->id,
                'userid' => (int) $row->userid,
                'instance' => (int) $row->instance,
                // The generation read here: handed over as it is, never read again in its place (#178 AK02/03).
                'timecreated' => (int) $row->timecreated,
                'owner' => $owner,
                'sittings' => array_map('intval', array_keys($sittings)),
                'playing' => array_map('intval', array_keys($playing)),
                'runs' => array_values(array_unique(array_map(static fn($s): int => (int) $s->runid, $sittings))),
                'executions' => array_values(array_map(static fn($s): int => (int) $s->executionid, $playing)),
                'state' => $state,
                'ageseconds' => $now - (int) $row->timecreated,
                'decision' => self::KEPT,
            ];
        }
        $rows->close();

        return $out;
    }

    /**
     * The hygiene's decision as a lifecycle event of the sittings it concerns (#176 AK06, #178 AK06): once per sitting
     * being played and engine attempt without a question usage, "kept", with the attempt, its state and age. A start in
     * progress reads as such in the sitting's history; nothing is written twice, and nothing for an attempt of no
     * sitting being played (said in the task's output and the debug trace instead).
     *
     * Two ticks at once (the scheduled and an ad hoc one, R2-P0-2 T4) record each decision once: the check and the write
     * happen under one lock; a tick that cannot have it within a few seconds leaves the recording to the one that has.
     *
     * @param mixed[] $inventory From inventory().
     * @return int History rows written.
     */
    public static function record_decisions(array $inventory): int {
        global $DB;

        if ($inventory['rows'] === []) {
            return 0;
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_hygiene')->get_lock('decisions', 30);
        if (!$lock) {
            return 0;
        }
        try {
            return self::record_decisions_locked($inventory);
        } finally {
            $lock->release();
        }
    }

    /**
     * record_decisions() with its lock held.
     *
     * @param mixed[] $inventory From inventory().
     * @return int History rows written.
     */
    protected static function record_decisions_locked(array $inventory): int {
        global $DB;

        $written = 0;
        foreach ($inventory['rows'] as $row) {
            foreach ($row['playing'] ?? [] as $sittingid) {
                if (
                    $DB->record_exists('local_catquizlab_attemptlog', ['attemptid' => $sittingid,
                        'outcome' => attempt_history::HYGIENE_KEPT, 'engineattemptid' => $row['attemptid']])
                ) {
                    continue;
                }
                $written += attempt_history::record($sittingid, attempt_history::HYGIENE_KEPT, [
                    'engineattemptid' => $row['attemptid'],
                    'reasoncode' => 'hygiene_kept_' . $row['state'],
                    'detail' => "engine attempt {$row['attemptid']} without a question usage, {$row['ageseconds']} s old: "
                        . 'kept (a start in progress has this shape)',
                    'extra' => ['hygiene' => ['engineattemptid' => $row['attemptid'], 'state' => $row['state'],
                        'ageseconds' => $row['ageseconds'], 'decision' => $row['decision']]],
                ]) > 0 ? 1 : 0;
            }
        }

        return $written;
    }

    /** @var string Decision: removed by the host's own lifecycle API (mod_adaptivequiz #27, #178). */
    public const ABORTED = 'aborted';

    /** @var string Not handed over: no lab person of a run on this activity has the attempt's account. */
    public const SKIP_FOREIGN = 'foreign';

    /** @var string Not handed over: more than one lab person or run could own the attempt. */
    public const SKIP_AMBIGUOUS = 'ambiguous';

    /** @var string Not handed over: the owning person has no sitting in its run. */
    public const SKIP_NO_SITTING = 'nositting';

    /** @var string Not handed over: a sitting of the owner is being played, claimed, leased or bound to the attempt. */
    public const SKIP_ACTIVE = 'active';

    /** @var string Not handed over: a sitting of the owner changed since the inventory (a claim, an execution, a resume). */
    public const SKIP_CHANGED = 'changed';

    /** @var string Not handed over: a sitting's lock or the claim lock was held by somebody else. */
    public const SKIP_BUSY = 'labbusy';

    /** @var string Not handed over: the host has no lifecycle contract (fail closed). */
    public const SKIP_NO_CONTRACT = 'nocontract';

    /**
     * Whose an engine attempt is, as far as the lab can prove it (#178 AK02): the lab persons with the attempt's account
     * whose run plays this very activity (its course module is this adaptivequiz instance), and their sittings in that
     * run with what each was doing. Exactly one person (so one run) owns it; none is foreign, more than one ambiguous.
     *
     * @param int $userid The attempt's account.
     * @param int $instance The attempt's adaptivequiz instance.
     * @return array{verdict: string, runid: int, personid: int, sittings: array<int, array<mixed>>}
     */
    public static function owner(int $userid, int $instance): array {
        global $DB;

        $persons = $DB->get_records_sql(
            "SELECT p.id, p.runid
               FROM {local_catquizlab_person} p
               JOIN {local_catquizlab_run} r ON r.id = p.runid
               JOIN {course_modules} cm ON cm.id = r.testcmid
               JOIN {modules} m ON m.id = cm.module AND m.name = 'adaptivequiz'
              WHERE p.moodleuserid = :userid AND cm.instance = :instance",
            ['userid' => $userid, 'instance' => $instance]
        );
        $out = ['verdict' => 'owned', 'runid' => 0, 'personid' => 0, 'sittings' => []];
        if ($persons === []) {
            $out['verdict'] = self::SKIP_FOREIGN;
            return $out;
        }
        if (count($persons) > 1) {
            $out['verdict'] = self::SKIP_AMBIGUOUS;
            return $out;
        }
        $person = reset($persons);
        $out['runid'] = (int) $person->runid;
        $out['personid'] = (int) $person->id;
        $out['sittings'] = self::sittings_state((int) $person->id, (int) $person->runid);
        if ($out['sittings'] === []) {
            $out['verdict'] = self::SKIP_NO_SITTING;
        }

        return $out;
    }

    /**
     * The owner's sittings in its run, as the claim, the execution and a resume leave their marks on them.
     *
     * @param int $personid The person.
     * @param int $runid Its run.
     * @return array<int, array<mixed>> Sitting id => status, tries, executionid, leaseowner, leaseexpires, engineattemptid.
     */
    protected static function sittings_state(int $personid, int $runid): array {
        global $DB;

        $out = [];
        foreach (
            $DB->get_records(
                'local_catquizlab_attempt',
                ['personid' => $personid, 'runid' => $runid],
                'id ASC',
                'id, status, tries, executionid, leaseowner, leaseexpires, engineattemptid, timemodified'
            ) as $s
        ) {
            $out[(int) $s->id] = ['status' => (int) $s->status, 'tries' => (int) $s->tries,
                'executionid' => (int) $s->executionid, 'leaseowner' => (string) $s->leaseowner,
                'leaseexpires' => (int) $s->leaseexpires, 'engineattemptid' => (int) $s->engineattemptid,
                'timemodified' => (int) $s->timemodified];
        }

        return $out;
    }

    /**
     * Whether a sitting may be doing something with the engine attempt now: played, claimed, still leased, or bound to
     * this very attempt and not finished.
     *
     * @param mixed[] $sitting From sittings_state().
     * @param int $engineattemptid The attempt.
     * @param int $now The clock.
     * @return bool
     */
    protected static function active(array $sitting, int $engineattemptid, int $now): bool {
        return $sitting['status'] === attempt_scheduler::STATUS_RUNNING
            || $sitting['leaseexpires'] > $now
            || ($sitting['engineattemptid'] === $engineattemptid
                && !in_array($sitting['status'], attempt_scheduler::TERMINAL, true));
    }

    /**
     * Hand the failed starts the lab can prove are its own and idle to the host's lifecycle API (mod_adaptivequiz #27,
     * `lifecycle::abort_initialization()`, from 2026120200) — the one way to remove a start that failed.
     *
     * Handed over is only an attempt of no sitting being played (#178 AK02/03, re-audit 03.12.2026 §3.1) whose owner the
     * inventory proved: exactly one lab person of exactly one run on this very activity, with sittings in that run.
     * Foreign, ambiguous or unowned attempts are not touched. Then, with every sitting of the owner locked (no wait) and
     * the claim lock held (no wait, the documented order: sitting before claim), the sittings are read again: none
     * may be played, leased or bound to the attempt, and none may have changed since the inventory (a claim, a new
     * execution, a resume). Only then the host gets the attempt with the owner and the generation (`timecreated`) the
     * inventory read — not read again — and decides under its own locks (initfailed, age, no request, no question).
     * A host without that API: nothing is handed over (fail closed).
     *
     * Every decision is kept (AK06): for an owned attempt in the history of each of the owner's sittings, once per
     * attempt, verdict and generation; for any other in the task's debug trace. The returned rows say the same.
     *
     * @param mixed[] $inventory From inventory().
     * @param int|null $now The clock.
     * @return array{aborted: int, verdicts: array<int, string>, decisions: array<array<mixed>>} Attempt id
     *     => verdict; the decisions.
     */
    public static function abort_failed_starts(array $inventory, ?int $now = null): array {
        global $DB;

        $now = $now ?? time();
        $out = ['aborted' => 0, 'verdicts' => [], 'decisions' => []];
        $lifecycle = \mod_adaptivequiz\local\attempt\lifecycle::class;
        $available = class_exists($lifecycle) && method_exists($lifecycle, 'abort_initialization')
            && (new \ReflectionMethod($lifecycle, 'abort_initialization'))->getNumberOfParameters() >= 4;
        foreach ($inventory['rows'] as $row) {
            if ($row['state'] !== self::NOT_PLAYED) {
                continue;
            }
            $owner = $row['owner'] ?? ['verdict' => self::SKIP_FOREIGN, 'runid' => 0, 'personid' => 0, 'sittings' => []];
            // What the row says right before the decision (for the record only; the host gets the inventory's).
            $observed = $DB->get_record('adaptivequiz_attempt', ['id' => $row['attemptid']], 'id, userid, timecreated');
            if (!$available) {
                $verdict = self::SKIP_NO_CONTRACT;
            } else if ($owner['verdict'] !== 'owned') {
                $verdict = $owner['verdict'];
            } else {
                $verdict = self::hand_over($lifecycle, $row, $owner, $now);
            }
            $out['verdicts'][(int) $row['attemptid']] = $verdict;
            if ($verdict === self::ABORTED) {
                $out['aborted']++;
            }
            $out['decisions'][] = self::decision($row, $owner, $verdict, $observed ?: null, $now);
        }
        self::record_handovers($out['decisions']);

        return $out;
    }

    /**
     * The hand-over of one owned attempt, under the owner's sitting locks and the claim lock.
     *
     * @param string $lifecycle The host's lifecycle class (a class name).
     * @param mixed[] $row The inventory's row.
     * @param mixed[] $owner Its owner, as the inventory saw it.
     * @param int $now The clock.
     * @return string The host's verdict, or why the lab did not hand it over.
     */
    protected static function hand_over(string $lifecycle, array $row, array $owner, int $now): string {
        global $DB;

        if (!class_exists($lifecycle)) {
            return self::SKIP_NO_CONTRACT;
        }
        $locks = [];
        try {
            foreach (array_map('intval', array_keys((array) $owner['sittings'])) as $sittingid) {
                $lock = sitting_lock::acquire($sittingid, 0);
                if (!$lock) {
                    return self::SKIP_BUSY;
                }
                $locks[] = $lock;
            }
            $claim = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', 0);
            if (!$claim) {
                return self::SKIP_BUSY;
            }
            $locks[] = $claim;
            $current = self::sittings_state($owner['personid'], $owner['runid']);
            foreach ($current as $sitting) {
                if (self::active($sitting, (int) $row['attemptid'], $now)) {
                    return self::SKIP_ACTIVE;
                }
            }
            if ($current != $owner['sittings']) {
                return self::SKIP_CHANGED;
            }
            $activity = $DB->get_record('adaptivequiz', ['id' => $row['instance']]);
            if (!$activity) {
                return 'gone';
            }

            // The host's own clock argument (for tests) gets the lab's: one clock for the whole decision.
            $args = [$activity, (int) $row['attemptid'], (int) $row['userid'], (int) $row['timecreated']];
            if ((new \ReflectionMethod($lifecycle, 'abort_initialization'))->getNumberOfParameters() >= 5) {
                $args[] = $now;
            }

            return (string) $lifecycle::abort_initialization(...$args);
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    /**
     * One hand-over decision (#178 AK06): ids, generation expected and observed, verdict. No token, no answer.
     *
     * @param mixed[] $row The inventory's row.
     * @param mixed[] $owner Its owner.
     * @param string $verdict What happened.
     * @param \stdClass|null $observed The host's row right before the decision.
     * @param int $now The clock.
     * @return array<mixed> The decision.
     */
    protected static function decision(
        array $row,
        array $owner,
        string $verdict,
        ?\stdClass $observed,
        int $now
    ): array {
        return [
            'engineattemptid' => (int) $row['attemptid'],
            'instance' => (int) $row['instance'],
            'runid' => (int) $owner['runid'],
            'personid' => (int) $owner['personid'],
            'sittings' => array_map('intval', array_keys($owner['sittings'])),
            'expected' => ['userid' => (int) $row['userid'], 'timecreated' => (int) ($row['timecreated'] ?? 0)],
            'observed' => $observed ? ['userid' => (int) $observed->userid, 'timecreated' => (int) $observed->timecreated]
                : null,
            'verdict' => $verdict,
            'handedover' => !in_array($verdict, [self::SKIP_FOREIGN, self::SKIP_AMBIGUOUS, self::SKIP_NO_SITTING,
                self::SKIP_ACTIVE, self::SKIP_CHANGED, self::SKIP_BUSY, self::SKIP_NO_CONTRACT], true),
            'time' => $now,
        ];
    }

    /**
     * Keep a tick's hand-over decisions (#178 AK06): each in the history of each of the owner's sittings, once per
     * engine attempt and verdict; one without an owner in the debug trace. All of a tick's under one hold of the lock
     * record_decisions() uses, so that ticks at once write each decision once and do not wait on each other per row.
     *
     * @param mixed[] $decisions From decision().
     * @return void
     */
    protected static function record_handovers(array $decisions): void {
        $owned = [];
        foreach ($decisions as $decision) {
            if ($decision['sittings'] === []) {
                debug_trace::record('task', 'engine_failed_start_decision', $decision);
            } else {
                $owned[] = $decision;
            }
        }
        if ($owned === []) {
            return;
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_hygiene')->get_lock('decisions', 30);
        if (!$lock) {
            return;
        }
        try {
            foreach ($owned as $decision) {
                self::record_handover_locked($decision);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * One decision, with the lock of record_handovers() held.
     *
     * @param mixed[] $decision The decision.
     * @return void
     */
    protected static function record_handover_locked(array $decision): void {
        global $DB;

        $verdict = $decision['verdict'];
        foreach ($decision['sittings'] as $sittingid) {
            if (
                $DB->record_exists('local_catquizlab_attemptlog', ['attemptid' => $sittingid,
                    'outcome' => attempt_history::HYGIENE_HANDED, 'engineattemptid' => $decision['engineattemptid'],
                    'reasoncode' => 'hygiene_' . $verdict])
            ) {
                continue;
            }
            attempt_history::record($sittingid, attempt_history::HYGIENE_HANDED, [
                'engineattemptid' => $decision['engineattemptid'],
                'reasoncode' => 'hygiene_' . $verdict,
                'detail' => "engine attempt {$decision['engineattemptid']} without a question usage, of no sitting being "
                    . "played: " . ($decision['handedover'] ? "handed to the host, its verdict: {$verdict}"
                    : "not handed to the host ({$verdict})"),
                'extra' => ['hygiene' => $decision],
            ]);
        }
    }

    /**
     * The attempts as the operations page lists them.
     *
     * @param int $limit How many to return.
     * @return array<array<mixed>>
     */
    public static function list_empty_attempts(int $limit = 20): array {
        return array_map(static fn(array $row): array => [
            'attemptid' => $row['attemptid'],
            'runid' => $row['runs'][0] ?? 0,
            'state' => $row['state'],
            'since' => duration::human($row['ageseconds']),
        ], self::inventory($limit)['rows']);
    }

    /**
     * Whether the engine's attempt table is here to work with.
     *
     * @return bool
     */
    protected static function table_available(): bool {
        global $DB;

        return $DB->get_manager()->table_exists('adaptivequiz_attempt')
            && $DB->get_manager()->table_exists('local_catquizlab_person');
    }

    /**
     * The pipeline tick's hygiene (#178 DoD02, re-audit 08.12.2026): the one entry point of the scheduled tick, the ad-hoc
     * one and the race test. Engine attempts without a question usage are counted and kept; each sitting's decision is
     * recorded; a failed start of the lab's own idle sitting is handed to the host's own lifecycle API (mod_adaptivequiz
     * #27), which alone removes it.
     *
     * @param int $limit Most attempts looked at.
     * @return array{count: int, initialising: int, written: int, verdicts: array<mixed>, aborted: int, handed: int,
     *     said: string[]}
     */
    public static function tick(int $limit = 200): array {
        $empty = self::inventory($limit);
        $out = ['count' => (int) $empty['count'], 'initialising' => (int) $empty['initialising'], 'written' => 0,
            'verdicts' => [], 'aborted' => 0, 'handed' => 0, 'said' => []];
        if ($empty['count'] <= 0) {
            return $out;
        }
        $out['said'][] = "{$empty['count']} engine attempt(s) without a question usage, kept "
            . "({$empty['initialising']} of a sitting being played, {$empty['notplayed']} of none).";
        debug_trace::record('task', 'engine_attempts_without_usage', $empty);
        $out['written'] = self::record_decisions($empty);
        // A failed start, judged by the host's own lifecycle API (mod_adaptivequiz #27): removed only there.
        $aborted = self::abort_failed_starts($empty);
        $out['verdicts'] = $aborted['verdicts'];
        $out['aborted'] = (int) $aborted['aborted'];
        if ($aborted['verdicts']) {
            $out['handed'] = count(array_filter($aborted['decisions'], static fn(array $d): bool => $d['handedover']));
            $out['said'][] = "{$out['handed']} failed start(s) of the lab's own idle sittings handed to the host, "
                . "which removed {$aborted['aborted']}; " . (count($aborted['verdicts']) - $out['handed'])
                . ' not handed over (foreign, ambiguous, active or changed).';
            debug_trace::record('task', 'engine_failed_starts', $aborted);
        }

        return $out;
    }
}
