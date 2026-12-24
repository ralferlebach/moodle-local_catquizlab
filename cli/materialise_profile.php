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
 * Set runs up serially or in parallel, as real processes, and profile their materialisation (#186 AK04, DoD02/DoD03).
 *
 * CLARA 02.12.2026, stress test 2: six runs of 111 scales and 2500 items set up at once; five failed in materialisation
 * ("engine-item-not-visible") with 86,000–89,000 queries each, the last to finish passed. PHPUnit runs in one process
 * and cannot show what processes do to each other; this script starts one PHP process per run, holds them at a barrier
 * and lets them set their runs up at the same instant (--mode=parallel), or one after the other (--mode=serial). Each
 * process reports its setup's outcome, the materialisation's counters and diagnosis (scale, context, root, revision,
 * expected and delivered items, the engine's exception), and the queries and seconds of every stage, from the run's
 * own log.
 *
 *     php local/catquizlab/cli/materialise_profile.php --runs=6 --mode=parallel [--categories=10 --subcategories=10
 *         --items=25] [--persons=2] [--out=/path/profile.json] [--keep]
 *
 * The experiment is deleted afterwards (deep, as the interface deletes) unless --keep. Exit 0 when every setup passed,
 * 3 otherwise; 1 for a site that cannot set runs up.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\environment;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_orchestrator;

[$options] = cli_get_params([
    'help' => false, 'runs' => 6, 'mode' => 'parallel', 'categories' => 10, 'subcategories' => 10, 'items' => 25,
    'persons' => 2, 'out' => '', 'keep' => false, 'child' => false, 'runid' => 0, 'at' => 0,
    'invalidation' => 'scoped', 'order' => 'forward', 'stagger' => 0,
], ['h' => 'help']);
if ($options['help']) {
    cli_writeln('Profile the setup of runs, serially or in parallel processes (#186). See the file header.');
    exit(0);
}
\local_catquizlab\local\cli_admin::login();

if ($options['child']) {
    // One run's setup, from the barrier on, and what it cost.
    $runid = (int) $options['runid'];
    // The A/B of #186 DoD03: 0.7.93's invalidation with today's diagnosis around it.
    \local_catquizlab\local\cat_item_provisioner::$legacyinvalidation = $options['invalidation'] === 'legacy';
    while (microtime(true) < (float) $options['at']) {
        usleep(2000);
    }
    $start = microtime(true);
    $queries = (int) $DB->perf_get_queries();
    try {
        $result = run_orchestrator::setup($runid);
    } catch (\Throwable $e) {
        $result = ['ok' => false, 'reason' => 'exception: ' . get_class($e) . ': ' . $e->getMessage(), 'stages' => []];
    }
    $end = microtime(true);
    $materialise = $result['stages'][run_orchestrator::STAGE_MATERIALISE] ?? [];
    $steps = [];
    foreach (
        $DB->get_records_select(
            'local_catquizlab_runlog',
            "runid = ? AND event IN ('stage_completed', 'stage_failed')",
            [$runid],
            'id ASC',
            'id, event, stage, dbqueries, duration'
        ) as $row
    ) {
        $steps[] = ['stage' => (string) $row->stage, 'event' => (string) $row->event, 'queries' => (int) $row->dbqueries,
            'seconds' => (float) $row->duration];
    }
    echo json_encode([
        'runid' => $runid, 'pid' => getmypid(), 'start' => $start, 'end' => $end, 'seconds' => round($end - $start, 3),
        'queries' => (int) $DB->perf_get_queries() - $queries, 'ok' => !empty($result['ok']),
        'peakmemory' => memory_get_peak_usage(true), 'invalidation' => (string) $options['invalidation'],
        'reason' => (string) ($result['reason'] ?? ''), 'failedstage' => $result['failedstage'] ?? null,
        'transient' => !empty($result['transient']),
        'materialise' => array_intersect_key((array) $materialise, array_flip(['planned', 'questionscreated',
            'itemsregistered', 'parametersregistered', 'enginevisible', 'faileditems', 'reason', 'reused'])),
        'diagnostics' => array_slice((array) ($materialise['diagnostics'] ?? []), 0, 10),
        'diagnosticscount' => count((array) ($materialise['diagnostics'] ?? [])),
        'errors' => array_slice((array) ($materialise['errors'] ?? []), 0, 3),
        'steps' => $steps,
    ], JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

if (!environment::engine_available() || !environment::adaptivequiz_available()) {
    cli_problem('Needs local_catquiz and mod_adaptivequiz.');
    exit(1);
}
// The experiment course, as the setup wizard makes it: a run's items go into its experiment's question category in
// that course. On a fresh site (the acceptance job of #186 on GitHub, 03.12.2026) there was none, every
// materialisation returned nothing ("stage-returned-no-result") — locally the development site had it already.
if (\local_catquizlab\local\experiment_container::ensure_course() <= 0) {
    cli_problem('The experiment course could not be created.');
    exit(1);
}
$mode = $options['mode'] === 'serial' ? 'serial' : 'parallel';
$strategies = ['classic', 'fastest', 'allsubs', 'highestsub', 'lowestsub', 'relsubs'];
$count = max(1, min(12, (int) $options['runs']));
$definition = experiment_definition::example_baseline();
$definition['name'] = 'materialise_profile ' . $mode . ' ' . date('Y-m-d H:i:s');
$definition['persons']['count'] = max(1, (int) $options['persons']);
$definition['pool']['scales'] = ['categories' => (int) $options['categories'],
    'subcategories' => (int) $options['subcategories'], 'itemspersubscale' => (int) $options['items']];
// A budget every strategy can meet with this tree: "all subscales" asks each subscale's minimum within the global maximum.
$subscales = max(1, (int) $options['categories'] * (int) $options['subcategories']);
$maxitems = (int) ($definition['budgets']['global']['maxitems'] ?? 250);
$definition['budgets']['subscale']['minitems'] = max(1, min(
    (int) ($definition['budgets']['subscale']['minitems'] ?? 3),
    intdiv($maxitems, $subscales)
));
$definition['sweep']['factors']['strategy'] = array_slice(array_merge($strategies, $strategies), 0, $count);
$definition['replications'] = 1;
$saved = experiment_service::save($definition);
$experimentid = (int) $saved['id'];
$runs = array_map('intval', experiment_service::create_sweep($experimentid)['runs']);
// Scheduled as a start leaves them, without the setup task a start queues: the setups are this script's, and a cron
// running meanwhile must not take one of them.
foreach ($runs as $runid) {
    run_lifecycle::set_status($runid, \local_catquizlab\local\registry::STATUS_SCHEDULED, 'materialise_profile');
}
// The setups are this script's; the tasks start() queued are not run by a cron meanwhile.
$DB->delete_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run']);

$scales = 1 + (int) $options['categories'] * (1 + (int) $options['subcategories']);
$items = (int) $options['categories'] * (int) $options['subcategories'] * (int) $options['items'];
cli_writeln("experiment {$experimentid}: " . count($runs) . " run(s), {$scales} scales, {$items} items each, mode {$mode}");

$launch = static function (int $runid, float $at) use ($options): array {
    $handle = proc_open(
        [PHP_BINARY, __FILE__, '--child', '--runid=' . $runid, '--at=' . sprintf('%.3f', $at),
            '--invalidation=' . ($options['invalidation'] === 'legacy' ? 'legacy' : 'scoped')],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );

    return [$handle, $pipes];
};
$collect = static function (array $process): array {
    [$handle, $pipes] = $process;
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($handle);
    $lines = array_values(array_filter(explode("\n", trim((string) $out)), static fn(string $l): bool => str_starts_with($l, '{')));
    $report = $lines === [] ? ['ok' => false, 'reason' => 'no report'] : (json_decode(end($lines), true) ?: []);

    return $report + ['exit' => $code, 'stderr' => \core_text::substr(trim((string) $err), 0, 2000)];
};

$reports = [];
$t0 = microtime(true);
// The order the runs start in (#186 DoD03: the strategy is no cause; the order is varied): forward, reverse, or rotated
// by N; with --stagger=ms each starts that much after the one before, otherwise all at one barrier.
$ordered = $runs;
if ($options['order'] === 'reverse') {
    $ordered = array_reverse($runs);
} else if (preg_match('/^rotate(\d+)$/', (string) $options['order'], $m)) {
    $k = (int) $m[1] % count($runs);
    $ordered = array_merge(array_slice($runs, $k), array_slice($runs, 0, $k));
}
cli_writeln('order: ' . implode(', ', $ordered) . '; invalidation: ' . $options['invalidation']);
if ($mode === 'parallel') {
    // One barrier for all (or staggered from it).
    $at = microtime(true) + 3.0;
    $processes = [];
    foreach (array_values($ordered) as $i => $runid) {
        $processes[] = $launch($runid, $at + $i * (int) $options['stagger'] / 1000);
    }
    foreach ($processes as $process) {
        $reports[] = $collect($process);
    }
} else {
    foreach ($ordered as $runid) {
        $reports[] = $collect($launch($runid, 0.0));
    }
}
$wall = round(microtime(true) - $t0, 3);
foreach ($reports as $report) {
    // The state the task would give it.
    run_lifecycle::provisioned((int) $report['runid'], !empty($report['ok']), (string) ($report['reason'] ?? ''));
}

$out = ['experimentid' => $experimentid, 'mode' => $mode, 'order' => $ordered, 'invalidation' => $options['invalidation'],
    'stagger' => (int) $options['stagger'], 'runs' => count($runs), 'scales' => $scales, 'items' => $items,
    'wallseconds' => $wall, 'engine' => (string) get_config('local_catquiz', 'version'),
    'lab' => (string) get_config('local_catquizlab', 'version'), 'reports' => $reports];
$failed = 0;
foreach ($reports as $r) {
    $failed += empty($r['ok']) ? 1 : 0;
    $m = $r['materialise'] ?? [];
    $mat = array_values(array_filter((array) ($r['steps'] ?? []), static fn(array $s): bool => $s['stage'] === 'materialise'));
    $first = $r['diagnostics'][0] ?? null;
    $lastmat = end($mat);
    cli_writeln(sprintf(
        '  run %d: %s %s | %.1f s, %d queries | materialise %s queries, %s s | planned %s visible %s%s',
        $r['runid'] ?? 0,
        !empty($r['ok']) ? 'PASS' : 'FAIL',
        $r['reason'] ?? '',
        $r['seconds'] ?? 0,
        $r['queries'] ?? 0,
        $lastmat !== false ? $lastmat['queries'] : '-',
        $lastmat !== false ? round((float) $lastmat['seconds'], 1) : '-',
        $m['planned'] ?? '-',
        $m['enginevisible'] ?? '-',
        is_array($first) ? sprintf(
            ' | first diagnosis: scale %d ctx %d root %d rev %s expected %d delivered %d %s tries %d',
            $first['catscaleid'],
            $first['contextid'],
            $first['root'],
            $first['revision'],
            $first['expected'],
            $first['delivered'],
            $first['errorcode'] !== '' ? $first['errorcode'] : ($first['ok'] ? 'answered' : 'error'),
            $first['tries']
        ) : ''
    ));
}
cli_writeln("wall {$wall} s; " . ($failed === 0 ? 'PASS' : "FAIL ({$failed} of " . count($reports) . ')'));
if ((string) $options['out'] !== '') {
    file_put_contents((string) $options['out'], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}
if (empty($options['keep'])) {
    $counts = \local_catquizlab\local\purger::delete_experiment($experimentid, true, true);
    cli_writeln("experiment {$experimentid} deleted: " . json_encode($counts));
}
exit($failed === 0 ? 0 : 3);
