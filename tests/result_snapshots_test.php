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

use local_catquizlab\local\analysis_population;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\live_revision;
use local_catquizlab\local\mode_detection;
use local_catquizlab\local\registry;
use local_catquizlab\local\request_mode;
use local_catquizlab\local\result_snapshots;
use local_catquizlab\local\result_validity;
use local_catquizlab\local\results_query;
use local_catquizlab\local\robustness_analysis;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_revision;
use local_catquizlab\local\scale_provisioner;
use local_catquizlab\local\trace_digest;
use local_catquizlab\local\trace_reader;
use local_catquizlab\output\results_page;
use local_catquizlab\task\backfill_engine_measures;
use local_catquizlab\task\build_snapshots;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\result_snapshots::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\run_revision::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\task\build_snapshots::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\task\backfill_engine_measures::class)]
/**
 * The snapshots of finished results (#199 AK04/AK05/AK07, DoD03): the same figures as computed, from no trace; never of
 * another revision, whatever changed and however close in time; built once, thrown away when the data moved on.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\result_snapshots
 * @covers     \local_catquizlab\local\run_revision
 * @covers     \local_catquizlab\task\build_snapshots
 * @covers     \local_catquizlab\task\backfill_engine_measures
 */
final class result_snapshots_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        result_snapshots::reset();
    }

    /**
     * An experiment of finished runs of two strategies, with scales, people and collected sittings.
     *
     * @param int $runs How many.
     * @return int
     */
    protected function experiment(int $runs = 3): int {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $experimentid = (int) $generator->create_experiment()->id;
        $definition = experiment_definition::from_json((string) $DB->get_field(
            'local_catquizlab_experiment',
            'configjson',
            ['id' => $experimentid]
        ))->get_normalised();
        for ($r = 1; $r <= $runs; $r++) {
            $definition['budgets'] = ['global' => ['minitems' => 2, 'maxitems' => 2],
                'subscale' => ['minitems' => 1, 'maxitems' => 2], 'se' => ['min' => 0.35, 'max' => 1.0]];
            $definition['strategy'] = $r % 2 ? 'lowestsub' : 'allsubs';
            $run = $generator->create_run(['experimentid' => $experimentid, 'status' => registry::STATUS_FINISHED,
                'manifestjson' => json_encode(['config' => ['definition' => $definition], 'rngschema' => 2])]);
            foreach ([1, 2] as $s) {
                $DB->insert_record('local_catquizlab_scalemap', (object) ['runid' => $run->id,
                    'level' => scale_provisioner::LEVEL_SUBSCALE, 'catscaleid' => $run->id * 10 + $s,
                    'parentcatscaleid' => $run->id * 10, 'contextid' => 1, 'nodekey' => 'c1s' . $s, 'generation' => 1,
                    'categoryindex' => 1, 'subscaleindex' => $s, 'timecreated' => time()]);
                $DB->insert_record('local_catquizlab_item', (object) ['runid' => $run->id, 'questionid' => $run->id * 10 + $s,
                    'itemkey' => 'i' . $s, 'model' => '2pl', 'truedifficulty' => 0, 'discrimination' => 1, 'guessing' => 0,
                    'assignedcatscaleid' => $run->id * 10 + $s, 'truecatscaleid' => $run->id * 10 + $s, 'truecategory' => 1,
                    'truesubscale' => $s, 'itemname' => 'i' . $s, 'timecreated' => time()]);
            }
            for ($p = 1; $p <= 4; $p++) {
                $theta = 0.3 * $p - 0.7;
                $person = $generator->create_person(['runid' => $run->id, 'twinid' => 'r001-t0000' . $p,
                    'abilityglobal' => $theta]);
                $DB->set_field('local_catquizlab_person', 'profilejson', json_encode(['global' => $theta, 'categories' => [
                    ['index' => 1, 'theta' => $theta, 'subscales' => [['index' => 1, 'theta' => $theta - 0.6],
                        ['index' => 2, 'theta' => $theta + 0.4]]]]]), ['id' => $person->id]);
                $trace = $this->trace((int) $run->id, $theta + 0.1);
                $DB->insert_record('local_catquizlab_attempt', (object) (['runid' => $run->id, 'personid' => $person->id,
                    'status' => attempt_scheduler::STATUS_COLLECTED, 'tries' => 1, 'nextruntime' => 0,
                    'timecreated' => time(), 'timemodified' => time(), 'tracejson' => $trace,
                    'tracebytes' => strlen($trace)] + trace_digest::fields($trace)));
            }
        }

        return $experimentid;
    }

    /**
     * A trace.
     *
     * @param int $runid The run.
     * @param float $theta The estimate.
     * @return string
     */
    protected function trace(int $runid, float $theta): string {
        [$one, $two] = [$runid * 10 + 1, $runid * 10 + 2];

        return (string) json_encode(['finaltheta' => $theta, 'finalse' => 0.4,
            'finalsesource' => 'engine-root', 'rootscaleid' => $runid * 10, 'enginestatus' => 5, 'items' => [$one, $two],
            'responses' => [$one => 1.0, $two => 0.0], 'nitems' => 2,
            'stopreason' => 'reachedmaximumquestions', 'scalesesource' => [$one => 'engine-scale', $two => 'engine-scale'],
            'scaleabilities' => [$one => $theta - 0.5, $two => $theta + 0.3],
            'scalestandarderrors' => [$one => 0.5, $two => 0.6],
            'progress' => ['playedquestions' => [['id' => $one, 'fraction' => 1.0, 'catscaleid' => $one],
                ['id' => $two, 'fraction' => 0.0, 'catscaleid' => $two]]]]);
    }

    /**
     * Everything the results page reads of a selection.
     *
     * @param mixed[] $filter The selection.
     * @return string Its figures as text: equal text, equal figures.
     */
    protected function figures(array $filter): string {
        $ask = static fn(callable $of): mixed => $of(new results_query($filter));
        $figures = [
            'overview' => $ask(static fn($q) => $q->overview(2000)),
            'counts' => $ask(static fn($q) => $q->validity_counts()),
            'provenance' => array_diff_key($ask(static fn($q) => $q->provenance()), ['computed' => 1]),
            'exposure' => $ask(static fn($q) => $q->exposure()),
            'scales' => $ask(static fn($q) => iterator_to_array($q->subscale_store()->rows())),
            'coverage' => $ask(static fn($q) => $q->scale_coverage()),
            'funnel' => $ask(static fn($q) => analysis_population::funnel($q)),
            'modes' => $ask(static fn($q) => mode_detection::analysis_of($q)),
            'robustness' => $ask(static fn($q) => robustness_analysis::cells_of($q)),
            'rows' => $ask(static fn($q) => iterator_to_array($q->each_observation(), false)),
            'twins' => $ask(static fn($q) => $q->twin_completeness()),
        ];

        return var_export($figures, true);
    }

    /**
     * Computed and from the snapshots: the same figures for every selection, no trace read, nothing written.
     *
     * @return void
     */
    public function test_the_snapshot_says_what_was_computed(): void {
        global $DB;

        $experimentid = $this->experiment();
        $this->assertGreaterThan(0, (new results_query(['experimentid' => $experimentid]))->validity_counts()['valid']);
        $selections = [[], ['validity' => result_validity::ALL], ['strategy' => 'lowestsub'], ['validity' => 'invalid']];
        $cold = [];
        foreach ($selections as $i => $selection) {
            $cold[$i] = $this->figures(['experimentid' => $experimentid] + $selection);
        }
        $this->assertSame(0, $DB->count_records('local_catquizlab_snapshot'), 'a view stores nothing');

        foreach ($selections as $selection) {
            $this->assertGreaterThan(0, build_snapshots::build($experimentid, $selection));
        }
        $this->assertSame(0, build_snapshots::build($experimentid, ['strategy' => 'lowestsub']), 'built already');
        request_mode::view();
        try {
            foreach ($selections as $i => $selection) {
                result_snapshots::reset();
                $read = trace_reader::figures()['read'];
                $writes = $DB->perf_get_writes();
                $this->assertSame($cold[$i], $this->figures(['experimentid' => $experimentid] + $selection));
                $this->assertSame($read, trace_reader::figures()['read'], 'no trace, no digest read');
                $this->assertSame($writes, $DB->perf_get_writes(), 'nothing written');
                $this->assertSame(0, result_snapshots::$figures['miss']);
                $this->assertGreaterThan(9, result_snapshots::$figures['hit']);
            }
            // The runs of a selection of the whole site, too, come from their stored observations.
            result_snapshots::reset();
            $read = trace_reader::figures()['read'];
            $this->assertCount(12, iterator_to_array((new results_query(['validity' => 'all']))->each_observation(), false));
            $this->assertSame($read, trace_reader::figures()['read']);
        } finally {
            request_mode::reset();
        }
    }

    /**
     * The changes after which what was stored is of another revision (#199 AK05).
     *
     * @return array<string, string[]>
     */
    public static function mutations(): array {
        return [
            'a sitting collected anew' => ['recollected'],
            'two changes within one second' => ['samesecond'],
            'a sitting to be played again' => ['requeued'],
            'a sitting taken out' => ['deleted'],
            'the run resumed' => ['resumed'],
            'the run aggregated again' => ['aggregated'],
            'the experiment defined otherwise' => ['definition'],
            'a setting the results read' => ['setting'],
            'another version of the lab' => ['version'],
            'a CLASSIC reference assigned' => ['reference'],
            'a run added' => ['run'],
        ];
    }

    /**
     * Each change: the old entry is served no more, what is shown is computed from the data as they are, and a new
     * build stores the new revision.
     *
     * @dataProvider mutations
     * @param string $what The change.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mutations')]
    public function test_a_change_ends_the_snapshot(string $what): void {
        global $DB;

        $experimentid = $this->experiment();
        $filter = ['experimentid' => $experimentid];
        build_snapshots::build($experimentid);
        $before = $this->figures($filter);
        $attempt = $DB->get_records('local_catquizlab_attempt', null, 'id ASC', '*', 0, 1);
        $attempt = reset($attempt);
        $change = function (float $theta) use ($DB, $attempt): void {
            $trace = $this->trace((int) $attempt->runid, $theta);
            $read = (string) $DB->get_field('local_catquizlab_attempt', 'tracejson', ['id' => $attempt->id]);
            $this->assertTrue(trace_digest::replace_if_unchanged((int) $attempt->id, $read, $trace));
        };
        switch ($what) {
            case 'recollected':
                $change(1.7);
                break;
            case 'samesecond':
                $change(1.7);
                result_snapshots::reset();
                build_snapshots::build($experimentid);
                $between = $this->figures($filter);
                $change(1.9);
                result_snapshots::reset();
                $this->assertNotSame($between, $this->figures($filter));
                break;
            case 'requeued':
                $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_FAILED, ['id' => $attempt->id]);
                $this->assertGreaterThan(0, run_lifecycle::requeue_failed((int) $attempt->runid));
                break;
            case 'deleted':
                \local_catquizlab\local\purger::delete_run((int) $attempt->runid);
                break;
            case 'resumed':
                run_lifecycle::set_status((int) $attempt->runid, registry::STATUS_READY, 'resumed');
                break;
            case 'aggregated':
                run_lifecycle::set_status((int) $attempt->runid, registry::STATUS_AGGREGATING, 'again');
                run_lifecycle::set_status((int) $attempt->runid, registry::STATUS_FINISHED, 'aggregated');
                break;
            case 'definition':
                $DB->set_field('local_catquizlab_experiment', 'name', 'Another name', ['id' => $experimentid]);
                break;
            case 'setting':
                set_config('coverage_warning', 17, 'local_catquizlab');
                break;
            case 'version':
                set_config('version', 2099010100, 'local_catquizlab');
                break;
            case 'reference':
                $DB->insert_record('local_catquizlab_classicref', (object) ['targetexperimentid' => $experimentid,
                    'sourceexperimentid' => $this->experiment(1), 'status' => 1, 'compathash' => str_repeat('0', 64),
                    'activetarget' => $experimentid]);
                break;
            case 'run':
                $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_run(
                    ['experimentid' => $experimentid, 'status' => registry::STATUS_FINISHED]
                );
                break;
        }
        // As shown now: from no entry of the old revision, and the same as computed without any snapshot.
        result_snapshots::reset();
        results_query::reset_caches();
        \local_catquizlab\local\classic_reference::reset_caches();
        (new results_query($filter))->overview(2000);
        $this->assertGreaterThan(0, result_snapshots::$figures['miss'] + (int) ($what === 'resumed' || $what === 'requeued'));
        $shown = $this->figures($filter);
        $DB->delete_records('local_catquizlab_snapshot');
        result_snapshots::reset();
        $this->assertSame($this->figures($filter), $shown);
        if (in_array($what, ['recollected', 'samesecond', 'deleted'], true)) {
            $this->assertNotSame($before, $shown);
        }
        // Built again: the new revision, served.
        build_snapshots::build($experimentid);
        result_snapshots::reset();
        $this->assertSame($shown, $this->figures($filter));
        if (!in_array($what, ['resumed', 'requeued'], true)) {
            $this->assertSame(0, result_snapshots::$figures['miss']);
        }
    }

    /**
     * Data that changed while a build read them: the build is thrown away and cannot stand in for the newer revision.
     *
     * @return void
     */
    public function test_a_build_overtaken_by_a_change_is_not_stored(): void {
        global $DB;

        $experimentid = $this->experiment(1);
        $runid = (int) $DB->get_field('local_catquizlab_run', 'id', ['experimentid' => $experimentid]);
        $rule = \local_catquizlab\local\engine_validity::RULE_UNIFORM;
        $stored = result_snapshots::building(static fn(): bool => result_snapshots::store_blocks(
            $runid,
            $experimentid,
            $rule,
            static function () use ($runid, $rule): \Generator {
                foreach (results_query::rows_for_blocks($runid, $rule) as $i => $row) {
                    if ($i === 0) {
                        // A late report, a correction, a retry: whatever raises the revision.
                        run_revision::bump($runid);
                    }
                    yield $row;
                }
            }
        ));
        $this->assertFalse($stored);
        $this->assertFalse(result_snapshots::has_blocks($runid, $rule));
        $value = result_snapshots::building(static fn(): string => result_snapshots::view(
            'probe',
            [],
            [$runid],
            $experimentid,
            static function () use ($runid): string {
                run_revision::bump($runid);
                return 'old';
            }
        ));
        $this->assertSame('old', $value, 'the caller gets what it computed');
        $this->assertSame(0, $DB->count_records('local_catquizlab_snapshot', ['name' => 'probe']));
        // The next one, undisturbed, is stored; a view computes and stores nothing.
        $build = static fn() => result_snapshots::view('probe', [], [$runid], $experimentid, static fn() => 'new');
        result_snapshots::building($build);
        $this->assertSame('new', result_snapshots::view('probe', [], [$runid], $experimentid, static fn() => 'never asked'));
        result_snapshots::view('other', [], [$runid], $experimentid, static fn() => 1);
        $this->assertSame(0, $DB->count_records('local_catquizlab_snapshot', ['name' => 'other']));
    }

    /**
     * An experiment still playing: its finished runs from their stored observations, the others as they are now.
     *
     * @return void
     */
    public function test_finished_and_playing_runs_together(): void {
        global $DB;

        $experimentid = $this->experiment(3);
        $runids = array_map('intval', $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$experimentid]));
        run_lifecycle::set_status($runids[1], registry::STATUS_RUNNING, 'test');
        $cold = $this->figures(['experimentid' => $experimentid]);
        build_snapshots::build($experimentid);
        $this->assertSame(2, $DB->count_records('local_catquizlab_snapshot', ['name' => 'blocks']));
        $this->assertSame(0, $DB->count_records('local_catquizlab_snapshot', ['name' => 'overview']), 'nothing final of it');
        result_snapshots::reset();
        $this->assertSame($cold, $this->figures(['experimentid' => $experimentid]));
        $this->assertSame(2, count(result_snapshots::stored($runids, 'uniform')));
        // What the ended runs come to is stored, and nothing of them is read again for it: neither a trace nor a block.
        $parts = $DB->get_fieldset_sql(
            'SELECT DISTINCT name FROM {local_catquizlab_snapshot} WHERE ' . $DB->sql_like('name', ':part') . ' ORDER BY name',
            ['part' => 'part-%']
        );
        $this->assertSame(['part-counts', 'part-items', 'part-overview', 'part-scales'], $parts);
        $asks = ['overview' => 'overview', 'validity_counts' => 'counts', 'exposure' => 'items', 'subscale_store' => 'scales'];
        foreach ($asks as $ask => $name) {
            result_snapshots::reset();
            trace_reader::reset();
            (new results_query(['experimentid' => $experimentid]))->$ask();
            $this->assertSame(1, result_snapshots::$figures['hit'], $name . ': the part, and no block');
            $this->assertSame(1, trace_reader::figures()['batches'], $name . ': the playing run only');
        }
        // A further run ends: the part of before is of another revision, and the figures are those of all three.
        run_lifecycle::set_status($runids[1], registry::STATUS_FINISHED, 'test');
        result_snapshots::reset();
        $final = $this->figures(['experimentid' => $experimentid]);
        $DB->delete_records('local_catquizlab_snapshot');
        result_snapshots::reset();
        $this->assertSame($this->figures(['experimentid' => $experimentid]), $final);
        run_lifecycle::set_status($runids[1], registry::STATUS_RUNNING, 'test');
        build_snapshots::build($experimentid);
        result_snapshots::reset();
        // The playing run's next result is there at once.
        $attempt = $DB->get_record('local_catquizlab_attempt', ['runid' => $runids[1]], '*', IGNORE_MULTIPLE);
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_FAILED, ['id' => $attempt->id]);
        $query = new results_query(['experimentid' => $experimentid, 'validity' => 'all']);
        $this->assertSame(11, $query->provenance()['attempts']);
        // An open sitting keeps a run from being final although its status says it is.
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_TRACEPENDING, ['runid' => $runids[0]]);
        result_snapshots::reset();
        $this->assertArrayNotHasKey($runids[0], result_snapshots::stored($runids, 'uniform'));
    }

    /**
     * Taken out for size or damaged: computed again, the same; never shown as something else.
     *
     * @return void
     */
    public function test_eviction_damage_and_rebuild(): void {
        global $DB;

        $experimentid = $this->experiment(2);
        $filter = ['experimentid' => $experimentid];
        $cold = $this->figures($filter);
        build_snapshots::build($experimentid);
        $all = $DB->count_records('local_catquizlab_snapshot');
        $runid = (int) $DB->get_field_sql('SELECT MIN(id) FROM {local_catquizlab_run}');
        $one = $DB->get_record('local_catquizlab_snapshot', ['name' => 'overview']);
        $DB->set_field('local_catquizlab_snapshot', 'payload', 'd3Jvbmc=', ['id' => $one->id]);
        result_snapshots::reset();
        $this->assertSame($cold, $this->figures($filter));
        $this->assertSame(1, result_snapshots::$figures['miss']);

        // A run's block damaged: the same figures and rows, not a page that says "load again" for good; built anew then.
        $block = $DB->get_record('local_catquizlab_snapshot', ['name' => 'block', 'runid' => $runid]);
        $DB->set_field('local_catquizlab_snapshot', 'payload', 'd3Jvbmc=', ['id' => $block->id]);
        $DB->delete_records('local_catquizlab_snapshot', ['name' => 'overview']);
        result_snapshots::reset();
        $this->assertSame($cold, $this->figures($filter));
        $this->assertFalse(result_snapshots::has_blocks((int) $runid, 'uniform', true));
        build_snapshots::build($experimentid);
        $this->assertTrue(result_snapshots::has_blocks((int) $runid, 'uniform', true));

        $cleaned = result_snapshots::clean(1);
        $this->assertSame($all, $cleaned['evicted']);
        $this->assertSame(0, $cleaned['bytes']);
        result_snapshots::reset();
        $this->assertSame($cold, $this->figures($filter));
        build_snapshots::build($experimentid);
        $this->assertSame($all, $DB->count_records('local_catquizlab_snapshot'));
        // Nothing of an experiment that is gone, and nothing nobody asked for in a month.
        $DB->set_field('local_catquizlab_snapshot', 'timeused', time() - 31 * DAYSECS);
        $this->assertSame($all, result_snapshots::clean()['stale']);
        build_snapshots::build($experimentid);
        $this->assertTrue(\local_catquizlab\local\purger::delete_experiment($experimentid)['ok']);
        $this->assertSame(0, $DB->count_records('local_catquizlab_snapshot'));
        $this->assertSame(0, $DB->count_records('local_catquizlab_revision'));
    }

    /**
     * What happens to a run while a reader has read half of it and finds the next block damaged.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function changes_under_a_reader(): array {
        return [
            'nothing' => ['nothing', true],
            'a later sitting has another result' => ['later', false],
            'a sitting already read is no result any more, so that the others move up' => ['earlier', false],
        ];
    }

    /**
     * #199 AK05/AK07 (re-audit 2026122301): the rest of a run whose middle block is damaged is computed a block at a time
     * and is of the revision of the rows before it — or the reading ends. Never rows of two revisions, one after the other.
     *
     * @dataProvider changes_under_a_reader
     * @param string $change What changes.
     * @param bool $whole Whether the reading comes to its end.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('changes_under_a_reader')]
    public function test_a_damaged_block_and_a_change_under_the_reader(string $change, bool $whole): void {
        global $DB;

        $experimentid = $this->experiment(1);
        $filter = ['experimentid' => $experimentid, 'validity' => 'all'];
        $rows = iterator_to_array((new results_query($filter))->each_observation(), false);
        result_snapshots::reset();
        result_snapshots::$block = 1;
        build_snapshots::build($experimentid);
        $blocks = array_values($DB->get_records('local_catquizlab_snapshot', ['name' => 'block'], 'id ASC'));
        $this->assertCount(4, $blocks);
        $DB->set_field('local_catquizlab_snapshot', 'payload', 'd3Jvbmc=', ['id' => $blocks[2]->id]);
        result_snapshots::reset();
        result_snapshots::$block = 1;

        $given = [];
        $ended = false;
        try {
            foreach ((new results_query($filter))->each_observation() as $row) {
                $given[] = $row;
                if (count($given) === 2 && $change !== 'nothing') {
                    $id = $change === 'later' ? $rows[3]['attemptid'] : $rows[0]['attemptid'];
                    $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_FAILED, ['id' => $id]);
                    run_revision::bump_attempts((int) $id);
                }
            }
            $ended = true;
        } catch (\moodle_exception $e) {
            $this->assertSame('snapshot:changed', $e->errorcode);
        }
        $this->assertSame($whole, $ended);
        $this->assertEquals($whole ? $rows : array_slice($rows, 0, 2), $given);
        // Asked again, everything is of the new revision; nothing of a snapshot was written by the reader.
        result_snapshots::reset();
        $again = iterator_to_array((new results_query($filter))->each_observation(), false);
        $this->assertCount($whole ? 4 : 3, $again);
        $this->assertCount(4, $DB->get_records('local_catquizlab_snapshot', ['name' => 'block']));
    }

    /**
     * An ended run without a snapshot that changes while it is read: the pass ends without figures, too.
     *
     * @return void
     */
    public function test_a_change_during_a_pass_over_traces(): void {
        global $DB;

        $experimentid = $this->experiment(2);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('snapshot:changed', 'local_catquizlab'));
        foreach ((new results_query(['experimentid' => $experimentid]))->each_observation() as $n => $row) {
            if ($n === 0) {
                $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_FAILED, ['id' => $row['attemptid']]);
                run_revision::bump_attempts((int) $row['attemptid']);
            }
        }
    }

    /**
     * A finished run asks for its build once; the page's request does, too, for whoever may see results, and no other.
     *
     * @return void
     */
    public function test_who_asks_for_a_build(): void {
        global $DB;

        $experimentid = $this->experiment(2);
        foreach ($DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$experimentid]) as $runid) {
            run_lifecycle::aggregated((int) $runid, true, '', false);
        }
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(build_snapshots::class));
        $asked = \local_catquizlab\external\prepare_results::execute(
            $experimentid,
            [['name' => 'strategy', 'value' => 'lowestsub'], ['name' => 'sesskey', 'value' => 'x']]
        );
        $this->assertSame(['queued' => true, 'finished' => true, 'ready' => false, 'direct' => false], $asked);
        $selection = [['name' => 'strategy', 'value' => 'lowestsub']];
        $again = \local_catquizlab\external\prepare_results::execute($experimentid, $selection);
        $this->assertFalse($again['queued']);
        // One row for it, whatever the queue's own answer is (4.5 and 5.2: false, 5.3: the id of the one there).
        $of = static fn(): array => array_filter(
            $DB->get_records('task_adhoc', ['classname' => '\\' . build_snapshots::class], 'id ASC'),
            static fn(\stdClass $t): bool => 'lowestsub'
                === (json_decode((string) $t->customdata, true)['filter']['strategy'] ?? '')
        );
        $this->assertCount(1, $of());
        // While it runs, a further request queues the next build: this one may have read what has changed since.
        $first = array_values($of())[0];
        $DB->set_field('task_adhoc', 'timestarted', time(), ['id' => $first->id]);
        $this->assertTrue(\local_catquizlab\external\prepare_results::execute($experimentid, $selection)['queued']);
        $this->assertFalse(\local_catquizlab\external\prepare_results::execute($experimentid, $selection)['queued']);
        $this->assertCount(2, $of());
        // One Moodle has given up does not stand for a build to come either.
        $DB->delete_records_select('task_adhoc', 'id > ?', [$first->id]);
        $DB->update_record('task_adhoc', (object) ['id' => $first->id, 'timestarted' => null, 'attemptsavailable' => 0]);
        $this->assertTrue(\local_catquizlab\external\prepare_results::execute($experimentid, $selection)['queued']);
        $DB->delete_records('task_adhoc', ['id' => $first->id]);
        $this->expectOutputRegex('/snapshot\(s\) stored/');
        \core\task\manager::reset_state();
        foreach (\core\task\manager::get_adhoc_tasks(build_snapshots::class) as $task) {
            $task->execute();
        }
        $this->assertGreaterThan(0, $DB->count_records('local_catquizlab_snapshot', ['name' => 'overview']));
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        \local_catquizlab\external\prepare_results::execute($experimentid);
    }

    /**
     * #199 AK04 (re-audit 2026122301): a page does not compute a large selection while it opens. It says that the figures
     * are being prepared and shows none of them; one request computes them, a second one finds them; the page then reads.
     *
     * @return void
     */
    public function test_a_large_selection_is_computed_once_for_all(): void {
        global $DB, $PAGE;

        $experimentid = $this->experiment(2);
        $filter = ['experimentid' => $experimentid, 'validity' => 'valid', 'validityrule' => 'uniform'];
        // The address of the page, as results.php sets it: its links are part of what is compared.
        $PAGE->set_url('/local/catquizlab/results.php', $filter + ['tab' => 'overview']);
        $view = static function (bool $compute = false) use ($filter, $experimentid): string {
            result_snapshots::reset();
            results_query::$passes = 0;

            return results_page::view('overview', $filter, $experimentid, $compute);
        };
        $computed = $view();
        $this->assertFalse(results_page::$pending, 'a small one is computed as the page opens');
        $this->assertGreaterThan(0, results_query::$passes);

        set_config('snapshot_direct', 5, 'local_catquizlab');
        $before = $DB->count_records('local_catquizlab_snapshot');
        $html = $view();
        $this->assertTrue(results_page::$pending);
        $this->assertSame(0, results_query::$passes);
        $this->assertStringContainsString('catquizlab-pending', $html);
        $this->assertStringContainsString(get_string('snapshot:pending', 'local_catquizlab', 8), $html);
        $this->assertStringNotContainsString('catquizlab-basis-line', $html, 'no figure beside it');
        $this->assertSame($before, $DB->count_records('local_catquizlab_snapshot'), 'a view writes nothing');
        // Without JavaScript, or asked to: computed on the page, nothing kept.
        $strip = static fn(string $h): string => (string) preg_replace(
            '/\d{1,2}\/\d{2}\/\d{2}, \d{2}:\d{2}|id="[^"]*"|#[\w-]+|data:[^"]*|\w+[0-9a-f]{13}\b'
                . '|\d{8}-\d{6}|\d{4}-\d{2}-\d{2}T[\d:]{8}/',
            '',
            $h
        );
        $this->assertSame($strip($computed), $strip($view(true)));
        $this->assertSame($before, $DB->count_records('local_catquizlab_snapshot'));

        $pairs = [];
        foreach ($filter as $name => $value) {
            $pairs[] = ['name' => $name, 'value' => (string) $value];
        }
        $ask = static function () use ($experimentid, $pairs): array {
            result_snapshots::reset();
            results_query::$passes = 0;

            return \core_external\external_api::clean_returnvalue(
                \local_catquizlab\external\prepare_results::execute_returns(),
                \local_catquizlab\external\prepare_results::execute($experimentid, $pairs, 'overview')
            );
        };
        $first = $ask();
        $this->assertTrue($first['ready']);
        $this->assertGreaterThan(0, results_query::$passes);
        $this->assertTrue($ask()['ready']);
        $this->assertSame(0, results_query::$passes, 'the second one computes nothing');
        $html = $view();
        $this->assertFalse(results_page::$pending);
        $this->assertSame(0, results_query::$passes);
        $this->assertSame($strip($computed), $strip($html));

        $DB->delete_records('local_catquizlab_snapshot');
        // An experiment still playing: the ended runs' part is asked for in the same way, the playing run is added live.
        $runid = (int) $DB->get_field_sql('SELECT MIN(id) FROM {local_catquizlab_run} WHERE experimentid = ?', [$experimentid]);
        run_lifecycle::set_status($runid, registry::STATUS_RUNNING, 'test');
        $view();
        $this->assertTrue(results_page::$pending);
        $this->assertTrue($ask()['ready']);
        $view();
        $this->assertFalse(results_page::$pending);
    }

    /**
     * Results that change while a page reads them are read once more; where they change again, the page says so.
     *
     * @return void
     */
    public function test_a_page_reads_again_what_changed_under_it(): void {
        $experimentid = $this->experiment(1);
        $filter = ['experimentid' => $experimentid, 'validity' => 'all', 'validityrule' => 'uniform'];
        result_snapshots::reset();
        $drawn = 0;
        $changed = static fn(): \moodle_exception => new \moodle_exception('snapshot:changed', 'local_catquizlab');
        results_page::$fault = static function () use (&$drawn, $changed): void {
            if ($drawn++ === 0) {
                throw $changed();
            }
        };
        $this->assertStringContainsString('catquizlab-basis-line', results_page::view('overview', $filter, $experimentid));
        $this->assertSame(2, $drawn);
        results_page::$fault = static function () use ($changed): void {
            throw $changed();
        };
        $html = results_page::view('overview', $filter, $experimentid);
        results_page::$fault = null;
        $this->assertStringContainsString('catquizlab-changed', $html);
        $this->assertStringNotContainsString('catquizlab-basis-line', $html);
    }

    /**
     * The backfill of a measure never writes over a trace that changed while the engine was asked (re-audit 2026122201).
     *
     * @return void
     */
    public function test_the_backfill_keeps_a_trace_changed_meanwhile(): void {
        global $DB;

        $experimentid = $this->experiment(1);
        $attempt = $DB->get_records('local_catquizlab_attempt', null, 'id ASC', '*', 0, 1);
        $attempt = reset($attempt);
        $old = (string) $attempt->tracejson;
        $new = $this->trace((int) $attempt->runid, 2.5);
        $revision = run_revision::of([(int) $attempt->runid]);
        $this->assertTrue(trace_digest::replace_if_unchanged((int) $attempt->id, $old, $new));
        // What the backfill held: derived from the old trace.
        $this->assertFalse(trace_digest::replace_if_unchanged((int) $attempt->id, $old, '{"stale":true}'));
        $this->assertSame($new, $DB->get_field('local_catquizlab_attempt', 'tracejson', ['id' => $attempt->id]));
        $this->assertSame([(int) $attempt->runid => reset($revision) + 1], run_revision::of([(int) $attempt->runid]));
        // Nor over a sitting that is played again.
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_QUEUED, ['id' => $attempt->id]);
        $this->assertFalse(trace_digest::replace_if_unchanged((int) $attempt->id, $new, $old));
        $this->assertSame([], backfill_engine_measures::$faults);
        $this->assertGreaterThan(0, $experimentid);
    }

    /**
     * Every function that writes what results are made of raises the revision, or is named here with why it need not.
     *
     * @return void
     */
    public function test_every_write_site_raises_the_revision(): void {
        global $CFG;

        $exempt = [
            // Leases, retry times and texts of a sitting that is still open or whose status is written beside it.
            'job_claim.php:claim_next' => 'queued to playing: an open sitting keeps its run from being final before and after',
            'job_complete.php:apply' => 'the lease', 'attempt_scheduler.php:release_held' => 'the lease',
            'attempt_scheduler.php:record_error' => 'an error text', 'attempt_scheduler.php:reclaim_one' => 'the lease',
            'attempt_scheduler.php:renew_lease' => 'the lease', 'attempt_scheduler.php:collect_ended' => 'the lease',
            'incomplete_recovery.php:change' => 'raised just after by its one caller, in the same transaction',
            'queue_deferral.php:defer_others' => 'a retry time',
            'queue_deferral.php:restore' => 'a retry time', 'attempt_collector.php:finalised' => 'the cleanup mark',
            'attempt_collector.php:cleanup_params' => 'the clock of the cleanup', 'circuit_breaker.php:check' => 'an error text',
            // Before a run has a sitting: its status, raised when it is set, follows.
            'materialiser.php:record_ground_truth' => 'setup', 'person_generator.php:persist' => 'setup',
            'scale_provisioner.php:provision' => 'setup', 'course_provisioner.php:provision' => 'setup',
            'run_orchestrator.php:count_setup_retry' => 'setup', 'run_orchestrator.php:stage_container' => 'setup',
            'run_orchestrator.php:confirm_stage' => 'setup',
            'user_provisioner.php:renew' => 'raised just before by its one caller, in the same transaction',
            'user_provisioner.php:provision' => 'setup', 'experiment_continue.php:ensure_setup_task' => 'setup',
            'experiment_service.php:create_missing_runs' => 'starts the counter',
            'experiment_service.php:create_sweep' => 'starts the counter',
            'registry.php:persist_expansion' => 'starts the counter', 'run_lifecycle.php:reproduce' => 'starts the counter',
            // Gone with the run and its counter, or part of the token by themselves.
            'purger.php:delete_run' => 'the run goes', 'purger.php:delete_experiment' => 'the reference: in the token itself',
            'classic_reference.php:assign' => 'in the token itself', 'classic_reference.php:revoke' => 'in the token itself',
            'run_lifecycle.php:aggregated' => 'after set_status()', 'trace_digest.php:fill' => 'a digest of the same trace',
            'trace_digest.php:replace_if_unchanged' => '',
        ];
        $tables = 'attempt|run|person|item|scalemap|provenance|classicref';
        $writes = "/(?:->(?:insert_records?|insert_record_raw|update_record|set_field|set_field_select|delete_records"
            . "(?:_select|_list)?)\\(\\s*'local_catquizlab_(?:$tables)'"
            . "|(?:UPDATE|DELETE FROM) \\{local_catquizlab_(?:$tables)\\})/";
        $silent = [];
        $used = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($CFG->dirroot . '/local/catquizlab/classes'));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            foreach (preg_split('/^(?=    (?:public|protected|private|final|abstract)[a-z ]* function )/m', $code) ?: [] as $part) {
                if (!preg_match('/function (\w+)\(/', $part, $name) || !preg_match($writes, $part)) {
                    continue;
                }
                $site = $file->getFilename() . ':' . $name[1];
                if (str_contains($part, 'run_revision::bump')) {
                    $used[$site] = true;
                    continue;
                }
                if (array_key_exists($site, $exempt)) {
                    $used[$site] = true;
                    continue;
                }
                $silent[] = $site;
            }
        }
        $this->assertSame([], $silent, 'writes result data without raising the revision');
        $this->assertSame([], array_values(array_diff(array_keys($exempt), array_keys($used))), 'named, but writes no more');
    }

    /**
     * What the plugin notes for itself among its settings leaves the snapshots in force, and every setting the code reads
     * is either one of the results' or known to be none (#199 AK05).
     *
     * @return void
     */
    public function test_only_the_results_settings_end_a_snapshot(): void {
        global $CFG;

        $results = live_revision::settings_fingerprint(true);
        $live = live_revision::settings_fingerprint();
        $notes = ['reconcile_cursor' => 7, 'dbreadiness_facts' => '{"time":1}', 'nativetelemetry' => '{"measured":1}'];
        foreach ($notes as $k => $v) {
            set_config($k, $v, 'local_catquizlab');
        }
        $this->assertSame($results, live_revision::settings_fingerprint(true));
        $this->assertSame($live, live_revision::settings_fingerprint());
        set_config('worker_concurrency', 9, 'local_catquizlab');
        $this->assertSame($results, live_revision::settings_fingerprint(true));
        $this->assertNotSame($live, live_revision::settings_fingerprint());
        set_config('coverage_warning', 71, 'local_catquizlab');
        $this->assertNotSame($results, live_revision::settings_fingerprint(true));

        // Settings of playing, keeping and connecting: no result reads them.
        $none = '/^(artefact|capacity_seen|dbreadiness|debuglevel|enabled|experimentcourseid|hub_|lastdispatch|loadguard|'
            . 'logretention|nativetelemetry|retry_spread|snapshot_maxmb|snapshot_direct|version|worker|reconcile|runtime|'
            . 'globalcontrol|guardmetrics|instance|setup_slots)/';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($CFG->dirroot . '/local/catquizlab/classes'));
        foreach ($files as $file) {
            preg_match_all("/get_config\(\s*'local_catquizlab',\s*'(\w+)'/", (string) @file_get_contents($file->getPathname()), $m);
            foreach ($m[1] as $name) {
                $this->assertTrue(
                    in_array($name, live_revision::RESULT_SETTINGS, true) || preg_match($none, $name) === 1,
                    $file->getFilename() . ' reads ' . $name . ': a setting of the results?'
                );
            }
        }
    }

    /**
     * The check of the population above the figures is stored with them: a view of a finished experiment does not count
     * its people again, and a change that raises the revision shows at once (#199, regression found by the benchmark).
     *
     * @return void
     */
    public function test_a_finished_view_does_not_count_the_people_again(): void {
        global $DB, $PAGE;

        $experimentid = $this->experiment(2);
        $filter = ['experimentid' => $experimentid];
        $PAGE->set_url('/local/catquizlab/results.php', $filter);
        $page = static function () use ($filter): string {
            result_snapshots::reset();
            $html = results_page::view('overview', $filter, (int) $filter['experimentid']);

            return preg_match('/data-region="catquizlab-population-problems".*?<\/ul>/s', $html, $m) === 1 ? $m[0] : '';
        };
        build_snapshots::build($experimentid);
        $before = $page();
        $runid = (int) $DB->get_field_sql('SELECT MIN(id) FROM {local_catquizlab_run} WHERE experimentid = ?', [$experimentid]);
        $people = $DB->get_records('local_catquizlab_person', ['runid' => $runid], 'id', '*', 0, 1);
        $twin = clone reset($people);
        unset($twin->id);
        // Written past every code path: nothing raised the revision, so what is shown is what was stored.
        $DB->insert_record('local_catquizlab_person', $twin);
        $this->assertSame($before, $page());
        $this->assertSame(0, result_snapshots::$figures['miss']);
        \local_catquizlab\local\run_revision::bump($runid);
        $this->assertNotSame($before, $page());
    }

    /**
     * The robustness cells from the stored scale results of the ended runs are the cells computed from every sitting's
     * trace and profile — ended or with one run still playing, by either rule, valid sittings or all (#199 AK04, AK07) —
     * and no trace of an ended run is read for them.
     *
     * @return void
     */
    public function test_robustness_goes_on_from_the_ended_runs(): void {
        global $DB;

        $experimentid = $this->experiment(3);
        // Two items a scale, one right and one wrong: scale results the rules call valid.
        foreach ($DB->get_records('local_catquizlab_attempt') as $attempt) {
            $trace = json_decode((string) $attempt->tracejson, true);
            [$one, $two] = $trace['items'];
            $more = [$one + 2 => 1.0 - $trace['responses'][$one], $two + 2 => 1.0 - $trace['responses'][$two]];
            $trace['responses'] += $more;
            $trace['items'] = array_keys($trace['responses']);
            $trace['nitems'] = 4;
            // Every sitting with deviations of its own: rows of another one would show.
            $trace['scaleabilities'][$one] += 0.01 * ($attempt->id % 97);
            $trace['scaleabilities'][$two] -= 0.02 * ($attempt->id % 89);
            foreach ($more as $question => $fraction) {
                $trace['progress']['playedquestions'][] = ['id' => $question, 'fraction' => $fraction,
                    'catscaleid' => $question - 2];
            }
            $json = (string) json_encode($trace);
            $DB->update_record('local_catquizlab_attempt', (object) (['id' => $attempt->id, 'tracejson' => $json,
                'tracebytes' => strlen($json)] + trace_digest::fields($json)));
        }
        foreach ($DB->get_records('local_catquizlab_item') as $item) {
            $item->questionid += 2;
            $item->itemkey .= 'b';
            unset($item->id);
            $DB->insert_record('local_catquizlab_item', $item);
        }
        \local_catquizlab\local\engine_validity::reset();
        $runid = (int) $DB->get_field_sql('SELECT MAX(id) FROM {local_catquizlab_run} WHERE experimentid = ?', [$experimentid]);
        $results = 0;
        foreach (['uniform', 'engine'] as $rule) {
            foreach (['valid', 'all'] as $validity) {
                $filter = ['experimentid' => $experimentid, 'validity' => $validity, 'validityrule' => $rule];
                $query = new results_query($filter);
                $direct = robustness_analysis::cells(
                    iterator_to_array($query->each_observation(), false),
                    $query->scale_maps(),
                    $rule
                );
                $results += array_sum(array_column(array_column($direct, 'outcomes'), 'localn'));
                foreach ([registry::STATUS_FINISHED, registry::STATUS_RUNNING] as $status) {
                    $DB->set_field('local_catquizlab_run', 'status', $status, ['id' => $runid]);
                    \local_catquizlab\local\run_revision::bump($runid);
                    result_snapshots::reset();
                    $this->assertEquals($direct, robustness_analysis::cells_of(new results_query($filter)) ?? [], 'not stored');
                    build_snapshots::build($experimentid, ['validity' => $validity, 'validityrule' => $rule]);
                    $DB->delete_records('local_catquizlab_snapshot', ['name' => 'robustness']);
                    result_snapshots::reset();
                    trace_reader::reset();
                    results_query::$detailqueries = 0;
                    $cells = robustness_analysis::cells_of(new results_query($filter)) ?? [];
                    $this->assertEquals($direct, $cells, "$rule, $validity");
                    if ($status === registry::STATUS_FINISHED) {
                        $this->assertSame(0, trace_reader::figures()['read']);
                        $this->assertSame(0, results_query::$detailqueries);
                    }
                }
            }
        }
        $this->assertGreaterThan(0, $results, 'there are local outcomes to compare');
    }

    /**
     * Run something while another connection to the database holds a lock of the snapshots: a build that is under way.
     *
     * @param string $name The lock.
     * @param callable $while What to run.
     * @return void
     */
    protected function held(string $name, callable $while): void {
        global $CFG, $DB;

        $own = $DB;
        $other = \moodle_database::get_driver_instance($CFG->dbtype, $CFG->dblibrary);
        $other->connect(
            $CFG->dbhost,
            $CFG->dbuser,
            $CFG->dbpass,
            $CFG->dbname,
            $CFG->prefix,
            $CFG->dboptions
        );
        try {
            $DB = $other;
            $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_snapshot')->get_lock($name, 0);
        } finally {
            $DB = $own;
        }
        $this->assertNotFalse($lock, 'the other process has it');
        try {
            $while();
        } finally {
            $lock->release();
            $other->dispose();
        }
    }

    /**
     * All that one build stores is of one time, its start, however long it takes; a build within it has the same (#199 AK04).
     *
     * @return void
     */
    public function test_a_build_has_one_time(): void {
        $before = time();
        [$first, $within, $last] = result_snapshots::building(function (): array {
            $first = result_snapshots::computed_at();
            $this->waitForSecond();
            $within = result_snapshots::building(static fn(): int => result_snapshots::computed_at());
            $this->waitForSecond();

            return [$first, $within, result_snapshots::computed_at()];
        });
        $this->assertGreaterThanOrEqual($before, $first);
        $this->assertSame([$first, $first], [$within, $last]);
        $this->assertGreaterThan($first, result_snapshots::computed_at(), 'outside a build it is the clock');
    }

    /**
     * Two readers minutes apart see the same computing time, the one of the stored figures — however the views were built,
     * and whatever time it is when the page is made (#199 AK04, re-audit 30.12.2026). One build a revision.
     *
     * @return void
     */
    public function test_the_computing_time_is_the_one_of_the_stored_figures(): void {
        global $DB;

        $experimentid = $this->experiment(2);
        $filter = ['experimentid' => $experimentid, 'validity' => 'valid', 'validityrule' => 'uniform'];
        $before = time();
        build_snapshots::build($experimentid, ['validity' => 'valid', 'validityrule' => 'uniform']);
        $after = time();
        $rows = $DB->get_records('local_catquizlab_snapshot', null, 'id', 'id, entrykey, revision, timecreated');
        $figures = (new results_query($filter))->provenance();
        $this->assertGreaterThanOrEqual($before, $figures['computed']);
        $this->assertLessThanOrEqual($after, $figures['computed']);

        // The clock goes on: the stored entries are made to be of an hour ago, as if the reader came that much later.
        $this->waitForSecond();
        $this->waitForSecond();
        foreach (['overview', 'basis'] as $first) {
            result_snapshots::reset();
            $query = new results_query($filter);
            if ($first === 'overview') {
                // A page that has drawn its tab before the basis line.
                $query->overview(results_page::MAX_POINTS);
            }
            $this->assertSame($figures, $query->provenance(), $first);
            $this->assertSame(0, result_snapshots::$figures['miss'], 'nothing is computed');
        }
        // Asked for again, nothing is built again: the same entries, of the same revision and time.
        $this->assertSame(0, build_snapshots::build($experimentid, ['validity' => 'valid', 'validityrule' => 'uniform']));
        $now = $DB->get_records('local_catquizlab_snapshot', null, 'id', 'id, entrykey, revision, timecreated');
        $this->assertEquals($rows, $now);

        // A new revision is computed anew, and says so.
        run_revision::bump((int) $DB->get_field_sql('SELECT MIN(id) FROM {local_catquizlab_run} WHERE experimentid = ?', [
            $experimentid]));
        $this->assertGreaterThan(0, build_snapshots::build($experimentid, ['validity' => 'valid', 'validityrule' => 'uniform']));
        $again = (new results_query($filter))->provenance();
        $this->assertGreaterThan($figures['computed'], $again['computed']);
        $this->assertSame(['computed' => 0] + $figures, ['computed' => 0] + $again, 'the figures are the same');
    }

    /**
     * While another process builds an entry it is not computed beside it: neither a view's nor the shared facts
     * (#199 AK04, single flight). When that one has stored it, it is taken; when the lock is free, it is computed once.
     *
     * @return void
     */
    public function test_an_entry_another_process_builds_is_not_computed_beside_it(): void {
        global $DB;

        $experimentid = $this->experiment(1);
        $runid = (int) $DB->get_field('local_catquizlab_run', 'id', ['experimentid' => $experimentid]);
        $computed = 0;
        $count = static function () use (&$computed): int {
            return ++$computed;
        };
        $view = static fn(): mixed => result_snapshots::building(static fn(): mixed => result_snapshots::view(
            'probe',
            [],
            [$runid],
            $experimentid,
            $count
        ));
        $key = hash('sha256', (string) json_encode(['view', 'probe', $experimentid, [], [$runid], current_language()]));
        result_snapshots::$wait = 1;
        $this->held($key, function () use ($view, &$computed): void {
            try {
                $view();
                $this->fail('computed beside the other build');
            } catch (\local_catquizlab\local\snapshot_pending $e) {
                $this->assertTrue($e->elsewhere);
            }
            $this->assertSame(0, $computed);
        });
        $this->assertSame(1, $view());
        $this->assertSame(1, $view(), 'stored: not computed again');

        // The facts every view shares.
        $fact = static function (array $runids) use (&$computed): array {
            $computed++;

            return array_fill_keys($runids, 'fact');
        };
        $facts = static fn(): array => result_snapshots::building(static fn(): array => result_snapshots::facts(
            'probe',
            static fn(array $runids): array => result_snapshots::run_tokens($runids),
            $fact,
            [$runid => $experimentid]
        ));
        $computed = 0;
        $this->held('compute-facts|' . hash('sha256', 'probe'), function () use ($facts, &$computed): void {
            try {
                $facts();
                $this->fail('computed beside the other build');
            } catch (\local_catquizlab\local\snapshot_pending $e) {
                $this->assertTrue($e->elsewhere);
            }
            $this->assertSame(0, $computed);
        });
        $this->assertSame([$runid => 'fact'], $facts());
        $this->assertSame([$runid => 'fact'], $facts());
        $this->assertSame(1, $computed);

        // The scheduled build leaves such an entry to the other process and goes on with the rest.
        $this->held('compute-facts|' . hash('sha256', 'probe'), function () use ($experimentid): void {
            $this->assertGreaterThan(0, build_snapshots::build($experimentid));
        });
    }
}
