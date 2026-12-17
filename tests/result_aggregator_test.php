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
 * Tests for the result aggregator.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab;

use local_catquizlab\local\result_aggregator;
use local_catquizlab\local\person_generator;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\task\aggregate_results;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\result_aggregator::class)]
/**
 * Result aggregator tests.
 *
 * @covers \local_catquizlab\local\result_aggregator
 */
final class result_aggregator_test extends \advanced_testcase {
    /**
     * Create a run whose four persons each have a collected attempt whose final
     * estimate is exactly their true ability plus a fixed offset.
     *
     * @param float $offset The estimation offset to bake into each trace.
     * @return int The run id.
     */
    protected function run_with_traces(float $offset): int {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();

        $definition = [
            'persons' => [
                'count'   => 4,
                'stratum' => 'conforming',
                'naming'  => ['pattern' => 'P-{stratum}-{index:03d}'],
            ],
            'pool'    => ['scales' => ['categories' => 1, 'subcategories' => 1]],
        ];
        person_generator::generate_and_persist($run->id, $definition, 42);

        $now = time();
        foreach ($DB->get_records('local_catquizlab_person', ['runid' => $run->id]) as $person) {
            $profile = json_decode($person->profilejson, true);
            $true = (float) $profile['global'];
            $DB->insert_record('local_catquizlab_attempt', (object) [
                'runid'        => $run->id,
                'personid'     => $person->id,
                'status'       => attempt_scheduler::STATUS_COLLECTED,
                'tracejson'    => json_encode([
                    'finaltheta' => $true + $offset,
                    'finalse'    => 0.30, 'finalsesource' => 'engine-root',
                    'items'      => ['q1', 'q2', 'q3'],
                    'responses'  => [1 => 1.0, 2 => 0.0, 3 => 1.0],
                ]),
                'timecreated'  => $now,
                'timemodified' => $now,
            ]);
        }

        return $run->id;
    }

    /**
     * Aggregation stores the metric rows, and a constant offset gives that bias.
     *
     * @return void
     */
    public function test_aggregate_persists_metrics(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->run_with_traces(0.5);
        $written = result_aggregator::aggregate($runid, 100);

        $this->assertGreaterThan(0, $written);

        $bias = $DB->get_field(
            'local_catquizlab_result',
            'value',
            ['runid' => $runid, 'metric' => 'bias', 'scope' => 'run']
        );
        $this->assertEqualsWithDelta(0.5, (float) $bias, 1e-6);

        $meanlength = $DB->get_field(
            'local_catquizlab_result',
            'value',
            ['runid' => $runid, 'metric' => 'meanlength', 'scope' => 'run']
        );
        $this->assertEqualsWithDelta(3.0, (float) $meanlength, 1e-6);

        $n = $DB->get_field(
            'local_catquizlab_result',
            'value',
            ['runid' => $runid, 'metric' => 'n', 'scope' => 'run']
        );
        $this->assertSame(4, (int) $n);

        // Exposure detail is stored as JSON.
        $exposure = $DB->get_field(
            'local_catquizlab_result',
            'detailjson',
            ['runid' => $runid, 'metric' => 'exposure', 'scope' => 'run']
        );
        $this->assertNotEmpty(json_decode((string) $exposure, true));
    }

    /**
     * Recomputing replaces the run-scope rows rather than duplicating them.
     *
     * @return void
     */
    public function test_aggregate_is_idempotent(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->run_with_traces(0.5);
        $first = result_aggregator::aggregate($runid);
        $after1 = $DB->count_records('local_catquizlab_result', ['runid' => $runid]);
        $second = result_aggregator::aggregate($runid);
        $after2 = $DB->count_records('local_catquizlab_result', ['runid' => $runid]);

        $this->assertSame($first, $second);
        $this->assertSame($after1, $after2);
    }

    /**
     * Aggregation also writes per-stratum scopes alongside the run scope.
     *
     * @return void
     */
    public function test_aggregate_per_stratum(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $now = time();

        foreach (['conforming' => 0.0, 'chaotic' => 1.0] as $stratum => $global) {
            $person = $generator->create_person([
                'runid'       => $run->id,
                'stratum'     => $stratum,
                'profilejson' => json_encode(['global' => $global]),
            ]);
            $DB->insert_record('local_catquizlab_attempt', (object) [
                'runid'        => $run->id,
                'personid'     => $person->id,
                'status'       => attempt_scheduler::STATUS_COLLECTED,
                'tracejson'    => json_encode(['finaltheta' => $global, 'finalse' => 0.3,
                    'finalsesource' => 'engine-root', 'items' => ['q1', 'q2'],
                    'responses' => [1 => 1.0, 2 => 0.0]]),
                'timecreated'  => $now,
                'timemodified' => $now,
            ]);
        }

        result_aggregator::aggregate($run->id);

        $this->assertTrue($DB->record_exists(
            'local_catquizlab_result',
            ['runid' => $run->id, 'scope' => 'run', 'metric' => 'bias']
        ));
        $this->assertTrue($DB->record_exists(
            'local_catquizlab_result',
            ['runid' => $run->id, 'scope' => 'stratum:conforming', 'metric' => 'bias']
        ));
        $this->assertTrue($DB->record_exists(
            'local_catquizlab_result',
            ['runid' => $run->id, 'scope' => 'stratum:chaotic', 'metric' => 'bias']
        ));

        // Each stratum aggregates exactly its own attempt.
        $n = $DB->get_field(
            'local_catquizlab_result',
            'value',
            ['runid' => $run->id, 'scope' => 'stratum:chaotic', 'metric' => 'n']
        );
        $this->assertSame(1, (int) $n);
    }

    /**
     * The ad-hoc task aggregates when queued and run.
     *
     * @return void
     */
    public function test_task_aggregates(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->run_with_traces(0.5);
        result_aggregator::queue($runid);

        $tasks = \core\task\manager::get_adhoc_tasks(aggregate_results::class);
        $this->assertCount(1, $tasks);

        $task = reset($tasks);
        ob_start();
        $task->execute();
        ob_end_clean();

        $this->assertTrue($DB->record_exists(
            'local_catquizlab_result',
            ['runid' => $runid, 'scope' => 'run', 'metric' => 'rmse']
        ));
    }

    /**
     * The stored results read back as flat, export-ready rows.
     *
     * @return void
     */
    public function test_results_reader(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $runid = $this->run_with_traces(0.0);
        result_aggregator::aggregate($runid);

        $rows = result_aggregator::results($runid);
        $this->assertNotEmpty($rows);
        $this->assertArrayHasKey('metric', $rows[0]);
        $this->assertArrayHasKey('value', $rows[0]);
    }

    /**
     * Clear the aggregation task's seam after every test.
     *
     * @return void
     */
    protected function tearDown(): void {
        aggregate_results::$beforecommit = null;
        parent::tearDown();
    }

    /**
     * A run whose last sitting ended: AGGREGATING, its one task with the run's aggregation generation.
     *
     * @return array{0: int, 1: object} The run and its task's custom data.
     */
    protected function aggregating_run(): array {
        global $DB;

        $this->resetAfterTest();
        // The task's own transaction is the outermost one, as under cron: its rollback is a real one.
        $this->preventResetByRollback();
        $this->setAdminUser();
        $runid = $this->run_with_traces(0.5);
        \local_catquizlab\local\run_lifecycle::set_status($runid, \local_catquizlab\local\registry::STATUS_RUNNING, 'test');
        $this->assertSame('aggregating', \local_catquizlab\local\run_lifecycle::attempt_finished($runid));
        $tasks = \core\task\manager::get_adhoc_tasks(aggregate_results::class);
        $this->assertCount(1, $tasks);
        $data = reset($tasks)->get_custom_data();
        $this->assertSame(\local_catquizlab\local\run_lifecycle::aggregation_generation($runid), $data->generation);
        $this->assertSame(20, strlen($data->generation));
        $DB->delete_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\aggregate_results']);

        return [$runid, $data];
    }

    /**
     * Run one aggregation task, its output kept out of the test's.
     *
     * @param object $data The task's custom data.
     * @return void
     */
    protected function run_aggregation($data): void {
        $task = new aggregate_results();
        $task->set_custom_data($data);
        ob_start();
        try {
            $task->execute();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * An aggregation task of an earlier generation aggregates nothing; the current one finishes the run, and run
     * again after that end it writes nothing again (re-audit 05.12.2026 P05).
     *
     * @covers \local_catquizlab\task\aggregate_results::execute
     * @return void
     */
    public function test_only_the_current_aggregation_generation_aggregates(): void {
        global $DB;
        [$runid, $data] = $this->aggregating_run();
        $stale = clone $data;
        $stale->generation = 'an-earlier-one';
        $this->run_aggregation($stale);
        $legacy = (object) ['runid' => $runid, 'poolsize' => null];
        $this->run_aggregation($legacy);
        $this->assertSame(
            \local_catquizlab\local\registry::STATUS_AGGREGATING,
            (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid])
        );
        $this->assertSame(0, $DB->count_records('local_catquizlab_result', ['runid' => $runid]));

        $this->run_aggregation($data);
        $this->assertSame(
            \local_catquizlab\local\registry::STATUS_FINISHED,
            (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid])
        );
        $rows = $DB->get_fieldset_select('local_catquizlab_result', 'id', 'runid = ? ORDER BY id', [$runid]);
        $this->assertNotEmpty($rows);

        // The same task again — Moodle runs a task again that died after its commit: no second aggregation.
        $this->run_aggregation($data);
        $this->assertSame($rows, $DB->get_fieldset_select('local_catquizlab_result', 'id', 'runid = ? ORDER BY id', [$runid]));
    }

    /**
     * Results and the run's end are one commit: an aggregation that dies before it leaves no results and no FINISHED
     * (re-audit 05.12.2026 P05).
     *
     * @covers \local_catquizlab\task\aggregate_results::execute
     * @return void
     */
    public function test_a_failure_before_the_commit_leaves_no_half_results(): void {
        global $DB;
        [$runid, $data] = $this->aggregating_run();
        aggregate_results::$beforecommit = static function (): void {
            throw new \coding_exception('dies before the commit');
        };
        $this->run_aggregation($data);
        $this->assertSame(0, $DB->count_records('local_catquizlab_result', ['runid' => $runid]));
        $this->assertSame(
            \local_catquizlab\local\registry::STATUS_FAILED,
            (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid])
        );
    }

    /**
     * An aggregation that finds the run's setup lock taken — a reset under way — is not ended as done (P05).
     *
     * @covers \local_catquizlab\task\aggregate_results::execute
     * @return void
     */
    public function test_an_aggregation_that_finds_the_run_lock_taken_is_retried(): void {
        global $CFG, $DB;
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        [$runid, $data] = $this->aggregating_run();
        $held = \core\lock\lock_config::get_lock_factory('local_catquizlab_setup')->get_lock('run_' . $runid, 0);
        $this->assertNotFalse($held);
        try {
            $this->run_aggregation($data);
            $this->fail('An aggregation without the run lock must not end as done.');
        } catch (\moodle_exception $e) {
            $this->assertSame('aggregationbusy', $e->errorcode);
        } finally {
            $held->release();
        }
        $this->assertSame(
            \local_catquizlab\local\registry::STATUS_AGGREGATING,
            (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid])
        );
    }
}
