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

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\cat_item_provisioner;
use local_catquizlab\local\circuit_breaker;
use local_catquizlab\local\completion_contract;
use local_catquizlab\local\environment;
use local_catquizlab\local\execution_queue;
use local_catquizlab\local\experiment_continue;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_runner;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\experiment_status;
use local_catquizlab\local\live_progress;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_orchestrator;
use local_catquizlab\local\setup_evidence;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\experiment_continue::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\setup_evidence::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\cat_item_provisioner::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\materialiser::class)]
/**
 * Stress test 2 of CLARA (02.12.2026) on a real setup with the engine (#186 DoD01).
 *
 * Six runs, six strategies. One is set up, played and finished. The other five fail in materialisation the way the
 * five on CLARA did: the engine cannot load their pools because the revision changes under every load — induced here
 * through the engine's own test seam (catscale::$beforeload), the condition a global purge of the pool revisions by a
 * parallel materialisation produced there. Then what the operator did on CLARA: the circuit breaker's "reset and
 * continue" on each. Until 0.7.95 that made the five "ready" with nothing built, the experiment "Complete" at 3 of 3
 * sittings. Now the five stay failed, the experiment is blocked at 3 of 18, and one Continue sets the five up again,
 * with the finished run untouched and nothing created twice.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\experiment_continue
 * @covers     \local_catquizlab\local\setup_evidence
 * @covers     \local_catquizlab\local\cat_item_provisioner
 * @covers     \local_catquizlab\local\materialiser
 */
final class experiment_continue_test extends \advanced_testcase {
    /** @var string[] The six strategies of stress test 2. */
    protected const STRATEGIES = ['classic', 'fastest', 'allsubs', 'highestsub', 'lowestsub', 'relsubs'];

    /** @var int People per run. */
    protected const PERSONS = 3;

    /** @var int Items per run: 2 categories × 2 subscales × 3. */
    protected const ITEMS = 12;

    /**
     * Clear the engine's seam after every test.
     *
     * @return void
     */
    protected function tearDown(): void {
        if (class_exists('\local_catquiz\catscale')) {
            \local_catquiz\catscale::$beforeload = null;
        }
        parent::tearDown();
    }

    /**
     * A site that can set runs up for real, and an experiment of six strategies.
     *
     * @return int[] The runs, in creation order.
     */
    protected function experiment(): array {
        global $CFG;

        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->setAdminUser();
        if (!environment::engine_available() || !environment::adaptivequiz_available()) {
            $this->markTestSkipped('Needs local_catquiz and mod_adaptivequiz: the runs are set up as on a real site.');
        }
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $course = $this->getDataGenerator()->create_course();
        set_config(\local_catquizlab\local\experiment_container::SETTING_COURSE, $course->id, 'local_catquizlab');

        $definition = experiment_definition::example_baseline();
        $definition['name'] = 'Stress test 2';
        $definition['persons']['count'] = self::PERSONS;
        $definition['pool']['scales'] = ['categories' => 2, 'subcategories' => 2, 'itemspersubscale' => 3];
        $definition['budgets']['global']['minitems'] = 2;
        $definition['sweep']['factors']['strategy'] = self::STRATEGIES;
        $saved = experiment_service::save($definition);
        $runs = experiment_service::create_sweep((int) $saved['id'])['runs'];
        $this->assertCount(6, $runs);

        return array_map('intval', $runs);
    }

    /**
     * Make the engine's pool revision change under every load: the engine gives up with "poolunstable".
     *
     * @return void
     */
    protected function unstable_pools(): void {
        \local_catquiz\catscale::$beforeload = static function (): void {
            \local_catquiz\local\pool_revision::all_changed();
        };
    }

    /**
     * Set a run up the way its task does, retries included, and report it as the task reports it.
     *
     * @param int $runid The run.
     * @return array The last setup result.
     */
    protected function set_up_run(int $runid): array {
        run_lifecycle::start($runid);
        $this->drop_setup_tasks();
        for ($try = 0; $try <= 10; $try++) {
            $result = run_orchestrator::setup($runid);
            if (empty($result['transient'])) {
                break;
            }
        }
        run_lifecycle::provisioned($runid, !empty($result['ok']), (string) ($result['reason'] ?? ''));

        return $result;
    }

    /**
     * The setup tasks start() queued: the test sets the runs up itself.
     *
     * @return void
     */
    protected function drop_setup_tasks(): void {
        global $DB;

        $DB->delete_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run']);
    }

    /**
     * Every sitting of a run collected with a regular end, and the run finished.
     *
     * @param int $runid The run.
     * @return void
     */
    protected function play(int $runid): void {
        global $DB;

        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_COLLECTED, ['runid' => $runid]);
        $DB->set_field(
            'local_catquizlab_attempt',
            'completionjson',
            json_encode(['class' => completion_contract::REGULAR]),
            ['runid' => $runid]
        );
        run_lifecycle::set_status($runid, registry::STATUS_FINISHED, 'test');
    }

    /**
     * What a finished run is made of, as a hash: its sittings, people, items, questions, activity and engine items.
     *
     * @param int $runid The run.
     * @return string
     */
    protected function fingerprint(int $runid): string {
        global $DB;

        $parts = [
            $DB->get_records('local_catquizlab_attempt', ['runid' => $runid], 'id', 'id, personid, status, completionjson'),
            $DB->get_records('local_catquizlab_person', ['runid' => $runid], 'id', 'id, moodleuserid'),
            $DB->get_records('local_catquizlab_item', ['runid' => $runid], 'id', 'id, questionid, itemkey'),
            $DB->get_record('local_catquizlab_run', ['id' => $runid], 'id, status, testcmid, seed, cellkey'),
            $DB->get_records_sql(
                'SELECT i.id, i.componentid, i.activeparamid FROM {local_catquiz_items} i
                   JOIN {local_catquizlab_scalemap} m ON m.catscaleid = i.catscaleid
                  WHERE m.runid = ? ORDER BY i.id',
                [$runid]
            ),
        ];

        return sha1(json_encode($parts));
    }

    /**
     * Questions carrying the run's ID number: one per planned item, never more.
     *
     * @param int $runid The run.
     * @return int
     */
    protected function questions_of(int $runid): int {
        global $DB;

        return $DB->count_records_select('question_bank_entries', $DB->sql_like('idnumber', ':p'), ['p' => 'r' . $runid . '-%']);
    }

    /**
     * CLARA's stress test 2, from the failed setups to six of six with one Continue.
     *
     * @return void
     */
    public function test_stress_test_2_goes_on_with_one_continue(): void {
        global $DB;

        $runs = $this->experiment();
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runs[0]]);
        $finished = array_pop($runs);

        // The one that worked: set up, played, finished.
        $this->assertTrue($this->set_up_run($finished)['ok']);
        $this->play($finished);
        $before = $this->fingerprint($finished);

        // The five whose materialisation the engine could not answer for.
        $this->unstable_pools();
        foreach ($runs as $runid) {
            $result = $this->set_up_run($runid);
            $this->assertFalse($result['ok']);
            $this->assertSame(run_orchestrator::STAGE_MATERIALISE, $result['failedstage']);
            $this->assertSame(registry::STATUS_FAILED, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]));
        }
        \local_catquiz\catscale::$beforeload = null;

        // What the operator did on CLARA: the breaker's reset on each. Not "ready" with nothing built (AK02).
        foreach ($runs as $runid) {
            $reset = circuit_breaker::reset_and_continue($runid);
            $this->assertFalse($reset['ok'], 'run ' . $runid . ' was made ready without its setup');
            $this->assertSame(registry::STATUS_FAILED, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]));
        }

        // Not complete, not ready: blocked at 3 of 18, the five named (AK05).
        $runner = experiment_runner::state($experimentid);
        $this->assertSame(experiment_runner::STATE_BLOCKED, $runner['state']);
        $this->assertTrue($runner['cancontinue']);
        $progress = live_progress::snapshot($experimentid);
        $this->assertSame([self::PERSONS, 6 * self::PERSONS], [$progress['done'], $progress['total']]);
        $this->assertSame(live_progress::BLOCKED, $progress['state']);
        $this->assertSame(5, $progress['now']['setupruns']);
        // The reason is the setup of the five, all named — not "Run #… was stopped after repeated failures" for the
        // first of them (found by the interface end-to-end run of 03.12.2026).
        $this->assertStringContainsString('The setup of 5 run(s) failed or never happened', $progress['reason']);
        experiment_status::reset();
        $status = experiment_status::snapshot($experimentid, true);
        $this->assertSame(['blocked', 'continue'], [$status['phase'], $status['next']['kind']]);
        $this->assertSame($progress['reason'], $status['reason']);
        $this->assertTrue($status['hasproblems'], 'never "No problems" beside five runs without their setup');
        $this->assertStringContainsString('5 run(s) without their setup', $status['problemtext']);
        $library = experiment_status::library([$experimentid])[$experimentid];
        $this->assertSame(['blocked', self::PERSONS, 6 * self::PERSONS], [$library['phase'], $library['done'], $library['total']]);

        // The preview: five set up again (nothing collected of them), the finished one left alone.
        $preview = experiment_continue::preview($experimentid);
        $this->assertTrue($preview['ok']);
        $actions = array_column($preview['runs'], 'action', 'runid');
        $this->assertSame(experiment_continue::DONE, $actions[$finished]);
        foreach ($runs as $runid) {
            $this->assertSame(experiment_continue::SETUP, $actions[$runid]);
        }

        // One Continue. Twice, as people press buttons: the second finds them being set up (AK03).
        $result = experiment_continue::continue($experimentid);
        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame(5, $result['setup'], json_encode($result));
        $again = experiment_continue::continue($experimentid);
        $this->assertSame([0, 5], [$again['setup'], $again['settingup']]);
        $this->assertNotNull(execution_queue::state_of($experimentid), 'in the line');
        execution_queue::advance();
        $this->assertNotNull(execution_queue::state_of($experimentid), 'the line keeps it while its setups are to come');
        $this->assertSame(
            5,
            $DB->count_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run']),
            'one setup task per run, no duplicates'
        );

        // The setups, by their tasks.
        $this->expectOutputRegex('/setup ok/');
        $this->runAdhocTasks('\\local_catquizlab\\task\\orchestrate_run');
        foreach ($runs as $runid) {
            $this->assertSame(registry::STATUS_READY, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]));
            $evidence = setup_evidence::of_run($runid);
            $this->assertSame([], $evidence['missing']);
            $this->assertSame([self::PERSONS, self::PERSONS], [$evidence['sittings'], $evidence['persons']]);
            $this->assertSame(self::ITEMS, $DB->count_records('local_catquizlab_item', ['runid' => $runid]));
            $this->assertSame(self::ITEMS, $this->questions_of($runid), 'run ' . $runid . ': no question twice');
        }
        $this->assertSame($before, $this->fingerprint($finished), 'the finished run is untouched');

        // Played: six of six, 18 of 18, complete.
        foreach ($runs as $runid) {
            $this->play($runid);
        }
        experiment_status::reset();
        $status = experiment_status::snapshot($experimentid, true);
        $this->assertSame(
            ['complete', 6 * self::PERSONS, 6 * self::PERSONS],
            [$status['phase'], $status['done'], $status['total']]
        );
        $this->assertSame($before, $this->fingerprint($finished));
    }

    /**
     * The state 0.7.93 left on CLARA, as it is in the database (#186 AK06, order §B "existing false READY records"): one
     * run finished, five whose setup failed and which the old circuit breaker then set to "ready" with nothing built,
     * the experiment's place in the line closed as through. Recognised from what exists — blocked at 3 of 18, the five
     * named, not complete —, and the product's own path goes on from it: one Continue, the five set up again, the
     * finished run untouched.
     *
     * @return void
     */
    public function test_the_state_0_7_93_left_goes_on_with_one_continue(): void {
        global $DB;

        $runs = $this->experiment();
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runs[0]]);
        $finished = array_pop($runs);
        $this->assertTrue($this->set_up_run($finished)['ok']);
        $this->play($finished);
        $before = $this->fingerprint($finished);
        $this->unstable_pools();
        foreach ($runs as $runid) {
            $this->assertFalse($this->set_up_run($runid)['ok']);
        }
        \local_catquiz\catscale::$beforeload = null;
        // What 0.7.93's breaker wrote (CLARA lifecycle lines 771–775): FAILED → READY, "circuit_breaker_reset".
        foreach ($runs as $runid) {
            run_lifecycle::update_run((object) ['id' => $runid, 'status' => registry::STATUS_READY, 'lasterror' => null,
                'timemodified' => time()], 'circuit_breaker_reset');
        }
        $DB->insert_record('local_catquizlab_execqueue', (object) ['experimentid' => $experimentid,
            'state' => execution_queue::FINISHED, 'position' => 1, 'reason' => execution_queue::SITTINGS_DONE, 'userid' => 0,
            'timecreated' => time(), 'timestarted' => time(), 'timefinished' => time()]);

        $runner = experiment_runner::state($experimentid);
        $this->assertSame([experiment_runner::STATE_BLOCKED, 5], [$runner['state'], $runner['runs']['setupmissing']]);
        experiment_status::reset();
        $status = experiment_status::snapshot($experimentid, true);
        $this->assertSame(
            ['blocked', 'continue', self::PERSONS, 6 * self::PERSONS],
            [$status['phase'], $status['next']['kind'], $status['done'], $status['total']]
        );
        $this->assertSame('1 of 6 runs finished', $status['runstext']);
        foreach (experiment_continue::preview($experimentid)['runs'] as $run) {
            $this->assertSame(
                $run['runid'] === $finished ? experiment_continue::DONE : experiment_continue::SETUP,
                $run['action'],
                'run ' . $run['runid']
            );
            if ($run['runid'] !== $finished) {
                $this->assertSame(setup_evidence::MISSING, $run['setup']);
            }
        }

        $this->assertSame(5, experiment_continue::continue($experimentid)['setup']);
        $this->assertNotNull(execution_queue::state_of($experimentid), 'back in the line');
        $this->expectOutputRegex('/setup ok/');
        $this->runAdhocTasks('\\local_catquizlab\\task\\orchestrate_run');
        foreach ($runs as $runid) {
            $this->assertSame([], setup_evidence::of_run($runid)['missing']);
            $this->assertSame(self::ITEMS, $this->questions_of($runid), 'run ' . $runid . ': no question twice');
            $this->play($runid);
        }
        $this->assertSame($before, $this->fingerprint($finished));
        experiment_status::reset();
        $status = experiment_status::snapshot($experimentid, true);
        $this->assertSame(['complete', '6 of 6 runs finished'], [$status['phase'], $status['runstext']]);
    }

    /**
     * What CLARA's operator saw after 0.7.93's breaker, asserted directly (#186 DoD01, re-audit 03.12.2026 §3.5): the
     * experiment in the line, one run finished, five whose setup failed; the breaker's "reset and continue" on each;
     * the line's next tick. Then the experiment must not be complete and its place in the line must not be closed as
     * through ("sittings-done"): it is blocked, the line released it as blocked, and one Continue brings it back. With
     * the finished run's fingerprint unchanged through all of it.
     *
     * RED with circuit_breaker.php, experiment_runner.php, experiment_status.php, live_progress.php and
     * execution_queue.php of 0.7.93: complete at 3 of 3, the line's entry closed as done. Only API that 0.7.93 has.
     *
     * @return void
     */
    public function test_the_false_complete_and_the_lost_line_of_0_7_93_are_gone(): void {
        global $DB;

        $runs = $this->experiment();
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runs[0]]);
        $finished = array_pop($runs);
        // The experiment holds the line, as it did on CLARA.
        $DB->insert_record('local_catquizlab_execqueue', (object) ['experimentid' => $experimentid,
            'state' => execution_queue::RUNNING, 'position' => 1, 'reason' => '', 'userid' => 0,
            'timecreated' => time(), 'timestarted' => time(), 'timefinished' => 0]);
        $this->assertTrue($this->set_up_run($finished)['ok']);
        $this->play($finished);
        $before = $this->fingerprint($finished);
        $this->unstable_pools();
        foreach ($runs as $runid) {
            $this->assertFalse($this->set_up_run($runid)['ok']);
        }
        \local_catquiz\catscale::$beforeload = null;

        // The operator's reset on each, whatever it answers; then the line's tick.
        foreach ($runs as $runid) {
            circuit_breaker::reset_and_continue($runid);
        }
        execution_queue::advance();

        // What the operator sees, all of it in one assertion so a red run shows every part: the experiment's phase,
        // done and total; the line's entry, state and reason; the runs it calls ready.
        experiment_status::reset();
        $status = experiment_status::snapshot($experimentid, true);
        $entry = $DB->get_record('local_catquizlab_execqueue', ['experimentid' => $experimentid]);
        [$inlist, $params] = $DB->get_in_or_equal($runs);
        $observed = [
            'phase' => [$status['phase'], $status['done'], $status['total']],
            'line' => [(string) $entry->state, (string) $entry->reason],
            'ready' => $DB->count_records_select(
                'local_catquizlab_run',
                "id {$inlist} AND status = ?",
                array_merge($params, [registry::STATUS_READY])
            ),
        ];
        // Not complete; the line released it as blocked (the line behind it goes on), not closed it as through
        // ("sittings-done"); none of the five ready without its setup.
        $this->assertSame([
            'phase' => ['blocked', self::PERSONS, 6 * self::PERSONS],
            'line' => [execution_queue::FINISHED, 'blocked'],
            'ready' => 0,
        ], $observed, 'false Complete, lost line or false READY');
        $this->assertSame($before, $this->fingerprint($finished));

        // One Continue: back in the line, the five set up for real, the finished run untouched.
        $this->assertSame(5, experiment_continue::continue($experimentid)['setup']);
        $this->assertNotNull(execution_queue::state_of($experimentid), 'back in the line');
        $this->expectOutputRegex('/setup ok/');
        $this->runAdhocTasks('\\local_catquizlab\\task\\orchestrate_run');
        foreach ($runs as $runid) {
            $this->assertSame(registry::STATUS_READY, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]));
            $this->assertSame([], setup_evidence::of_run($runid)['missing']);
            $this->assertSame(self::ITEMS, $this->questions_of($runid), 'run ' . $runid . ': no question twice');
        }
        $this->assertSame($before, $this->fingerprint($finished), 'the finished run is untouched');
    }

    /**
     * An answer the engine could not give is said as such, with its exception, after a bounded number of tries; the
     * setup retries a bounded number of times, the run staying scheduled; then it fails (AK03, AK04).
     *
     * @return void
     */
    public function test_an_engine_that_cannot_answer_is_not_an_item_it_cannot_see(): void {
        global $DB;

        $runs = $this->experiment();
        $runid = $runs[0];
        run_lifecycle::start($runid);
        $this->drop_setup_tasks();
        $this->unstable_pools();

        $result = run_orchestrator::setup($runid);
        $materialise = $result['stages'][run_orchestrator::STAGE_MATERIALISE];
        $this->assertSame(cat_item_provisioner::REASON_VISIBILITY_UNAVAILABLE, $materialise['reason']);
        $this->assertNotEmpty($materialise['diagnostics']);
        $first = $materialise['diagnostics'][0];
        $this->assertSame('poolunstable', $first['errorcode']);
        $this->assertTrue($first['transient']);
        $this->assertSame(cat_item_provisioner::VISIBILITY_TRIES, $first['tries']);
        $this->assertGreaterThan(0, $first['root']);
        $this->assertNotSame('', $first['revision']);
        $this->assertTrue($result['transient']);
        $this->assertSame(registry::STATUS_SCHEDULED, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]));
        // The step says failed, with the diagnosis, in the run's log.
        $step = $DB->get_records('local_catquizlab_runlog', ['runid' => $runid, 'event' => 'stage_failed',
            'stage' => run_orchestrator::STAGE_MATERIALISE], 'id ASC');
        $this->assertNotEmpty($step);
        $this->assertStringContainsString('poolunstable', (string) reset($step)->detail);

        // Retried, the pool is checked again and not built again: still one question per item.
        for ($try = 2; $try <= run_orchestrator::TRANSIENT_SETUP_RETRIES; $try++) {
            $this->assertTrue(run_orchestrator::setup($runid)['transient']);
            $this->assertSame(self::ITEMS, $this->questions_of($runid));
        }
        $last = run_orchestrator::setup($runid);
        $this->assertTrue(empty($last['transient']), 'bounded');
        $this->assertSame(registry::STATUS_FAILED, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]));

        // The cause gone, the same pool passes as it is.
        \local_catquiz\catscale::$beforeload = null;
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_SCHEDULED, ['id' => $runid]);
        $this->assertTrue(run_orchestrator::setup($runid)['ok']);
        $this->assertSame(self::ITEMS, $this->questions_of($runid));
    }

    /**
     * Materialising one run leaves the pools of another alone: the revision of its pool is what it was (AK04).
     *
     * @return void
     */
    public function test_materialising_one_run_leaves_the_pools_of_another_alone(): void {
        global $DB;

        $runs = $this->experiment();
        $this->assertTrue($this->set_up_run($runs[0])['ok']);
        $map = $DB->get_records(
            'local_catquizlab_scalemap',
            ['runid' => $runs[0]],
            'level DESC, id ASC',
            'id, catscaleid, contextid'
        );
        $leaf = reset($map);
        $key = static fn(): string => \local_catquiz\catscale::pool_key((int) $leaf->contextid, false, (int) $leaf->catscaleid, []);
        $before = $key();

        $this->assertTrue($this->set_up_run($runs[1])['ok']);
        $this->assertSame($before, $key(), 'the other run\'s setup changed this run\'s pool revision');
    }

    /**
     * A pool that only half exists is not built a second time on top of itself (AK02: no duplicate objects).
     *
     * @return void
     */
    public function test_a_half_pool_is_not_built_twice(): void {
        global $DB;

        $runs = $this->experiment();
        $runid = $runs[0];
        run_lifecycle::start($runid);
        $this->drop_setup_tasks();
        $this->assertTrue(run_orchestrator::setup($runid)['ok']);
        $items = $DB->get_records('local_catquizlab_item', ['runid' => $runid], 'id ASC', 'id', 0, 1);
        $DB->delete_records('local_catquizlab_item', ['id' => (int) array_key_first($items)]);

        $again = run_orchestrator::setup($runid);
        $this->assertFalse($again['ok']);
        $this->assertSame(run_orchestrator::STAGE_MATERIALISE, $again['failedstage']);
        $this->assertSame(self::ITEMS, $this->questions_of($runid), 'not built a second time');
    }

    /**
     * A run whose setup failed is made "ready" by none of the ways round its setup (AK02): the circuit breaker's reset,
     * the re-check and the reopening after sittings were put back each refuse it, and it stays failed.
     *
     * @return void
     */
    public function test_no_way_round_the_setup_makes_a_run_ready(): void {
        global $DB;

        $runs = $this->experiment();
        $runid = $runs[0];
        run_lifecycle::start($runid);
        $this->drop_setup_tasks();
        run_lifecycle::provisioned($runid, false, 'stage:materialise (engine-item-not-visible)');
        $status = fn(): int => (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
        $this->assertSame(registry::STATUS_FAILED, $status());

        $reset = circuit_breaker::reset_and_continue($runid);
        $this->assertSame([false, setup_evidence::REASON_INCOMPLETE], [$reset['ok'], $reset['reason']]);
        // What the failed materialisation left: no sittings, no persons, no activity, no pool (#186 AK02).
        $this->assertSame(['sittings', 'persons', 'activity', 'pool'], $reset['missing']);
        $this->assertSame(registry::STATUS_FAILED, $status());
        $recheck = run_lifecycle::recheck($runid);
        $this->assertFalse($recheck['ok']);
        $this->assertStringContainsString(setup_evidence::REASON_INCOMPLETE, $recheck['reason']);
        $this->assertSame(registry::STATUS_FAILED, $status());
        run_lifecycle::reopen_for_work($runid);
        $this->assertSame(registry::STATUS_FAILED, $status());
        $this->assertSame(setup_evidence::FAILED, setup_evidence::of_run($runid)['state']);
    }

    /**
     * A run left a draft by a Continue that did not get to start it holds the line, and the line prepares it; a setup
     * task that was lost is queued again (AK03).
     *
     * @return void
     */
    public function test_the_line_keeps_a_setup_that_is_to_come(): void {
        global $DB;

        $runs = $this->experiment();
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runs[0]]);
        foreach ($runs as $runid) {
            run_lifecycle::start($runid);
        }
        $this->drop_setup_tasks();
        $this->assertTrue(experiment_continue::ensure_setup_task($runs[0]), 'a lost setup task is queued again');
        $this->assertFalse(experiment_continue::ensure_setup_task($runs[0]), 'once');
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run']));

        // A crash between the reset and the start: a marked draft.
        $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runs[1]]), true);
        $manifest['lifecycle'][experiment_continue::MARK] = time();
        $DB->update_record('local_catquizlab_run', (object) ['id' => $runs[1], 'status' => registry::STATUS_DRAFT,
            'manifestjson' => json_encode($manifest)]);
        foreach (array_slice($runs, 2) as $runid) {
            $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_FINISHED, ['id' => $runid]);
        }
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_FINISHED, ['id' => $runs[0]]);
        $this->assertSame(1, experiment_continue::marked_drafts($experimentid));
        $this->assertFalse(execution_queue::sittings_done($experimentid), 'its setup is still to come');
    }

    /**
     * A planned run whose row is missing (#186 AK01/AK05, re-audit 03.12.2026 §3.5): the plan, not the rows, decides.
     * Five of six rows, one of them finished: the state counts six runs and the missing run's sittings in the planned
     * denominator, nothing reads finished; the preview names the missing cell; one Continue creates it once (a second
     * creates nothing), with the cell's seed, as a draft that is then started; the finished run is unchanged. RED with
     * experiment_continue.php, experiment_runner.php and experiment_service.php of 0.7.95: five runs, nothing created.
     *
     * @return void
     */
    public function test_a_planned_run_whose_row_is_missing_is_created_once(): void {
        global $DB;
        $runs = $this->experiment();
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runs[0]]);
        $this->set_up_run($runs[0]);
        $this->play($runs[0]);
        $finished = $this->fingerprint($runs[0]);
        $lost = $DB->get_record('local_catquizlab_run', ['id' => $runs[5]], 'id, cellkey, replication, seed');
        $DB->delete_records('local_catquizlab_run', ['id' => $runs[5]]);

        $state = experiment_runner::state($experimentid);
        $this->assertSame(6, $state['runs']['total'], 'the plan has six runs');
        $this->assertSame(1, $state['runs']['missing']);
        $this->assertSame(6 * self::PERSONS, $state['attempts']['planned'], 'the planned sittings of all six');
        $this->assertNotSame(experiment_runner::STATE_FINISHED, $state['state']);
        // The status and the progress page say the same denominator (found by the setup-recovery E2E on 04.12.2026:
        // "2 of 10" for a plan of 12): the missing run's sittings are planned and missing in the setup.
        experiment_status::reset();
        $status = experiment_status::snapshot($experimentid, true);
        $progress = live_progress::snapshot($experimentid);
        $this->assertSame(
            [6 * self::PERSONS, 6 * self::PERSONS, self::PERSONS],
            [$status['total'], $progress['total'], $progress['now']['setupfailed']],
            'status total, progress total, sittings whose setup is missing'
        );

        $preview = experiment_continue::preview($experimentid);
        $missing = array_values(array_filter($preview['runs'], static fn(array $r): bool => $r['runid'] === 0));
        $this->assertCount(1, $missing);
        $this->assertSame([$lost->cellkey, experiment_continue::CREATE, self::PERSONS], [$missing[0]['cellkey'],
            $missing[0]['action'], $missing[0]['planned']]);

        $done = experiment_continue::continue($experimentid);
        $this->assertTrue($done['ok']);
        $this->assertSame(1, $done['created']);
        $again = $DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid, 'cellkey' => $lost->cellkey]);
        $this->assertCount(1, $again);
        $new = reset($again);
        $this->assertSame([(int) $lost->replication, (int) $lost->seed], [(int) $new->replication, (int) $new->seed]);
        $this->assertNotSame(registry::STATUS_DRAFT, (int) $new->status, 'started by the same Continue');
        $this->assertSame(0, experiment_service::create_missing_runs($experimentid)['created'] === [] ? 0 : 1, 'once');
        $this->assertSame(6, $DB->count_records('local_catquizlab_run', ['experimentid' => $experimentid]));
        $this->assertSame($finished, $this->fingerprint($runs[0]), 'the finished run unchanged');
        $this->assertSame(0, experiment_runner::state($experimentid)['runs']['missing']);
    }

    /**
     * A Continue's process dies between the reset of a failed setup and its start, and before it put the experiment
     * in the line (#186 AK03, re-audit 03.12.2026 §3.5): the intent was written first and survives the reset — the run
     * is a marked draft — and the experiment is in the line, which starts the setup again. RED with
     * experiment_continue.php and run_lifecycle.php of 0.7.95: an unmarked draft, the experiment out of the line,
     * nobody to start it.
     *
     * @return void
     */
    public function test_a_continue_that_dies_after_the_reset_leaves_a_draft_the_line_starts(): void {
        global $DB;
        $runs = $this->experiment();
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runs[0]]);
        // One run whose setup failed: the Continue resets it and sets it up again.
        run_lifecycle::start($runs[0]);
        $this->drop_setup_tasks();
        run_lifecycle::set_status($runs[0], registry::STATUS_FAILED, 'setup_failed');
        execution_queue::cancel($experimentid);
        experiment_continue::simulate('afterreset', static function (): void {
            throw new \moodle_exception('process died');
        });
        try {
            experiment_continue::continue($experimentid);
            $this->fail('the fault did not fire');
        } catch (\moodle_exception $e) {
            $this->assertSame('process died', $e->errorcode);
        } finally {
            experiment_continue::simulate('afterreset', null);
        }

        $this->assertSame(registry::STATUS_DRAFT, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runs[0]]));
        $this->assertSame(1, experiment_continue::marked_drafts($experimentid), 'the intent survived the reset');
        $this->assertNotNull(execution_queue::state_of($experimentid), 'in the line');
        $this->assertFalse(execution_queue::sittings_done($experimentid), 'not done while its setup is to come');
    }

    /**
     * A setup that failed because the engine refused a scale for good is not retried (#186 AK03): only an answer the
     * engine marks transient is. RED with run_orchestrator.php of 0.7.95: any "visibility unavailable" was retried.
     *
     * @return void
     */
    public function test_only_a_transient_engine_answer_is_retried(): void {
        $this->resetAfterTest();
        $this->assertTrue(run_orchestrator::only_transient([['ok' => false, 'transient' => true],
            ['ok' => true, 'transient' => false]]));
        $this->assertFalse(run_orchestrator::only_transient([['ok' => false, 'transient' => true],
            ['ok' => false, 'transient' => false]]), 'one refusal for good: no retry');
        $this->assertFalse(run_orchestrator::only_transient([]), 'nothing says why: no retry');
    }

    /**
     * A materialisation died after its questions and before their item records (re-audit 03.12.2026 §3.5): the next
     * setup does not build the pool a second time on top of them — it fails the stage, the questions not doubled — and
     * the Continue's reset removes exactly those questions, after which the setup builds the pool once. RED with
     * materialiser.php of 0.7.95: no item recorded counted as no pool, and the second setup created every question again.
     *
     * @return void
     */
    public function test_questions_without_their_items_are_not_built_twice(): void {
        global $DB;
        $runs = $this->experiment();
        $runid = $runs[0];
        $this->assertTrue($this->set_up_run($runid)['ok']);
        $questions = $this->questions_of($runid);
        $this->assertGreaterThan(0, $questions);
        // The crash: the pool row and the questions are there (the pool is recorded first, with its category), their
        // items are not; the run back to its setup.
        $DB->delete_records('local_catquizlab_item', ['runid' => $runid]);
        $DB->delete_records('local_catquizlab_attempt', ['runid' => $runid]);
        $DB->delete_records('local_catquizlab_person', ['runid' => $runid]);
        run_lifecycle::set_status($runid, registry::STATUS_SCHEDULED, 'test');

        $result = run_orchestrator::setup($runid);
        $this->assertFalse($result['ok']);
        $this->assertSame('materialise', $result['failedstage']);
        $this->assertSame($questions, $this->questions_of($runid), 'not built a second time');

        run_lifecycle::provisioned($runid, false, (string) $result['reason']);
        $done = experiment_continue::continue((int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]));
        $this->assertSame(1, $done['setup'], json_encode($done));
        $this->drop_setup_tasks();
        $this->assertSame(0, $this->questions_of($runid), 'the reset removed exactly them');
        $this->assertTrue($this->set_up_run($runid)['ok']);
        $this->assertSame($questions, $this->questions_of($runid), 'built once');
    }
}
