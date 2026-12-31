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
 * Which engine attempt and question usage belong to a sitting (#173).
 *
 * A sitting (local_catquizlab_attempt) is one simulated person sitting the run's test once. On the server that is one
 * activity attempt (adaptivequiz_attempt) of the person's account on the run's activity, and one question usage (its
 * uniqueid). Until 0.7.83 every reader took the newest activity attempt of that account on that activity: the worker's
 * starting count, the reconciliation of an uncertain submission, the engine attempt of a finished report and the
 * resumption of a stopped experiment. Whichever attempt was newest was taken as the sitting's, so a second attempt
 * would have been read, counted and collected without a word.
 *
 * The identity is now bound: the first execution that reaches a question binds the activity attempt behind the
 * usage the browser shows (sitting.engineattemptid), under the sitting's lock and only as the lease holder. From then
 * on every reader goes by the binding; a usage or attempt that does not match it is refused, not chosen. A sitting not
 * bound yet (one played by 0.7.83 or earlier, or none of whose executions reached a question) is resolved only when
 * exactly one activity attempt of the account exists on the activity; two or more are ambiguous and refused.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class engine_identity {
    /** @var string The sitting does not exist. */
    public const SITTING_NOT_FOUND = 'sitting-not-found';

    /** @var string The sitting has no person account or its run no activity yet. */
    public const SITTING_INCOMPLETE = 'sitting-incomplete';

    /** @var string The run's activity is gone. */
    public const NO_TEST_INSTANCE = 'no-test-instance';

    /** @var string No activity attempt of the person's account on the activity: nothing started yet. */
    public const NO_ENGINE_ATTEMPT = 'no-engine-attempt';

    /** @var string Not bound, and more than one activity attempt of the account: which is the sitting's is not known. */
    public const AMBIGUOUS = 'ambiguous-engine-attempt';

    /** @var string The bound activity attempt is another one than the attempt asked about (bind: shown ≠ bound). */
    public const IDENTITY_MISMATCH = 'identity-mismatch';

    /** @var string The bound activity attempt, or the one behind the usage shown, does not exist (#173 AK09). */
    public const ENGINE_ATTEMPT_MISSING = 'engine-attempt-missing';

    /** @var string The activity attempt belongs to another account than the sitting's person (#173 AK09). */
    public const FOREIGN_USER = 'foreign-user';

    /** @var string The activity attempt belongs to another activity than the run's test (#173 AK09). */
    public const FOREIGN_INSTANCE = 'foreign-instance';

    /** @var string The activity attempt exists, but its question usage does not (#173 AK09): no trace, no answer. */
    public const QUBA_MISSING = 'quba-missing';

    /** @var string The server could not be asked (a database error): unknown, transient — nothing decided (#173 AK09). */
    public const LOOKUP_FAILED = 'lookup-failed';

    /** @var string The usage is not the activity module's (component), checked before a binding (R2-P0-1, #173 AK09). */
    public const QUBA_FOREIGN_COMPONENT = 'quba-foreign-component';

    /** @var string The usage is in another context than the run's activity, checked before a binding (R2-P0-1). */
    public const QUBA_FOREIGN_CONTEXT = 'quba-foreign-context';

    /** @var string The run's activity context cannot be read, so the usage's context cannot be checked (R2-P0-1). */
    public const QUBA_CONTEXT_UNKNOWN = 'quba-context-unknown';

    /** @var string A first binding of an activity attempt the host no longer has in progress (R2-P0-1). */
    public const HOST_NOT_IN_PROGRESS = 'host-not-inprogress';

    /**
     * @var string The sitting changed between the checks and the write of a first binding (another binding, another
     *     execution, the lease lost): the conditional write changed nothing (R2-P0-1).
     */
    public const BIND_LOST = 'bind-lost';

    /**
     * @var string The database failed on the write of a first binding: whether it was stored is not known. Transient;
     *     the next call confirms or makes the binding (R2-P0-1).
     */
    public const BIND_WRITE_UNKNOWN = 'bind-write-unknown';

    /** @var string The question usage asked about is not the bound attempt's. */
    public const QUBA_MISMATCH = 'quba-mismatch';

    /**
     * @var string Until 0.7.88: the usage shown belongs to no attempt of this account on this activity. Since 0.7.89 said
     *     apart as ENGINE_ATTEMPT_MISSING, FOREIGN_USER and FOREIGN_INSTANCE (#173 AK09); kept for histories that carry it.
     */
    public const FOREIGN_USAGE = 'foreign-usage';

    /** @var string The caller does not hold the sitting's lease: it may not bind. */
    public const NOT_LEASE_HOLDER = 'not-lease-holder';

    /** @var string The engine's count is not a non-negative whole number. */
    public const INVALID_COUNT = 'invalid-count';

    /** @var string The engine attempt was taken out of the sitting by an explicit recovery decision (generations). */
    public const RETIRED = 'retired-engine-attempt';

    /** @var string A finished report, and the sitting's engine attempt is not complete on the server. */
    public const NOT_COMPLETE = 'engine-not-complete';

    /**
     * The sitting's account and the run's activity instance.
     *
     * @param \stdClass $sitting The local_catquizlab_attempt row.
     * @return array{0: int, 1: int, 2: string} User id, activity instance, and why not ('' when both are known).
     */
    public static function owner(\stdClass $sitting): array {
        global $DB;

        $userid = (int) $DB->get_field('local_catquizlab_person', 'moodleuserid', ['id' => (int) $sitting->personid]);
        $testcmid = (int) $DB->get_field('local_catquizlab_run', 'testcmid', ['id' => (int) $sitting->runid]);
        if ($userid <= 0 || $testcmid <= 0) {
            return [0, 0, self::SITTING_INCOMPLETE];
        }
        $instance = (int) $DB->get_field('course_modules', 'instance', ['id' => $testcmid]);
        if ($instance <= 0) {
            return [$userid, 0, self::NO_TEST_INSTANCE];
        }

        return [$userid, $instance, ''];
    }

    /**
     * The sitting's engine attempt as it stands on the server, without choosing among candidates.
     *
     * @param int $sittingid The sitting.
     * @param int $qubaid The question usage the caller sees, or 0 when it has none to compare.
     * @param bool $countslots Whether to count the usage's slots ("slots"); the oracle does not (order of 01.12.2026
     *     §2.3: a count over all slots is no constant work per answer) and gets -1.
     * @return array<mixed> found, reason, engineattemptid, qubaid, bound, state, questionsattempted, slots, timemodified.
     */
    public static function resolve(int $sittingid, int $qubaid = 0, bool $countslots = true): array {
        // A database that cannot be asked is not an answer about the attempt (#173 AK09): transient, unknown.
        self::$countslots = $countslots;
        try {
            return static::resolve_unguarded($sittingid, $qubaid);
        } catch (\dml_exception $e) {
            return self::none(self::LOOKUP_FAILED);
        } finally {
            self::$countslots = true;
        }
    }

    /** @var bool Whether describe() counts the slots (resolve()'s $countslots for this call). */
    protected static bool $countslots = true;

    /**
     * @var array<string, callable> Faults a test injects (R2-P0-1): 'beforebind' runs after every check of a first
     *     binding and before its write (another process changing the sitting there, or the database failing on a read);
     *     'bindwrite' runs as the write begins (the database failing on the write).
     */
    protected static array $faults = [];

    /**
     * Inject a fault, for a test. Refused outside PHPUnit and Behat.
     *
     * @param string $fault 'beforebind' or 'bindwrite'.
     * @param callable|null $fn What happens there (it may throw); null takes the fault away.
     * @return void
     */
    public static function simulate(string $fault, ?callable $fn): void {
        if (!(defined('PHPUNIT_TEST') && PHPUNIT_TEST) && !(defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING)) {
            throw new \coding_exception('simulate() is for tests only.');
        }
        if ($fn === null) {
            unset(self::$faults[$fault]);
        } else {
            self::$faults[$fault] = $fn;
        }
    }

    /**
     * Whether a question usage is the run's activity's: component mod_adaptivequiz and the activity's context (order of
     * 01.12.2026 §2.3/§3.1). One read of the usage by its key; the context from the cache.
     *
     * @param int $qubaid The usage.
     * @param int $runid The run.
     * @return string '' when it is, else why not: quba-missing, quba-foreign-component, quba-context-unknown,
     *     quba-foreign-context.
     */
    public static function usage_belongs(int $qubaid, int $runid): string {
        global $DB;

        $usage = $qubaid > 0 ? $DB->get_record('question_usages', ['id' => $qubaid], 'id, contextid, component') : false;
        if (!$usage) {
            return 'quba-missing';
        }
        if ((string) $usage->component !== 'mod_adaptivequiz') {
            return 'quba-foreign-component';
        }
        $cmid = (int) $DB->get_field('local_catquizlab_run', 'testcmid', ['id' => $runid]);
        $context = $cmid > 0 ? \context_module::instance($cmid, IGNORE_MISSING) : false;
        if (!$context) {
            return 'quba-context-unknown';
        }

        return (int) $usage->contextid === (int) $context->id ? '' : 'quba-foreign-context';
    }

    /**
     * resolve(), letting a database error through.
     *
     * @param int $sittingid The sitting.
     * @param int $qubaid The question usage the caller sees, or 0.
     * @return array<mixed> As resolve().
     */
    protected static function resolve_unguarded(int $sittingid, int $qubaid): array {
        global $DB;

        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $sittingid], 'id, runid, personid, engineattemptid');
        if (!$sitting) {
            return self::none(self::SITTING_NOT_FOUND);
        }
        // Without the activity module there is no activity attempt to find. Asked of the plugin, not of the database: the
        // database's answer was the list of all its tables, for every answer of every sitting (#183 AK04).
        if (!environment::adaptivequiz_available()) {
            return self::none(self::NO_ENGINE_ATTEMPT);
        }
        [$userid, $instance, $why] = self::owner($sitting);
        if ($why !== '') {
            return self::none($why);
        }
        $bound = (int) ($sitting->engineattemptid ?? 0);
        if ($bound > 0) {
            $attempt = $DB->get_record(
                'adaptivequiz_attempt',
                ['id' => $bound],
                'id, userid, instance, uniqueid, attemptstate, questionsattempted, timemodified'
            );
            $why = self::foreign($attempt, $userid, $instance);
            if ($why !== '' || !$attempt) {
                return self::none($why, $bound);
            }
            $answer = self::describe($attempt, true);
        } else {
            // Attempts an explicit decision retired from the sitting are no candidates (a new generation, #173).
            [$notretired, $params] = self::not_retired($sittingid);
            $candidates = $DB->get_records_select(
                'adaptivequiz_attempt',
                'instance = :instance AND userid = :userid' . $notretired,
                ['instance' => $instance, 'userid' => $userid] + $params,
                'id ASC',
                'id, userid, instance, uniqueid, attemptstate, questionsattempted, timemodified',
                0,
                2
            );
            if ($candidates === []) {
                return self::none(self::NO_ENGINE_ATTEMPT);
            }
            if (count($candidates) > 1) {
                return self::none(self::AMBIGUOUS);
            }
            $answer = self::describe(reset($candidates), false);
        }
        if ($answer['found'] && $qubaid > 0 && $qubaid !== $answer['qubaid']) {
            return ['qubaid' => $answer['qubaid']] + self::none(self::QUBA_MISMATCH, $answer['engineattemptid']);
        }

        return $answer;
    }

    /**
     * Bind the activity attempt behind the usage the browser shows to the sitting, or confirm the binding (#173).
     *
     * Call with the sitting's lock held (lock order: docs/dev/locks.md). Only the execution holding the lease may bind
     * (lease_fence: this worker, this execution, a lease that has not run out). Before anything is written, everything
     * the binding asserts is checked against the server (R2-P0-1, #173 AK09): the activity attempt behind the usage
     * exists and is the sitting's account's on the run's activity, it is not retired from the sitting, its question
     * usage exists, is the activity module's and lies in the activity's context, its count is a whole number, and —
     * for a first binding — the host has it in progress and the account has no other attempt on the activity. Each
     * refusal says which way it fails and writes nothing. The write itself is conditional on the sitting as checked
     * (still unbound, same execution, same lease holder, running): a sitting changed in between is refused
     * (bind-lost), a write the database failed on is unknown and transient (bind-write-unknown), never a silent
     * success.
     *
     * @param int $sittingid The sitting.
     * @param int $qubaid The question usage the browser shows.
     * @param string $workerid The calling worker.
     * @param int $execution The execution's identity (the claim's "executionid").
     * @return array<mixed> As resolve(), plus 'newly' (true when this call made the binding) and 'fence' (why the caller does
     *     not hold the lease, '' when it does).
     */
    public static function bind(int $sittingid, int $qubaid, string $workerid, int $execution): array {
        $writing = false;
        try {
            return static::bind_unguarded($sittingid, $qubaid, $workerid, $execution, $writing);
        } catch (\dml_exception $e) {
            // Before the write nothing was decided (transient, as resolve()); on the write it is not known whether the
            // binding was stored — the next call reads it.
            return self::none($writing ? self::BIND_WRITE_UNKNOWN : self::LOOKUP_FAILED) + ['newly' => false, 'fence' => ''];
        }
    }

    /**
     * bind(), letting a database error through.
     *
     * @param int $sittingid The sitting.
     * @param int $qubaid The question usage the browser shows.
     * @param string $workerid The calling worker.
     * @param int $execution The execution's identity.
     * @param bool $writing Set to true right before the write of a first binding.
     * @return array<mixed> As bind().
     */
    protected static function bind_unguarded(int $sittingid, int $qubaid, string $workerid, int $execution, bool &$writing): array {
        global $DB;

        $refuse = static fn(string $why, int $attemptid = 0, string $fence = ''): array => self::none($why, $attemptid)
            + ['newly' => false, 'fence' => $fence];
        $sitting = $DB->get_record(
            'local_catquizlab_attempt',
            ['id' => $sittingid],
            'id, runid, personid, engineattemptid, status, leaseowner, executionid, leaseexpires'
        );
        if (!$sitting) {
            return $refuse(self::SITTING_NOT_FOUND);
        }
        $fence = lease_fence::check($sitting, $workerid, $execution);
        if ($fence !== lease_fence::HOLDS) {
            return $refuse(self::NOT_LEASE_HOLDER, 0, $fence);
        }
        [$why, $shown, $userid, $instance] = self::classify_shown($sitting, $qubaid);
        if ($why !== '' || !$shown) {
            return $refuse($why, $shown ? (int) $shown->id : 0);
        }
        // Its count and usage as the readers will take them: a binding is only made to what describe() finds.
        $answer = self::describe($shown, true);
        if (!$answer['found']) {
            return $answer + ['newly' => false, 'fence' => ''];
        }
        $bound = (int) ($sitting->engineattemptid ?? 0);
        if ($bound > 0) {
            if ($bound !== (int) $shown->id) {
                return $refuse(self::IDENTITY_MISMATCH, $bound);
            }

            return $answer + ['newly' => false, 'fence' => ''];
        }
        // A first binding is made only to an attempt the host has in progress: one it ended is not this execution's to
        // take over (a sitting played before bindings existed is resolved, never bound, when it has ended).
        if ((string) $shown->attemptstate !== 'inprogress') {
            return $refuse(self::HOST_NOT_IN_PROGRESS, (int) $shown->id);
        }
        // Not bound yet: the attempt shown is the sitting's only if it is the account's only one on the activity —
        // apart from those an explicit decision retired from the sitting.
        [$notretired, $params] = self::not_retired($sittingid);
        $others = $DB->count_records_select(
            'adaptivequiz_attempt',
            'instance = :instance AND userid = :userid AND id <> :shown' . $notretired,
            ['instance' => $instance, 'userid' => $userid, 'shown' => (int) $shown->id] + $params
        );
        if ($others > 0) {
            return $refuse(self::AMBIGUOUS);
        }
        if (isset(self::$faults['beforebind'])) {
            (self::$faults['beforebind'])($sittingid);
        }
        // The write, on the sitting as it was checked: unbound, this execution, this lease holder, running.
        // Found by its id, not by an index on what is compared (COALESCE): see course_gate::closed_by_us().
        $writing = true;
        if (isset(self::$faults['bindwrite'])) {
            (self::$faults['bindwrite'])($sittingid);
        }
        $DB->execute(
            'UPDATE {local_catquizlab_attempt}
                SET engineattemptid = :shown
              WHERE id = :id AND (engineattemptid IS NULL OR engineattemptid = 0)
                AND executionid = :execution AND leaseowner = :owner AND COALESCE(status, 0) = :running',
            ['shown' => (int) $shown->id, 'id' => $sittingid, 'execution' => $execution, 'owner' => $workerid,
                'running' => attempt_scheduler::STATUS_RUNNING]
        );
        run_revision::bump_attempts($sittingid);
        $writing = false;
        $after = $DB->get_record(
            'local_catquizlab_attempt',
            ['id' => $sittingid],
            'id, engineattemptid, status, leaseowner, executionid, leaseexpires'
        );
        if (!$after) {
            // Gone in between: no lease this execution could still hold (the worker's lease:lost).
            return $refuse(self::NOT_LEASE_HOLDER, 0, lease_fence::NOT_RUNNING);
        }
        if ((int) $after->engineattemptid !== (int) $shown->id) {
            // Changed in between: a lease this execution no longer holds is said as such (the worker's lease:lost),
            // anything else is a binding lost to another writer.
            $fence = lease_fence::check($after, $workerid, $execution);
            if ($fence !== lease_fence::HOLDS) {
                return $refuse(self::NOT_LEASE_HOLDER, 0, $fence);
            }

            return $refuse(self::BIND_LOST, (int) $after->engineattemptid);
        }

        return $answer + ['newly' => true, 'fence' => ''];
    }

    /**
     * What the server says about a question usage shown for a sitting, without a lease and without writing (#173 DoD05).
     *
     * The same checks bind() makes before it looks at a binding — the sitting's account and activity, the activity
     * attempt behind the usage (missing, another account's, another activity's), retired from the sitting, the usage
     * itself — for a reader that holds no lease: an upgrade check reading what an older version left, an audit.
     *
     * @param int $sittingid The sitting.
     * @param int $qubaid The question usage shown.
     * @return string '' when the usage is one of the account's attempts on the run's activity, else why not (a reason
     *     code of this class; LOOKUP_FAILED when the database could not be asked).
     */
    public static function shown(int $sittingid, int $qubaid): string {
        global $DB;

        try {
            $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $sittingid], 'id, runid, personid, engineattemptid');
            if (!$sitting) {
                return self::SITTING_NOT_FOUND;
            }

            return self::classify_shown($sitting, $qubaid)[0];
        } catch (\dml_exception $e) {
            return self::LOOKUP_FAILED;
        }
    }

    /**
     * The checks of a usage shown for a sitting, shared by bind() and shown().
     *
     * @param \stdClass $sitting The sitting (id, runid, personid).
     * @param int $qubaid The question usage shown.
     * @return array{0: string, 1: \stdClass|false, 2: int, 3: int} Why not ('' when it is the account's on the
     *     activity), the activity attempt behind the usage (false when there is none), the account, the activity.
     */
    protected static function classify_shown(\stdClass $sitting, int $qubaid): array {
        global $DB;

        [$userid, $instance, $why] = self::owner($sitting);
        if ($why !== '') {
            return [$why, false, 0, 0];
        }
        $shown = $qubaid > 0 ? $DB->get_record(
            'adaptivequiz_attempt',
            ['uniqueid' => $qubaid],
            'id, userid, instance, uniqueid, attemptstate, questionsattempted, timemodified'
        ) : false;
        // Not one of the account's attempts on the activity: which way it is not, said apart (#173 AK09).
        $why = self::foreign($shown, $userid, $instance);
        if ($why !== '' || !$shown) {
            return [$why, false, $userid, $instance];
        }
        if (in_array((int) $shown->id, self::retired((int) $sitting->id), true)) {
            return [self::RETIRED, $shown, $userid, $instance];
        }
        // The usage itself: there, the activity module's, in the activity's context (R2-P0-1).
        $why = self::usage_belongs((int) $shown->uniqueid, (int) $sitting->runid);

        return [$why, $shown, $userid, $instance];
    }

    /**
     * The engine attempt a finished report may be collected from (#173): the sitting's own, and complete.
     *
     * Fail-closed (re-audit 27.11.2026). Until 0.7.84 a sitting without an account or an activity, or an installation
     * without the activity module, had its reported attempt collected as reported, unchecked. A sitting whose owner,
     * activity or attempt cannot be established is now not collected: it is held with the reason. Collected is only
     * an attempt that is the sitting's (bound, or the account's only one on the activity), is the one the report
     * names when it names one, and is complete on the server — the worker's word that it saw the finish page does
     * not stand in for the engine's own state. Whether the trace is whole the collector decides (#138).
     *
     * @param int $sittingid The sitting.
     * @param int $reported The engine attempt the worker reported, 0 when it had none.
     * @return array{id: int, reason: string} The attempt to collect, or 0 and why not.
     */
    public static function for_collection(int $sittingid, int $reported): array {
        $state = self::resolve($sittingid);
        // An attempt of the sitting that the engine completed, whose question usage is gone, is collected: the trace
        // is missing, and that is the collector's to say (#138), not an identity problem (#173 AK09).
        if (!$state['found'] && !self::ended_without_usage($state)) {
            return ['id' => 0, 'reason' => (string) $state['reason']];
        }
        if ($reported > 0 && $reported !== (int) $state['engineattemptid']) {
            return ['id' => 0, 'reason' => self::IDENTITY_MISMATCH];
        }
        if ($state['state'] !== 'complete') {
            return ['id' => 0, 'reason' => self::NOT_COMPLETE];
        }

        return ['id' => (int) $state['engineattemptid'], 'reason' => ''];
    }

    /**
     * The sitting's engine attempt as the server reads it now, for the history (#176 AK02, re-audit 27.11.2026).
     *
     * The server's own numbers, read by the server at the moment it decides — never the worker's count: engine
     * attempt, question usage, whether it is bound, its state, the count the engine stored, the slots presented, when
     * and on which path it was read.
     *
     * @param int $sittingid The sitting.
     * @param string $source The path that read it (job_complete, sitting_bind, lease-recovery, fenced-report-recovery).
     * @return array<mixed>
     */
    public static function snapshot(int $sittingid, string $source): array {
        $state = self::resolve($sittingid);
        $now = microtime(true);

        return [
            'at' => gmdate('Y-m-d\TH:i:s', (int) $now) . sprintf('.%03dZ', (int) (($now - floor($now)) * 1000)),
            'source' => $source,
            'found' => (bool) $state['found'],
            'reason' => (string) $state['reason'],
            'engineattemptid' => (int) $state['engineattemptid'],
            'qubaid' => (int) $state['qubaid'],
            'bound' => (bool) $state['bound'],
            'state' => (string) $state['state'],
            'questionsattempted' => (int) $state['questionsattempted'],
            'slots' => (int) $state['slots'],
        ];
    }

    /**
     * The engine attempts an explicit recovery decision retired from a sitting (local_catquizlab_retired).
     *
     * @param int $sittingid The sitting.
     * @return int[]
     */
    public static function retired(int $sittingid): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_catquizlab_retired')) {
            return [];
        }

        return array_map('intval', $DB->get_fieldset_select(
            'local_catquizlab_retired',
            'engineattemptid',
            'attemptid = :attemptid',
            ['attemptid' => $sittingid]
        ));
    }

    /**
     * A condition leaving out the retired attempts of a sitting, for a select on adaptivequiz_attempt.
     *
     * @param int $sittingid The sitting.
     * @return array{0: string, 1: array<mixed>} ' AND id NOT IN (...)' or '', and its parameters.
     */
    protected static function not_retired(int $sittingid): array {
        global $DB;

        $retired = self::retired($sittingid);
        if ($retired === []) {
            return ['', []];
        }
        [$sql, $params] = $DB->get_in_or_equal($retired, SQL_PARAMS_NAMED, 'retired', false);

        return [' AND id ' . $sql, $params];
    }

    /**
     * An activity attempt as the worker and the reports read it.
     *
     * @param \stdClass $attempt The adaptivequiz_attempt row.
     * @param bool $bound Whether it is the sitting's bound attempt.
     * @return array<mixed>
     */
    protected static function describe(\stdClass $attempt, bool $bound): array {
        global $DB;

        $count = $attempt->questionsattempted;
        if (!is_numeric($count) || (int) $count < 0 || (string) (int) $count !== trim((string) $count)) {
            return self::none(self::INVALID_COUNT, (int) $attempt->id);
        }
        $qubaid = (int) $attempt->uniqueid;
        // An attempt is found only with its question usage (#173 AK09): an attempt row alone has no answers to count,
        // continue or collect.
        if ($qubaid <= 0 || !$DB->record_exists('question_usages', ['id' => $qubaid])) {
            // Not found, but said with what is known of the attempt: a complete one is still collected, and the
            // collector finds no trace (#138 waits for it or gives it up) — the engine has ended it.
            return ['state' => (string) $attempt->attemptstate, 'bound' => $bound, 'timemodified' => (int) $attempt->timemodified]
                + self::none(self::QUBA_MISSING, (int) $attempt->id);
        }
        $slots = self::$countslots ? $DB->count_records('question_attempts', ['questionusageid' => $qubaid]) : -1;

        return [
            'found' => true,
            'reason' => '',
            'engineattemptid' => (int) $attempt->id,
            'qubaid' => $qubaid,
            'bound' => $bound,
            'state' => (string) $attempt->attemptstate,
            'questionsattempted' => (int) $count,
            'slots' => $slots,
            'timemodified' => (int) $attempt->timemodified,
        ];
    }

    /**
     * An attempt of the sitting that the engine completed and whose question usage is gone (#173 AK09, #138): not
     * found — nothing to continue or answer — but ended; collected, and the collector says the trace is missing.
     *
     * @param mixed[] $state As resolve().
     * @return bool
     */
    public static function ended_without_usage(array $state): bool {
        return ($state['reason'] ?? '') === self::QUBA_MISSING && ($state['state'] ?? '') === 'complete';
    }

    /**
     * Why an activity attempt is not one of the sitting's account on the run's activity, '' when it is (#173 AK09).
     *
     * @param \stdClass|false $attempt The adaptivequiz_attempt row, false when there is none.
     * @param int $userid The sitting's account.
     * @param int $instance The run's activity instance.
     * @return string ENGINE_ATTEMPT_MISSING, FOREIGN_USER, FOREIGN_INSTANCE or ''.
     */
    protected static function foreign($attempt, int $userid, int $instance): string {
        if (!$attempt) {
            return self::ENGINE_ATTEMPT_MISSING;
        }
        if ((int) $attempt->userid !== $userid) {
            return self::FOREIGN_USER;
        }
        if ((int) $attempt->instance !== $instance) {
            return self::FOREIGN_INSTANCE;
        }

        return '';
    }

    /**
     * Nothing found, and why.
     *
     * @param string $reason The reason code.
     * @param int $engineattemptid The attempt it concerns, when there is one.
     * @return array<mixed>
     */
    protected static function none(string $reason, int $engineattemptid = 0): array {
        return ['found' => false, 'reason' => $reason, 'engineattemptid' => $engineattemptid, 'qubaid' => 0,
            'bound' => false, 'state' => '', 'questionsattempted' => 0, 'slots' => 0, 'timemodified' => 0];
    }
}
