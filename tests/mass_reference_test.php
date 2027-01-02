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

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\experiment_container;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\incomplete_recovery;
use local_catquizlab\local\mass_chain;
use local_catquizlab\local\registry;
use local_catquizlab\local\repair_plan;
use local_catquizlab\local\result_snapshots;
use local_catquizlab\local\results_export;
use local_catquizlab\local\results_query;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_orchestrator;
use local_catquizlab\local\run_packets;
use local_catquizlab\local\twin_response;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/cross_process.php');
require_once(__DIR__ . '/fixtures/mass_packets.php');
require_once(__DIR__ . '/fixtures/other_processes.php');
require_once(__DIR__ . '/fixtures/remeasure_world.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\mass_chain::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\run_packets::class)]
/**
 * A run whose mass work was killed again and again ends as one that was left alone (#219 DoD02): the same people with the same
 * answers, the same figures, the same export.
 *
 * Two experiments of one definition go the whole way: set up in packets, its failed sittings put back, its sittings played, their
 * traces collected, its results computed. Of the second one the process of each of the three mass works is killed on the way.
 * The number of people is CQL_PEOPLE, for the comparison with a thousand. What each work took at its most is in the log.
 *
 * @package    local_catquizlab
 * @copyright  2027 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\mass_chain
 * @covers     \local_catquizlab\local\run_packets
 * @covers     \local_catquizlab\local\run_orchestrator
 */
final class mass_reference_test extends \advanced_testcase {
    use mass_packets;
    use other_processes;
    use remeasure_world;

    /** @var string[] Columns of the export that name a record of one run, a time, or a duration: nothing of them can be equal. */
    protected const OWN = ['attemptid', 'runid', 'experimentid', 'personid', 'userid', 'engineattemptid', 'experimentname',
        'runlabel', 'manifesthash', 'runtimems', 'timecreated', 'timemodified', 'steptime', 'generation', 'contextid',
        'rootscaleid', 'correlationid', 'lifecyclerevision'];

    /** @var int How many people. */
    protected int $people = 0;

    /** @var int How many of them in a packet. */
    protected int $packet = 0;

    /** @var array<string, int[]> What each work took at its most: milliseconds, queries, kilobytes above where it began. */
    protected array $took = [];

    /**
     * Committed, outside the suite's test transaction.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->leave_transaction();
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
        $this->setAdminUser();
        $this->people = (int) (getenv('CQL_PEOPLE') ?: 24);
        $this->packet = max(5, intdiv($this->people, 5));
    }

    /**
     * What the other processes wrote is restored too.
     *
     * @return void
     */
    protected function tearDown(): void {
        run_orchestrator::$people = null;
        mass_chain::$limit = null;
        array_map('putenv', ['CQL_DIE', 'CQL_PACKET', 'CQL_LIMIT']);
        $this->end_processes();
        // The next test has other runs under the same numbers.
        result_snapshots::afresh();
        parent::tearDown();
    }

    /**
     * Have a run set up, its failed sittings put back, its sittings played and collected, and its results computed.
     *
     * @param bool $killed Whether the process of each mass work is killed on the way.
     * @return mixed[] What the run comes to.
     */
    protected function whole_way(bool $killed): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_catquiz_attempts')) {
            $this->markTestSkipped('Needs local_catquiz and mod_adaptivequiz: the runs are set up as on a real site.');
        }
        set_config(experiment_container::SETTING_COURSE, $this->getDataGenerator()->create_course()->id, 'local_catquizlab');
        $definition = experiment_definition::example_baseline();
        $definition['name'] = 'Reference';
        $definition['persons']['count'] = $this->people;
        $definition['pool']['scales'] = ['categories' => 2, 'subcategories' => 2, 'itemspersubscale' => 4];
        $definition['budgets'] = ['global' => ['minitems' => 4, 'maxitems' => 20],
            'subscale' => ['minitems' => 1, 'maxitems' => 5], 'se' => ['min' => 0.35, 'max' => 1.0]];
        $experimentid = (int) experiment_service::save($definition)['id'];
        $runid = (int) $this->measured('sweep', static fn(): array => experiment_service::create_sweep($experimentid))['runs'][0];

        run_orchestrator::$people = $this->packet;
        $this->assertTrue(run_lifecycle::start($runid)['started']);
        if ($killed) {
            $this->killed_in_setup($runid);
        }
        $this->tasks('orchestrate_run');
        $this->assertSame(registry::STATUS_READY, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]));

        mass_chain::$limit = $this->packet;
        $ids = array_map('intval', $DB->get_fieldset_select('local_catquizlab_attempt', 'id', 'runid = ? ORDER BY id', [$runid]));
        [$insql, $params] = $DB->get_in_or_equal(array_slice($ids, 0, $this->packet * 3));
        $DB->execute("UPDATE {local_catquizlab_attempt} SET status = 40, tries = 3, lasterror = 'net::ERR_TIMED_OUT'
            WHERE id {$insql}", $params);
        $plan = $this->measured('recovery preview', static fn(): array => repair_plan::finding('requeueincomplete', $runid));
        $this->assertTrue(repair_plan::confirm_incomplete($runid, $plan['shown'], $plan['params']['batch'])['ok']);
        if ($killed) {
            $this->killed_in_packet($runid, incomplete_recovery::PHASE, 1);
        }
        $this->do_packets();
        $this->assertSame($this->packet * 3, $DB->count_records('local_catquizlab_attemptlog', ['runid' => $runid,
            'outcome' => attempt_history::REQUEUED]), 'put back once each');

        $this->play($runid);
        mass_chain::begin(run_packets::COLLECT, 'run:' . $runid, '', [], $runid, $this->people, 'sittings', false);
        if ($killed) {
            $this->killed_in_packet($runid, run_packets::COLLECT, 0);
        }
        $this->do_packets();
        if (!$DB->record_exists('local_catquizlab_result', ['runid' => $runid])) {
            run_lifecycle::attempt_finished($runid);
            $this->tasks('aggregate_results');
        }
        $this->assertSame(registry::STATUS_FINISHED, (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]));
        $this->assertSame([$this->people, $this->people], [(int) $DB->count_records('local_catquizlab_attempt', [
            'runid' => $runid, 'status' => attempt_scheduler::STATUS_COLLECTED]), $DB->count_records(
                'local_catquizlab_attemptlog',
                ['runid' => $runid, 'outcome' => attempt_history::COLLECTED]
            )], 'collected once each');

        $this->assertSame($this->people, $DB->count_records_select('user', $DB->sql_like('username', '?'), [
            $DB->sql_like_escape('catlab_r' . $runid . '_') . '%']), 'no account that nobody has');

        // Of every work in packets: it is over, every record was counted once, and what its largest packet took.
        foreach ($DB->get_records('local_catquizlab_chain', ['runid' => $runid], 'id') as $chain) {
            $this->assertSame([mass_chain::DONE, (int) $chain->total], [$chain->state, (int) $chain->done], $chain->phase);
            $this->noted($chain->phase . ', packet', [(int) $chain->maxms, (int) $chain->maxqueries,
                intdiv((int) $chain->maxmemory, 1024)]);
        }

        return $this->measured('figures and export', fn(): array => $this->comes_to($runid));
    }

    /**
     * Do something, and note what it took.
     *
     * @param string $what What.
     * @param callable $work The work.
     * @return mixed What it returned.
     */
    protected function measured(string $what, callable $work): mixed {
        global $DB;

        memory_reset_peak_usage();
        [$memory, $queries, $since] = [memory_get_usage(), $DB->perf_get_queries(), microtime(true)];
        $result = $work();
        $this->noted($what, [(int) round(1000 * (microtime(true) - $since)), $DB->perf_get_queries() - $queries,
            intdiv(memory_get_peak_usage() - $memory, 1024)]);

        return $result;
    }

    /**
     * Note the most of what a work took.
     *
     * @param string $what What.
     * @param int[] $took Milliseconds, queries, kilobytes.
     * @return void
     */
    protected function noted(string $what, array $took): void {
        $this->took[$what] = array_map('max', $took, $this->took[$what] ?? [0, 0, 0]);
    }

    /**
     * Run the tasks of a kind until none is left.
     *
     * @param string $name The task's class.
     * @return void
     */
    protected function tasks(string $name): void {
        global $DB;

        for ($i = 0; $i < 50 && $DB->record_exists('task_adhoc', ['classname' => '\\local_catquizlab\\task\\' . $name]); $i++) {
            $this->measured($name, function () use ($name): void {
                ob_start();
                $this->runAdhocTasks('\\local_catquizlab\\task\\' . $name);
                ob_end_clean();
            });
        }
    }

    /**
     * The process that sets the run up is killed while it makes accounts, in the middle of a packet.
     *
     * @param int $runid The run.
     * @return void
     */
    protected function killed_in_setup(int $runid): void {
        global $DB;

        putenv('CQL_LIMIT=' . $this->packet);
        $which = $this->begin('setup', $runid);
        touch($this->go);
        $has = static fn(): int => $DB->count_records_select('local_catquizlab_person', 'runid = ? AND moodleuserid > 0', [$runid]);
        $this->until(fn(): bool => $has() > intdiv($this->packet, 2), 'some have an account');
        $this->assertTrue(proc_get_status($this->processes[$which][0])['running'], 'it was still at it');
        $this->kill($which);
        $this->assertLessThan($this->people, $has());
        // The lock of a killed process goes with its connection; the database notices when it next writes to it.
        $this->until(static function () use ($runid): bool {
            $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_setup')->get_lock('run' . $runid, 0);
            $lock ? $lock->release() : null;

            return (bool) $lock;
        }, 'its lock is free');
        array_map('unlink', glob($this->go . '*'));
    }

    /**
     * The process of a packet is killed when its work is done and its cursor is not.
     *
     * @param int $runid The run.
     * @param string $phase What is done.
     * @param int $packet Which packet.
     * @return void
     */
    protected function killed_in_packet(int $runid, string $phase, int $packet): void {
        global $DB;

        $chain = $DB->get_record('local_catquizlab_chain', ['runid' => $runid, 'phase' => $phase], '*', MUST_EXIST);
        putenv('CQL_DIE=worked');
        putenv('CQL_PACKET=' . $packet);
        putenv('CQL_LIMIT=' . $this->packet);
        $which = $this->begin('packet', (int) $chain->id);
        touch($this->go);
        $this->until(fn(): bool => file_exists($this->go . '.dead'), 'killed');
        $this->until(fn(): bool => !proc_get_status($this->processes[$which][0])['running'], 'gone');
        $this->kill($which);
        $this->assertSame($packet, (int) $DB->get_field('local_catquizlab_chain', 'packet', ['id' => $chain->id]));
        array_map('unlink', glob($this->go . '*'));
    }

    /**
     * Play every sitting: what the host and the engine keep of it, and the worker's report that waits for its trace.
     *
     * @param int $runid The run.
     * @return void
     */
    protected function play(int $runid): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        $instance = (int) $DB->get_field('course_modules', 'instance', ['id' => $run->testcmid]);
        $context = \context_module::instance($run->testcmid)->id;
        $items = array_values($DB->get_records('local_catquizlab_item', ['runid' => $runid], 'id'));
        $people = $DB->get_records_sql('SELECT a.id AS sittingid, p.* FROM {local_catquizlab_attempt} a
            JOIN {local_catquizlab_person} p ON p.id = a.personid WHERE a.runid = ? ORDER BY a.id', [$runid]);
        foreach ($people as $sittingid => $person) {
            $usage = $DB->insert_record('question_usages', ['contextid' => $context, 'component' => 'mod_adaptivequiz',
                'preferredbehaviour' => 'deferredfeedback']);
            // Of each twin the questions it begins with are its own, and so is their number.
            $from = crc32($person->twinid) % 7;
            $met = array_slice($items, $from, 5 + $from);
            $engine = $DB->insert_record('adaptivequiz_attempt', ['instance' => $instance, 'userid' => $person->moodleuserid,
                'uniqueid' => $usage, 'attemptstate' => 'complete', 'questionsattempted' => count($met),
                'attemptstopcriteria' => 'Maximum number of questions reached', 'timecreated' => time(), 'timemodified' => time()]);
            $right = 0;
            foreach ($met as $i => $item) {
                $fraction = (float) twin_response::answer($run, $person, $item, [], (int) $item->questionid)['fraction'];
                $right += $fraction;
                $qa = $DB->insert_record('question_attempts', ['questionusageid' => $usage, 'slot' => $i + 1,
                    'behaviour' => 'deferredfeedback', 'questionid' => $item->questionid, 'variant' => 1, 'maxmark' => 1,
                    'minfraction' => 0, 'maxfraction' => 1, 'flagged' => 0, 'timemodified' => time()]);
                $DB->insert_records('question_attempt_steps', [
                    ['questionattemptid' => $qa, 'sequencenumber' => 0, 'state' => 'todo', 'fraction' => null,
                        'timecreated' => time(), 'userid' => $person->moodleuserid],
                    ['questionattemptid' => $qa, 'sequencenumber' => 1, 'state' => $fraction > 0 ? 'gradedright' : 'gradedwrong',
                        'fraction' => $fraction, 'timecreated' => time(), 'userid' => $person->moodleuserid],
                ]);
            }
            $DB->insert_record('local_catquiz_attempts', ['userid' => $person->moodleuserid, 'attemptid' => $engine,
                'component' => 'mod_adaptivequiz', 'instanceid' => $instance, 'contextid' => 0, 'status' => 1,
                'personability_after_attempt' => round(log(($right + 0.5) / (count($met) - $right + 0.5)), 4),
                'timecreated' => time(), 'timemodified' => time()]);
            $execution = $DB->insert_record('local_catquizlab_attemptlog', ['attemptid' => $sittingid, 'runid' => $runid,
                'tryno' => 1, 'outcome' => attempt_history::STARTED, 'workerid' => 'w', 'timecreated' => time()]);
            $DB->update_record('local_catquizlab_attempt', (object) ['id' => $sittingid, 'tries' => 1, 'executionid' => $execution,
                'status' => attempt_scheduler::STATUS_TRACEPENDING, 'engineattemptid' => $engine, 'runtimems' => 1000,
                'nextruntime' => time() + 3600, 'timemodified' => time()]);
        }
        $transaction->allow_commit();
    }

    /**
     * What a run comes to, with the names of its questions and scales in place of their numbers.
     *
     * @param int $runid The run.
     * @return array<string, mixed>
     */
    protected function comes_to(int $runid): array {
        global $DB;

        $items = $DB->get_records_menu('local_catquizlab_item', ['runid' => $runid], '', 'questionid, itemname');
        $scales = $DB->get_records_menu('local_catquizlab_scalemap', ['runid' => $runid], '', 'catscaleid, name');
        $named = static function (array $row) use ($items, $scales): array {
            $row = array_diff_key($row, array_flip(self::OWN));
            foreach ($row as $column => $value) {
                if ($column === 'questionid') {
                    $row[$column] = $items[(int) $value];
                } else if (str_ends_with($column, 'scaleid') || $column === 'scale') {
                    $row[$column] = $scales[(int) $value] ?? $value;
                }
            }

            return $row;
        };
        $people = [];
        $answers = [];
        foreach (
            $DB->get_records_sql('SELECT p.id, p.twinid, p.abilityglobal, p.profilejson, p.stratum, p.severity, p.moodleuserid,
                    a.tracejson FROM {local_catquizlab_person} p JOIN {local_catquizlab_attempt} a ON a.personid = p.id
                WHERE p.runid = ? ORDER BY p.id', [$runid]) as $row
        ) {
            $people[] = [$row->twinid, (float) $row->abilityglobal, $row->profilejson, $row->stratum, $row->severity,
                str_replace('_r' . $runid . '_', '_', $DB->get_field('user', 'username', ['id' => $row->moodleuserid]))];
            $trace = json_decode($row->tracejson, true);
            foreach ($trace['responses'] as $questionid => $fraction) {
                $answers[$row->twinid][$items[$questionid]] = $fraction;
            }
            $answers[$row->twinid]['theta'] = $trace['finaltheta'];
        }
        $figures = [];
        foreach ($DB->get_records('local_catquizlab_result', ['runid' => $runid], 'metric, scope, id') as $row) {
            $figures[] = [$row->metric, $row->scope, $row->value, $row->detailjson];
        }
        results_query::reset_caches();
        results_export::reset_caches();
        $export = [];
        foreach ([results_export::LEVEL_ATTEMPT, results_export::LEVEL_STEP, results_export::LEVEL_SUBSCALE] as $level) {
            $rows = results_export::dataset(new results_query(['runid' => $runid, 'validity' => 'all']), $level)['rows'];
            $export[$level] = array_map($named, is_array($rows) ? array_values($rows) : iterator_to_array($rows, false));
        }

        return ['people' => $people, 'answers' => $answers, 'figures' => $figures, 'export' => $export];
    }

    /**
     * The run that was killed three times ends as the other one.
     *
     * @return void
     */
    public function test_killed_or_not_it_is_the_same_run(): void {
        $left = $this->whole_way(false);
        $killed = $this->whole_way(true);
        $this->assertCount($this->people, $left['people']);
        $this->assertCount($this->people, $left['answers']);
        $this->assertNotEmpty($left['figures']);
        $this->assertCount($this->people, $left['export'][results_export::LEVEL_ATTEMPT]);
        foreach (['people', 'answers', 'figures', 'export'] as $what) {
            $this->assertSame($left[$what], $killed[$what], $what);
        }
        // In the log of every run of the suite (#219 DoD02): what was compared, and what the largest packet of each work took.
        $sums = static fn(array $of): array => array_map(static fn(array $a): string => substr(
            hash('sha256', json_encode($a)),
            0,
            16
        ), $of);
        fwrite(STDOUT, "\nMass work (#219): " . json_encode(['people' => $this->people, 'packet' => $this->packet,
            'answers' => array_sum(array_map('count', $left['answers'])) - $this->people, 'figures' => count($left['figures']),
            'export' => array_map('count', $left['export']), 'left alone' => $sums($left), 'killed three times' => $sums($killed),
            'most [ms, queries, kB]' => $this->took], JSON_UNESCAPED_SLASHES) . "\n");
    }
}
