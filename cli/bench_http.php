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
 * What the pages cost a reader, over HTTP (#199 AK01/DoD01): time to the first byte and whole answer, PHP time and peak
 * memory, every statement by fingerprint with its calls, rows and time, the bytes of traces read, the size of the answer,
 * the snapshots used, and the live poll under several readers at once. What the two databases count beside that has the
 * name of what it is: rows examined (MariaDB), bytes of the blocks touched (PostgreSQL).
 *
 * On the fixtures of cli/bench_ui.php (--seed-only), so that builds compare on the same data. Three states of every page:
 *   cold      Moodle's caches purged before each request, no snapshot;
 *   warm      caches filled, no snapshot: what a page costs while its experiment is played or before the build;
 *   snapshot  caches filled, the snapshots of the finished experiments built;
 *   mixed     the same with the last run of every experiment of several set to playing: what has ended is stored, the
 *             rest is read live. The runs are set back afterwards.
 * What the web server is asked is measured by itself: its PHP must load cli/bench_http_prepend.php (auto_prepend_file)
 * with CATQUIZLAB_BENCH_LOG set, which is for a benchmark's own server only. Statement statistics: pg_stat_statements or
 * MariaDB's performance_schema, where they are there. No personal data, no parameters and no tokens are written: the
 * statements are the servers' normalised ones.
 *
 * Usage: php local/catquizlab/cli/bench_http.php --experiments=E[,...] --log=FILE [--repeat=20] [--cold=3]
 *        [--states=cold,warm,snapshot,mixed] [--polls=1,5,20] [--pages=REGEX] [--json=FILE]
 *        [--filter=QUERY] a selection for the results pages, e.g. validity=all: the synthetic fixtures hold sittings no rule
 *        calls valid, and a page of valid ones then has nothing to evaluate.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\acceptance_client;
use local_catquizlab\local\registry;
use local_catquizlab\local\sql_statistics;

[$options] = cli_get_params(['experiments' => '', 'log' => '', 'repeat' => 20, 'cold' => 3,
    'states' => 'cold,warm,snapshot', 'polls' => '1,5,20', 'pages' => '', 'filter' => '', 'json' => '',
    'help' => false], ['h' => 'help']);
$experiments = array_values(array_filter(array_map('intval', explode(',', (string) $options['experiments']))));
$log = (string) $options['log'];
if ($options['help'] || $experiments === [] || $log === '') {
    cli_writeln('php cli/bench_http.php --experiments=E[,...] --log=FILE [--repeat=20] [--cold=3] '
        . '[--states=cold,warm,snapshot,mixed] [--polls=1,5,20] [--pages=REGEX] [--filter=QUERY] [--json=FILE]');
    exit($options['help'] ? 0 : 2);
}
\local_catquizlab\local\cli_admin::login();

/**
 * Median and p95.
 *
 * @param float[] $values Values.
 * @return array{p50: float, p95: float}
 */
function benchhttp_quantiles(array $values): array {
    sort($values);
    $at = static fn(float $q): float => round((float) $values[(int) max(0, ceil($q * count($values)) - 1)], 1);

    return $values === [] ? ['p50' => 0.0, 'p95' => 0.0] : ['p50' => $at(0.5), 'p95' => $at(0.95)];
}

// The runs a "mixed" state set to playing, with the status they had.
$played = new \ArrayObject();
$back = static function () use ($played): void {
    foreach ($played->exchangeArray([]) as [$runid, $status]) {
        \local_catquizlab\local\run_lifecycle::set_status($runid, $status, 'benchmark: set back');
    }
};
\core_shutdown_manager::register_function($back);

[$user, $password] = acceptance_client::temporary_user('bench', false);
$admins = (string) $CFG->siteadmins;
set_config('siteadmins', $admins . ',' . $user->id);
$out = ['db' => $DB->get_dbfamily(), 'server' => $DB->get_server_info()['version'] ?? '',
    'build' => get_config('local_catquizlab', 'version'), 'repeat' => (int) $options['repeat'],
    'filter' => (string) $options['filter'], 'rows' => [], 'polls' => [], 'statements' => []];
try {
    $client = new acceptance_client($user->username, $password, false);
    $sesskey = $client->sesskey();
    $base = $CFG->wwwroot . '/local/catquizlab/';
    $service = $CFG->wwwroot . '/lib/ajax/service.php?sesskey=' . $sesskey;
    $call = static fn(string $name, array $args): array => [$service, (string) json_encode([['index' => 0,
        'methodname' => $name, 'args' => $args]])];
    $pages = ['setup' => ['index.php?tab=setup'], 'settings' => ['index.php?tab=settings'],
        'library' => ['index.php?tab=experiments'], 'new experiment' => ['experiment.php'],
        'progress, all experiments' => ['runs.php'], 'results, start' => ['results.php'], 'logs' => ['logs.php'],
        'operations' => ['operations.php'],
        'poll, all experiments' => $call('local_catquizlab_live_status', ['experimentid' => 0])];
    parse_str(ltrim((string) $options['filter'], '&?'), $selection);
    $selection = array_filter($selection, 'is_string');
    $filter = (string) $options['filter'] !== '' ? '&' . ltrim((string) $options['filter'], '&?') : '';
    foreach ($experiments as $e) {
        $run = (int) $DB->get_field_sql('SELECT MIN(id) FROM {local_catquizlab_run} WHERE experimentid = ?', [$e]);
        $n = $DB->count_records('local_catquizlab_run', ['experimentid' => $e]);
        $pages["[$n runs] experiment"] = ["runs.php?experimentid=$e"];
        $pages["[$n runs] run"] = ["runs.php?runid=$run"];
        $pages["[$n runs] poll"] = $call('local_catquizlab_live_status', ['experimentid' => $e]);
        foreach (array_keys(\local_catquizlab\output\results_page::tabs()) as $tab) {
            $pages["[$n runs] results: $tab"] = ["results.php?experimentid=$e&tab=$tab" . $filter];
        }
        if (class_exists(\local_catquizlab\external\section::class)) {
            $pages["[$n runs] basis (opened)"] = $call('local_catquizlab_section', ['name' => 'resultsbasis', 'id' => $e]);
            $pages["[$n runs] runs of a card (opened)"] = $call(
                'local_catquizlab_section',
                ['name' => 'experimentruns', 'id' => $e]
            );
        }
        $pages["[$n runs] CSV sittings"] = ["results.php?experimentid=$e&action=csv&level=attempt" . $filter];
    }
    $worker = (int) $DB->get_field_sql('SELECT MAX(id) FROM {local_catquizlab_worker}');
    if ($worker > 0 && class_exists(\local_catquizlab\external\section::class)) {
        $pages['worker log (opened)'] = $call('local_catquizlab_section', ['name' => 'workerlog', 'id' => $worker]);
    }
    if ((string) $options['pages'] !== '') {
        $pages = array_filter($pages, static fn(string $name): bool =>
            preg_match('~' . str_replace('~', '\~', (string) $options['pages']) . '~', $name) === 1, ARRAY_FILTER_USE_KEY);
    }
    $ask = static function (array $page) use ($client, $base): array {
        return isset($page[1]) ? $client->post_json($page[0], $page[1]) : $client->get($base . $page[0]);
    };
    foreach (array_filter(explode(',', (string) $options['states'])) as $state) {
        $DB->delete_records('local_catquizlab_snapshot');
        if ($state === 'mixed') {
            foreach ($experiments as $e) {
                $runs = $DB->get_records('local_catquizlab_run', ['experimentid' => $e], 'id', 'id, status');
                $run = end($runs);
                if ($run && count($runs) > 1) {
                    $last = (int) $run->id;
                    $played->append([$last, (int) $run->status]);
                    \local_catquizlab\local\run_lifecycle::set_status($last, registry::STATUS_RUNNING, 'benchmark: mixed state');
                }
            }
        }
        if ($state === 'snapshot' || $state === 'mixed') {
            foreach ($experiments as $e) {
                \local_catquizlab\task\build_snapshots::build($e);
                if ($selection !== []) {
                    \local_catquizlab\task\build_snapshots::build($e, $selection);
                }
            }
        }
        foreach ($pages as $name => $page) {
            $repeat = $state === 'cold' ? (int) $options['cold'] : (int) $options['repeat'];
            if ($state !== 'cold') {
                $ask($page);
            }
            sql_statistics::reset();
            $known = null;
            $statements = [];
            $ttfb = [];
            $status = 0;
            $bytes = [];
            $at = (int) @filesize($log);
            for ($i = 0; $i < $repeat; $i++) {
                if ($state === 'cold') {
                    purge_all_caches();
                    // The purge's own statements and the first page after it (Moodle fills its caches) stay out.
                    $client->get($CFG->wwwroot . '/my/');
                    sql_statistics::reset();
                    clearstatcache();
                }
                $answer = $ask($page);
                $ttfb[] = (float) $answer['ttfb'];
                $status = max($status, (int) $answer['status']);
                $bytes[] = (float) strlen($answer['body']);
                if ($state === 'cold' || $i === $repeat - 1) {
                    // Every repetition counts: a cold one is read before the next purge.
                    $known = sql_statistics::read();
                    foreach ($known ?? [] as $key => $s) {
                        $statements[$key] ??= ['calls' => 0, 'rows' => 0, 'examined' => 0, 'blockbytes' => 0, 'ms' => 0] + $s;
                        foreach (['calls', 'rows', 'examined', 'blockbytes', 'ms'] as $field) {
                            $statements[$key][$field] += (int) $s[$field] === 0 ? (float) $s[$field] : $s[$field];
                        }
                    }
                }
            }
            clearstatcache();
            $lines = array_filter(explode("\n", (string) file_get_contents($log, false, null, $at)));
            $served = array_values(array_filter(array_map(static fn(string $l): array => json_decode($l, true) ?: [], $lines)));
            $script = isset($page[1]) ? '/lib/ajax/service.php' : '/local/catquizlab/' . explode('?', $page[0])[0];
            $served = array_values(array_filter($served, static fn(array $l): bool => ($l['script'] ?? '') === $script));
            $of = static fn(string $key): array => benchhttp_quantiles(array_column($served, $key));
            uasort($statements, static fn(array $a, array $b): int => $b['ms'] <=> $a['ms']);
            $each = static fn(array $of, string $field): float => array_sum(array_column($of, $field)) / max(1, $repeat);
            $bulk = array_filter($statements, static fn(array $s): bool => str_contains($s['sql'], 'catquizlab_')
                && preg_match('/tracejson|digestjson/', $s['sql']) === 1 && !str_contains($s['sql'], 'IS NOT NULL THEN')
                // Their sizes, read ahead of them, are numbers: not the traces themselves.
                && preg_match('/length\s*\(/i', $s['sql']) !== 1);
            $out['statements'] += array_map(static fn(array $s): array => ['sql' => $s['sql'],
                'tables' => sql_statistics::tables($s['sql'])], $statements);
            $postgres = $out['db'] === 'postgres';
            $total = static fn(string $field): ?int => $known === null ? null : (int) round($each($statements, $field));
            $row = ['state' => $state, 'page' => $name, 'status' => $status, 'n' => $repeat,
                'ttfbms' => benchhttp_quantiles($ttfb), 'phpms' => $of('ms'), 'peakmb' => $of('mb'), 'reads' => $of('reads'),
                'writes' => $of('writes'), 'dbms' => $of('dbms'), 'snapshots' => $of('hit'), 'misses' => $of('miss'),
                'answerbytes' => benchhttp_quantiles($bytes), 'tracebytes' => $of('tracebytes'),
                'rows' => $total('rows'), 'rowsexamined' => $postgres ? null : $total('examined'),
                'blockbytes' => $postgres ? $total('blockbytes') : null,
                'tracestatements' => (int) round($each($bulk, 'calls')), 'tracerows' => (int) round($each($bulk, 'rows')),
                'fingerprints' => $known === null ? null : count($statements),
                // Every one of them, by its fingerprint (the texts and their tables stand once, under "statements").
                'statements' => array_map(static fn(array $s): array => ['calls' => round($s['calls'] / $repeat, 1),
                    'rows' => (int) round($s['rows'] / $repeat), 'ms' => round($s['ms'] / $repeat, 2)], $statements)];
            $out['rows'][] = $row;
            cli_writeln(sprintf(
                '%-9s %-32s %3d  ttfb %7.1f/%7.1f ms  php %7.1f ms  %5.1f MB  reads %4d  writes %2d  rows %7d  '
                    . 'traces %6d  snap %2d',
                $state,
                $name,
                $status,
                $row['ttfbms']['p50'],
                $row['ttfbms']['p95'],
                $row['phpms']['p50'],
                $row['peakmb']['p50'],
                $row['reads']['p50'],
                $row['writes']['p50'],
                (int) $row['rows'],
                $row['tracerows'],
                $row['snapshots']['p50']
            ));
        }
        $back();
    }
    // The poll under several readers at once: each asks again when it has its answer, as the page does (one in flight).
    foreach ($experiments as $e) {
        $first = json_decode($client->post_json(...$call('local_catquizlab_live_status', ['experimentid' => $e]))['body'], true);
        $revision = (string) ($first[0]['data']['revision'] ?? '');
        foreach (['whole view' => '', 'known revision' => $revision] as $kind => $known) {
            foreach (array_filter(array_map('intval', explode(',', (string) $options['polls']))) as $readers) {
                [$url, $body] = $call('local_catquizlab_live_status', ['experimentid' => $e, 'revision' => $known]);
                $times = $client->parallel($url, $body, $readers, 10);
                $out['polls'][] = ['experiment' => $e, 'kind' => $kind, 'readers' => $readers, 'n' => count($times)]
                    + benchhttp_quantiles($times);
                cli_writeln(sprintf(
                    'poll of experiment %d, %s, %d reader(s): %d answers, %.1f/%.1f ms',
                    $e,
                    $kind,
                    $readers,
                    count($times),
                    benchhttp_quantiles($times)['p50'],
                    benchhttp_quantiles($times)['p95']
                ));
            }
        }
    }
} finally {
    set_config('siteadmins', $admins);
    acceptance_client::remove_user($user);
}
if ((string) $options['json'] !== '') {
    file_put_contents((string) $options['json'], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}
$bad = array_filter($out['rows'], static fn(array $r): bool => $r['status'] !== 200);
exit($bad === [] ? 0 : 1);
