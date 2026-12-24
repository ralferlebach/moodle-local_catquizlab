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

namespace local_catquizlab;

use local_catquizlab\local\attempt_collector;
use local_catquizlab\local\engine_validity;
use local_catquizlab\local\precision;
use local_catquizlab\local\se_source;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\se_source::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\attempt_collector::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\precision::class)]
/**
 * Where a sitting's standard errors come from (#197 DoD01): the root scale of the same CAT attempt, the per-scale
 * errors of the same attempt and owner, the older traces read against the evidence they kept, missing never zero.
 *
 * The collector's tests run against the engine's own tables: the case of 16.12.2026 (experiment 11, run 56) — a root
 * and local scales finalised with one time stamp, the local one with the highest id — took the local scale's error.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\se_source
 * @covers     \local_catquizlab\local\attempt_collector
 * @covers     \local_catquizlab\local\precision
 */
final class se_source_test extends \advanced_testcase {
    /** @var int The root scale of the fixtures. */
    private const ROOT = 1945;

    /** @var int A local scale of the fixtures. */
    private const LOCAL = 1978;

    /**
     * The engine's tables, or a skip where the engine is not installed.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        if (
            !$DB->get_manager()->table_exists('local_catquiz_personparams')
            || !isset($DB->get_columns('local_catquiz_personparams')['attemptid'])
        ) {
            $this->markTestSkipped('The engine (local_catquiz with attempt-bound person parameters) is not installed.');
        }
    }

    /**
     * An engine attempt row.
     *
     * @param int $hostattemptid The host's (adaptivequiz) attempt id.
     * @param int $userid The user.
     * @param int $contextid The CAT context.
     * @return \stdClass The row, with its id.
     */
    private function catattempt(int $hostattemptid, int $userid = 2, int $contextid = 7): \stdClass {
        global $DB;

        $row = (object) ['userid' => $userid, 'scaleid' => self::ROOT, 'contextid' => $contextid, 'courseid' => 1,
            'attemptid' => $hostattemptid, 'component' => 'adaptivequiz', 'instanceid' => 1, 'teststrategy' => 1,
            'status' => 1, 'total_number_of_testitems' => 10, 'number_of_testitems_used' => 10,
            'personability_before_attempt' => 0, 'personability_after_attempt' => 0.5, 'starttime' => 0, 'endtime' => 0,
            'json' => '{}', 'debug_info' => '', 'timecreated' => 1000, 'timemodified' => 1000];
        $row->id = $DB->insert_record('local_catquiz_attempts', $row);

        return $row;
    }

    /**
     * A person parameter row of the engine.
     *
     * @param int $attemptid The engine's internal attempt id it is bound to.
     * @param int $scaleid The scale.
     * @param float|null $se The standard error.
     * @param int $userid The user.
     * @param int $contextid The CAT context.
     * @param mixed[] $more Further columns (ability, n, isvalid, resultsource, validationstatus) where they exist.
     * @return int The row id.
     */
    private function param(
        int $attemptid,
        int $scaleid,
        ?float $se,
        int $userid = 2,
        int $contextid = 7,
        array $more = []
    ): int {
        global $DB;

        $row = ['userid' => $userid, 'catscaleid' => $scaleid, 'contextid' => $contextid, 'attemptid' => $attemptid,
            'ability' => 0.1, 'standarderror' => $se, 'timecreated' => 2000, 'timemodified' => 2000];
        $columns = $DB->get_columns('local_catquiz_personparams');
        foreach ($more as $column => $value) {
            if (isset($columns[$column])) {
                $row[$column] = $value;
            }
        }

        return $DB->insert_record('local_catquiz_personparams', (object) $row);
    }

    /**
     * The collector's reading of the engine's final results, one tuple per scale.
     *
     * @param \stdClass $catquiz The engine attempt.
     * @return array<int, array<string, mixed>>
     */
    private function results($catquiz): array {
        $read = new \ReflectionMethod(attempt_collector::class, 'read_engine_results');

        return $read->invoke(null, $catquiz);
    }

    /**
     * The collector's reading of the root error.
     *
     * @param \stdClass $catquiz The engine attempt.
     * @return array{se: ?float, status: string}
     */
    private function root($catquiz): array {
        $read = new \ReflectionMethod(attempt_collector::class, 'final_standarderror');

        return $read->invoke(null, $catquiz);
    }

    /**
     * The collector's reading of the per-scale errors.
     *
     * @param \stdClass $catquiz The engine attempt.
     * @return array{errors: array<int, float>, sources: array<int, string>}
     */
    private function scales($catquiz): array {
        $read = new \ReflectionMethod(attempt_collector::class, 'read_scale_standarderrors');

        return $read->invoke(null, $catquiz);
    }

    /**
     * Root and two local scales finalised together, the local one last: the root's error is taken (the 16.12. case).
     *
     * @return void
     */
    public function test_the_root_is_taken_not_the_newest_scale(): void {
        $cat = $this->catattempt(9001);
        $this->param((int) $cat->id, self::ROOT, 0.1684);
        $this->param((int) $cat->id, 1977, 0.9);
        $this->param((int) $cat->id, self::LOCAL, 2.6491);

        $this->assertSame(['se' => 0.1684, 'status' => se_source::ENGINE_ROOT], $this->root($cat));
    }

    /**
     * No root row, or a local primary scale only: missing, never a local scale's value.
     *
     * @return void
     */
    public function test_a_missing_root_is_missing(): void {
        $cat = $this->catattempt(9002);
        $this->param((int) $cat->id, self::LOCAL, 2.6491);

        $this->assertSame(['se' => null, 'status' => se_source::MISSING], $this->root($cat));
    }

    /**
     * Finalised twice with the same value: that value; with differing values: ambiguous, none chosen.
     *
     * @return void
     */
    public function test_a_twice_finalised_root(): void {
        $same = $this->catattempt(9003);
        $this->param((int) $same->id, self::ROOT, 0.2);
        $this->param((int) $same->id, self::ROOT, 0.2);
        $this->assertSame(['se' => 0.2, 'status' => se_source::ENGINE_ROOT], $this->root($same));

        $differ = $this->catattempt(9004);
        $this->param((int) $differ->id, self::ROOT, 0.2);
        $this->param((int) $differ->id, self::ROOT, 0.3);
        $this->assertSame(['se' => null, 'status' => se_source::AMBIGUOUS], $this->root($differ));
    }

    /**
     * Missing, zero and negative errors of the root are no precision.
     *
     * @return void
     */
    public function test_zero_and_negative_are_missing(): void {
        foreach ([null, 0.0, -1.0] as $index => $value) {
            $cat = $this->catattempt(9010 + $index);
            $this->param((int) $cat->id, self::ROOT, $value);
            $this->assertSame(se_source::MISSING, $this->root($cat)['status'], var_export($value, true));
        }
    }

    /**
     * Host and engine ids collide: the host attempt id names another user's engine attempt. Neither the root nor the
     * per-scale errors come from it; another user's or context's rows of the same id are not taken either.
     *
     * @return void
     */
    public function test_no_value_from_another_attempt_user_or_context(): void {
        $other = $this->catattempt(500, 3);
        $mine = $this->catattempt((int) $other->id + 100000);
        // The host attempt id of "mine" equals nothing; but its engine id equals another attempt's host id below.
        $foreign = $this->catattempt((int) $mine->id, 3);
        $this->param((int) $foreign->attemptid, self::ROOT, 9.9, 3);
        $this->param((int) $other->id, self::ROOT, 7.7, 3);
        // Rows bound to mine's id, but of another user and of another context.
        $this->param((int) $mine->id, self::ROOT, 5.5, 3);
        $this->param((int) $mine->id, self::LOCAL, 4.4, 2, 99);
        $this->param((int) $mine->id, self::LOCAL, 0.7);

        $this->assertSame(se_source::MISSING, $this->root($mine)['status']);
        $scales = $this->scales($mine);
        $this->assertSame([self::LOCAL => 0.7], $scales['errors']);
        $this->assertSame([self::LOCAL => se_source::ENGINE_SCALE], $scales['sources']);
    }

    /**
     * Per scale: by the internal id, a scale without a usable error marked missing (a partial map), not filled.
     *
     * @return void
     */
    public function test_a_partial_scale_map_is_marked(): void {
        $cat = $this->catattempt(9020);
        $this->param((int) $cat->id, self::ROOT, 0.3);
        $this->param((int) $cat->id, self::LOCAL, null);
        $this->param((int) $cat->id, 1979, -1.0);

        $scales = $this->scales($cat);
        $this->assertSame([self::ROOT => 0.3], $scales['errors']);
        $this->assertSame([self::ROOT => se_source::ENGINE_SCALE, self::LOCAL => se_source::MISSING,
            1979 => se_source::MISSING], $scales['sources']);
    }

    /**
     * Older traces: a stored subscale value next to the engine's root error is corrected and said so, the stored one
     * kept; the same value is verified; without root evidence the stored value is unverified; zero is missing.
     *
     * @return void
     */
    public function test_older_traces_are_read_against_their_evidence(): void {
        $evidence = ['rootscaleid' => self::ROOT, 'enginevalidity' => ['scales' => [self::ROOT => ['se' => 0.16840899],
            self::LOCAL => ['se' => 2.64912022]]]];

        $corrected = se_source::global(['finalse' => 2.6491] + $evidence);
        $this->assertSame(se_source::CORRECTED_ROOT, $corrected['status']);
        $this->assertSame(0.16840899, $corrected['se']);
        $this->assertSame(2.6491, $corrected['stored']);

        $this->assertSame(se_source::VERIFIED_ROOT, se_source::global(['finalse' => 0.16841] + $evidence)['status']);
        // Without the engine's record of the root: reported, never used (re-audit 2026121700, #197 AK03/AK04).
        $unverified = se_source::global(['finalse' => 0.4, 'rootscaleid' => self::ROOT]);
        $this->assertSame(se_source::UNVERIFIED, $unverified['status']);
        $this->assertNull($unverified['se']);
        $this->assertSame(0.4, $unverified['stored']);
        $this->assertNotContains(se_source::UNVERIFIED, se_source::usable_statuses());
        $this->assertSame(['se' => null, 'stored' => 0.0, 'status' => se_source::MISSING, 'version' => se_source::VERSION,
            'rootscaleid' => self::ROOT], se_source::global(['finalse' => 0.0, 'rootscaleid' => self::ROOT]));
        $this->assertSame(se_source::MISSING, se_source::global(['finalse' => 'INF', 'rootscaleid' => self::ROOT])['status']);
        // An older trace's per-scale values without the engine's record: unverified, out of the map.
        $scales = se_source::scales(['scalestandarderrors' => [self::LOCAL => 0.9]]);
        $this->assertSame(se_source::UNVERIFIED, $scales[self::LOCAL]['status']);
        $this->assertSame([], se_source::scale_map(['scalestandarderrors' => [self::LOCAL => 0.9]]));
    }

    /**
     * The root of a sitting is its own (re-audit 2026121700, #197 AK03/AK04): from the trace, else the one scale of the
     * trace the lab's scale map of any generation has without a parent — not the run's newest root; not exactly one:
     * unknown, and an older trace is then unverified.
     *
     * @return void
     */
    public function test_the_root_is_the_sittings_own(): void {
        global $DB;

        se_source::reset_caches();
        foreach ([[1, 1945, 0], [1, 1978, 1945], [2, 2945, 0], [2, 2978, 2945]] as [$generation, $scale, $parent]) {
            $DB->insert_record('local_catquizlab_scalemap', (object) ['runid' => 56, 'generation' => $generation,
                'catscaleid' => $scale, 'parentcatscaleid' => $parent, 'contextid' => 1, 'level' => $parent ? 1 : 0,
                'nodekey' => 'n' . $scale]);
        }
        $old = ['finalse' => 2.6491, 'scaleabilities' => [1945 => 0.1, 1978 => 0.2],
            'enginevalidity' => ['scales' => [1945 => ['se' => 0.1684], 1978 => ['se' => 2.6491]]]];
        $this->assertSame(1945, se_source::root_of($old));
        $this->assertSame(se_source::CORRECTED_ROOT, se_source::global($old)['status']);
        $this->assertSame(1945, se_source::global($old)['rootscaleid']);
        // Scales of two generations: no single root — unknown, not the newest generation's.
        $mixed = ['finalse' => 2.6491, 'scaleabilities' => [1945 => 0.1, 2945 => 0.2],
            'enginevalidity' => ['scales' => [1945 => ['se' => 0.1684], 2945 => ['se' => 0.3]]]];
        $this->assertSame(0, se_source::root_of($mixed));
        $this->assertSame(se_source::UNVERIFIED, se_source::global($mixed)['status']);
        // Recorded with the trace: that one.
        $this->assertSame(2945, se_source::root_of(['rootscaleid' => 2945] + $mixed));
    }

    /**
     * Recorded traces: the recorded provenance decides; a model control never stands in for the engine's error.
     *
     * @return void
     */
    public function test_recorded_traces_and_the_model_control(): void {
        $this->assertSame(0.3, se_source::global(['finalse' => 0.3, 'finalsesource' => se_source::ENGINE_ROOT,
            'rootscaleid' => 5])['se']);
        $missing = se_source::global(['finalse' => null, 'finalsesource' => se_source::MISSING, 'finalsemodel' => 0.25,
            'rootscaleid' => 5, 'enginevalidity' => ['scales' => [5 => ['se' => 0.3]]]]);
        $this->assertNull($missing['se'], 'an explicit missing is not overridden by the engine record');
        $this->assertSame(se_source::MISSING, $missing['status']);
        // The engine's record of the same attempt holds another root value: none is used.
        $conflict = se_source::global(['finalse' => 0.3, 'finalsesource' => se_source::ENGINE_ROOT, 'rootscaleid' => 5,
            'enginevalidity' => ['scales' => [5 => ['se' => 0.9]]]]);
        $this->assertSame([null, se_source::CONFLICT], [$conflict['se'], $conflict['status']]);

        $scales = se_source::scales(['scalestandarderrors' => [7 => 0.5], 'scalesesource' => [7 => se_source::ENGINE_SCALE,
            8 => se_source::MISSING, 10 => se_source::AMBIGUOUS], 'scalestandarderrorsmodel' => [8 => 0.6],
            'enginevalidity' => ['scales' => [8 => ['se' => 0.7], 9 => ['se' => -1], 10 => ['se' => 0.4],
            11 => ['se' => 0.8]]]]);
        $this->assertSame([7 => ['se' => 0.5, 'status' => se_source::ENGINE_SCALE],
            8 => ['se' => null, 'status' => se_source::MISSING],
            10 => ['se' => null, 'status' => se_source::AMBIGUOUS],
            11 => ['se' => 0.8, 'status' => se_source::ENGINE_SCALE]], $scales, 'explicit missing/ambiguous stay so');
        $this->assertSame([7 => 0.5], se_source::scale_map(['scalestandarderrors' => [7 => 0.5],
            'scalesesource' => [7 => se_source::ENGINE_SCALE, 8 => se_source::MISSING]]));
        $conflicting = se_source::scales(['scalestandarderrors' => [7 => 0.5],
            'scalesesource' => [7 => se_source::ENGINE_SCALE], 'enginevalidity' => ['scales' => [7 => ['se' => 0.9]]]]);
        $this->assertSame(se_source::CONFLICT, $conflicting[7]['status']);
    }

    /**
     * The final result of the root is one tuple of the same row (re-audit 2026121700, #197 AK01/AK02/DoD01): θ, SE, N,
     * validity and the engine's status codes; the provisional rows of the running attempt and rows of other sources
     * (prior, legacy, recalibration) are not results of it; two final rows differing in θ are ambiguous.
     *
     * @return void
     */
    public function test_the_final_tuple_and_its_status(): void {
        global $DB;

        if (!isset($DB->get_columns('local_catquiz_personparams')['resultsource'])) {
            $this->markTestSkipped('engine without resultsource');
        }
        $cat = $this->catattempt(9030);
        // While it ran: provisional rows without an SE.
        $this->param((int) $cat->id, self::ROOT, null, 2, 7, ['ability' => -0.4, 'validationstatus' => 'provisional',
            'resultsource' => 'current']);
        // A prior estimate of the user in the context, carried into the attempt.
        $this->param((int) $cat->id, self::LOCAL, 0.2, 2, 7, ['ability' => 1.5, 'resultsource' => 'prior']);
        // The final rows.
        $this->param((int) $cat->id, self::ROOT, 0.3127, 2, 7, ['ability' => 0.4211, 'n' => 12, 'isvalid' => 1,
            'resultsource' => 'current', 'validationstatus' => '']);
        $this->param((int) $cat->id, self::LOCAL, 0.9, 2, 7, ['ability' => 0.5, 'n' => 3, 'isvalid' => 0,
            'resultsource' => 'current', 'validationstatus' => 'se_max,n_min']);

        $results = $this->results($cat);
        $this->assertSame(['theta' => 0.4211, 'se' => 0.3127, 'n' => 12, 'valid' => true, 'validation' => '',
            'status' => se_source::ENGINE_SCALE], $results[self::ROOT]);
        $this->assertSame(['theta' => 0.5, 'se' => 0.9, 'n' => 3, 'valid' => false, 'validation' => 'se_max,n_min',
            'status' => se_source::ENGINE_SCALE], $results[self::LOCAL], 'the prior row is not its result');
        $this->assertSame(['se' => 0.3127, 'status' => se_source::ENGINE_ROOT], $this->root($cat));

        // Finalised twice with another θ: ambiguous, none chosen — θ as well as SE.
        $this->param((int) $cat->id, self::ROOT, 0.3127, 2, 7, ['ability' => 0.9, 'n' => 12, 'isvalid' => 1,
            'resultsource' => 'current', 'validationstatus' => '']);
        $this->assertSame(se_source::AMBIGUOUS, $this->results($cat)[self::ROOT]['status']);
        $this->assertNull($this->results($cat)[self::ROOT]['theta']);
        $this->assertSame(['se' => null, 'status' => se_source::AMBIGUOUS], $this->root($cat));
    }

    /**
     * The host attempt names its CAT attempt only once (re-audit 2026121700, #197 AK01): the host's id, component,
     * user and activity. Two such rows, or one of another user or activity: the engine's results are not taken.
     *
     * @return void
     */
    public function test_the_cat_attempt_is_unique_and_the_sittings_own(): void {
        global $DB;

        $read = new \ReflectionMethod(attempt_collector::class, 'read_engine_attempt');
        $host = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => 1, 'userid' => 2, 'uniqueid' => 0,
            'attemptstate' => 'complete', 'attemptstopcriteria' => '', 'questionsattempted' => 3, 'difficultysum' => 0,
            'standarderror' => 0, 'measure' => 0, 'timecreated' => 1, 'timemodified' => 1]);
        // Another user's CAT attempt under the same host id, then one of another activity: not this sitting's.
        $foreign = $this->catattempt($host, 3);
        $this->param((int) $foreign->id, self::ROOT, 0.9, 3);
        $none = $read->invoke(null, $host);
        $this->assertSame(se_source::MISSING, $none['engineattemptsource']);
        $this->assertNull($none['finalse']);
        $DB->set_field('local_catquiz_attempts', 'userid', 2, ['id' => $foreign->id]);
        $DB->set_field('local_catquiz_attempts', 'instanceid', 5, ['id' => $foreign->id]);
        $this->assertSame(se_source::MISSING, $read->invoke(null, $host)['engineattemptsource']);
        $DB->delete_records('local_catquiz_attempts', ['id' => $foreign->id]);

        $mine = $this->catattempt($host);
        $this->param((int) $mine->id, self::ROOT, 0.25, 2, 7, ['ability' => 0.33, 'n' => 9, 'isvalid' => 1,
            'resultsource' => 'current', 'validationstatus' => '']);
        $DB->set_field('local_catquiz_attempts', 'personability_after_attempt', 0.33, ['id' => $mine->id]);
        $one = $read->invoke(null, $host);
        $this->assertSame('unique', $one['engineattemptsource']);
        $this->assertSame([0.25, se_source::ENGINE_ROOT, self::ROOT], [$one['finalse'], $one['finalsesource'],
            $one['rootscaleid']]);
        $this->assertEqualsWithDelta(0.33, $one['finaltheta'], 1e-9);
        $this->assertSame(9, $one['rootresult']['n']);

        // More than one CAT attempt of a host attempt the engine's own unique index excludes (local_catquiz issue #5);
        // the lab's check (count($owned) > 1 → ambiguous) stays for an engine without it.
        $this->assertTrue($DB->get_manager()->index_exists(
            new \xmldb_table('local_catquiz_attempts'),
            new \xmldb_index('attemptid', XMLDB_INDEX_UNIQUE, ['attemptid'])
        ));
    }

    /**
     * The engine's -1 for a scale without data is no precision for the validity rules.
     *
     * @return void
     */
    public function test_minus_one_is_no_precision_for_validity(): void {
        $thresholds = ['nmintest' => 0, 'nminscale' => 0, 'semax' => 1.0, 'rootscaleid' => self::ROOT, 'source' => 'engine'];
        $reasons = engine_validity::judge_scale(['n' => 5, 'fraction' => 0.5, 'se' => -1.0], $thresholds);

        $this->assertContains(engine_validity::SE_MISSING, $reasons);
    }

    /**
     * The model control: productive items only (unanswered and those the engine did not count left out), a parent's
     * information over its subtree, a polytomous item left out and said so — at the true parameters, 2PL by formula.
     *
     * @return void
     */
    public function test_the_model_control_counts_productive_items_by_subtree(): void {
        global $DB;

        $runid = 77;
        $items = [101 => [0.0, 1.2, self::LOCAL, null], 102 => [0.5, 0.8, 1979, null], 103 => [-0.3, 1.0, self::LOCAL, null],
            104 => [0.1, 1.0, self::LOCAL, '[0.1,0.4]'], 105 => [0.2, 1.5, 1979, null]];
        foreach ($items as $questionid => [$b, $a, $scale, $steps]) {
            $DB->insert_record('local_catquizlab_item', (object) ['runid' => $runid, 'questionid' => $questionid,
                'itemname' => 'q' . $questionid, 'truedifficulty' => $b, 'storeddifficulty' => $b, 'discrimination' => $a,
                'guessing' => 0, 'stepsjson' => $steps, 'assignedcatscaleid' => $scale, 'truecatscaleid' => $scale,
                'timecreated' => 1]);
        }
        // 105 unanswered, 103 not counted by the engine (a pilot), 104 polytomous.
        $responses = [101 => 1.0, 102 => 0.0, 103 => 1.0, 104 => 0.5, 105 => null];
        $byscale = [self::ROOT => ['101', '102', '104', '105'], self::LOCAL => ['101', '104'], 1979 => ['102', '105']];

        $result = precision::for_attempt($runid, [101, 102, 103, 104, 105], 0.2, [], $responses, $byscale, [103]);

        $info = static fn(float $theta, float $b, float $a): float => $a ** 2 * (1 / (1 + exp(-$a * ($theta - $b))))
            * (1 - 1 / (1 + exp(-$a * ($theta - $b))));
        $expected = $info(0.2, 0.0, 1.2) + $info(0.2, 0.5, 0.8);
        $this->assertSame(precision::SOURCE_PARTIAL, $result['source']);
        $this->assertSame(2, $result['nitems']);
        $this->assertEqualsWithDelta($expected, $result['information'], 1e-5);
        $this->assertEqualsWithDelta(1 / sqrt($expected), $result['global'], 1e-6);
        $this->assertEqualsWithDelta($expected, $result['scales'][self::ROOT]['information'], 1e-5);
        $this->assertEqualsWithDelta($info(0.2, 0.0, 1.2), $result['scales'][self::LOCAL]['information'], 1e-5);
        $this->assertSame(1, $result['scales'][1979]['nitems']);
        // What it could not count, said (re-audit 2026121700, #197 AK03): here only the polytomous item.
        $this->assertSame(['polytomous'], $result['partial']);
        $this->assertSame(['productive' => 3, 'withparams' => 3, 'used' => 2], $result['coverage']);
        $this->assertSame(precision::SOURCE_STORED, $result['storedsource']);

        // A pilot the engine played on the root (its played lists keep pilots, experiment 160) is still left out.
        $played = precision::for_attempt($runid, [101, 102, 103, 104, 105], 0.2, [], $responses, $byscale, [102]);
        $this->assertSame(['productive' => 2, 'withparams' => 2, 'used' => 1], $played['coverage']);
        $this->assertEqualsWithDelta(1 / sqrt($info(0.2, 0.0, 1.2)), $played['global'], 1e-6);
        // No list of played questions, no pilot record and a question without parameters: partial, said.
        $none = precision::for_attempt($runid, [101, 102, 999], 0.2, [], [101 => 1.0, 102 => 0.0, 999 => 1.0], null);
        $this->assertSame(precision::SOURCE_PARTIAL, $none['source']);
        $this->assertSame(['no-played-map', 'no-pilot-record', 'missing-params'], $none['partial']);
        $this->assertSame(['productive' => 3, 'withparams' => 2, 'used' => 2], $none['coverage']);
        // Stored (engine) parameters apart from the true ones: a disturbed pool differs.
        $DB->set_field('local_catquizlab_item', 'storeddifficulty', 1.5, ['runid' => $runid, 'questionid' => 101]);
        $disturbed = precision::for_attempt(
            $runid,
            [101, 102],
            0.2,
            [],
            [101 => 1.0, 102 => 0.0],
            [self::ROOT => [101, 102]],
            []
        );
        $this->assertSame([], $disturbed['partial']);
        $this->assertEqualsWithDelta(1 / sqrt($expected), $disturbed['global'], 1e-6, 'true parameters unchanged');
        $this->assertEqualsWithDelta(
            1 / sqrt($info(0.2, 1.5, 1.2) + $info(0.2, 0.5, 0.8)),
            $disturbed['globalstored'],
            1e-6
        );
    }
}
