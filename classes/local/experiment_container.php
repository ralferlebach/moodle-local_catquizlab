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
 * The Moodle container an experiment is provisioned into.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Resolves the shared course and the experiment's own section within it.
 *
 * The suite used to create a hidden course per run. A sweep of a hundred
 * replications therefore produced a hundred courses for one experimental
 * condition, which is unusable both administratively and for looking at what
 * actually happened. The structure is now:
 *
 *     one configured course
 *       └── one section per experiment
 *             └── one adaptivequiz per run
 *
 * The target course is a deployment setting, not an experimental factor: it
 * says where this installation puts its activities, and moving a study to
 * another Moodle should not change its scientific definition. It therefore
 * lives in the plugin configuration rather than in the portable experiment
 * JSON, and it is never created silently — an unconfigured course is an error
 * a person has to resolve, not a reason to invent one.
 */
class experiment_container {
    /** @var array<string, \Closure> Test hooks: 'aftersection' runs after the section and its assignment, before their commit. */
    public static array $faults = [];

    /** @var string The plugin setting holding the shared course id. */
    public const SETTING_COURSE = 'experimentcourseid';

    /** @var string No target course has been configured. */
    public const REASON_NO_COURSE = 'no-experiment-course-configured';

    /** @var string The configured course no longer exists. */
    public const REASON_COURSE_MISSING = 'experiment-course-missing';

    /** @var string The section could not be created. */
    public const REASON_NO_SECTION = 'experiment-section-failed';

    /** @var string Another process is creating a section in the course right now: retried, nothing created twice. */
    public const REASON_BUSY = 'experiment-section-busy';

    /**
     * The configured shared course id, or 0 when none is set.
     *
     * @return int
     */
    public static function configured_course(): int {
        return (int) (get_config('local_catquizlab', self::SETTING_COURSE) ?: 0);
    }

    /**
     * The configured course record, or null when it is unset or gone.
     *
     * @return \stdClass|null
     */
    /**
     * Create the dedicated experiment course, or adopt one that exists.
     *
     * The course this plugin provisions into is not a course in the ordinary
     * sense: it holds one section per experiment and one adaptive quiz per run,
     * all generated, and nobody is meant to teach in it. Its shortname, format
     * and visibility are determined by that role, which makes asking an
     * administrator to create it first a question with only one right answer.
     *
     * Adopting before creating matters: an installation that already has the
     * course — from an earlier setup, from a restore — must not end up with two
     * of them, and the second would silently hold half the experiments.
     *
     * @param bool $hidden Retained for callers; a hidden course cannot be played.
     * @return int The course id, or 0 when it could not be created.
     */
    public static function ensure_course(bool $hidden = false): int {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $existing = self::configured_course();
        if ($existing > 0 && $DB->record_exists('course', ['id' => $existing])) {
            return $existing;
        }

        $shortname = 'catquizlab';
        $adopted = $DB->get_record('course', ['shortname' => $shortname]);
        if ($adopted) {
            set_config(self::SETTING_COURSE, (int) $adopted->id, 'local_catquizlab');

            return (int) $adopted->id;
        }

        $category = self::ensure_category();
        if ($category === 0) {
            return 0;
        }

        $course = create_course((object) [
            'category'        => $category,
            'shortname'       => $shortname,
            'fullname'        => get_string('container:coursename', 'local_catquizlab'),
            'summary'         => get_string('container:coursesummary', 'local_catquizlab'),
            'summaryformat'   => FORMAT_MARKDOWN,
            // Topics, because the plugin addresses sections by number: one per
            // experiment. A format without sections would break that.
            'format'          => 'topics',
            'numsections'     => 1,
            // Visible, and this is not a cosmetic choice. A hidden course tells
            // enrolled students "this course is currently unavailable", and the
            // simulated persons are enrolled students: the worker logged in
            // correctly, reached the activity and found that sentence where the
            // start button should have been. Hiding it looked tidy and stopped
            // every attempt from being playable.
            //
            // It is kept out of the way by its category and its name instead,
            // which costs nothing and breaks nothing.
            'visible'         => 1,
            'startdate'       => time(),
            'enablecompletion' => 0,
        ]);

        if (!$course instanceof \stdClass) {
            throw new \coding_exception('create_course() returned no course');
        }
        set_config(self::SETTING_COURSE, (int) $course->id, 'local_catquizlab');

        return (int) $course->id;
    }

    /**
     * A category to put the experiment course in.
     *
     * @return int The category id, or 0 when none could be found or made.
     */
    protected static function ensure_category(): int {
        global $DB, $CFG;

        $existing = $DB->get_record('course_categories', ['idnumber' => 'catquizlab']);
        if ($existing) {
            return (int) $existing->id;
        }

        try {
            $category = \core_course_category::create([
                'name'        => get_string('container:categoryname', 'local_catquizlab'),
                'idnumber'    => 'catquizlab',
                'description' => get_string('container:categorydescription', 'local_catquizlab'),
                'visible'     => 0,
            ]);

            return (int) $category->id;
        } catch (\Throwable $e) {
            // Fall back to any category rather than failing the whole setup: a
            // course in the wrong category still works, and the alternative is
            // an installation that cannot start.
            $first = $DB->get_records('course_categories', null, 'sortorder ASC', 'id', 0, 1);

            return $first ? (int) reset($first)->id : 0;
        }
    }

    /**
     * The configured experiment course, or null when there is none.
     *
     * @return \stdClass|null
     */
    public static function course(): ?\stdClass {
        global $DB;

        $courseid = self::configured_course();
        if ($courseid <= 0) {
            return null;
        }
        $course = $DB->get_record('course', ['id' => $courseid]);

        return $course ?: null;
    }

    /**
     * Resolve the container of an experiment, creating its section if needed.
     *
     * Idempotent: an experiment that already has a section keeps it, so
     * provisioning the same sweep twice does not leave two sections behind —
     * also when two runs are set up at once (one lock per course).
     *
     * @param int $experimentid The experiment.
     * @return array{ok: bool, courseid: int, sectionid: int, sectionnum: int, reason: ?string}
     */
    public static function provision(int $experimentid): array {
        global $DB, $CFG;

        $failure = static function (string $reason): array {
            return ['ok' => false, 'courseid' => 0, 'sectionid' => 0, 'sectionnum' => 0, 'reason' => $reason];
        };

        $courseid = self::configured_course();
        if ($courseid <= 0) {
            return $failure(self::REASON_NO_COURSE);
        }
        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course) {
            return $failure(self::REASON_COURSE_MISSING);
        }

        // The check and the creation under one lock per course (#186, finding of 09.12.2026): two runs of one experiment
        // set up at once found no section and created two; two experiments at once took the same section number. The
        // experiment's row is read again under the lock; a section that exists is reused, nothing is deleted.
        // An existing section needs no change of the course: found without closing it to the sittings played in it (#217).
        $there = self::section_of($experimentid, $courseid);
        if ($there !== null) {
            return $there;
        }
        try {
            return course_gate::change($courseid, 'addsection', static function () use ($experimentid, $course, $failure): array {
                return self::add_section($experimentid, $course, $failure);
            });
        } catch (\moodle_exception $e) {
            if (in_array($e->errorcode, course_gate::PASSING, true)) {
                return $failure(self::REASON_BUSY);
            }
            throw $e;
        }
    }

    /**
     * The experiment's section, where it is still there and still belongs to the course.
     *
     * @param int $experimentid The experiment.
     * @param int $courseid The configured course.
     * @return array{ok: bool, courseid: int, sectionid: int, sectionnum: int, reason: ?string}|null
     */
    protected static function section_of(int $experimentid, int $courseid): ?array {
        global $DB;

        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid], 'id, sectionid', MUST_EXIST);
        $section = empty($experiment->sectionid) ? false : $DB->get_record('course_sections', [
            'id'     => $experiment->sectionid,
            'course' => $courseid,
        ]);

        return $section ? [
            'ok'         => true,
            'courseid'   => $courseid,
            'sectionid'  => (int) $section->id,
            'sectionnum' => (int) $section->section,
            'reason'     => null,
        ] : null;
    }

    /**
     * Create the experiment's section, called while the course is this process's alone.
     *
     * @param int $experimentid The experiment.
     * @param \stdClass $course The course.
     * @param \Closure $failure The answer for a reason.
     * @return array{ok: bool, courseid: int, sectionid: int, sectionnum: int, reason: ?string}
     */
    protected static function add_section(int $experimentid, \stdClass $course, \Closure $failure): array {
        global $CFG, $DB;

        $courseid = (int) $course->id;
        // Asked again: another setup may have made it meanwhile.
        $there = self::section_of($experimentid, $courseid);
        if ($there !== null) {
            return $there;
        }
        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid], '*', MUST_EXIST);

        require_once($CFG->dirroot . '/course/lib.php');

        // The section and its assignment to the experiment in one commit (re-audit 11.12.2026, #186): a crash between
        // the two left a section nobody owned, and the next setup created another. Now either both are there or
        // neither; the next setup finds the assignment or creates the one section.
        $transaction = $DB->start_delegated_transaction();
        try {
            $section = self::create_section($course, self::section_name($experiment));
            if ($section === null) {
                $transaction->allow_commit();

                return $failure(self::REASON_NO_SECTION);
            }
            $DB->update_record('local_catquizlab_experiment', (object) [
                'id'           => $experimentid,
                'courseid'     => $courseid,
                'sectionid'    => (int) $section->id,
                'timemodified' => time(),
            ]);
            if (isset(self::$faults['aftersection'])) {
                (self::$faults['aftersection'])((int) $section->id);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            // Neither the section nor its assignment stays; rollback() rethrows, said here for the reader.
            try {
                $transaction->rollback($e);
            } finally {
                core_compat::forget_course_structure($courseid);
            }
            throw $e;
        }

        return [
            'ok'         => true,
            'courseid'   => $courseid,
            'sectionid'  => (int) $section->id,
            'sectionnum' => (int) $section->section,
            'reason'     => null,
        ];
    }

    /**
     * The container of an experiment as already provisioned, without creating one.
     *
     * @param int $experimentid The experiment.
     * @return array{courseid: int, sectionid: int, sectionnum: int}
     */
    public static function existing(int $experimentid): array {
        global $DB;

        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid]);
        if (!$experiment || empty($experiment->sectionid)) {
            return ['courseid' => 0, 'sectionid' => 0, 'sectionnum' => 0];
        }
        $section = $DB->get_record('course_sections', ['id' => $experiment->sectionid]);

        return [
            'courseid'   => (int) ($experiment->courseid ?? 0),
            'sectionid'  => $section ? (int) $section->id : 0,
            'sectionnum' => $section ? (int) $section->section : 0,
        ];
    }

    /**
     * The question category an experiment's items live in.
     *
     * One category per experiment, for the same reason there is one section per
     * experiment: a shared category becomes unreadable after a few sweeps, and
     * an item cannot be traced to the study it belongs to without consulting
     * the lab's own tables. It also lets the item name stand on its own, since
     * uniqueness only has to hold within the category.
     *
     * Created under the course context, so it is removed with the course rather
     * than outliving it in the system context.
     *
     * @param int $experimentid The experiment.
     * @return int The category id, or 0 when there is no container to put it in.
     */
    public static function question_category(int $experimentid): int {
        global $DB;

        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid]);
        if (!$experiment) {
            return 0;
        }

        // The experiment's course, or the configured one when it has not been
        // provisioned yet. Materialisation runs before the container stage, so
        // requiring the course to be recorded already left every run without a
        // category and the whole stage returned nothing.
        $courseid = (int) ($experiment->courseid ?: self::configured_course());
        if ($courseid <= 0) {
            return 0;
        }

        $context = \context_course::instance($courseid, IGNORE_MISSING);
        if (!$context) {
            return 0;
        }

        $name = get_string('container:questioncategory', 'local_catquizlab', (object) [
            'id'   => (int) $experiment->id,
            'name' => format_string($experiment->name),
        ]);

        $existing = $DB->get_record('question_categories', [
            'contextid' => $context->id,
            'name'      => $name,
        ]);
        if ($existing) {
            return (int) $existing->id;
        }

        // Under the context's top category, made where there is none yet: every other category has a parent.
        $parent = core_compat::top_question_category((int) $context->id);

        return (int) $DB->insert_record('question_categories', (object) [
            'name'         => $name,
            'contextid'    => $context->id,
            'info'         => get_string('container:questioncategoryinfo', 'local_catquizlab'),
            'infoformat'   => FORMAT_HTML,
            'stamp'        => make_unique_id_code(),
            'parent'       => $parent,
            'sortorder'    => 999,
            'idnumber'     => null,
        ]);
    }

    /**
     * The section name of an experiment.
     *
     * The creation time rather than the current time, so the name of a section
     * does not depend on when it happened to be provisioned.
     *
     * @param \stdClass $experiment The experiment record.
     * @return string
     */
    public static function section_name(\stdClass $experiment): string {
        return get_string('container:sectionname', 'local_catquizlab', (object) [
            'id'   => (int) $experiment->id,
            'when' => userdate((int) $experiment->timecreated, get_string('strftimedatetimeshort')),
        ]);
    }

    /**
     * The activity name of a run.
     *
     * The run id stays in front of the cell key, which can be long and is
     * truncated in most course listings: the identifier has to survive.
     *
     * @param \stdClass $run The run record.
     * @return string
     */
    public static function activity_name(\stdClass $run): string {
        $cellkey = trim((string) ($run->cellkey ?? ''));

        // An experiment with no swept factors has an empty cell key, and the
        // full pattern then reads "Run #9 –  – Rep 1" with a gap where the
        // condition should be. A run without conditions simply has none.
        $key = $cellkey === '' ? 'container:activitynamenocell' : 'container:activityname';

        return get_string($key, 'local_catquizlab', (object) [
            'runid'       => (int) $run->id,
            'cellkey'     => $cellkey,
            'replication' => (int) ($run->replication ?? 1),
        ]);
    }

    /**
     * Whether the course cache does not know a section that is in the database.
     *
     * @param int $courseid The course.
     * @param int $sectionid The section.
     * @return bool
     */
    protected static function is_unknown(int $courseid, int $sectionid): bool {
        return course_structure::of($courseid)->get_section_info_by_id($sectionid) === null;
    }

    /**
     * Append a section to a course and give it a name.
     *
     * @param \stdClass $course The course.
     * @param string $name The section name.
     * @return \stdClass|null The section record, or null when it could not be created.
     */
    protected static function create_section(\stdClass $course, string $name): ?\stdClass {
        global $DB;

        $last = (int) $DB->get_field_sql(
            'SELECT MAX(section) FROM {course_sections} WHERE course = :course',
            ['course' => $course->id]
        );
        $number = $last + 1;

        // Moodle's own functions (#209): the section, its place in the course format, the cache and the event.
        $section = course_create_section($course, $number);
        // A provisioning that broke off here moments ago was rolled back, the course cache was not: what it kept has a
        // revision, a time counted up, that is ahead of the course's. Counted on until the database is read again.
        for ($i = 0; $i < 10 && self::is_unknown((int) $course->id, (int) $section->id); $i++) {
            rebuild_course_cache((int) $course->id, true);
        }
        course_update_section((int) $course->id, $section, ['name' => $name]);

        return $DB->get_record('course_sections', ['id' => $section->id]);
    }

    /**
     * A readable explanation of a container failure.
     *
     * @param string $reason One of the REASON_* constants.
     * @return string
     */
    public static function reason_label(string $reason): string {
        $keys = [
            self::REASON_NO_COURSE      => 'container:nocourse',
            self::REASON_COURSE_MISSING => 'container:coursemissing',
            self::REASON_NO_SECTION     => 'container:nosection',
            self::REASON_BUSY           => 'container:sectionbusy',
            course_structure::REASON    => 'container:structurelocked',
        ];

        return isset($keys[$reason]) ? get_string($keys[$reason], 'local_catquizlab') : $reason;
    }
}
