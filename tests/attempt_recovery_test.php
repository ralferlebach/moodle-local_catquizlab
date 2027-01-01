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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/catquizlab/tests/fixtures/engine_world.php');

use local_catquizlab\external\job_claim;
use local_catquizlab\external\job_complete;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\incomplete_recovery;
use local_catquizlab\local\registry;
use local_catquizlab\local\repair_plan;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\attempt_history::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\run_lifecycle::class)]
/**
 * A sitting that fails, is diagnosed, retried and completed (#98).
 *
 * Driven through the same web services the worker calls, in the order it
 * calls them.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\attempt_history
 * @covers     \local_catquizlab\local\run_lifecycle
 */
final class attempt_recovery_test extends \advanced_testcase {
    use \local_catquizlab\tests\engine_world;

    /** @var string A failure as the worker reports it, taken from a live installation. */
    const FAILURE = 'Attempt did not reach the finish page after 1 answer(s). '
        . 'url=https://example.org/mod/adaptivequiz/attempt.php?cmid=12&sesskey=abc123 '
        . 'title="Fehler | Client01" error="Fehler: Division by zero" '
        . 'errorcode="Weitere Informationen über diesen Fehler" '
        . '| server replay: DivisionByZeroError at local/catquiz/classes/local/model/model_raschmodel.php:734';

    /**
     * A run of three sittings, one of which will fail.
     *
     * @return array [runid, attempt ids]
     */
    protected function run_of_three(): array {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_READY, ['id' => $run->id]);
        // What a report is checked against (#173): the run's activity; accounts and engine attempts come per sitting.
        $this->world_activity((int) $run->id);

        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $person = $generator->create_person(['runid' => $run->id]);
            $ids[] = (int) $DB->insert_record('local_catquizlab_attempt', (object) [
                'runid' => $run->id, 'personid' => $person->id,
                'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0,
                'timecreated' => time(), 'timemodified' => time(),
            ]);
        }

        return [(int) $run->id, $ids];
    }

    /**
     * Confirm the plan that puts the incomplete sittings back.
     *
     * @param int $runid The run.
     * @return mixed[] What became of it.
     */
    protected function put_back(int $runid): array {
        $plan = repair_plan::finding('requeueincomplete', $runid);
        $done = repair_plan::confirm_incomplete($runid, $plan['shown'], $plan['params']['batch']);
        $this->assertTrue($done['ok']);

        return incomplete_recovery::outcome($runid, $done['batch']);
    }

    /**
     * Failure, diagnosis, retry, success — with the history intact.
     *
     * @return void
     */
    public function test_a_failed_sitting_is_diagnosed_retried_and_completed(): void {
        global $DB;
        $this->resetAfterTest();
        // Two workers (#184: an unknown worker past the limit gets nothing).
        set_config('worker_concurrency', 4, 'local_catquizlab');
        $this->setAdminUser();

        [$runid, $ids] = $this->run_of_three();

        // The engine attempts reported here have no engine data behind them, so a finished sitting waits for its trace
        // (#138); the trace then arrives through the retry the pipeline makes, with the engine's data stood in for.
        $arrive = static function () use ($DB): void {
            attempt_scheduler::retry_pending_traces(
                time() + attempt_scheduler::TRACE_RETRY_DELAY + 1,
                static function (int $id) use ($DB): array {
                    $trace = ['items' => [101], 'responses' => [101 => 1.0], 'nitems' => 1];
                    $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id,
                        'status' => attempt_scheduler::STATUS_COLLECTED, 'tracejson' => json_encode($trace)]);

                    return $trace;
                }
            );
        };

        // Two sittings play through; the third fails on its last try.
        foreach ([0, 1] as $index) {
            $claim = job_claim::execute(
                'worker-a',
                \local_catquizlab\external\job_claim::WORKER_CONTRACT,
                worker_registry::generation_of('worker-a')
            );
            [$engine] = $this->world_engine((int) $claim['attemptid']);
            job_complete::execute(
                (int) $claim['attemptid'],
                'finished',
                5000,
                $engine,
                '',
                '',
                'worker-a',
                '',
                (int) $claim['executionid'],
                worker_registry::generation_of('worker-a')
            );
        }
        $arrive();
        $claim = job_claim::execute(
            'worker-b',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            worker_registry::generation_of('worker-b')
        );
        $failing = (int) $claim['attemptid'];
        $DB->set_field('local_catquizlab_attempt', 'tries', attempt_scheduler::MAX_TRIES, ['id' => $failing]);
        job_complete::execute(
            $failing,
            'failed',
            0,
            0,
            self::FAILURE,
            '',
            'worker-b',
            '',
            (int) $claim['executionid'],
            worker_registry::generation_of('worker-b')
        );

        $status = (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $failing]);
        $this->assertSame(attempt_scheduler::STATUS_FAILED, $status);
        $this->assertFalse(run_lifecycle::is_complete($runid), 'a run with a failed sitting is complete');

        // Diagnosis: the failure in fields, without the session key.
        $failure = null;
        foreach (attempt_history::of_attempt($failing) as $row) {
            if ($row['outcome'] === attempt_history::FAILED) {
                $failure = $row;
            }
        }
        $this->assertNotNull($failure);
        $this->assertSame('answering', $failure['diagnosis']['phase']);
        $this->assertSame(2, $failure['diagnosis']['slot']);
        $this->assertSame('DivisionByZeroError', $failure['diagnosis']['exception']);
        $this->assertSame(734, $failure['diagnosis']['line']);
        $this->assertStringNotContainsString('sesskey', $failure['diagnosis']['url']);
        $this->assertArrayNotHasKey('errorcode', $failure['diagnosis'], 'link text taken for an error code');
        $this->assertSame('worker-b', $failure['workerid']);

        // Retry of every incomplete sitting: the failed one goes back, the two
        // collected ones are not touched.
        $collected = static function () use ($DB, $runid): array {
            return $DB->get_records_select(
                'local_catquizlab_attempt',
                'runid = ? AND status = ?',
                [$runid, attempt_scheduler::STATUS_COLLECTED],
                'id',
                'id, timemodified, engineattemptid'
            );
        };
        $collectedbefore = $collected();
        $this->assertSame(['requeued' => 1], $this->put_back($runid)['changed']);
        $this->assertEquals($collectedbefore, $collected());

        // Success on the retry.
        $claim = job_claim::execute(
            'worker-c',
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            worker_registry::generation_of('worker-c')
        );
        $this->assertSame($failing, (int) $claim['attemptid']);
        [$engine] = $this->world_engine($failing);
        job_complete::execute(
            $failing,
            'finished',
            5000,
            $engine,
            '',
            '',
            'worker-c',
            '',
            (int) $claim['executionid'],
            worker_registry::generation_of('worker-c')
        );
        $arrive();

        $this->assertTrue(run_lifecycle::is_complete($runid), 'every planned sitting collected, yet not complete');

        // And the history still has the failure it had before the retry.
        $outcomes = array_column(attempt_history::of_attempt($failing), 'outcome');
        $this->assertContains(attempt_history::FAILED, $outcomes);
        $this->assertContains(attempt_history::REQUEUED, $outcomes);
        $this->assertSame(attempt_history::COLLECTED, end($outcomes));
    }

    /**
     * A sitting that fails the same way after every retry is not retried forever.
     *
     * @return void
     */
    public function test_a_deterministic_failure_stops_being_requeued(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$runid, $ids] = $this->run_of_three();
        $stubborn = $ids[0];

        for ($cycle = 1; $cycle <= run_lifecycle::MAX_FUTILE_RETRIES + 1; $cycle++) {
            $DB->update_record('local_catquizlab_attempt', (object) [
                'id' => $stubborn, 'status' => attempt_scheduler::STATUS_FAILED,
                'tries' => attempt_scheduler::MAX_TRIES, 'lasterror' => self::FAILURE,
            ]);
            attempt_history::record($stubborn, attempt_history::FAILED, ['detail' => self::FAILURE]);

            if ($cycle <= run_lifecycle::MAX_FUTILE_RETRIES) {
                $this->assertSame(['requeued' => 1], $this->put_back($runid)['changed'], 'cycle ' . $cycle . ' was not retried');
            } else {
                // Three retries, three identical failures: a fourth changes
                // nothing, and a bulk action must not loop on it.
                $plan = repair_plan::finding('requeueincomplete', $runid);
                $this->assertSame([0, 1], [$plan['affected'], $plan['left'][0]['n']]);
                $this->assertFalse(repair_plan::confirm_incomplete($runid, $plan['shown'], $plan['params']['batch'])['ok']);
                $status = (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $stubborn]);
                $this->assertSame(attempt_scheduler::STATUS_FAILED, $status);
            }
        }
    }

    /**
     * Complete means collected, none failed, none open — nothing less.
     *
     * @return void
     */
    public function test_complete_is_one_rule(): void {
        global $DB;
        $this->resetAfterTest();

        [$runid, $ids] = $this->run_of_three();
        $this->assertFalse(run_lifecycle::is_complete($runid), 'nothing collected yet');

        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_COLLECTED, ['id' => $ids[0]]);
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_COLLECTED, ['id' => $ids[1]]);
        $this->assertFalse(run_lifecycle::is_complete($runid), 'one still open');

        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_FAILED, ['id' => $ids[2]]);
        $this->assertFalse(run_lifecycle::is_complete($runid), 'one failed');

        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_COLLECTED, ['id' => $ids[2]]);
        $this->assertTrue(run_lifecycle::is_complete($runid));
    }

    /**
     * The browser's record reaches the attempt history, without secrets (#100).
     *
     * @return void
     */
    public function test_the_browser_record_reaches_the_history(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        [$runid, $ids] = $this->run_of_three();
        // Through the web service's own return cleaning, as the worker receives
        // it: a field the return description lacks is dropped there, and
        // calling execute() alone does not show that.
        $claim = \core_external\external_api::clean_returnvalue(
            job_claim::execute_returns(),
            job_claim::execute(
                'worker-x',
                \local_catquizlab\external\job_claim::WORKER_CONTRACT,
                worker_registry::generation_of('worker-x')
            )
        );
        $this->assertSame(1, (int) $claim['execution']);
        $this->assertGreaterThan(0, (int) $claim['experimentid']);

        $attemptid = (int) $claim['attemptid'];
        $DB->set_field('local_catquizlab_attempt', 'tries', attempt_scheduler::MAX_TRIES, ['id' => $attemptid]);
        job_complete::execute(
            $attemptid,
            'failed',
            0,
            0,
            'fetch failed',
            json_encode([
            'browser'   => ['events' => [
                ['at' => 10, 'type' => 'click', 'detail' => 'submit answer 3'],
                ['at' => 40, 'type' => 'context-lost', 'detail' => 'read question: Execution context was destroyed'],
                ['at' => 90, 'type' => 'navigated', 'detail' => 'https://x.org/mod/adaptivequiz/attempt.php?sesskey=abc123'],
            ], 'statuses' => [['status' => 500, 'url' => 'https://x.org/mod/adaptivequiz/attempt.php']]],
            'transport' => ['wsfunction' => 'local_catquizlab_oracle_answer', 'status' => 0, 'code' => 'ECONNRESET',
                'elapsedms' => 1234],
            'artefacts' => ['path' => 'experiment-1/run-2/attempt-3/execution-1', 'files' => ['screenshot-last.jpg']],
            ]),
            'worker-x',
            '',
            (int) $claim['executionid'],
            worker_registry::generation_of('worker-x')
        );

        $failure = null;
        foreach (attempt_history::of_attempt($attemptid) as $row) {
            if ($row['outcome'] === attempt_history::FAILED) {
                $failure = $row;
            }
        }
        $this->assertNotNull($failure);
        $this->assertSame('ECONNRESET', $failure['diagnosis']['transport']['code']);
        $this->assertSame('context-lost', $failure['diagnosis']['browser']['events'][1]['type']);
        $this->assertSame('experiment-1/run-2/attempt-3/execution-1', $failure['diagnosis']['artefacts']['path']);
        // A session key in a recorded URL does not reach the database.
        $this->assertStringNotContainsString('abc123', json_encode($failure['diagnosis']));
    }
}
