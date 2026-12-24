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

/**
 * What the views cost on controlled, identical fixtures (#199 DoD01, re-audit 2026122200): queries, rows-reading
 * calls, wall time and peak memory of the progress and results paths, cold and warm, for one experiment of R runs
 * and S stored sittings (default 1/1000, 10/10000, 100/50000).
 *
 * Seeds straight into the tables — runs with their manifest's definition, a pool of 12 items on four subscales, one
 * person and one collected sitting with its trace and digest per sitting, the execution history — no course, no
 * engine, no browser. Seeding is the same on every installation and every build (--seed=N fixes the figures), so two
 * builds compare on the same data: --seed-only keeps the fixtures and prints their experiments, --measure=E,F
 * measures existing ones. Nothing is changed by the measurement itself (a view writes nothing, request_mode).
 *
 * Usage: php local/catquizlab/cli/bench_ui.php [--sizes=1:1000,10:10000,100:50000] [--seed-only] [--measure=E,...]
 *        [--json=FILE] [--keep]
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\registry;
use local_catquizlab\local\results_query;
use local_catquizlab\local\scale_provisioner;

[$options] = cli_get_params(['sizes' => '1:1000,10:10000,100:50000', 'seed-only' => false, 'measure' => '',
    'json' => '', 'keep' => false]);
\local_catquizlab\local\cli_admin::login();

/**
 * Seed one experiment of $runs runs and $sittings collected sittings in all.
 *
 * @param int $runs Runs.
 * @param int $sittings Sittings in all.
 * @return int The experiment.
 */
function benchui_seed(int $runs, int $sittings): int {
    global $DB;

    $now = time() - 3600;
    $definition = \local_catquizlab\local\experiment_definition::example_baseline();
    $definition['name'] = 'Bench UI ' . $runs . '/' . $sittings;
    $experimentid = (int) \local_catquizlab\local\experiment_service::save($definition)['id'];
    $normalised = \local_catquizlab\local\experiment_definition::from_json((string) $DB->get_field(
        'local_catquizlab_experiment',
        'configjson',
        ['id' => $experimentid]
    ))->get_normalised();
    $perrun = intdiv($sittings, $runs);
    for ($r = 0; $r < $runs; $r++) {
        $strategy = ['classic', 'fastest', 'lowestsub', 'allsubs'][$r % 4];
        $runid = (int) $DB->insert_record('local_catquizlab_run', (object) ['experimentid' => $experimentid,
            'cellkey' => $strategy . '-' . $r, 'seed' => 4711, 'replication' => 1 + intdiv($r, 4),
            'status' => registry::STATUS_FINISHED, 'manifestjson' => json_encode(['config' => ['definition' =>
                array_merge($normalised, ['strategy' => $strategy]), 'strategy' => ['key' => $strategy]]]),
            'usermodified' => 0, 'timecreated' => $now, 'timemodified' => $now]);
        $root = $runid * 100;
        $maps = [(object) ['runid' => $runid, 'level' => scale_provisioner::LEVEL_ROOT, 'catscaleid' => $root,
            'parentcatscaleid' => 0, 'contextid' => 1, 'nodekey' => 'root', 'generation' => 1,
            'categoryindex' => null, 'subscaleindex' => null, 'timecreated' => $now]];
        $items = [];
        foreach ([1, 2] as $c) {
            foreach ([1, 2] as $s) {
                $scale = $root + $c * 10 + $s;
                $maps[] = (object) ['runid' => $runid, 'level' => scale_provisioner::LEVEL_SUBSCALE, 'catscaleid' => $scale,
                    'parentcatscaleid' => $root, 'contextid' => 1, 'nodekey' => "c{$c}s{$s}", 'generation' => 1,
                    'categoryindex' => $c, 'subscaleindex' => $s, 'timecreated' => $now];
                for ($n = 1; $n <= 3; $n++) {
                    $key = "r1:2pl:c{$c}:s{$s}:i{$n}";
                    $items[] = (object) ['runid' => $runid, 'questionid' => $scale * 10 + $n, 'itemkey' => $key,
                        'contentfp' => hash('sha256', 'c' . $key), 'fingerprint' => hash('sha256', 'f' . $key),
                        'model' => '2pl', 'truedifficulty' => 0.1 * $n, 'discrimination' => 1.2, 'guessing' => 0,
                        'truecategory' => $c, 'truesubscale' => $s, 'assignedcatscaleid' => $scale,
                        'truecatscaleid' => $scale, 'itemname' => $key, 'timecreated' => $now];
                }
            }
        }
        $DB->insert_records('local_catquizlab_scalemap', $maps);
        $DB->insert_records('local_catquizlab_item', $items);
        for ($done = 0; $done < $perrun; $done += 1000) {
            $people = [];
            for ($i = $done; $i < min($perrun, $done + 1000); $i++) {
                $people[] = (object) ['runid' => $runid, 'stratum' => 'conforming', 'abilityglobal' => ($i % 7) / 7 - 0.5,
                    'twinid' => sprintf('r%03d-t%05d', 1 + intdiv($r, 4), $i + 1), 'twinindex' => $i + 1,
                    'profilejson' => json_encode(['global' => ($i % 7) / 7 - 0.5, 'categories' => []]),
                    'timecreated' => $now];
            }
            $DB->insert_records('local_catquizlab_person', $people);
        }
        $persons = $DB->get_fieldset_select('local_catquizlab_person', 'id', 'runid = ? ORDER BY id', [$runid]);
        foreach (array_chunk($persons, 1000) as $chunk) {
            $attempts = [];
            foreach ($chunk as $k => $personid) {
                $scales = [];
                foreach ([11, 12, 21, 22] as $s) {
                    $scales[$root + $s] = round(0.1 * (($personid + $s) % 9) - 0.4, 4);
                }
                $trace = ['finaltheta' => 0.05 * ($personid % 13) - 0.3, 'finalse' => 0.35, 'finalsesource' => 'engine-root',
                    'items' => array_column($items, 'questionid'), 'responses' => array_fill_keys(
                        array_column($items, 'questionid'),
                        1.0
                    ), 'nitems' => count($items), 'stopreason' => 'se', 'scaleabilities' => $scales,
                    'scalestandarderrors' => array_fill_keys(array_keys($scales), 0.4)];
                $json = (string) json_encode($trace);
                $attempts[] = (object) (['runid' => $runid, 'personid' => $personid,
                    'status' => attempt_scheduler::STATUS_COLLECTED, 'tries' => 1, 'runtimems' => 30000, 'nextruntime' => 0,
                    'tracejson' => $json, 'tracebytes' => strlen($json), 'timecreated' => $now, 'timemodified' => $now]
                    + \local_catquizlab\local\trace_digest::fields($json));
            }
            $DB->insert_records('local_catquizlab_attempt', $attempts);
        }
        $logs = [];
        foreach ($DB->get_recordset('local_catquizlab_attempt', ['runid' => $runid], '', 'id') as $a) {
            $logs[] = (object) ['attemptid' => $a->id, 'runid' => $runid, 'tryno' => 1, 'outcome' => attempt_history::STARTED,
                'runtimems' => null, 'timecreated' => $now];
            $logs[] = (object) ['attemptid' => $a->id, 'runid' => $runid, 'tryno' => 1,
                'outcome' => attempt_history::COLLECTED, 'runtimems' => 30000, 'timecreated' => $now + 30];
            if (count($logs) >= 2000) {
                $DB->insert_records('local_catquizlab_attemptlog', $logs);
                $logs = [];
            }
        }
        if ($logs !== []) {
            $DB->insert_records('local_catquizlab_attemptlog', $logs);
        }
    }

    return $experimentid;
}

/**
 * Queries, seconds and peak memory of one call.
 *
 * @param callable $fn The call.
 * @return array{queries: int, writes: int, seconds: float, mb: float}
 */
function benchui_measure(callable $fn): array {
    global $DB;

    \local_catquizlab\local\question_progress::reset_caches();
    gc_collect_cycles();
    $reads = $DB->perf_get_reads();
    $writes = $DB->perf_get_writes();
    $memory = memory_get_usage();
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
    $start = microtime(true);
    $fn();

    return ['queries' => $DB->perf_get_reads() - $reads, 'writes' => $DB->perf_get_writes() - $writes,
        'seconds' => round(microtime(true) - $start, 3), 'mb' => round((memory_get_peak_usage() - $memory) / 1048576, 1)];
}

$experiments = [];
if ((string) $options['measure'] !== '') {
    $experiments = array_map('intval', explode(',', (string) $options['measure']));
} else {
    foreach (explode(',', (string) $options['sizes']) as $size) {
        [$runs, $sittings] = array_map('intval', explode(':', $size));
        $started = microtime(true);
        $experiments[] = benchui_seed(max(1, $runs), max($runs, $sittings));
        cli_writeln(sprintf(
            'seeded %d runs / %d sittings in %.1f s: experiment %d',
            $runs,
            $sittings,
            microtime(true) - $started,
            end($experiments)
        ));
    }
}
if (!empty($options['seed-only'])) {
    cli_writeln('BENCH_UI_EXPERIMENTS=' . implode(',', $experiments));
    exit(0);
}

$paths = [
    'progress snapshot' => static fn(int $e): mixed => \local_catquizlab\local\live_progress::snapshot($e),
    'progress overview' => static fn(int $e): mixed => \local_catquizlab\local\progress_overview::build(0),
    'live poll' => static fn(int $e): mixed => \local_catquizlab\external\live_status::execute($e, 0),
    'population plan' => static fn(int $e): mixed => \local_catquizlab\local\population_plan::actual($e),
    'results funnel' => static fn(int $e): mixed => \local_catquizlab\local\analysis_population::funnel(
        new results_query(['experimentid' => $e])
    ),
    'results overview' => static fn(int $e): mixed => (new results_query(['experimentid' => $e]))->overview(),
];
// Measured as a view (a GET, the live poll): what a person's page costs, writing nothing (request_mode).
\local_catquizlab\local\request_mode::view();
$out = [];
cli_writeln(sprintf('%-11s %-18s %-5s %8s %7s %9s %8s', 'experiment', 'path', 'pass', 'queries', 'writes', 'seconds', 'MB'));
foreach ($experiments as $e) {
    $runs = $DB->count_records('local_catquizlab_run', ['experimentid' => $e]);
    $sittings = (int) $DB->count_records_sql('SELECT COUNT(1) FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r
        ON r.id = a.runid WHERE r.experimentid = ?', [$e]);
    foreach ($paths as $name => $path) {
        foreach (['cold', 'warm'] as $pass) {
            if ($pass === 'cold') {
                \local_catquizlab\local\classic_reference::reset_caches();
                cache_helper::purge_all();
            }
            $m = benchui_measure(static fn() => $path($e));
            $out[] = ['experiment' => $e, 'runs' => $runs, 'sittings' => $sittings, 'path' => $name, 'pass' => $pass] + $m;
            cli_writeln(sprintf(
                '%-11s %-18s %-5s %8d %7d %9.3f %8.1f',
                "$runs/$sittings",
                $name,
                $pass,
                $m['queries'],
                $m['writes'],
                $m['seconds'],
                $m['mb']
            ));
        }
    }
}
if ((string) $options['json'] !== '') {
    file_put_contents((string) $options['json'], json_encode(
        ['db' => $DB->get_dbfamily(), 'rows' => $out],
        JSON_PRETTY_PRINT
    ) . "\n");
}
if (empty($options['keep']) && (string) $options['measure'] === '' && empty($options['seed-only'])) {
    foreach ($experiments as $e) {
        \local_catquizlab\local\purger::delete_experiment($e);
    }
}
