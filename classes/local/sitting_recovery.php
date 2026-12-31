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
 * An explicit decision on a sitting whose engine attempt is not clear, or not a result (#173 AK06–AK08, P0
 * "[ENGINE-LIFECYCLE]" AK04; re-audit 27.11.2026).
 *
 * Nothing here happens by itself. A sitting with two engine attempts and none bound is held (experiment_resume, the
 * worker's identity check); an attempt the host closed on its time limit is kept as a diagnosis (completion_contract).
 * Which attempt is the sitting's, or whether it is to be played again, a person decides — and the decision is kept:
 * - inspect: what is known — the sitting, its binding, every engine attempt of its person on the activity (retired or
 *   not), the completion verdict, the history's last word. Reads only.
 * - bind: this attempt is the sitting's. Only an attempt of the person on the run's activity, not retired, and only
 *   while no other is bound. Nothing else changes: put the sitting back with the usual actions.
 * - newgeneration: none of its attempts is to be the sitting's any more: each is retired (local_catquizlab_retired,
 *   with its state and count at that moment), the binding cleared. Its next execution starts a new attempt — the next
 *   generation — and the predecessors stay in the engine, untouched, and in the record. The person's estimates in the
 *   run's contexts go (#174): the engine would start the new generation from the old one's ability as its own
 *   carry-over, and other twins from it as a population.
 * - keep: the end stands as it is (a technical end accepted as final, not played again); recorded. When none of the
 *   person's attempts is open any more, its estimates in the run's contexts go too — nothing will continue from them,
 *   and left there they count towards the population the engine could take as a prior (population_guard).
 * What the decision removed is said in its record; the engine's attempts and the sitting's trace stay.
 * Each decision is idempotent: made twice, it changes nothing the second time. A running sitting is not decided on.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sitting_recovery {
    /** @var string Decision: bind the named attempt. */
    public const BIND = 'bind';

    /** @var string Decision: retire every attempt, so that the next execution starts a new generation. */
    public const NEW_GENERATION = 'newgeneration';

    /** @var string Decision: the end stands. */
    public const KEEP = 'keep';

    /** @var string[] The reason codes of the decisions, as the history keeps them. */
    public const CODES = [
        self::BIND => 'recovery_bind',
        self::NEW_GENERATION => 'recovery_newgeneration',
        self::KEEP => 'recovery_keep',
    ];

    /**
     * What is known of a sitting, for a decision. Reads only.
     *
     * @param int $sittingid The sitting.
     * @return array<string, mixed> As state(), or found => false when there is no such sitting.
     */
    public static function inspect(int $sittingid): array {
        return self::state($sittingid) ?? ['found' => false];
    }

    /**
     * What is known of an existing sitting, for a decision. Reads only.
     *
     * @param int $sittingid The sitting.
     * @return array{found: true, sitting: array{id: int, runid: int, status: int, tries: int,
     *     executionid: int, engineattemptid: int, lasterror: string}, owner: array{userid: int, instance: int,
     *     reason: string}, candidates: list<array{engineattemptid: int, qubaid: int, state: string, answered: int,
     *     timecreated: int, timemodified: int, bound: bool, retired: bool}>, retired: int[], completion: mixed,
     *     resolved: array<mixed>, decidable: bool}|null The sitting, its owner, the candidates (every attempt of the
     *     person on the activity), the attempts retired from it, its completion, what engine_identity::resolve()
     *     finds, and whether a decision can be made now; null when there is no such sitting.
     */
    public static function state(int $sittingid): ?array {
        global $DB;

        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $sittingid], 'id, runid, personid, status, tries, '
            . 'executionid, engineattemptid, leaseowner, leaseexpires, lasterror, completionjson');
        if (!$sitting) {
            return null;
        }
        [$userid, $instance, $why] = engine_identity::owner($sitting);
        $retired = engine_identity::retired($sittingid);
        $candidates = [];
        if ($why === '' && $DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            // The account's attempts on the activity, and those retired from the sitting under an account before (#215).
            [$insql, $params] = $DB->get_in_or_equal($retired === [] ? [0] : $retired, SQL_PARAMS_NAMED, 'gone');
            $attempts = $DB->get_records_select(
                'adaptivequiz_attempt',
                "instance = :instance AND (userid = :userid OR id {$insql})",
                ['userid' => $userid, 'instance' => $instance] + $params,
                'id ASC',
                'id, uniqueid, attemptstate, questionsattempted, timecreated, timemodified'
            );
            foreach ($attempts as $attempt) {
                $candidates[] = [
                    'engineattemptid' => (int) $attempt->id,
                    'qubaid' => (int) $attempt->uniqueid,
                    'state' => (string) $attempt->attemptstate,
                    'answered' => (int) $attempt->questionsattempted,
                    'timecreated' => (int) $attempt->timecreated,
                    'timemodified' => (int) $attempt->timemodified,
                    'bound' => (int) $attempt->id === (int) ($sitting->engineattemptid ?? 0),
                    'retired' => in_array((int) $attempt->id, $retired, true),
                ];
            }
        }

        return [
            'found' => true,
            'sitting' => [
                'id' => (int) $sitting->id, 'runid' => (int) $sitting->runid, 'status' => (int) $sitting->status,
                'tries' => (int) $sitting->tries, 'executionid' => (int) $sitting->executionid,
                'engineattemptid' => (int) ($sitting->engineattemptid ?? 0), 'lasterror' => (string) $sitting->lasterror,
            ],
            'owner' => ['userid' => $userid, 'instance' => $instance, 'reason' => $why],
            'candidates' => $candidates,
            'retired' => $retired,
            'completion' => json_decode((string) ($sitting->completionjson ?? ''), true) ?: null,
            'resolved' => engine_identity::resolve($sittingid),
            'decidable' => (int) $sitting->status !== attempt_scheduler::STATUS_RUNNING,
        ];
    }

    /**
     * Make a decision, under the sitting's lock.
     *
     * @param int $sittingid The sitting.
     * @param string $decision BIND, NEW_GENERATION or KEEP.
     * @param string $note Why, in a few words (required).
     * @param int $engineattemptid For BIND: the attempt.
     * @param int $userid Who decides.
     * @return array{ok: bool, changed: bool, reason: string, retired: int[], personparamsremoved?: int}
     */
    public static function decide(
        int $sittingid,
        string $decision,
        string $note,
        int $engineattemptid = 0,
        int $userid = 0
    ): array {
        if (!isset(self::CODES[$decision])) {
            return ['ok' => false, 'changed' => false, 'reason' => 'unknown-decision', 'retired' => []];
        }
        // A person's recovery decision changes what is played next (#194): not while all execution is held.
        if (!global_control::allows_new_work()) {
            return ['ok' => false, 'changed' => false, 'reason' => global_control::hold_reason(), 'retired' => []];
        }
        if (trim($note) === '') {
            return ['ok' => false, 'changed' => false, 'reason' => 'no-note', 'retired' => []];
        }
        [$had, $answer] = sitting_lock::run(
            $sittingid,
            sitting_lock::REPORT_WAIT,
            static fn(): array => self::apply($sittingid, $decision, trim($note), $engineattemptid, $userid)
        );
        if (!$had) {
            return ['ok' => false, 'changed' => false, 'reason' => 'busy', 'retired' => []];
        }

        return $answer;
    }

    /**
     * Discard a sitting on hold or failed for good and start it again (#181 AK06, decision of 30.11.2026 "Verwerfen und
     * neu starten"): its engine attempts are retired (NEW_GENERATION, recorded with their state and count), the
     * person's estimates in the run's contexts go (#174), and the sitting is queued with its tries cleared — its next
     * execution starts a new engine attempt. The predecessors stay in the engine and in the record; nothing is deleted.
     * Only a failed sitting, in a run whose activity is there and that was not cancelled. Under the sitting's lock;
     * done twice, the second call finds it queued and changes nothing.
     *
     * Since 0.7.93 (order of 01.12.2026 §3.1):
     * - The engine attempts shown on the confirmation page are passed back ($expected) and confirmed again under the
     *   lock: an engine attempt that came or went since is refused ("changed-since-shown"), nothing is done.
     * - An engine attempt still open on the host is ended by the host's own way to end an attempt for a new start
     *   (mod_adaptivequiz resume_actions::restart(), under the host's lock, stop code "restarted"), before it is
     *   retired: otherwise the next execution would continue it instead of starting a new one. A host without that
     *   way, or an attempt the host does not end: refused ("host-attempt-open"), nothing retired.
     *
     * @param int $sittingid The sitting.
     * @param string $note Why, in a few words (required).
     * @param int $userid Who decides.
     * @param int[]|null $expected The engine attempts not yet retired that the person was shown; null: not checked
     *     (CLI and tests that decide on what they read themselves).
     * @return array{ok: bool, changed: bool, reason: string, retired: int[], personparamsremoved?: int, ended?: int[]}
     */
    public static function discard_and_restart(int $sittingid, string $note, int $userid = 0, ?array $expected = null): array {
        global $DB;

        // A recovery that starts a new engine generation is new work (#194): refused while all execution is paused,
        // stopped or resuming — said, not queued for later.
        if (!global_control::allows_new_work()) {
            return ['ok' => false, 'changed' => false, 'reason' => global_control::hold_reason(), 'retired' => []];
        }
        if (trim($note) === '') {
            return ['ok' => false, 'changed' => false, 'reason' => 'no-note', 'retired' => []];
        }
        [$had, $answer] = sitting_lock::run(
            $sittingid,
            sitting_lock::REPORT_WAIT,
            static function () use ($DB, $sittingid, $note, $userid, $expected): array {
                $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $sittingid], 'id, runid, status, lasterror');
                if (!$sitting) {
                    return ['ok' => false, 'changed' => false, 'reason' => 'sitting-not-found', 'retired' => []];
                }
                if ((int) $sitting->status !== attempt_scheduler::STATUS_FAILED) {
                    return ['ok' => (int) $sitting->status === attempt_scheduler::STATUS_QUEUED, 'changed' => false,
                        'reason' => 'status:' . (int) $sitting->status, 'retired' => []];
                }
                if (!self::restartable((int) $sitting->runid)) {
                    return ['ok' => false, 'changed' => false, 'reason' => 'not-restartable', 'retired' => []];
                }
                $state = self::state($sittingid);
                if ($state === null) {
                    return ['ok' => false, 'changed' => false, 'reason' => 'sitting-not-found', 'retired' => []];
                }
                $open = array_values(array_filter($state['candidates'], static fn(array $c): bool => !$c['retired']));
                if ($expected !== null) {
                    $now = array_column($open, 'engineattemptid');
                    $want = array_map('intval', $expected);
                    sort($now);
                    sort($want);
                    if ($now !== $want) {
                        return ['ok' => false, 'changed' => false, 'reason' => 'changed-since-shown', 'retired' => []];
                    }
                }
                $ended = [];
                foreach ($open as $c) {
                    if ($c['state'] === 'complete') {
                        continue;
                    }
                    $why = self::end_on_host((int) $sitting->runid, (int) $state['owner']['userid'], $c['engineattemptid']);
                    if ($why !== '') {
                        return ['ok' => false, 'changed' => false, 'reason' => $why, 'retired' => [], 'ended' => $ended];
                    }
                    $ended[] = $c['engineattemptid'];
                }
                $decided = self::apply($sittingid, self::NEW_GENERATION, \core_text::substr(trim($note), 0, 255), 0, $userid);
                if (!$decided['ok']) {
                    return $decided + ['ended' => $ended];
                }
                $decided['ended'] = $ended;
                attempt_history::record($sittingid, attempt_history::REQUEUED, [
                    'executionid' => 0,
                    'reasoncode' => 'recovery_restart',
                    'detail' => get_string('history:restarted', 'local_catquizlab', (object) [
                        'note' => trim($note),
                        'retired' => $decided['retired'] === [] ? '-' : implode(', ', $decided['retired']),
                        'error' => (string) $sitting->lasterror,
                    ]),
                ]);
                $DB->update_record('local_catquizlab_attempt', (object) [
                    'id' => $sittingid,
                    'status' => attempt_scheduler::STATUS_QUEUED,
                    'tries' => 0, 'nextruntime' => 0, 'lasterror' => null,
                    'leaseowner' => null, 'leaseexpires' => 0, 'timemodified' => time(),
                ]);
                run_revision::bump_attempts($sittingid);
                run_lifecycle::reopen_for_work((int) $sitting->runid);

                return ['changed' => true] + $decided;
            }
        );
        if (!$had) {
            return ['ok' => false, 'changed' => false, 'reason' => 'busy', 'retired' => []];
        }

        return $answer;
    }

    /**
     * End what the host still has open of a sitting's engine attempts, before they are retired (#215). Call with the
     * sitting's lock held; done twice, the second call finds nothing open.
     *
     * @param int $sittingid The sitting.
     * @return string '' when none is open, else why not.
     */
    public static function end_open_attempts(int $sittingid): string {
        $state = self::state($sittingid);
        $runid = (int) ($state['sitting']['runid'] ?? 0);
        $userid = (int) ($state['owner']['userid'] ?? 0);
        foreach ($state['candidates'] ?? [] as $c) {
            if (!$c['retired'] && $c['state'] !== 'complete') {
                $why = self::end_on_host($runid, $userid, $c['engineattemptid']);
                if ($why !== '') {
                    return $why;
                }
            }
        }

        return '';
    }

    /**
     * Retire every engine attempt of a sitting, so that its next execution starts a new one (#215). Call with the
     * sitting's lock held; it may be part of a transaction.
     *
     * @param int $sittingid The sitting.
     * @param string $note Why.
     * @param int $userid Who decided.
     * @return array<mixed> As decide().
     */
    public static function new_generation(int $sittingid, string $note, int $userid): array {
        return self::apply($sittingid, self::NEW_GENERATION, $note, 0, $userid);
    }

    /**
     * End an engine attempt still open on the host, the host's way for a new start (resume_actions::restart()).
     *
     * @param int $runid The run (its activity).
     * @param int $userid The attempt's account.
     * @param int $engineattemptid The attempt.
     * @return string '' when it is complete now, else why not (host-attempt-open).
     */
    protected static function end_on_host(int $runid, int $userid, int $engineattemptid): string {
        global $DB, $CFG;

        $actions = \mod_adaptivequiz\local\attempt\resume_actions::class;
        $cmid = (int) $DB->get_field('local_catquizlab_run', 'testcmid', ['id' => $runid]);
        $cm = $cmid > 0 ? get_coursemodule_from_id('adaptivequiz', $cmid, 0, false, IGNORE_MISSING) : false;
        if (!$cm || !class_exists($actions) || !method_exists($actions, 'restart')) {
            return 'host-attempt-open';
        }
        require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');
        $adaptivequiz = $DB->get_record('adaptivequiz', ['id' => (int) $cm->instance], '*', MUST_EXIST);
        $actions::restart($adaptivequiz, \context_module::instance((int) $cm->id), $userid, $engineattemptid);

        return (string) $DB->get_field('adaptivequiz_attempt', 'attemptstate', ['id' => $engineattemptid]) === 'complete'
            ? '' : 'host-attempt-open';
    }

    /**
     * Whether a run's failed sittings can be continued or started again: its activity is there, it was not cancelled.
     *
     * @param int $runid The run.
     * @return bool
     */
    public static function restartable(int $runid): bool {
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], 'id, status, testcmid');
        if (!$run || (int) $run->status === registry::STATUS_CANCELLED || (int) $run->testcmid <= 0) {
            return false;
        }

        return $DB->record_exists_sql(
            "SELECT 1 FROM {local_catquizlab_run} r " . self::activity_join('r', 'cm')
                . " WHERE r.id = :id AND cm.id IS NOT NULL",
            ['id' => $runid]
        );
    }

    /**
     * The run's test activity, where it is one a sitting can be played in again: an adaptive quiz whose instance is
     * there and that is not being deleted (order of 01.12.2026 §4.2; until 0.7.92 any course module row counted).
     * A LEFT JOIN, so readers of many runs ask it in their one query; no host: never.
     *
     * @param string $run The run's table alias.
     * @param string $cm The alias the activity gets (null where there is none).
     * @return string
     */
    public static function activity_join(string $run, string $cm): string {
        global $DB;

        if (!$DB->get_manager()->table_exists('adaptivequiz')) {
            return "LEFT JOIN {course_modules} {$cm} ON 1 = 0";
        }

        return "LEFT JOIN {course_modules} {$cm} ON {$cm}.id = {$run}.testcmid AND {$cm}.deletioninprogress = 0
                      AND {$cm}.module = (SELECT md.id FROM {modules} md WHERE md.name = 'adaptivequiz')
                      AND EXISTS (SELECT 1 FROM {adaptivequiz} aqx WHERE aqx.id = {$cm}.instance)";
    }

    /**
     * Apply a decision, with the sitting's lock held.
     *
     * @param int $sittingid The sitting.
     * @param string $decision The decision.
     * @param string $note Why.
     * @param int $engineattemptid For BIND.
     * @param int $userid Who decides.
     * @return array<mixed>
     */
    protected static function apply(int $sittingid, string $decision, string $note, int $engineattemptid, int $userid): array {
        global $DB;

        $state = self::state($sittingid);
        $refuse = static fn(string $why): array => ['ok' => false, 'changed' => false, 'reason' => $why, 'retired' => []];
        if ($state === null) {
            return $refuse('sitting-not-found');
        }
        if (!$state['decidable']) {
            return $refuse('running');
        }
        $note = \core_text::substr($note, 0, 255);
        $bound = (int) $state['sitting']['engineattemptid'];
        $changed = false;
        $retired = [];
        switch ($decision) {
            case self::BIND:
                $candidate = null;
                foreach ($state['candidates'] as $c) {
                    if ($c['engineattemptid'] === $engineattemptid) {
                        $candidate = $c;
                    }
                }
                if ($candidate === null) {
                    return $refuse('not-a-candidate');
                }
                if ($candidate['retired']) {
                    return $refuse('retired');
                }
                if ($bound > 0 && $bound !== $engineattemptid) {
                    return $refuse('bound-to-another');
                }
                if ($bound !== $engineattemptid) {
                    $DB->set_field('local_catquizlab_attempt', 'engineattemptid', $engineattemptid, ['id' => $sittingid]);
                    run_revision::bump_attempts($sittingid);
                    $changed = true;
                }
                break;
            case self::NEW_GENERATION:
                // Retired, unbound and with a new account: all of it or nothing.
                $transaction = $DB->start_delegated_transaction();
                foreach ($state['candidates'] as $c) {
                    if ($c['retired']) {
                        continue;
                    }
                    $DB->insert_record('local_catquizlab_retired', (object) ['attemptid' => $sittingid,
                        'engineattemptid' => $c['engineattemptid'], 'qubaid' => $c['qubaid'], 'state' => $c['state'],
                        'answered' => $c['answered'], 'reason' => self::CODES[$decision], 'note' => $note,
                        'userid' => $userid, 'timecreated' => time()]);
                    $retired[] = $c['engineattemptid'];
                }
                if ($bound > 0 || $retired !== []) {
                    $DB->set_field('local_catquizlab_attempt', 'engineattemptid', null, ['id' => $sittingid]);
                    run_revision::bump_attempts($sittingid);
                    // The engine avoids what an account has seen: the new generation starts as the first one did.
                    user_provisioner::renew((int) $DB->get_field('local_catquizlab_attempt', 'personid', ['id' => $sittingid]));
                    $changed = true;
                }
                $transaction->allow_commit();
                break;
            case self::KEEP:
                $last = $DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $sittingid,
                    'outcome' => attempt_history::DECIDED], 'id DESC', 'id, reasoncode', 0, 1);
                $changed = $last === [] || (string) reset($last)->reasoncode !== self::CODES[self::KEEP];
                break;
        }
        // The person's estimates, where nothing continues from them any more (#174 AK04).
        $forgotten = 0;
        $open = array_filter($state['candidates'], static fn(array $c): bool => !$c['retired'] && $c['state'] === 'inprogress');
        if ($changed && ($decision === self::NEW_GENERATION || ($decision === self::KEEP && $open === []))) {
            // Not while another sitting of the account may still continue from them in these contexts: a queued, held,
            // running or resumable cancelled one (#174 AK02). Under the claim lock (no wait, the documented order:
            // sitting before claim), so none is handed out between the look and the delete; busy means not now.
            $runid = (int) $state['sitting']['runid'];
            $userid = (int) $state['owner']['userid'];
            $contexts = array_merge(...array_values(user_provisioner::run_contexts($runid)));
            $claim = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', 0);
            if ($claim) {
                try {
                    if (attempt_collector::open_sittings_of_account($userid, $sittingid, $contexts) === []) {
                        $forgotten = user_provisioner::forget_engine_person_params($runid, $userid);
                    }
                } finally {
                    $claim->release();
                }
            }
        }
        if ($changed) {
            attempt_history::record($sittingid, attempt_history::DECIDED, [
                'reasoncode' => self::CODES[$decision],
                'engineattemptid' => $decision === self::BIND ? $engineattemptid : ($bound > 0 ? $bound : null),
                'detail' => get_string('history:decided_' . $decision, 'local_catquizlab', (object) [
                    'note' => $note,
                    'engine' => $engineattemptid,
                    'retired' => $retired === [] ? '-' : implode(', ', $retired),
                ]),
                'executionid' => 0,
                'extra' => ['server' => engine_identity::snapshot($sittingid, 'sitting_recovery:' . $decision)
                    + ['personparamsremoved' => $forgotten]],
            ]);
        }

        return ['ok' => true, 'changed' => $changed, 'reason' => '', 'retired' => $retired, 'personparamsremoved' => $forgotten];
    }
}
