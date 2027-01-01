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
 * Test provisioner: create an adaptivequiz CAT test for a run.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Creates a new adaptivequiz activity with catquiz settings for a run (E2.4).
 *
 * The engine stores the whole activity form as JSON and builds the
 * local_catquiz_tests row itself when the activity is saved (via the
 * catmodel_catquiz instance handler → catquiz_handler). So creating a CAT test
 * is a matter of assembling a valid module info — the adaptivequiz base fields
 * plus catmodel = catquiz and the catquiz_* settings — and calling
 * add_moduleinfo. The scale-selection settings are built by the pure, testable
 * {@see self::build_quizsettings()}; {@see self::create()} needs the engine and
 * host activity and is a no-op without them (a unit test needs no engine).
 */
class test_provisioner {
    /**
     * The fallback CAT selection strategy.
     *
     * @deprecated since 0.2.0. The strategy comes from the experiment
     * definition via {@see strategy_catalog}; a numeric default here is what
     * made every unconfigured run a weakest-subscale run. Kept so existing
     * callers do not fatal, and no longer consulted by build_quizsettings().
     * @var int
     */
    public const DEFAULT_STRATEGY = 4;

    /** @var int The host activity's grading mode for "no grade" (result_service::GRADING_OFF of mod_adaptivequiz). */
    public const GRADING_OFF = 0;

    /** @var int How long, in seconds, a setup waits for another one that is adding its activity to the same course. */
    public static int $busywait = 60;

    /**
     * Translate a normalised experiment definition into provisioning options.
     *
     * This is the join the pipeline was missing: strategy, item budgets and SE
     * bounds are experimental factors, so they have to come from the definition
     * rather than from defaults in this class. Anything the definition does not
     * fix (the naming of the activity, the timing penalty) may still default.
     *
     * @param mixed[] $definition The normalised experiment definition.
     * @param mixed[] $extra Options that are not part of the definition, e.g. 'name'.
     * @return array<mixed> Options for {@see self::build_quizsettings()} and {@see self::create()}.
     */
    public static function options_from_definition(array $definition, array $extra = []): array {
        $budgets = (array) ($definition['budgets'] ?? []);
        $global = (array) ($budgets['global'] ?? []);
        $subscale = (array) ($budgets['subscale'] ?? []);
        $se = (array) ($budgets['se'] ?? []);
        $strategy = (string) ($definition['strategy'] ?? 'fastest');

        // Pilot questions are an option of their own, not a strategy (#103):
        // on where the definition asks for them, off — neutralised — for a
        // strategy that cannot include them.
        $engine = strategy_parameters::engine_values($strategy, $budgets);

        $pilot = (array) ($definition['pilot'] ?? []);
        $pilotwanted = !empty($pilot['include']);
        $pilotapplies = $pilotwanted && strategy_catalog::uses($strategy, 'pilot');

        return $extra + [
            'strategykey'             => $strategy,
            'teststrategy'            => strategy_catalog::engine_id($strategy),
            'includepilot'            => $pilotapplies,
            'pilotratio'              => $pilotapplies ? max(0.0, min(100.0, (float) ($pilot['ratio'] ?? 0))) : 0.0,
            'pilotneutralised'        => $pilotwanted && !$pilotapplies,
            'minquestions'            => (int) ($global['minitems'] ?? 10),
            // Minus one where the definition says unlimited: the engine stops
            // applying the ceiling at that value.
            'maxquestions'            => experiment_definition::engine_maximum($global['maxitems'] ?? null, 15),
            // What the engine receives for what this strategy does not use is a
            // neutral stand-in, never the definition's number (#101): a
            // subscale ceiling handed to "fastest" is a limit the engine could
            // apply after all.
            'minquestionspersubscale' => $engine['subscalemin'],
            'maxquestionspersubscale' => $engine['subscalemax'],
            'se_min'                  => $engine['semin'],
            'se_max'                  => $engine['semax'],
            'na'                      => $engine['na'],
        ];
    }

    /**
     * The effective CAT parameters of a run, for the manifest.
     *
     * The relation the article uses between a precision target and the
     * information needed to reach it is I_target = 1 / SE_target^2. The engine
     * applies it; the lab only has to hand over the right SE bounds and record
     * what it handed over, which is what this returns.
     *
     * @param mixed[] $definition The normalised experiment definition.
     * @return array<mixed> The effective parameters, ready to be serialised.
     */
    public static function effective_parameters(array $definition): array {
        $options = self::options_from_definition($definition);
        $semin = (float) $options['se_min'];
        $semax = (float) $options['se_max'];

        return [
            'strategy'         => [
                'key'      => $options['strategykey'],
                'engineid' => $options['teststrategy'],
                'label'    => strategy_catalog::label($options['strategykey']),
                'alias'    => strategy_catalog::alias($options['strategykey']),
            ],
            // What pilot questions did in this run: on, off, or asked for and
            // neutralised because the strategy cannot include them.
            'pilot'            => $options['pilotneutralised']
                ? 'N/A (neutralised)'
                : ($options['includepilot'] ? ['include' => true, 'ratio' => $options['pilotratio']] : ['include' => false]),
            'budgets'          => [
                // The classical test: every item of the scale, not a number.
                'global'   => !strategy_catalog::uses((string) ($definition['strategy'] ?? ''), 'globalmax')
                    ? strategy_parameters::ALL_ITEMS
                    : [
                        'minitems' => $options['minquestions'],
                        'maxitems' => $options['maxquestions'],
                    ],
                // Recorded as neutralised where the strategy does not use it:
                // the run shows what was in force, not what was typed.
                'subscale' => !empty($options['na']['subscale'])
                    ? strategy_parameters::NEUTRALISED
                    : [
                        'minitems' => $options['minquestionspersubscale'],
                        'maxitems' => $options['maxquestionspersubscale'],
                    ],
            ],
            'se'               => (bool) ($options['na']['standarderror'] ?? false)
                ? strategy_parameters::NEUTRALISED
                : ['min' => $semin, 'max' => $semax],
            'targetinformation' => (bool) ($options['na']['standarderror'] ?? false)
                ? strategy_parameters::NEUTRALISED
                : [
                    'min' => $semax > 0 ? round(1.0 / ($semax * $semax), 5) : null,
                    'max' => $semin > 0 ? round(1.0 / ($semin * $semin), 5) : null,
                ],
            // The ground truth and the scale range, named (#102, #105): not
            // "N(0, 2)", which leaves open whether 2 is a variance or an SD.
            'ability'          => (static function (array $d) use ($definition): array {
                return [
                    'distribution'       => $d['distribution'],
                    'mean'               => $d['mean'],
                    'standard_deviation' => $d['distribution'] === ability_distribution::UNIFORM ? null : $d['sd'],
                    'lower_bound'        => $d['min'],
                    'upper_bound'        => $d['max'],
                    'engine_scale_range' => ['min' => $d['min'], 'max' => $d['max']],
                    'expected_share_outside' => round(ability_distribution::share_outside($d), 5),
                    'category_sd'        => person_generator::deviation_sds($definition)['category'],
                    'subscale_sd'        => person_generator::deviation_sds($definition)['subscale'],
                    'explicit'           => $d['explicit'],
                ];
            })(ability_distribution::of($definition)),
            'firstquestion'    => (bool) ($options['na']['firstquestion'] ?? false)
                ? strategy_parameters::NEUTRALISED
                : (string) ($options['selectfirstquestion'] ?? '0'),
        ];
    }

    /**
     * Build the catquiz settings fields for the activity form.
     *
     * @param string $name The test name.
     * @param int $catscaleid The root CAT scale id.
     * @param int[] $subscaleids Subscale ids to activate.
     * @param mixed[] $options min/max questions, se bounds, per-subscale bounds, strategy.
     * @return array<mixed> The catquiz_* settings (nested groups included).
     */
    public static function build_quizsettings(string $name, int $catscaleid, array $subscaleids, array $options = []): array {
        $settings = [
            'name'                                   => $name,
            'catmodel'                               => 'catquiz',
            'catquiz_catscales'                      => (string) $catscaleid,
            'catquiz_selectteststrategy'             => (string) ($options['teststrategy']
                ?? strategy_catalog::engine_id((string) ($options['strategykey'] ?? 'fastest'))),
            'catquiz_selectfirstquestion'            => (string) ($options['selectfirstquestion'] ?? '0'),
            'catquiz_includepilotquestions'          => !empty($options['includepilot']) ? '1' : '0',
            'catquiz_pilotratio'                     => (string) (float) ($options['pilotratio'] ?? 0),
            'catquiz_firstquestionreuseexistingdata' => '1',
            'catquiz_includetimelimit'               => '0',
            'catquiz_pp_min_inc'                     => $options['pp_min_inc'] ?? 0.01,
            // The engine's step-by-step path for this test (catquiz 1.2.1+),
            // capped by the site level, which the setup sets to the same.
            'catquiz_progressretention'              => 'trace',
            'maxquestionsgroup'                      => [
                'catquiz_minquestions' => (int) ($options['minquestions'] ?? 10),
                'catquiz_maxquestions' => (int) ($options['maxquestions'] ?? 15),
            ],
            'maxquestionsscalegroup'                 => [
                'catquiz_minquestionspersubscale' => (int) ($options['minquestionspersubscale'] ?? 3),
                'catquiz_maxquestionspersubscale' => (int) ($options['maxquestionspersubscale'] ?? 4),
            ],
            'catquiz_standarderrorgroup'             => [
                'catquiz_standarderror_min' => (float) ($options['se_min'] ?? 0.35),
                'catquiz_standarderror_max' => (float) ($options['se_max'] ?? 1.0),
            ],
            // PF(t): the last-time-played penalty. Default 1 (active) per the design;
            // set 'timepenalty' => false to switch it off for a baseline/operative run.
            'catquiz_lasttimeplayedpenalty'          => ((bool) ($options['timepenalty'] ?? true) ? '1' : '0'),
        ];

        // Activate the root scale and each requested subscale.
        $settings['catquiz_subscalecheckbox_' . $catscaleid] = '1';
        foreach ($subscaleids as $subscaleid) {
            $settings['catquiz_subscalecheckbox_' . (int) $subscaleid] = '1';
        }

        // The feedback configuration. The engine reads it whenever it builds an
        // attempt's feedback — including at the very first question — and a
        // missing number of ranges leaves it without the structure it needs.
        // A lab test shows no feedback to anyone, but the settings still have
        // to describe a valid one.
        $settings += self::feedback_settings(
            array_merge([$catscaleid], array_map('intval', $subscaleids)),
            $options
        );

        return $settings;
    }

    /**
     * The feedback ranges of every scale of a test.
     *
     * The engine divides each scale's ability range into a number of bands and
     * expects, per scale and band, a lower and an upper limit. It reads them
     * through `$quizsettings->numberoffeedbackoptionsselect` and the
     * `feedback_scaleid_limit_*` keys; without them there is nothing to build a
     * feedback structure from.
     *
     * The bands are spread evenly over the scale range, which is the neutral
     * choice for an experiment: the lab does not interpret abilities, it
     * measures them, and any other split would state a judgement the study has
     * not made.
     *
     * @param int[] $scaleids Every scale of the test, root first.
     * @param mixed[] $options Optional 'feedbackranges', 'scalemin', 'scalemax'.
     * @return array<mixed> The feedback settings.
     */
    protected static function feedback_settings(array $scaleids, array $options = []): array {
        $ranges = max(2, (int) ($options['feedbackranges'] ?? 2));
        $min = (float) ($options['scalemin'] ?? -3.0);
        $max = (float) ($options['scalemax'] ?? 3.0);
        $step = ($max - $min) / $ranges;

        $settings = ['numberoffeedbackoptionsselect' => (string) $ranges];

        foreach ($scaleids as $scaleid) {
            $scaleid = (int) $scaleid;
            // Report every scale: a lab run wants the per-scale abilities the
            // engine only computes for scales it is asked to report on.
            $settings['catquiz_scalereportcheckbox_' . $scaleid] = '1';

            for ($i = 1; $i <= $ranges; $i++) {
                $lower = $min + ($i - 1) * $step;
                $upper = $min + $i * $step;

                $settings['feedback_scaleid_limit_lower_' . $scaleid . '_' . $i] = (string) $lower;
                $settings['feedback_scaleid_limit_upper_' . $scaleid . '_' . $i] = (string) $upper;
                $settings['feedbackeditor_scaleid_' . $scaleid . '_' . $i] = [
                    'text'   => '',
                    'format' => FORMAT_HTML,
                ];
                $settings['feedbacklegend_scaleid_' . $scaleid . '_' . $i] = '';
                // The colour key has to be one the engine knows. Its palette is
                // chosen by the number of bands — for two bands the valid keys
                // are 3 and 6, not 1 and 2 — and an unknown key made the
                // feedback renderer fail on an undefined array index. That
                // happened after a question had already been selected, so the
                // attempt ended with a question in hand and no way to show it.
                $settings['wb_colourpicker_' . $scaleid . '_' . $i] = self::colour_key($ranges, $i);
                $settings['enrolment_message_checkbox_' . $scaleid . '_' . $i] = '0';
            }
        }

        return $settings;
    }

    /**
     * A colour key the engine's palette actually contains.
     *
     * The palette depends on the number of feedback bands, so the keys are not
     * simply 1..n. Mirrors local_catquiz's own selection.
     *
     * @param int $ranges How many bands the test defines.
     * @param int $index The band, counting from one.
     * @return string
     */
    protected static function colour_key(int $ranges, int $index): string {
        $palettes = [
            1 => ['3'],
            2 => ['3', '6'],
            3 => ['3', '5', '6'],
            4 => ['3', '4', '5', '6'],
            5 => ['2', '3', '4', '5', '6'],
        ];
        $palette = $palettes[$ranges] ?? $palettes[2];

        return $palette[$index - 1] ?? end($palette);
    }

    /**
     * Create the adaptivequiz CAT test in the run's course and bind it to the run.
     *
     * @param int $runid The run to create the test for.
     * @param int $catscaleid The root CAT scale id.
     * @param int[] $subscaleids Subscale ids to activate.
     * @param mixed[] $options Optional settings (see build_quizsettings) plus 'name'.
     * @return int|null The new course-module id, or null when unavailable.
     */
    public static function create(int $runid, int $catscaleid, array $subscaleids, array $options = []): ?int {
        global $DB, $CFG;

        if (!environment::engine_available() || !environment::adaptivequiz_available()) {
            return null;
        }

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], '*', MUST_EXIST);
        if (empty($run->courseid)) {
            return null;
        }
        $moduleid = $DB->get_field('modules', 'id', ['name' => 'adaptivequiz']);
        if (!$moduleid) {
            return null;
        }

        require_once($CFG->dirroot . '/course/modlib.php');

        $name = $options['name'] ?? get_string('naming:test', 'local_catquizlab', $runid);
        $course = get_course((int) $run->courseid);
        $moduleinfo = self::build_moduleinfo(
            $name,
            (int) $moduleid,
            $course,
            self::build_quizsettings($name, $catscaleid, $subscaleids, $options),
            $options
        );

        $moduleinfo->cmidnumber = self::mark($runid);
        $created = self::add_activity($moduleinfo, $course, $runid, static function (\stdClass $created) use ($runid): void {
            run_registry::bind_activity($runid, (int) $created->coursemodule);
        });

        return (int) $created->coursemodule;
    }

    /**
     * What names a run's activity in the course (#219): the ID number of its course module.
     *
     * @param int $runid The run.
     * @return string
     */
    public static function mark(int $runid): string {
        return 'catquizlab-run-' . $runid;
    }

    /**
     * The activity a setup added to the course before it was cut off, and which the run does not know of (#219).
     *
     * @param int $runid The run.
     * @param int $courseid Its course.
     * @return int The course module, or 0 where there is none or more than one.
     */
    public static function unbound(int $runid, int $courseid): int {
        global $DB;

        $found = $DB->get_fieldset_sql(
            'SELECT cm.id
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = :name
          LEFT JOIN {local_catquizlab_run} r ON r.testcmid = cm.id
              WHERE cm.course = :courseid AND cm.idnumber = :mark AND cm.deletioninprogress = 0 AND r.id IS NULL',
            ['name' => 'adaptivequiz', 'courseid' => $courseid, 'mark' => self::mark($runid)]
        );

        return count($found) === 1 ? (int) reset($found) : 0;
    }

    /**
     * Add an activity to the lab's course while sittings of other runs are played in it.
     *
     * Moodle adds an activity in one transaction and, inside it, works out every final grade of the course again. That
     * recalculation reads the course structure, which puts it into the cache all processes share — with an activity only
     * this transaction can see. Until the commit every page of the course then ended with "Invalid course module ID" and
     * HTTP 500, for everybody; after a rollback until something else in the course changed. With some ten thousand graded
     * people in the course the recalculation took minutes (133 s for 5,000 people and 30 activities, MariaDB), and as
     * long the course's row was locked, for which other setups waited 50 s and then failed. CLARA on 29.12.2026: each
     * setup of the runs 110 to 113 took 400 to 575 s, runs 110 and 111 were stopped by it and 14 setups failed.
     *
     * So: the grades are not recalculated here but when somebody opens the gradebook, as Moodle does for its own form;
     * one setup at a time adds an activity to a course, while no sitting of the lab has a request under way in it
     * (course_gate, #217); and a failed one leaves nothing of itself in the cache.
     *
     * @param \stdClass $moduleinfo The activity.
     * @param \stdClass $course The course.
     * @param int $runid The run it is for, or 0.
     * @param callable|null $after Called with the created module before the course is opened again.
     * @return \stdClass What add_moduleinfo() returned.
     * @throws \moodle_exception 'container:sectionbusy' when another setup keeps the course for too long.
     */
    public static function add_activity(
        \stdClass $moduleinfo,
        \stdClass $course,
        int $runid = 0,
        ?callable $after = null
    ): \stdClass {
        // The mark of Moodle's own form: a recalculation that takes long is put off.
        $moduleinfo->frontend = true;

        return course_gate::change(
            (int) $course->id,
            'addactivity',
            static function () use ($moduleinfo, $course, $after): \stdClass {
                $created = add_moduleinfo($moduleinfo, $course);
                if (!$created instanceof \stdClass) {
                    throw new \coding_exception('add_moduleinfo() returned no module');
                }
                if ($after !== null) {
                    $after($created);
                }

                return $created;
            },
            $runid,
            static fn(\stdClass $created): array => [(int) $created->coursemodule]
        );
    }

    /**
     * Assemble the module info for add_moduleinfo (adaptivequiz base + catquiz).
     *
     * @param string $name The test name.
     * @param int $moduleid The adaptivequiz module id.
     * @param \stdClass $course The target course.
     * @param mixed[] $quizsettings The catquiz settings from build_quizsettings().
     * @param mixed[] $options Optional overrides (minquestions, maxquestions, ...).
     * @return \stdClass
     */
    protected static function build_moduleinfo(
        string $name,
        int $moduleid,
        \stdClass $course,
        array $quizsettings,
        array $options
    ): \stdClass {
        $base = (object) [
            'modulename'      => 'adaptivequiz',
            'module'          => $moduleid,
            'course'          => $course->id,
            // The experiment's own section, not section 0: every run activity
            // of an experiment belongs together, and a shared course with
            // everything in section 0 is unreadable after two sweeps.
            'section'         => (int) ($options['section'] ?? 0),
            'visible'         => 1,
            'cmidnumber'      => '',
            'name'            => $name,
            'intro'           => $options['intro'] ?? '',
            'introformat'     => FORMAT_HTML,
            // The adaptivequiz module declares these NOT NULL without a default, and
            // add_moduleinfo() passes the module info straight to the database.
            // Leaving them out failed the insert on the first real run; without
            // the host activity installed nothing had ever exercised this.
            'attemptfeedback'       => '',
            'attemptfeedbackformat' => FORMAT_HTML,
            'attempts'        => 0,
            'password'        => '',
            'browsersecurity' => 0,
            'highestlevel'    => (int) ($options['highestlevel'] ?? 100),
            'lowestlevel'     => (int) ($options['lowestlevel'] ?? 1),
            'startinglevel'   => (int) ($options['startinglevel'] ?? 50),
            'minimumquestions' => $quizsettings['maxquestionsgroup']['catquiz_minquestions'],
            'maximumquestions' => $quizsettings['maxquestionsgroup']['catquiz_maxquestions'],
            'standarderror'   => 0,
            'grademethod'     => 1,
            // A simulated test gives no grade: the gradebook would keep an entry and its history for every synthetic
            // person, and nothing of the lab reads one. An engine that does not know the field ignores it.
            'gradingmode'     => self::GRADING_OFF,
        ];

        foreach ($quizsettings as $key => $value) {
            $base->$key = $value;
        }

        return $base;
    }
}
