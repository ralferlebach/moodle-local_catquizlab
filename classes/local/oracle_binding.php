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
 * The question the oracle answers, found and checked before any answer (#183, #173 AK09).
 *
 * Until 0.7.88 the oracle loaded the whole question usage (every slot, step and question definition) only to read
 * the question id of one slot — on every answer, so the cost grew with the answers given. Now one bounded lookup of
 * that slot's question attempt gives the question version actually played, independent of how many slots the usage
 * has.
 *
 * Before that, the presented question has to be the sitting's: the sitting of this run, running, its lease held by
 * the calling worker and execution, bound to an engine attempt of its person's account on the run's activity whose
 * usage is the one shown, in progress, and the slot shown its newest. A question id the caller supplies is checked
 * against the slot, never taken instead of it. Anything else is refused with the reason, and no answer is given.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class oracle_binding {
    /** @var string The sitting is not one of this run. */
    public const SITTING_NOT_FOUND = 'sitting-not-found';

    /** @var string The call names no usage or no slot. */
    public const NO_SLOT = 'no-slot';

    /** @var string The usage has no question attempt in that slot. */
    public const SLOT_NOT_FOUND = 'slot-not-found';

    /** @var string The slot shown is not the usage's newest: an answer would go into a question already passed. */
    public const NOT_CURRENT_SLOT = 'not-current-slot';

    /** @var string The engine attempt is not in progress. */
    public const NOT_IN_PROGRESS = 'not-in-progress';

    /** @var string The sitting is not bound to the engine attempt shown. */
    public const NOT_BOUND = 'not-bound';

    /** @var string The question id the caller supplied is not the one in the slot. */
    public const QUESTION_MISMATCH = 'question-mismatch';

    /** @var string The sitting's person or the run is gone. */
    public const NO_PERSON = 'no-person';

    /** @var string The sitting's lock is held by another call (a reclaim, a report): ask again (0.7.93). */
    public const BUSY = 'busy';

    /**
     * @var array<string, string> What kind of refusal a reason is (order of 01.12.2026 §2.3): transient (ask again), lease
     *     (this execution does not hold the sitting: stop it), identity (not the sitting's engine attempt or usage: hold
     *     it), state (the page is not where the server is). Unknown reasons are identity: never answered on a guess.
     */
    public const KINDS = [
        self::BUSY => 'transient', engine_identity::LOOKUP_FAILED => 'transient',
        lease_fence::NO_IDENTITY => 'lease', lease_fence::NOT_RUNNING => 'lease', lease_fence::OTHER_OWNER => 'lease',
        lease_fence::OTHER_EXECUTION => 'lease', lease_fence::EXPIRED => 'lease',
        lease_fence::OTHER_PROCESS => 'lease',
        self::NO_SLOT => 'state', self::SLOT_NOT_FOUND => 'state', self::NOT_CURRENT_SLOT => 'state',
        self::NOT_IN_PROGRESS => 'state',
    ];

    /**
     * The kind of a refusal reason.
     *
     * @param string $reason The reason.
     * @return string transient, lease, state or identity.
     */
    public static function kind(string $reason): string {
        return self::KINDS[$reason] ?? 'identity';
    }

    /**
     * Find and check the presented question.
     *
     * @param int $runid The run the caller names.
     * @param int $attemptid The sitting the caller plays.
     * @param int $qubaid The question usage shown.
     * @param int $slot The slot shown.
     * @param int $supplied A question id the caller supplied, 0 for none.
     * @param string $workerid The calling worker.
     * @param int $execution The calling execution (the claim's executionid).
     * @param string|null $generation The calling process's generation (#222); null for a caller within PHP.
     * @return array{ok: bool, reason: string, questionid: int, run: ?\stdClass, person: ?\stdClass}
     */
    public static function presented(
        int $runid,
        int $attemptid,
        int $qubaid,
        int $slot,
        int $supplied,
        string $workerid,
        int $execution,
        ?string $generation = null
    ): array {
        global $DB;

        if ($qubaid <= 0 || $slot <= 0) {
            return self::refused(self::NO_SLOT);
        }
        // Only the execution that holds the lease plays the sitting (#173), in the process it was handed to (#222).
        [$sitting, $fence] = $runid > 0 ? lease_fence::caller($attemptid, $workerid, $execution, $generation, $runid) : [null, ''];
        if (!$sitting) {
            return self::refused(self::SITTING_NOT_FOUND);
        }
        if ($fence !== lease_fence::HOLDS) {
            return self::refused($fence);
        }
        // The engine attempt behind the usage shown, the sitting's own (#173 AK09): missing, foreign account, foreign
        // activity, missing usage and an unreachable server each say so.
        $engine = engine_identity::resolve($attemptid, $qubaid, false);
        if (empty($engine['found'])) {
            return self::refused((string) $engine['reason']);
        }
        if (empty($engine['bound'])) {
            return self::refused(self::NOT_BOUND);
        }
        if ($engine['state'] !== 'inprogress') {
            return self::refused(self::NOT_IN_PROGRESS);
        }
        // The usage the activity's (component and context, order of 01.12.2026 §2.3): one read by its key.
        $usage = engine_identity::usage_belongs($qubaid, $runid);
        if ($usage !== '') {
            return self::refused($usage);
        }
        // One slot, by its unique key (question_attempts: questionusageid + slot): the question version played. The
        // newest, by the same key: no slot after it (0.7.93; until 0.7.92 every slot of the usage was counted).
        $questionid = $DB->get_field('question_attempts', 'questionid', ['questionusageid' => $qubaid, 'slot' => $slot]);
        if ($questionid === false) {
            return self::refused(self::SLOT_NOT_FOUND);
        }
        if ($DB->record_exists('question_attempts', ['questionusageid' => $qubaid, 'slot' => $slot + 1])) {
            return self::refused(self::NOT_CURRENT_SLOT);
        }
        if ($supplied > 0 && $supplied !== (int) $questionid) {
            return self::refused(self::QUESTION_MISMATCH);
        }
        $run = $DB->get_record(
            'local_catquizlab_run',
            ['id' => $runid],
            'id, testcmid, masterseed, replication, manifestjson'
        );
        $person = $DB->get_record('local_catquizlab_person', ['id' => (int) $sitting->personid]);
        if (!$run || !$person) {
            return self::refused(self::NO_PERSON);
        }

        return ['ok' => true, 'reason' => '', 'questionid' => (int) $questionid, 'run' => $run, 'person' => $person];
    }

    /**
     * Refused, and why.
     *
     * @param string $reason The reason.
     * @return array{ok: false, reason: string, questionid: int, run: null, person: null}
     */
    protected static function refused(string $reason): array {
        return ['ok' => false, 'reason' => $reason, 'questionid' => 0, 'run' => null, 'person' => null];
    }
}
