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
use local_catquizlab\local\person_integrity;
use local_catquizlab\local\population_plan;
use local_catquizlab\local\registry;
use local_catquizlab\local\results_export;
use local_catquizlab\local\results_query;
use local_catquizlab\local\run_contract;
use local_catquizlab\local\scale_provisioner;
use local_catquizlab\output\results_page;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\population_plan::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\person_integrity::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\analysis_population::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\results_query::class)]
/**
 * The queries of the population and analysis paths do not grow with the runs (#199 AK02, re-audit 2026122200).
 *
 * population_plan::actual() with person_integrity took five queries a run, analysis_population::funnel() two more,
 * results_query::scale_maps() and the run facts one a run each: an experiment of a hundred runs paid for it on every
 * progress and results view. Counted here with 2 and with 12 runs of the same shape: the same reads. RED with
 * 2026122200.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\population_plan
 * @covers     \local_catquizlab\local\person_integrity
 * @covers     \local_catquizlab\local\analysis_population
 * @covers     \local_catquizlab\local\results_query
 */
final class query_growth_test extends \advanced_testcase {
    /**
     * An experiment of $runs finished runs, three people and three collected sittings each, with scale maps.
     *
     * @param int $runs How many runs.
     * @return int The experiment.
     */
    protected function experiment(int $runs): int {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $experimentid = (int) $generator->create_experiment()->id;
        // As the lab's runs: the definition in the run's manifest (a run from before manifests reads its experiment).
        $definition = \local_catquizlab\local\experiment_definition::from_json((string) $DB->get_field(
            'local_catquizlab_experiment',
            'configjson',
            ['id' => $experimentid]
        ))->get_normalised();
        for ($r = 0; $r < $runs; $r++) {
            $run = $generator->create_run(['experimentid' => $experimentid, 'status' => registry::STATUS_FINISHED,
                'manifestjson' => json_encode(['config' => ['definition' => $definition], 'rngschema' => 2])]);
            for ($s = 1; $s <= 2; $s++) {
                $DB->insert_record('local_catquizlab_scalemap', (object) ['runid' => $run->id,
                    'level' => scale_provisioner::LEVEL_SUBSCALE, 'catscaleid' => $run->id * 10 + $s,
                    'parentcatscaleid' => 0, 'contextid' => 1, 'nodekey' => 'c1s' . $s, 'generation' => 1,
                    'categoryindex' => 1, 'subscaleindex' => $s, 'timecreated' => time()]);
            }
            for ($p = 1; $p <= 3; $p++) {
                $person = $generator->create_person(['runid' => $run->id, 'twinid' => 'r001-t0000' . $p]);
                $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
                    'personid' => $person->id, 'status' => attempt_scheduler::STATUS_COLLECTED, 'tries' => 1,
                    'nextruntime' => 0, 'timecreated' => time(), 'timemodified' => time(),
                    'tracejson' => json_encode(['finaltheta' => 0.1, 'finalse' => 0.4, 'items' => [1, 2],
                        'responses' => [1 => 1.0, 2 => 0.0], 'nitems' => 2, 'stopreason' => 'se'])]);
            }
        }

        return $experimentid;
    }

    /**
     * The reads a call takes.
     *
     * @param callable $call The call.
     * @return int
     */
    protected function reads(callable $call): int {
        global $DB;

        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->settle_load_guard();
        $before = $DB->perf_get_reads();
        $call();

        return $DB->perf_get_reads() - $before;
    }

    /**
     * Each path: the same reads for 2 and for 12 runs.
     *
     * @return void
     */
    public function test_the_reads_do_not_grow_with_the_runs(): void {
        $this->resetAfterTest();
        $small = $this->experiment(2);
        $large = $this->experiment(12);
        $paths = [
            'population_plan::actual' => static fn(int $e): mixed => population_plan::actual($e),
            'person_integrity::check_runs' => static function (int $e): mixed {
                global $DB;
                return person_integrity::check_runs($DB->get_fieldset_select(
                    'local_catquizlab_run',
                    'id',
                    'experimentid = ?',
                    [$e]
                ));
            },
            'results_query::scale_maps' => static fn(int $e): mixed => (new results_query(['experimentid' => $e]))
                ->scale_maps(),
        ];
        $grown = [];
        foreach ($paths as $name => $path) {
            // Warm what Moodle caches itself (definitions, config), then count.
            $path($small);
            $path($large);
            $readsmall = $this->reads(static fn() => $path($small));
            $readlarge = $this->reads(static fn() => $path($large));
            if ($readsmall !== $readlarge) {
                $grown[] = "$name: $readsmall reads for 2 runs, $readlarge for 12";
            }
        }
        $this->assertSame([], $grown);
    }

    /**
     * The observation stream and what is made of it: the same reads for 2 and for 12 runs (#199 AK02) — one stream over
     * the runs in batches bounded by sittings and bytes, what the rules need of a batch's runs read together. Measured
     * with 2026122201: nine a run.
     *
     * @return void
     */
    public function test_the_observation_stream_does_not_grow_with_the_runs(): void {
        $this->resetAfterTest();
        $small = $this->experiment(2);
        $large = $this->experiment(12);
        $query = static fn(int $e): results_query => new results_query(['experimentid' => $e]);
        $paths = [
            'each_observation' => static fn(int $e): mixed => iterator_to_array($query($e)->each_observation(), false),
            'funnel' => static fn(int $e): mixed => analysis_population::funnel($query($e)),
            'overview' => static fn(int $e): mixed => $query($e)->overview(2000),
            'exposure' => static fn(int $e): mixed => $query($e)->exposure(),
            'scales' => static fn(int $e): mixed => $query($e)->subscale_store(),
            'modes' => static fn(int $e): mixed => \local_catquizlab\local\mode_detection::analysis_of($query($e)),
            'robustness' => static fn(int $e): mixed => \local_catquizlab\local\robustness_analysis::cells_of($query($e)),
            'raw data, one page' => static function (int $e): mixed {
                results_export::reset_caches();
                run_contract::reset_caches();
                return results_export::page(new results_query(['experimentid' => $e, 'validity' => 'all']), 'attempt', 0, 2);
            },
            'sittings, exported' => static function (int $e): mixed {
                results_export::reset_caches();
                run_contract::reset_caches();
                return results_export::dataset(new results_query(['experimentid' => $e, 'validity' => 'all']), 'attempt');
            },
        ];
        $grown = [];
        foreach ($paths as $name => $path) {
            $path($small);
            $path($large);
            $readsmall = $this->reads(static fn() => $path($small));
            $readlarge = $this->reads(static fn() => $path($large));
            if ($readsmall !== $readlarge) {
                $grown[] = "$name: $readsmall reads for 2 runs, $readlarge for 12";
            }
        }
        $this->assertSame([], $grown);

        // The page holds the rows of the export at its place, and counts them all.
        $all = results_export::dataset(new results_query(['experimentid' => $large, 'validity' => 'all']), 'attempt')['rows'];
        $page = results_export::page(new results_query(['experimentid' => $large, 'validity' => 'all']), 'attempt', 10, 7);
        $this->assertCount(36, $all);
        $this->assertSame(36, $page['total']);
        $this->assertSame(array_slice($all, 10, 7), $page['rows']);
    }

    /**
     * The batched check says the same as one run at a time, duplicates and untwinned people included.
     *
     * @return void
     */
    public function test_the_batched_check_says_what_each_run_says(): void {
        global $DB;

        $this->resetAfterTest();
        $e = $this->experiment(3);
        $runs = array_map('intval', $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$e]));
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $generator->create_person(['runid' => $runs[1], 'twinid' => 'r001-t00001']);
        $generator->create_person(['runid' => $runs[2], 'twinid' => '']);
        $expected = [$runs[0] => 3, $runs[1] => 3, $runs[2] => 4];
        $batched = person_integrity::check_runs($runs, $expected);
        foreach ($runs as $runid) {
            $this->assertSame(person_integrity::check_run($runid, $expected[$runid]), $batched[$runid]);
        }
        $this->assertTrue($batched[$runs[0]]['ok']);
        $this->assertFalse($batched[$runs[1]]['ok']);
        $this->assertSame([['twinid' => 'r001-t00001', 'rows' => 2]], $batched[$runs[1]]['duplicates']);
        $this->assertSame(1, $batched[$runs[2]]['untwinned']);
    }

    /**
     * Every tab of the results page over all its sittings, computed and from the snapshots, and the folded basis: the same
     * reads for 2 and for 12 runs (#199 AK02; two reads a run on the overview until 24.12.2026, seen only where there were
     * sittings to draw). The test-flow tab draws one line a compared sitting of a twin, each from its own whole trace: one
     * read a line, and nothing beside it.
     *
     * @return void
     */
    public function test_no_tab_reads_run_by_run(): void {
        global $PAGE;

        $this->resetAfterTest();
        $this->setAdminUser();
        $small = $this->experiment(2);
        $large = $this->experiment(12);
        $grown = [];
        foreach (['computed', 'stored'] as $state) {
            if ($state === 'stored') {
                foreach ([$small, $large] as $id) {
                    \local_catquizlab\task\build_snapshots::build($id, ['validity' => 'all']);
                }
            }
            foreach ([...array_keys(results_page::tabs()), 'basis'] as $tab) {
                $draw = static function (int $id) use ($tab, $PAGE): string {
                    \local_catquizlab\local\result_snapshots::reset();
                    results_query::reset_caches();
                    $filter = ['experimentid' => $id, 'validity' => 'all', 'validityrule' => 'uniform'];
                    $PAGE->set_url('/local/catquizlab/results.php', $filter + ['tab' => $tab]);

                    return $tab !== 'basis' ? results_page::view($tab, $filter, $id)
                        : (new results_page(new results_query($filter), 'overview', $filter))->render_basis($id);
                };
                $draw($small);
                $draw($large);
                $reads = [$this->reads(static fn() => $draw($small)), $this->reads(static fn() => $draw($large))];
                // The twin compared has a sitting in every run.
                $lines = $tab === 'testflow' ? 10 : 0;
                if ($reads[1] !== $reads[0] + $lines) {
                    $grown[] = "$tab, $state: $reads[0] reads for 2 runs, $reads[1] for 12";
                }
            }
        }
        $this->assertSame([], $grown);
    }
}
