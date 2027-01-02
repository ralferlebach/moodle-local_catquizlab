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
 * Who may be in a course while its structure is changed (#217): nobody of the lab.
 *
 * Setting a run up adds an activity to the course other runs are being played in. Moodle writes the course's structure
 * into a cache all processes share while the change is still uncommitted, so a page opened at that moment can fail with
 * "Invalid course module ID" (CLARA, 29.12.2026). Changes of the course were serialised among each other; the workers had
 * no part in it. Here they have.
 *
 * One row per course says what may happen in it:
 * - open: sittings are handed out and played;
 * - closing: no sitting of the course is handed out, and one being played holds at its next question. Nothing has been
 *   changed yet. A sitting holds between two pages: the worker asks the server for every answer and is told to wait
 *   instead, which it can only be told while it has no request under way. That answer is recorded; it is the proof;
 * - changing: every sitting of the course holds or has ended; the change is made and committed;
 * - checking: committed or undone; the structure is read anew and compared with the database before anybody goes on.
 *
 * Every closing has a generation of its own. Each step is written only where owner and generation are still the ones that
 * closed the gate, so that a process that comes back late changes nothing. The changing process holds the course's lock of
 * the database connection until the gate is open again: if somebody else can take that lock, the connection — and with it
 * an uncommitted change — is gone. That, and not the time gone by, is what recover() goes by. Only a closing that never
 * got as far as a change is given up after a time: there is nothing to be undone.
 *
 * No lock is held while the sittings are waited for, and none across a request to the site. Other courses are not
 * touched. A sitting that holds keeps its engine attempt, its answers and its lease.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_gate {
    /** @var string Sittings are handed out and played. */
    public const OPEN = 'open';

    /** @var string A change is asked for: nothing is handed out, what is played holds at its next question. */
    public const CLOSING = 'closing';

    /** @var string Nobody is in the course: it is being changed. */
    public const CHANGING = 'changing';

    /** @var string Changed or undone: what the pages will see is compared with the database. */
    public const CHECKING = 'checking';

    /** @var int Seconds a change waits for the sittings of the course to hold. */
    public const WAIT = 45;

    /** @var int Seconds a sitting still counts after its lease has run out: a heartbeat may have read its clock just before. */
    public const LAPSED = 5;

    /** @var int Seconds after which a closing that changed nothing is given up for its owner. */
    public const GIVE_UP = 120;

    /** @var int Seconds after which a held sitting asks again. */
    public const ASK_AGAIN = 1;

    /** @var int Sittings of the course whose view of their activity is checked before it is opened. */
    protected const SAMPLE = 5;

    /** @var string The refusal a worker holds on. */
    public const REFUSAL = 'course-changing';

    /** @var string[] Error codes of change() that pass: nothing was changed, or what was is there and only not seen yet. */
    public const PASSING = ['container:sectionbusy', 'container:gatelost', 'container:notseen'];

    /** @var int|null Another waiting time, for tests; null in production. */
    public static ?int $wait = null;

    /** @var callable|null Tests only: called with the name of each step and the gate. */
    public static $step = null;

    /** @var array<int, bool> The courses whose gate this process holds closed. */
    protected static array $mine = [];

    /**
     * The gate of a course; made where there is none.
     *
     * @param int $courseid The course.
     * @return \stdClass
     */
    public static function of(int $courseid): \stdClass {
        global $DB;

        $gate = $DB->get_record('local_catquizlab_coursegate', ['courseid' => $courseid]);
        if ($gate) {
            return $gate;
        }
        try {
            $DB->insert_record('local_catquizlab_coursegate', (object) ['courseid' => $courseid, 'state' => self::OPEN,
                'generation' => 0, 'timechanged' => time()]);
        } catch (\dml_write_exception $e) {
            // Two at once: one of them made it. Inside a transaction the database has given that up as a whole.
            if ($DB->is_transaction_started()) {
                throw $e;
            }
        }

        return $DB->get_record('local_catquizlab_coursegate', ['courseid' => $courseid], '*', MUST_EXIST);
    }

    /**
     * Whether a sitting of the course may be handed out: asked in the claim's own transaction.
     *
     * A shared locking read: a change that closes the gate waits for this claim's commit and then sees the sitting as being
     * played, or was first and is seen here.
     *
     * @param int $courseid The course.
     * @return bool
     */
    public static function admits(int $courseid): bool {
        global $DB;

        if ($courseid <= 0) {
            return true;
        }
        $sql = 'SELECT state FROM {local_catquizlab_coursegate} WHERE courseid = :courseid';
        if ($DB->is_transaction_started()) {
            $family = $DB->get_dbfamily();
            $sql .= $family === 'postgres' ? ' FOR SHARE' : ($family === 'mysql' ? ' LOCK IN SHARE MODE' : '');
        }
        $state = $DB->get_field_sql($sql, ['courseid' => $courseid]);

        return $state === false || $state === self::OPEN;
    }

    /**
     * Whether a sitting has to hold now; that it does is recorded.
     *
     * Asked where the worker has no request to the site under way: when it asks for the answer to the question it shows.
     * It asks nothing of the site until it is told to go on.
     *
     * @param int $runid The run.
     * @param int $attemptid The sitting.
     * @param int $executionid The execution playing it.
     * @return bool
     */
    public static function holds(int $runid, int $attemptid, int $executionid): bool {
        global $DB;

        $gate = $DB->get_record_sql(
            'SELECT g.id, g.courseid, g.generation, g.state
               FROM {local_catquizlab_run} r
               JOIN {local_catquizlab_coursegate} g ON g.courseid = r.courseid
              WHERE r.id = :runid AND g.state <> :open',
            ['runid' => $runid, 'open' => self::OPEN]
        );
        if (!$gate) {
            return false;
        }
        $hold = ['courseid' => $gate->courseid, 'generation' => $gate->generation, 'executionid' => $executionid];
        if (!$DB->record_exists('local_catquizlab_gatehold', $hold)) {
            $DB->insert_record('local_catquizlab_gatehold', (object) ($hold + ['attemptid' => $attemptid,
                'timecreated' => time()]));
        }

        return true;
    }

    /**
     * Change the structure of a course while nobody of the lab is in it.
     *
     * @param int $courseid The course.
     * @param string $what What is done, for the log: addactivity, addsection, deleteactivity, visibility.
     * @param callable $change Makes the change and returns its result.
     * @param int $runid The run it is made for, or 0.
     * @param callable|null $expect From the result: the course modules that must be there (positive) or gone (negative).
     * @return mixed What the change returned.
     * @throws \moodle_exception 'container:sectionbusy' where the course is not free: nothing was changed, to be tried again.
     */
    public static function change(int $courseid, string $what, callable $change, int $runid = 0, ?callable $expect = null): mixed {
        global $DB;

        if (isset(self::$mine[$courseid])) {
            // A step of a change under way in this process.
            return $change();
        }
        $within = $DB->is_transaction_started();
        if ($within && !(defined('PHPUNIT_TEST') && PHPUNIT_TEST)) {
            // Opened inside somebody else's transaction it would be open before the change is committed.
            throw new \coding_exception('The structure of a course is changed in a transaction of its own (#217).');
        }

        $start = microtime(true);
        $reads = $DB->perf_get_queries();
        $gate = self::close($courseid, $what, $runid);
        course_structure::misses();
        self::$mine[$courseid] = true;
        $line = ['generation' => (int) $gate->generation, 'what' => $what];
        $lock = null;
        $settled = false;
        try {
            self::step('closed', $gate);
            $waiting = self::wait_for_sittings($gate);
            $line['waitms'] = (int) round((microtime(true) - $start) * 1000);
            $line['held'] = $DB->count_records('local_catquizlab_gatehold', ['courseid' => $courseid,
                'generation' => $gate->generation]);
            if ($waiting !== []) {
                self::open($gate, self::CLOSING, $line + ['given' => 'sittings', 'sittings' => count($waiting)]);
                $settled = true;
                self::log($runid, $line + ['ok' => false, 'why' => 'sittings', 'sittings' => count($waiting)]);
                throw new \moodle_exception('container:sectionbusy', 'local_catquizlab');
            }
            $lock = self::lock($courseid, test_provisioner::$busywait);
            if ($lock === null || !self::to($gate, self::CLOSING, self::CHANGING)) {
                // Another change of an older kind has the course, or this closing was given up meanwhile.
                self::open($gate, self::CLOSING, $line + ['given' => 'lock']);
                $settled = true;
                throw new \moodle_exception('container:sectionbusy', 'local_catquizlab');
            }
            $line['lockms'] = (int) round((microtime(true) - $start) * 1000) - $line['waitms'];
            self::step('changing', $gate);
            $begun = microtime(true);
            $error = null;
            $result = null;
            try {
                $result = $change();
            } catch (\Throwable $e) {
                $error = $e;
                if (!$within) {
                    // Undone here, not when the process ends: what is recorded about the failure must stay.
                    $DB->force_transaction_rollback();
                }
                core_compat::forget_course_structure($courseid);
            }
            if ($error === null && !$within && $DB->is_transaction_started()) {
                $DB->force_transaction_rollback();
                core_compat::forget_course_structure($courseid);
                $error = new \coding_exception('A change of the course left its transaction open; it was undone.');
            }
            $line['changems'] = (int) round((microtime(true) - $begun) * 1000);
            $begun = microtime(true);
            if (!self::to($gate, self::CHANGING, self::CHECKING)) {
                $settled = true;
                throw new \moodle_exception('container:gatelost', 'local_catquizlab');
            }
            self::step($error === null ? 'changed' : 'undone', $gate);
            $seen = self::seen($courseid, $error === null && $expect !== null ? (array) $expect($result) : []);
            $line += ['checkms' => (int) round((microtime(true) - $begun) * 1000), 'queries' => $DB->perf_get_queries() - $reads,
                'ok' => $error === null, 'seen' => $seen['ok']] + course_structure::misses();
            if (course_structure::is_only_locked($error)) {
                $line['why'] = 'structure-locked';
            }
            if (!$seen['ok']) {
                // Not opened on a view that does not hold: the tick looks again (recover()).
                $line['why'] = $seen['why'];
                self::note($gate, $line);
                $settled = true;
                self::log($runid, $line);
                throw $error ?? new \moodle_exception('container:notseen', 'local_catquizlab', '', $seen['why']);
            }
            self::open($gate, self::CHECKING, $line);
            $settled = true;
            self::log($runid, $line);
            if ($error !== null) {
                throw $error;
            }

            return $result;
        } finally {
            if (!$settled) {
                // Ended by something else than the change: a closing is taken back, anything later is recover()'s.
                self::open($gate, self::CLOSING, $line + ['given' => 'error']);
            }
            unset(self::$mine[$courseid]);
            if ($lock !== null) {
                $lock->release();
            }
        }
    }

    /**
     * Gates whose owner is gone, opened again after a look at the course.
     *
     * @return int How many were opened.
     */
    public static function recover(): int {
        global $DB;

        // A sitting that read the gate closed may note its hold just after the gate was opened. Such a row counts for nothing
        // (a hold is valid for its generation alone) and is taken away here; the generation keeps a closing begun meanwhile.
        $left = $DB->get_records_sql(
            'SELECT DISTINCT g.courseid, g.generation
               FROM {local_catquizlab_coursegate} g
               JOIN {local_catquizlab_gatehold} h ON h.courseid = g.courseid AND h.generation <= g.generation
              WHERE g.state = ?',
            [self::OPEN]
        );
        foreach ($left as $row) {
            $DB->delete_records_select('local_catquizlab_gatehold', 'courseid = ? AND generation <= ?', [$row->courseid,
                $row->generation]);
        }

        $opened = 0;
        $gates = $DB->get_records_select('local_catquizlab_coursegate', 'state <> ?', [self::OPEN], 'id');
        foreach ($gates as $gate) {
            if (isset(self::$mine[(int) $gate->courseid])) {
                continue;
            }
            if ($gate->state === self::CLOSING) {
                // Nothing has been changed and nothing can be: the owner's next step is refused from here on.
                if ((int) $gate->timechanged < time() - self::GIVE_UP) {
                    $opened += (int) self::open($gate, self::CLOSING, ['given' => 'owner']);
                }
                continue;
            }
            $lock = self::lock((int) $gate->courseid, 0);
            if ($lock === null) {
                // Its owner's connection is there: still at it.
                continue;
            }
            try {
                if (!self::lock_is_proof() && self::may_live((string) $gate->owner)) {
                    continue;
                }
                core_compat::forget_course_structure((int) $gate->courseid);
                $seen = self::seen((int) $gate->courseid, []);
                if ($seen['ok']) {
                    $opened += (int) self::open($gate, (string) $gate->state, ['given' => 'owner', 'seen' => true]);
                    self::log((int) $gate->runid, ['generation' => (int) $gate->generation, 'what' => (string) $gate->what,
                        'ok' => false, 'why' => 'owner-gone', 'seen' => true] + course_structure::misses());
                }
            } catch (\moodle_exception $e) {
                if (!course_structure::is_only_locked($e)) {
                    throw $e;
                }
                // Looked at again with the next tick; the gates of other courses do not wait for this one.
                continue;
            } finally {
                $lock->release();
            }
        }

        return $opened;
    }

    /**
     * What the gates that are not open are about, for the live overview.
     *
     * @return array<int, array<string, mixed>> Course => state, what, runid, since, sittings held.
     */
    public static function closed(): array {
        global $DB;

        $gates = $DB->get_records_sql('SELECT g.id, g.courseid, g.state, g.what, g.runid, g.timechanged, COUNT(h.id) AS held
              FROM {local_catquizlab_coursegate} g
         LEFT JOIN {local_catquizlab_gatehold} h ON h.courseid = g.courseid AND h.generation = g.generation
             WHERE g.state <> ?
          GROUP BY g.id, g.courseid, g.state, g.what, g.runid, g.timechanged ORDER BY g.id', [self::OPEN]);
        $out = [];
        foreach ($gates as $gate) {
            $out[(int) $gate->courseid] = ['state' => (string) $gate->state, 'what' => (string) $gate->what,
                'runid' => (int) $gate->runid, 'since' => (int) $gate->timechanged, 'held' => (int) $gate->held];
        }

        return $out;
    }

    /**
     * Whether what the pages of a course will see is what the database holds.
     *
     * @param int $courseid The course.
     * @param int[] $modules Course modules that must be there (positive) or gone (negative).
     * @return array{ok: bool, why: string}
     */
    public static function seen(int $courseid, array $modules): array {
        global $DB;

        $why = '';
        for ($try = 0; $try < 3; $try++) {
            if ($try > 0) {
                core_compat::forget_course_structure($courseid);
            }
            \course_modinfo::clear_instance_cache($courseid);
            if (!$DB->record_exists('course', ['id' => $courseid])) {
                // Deleted as a whole: nothing to be seen, nobody to see it.
                return ['ok' => true, 'why' => ''];
            }
            $stored = array_map('intval', $DB->get_fieldset_select(
                'course_modules',
                'id',
                'course = ? AND deletioninprogress = 0',
                [$courseid]
            ));
            try {
                $cms = course_structure::of($courseid)->get_cms();
            } catch (\moodle_exception $e) {
                if (!course_structure::is_only_locked($e)) {
                    throw $e;
                }
                // Nobody could look: that is no view that holds, and none that does not (course_structure).
                return ['ok' => false, 'why' => 'structure-locked'];
            }
            $shown = array_map('intval', array_keys(array_filter(
                $cms,
                static fn(\cm_info $cm): bool => (int) $cm->deletioninprogress === 0
            )));
            $why = array_diff($stored, $shown) !== [] ? 'module-not-shown'
                : (array_diff($shown, $stored) !== [] ? 'module-gone' : '');
            foreach ($modules as $cmid) {
                if (in_array(abs($cmid), $stored, true) !== $cmid > 0) {
                    return ['ok' => false, 'why' => $cmid > 0 ? 'change-lost' : 'still-there'];
                }
            }
            if ($why === '') {
                $why = self::unreachable($courseid);
            }
            if ($why === '') {
                return ['ok' => true, 'why' => ''];
            }
        }

        return ['ok' => false, 'why' => $why];
    }

    /**
     * Whether some of the people who hold in the course would find their activity.
     *
     * @param int $courseid The course.
     * @return string Why not, or ''.
     */
    protected static function unreachable(int $courseid): string {
        global $DB;

        $sittings = $DB->get_records_sql(
            'SELECT a.id, r.testcmid, p.moodleuserid
               FROM {local_catquizlab_attempt} a
               JOIN {local_catquizlab_run} r ON r.id = a.runid
               JOIN {local_catquizlab_person} p ON p.id = a.personid
               JOIN {course_modules} cm ON cm.id = r.testcmid
              WHERE r.courseid = :courseid AND a.status = :running AND p.moodleuserid > 0',
            ['courseid' => $courseid, 'running' => attempt_scheduler::STATUS_RUNNING],
            0,
            self::SAMPLE
        );
        foreach ($sittings as $sitting) {
            if (!\core_availability\info_module::is_user_visible((int) $sitting->testcmid, (int) $sitting->moodleuserid, false)) {
                return 'activity-not-reachable';
            }
        }

        return '';
    }

    /**
     * Close a gate.
     *
     * @param int $courseid The course.
     * @param string $what What for.
     * @param int $runid The run.
     * @return \stdClass The gate as closed.
     * @throws \moodle_exception 'container:sectionbusy' when another change has it.
     */
    protected static function close(int $courseid, string $what, int $runid): \stdClass {
        // Another change of the course is waited for, without a lock and not for ever.
        $until = microtime(true) + test_provisioner::$busywait;
        do {
            $gate = self::of($courseid);
            if ($gate->state !== self::OPEN) {
                self::recover();
                $gate = self::of($courseid);
            }
            $closed = $gate->state === self::OPEN ? self::closed_by_us($gate, $what, $runid) : null;
            if ($closed !== null) {
                return $closed;
            }
            // Not in step with the others that wait.
            usleep(random_int(100000, 300000));
        } while (microtime(true) < $until);
        throw new \moodle_exception('container:sectionbusy', 'local_catquizlab');
    }

    /**
     * Close an open gate, if nobody else does at the same moment.
     *
     * @param \stdClass $gate The gate as read.
     * @param string $what What for.
     * @param int $runid The run.
     * @return \stdClass|null The gate as closed, or null.
     */
    protected static function closed_by_us(\stdClass $gate, string $what, int $runid): ?\stdClass {
        global $DB;

        $next = clone $gate;
        $next->state = self::CLOSING;
        $next->generation = (int) $gate->generation + 1;
        $next->owner = gethostname() . '|' . getmypid() . '|' . random_string(12);
        $next->what = $what;
        $next->runid = $runid;
        $next->timechanged = time();
        // Compared and set in one statement: of two that close it at once one finds it open. It waits for the claims that
        // hold the row (admits()).
        // The state is compared through COALESCE, so that the row is found by its id and not by the index on the state: two
        // that found it there and moved it in that index at once ended in a deadlock on MariaDB, and one setup failed with a
        // database error (CI of 31.12.2026).
        $DB->execute(
            "UPDATE {local_catquizlab_coursegate}
                SET state = :state, generation = :generation, owner = :owner, what = :what, runid = :runid, timechanged = :now
              WHERE id = :id AND COALESCE(state, '') = :open AND generation = :before",
            ['state' => $next->state, 'generation' => $next->generation, 'owner' => $next->owner, 'what' => $what,
                'runid' => $runid, 'now' => $next->timechanged, 'id' => $gate->id, 'open' => self::OPEN,
                'before' => $gate->generation]
        );
        $now = $DB->get_record('local_catquizlab_coursegate', ['id' => $gate->id], '*', MUST_EXIST);

        return $now->owner === $next->owner ? $now : null;
    }

    /**
     * Wait until every sitting being played in the course holds or has ended.
     *
     * A sitting whose lease has run out does not count: the server refuses whatever its execution asks from then on, and
     * applies nothing it reports (#173). Renewed is a lease in its last second too, and by a process that read the clock a
     * moment before it writes; so it counts for some seconds more (LAPSED), and a renewal is never overlooked (#217).
     *
     * @param \stdClass $gate The gate.
     * @return int[] The sittings that do neither when the time is over.
     */
    protected static function wait_for_sittings(\stdClass $gate): array {
        global $DB;

        $until = microtime(true) + (self::$wait ?? self::WAIT);
        do {
            $waiting = $DB->get_fieldset_sql(
                'SELECT a.id
                   FROM {local_catquizlab_attempt} a
                   JOIN {local_catquizlab_run} r ON r.id = a.runid
              LEFT JOIN {local_catquizlab_gatehold} h
                     ON h.courseid = r.courseid AND h.generation = :generation AND h.executionid = a.executionid
                  WHERE r.courseid = :courseid AND a.status = :running AND a.leaseexpires >= :now AND h.id IS NULL',
                ['generation' => $gate->generation, 'courseid' => $gate->courseid,
                    'running' => attempt_scheduler::STATUS_RUNNING, 'now' => time() - self::LAPSED]
            );
            if ($waiting === []) {
                return [];
            }
            self::step('waiting', $gate);
            usleep(250000);
        } while (microtime(true) < $until);

        return array_map('intval', $waiting);
    }

    /**
     * Take the gate one step further, where it is still this owner's and at that step.
     *
     * @param \stdClass $gate The gate as closed.
     * @param string $from The step it is at.
     * @param string $to The next one.
     * @param mixed[]|null $line What to note.
     * @return bool Whether it was.
     */
    protected static function to(\stdClass $gate, string $from, string $to, ?array $line = null): bool {
        global $DB;

        $where = ['id' => $gate->id, 'owner' => $gate->owner, 'generation' => $gate->generation];
        $transaction = $DB->start_delegated_transaction();
        $sql = 'SELECT * FROM {local_catquizlab_coursegate} WHERE id = :id AND owner = :owner AND generation = :generation';
        $family = $DB->get_dbfamily();
        $sql .= in_array($family, ['postgres', 'mysql'], true) ? ' FOR UPDATE' : '';
        $row = $DB->get_record_sql($sql, $where);
        $ours = $row && $row->state === $from;
        if ($ours) {
            $DB->update_record('local_catquizlab_coursegate', (object) (['id' => $row->id, 'state' => $to,
                'timechanged' => time()] + ($line !== null ? ['detail' => (string) json_encode($line)] : [])));
            if ($to === self::OPEN) {
                $DB->delete_records_select(
                    'local_catquizlab_gatehold',
                    'courseid = ? AND generation <= ?',
                    [$gate->courseid, $gate->generation]
                );
            }
        }
        $transaction->allow_commit();

        return $ours;
    }

    /**
     * Open the gate.
     *
     * @param \stdClass $gate The gate.
     * @param string $from The step it is at.
     * @param mixed[] $line What happened.
     * @return bool Whether it was this owner's to open.
     */
    protected static function open(\stdClass $gate, string $from, array $line): bool {
        self::step('opening', $gate);
        $opened = self::to($gate, $from, self::OPEN, $line);
        if ($opened) {
            self::step('open', $gate);
        }

        return $opened;
    }

    /**
     * Note what a gate that stays closed waits for.
     *
     * @param \stdClass $gate The gate.
     * @param mixed[] $line What happened.
     * @return void
     */
    protected static function note(\stdClass $gate, array $line): void {
        self::to($gate, self::CHECKING, self::CHECKING, $line);
    }

    /**
     * The lock of a course's structure, held by the database connection of who changes it.
     *
     * @param int $courseid The course.
     * @param int $wait Seconds to wait.
     * @return \core\lock\lock|null
     */
    protected static function lock(int $courseid, int $wait): ?\core\lock\lock {
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_section')->get_lock('course' . $courseid, $wait);

        return $lock ?: null;
    }

    /**
     * Whether the site's locks end with the process that holds them.
     *
     * @return bool
     */
    protected static function lock_is_proof(): bool {
        return \core\lock\lock_config::get_lock_factory('local_catquizlab_section')->supports_auto_release();
    }

    /**
     * Whether the process that closed a gate may still be there, where the lock cannot say so.
     *
     * @param string $owner Host, process and a random part.
     * @return bool Also true for a process of another host.
     */
    public static function may_live(string $owner): bool {
        [$host, $pid] = array_pad(explode('|', $owner), 2, '');

        return $host !== gethostname() || (int) $pid > 0 && file_exists('/proc/' . (int) $pid);
    }

    /**
     * The time line of a change, in the run's log: numbers, no names and no accounts.
     *
     * @param int $runid The run, or 0.
     * @param mixed[] $line What happened.
     * @return void
     */
    protected static function log(int $runid, array $line): void {
        if ($runid > 0) {
            run_log::record($runid, run_log::COURSE_CHANGED, $line);
        }
    }

    /**
     * Tell a test where the change is.
     *
     * @param string $name The step.
     * @param \stdClass $gate The gate.
     * @return void
     */
    protected static function step(string $name, \stdClass $gate): void {
        if (self::$step !== null) {
            (self::$step)($name, $gate);
        }
    }
}
