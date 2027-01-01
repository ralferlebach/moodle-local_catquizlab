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

namespace local_catquizlab;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/fixtures/cross_process.php');

use local_catquizlab\local\execution_queue;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\experiment_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\experiment_container::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\execution_queue::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\kept_state::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\test_provisioner::class)]
/**
 * No double objects when the same step runs in several processes at once (#186 AK02/AK03, finding of 09.12.2026):
 * the runs of a sweep, the experiment's section and the start order, each created once — by real processes on the
 * database the suite runs on, released together. Nothing is deleted to make it so; existing rows are kept.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\experiment_service
 * @covers     \local_catquizlab\local\experiment_container
 * @covers     \local_catquizlab\local\execution_queue
 * @covers     \local_catquizlab\local\kept_state
 * @covers     \local_catquizlab\local\test_provisioner
 */
final class concurrent_setup_test extends \advanced_testcase {
    /** @var string The go marker's path. */
    protected $go;

    /** @var \local_catquizlab_generator The plugin's generator. */
    protected $generator;

    /**
     * Committed fixtures (the other processes must see them), outside the suite's test transaction.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is not available');
        }
        if ($DB->is_transaction_started()) {
            $DB->force_transaction_rollback();
        }
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
        $this->setAdminUser();
        $this->generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $this->go = make_request_directory() . '/go';
    }

    /**
     * What the other processes wrote is restored too.
     *
     * @return void
     */
    protected function tearDown(): void {
        \local_catquizlab_test_mark_tables_written();
        parent::tearDown();
    }

    /**
     * Run several processes, released together, and collect what each got.
     *
     * @param mixed[] $roles Role and experiment, one per process.
     * @return array<int, array<string, mixed>>
     */
    protected function together(array $roles): array {
        $sides = [];
        foreach ($roles as [$role, $experimentid]) {
            $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/concurrent_child.php', $role, $this->go,
                (string) $experimentid], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($process);
            $sides[] = [$process, $pipes];
        }
        // Every process has loaded Moodle and waits; then all at once.
        usleep(2500000);
        touch($this->go);
        $results = [];
        foreach ($sides as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), $stderr . $stdout);
            $lines = array_values(array_filter(explode("\n", trim((string) $stdout))));
            $results[] = json_decode((string) end($lines), true);
        }
        @unlink($this->go);

        return $results;
    }

    /**
     * Three processes expanding the same experiment: each planned run once.
     *
     * @return void
     */
    public function test_a_sweep_is_created_once(): void {
        global $DB;

        $experimentid = (int) $this->generator->create_experiment(['replications' => 3])->id;
        $results = $this->together([['create_sweep', $experimentid], ['create_sweep', $experimentid],
            ['create_missing_runs', $experimentid]]);

        $rows = $DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], '', 'id, cellkey, replication');
        $keys = array_map(static fn($r) => $r->cellkey . '|' . $r->replication, $rows);
        $this->assertGreaterThan(0, count($rows));
        $this->assertSame(count($keys), count(array_unique($keys)), 'no cell twice');
        $created = 0;
        foreach ($results as $result) {
            $created += is_array($result['created'] ?? null) ? count($result['created']) : (int) ($result['created'] ?? 0);
        }
        $this->assertSame(count($rows), $created, 'what was created adds up to the plan, once');
        foreach ($results as $result) {
            if (isset($result['runs'])) {
                $this->assertEqualsCanonicalizing(array_keys($rows), $result['runs'], 'each names the same runs');
            }
        }
    }

    /**
     * Setups of runs of one experiment and of another, at once: one section for the one, a section of its own for the
     * other, no number twice.
     *
     * @return void
     */
    public function test_a_section_is_created_once_per_experiment(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        set_config('experimentcourseid', (int) $course->id, 'local_catquizlab');
        $a = (int) $this->generator->create_experiment()->id;
        $b = (int) $this->generator->create_experiment()->id;
        $before = $DB->count_records('course_sections', ['course' => $course->id]);

        $results = $this->together([['provision', $a], ['provision', $a], ['provision', $a], ['provision', $b]]);

        foreach ($results as $result) {
            $this->assertTrue($result['ok'] ?? false, json_encode($result));
        }
        $this->assertSame($before + 2, $DB->count_records('course_sections', ['course' => $course->id]), 'two sections');
        $sectionsofa = array_unique(array_map(static fn($r) => $r['sectionid'], array_slice($results, 0, 3)));
        $this->assertCount(1, $sectionsofa, 'the three setups of one experiment share its section');
        $this->assertNotSame(reset($sectionsofa), $results[3]['sectionid']);
        $numbers = $DB->get_fieldset_select('course_sections', 'section', 'course = ?', [$course->id]);
        $this->assertSame(count($numbers), count(array_unique($numbers)), 'no section number twice');
    }

    /**
     * Two presses of Start in two browsers at once: one order in the line.
     *
     * @return void
     */
    public function test_two_starts_make_one_order(): void {
        global $DB;

        $experimentid = (int) $this->generator->create_experiment()->id;
        $results = $this->together([['start', $experimentid], ['start', $experimentid]]);

        $this->assertSame(1, $DB->count_records('local_catquizlab_execqueue', ['experimentid' => $experimentid]));
        $this->assertNotNull(execution_queue::entry_of($experimentid));
        foreach ($results as $result) {
            $this->assertTrue(($result['ok'] ?? false) || ($result['reason'] ?? '') === 'busy', json_encode($result));
        }
    }

    /**
     * What the plugin keeps in its configuration, written for the first time by several processes at once: none of them
     * fails, and what is decided once is the same for all.
     *
     * Two pipeline ticks at once on a new site ended with a database error in one of them (CI of 29.12.2026).
     *
     * @return void
     */
    public function test_state_is_kept_by_several_processes_at_once(): void {
        global $DB;

        $results = $this->together(array_fill(0, 4, ['keep', 0]));

        foreach ($results as $result) {
            $this->assertArrayNotHasKey('exception', $result, json_encode($result));
            $this->assertCount(150, $result['once']);
            $this->assertSame($results[0]['once'], $result['once'], 'the first one written stands, for everybody');
        }
        $this->assertSame(300, $DB->count_records_select(
            'config_plugins',
            'plugin = ? AND ' . $DB->sql_like('name', '?'),
            ['local_catquizlab', 'kept%']
        ));
    }

    /**
     * Setups that add their activities to the lab's course at once: every activity is there and in its section, once.
     *
     * @return void
     */
    public function test_activities_added_at_once_all_stand_in_their_section(): void {
        global $DB;

        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->getDataGenerator()->create_course()->id]);
        $results = $this->together(array_fill(0, 3, ['addactivity', (int) $page->cmid]));
        $made = array_column($results, 'cmid');

        $this->assertCount(3, array_unique($made), json_encode($results));
        $sectionid = $DB->get_field('course_modules', 'section', ['id' => $page->cmid]);
        $sequence = array_map('intval', explode(',', $DB->get_field('course_sections', 'sequence', ['id' => $sectionid])));
        $this->assertEqualsCanonicalizing([(int) $page->cmid, ...$made], $sequence);
        $this->assertEqualsCanonicalizing($sequence, array_keys(get_fast_modinfo($page->course)->get_cms()));
    }

    /**
     * While another setup adds its activity for too long, a setup says so instead of failing in the database.
     *
     * @return void
     */
    public function test_a_setup_says_that_the_course_is_busy(): void {
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->getDataGenerator()->create_course()->id]);
        $results = $this->together([['holdcourse', (int) $page->cmid], ['addwhileheld', (int) $page->cmid]]);

        $this->assertSame('container:sectionbusy', $results[1]['exception'] ?? '');
    }
}
