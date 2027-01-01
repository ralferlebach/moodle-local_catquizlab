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
 * What one answer costs, by phase, as a sitting's history grows (#183 AK04): short CLASSIC sittings of different lengths
 * played by real workers (smoke.php --keep), read afterwards.
 *
 * Three sources, never mixed:
 *
 * - replayed: the lab's and the host's own steps of an answer on the sitting's real question usage, each in a transaction
 *   that is rolled back. The oracle whole (its web service function, lease and lock included), and its parts (binding,
 *   config/person/item, computing) one after another in the same sample, so that they add up to what that sample took; the
 *   usage loaded, a question rendered, one answered and the usage saved. Wall time, database time, queries, the PHP peak
 *   above the start.
 * - the oracle's REST call, timed inside the request by a web server of this script's own (cli/phase_request.php): Moodle's
 *   setup, the token and its user, the function and the rights, the oracle, the answer. Parts of one request: they add up
 *   to it, and none is the difference of two requests or of two medians.
 * - traced: the engine's own spans of the sitting's requests as they were (local_catquiz attempttrace on while played):
 *   selection, estimation, progress, feedback; the first and the last requests of the sitting apart.
 *
 * Rows are counted apart from the timed samples (phase_rows): fetched — an index led to them —, scanned — met while a table
 * was read from end to end — and returned to PHP. In the database's own plan; where that reads a table from end to end, with
 * the table's rows and pages, and once more led by the indexes: the counter-check beside it, not in its place.
 *
 * Judged are the oracle's phases (phase_rows::judge()), and their median time, which must not more than double (and by more
 * than 5 ms) from the shortest history to the longest. The host's own steps (a usage is loaded and saved whole by Moodle core)
 * are reported. One of them is the negative control: loading the history must be found to grow, or this script would find
 * nothing. Exit 0: bounded, everything measured, the control found. Exit 1: something grows, a figure is missing — nothing
 * that is not measured is a pass —, or the control was not found.
 *
 *     php cli/phase_profile.php --experimentids=E1,E2,… [--repeat=15] [--port=8099] [--json=FILE]
 *
 * What a phase writes is rolled back. For the REST call, another process, the sitting is put in play and back as it was. For a
 * test site with nothing else running. PostgreSQL needs pg_stat_statements for the rows returned.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->libdir . '/filelib.php');

use local_catquizlab\external\oracle_answer;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\oracle_binding;
use local_catquizlab\local\phase_rows;

[$options] = cli_get_params(['help' => false, 'experimentids' => '', 'repeat' => 15, 'port' => 8099,
    'json' => ''], ['h' => 'help']);
if ($options['help'] || $options['experimentids'] === '') {
    echo "php cli/phase_profile.php --experimentids=E1,E2,… [--repeat=15] [--port=8099] [--json=FILE] (see the file header)\n";
    exit($options['help'] ? 0 : 2);
}
\local_catquizlab\local\cli_admin::login();
$PAGE->set_url('/local/catquizlab/runs.php');
$PAGE->set_context(\context_system::instance());
$repeat = max(3, (int) $options['repeat']);
$quantile = static function (array $values, float $q): float {
    sort($values);
    return (float) $values[(int) max(0, ceil($q * count($values)) - 1)];
};
// One sample of steps that follow one another, each given what the one before returned: what each took, in one transaction.
$sample = static function (array $steps, ?callable $before) use ($DB): array {
    $transaction = $DB->start_delegated_transaction();
    $given = $before !== null ? $before() : null;
    $out = [];
    foreach ($steps as $name => $step) {
        gc_collect_cycles();
        // From PHP 8.2 on; before it the peak is the request's so far, and the figure an upper bound.
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $at = [memory_get_usage(), $DB->perf_get_reads(), $DB->perf_get_writes(), $DB->perf_get_queries_time(), hrtime(true)];
        $given = $step($given);
        $wall = (hrtime(true) - $at[4]) / 1e6;
        $out[$name] = ['wall' => $wall, 'db' => 1000 * ($DB->perf_get_queries_time() - $at[3]),
            'reads' => $DB->perf_get_reads() - $at[1], 'writes' => $DB->perf_get_writes() - $at[2],
            'peak' => (memory_get_peak_usage() - $at[0]) / 1048576];
    }
    try {
        $transaction->rollback(new \moodle_exception('error'));
    } catch (\moodle_exception $e) {
        unset($e);
    }
    return $out;
};
$summary = static fn(array $of): array => ['p50ms' => round($quantile(array_column($of, 'wall'), 0.5), 3),
    'p95ms' => round($quantile(array_column($of, 'wall'), 0.95), 3), 'dbms' => round($quantile(array_column($of, 'db'), 0.5), 3),
    'reads' => $quantile(array_column($of, 'reads'), 0.5), 'writes' => $quantile(array_column($of, 'writes'), 0.5),
    'peakmib' => round($quantile(array_column($of, 'peak'), 1.0), 2), 'n' => count($of)];
$rows = static function (callable $step, ?callable $before): array {
    $of = phase_rows::of($step, $before);
    // The plan of the database's own choice read a table from end to end: the same step by index, beside it.
    return $of + ($of['scans'] === [] ? [] : ['byindex' => phase_rows::of($step, $before, true)]);
};
$profile = static function (array $steps, ?callable $before = null) use ($sample, $summary, $rows, $quantile, $repeat): array {
    $samples = [];
    for ($i = 0; $i <= $repeat; $i++) {
        $one = $sample($steps, $before);
        // The first fills PHP's and Moodle's static caches: not a sample.
        foreach ($i === 0 ? [] : $one as $name => $figures) {
            $samples[$name][] = $figures;
        }
    }
    $out = [];
    $done = [];
    foreach ($steps as $name => $step) {
        $given = static function () use ($before, $done): mixed {
            $value = $before !== null ? $before() : null;
            foreach ($done as $earlier) {
                $value = $earlier($value);
            }
            return $value;
        };
        $out[$name] = $summary($samples[$name]) + $rows($step, $before === null && $done === [] ? null : $given);
        $done[] = $step;
    }
    // Of each sample its own sum, and of these the median: not a sum of medians.
    $sums = [];
    foreach ($samples as $of) {
        foreach ($of as $n => $figures) {
            $sums[$n] = ($sums[$n] ?? 0.0) + $figures['wall'];
        }
    }
    $together = ['p50ms' => round($quantile($sums, 0.5), 3), 'p95ms' => round($quantile($sums, 0.95), 3), 'n' => count($sums)];
    return [$out, $together];
};

$experimentids = array_map('intval', explode(',', (string) $options['experimentids']));
[$insql, $params] = $DB->get_in_or_equal($experimentids, SQL_PARAMS_NAMED, 'e');
$sittings = $DB->get_records_sql("SELECT a.id, a.runid, a.personid, a.engineattemptid, q.uniqueid AS qubaid, q.questionsattempted
      FROM {local_catquizlab_attempt} a
      JOIN {local_catquizlab_run} r ON r.id = a.runid
      JOIN {adaptivequiz_attempt} q ON q.id = a.engineattemptid
     WHERE r.experimentid {$insql} AND a.status IN (:c, :v)
  ORDER BY q.questionsattempted, a.id", $params + ['c' => attempt_scheduler::STATUS_COLLECTED,
    'v' => attempt_scheduler::STATUS_VALIDATED]);
$bylength = [];
foreach ($sittings as $sitting) {
    $bylength[(int) $sitting->questionsattempted] ??= $sitting;
}
if (count($bylength) < 2) {
    cli_error('Two collected sittings of different lengths are needed; found ' . count($bylength) . '.');
}

$token = (string) get_config('local_catquizlab', 'worker_token');
// This script's own web server: Moodle's REST server, each part of a request timed inside it (cli/phase_request.php).
$port = (int) $options['port'];
$log = make_request_directory() . '/phase.log';
$host = (string) preg_replace('~^https?://([^/]+).*$~', '$1', (string) $CFG->wwwroot);
$server = proc_open(
    [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-S', '127.0.0.1:' . $port, '-t', $CFG->dirroot,
        __DIR__ . '/phase_request.php'],
    [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
    $pipes,
    $CFG->dirroot,
    ['CATQUIZLAB_PHASE_LOG' => $log] + getenv()
);
if ($server === false) {
    cli_error('No web server of its own could be started.');
}
\core_shutdown_manager::register_function(static function () use ($server): void {
    proc_terminate($server);
    proc_close($server);
});
for ($i = 0; $i < 100 && !($open = @fsockopen('127.0.0.1', $port)); $i++) {
    usleep(50000);
}
if (empty($open) || !proc_get_status($server)['running']) {
    cli_error("No web server of its own on port {$port}: another one there? (--port)");
}
fclose($open);
// One call of the oracle's web service, which must answer: what it took here, and its parts as the request timed them.
$rest = static function (array $args) use ($port, $host, $log, $token): array {
    file_put_contents($log, '');
    $curl = \local_catquizlab\local\http_client::make(['ignoresecurity' => true]);
    $curl->setHeader('Host: ' . $host);
    $post = $args + ['wstoken' => $token, 'moodlewsrestformat' => 'json', 'wsfunction' => 'local_catquizlab_oracle_answer',
        'questionid' => 0, 'workerid' => 'phase-profile'];
    $from = hrtime(true);
    $answer = json_decode((string) $curl->post("http://127.0.0.1:{$port}/webservice/rest/server.php", $post), true);
    $whole = (hrtime(true) - $from) / 1e6;
    $parts = json_decode((string) @file_get_contents($log), true);
    if (!is_array($answer) || ($answer['ready'] ?? null) !== true || !is_array($parts)) {
        cli_error('The REST call was not answered as expected: ' . json_encode([$answer, $parts]));
    }
    // What is left of the caller's time is the way there and back and the web server's own: the request lies within it.
    $parts['way and web server'] = ['ms' => $whole - array_sum(array_column($parts, 'ms')), 'queries' => 0];
    return ['whole' => $whole, 'parts' => $parts];
};
$method = static function (string $name): \ReflectionMethod {
    $method = new \ReflectionMethod(oracle_answer::class, $name);
    $method->setAccessible(true);
    return $method;
};

$out = ['site' => ['db' => $DB->get_dbfamily(), 'dbversion' => $DB->get_server_info()['version'] ?? '', 'moodle' => $CFG->release,
    'php' => PHP_VERSION, 'local_catquizlab' => get_config('local_catquizlab', 'version'),
    'local_catquiz' => get_config('local_catquiz', 'version'), 'mod_adaptivequiz' => get_config('mod_adaptivequiz', 'version')],
    'repeat' => $repeat, 'histories' => []];
foreach ($bylength as $answers => $sitting) {
    $qubaid = (int) $sitting->qubaid;
    $slot = (int) $DB->get_field('question_attempts', 'MAX(slot)', ['questionusageid' => $qubaid]);
    // As while it was played: in progress, the lease this caller's. Rolled back with the phase.
    $inplay = static function () use ($DB, $sitting): void {
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'inprogress', ['id' => $sitting->engineattemptid]);
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $sitting->id,
            'status' => attempt_scheduler::STATUS_RUNNING, 'leaseowner' => 'phase-profile', 'leaseexpires' => time() + 600]);
    };
    $executionid = (int) $DB->get_field('local_catquizlab_attempt', 'executionid', ['id' => $sitting->id]);
    [$phases] = $profile(['oracle: whole function' => static function () use ($sitting, $qubaid, $slot, $executionid): void {
        $sittingid = (int) $sitting->id;
        $answer = oracle_answer::execute((int) $sitting->runid, 0, $sittingid, $qubaid, $slot, 'phase-profile', $executionid);
        if (empty($answer['ready'])) {
            cli_error('The oracle did not answer: ' . json_encode($answer));
        }
    }], $inplay);
    [$parts, $sum] = $profile([
        'oracle: binding and lookup' => static fn(): array => oracle_binding::presented(
            (int) $sitting->runid,
            (int) $sitting->id,
            $qubaid,
            $slot,
            0,
            'phase-profile',
            $executionid
        ),
        'oracle: config, person, item' => static fn(array $p): array => [$p,
            $method('resolve')->invoke(null, $p['run'], $p['person'], $p['questionid'])],
        'oracle: computing' => static fn(array $p): mixed =>
            $method('compute')->invoke(null, $p[0]['run'], $p[0]['questionid'], $p[1]),
    ], $inplay);
    $phases += $parts;

    $calls = [];
    if ($token !== '') {
        // Another process sees only what is committed: the sitting in play, and back as it was whatever happens.
        $was = [
            'adaptivequiz_attempt' => $DB->get_record(
                'adaptivequiz_attempt',
                ['id' => $sitting->engineattemptid],
                'id, attemptstate',
                MUST_EXIST
            ),
            'local_catquizlab_attempt' => $DB->get_record(
                'local_catquizlab_attempt',
                ['id' => $sitting->id],
                'id, status, leaseowner, leaseexpires',
                MUST_EXIST
            ),
        ];
        // The service answers the process that holds the lease (#222): this one, in the registry for as long as it asks.
        $generation = random_string(32);
        $now = time();
        $process = $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => 'phase-profile', 'slot' => 0,
            'status' => \local_catquizlab\local\worker_registry::STATUS_STOPPED, 'generation' => $generation,
            'timecreated' => $now, 'timemodified' => $now]);
        $back = static function () use ($DB, &$was, $process): void {
            foreach ($was as $table => $record) {
                $DB->update_record($table, $record);
            }
            $was = [];
            $DB->delete_records('local_catquizlab_worker', ['id' => $process]);
        };
        \core_shutdown_manager::register_function($back);
        $inplay();
        $args = ['runid' => (int) $sitting->runid, 'attemptid' => (int) $sitting->id, 'qubaid' => $qubaid, 'slot' => $slot,
            'executionid' => $executionid, 'generation' => $generation];
        for ($i = 0; $i <= $repeat; $i++) {
            $call = $rest($args);
            // The first fills the server's code cache: not a sample.
            if ($i > 0) {
                $calls[] = $call;
            }
        }
        $back();
    }

    $load = static fn(): \question_usage_by_activity => \question_engine::load_questions_usage_by_activity($qubaid);
    $phases += $profile(['host: usage loaded' => $load])[0];
    $phases += $profile(['host: one question rendered' => static function (\question_usage_by_activity $quba) use ($slot): void {
        $display = new \question_display_options();
        $display->context = $quba->get_owning_context();
        $quba->render_question($slot, $display);
    }], $load)[0];
    $phases += $profile(['host: next question, answered, saved' => static function (\question_usage_by_activity $quba) use (
        $slot
    ): void {
        $question = $quba->get_question($slot);
        $next = $quba->add_question($question);
        $quba->start_question($next);
        $quba->process_action($next, (array) $quba->get_correct_response($next));
        $quba->finish_question($next);
        \question_engine::save_questions_usage_by_activity($quba);
    }], $load)[0];

    // The engine's requests of this very sitting, as they were: the first ten that chose a next question, the last ten.
    $traced = [];
    $spans = [];
    if (\local_catquizlab\local\engine_perf::available()) {
        $lines = array_values($DB->get_records(
            'local_catquiz_trace',
            ['adaptiveattemptid' => $sitting->engineattemptid],
            'id',
            'id, kind, requestms, dbqueries, spans'
        ));
        foreach (['first' => array_slice($lines, 1, 10), 'last' => array_slice($lines, -11, 10)] as $part => $some) {
            foreach ($some as $row) {
                $row = (object) $row;
                $traced['request'][$part]['ms'][] = (float) $row->requestms;
                $traced['request'][$part]['queries'][] = (float) $row->dbqueries;
                foreach (json_decode((string) $row->spans, true) ?: [] as $span) {
                    if (isset($span['ms'])) {
                        $traced[$span['name']][$part]['ms'][] = (float) $span['ms'];
                        $traced[$span['name']][$part]['queries'][] = (float) ($span['dbqueries'] ?? $span['queries'] ?? 0);
                    }
                }
            }
        }
        foreach ($traced as $name => $of) {
            foreach ($of as $part => $values) {
                $spans[$name][$part] = ['n' => count($values['ms']), 'p50ms' => round($quantile($values['ms'], 0.5), 2),
                    'p95ms' => round($quantile($values['ms'], 0.95), 2), 'queries' => $quantile($values['queries'], 0.5)];
            }
        }
    }
    $out['histories'][$answers] = ['sitting' => (int) $sitting->id, 'answers' => $answers, 'slots' => $slot, 'phases' => $phases,
        'parts' => $sum, 'rest' => $calls, 'traced' => $spans];
}

$lengths = array_keys($out['histories']);
$short = $out['histories'][$lengths[0]];
$long = $out['histories'][end($lengths)];
$figure = static fn(mixed $n): string => $n === null ? 'missing' : (string) $n;
$said = static fn(array $of): string => $of === [] ? '-' : implode(', ', array_map(
    static fn(string $table, int $n): string => $table . ' ' . $n,
    array_map('strval', array_keys($of)),
    $of
));
echo "{$out['site']['db']} {$out['site']['dbversion']}, Moodle {$out['site']['moodle']}, PHP {$out['site']['php']}\n\n";
echo 'Replayed, by answers in the history (' . $repeat . " samples each, rolled back). Rows: fetched by index, scanned while a\n"
    . "whole table was read, returned to PHP\n";
$line = "%-38s %-7s %8s %8s %8s %7s %6s %8s %8s %8s %8s\n";
printf($line, 'phase', 'answers', 'p50 ms', 'p95 ms', 'db ms', 'queries', 'writes', 'peak MiB', 'fetched', 'scanned', 'returned');
$verdicts = [];
$history = ['question_attempts', 'question_attempt_steps', 'question_attempt_step_data', 'local_catquizlab_attemptlog',
    'local_catquiz_trace'];
foreach (array_keys($short['phases']) as $name) {
    $of = [];
    foreach ($out['histories'] as $answers => $at) {
        $p = $of[$answers] = $at['phases'][$name];
        printf(
            $line,
            $name,
            $answers,
            sprintf('%.2f', $p['p50ms']),
            sprintf('%.2f', $p['p95ms']),
            sprintf('%.2f', $p['dbms']),
            $p['reads'],
            $p['writes'],
            sprintf('%.2f', $p['peakmib']),
            array_sum($p['fetched']),
            array_sum($p['scanned']),
            $figure($p['returned'])
        );
    }
    $verdict = phase_rows::judge($of, $history);
    [$a, $b] = [$of[$lengths[0]]['p50ms'], end($of)['p50ms']];
    if ($b > 2 * $a && $b > $a + 5) {
        $verdict['grows'][] = "time: {$a} ms at {$lengths[0]} answers, {$b} at " . end($lengths);
    }
    $verdicts[$name] = $verdict;
}
foreach ($out['histories'] as $answers => $at) {
    printf(
        "The oracle's three parts of one sample together, %d answers: %.2f ms p50, %.2f ms p95\n",
        $answers,
        $at['parts']['p50ms'],
        $at['parts']['p95ms']
    );
}

echo "\nRows in the sitting of {$long['answers']} answers, by table\n";
foreach ($long['phases'] as $name => $p) {
    echo "{$name}\n  fetched by index: {$said($p['fetched'])}\n";
    foreach ($p['scans'] as $table => $n) {
        $size = $p['sizes'][$table] ?? null;
        echo "  read from end to end: {$table}, {$n} time(s), {$p['scanned'][$table]} rows met; "
            . ($size === null ? "size missing\n" : "the table has {$size['rows']} rows on {$size['pages']} page(s)\n");
    }
    if (isset($p['byindex'])) {
        echo "  counter-check, led by the indexes: fetched {$said($p['byindex']['fetched'])}; read from end to end "
            . $said($p['byindex']['scans']) . "\n";
    }
}

$grown = [];
$missing = [];
$out['rest'] = [];
if ($token === '') {
    $missing[] = 'the REST call: no worker token is set';
} else {
    echo "\nThe oracle's REST call, timed inside the request (medians and p95 of {$repeat} requests; the parts of a request add up"
        . " to it)\n";
    printf("%-22s", 'part');
    foreach ($lengths as $answers) {
        printf(' %10s %8s %8s', $answers . ' p50 ms', 'p95 ms', 'queries');
    }
    echo "\n";
    foreach (array_merge(array_keys($long['rest'][0]['parts']), ['whole call']) as $part) {
        printf('%-22s', $part);
        $queries = [];
        foreach ($out['histories'] as $answers => $at) {
            $ms = $part === 'whole call' ? array_column($at['rest'], 'whole')
                : array_map(static fn(array $c): float => $c['parts'][$part]['ms'], $at['rest']);
            $sent = array_map(static fn(array $c): int => $part === 'whole call'
                ? (int) array_sum(array_column($c['parts'], 'queries')) : (int) $c['parts'][$part]['queries'], $at['rest']);
            if ($quantile($ms, 0.0) < 0) {
                $missing[] = "the REST call's part \"{$part}\" at {$answers} answers: a negative time is no measurement";
            }
            $out['rest'][$answers][$part] = ['p50ms' => round($quantile($ms, 0.5), 3), 'p95ms' => round($quantile($ms, 0.95), 3),
                'queries' => $quantile($sent, 0.5), 'n' => count($ms)];
            $queries[$answers] = $out['rest'][$answers][$part]['queries'];
            printf(
                ' %10.2f %8.2f %8d',
                $out['rest'][$answers][$part]['p50ms'],
                $out['rest'][$answers][$part]['p95ms'],
                $queries[$answers]
            );
        }
        echo "\n";
        if ($part === 'the oracle' && $quantile($queries, 1.0) > $queries[$lengths[0]]) {
            $grown[] = 'the oracle in its request: queries ' . json_encode($queries);
        }
    }
    foreach ($out['histories'] as &$at) {
        unset($at['rest']);
    }
    unset($at);
}

echo "\nTraced: the engine's spans in the sitting of {$long['answers']} answers, its first ten and last ten requests\n";
$line = "%-38s %9s %9s %9s %9s %8s %8s\n";
printf($line, 'span', 'first p50', 'p95', 'last p50', 'p95', 'queries', 'queries');
uasort($long['traced'], static fn(array $x, array $y): int => ($y['last']['p50ms'] ?? 0) <=> ($x['last']['p50ms'] ?? 0));
foreach ($long['traced'] as $name => $p) {
    $ms = static fn(string $part, string $what): string => isset($p[$part]) ? sprintf('%.1f', $p[$part][$what]) : '-';
    printf(
        $line,
        $name,
        $ms('first', 'p50ms'),
        $ms('first', 'p95ms'),
        $ms('last', 'p50ms'),
        $ms('last', 'p95ms'),
        $p['first']['queries'] ?? '-',
        $p['last']['queries'] ?? '-'
    );
}

echo "\nJudged\n";
foreach ($verdicts as $name => $verdict) {
    if (str_starts_with($name, 'oracle')) {
        foreach ($verdict['grows'] as $what) {
            $grown[] = "{$name}: {$what}";
        }
        foreach ($verdict['missing'] as $what) {
            $missing[] = "{$name}: {$what}";
        }
        echo $verdict['small'] === [] ? '' : "{$name}: read whole because small: " . implode('; ', $verdict['small']) . "\n";
    }
}
$control = $verdicts['host: usage loaded']['grows'];
echo 'Negative control, the usage loaded (its history is what it reads): ' . ($control === [] ? 'NOT FOUND TO GROW'
    : 'found to grow: ' . implode('; ', $control)) . "\n";
foreach ($grown as $what) {
    echo "GROWS WITH THE HISTORY: {$what}\n";
}
foreach ($missing as $what) {
    echo "NOT MEASURED: {$what}\n";
}
$passed = $grown === [] && $missing === [] && $control !== [];
if ($options['json'] !== '') {
    $out += ['verdicts' => $verdicts, 'grown' => $grown, 'missing' => $missing, 'control' => $control, 'passed' => $passed];
    file_put_contents((string) $options['json'], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
}
echo $passed ? "PASS: no phase of the oracle grows with the history.\n" : "FAIL\n";
exit($passed ? 0 : 1);
