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
 * The engine's request traces of a time window, counted whole, and each linked to its lab sitting (#164).
 *
 *     php cli/trace_report.php --from=UNIXTIME [--until=UNIXTIME] [--json] [--rows=20]
 *
 * Per kind of request (first_item, next_item, reload, …), from every trace of the window — not a top-100 of the
 * slowest: n, mean, standard deviation, a 95 % interval of the mean, p50/p95/p99 and the maximum of the request time;
 * the same for the spans strategy (the selector's time), strategy:select_question and the pool lookup, where the engine
 * wrote spans — from the traces of lab sittings, the dry run apart; the bytes of the
 * spans stored, per kind and in all. Then the link of every trace to its lab sitting, run, experiment and worker
 * (live_correlation: stored, in play, person, none) — also for sittings being played, whose engine attempt the lab
 * stores only at collection. And the lab's own debug log in the window: rows and bytes by channel.
 *
 * With the engine's tracing off (local_catquiz/attempttrace = 0) there are no traces, and the report says so instead of
 * printing zeros as if they were measured (#164 AK7).
 *
 * And the request time taken apart from measured counters (#164 AK02; trace_decomposition): the engine trace's own
 * INSERT where Moodle's query log timed it (--querylog=on sets the flag config.php reads; off removes it), the server's
 * database time and session lock per request, the client's time per sitting. Fail closed: a part not measured whole is
 * said to be so.
 *
 * Read only, but for the query-log flag. The trace table is the engine's (local_catquiz_trace); nothing is written to
 * it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\live_correlation;

[$options] = cli_get_params(['from' => 0, 'until' => 0, 'json' => false, 'rows' => 20, 'querylog' => '',
    'spans-ndjson' => '', 'help' => false]);
// Moodle's query log on or off for the requests that follow (#164 AK02): config.php turns dboptions logall on while
// the flag file exists. Nothing else is changed.
if ((string) $options['querylog'] !== '') {
    $flag = \local_catquizlab\local\trace_decomposition::flag_path();
    if ($options['querylog'] === 'on') {
        file_put_contents($flag, gmdate('c') . "\n");
    } else if (is_file($flag)) {
        unlink($flag);
    }
    cli_writeln('Query log flag ' . (is_file($flag) ? 'set' : 'not set') . ": {$flag}");
    exit(0);
}
if (!empty($options['help']) || (int) $options['from'] <= 0) {
    cli_writeln('php cli/trace_report.php --from=UNIXTIME [--until=UNIXTIME] [--json] [--rows=20] '
        . '[--spans-ndjson=FILE] | --querylog=on|off');
    exit((int) $options['from'] > 0 ? 0 : 1);
}
$from = (int) $options['from'];
$until = (int) $options['until'] > 0 ? (int) $options['until'] : time();
/** The traces read with their spans at a time. */
const TRACE_REPORT_PAGE = 500;
/** The spans whose times the report gives apart: the selector and the pool lookup. */
const TRACE_REPORT_SELECTOR_SPANS = ['strategy', 'strategy:select_question', 'pool:cache_lookup'];

$report = [
    'from' => $from, 'until' => $until,
    'tracing' => (bool) get_config('local_catquiz', 'attempttrace'),
    'debuglevel' => \local_catquizlab\local\debug_trace::level(),
    'traces' => 0, 'kinds' => [], 'spans' => [], 'bytes' => 0, 'links' => [], 'debug' => [], 'bysitting' => [],
    'selections' => 0, 'unlinked' => [], 'selector' => null, 'selectorspan' => null, 'allspans' => null,
];
$manager = $DB->get_manager();

if ($manager->table_exists('local_catquiz_trace')) {
    $requestms = [];
    $spanms = [];
    $bytes = [];
    $traces = [];
    // The question position and the request's queries where the engine stores them (#177, 0.7.89).
    $columns = $DB->get_columns('local_catquiz_trace');
    $extra = array_values(array_intersect(['questionnumber', 'dbqueries', 'timecreated'], array_keys($columns)));
    // Two passes (CI 134224899386, 16.12.2026): the D1 cell classic-w30 at 625 answers wrote about 19,000 traces, and
    // holding every trace's spans (41 KB each) went past the command line's 1024 MB — an empty report and a PHP fatal
    // nobody saw. The first pass reads the traces without their spans, for the sittings they belong to; the second
    // reads the spans in pages of TRACE_REPORT_PAGE and keeps only what the figures are computed from.
    $rs = $DB->get_recordset_select(
        'local_catquiz_trace',
        'timecreated >= ? AND timecreated <= ?',
        [$from, $until],
        'id ASC',
        'id, adaptiveattemptid, userid, kind, requestms'
    );
    foreach ($rs as $trace) {
        $report['traces']++;
        $traces[(int) $trace->id] = ['userid' => (int) $trace->userid, 'adaptiveattemptid' => (int) $trace->adaptiveattemptid,
            'kind' => (string) $trace->kind, 'requestms' => $trace->requestms, 'selections' => 0];
    }
    $rs->close();
    $links = live_correlation::link($traces);
    $summary = new \local_catquizlab\local\trace_span_summary();
    $out = null;
    if ((string) $options['spans-ndjson'] !== '') {
        // One line per trace of a lab sitting: its spans by name and the sitting it belongs to — lab ids only, no user,
        // token or answer.
        $out = fopen((string) $options['spans-ndjson'], 'w');
        if ($out === false) {
            cli_error('Cannot write ' . $options['spans-ndjson']);
        }
    }
    $lastid = 0;
    $maxid = $traces === [] ? 0 : max(array_keys($traces));
    while ($lastid < $maxid) {
        $page = $DB->get_records_select(
            'local_catquiz_trace',
            'id > ? AND id <= ? AND timecreated >= ? AND timecreated <= ?',
            [$lastid, $maxid, $from, $until],
            'id ASC',
            implode(', ', array_merge(['id', 'kind', 'requestms', 'spans'], $extra)),
            0,
            TRACE_REPORT_PAGE
        );
        if ($page === []) {
            break;
        }
        foreach ($page as $trace) {
            $id = (int) $trace->id;
            $lastid = $id;
            if (!isset($traces[$id])) {
                continue;
            }
            $kind = $traces[$id]['kind'];
            $size = strlen((string) $trace->spans);
            $bytes[$kind] = ($bytes[$kind] ?? 0) + $size;
            $report['bytes'] += $size;
            $decoded = (array) (json_decode((string) $trace->spans, true) ?: []);
            $trace->spans = null;
            foreach ($decoded as $span) {
                if (($span['name'] ?? '') === 'strategy:select_question') {
                    $traces[$id]['selections']++;
                }
            }
            // The figures from the traces of lab sittings only (0.7.73): the preparation's dry run asks for its first
            // item in the command-line process, and the engine counts that request's time from the start of the
            // process — 33 to 64 s of "first_item" in a window of answers taking 0.1 s. It is listed apart (unlinked),
            // not averaged in.
            $link = $links[$id];
            if ($link['how'] === live_correlation::NONE) {
                continue;
            }
            if ($traces[$id]['requestms'] !== null) {
                $requestms[$kind][] = (float) $traces[$id]['requestms'];
            }
            // The selector's time is the strategy as a whole (span "strategy", the engine's return_next_testitem):
            // newer engines trace the filters and the Fisher information as spans of their own beside
            // strategy:select_question, which is then only the final pick (0.015 ms against 54 ms for the strategy,
            // local_catquiz 2026111707); the release engine until 0.7.72 ran them inside it. strategy:select_question
            // still counts the selections.
            foreach ($decoded as $span) {
                $name = (string) ($span['name'] ?? '');
                if (isset($span['ms']) && in_array($name, TRACE_REPORT_SELECTOR_SPANS, true)) {
                    $spanms[$name][] = (float) $span['ms'];
                }
            }
            // Every span by name (#177): the spans of a name summed per request, nothing estimated.
            $row = ['id' => $id, 'time' => (int) ($trace->timecreated ?? 0), 'kind' => $kind,
                'position' => isset($trace->questionnumber) && is_numeric($trace->questionnumber)
                    ? (int) $trace->questionnumber : null,
                'requestms' => is_numeric($trace->requestms) ? (float) $trace->requestms : null,
                'dbqueries' => isset($trace->dbqueries) && is_numeric($trace->dbqueries) ? (int) $trace->dbqueries : null,
                'spans' => \local_catquizlab\local\trace_spans::per_trace($decoded)];
            $summary->add($row);
            if ($out !== null) {
                fwrite($out, json_encode(
                    ['trace' => $id, 'time' => $row['time'], 'kind' => $row['kind'],
                    'position' => $row['position'], 'requestms' => $row['requestms'], 'dbqueries' => $row['dbqueries'],
                    'sitting' => (int) $link['labattemptid'], 'run' => (int) $link['runid'],
                    'engineattempt' => $traces[$id]['adaptiveattemptid'], 'spans' => $row['spans']],
                    JSON_UNESCAPED_SLASHES
                ) . "\n");
            }
        }
        unset($page);
    }
    if ($out !== null) {
        fclose($out);
    }
    foreach ($requestms as $kind => $values) {
        $report['kinds'][$kind] = trace_report_stats($values) + ['bytes' => $bytes[$kind] ?? 0];
    }
    foreach (TRACE_REPORT_SELECTOR_SPANS as $name) {
        if (!empty($spanms[$name])) {
            $report['spans'][$name] = trace_report_stats($spanms[$name]);
        }
    }
    // All spans, of the traces of lab sittings (#177, 0.7.89): by name, by question position, the queries against the
    // position, the pool reloads in time.
    $report['allspans'] = $summary->result();
    $report['selector'] = $report['spans']['strategy'] ?? $report['spans']['strategy:select_question'] ?? null;
    $report['selectorspan'] = isset($report['spans']['strategy']) ? 'strategy'
        : (isset($report['spans']['strategy:select_question']) ? 'strategy:select_question' : null);
    foreach ($links as $id => $link) {
        $id = (int) $id;
        $report['links'][$link['how']] = ($report['links'][$link['how']] ?? 0) + 1;
        // Per lab sitting: its traces by kind and the selections they hold — what a check maps onto the sitting's
        // answer requests (#164 re-audit 19.11.2026: request and selector spans mapped completely, not sampled).
        $sitting = (string) (int) $link['labattemptid'];
        $report['bysitting'][$sitting] = $report['bysitting'][$sitting] ?? ['engineattempt' => 0, 'kinds' => [],
            'selections' => 0, 'sequence' => []];
        $report['bysitting'][$sitting]['engineattempt'] = $traces[$id]['adaptiveattemptid'];
        $kind = $traces[$id]['kind'];
        $report['bysitting'][$sitting]['kinds'][$kind] = ($report['bysitting'][$sitting]['kinds'][$kind] ?? 0) + 1;
        $report['bysitting'][$sitting]['selections'] += $traces[$id]['selections'];
        // Its traces in order, each with the selections it holds: which request chose an item and which did not is
        // what tells the end of a sitting apart from a lost selection (the release engine names its last answer
        // request next_item, a newer one complete).
        $report['bysitting'][$sitting]['sequence'][$id] = $kind . ':' . $traces[$id]['selections'];
        if ($link['how'] === live_correlation::NONE) {
            // A trace of no lab sitting: which kind, and whether its engine attempt still exists — the preparation's
            // dry run (engine_dryrun) asks for one first item on an attempt it deletes again.
            $report['unlinked'][] = ['trace' => $id, 'kind' => $traces[$id]['kind'],
                'engineattempt' => $traces[$id]['adaptiveattemptid'],
                'exists' => $DB->record_exists('adaptivequiz_attempt', ['id' => $traces[$id]['adaptiveattemptid']])];
        }
    }
    $report['latest'] = [];
    foreach (array_slice(array_reverse($links, true), 0, max(0, (int) $options['rows']), true) as $id => $link) {
        $id = (int) $id;
        $report['latest'][] = ['trace' => $id, 'kind' => $traces[$id]['kind'], 'requestms' => $traces[$id]['requestms'],
            'engineattempt' => $traces[$id]['adaptiveattemptid']] + $link;
    }
}
// What the sittings of the window came to: executions by outcome, and the capacity causes the load guard counts.
$report['executions'] = $DB->get_records_sql_menu(
    'SELECT outcome, COUNT(1) FROM {local_catquizlab_attemptlog} WHERE timecreated >= ? AND timecreated <= ? GROUP BY outcome',
    [$from, $until]
);
[$csql, $cparams] = $DB->get_in_or_equal(\local_catquizlab\local\circuit_breaker::CAPACITY_CAUSES);
$report['capacitycauses'] = $DB->get_records_sql_menu(
    "SELECT reasoncode, COUNT(1) FROM {local_catquizlab_attemptlog}
      WHERE timecreated >= ? AND timecreated <= ? AND reasoncode {$csql} GROUP BY reasoncode",
    array_merge([$from, $until], $cparams)
);
// The lab's own debug log in the same window: rows and bytes by channel.
foreach (
    $DB->get_recordset_select(
        'local_catquizlab_debug',
        'timecreated >= ? AND timecreated <= ?',
        [$from, $until],
        '',
        'id, channel, params, detail'
    ) as $row
) {
    $c = (string) $row->channel;
    $report['debug'][$c] = $report['debug'][$c] ?? ['rows' => 0, 'bytes' => 0];
    $report['debug'][$c]['rows']++;
    $report['debug'][$c]['bytes'] += strlen((string) $row->params) + strlen((string) $row->detail);
}

$report['selections'] = $report['spans']['strategy:select_question']['n'] ?? 0;
// The request time taken apart, from measured counters only (#164 AK02): the trace INSERT, the server's database time
// and session lock, the client's time; each said measured, incomplete or not measured — never estimated.
$report['decomposition'] = \local_catquizlab\local\trace_decomposition::build($from, $until, $report['tracing']);
if (!empty($options['json'])) {
    // Every map an object, also when empty: an empty PHP array is a JSON list, and a reader that expects a map broke on
    // it (#164, re-audit 19.11.2026: "'list' object has no attribute 'get'").
    $json = $report;
    foreach (['kinds', 'spans', 'links', 'debug', 'executions', 'capacitycauses', 'bysitting'] as $key) {
        $json[$key] = (object) ($json[$key] ?? []);
    }
    if ($json['allspans'] !== null) {
        $json['allspans']['spans'] = (object) $json['allspans']['spans'];
        $json['allspans']['buckets'] = (object) $json['allspans']['buckets'];
    }
    $json['bysitting'] = (object) array_map(
        static function (array $row): array {
            ksort($row['sequence']);
            return ['kinds' => (object) $row['kinds'], 'sequence' => array_values($row['sequence'])] + $row;
        },
        $report['bysitting']
    );
    echo json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

cli_writeln(sprintf(
    'Window %s – %s UTC; engine tracing %s, lab debug level %s.',
    gmdate('Y-m-d H:i:s', $from),
    gmdate('H:i:s', $until),
    $report['tracing'] ? 'on' : 'off',
    $report['debuglevel']
));
if ($report['traces'] === 0) {
    cli_writeln($report['tracing'] ? 'No engine trace in the window.'
        : 'Engine tracing is off: no request or span times were measured by the engine in this window (none are shown).');
} else {
    cli_writeln(sprintf('%d engine traces, %.2f MiB of spans.', $report['traces'], $report['bytes'] / 1048576));
    cli_writeln(sprintf(
        '  %-26s %6s %9s %9s %19s %9s %9s %9s %9s %9s',
        'request time (ms)',
        'n',
        'mean',
        'sd',
        '95 % CI of mean',
        'p50',
        'p95',
        'p99',
        'max',
        'KiB'
    ));
    foreach ($report['kinds'] + $report['spans'] as $name => $s) {
        cli_writeln(sprintf(
            '  %-26s %6d %9.0f %9.0f %9.0f–%-9.0f %9.0f %9.0f %9.0f %9.0f %9s',
            $name,
            $s['n'],
            $s['mean'],
            $s['sd'],
            $s['cilow'],
            $s['cihigh'],
            $s['p50'],
            $s['p95'],
            $s['p99'],
            $s['max'],
            isset($s['bytes']) ? (string) round($s['bytes'] / 1024) : '–'
        ));
    }
    $all = $report['allspans'];
    if ($all !== null && $all['spans'] !== []) {
        cli_writeln('Every span of the lab sittings\' traces, summed per request (#177; nearest-rank quantiles):');
        foreach ($all['spans'] as $name => $span) {
            cli_writeln(sprintf(
                '  %-40s %6d traces, ms p50 %9.1f p95 %9.1f max %9.1f; queries p50 %s',
                $name,
                $span['traces'],
                $span['ms']['p50'],
                $span['ms']['p95'],
                $span['ms']['max'],
                $span['queries'] === null ? '–' : (string) round($span['queries']['p50'])
            ));
        }
        foreach ($all['buckets'] as $label => $bucket) {
            cli_writeln(sprintf(
                '  questions %-10s n %5d, request median %s ms, queries median %s, PHP peak median %s KiB',
                $label,
                $bucket['n'],
                $bucket['requestms'] === null ? '–' : (string) round($bucket['requestms']),
                $bucket['dbqueries'] === null ? '–' : (string) round($bucket['dbqueries']),
                $bucket['peakkb'] === null ? '–' : (string) round($bucket['peakkb'])
            ));
        }
        if ($all['regression'] !== null) {
            cli_writeln(sprintf(
                '  queries ≈ %.2f + %.3f × question position (least squares over %d traces; descriptive, not a cause)',
                $all['regression']['intercept'],
                $all['regression']['slope'],
                $all['regression']['n']
            ));
        }
        foreach ($all['poolwaves'] as $wave) {
            cli_writeln(sprintf('  pool reload %s: %d trace(s), %.0f ms in all', $wave['minute'], $wave['traces'], $wave['ms']));
        }
    }
    cli_writeln('Linked to their lab sitting: ' . json_encode($report['links']) . '.');
    foreach ($report['latest'] ?? [] as $l) {
        cli_writeln(sprintf(
            '  trace %d %-10s %8s ms  engine attempt %d → lab sitting %d (%s), run %d, experiment %d, worker %s',
            $l['trace'],
            $l['kind'],
            $l['requestms'] === null ? '–' : (string) round((float) $l['requestms']),
            $l['engineattempt'],
            $l['labattemptid'],
            $l['how'],
            $l['runid'],
            $l['experimentid'],
            $l['workerid'] ?: '–'
        ));
    }
}
cli_writeln('Executions in the window: ' . json_encode($report['executions']) . '; capacity causes: '
    . json_encode($report['capacitycauses']) . '.');
cli_writeln('Lab debug log in the window: ' . ($report['debug'] === [] ? 'nothing' : json_encode($report['debug'])) . '.');
$d = $report['decomposition'];
$q = static fn(?array $s): string => $s === null || ($s['n'] ?? 0) === 0 ? '–'
    : sprintf('p50 %.1f, p95 %.1f, p99 %.1f, max %.1f ms (n %d)', $s['p50'], $s['p95'], $s['p99'], $s['max'], $s['n']);
cli_writeln('The request time taken apart (#164 AK02): ' . ($d['verdict'] === 'measured' ? 'measured whole'
    : 'NOT measured whole — ' . implode('; ', $d['missing'])) . '.');
cli_writeln('  trace INSERT (query log): ' . ($d['persistence']['status'] === 'measured'
    ? $q($d['persistence']['stats']) . ", {$d['persistence']['matched']} of {$d['persistence']['traces']} trace(s)"
    : $d['persistence']['status'] . (isset($d['persistence']['why']) ? ' — ' . $d['persistence']['why'] : '')));
foreach (
    ['durationms' => 'server, whole request', 'dbms' => 'server, database', 'lockwaitms' => 'server, session lock wait',
    'lockheldms' => 'server, session lock held', 'otherms' => 'server, neither'] as $key => $label
) {
    cli_writeln("  {$label}: " . $q($d['server'][$key] ?? null));
}
cli_writeln('  client (runtime less server busy, per sitting): ' . $q($d['client']['stats'] ?? null) . ' — '
    . $d['client']['status'] . (isset($d['client']['why']) ? ': ' . $d['client']['why'] : ''));

/**
 * Count, mean, standard deviation, a 95 % interval of the mean, quantiles and maximum of all values.
 *
 * @param float[] $values The values.
 * @return array{n: int, mean: float, sd: float, cilow: float, cihigh: float, p50: float, p95: float, p99: float, max: float}
 */
function trace_report_stats(array $values): array {
    return \local_catquizlab\local\trace_spans::stats($values);
}
