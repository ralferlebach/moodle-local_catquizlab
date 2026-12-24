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

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\registry;
use local_catquizlab\local\results_export;
use local_catquizlab\local\results_query;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\results_query::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\results_export::class)]
/**
 * The results pages at the size of a real experiment (#99).
 *
 * Memory and time are the assertions, not a side note: the evaluation failed
 * twice on a live installation with nine thousand sittings, each time as a
 * page that stopped after its tabs.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\results_query
 * @covers     \local_catquizlab\local\results_export
 */
final class results_scale_test extends \advanced_testcase {
    /** @var float[] Seconds per step of the smaller size, to judge how the larger one grows. */
    protected static array $smaller = [];

    /** @var int Sittings of the smaller size measured. */
    protected static int $smallern = 0;

    /**
     * The sizes, and what each may cost.
     *
     * Limits are for this test's work alone, measured from a reset peak, and
     * leave a Moodle page's own overhead room inside the default 128 MB.
     *
     * The time limits are ceilings against the pathological, not benchmarks.
     * PHP 8.4 on the CI runners writes the same CSV about 45 % slower than
     * PHP 8.3 (step csv on 50000 sittings: 68 s against 47 s), growing just
     * as linearly; with a 60 s ceiling that was a red build about the runtime,
     * not about the code. What this test guards — that the cost grows with the
     * number of sittings and not faster — is asserted directly below: the
     * larger size may take at most 3 times its linear share of the smaller.
     *
     * @return array[]
     */
    public static function sizes(): array {
        return [
            'nine thousand'  => [9000, 48, 30],
            'fifty thousand' => [50000, 64, 90],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sizes')]
    /**
     * Overview, raw data, export count and CSV stay within bounds.
     *
     * @dataProvider sizes
     * @param int $n How many sittings.
     * @param int $megabytes The most any one of them may use.
     * @param int $seconds The most any one of them may take.
     * @return void
     */
    public function test_the_evaluation_is_bounded(int $n, int $megabytes, int $seconds): void {
        // Run ids are reused between the data sets; lookups cached by id must not carry over.
        results_query::reset_caches();
        results_export::reset_caches();
        \local_catquizlab\local\engine_information::reset();

        global $DB, $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();

        if (!function_exists('memory_reset_peak_usage')) {
            $this->markTestSkipped('Needs PHP 8.2 or later to measure peak memory per step.');
        }

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        // An adaptive run: a sitting need not play the whole pool, as a fixed form must (#112).
        $experiment = $generator->create_experiment(['strategy' => 'fastest',
            'definition' => ['budgets' => ['global' => ['minitems' => 1, 'maxitems' => 100]]]]);
        $run = $generator->create_run(['experimentid' => $experiment->id]);
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_FINISHED, ['id' => $run->id]);

        // A real scale map — three categories of four subscales — and people
        // whose profiles name them. Without it the subscale export produces
        // nothing and a benchmark of it measures nothing.
        $scales = [];
        foreach ([1, 2, 3] as $category) {
            foreach ([1, 2, 3, 4] as $subscale) {
                $catscaleid = 1000 + $category * 10 + $subscale;
                $DB->insert_record('local_catquizlab_scalemap', (object) [
                    'runid' => $run->id, 'level' => \local_catquizlab\local\scale_provisioner::LEVEL_SUBSCALE,
                    'catscaleid' => $catscaleid, 'parentcatscaleid' => 1000 + $category,
                    'contextid' => 1, 'nodekey' => 'c' . $category . 's' . $subscale, 'generation' => 1,
                    'categoryindex' => $category, 'subscaleindex' => $subscale, 'timecreated' => time(),
                ]);
                $scales[$catscaleid] = [$category, $subscale];
            }
        }

        $profile = ['global' => 0.1, 'categories' => []];
        foreach ([1, 2, 3] as $category) {
            $subscales = [];
            foreach ([1, 2, 3, 4] as $subscale) {
                $subscales[] = ['index' => $subscale, 'theta' => 0.1 * $subscale];
            }
            $profile['categories'][] = ['index' => $category, 'subscales' => $subscales];
        }

        $persons = [];
        for ($i = 0; $i < 50; $i++) {
            $person = $generator->create_person(['runid' => $run->id]);
            $DB->set_field('local_catquizlab_person', 'profilejson', json_encode($profile), ['id' => $person->id]);
            $persons[] = (int) $person->id;
        }
        $scaleabilities = array_fill_keys(array_keys($scales), 0.1);
        // Each scale's standard error, as the engine stores it: the run's rules ask for one (#112).
        $scaleses = array_fill_keys(array_keys($scales), 0.4);
        // The pool: questions 1 to 85 spread over the twelve subscales, so that
        // validity per scale is measured as for a real sitting (#112).
        $leaves = array_keys($scales);
        $items = [];
        for ($q = 1; $q <= 85; $q++) {
            $items[] = (object) ['runid' => $run->id, 'questionid' => $q, 'assignedcatscaleid' => $leaves[$q % 12],
                'truecatscaleid' => $leaves[$q % 12], 'itemname' => 'q' . $q, 'timecreated' => time()];
        }
        $DB->insert_records('local_catquizlab_item', $items);

        // Sittings of thirty-five items and twelve subscales each: the item
        // and subscale levels multiply by those, which is where memory went.
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $items = range(1 + ($i % 50), 35 + ($i % 50));
            $rows[] = (object) [
                'runid' => $run->id, 'personid' => $persons[$i % 50],
                'status' => attempt_scheduler::STATUS_COLLECTED, 'tries' => 1,
                'runtimems' => 4000 + $i % 900, 'timecreated' => time(), 'timemodified' => time(),
                'tracejson' => json_encode([
                    'finaltheta' => sin($i), 'finalse' => 0.3 + ($i % 7) / 100, 'finalsesource' => 'engine-root', 'items' => $items,
                    'responses' => array_combine($items, array_map(
                        static fn(int $q): float => (float) (intdiv($q, 12) % 2),
                        $items
                    )),
                    'nitems' => 35, 'steps' => 35, 'stopreason' => 'se',
                    'scaleabilities' => $scaleabilities,
                    'scalestandarderrors' => $scaleses, 'scalesesource' => array_fill_keys(array_keys($scaleses), 'engine-scale'),
                ]),
            ];
            if (count($rows) === 2500) {
                $DB->insert_records('local_catquizlab_attempt', $rows);
                $rows = [];
            }
        }
        if ($rows) {
            $DB->insert_records('local_catquizlab_attempt', $rows);
        }
        // D2 (#185 AK02): the planner's statistics of the tables just seeded brought up to date before measuring, on
        // PostgreSQL. Tens of thousands of rows inserted a moment ago are rows the planner has not seen: on the GitHub
        // runners every one of the ~600 queries of the larger size took ~25 ms instead of ~2 ms (database 18 of 22 s
        // for the global tab, every other step alike, PHP unchanged; 5.2, 5.3 and 4.5 on PostgreSQL, 0.7.94 and
        // 0.7.95), while MariaDB keeps its statistics up to date by itself. On an installation autovacuum analyses a
        // table after such an insert within a minute; the test measures right after it. So the statistics are brought
        // up to date as autovacuum would, by default; CATQUIZLAB_D2_ANALYZE=0 measures without, for the A/B. Nothing
        // of the test's limits or steps changes with it.
        if (getenv('CATQUIZLAB_D2_ANALYZE') !== '0' && $DB->get_dbfamily() === 'postgres') {
            foreach (['local_catquizlab_attempt', 'local_catquizlab_item', 'local_catquizlab_run'] as $table) {
                $DB->execute('ANALYZE {' . $table . '}');
            }
            fwrite(STDERR, "  benchmark  (statistics of the seeded tables brought up to date: ANALYZE)\n");
        }

        $PAGE->set_url('/local/catquizlab/results.php');
        $filter = ['experimentid' => (int) $run->experimentid];

        $steps = [
            // What the page renders before the tab (#147): the filter bar and the analysis basis. They were never
            // measured here, and on a live installation the page ran out of memory right after the tabs.
            'filter bar' => function () use ($filter): void {
                (new \local_catquizlab\output\results_page(new results_query($filter), 'overview', $filter))
                    ->render_filter_bar();
            },
            'analysis basis' => function () use ($filter): void {
                (new \local_catquizlab\output\results_page(new results_query($filter), 'overview', $filter))
                    ->render_provenance((int) $filter['experimentid']);
            },
            'all experiments' => function (): void {
                $page = new \local_catquizlab\output\results_page(new results_query([]), 'overview', []);
                $page->render_filter_bar();
                $page->render_provenance(0);
            },
            'overview' => function () use ($filter): void {
                (new \local_catquizlab\output\results_page(new results_query($filter), 'overview', $filter))->render_tab();
            },
            'raw data' => function () use ($filter): void {
                (new \local_catquizlab\output\results_page(new results_query($filter), 'rawdata', $filter))->render_tab();
            },
            'export sizes' => function () use ($filter): void {
                results_export::row_count(new results_query($filter), results_export::LEVEL_ITEM);
            },
            'subscale sizes' => function () use ($filter): void {
                $count = results_export::row_count(new results_query($filter), results_export::LEVEL_SUBSCALE);
                // Twelve subscales per sitting, all of them in the map.
                $this->assertGreaterThan(0, $count, 'the subscale level produced no rows');
            },
            'subscale csv' => function () use ($filter, $n): void {
                // Lines counted as they pass, then discarded: the export must
                // actually produce subscale rows. Since 0.6.79 it had silently
                // produced none, because the rows lacked profile and trace.
                $lines = 0;
                ob_start(static function (string $chunk) use (&$lines): string {
                    $lines += substr_count($chunk, "\n");
                    return '';
                }, 8192);
                results_export::stream(new results_query($filter), results_export::LEVEL_SUBSCALE, 'csv');
                ob_end_clean();
                $this->assertSame(12 * $n + 1, $lines, 'twelve subscale rows per sitting and a header');
            },
            // The paths added since 0.7.7 (#99): the export tab with its
            // estimate of TI@n, the step export, and the tabs with the new plots.
            'export tab' => function () use ($filter): void {
                (new \local_catquizlab\output\results_page(new results_query($filter), 'export', $filter))->render_tab();
            },
            'step csv' => function () use ($filter, $n): void {
                $lines = 0;
                ob_start(static function (string $chunk) use (&$lines): string {
                    $lines += substr_count($chunk, "\n");
                    return '';
                }, 8192);
                results_export::stream(new results_query($filter), results_export::LEVEL_STEP, 'csv');
                ob_end_clean();
                $this->assertSame(35 * $n + 1, $lines, 'thirty-five step rows per sitting and a header');
            },
            'global tab' => function () use ($filter): void {
                (new \local_catquizlab\output\results_page(new results_query($filter), 'global', $filter))->render_tab();
            },
            'test flow tab' => function () use ($filter): void {
                (new \local_catquizlab\output\results_page(new results_query($filter), 'testflow', $filter))->render_tab();
            },
            // JSON, the one export #99 asked to be streamed that was not
            // measured: kept only as a running count and a hash, then checked
            // to be one valid document with every row.
            'json download' => function () use ($filter, $n): void {
                $size = 0;
                $hash = hash_init('sha1');
                $head = '';
                $tail = '';
                ob_start(static function (string $chunk) use (&$size, $hash, &$head, &$tail): string {
                    $size += strlen($chunk);
                    hash_update($hash, $chunk);
                    $head = $head === '' ? substr($chunk, 0, 200) : $head;
                    $tail = substr($tail . $chunk, -4000);
                    return '';
                }, 8192);
                results_export::stream(new results_query($filter), results_export::LEVEL_ATTEMPT, 'json');
                ob_end_clean();
                // The metadata last since 0.7.31, counted in the pass that wrote
                // the rows instead of a pass of its own beforehand.
                $this->assertStringStartsWith('{"columns":', $head);
                $this->assertStringEndsWith('}}', $tail);
                $this->assertStringContainsString('"attempts":' . $n . ',', $tail, 'the provenance counts every sitting');
                $this->assertGreaterThan($n * 100, $size, 'every sitting written');
            },
            'subscale json' => function () use ($filter, $n): void {
                $rows = 0;
                ob_start(static function (string $chunk) use (&$rows): string {
                    $rows += substr_count($chunk, '{"attemptid":');
                    return '';
                }, 8192);
                results_export::stream(new results_query($filter), results_export::LEVEL_SUBSCALE, 'json');
                ob_end_clean();
                $this->assertSame(12 * $n, $rows, 'twelve subscale rows per sitting');
            },
            'csv download' => function () use ($filter): void {
                // Discarded as it is written, as a browser would take it.
                ob_start(static fn(string $chunk): string => '', 8192);
                results_export::stream(new results_query($filter), results_export::LEVEL_ATTEMPT, 'csv');
                ob_end_clean();
            },
        ];

        foreach ($steps as $label => $step) {
            gc_collect_cycles();
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $queries = $DB->perf_get_queries();
            $dbtime = $DB->perf_get_queries_time();
            $started = microtime(true);

            $step();

            $used = (memory_get_peak_usage() - $before) / 1048576;
            $took = microtime(true) - $started;
            // Where the time went (#185 AK02, D2): the database's share as Moodle's driver times its statements (from
            // sending to the answer; rows fetched later from a recordset count with the fetch), the rest is PHP.
            $dbtook = $DB->perf_get_queries_time() - $dbtime;

            // The measurements themselves, not only "below the bound".
            fwrite(STDERR, sprintf(
                "  benchmark %6d sittings  %-15s %6.1f MB  %5.1f s  db %5.1f s  php %5.1f s  %5d queries\n",
                $n,
                $label,
                $used,
                $took,
                $dbtook,
                $took - $dbtook,
                $DB->perf_get_queries() - $queries
            ));
            $this->assertLessThan($megabytes, $used, sprintf('%s on %d sittings used %.1f MB', $label, $n, $used));
            $this->assertLessThan($seconds, $took, sprintf('%s on %d sittings took %.1f s', $label, $n, $took));

            // Growth: against the smaller size, where it was measured and long
            // enough (1 s) for the ratio to mean something.
            if (self::$smallern === 0 || self::$smallern === $n) {
                self::$smaller[$label] = $took;
            } else if ($n > self::$smallern && (self::$smaller[$label] ?? 0) >= 1.0) {
                $linear = $n / self::$smallern;
                $ratio = $took / self::$smaller[$label];
                $this->assertLessThan(
                    3.0 * $linear,
                    $ratio,
                    sprintf(
                        '%s grows faster than the sittings: %.1f s for %d, %.1f s for %d (factor %.1f, linear %.1f)',
                        $label,
                        self::$smaller[$label],
                        self::$smallern,
                        $took,
                        $n,
                        $ratio,
                        $linear
                    )
                );
            }
        }
        if (self::$smallern === 0) {
            self::$smallern = $n;
        }
    }
}
