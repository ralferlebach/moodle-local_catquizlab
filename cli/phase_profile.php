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
 * Two sources, never mixed:
 *
 * - replayed: the lab's and the host's own steps of an answer on the sitting's real question usage, each in a transaction
 *   that is rolled back — the oracle whole (its web service function, lease and lock included) and by part (binding,
 *   config/person/item, computing), the usage loaded, a question rendered, one answered and the usage saved. Wall time,
 *   database time, queries, the PHP peak above the start, and — counted apart from the timed samples — the rows the
 *   database read from its tables, the rows it returned and the tables it read from end to end.
 * - the oracle's REST call as a request, in three steps that contain each other: refused for want of a token (the web
 *   server, PHP and Moodle's setup), refused at the function's first check (and the token, its user and rights, the
 *   service), answered (and the oracle). What each step adds is the cost of its part; the last is the whole call.
 * - traced: the engine's own spans of the sitting's requests as they were (local_catquiz attempttrace on while played):
 *   selection, estimation, progress, feedback; the first and the last requests of the sitting apart.
 *
 * For every phase the growth from the shortest history to the longest. The oracle's phases must not grow with it: exit 1
 * where their queries or the rows read do, or their median time more than doubles (and by more than 5 ms). The host's own
 * steps (a usage is loaded and saved whole by Moodle core) are reported, not judged.
 *
 *     php cli/phase_profile.php --experimentids=E1,E2,… [--repeat=15] [--json=FILE]
 *
 * What a phase writes is rolled back. For the answered REST call, another process, the sitting is put in play and back as
 * it was. For a test site with nothing else running: the rows of a REST call are counted by the server's statistics.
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

[$options] = cli_get_params(['help' => false, 'experimentids' => '', 'repeat' => 15, 'json' => ''], ['h' => 'help']);
if ($options['help'] || $options['experimentids'] === '') {
    echo "php cli/phase_profile.php --experimentids=E1,E2,… [--repeat=15] [--json=FILE] (see the file header)\n";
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
$measure = static function (callable $phase, ?callable $before = null) use ($DB, $repeat, $quantile): array {
    $samples = ['wall' => [], 'db' => [], 'reads' => [], 'writes' => [], 'peak' => []];
    for ($i = 0; $i <= $repeat; $i++) {
        $transaction = $DB->start_delegated_transaction();
        $given = $before !== null ? $before() : null;
        gc_collect_cycles();
        // From PHP 8.2 on; before it the peak is the request's so far, and the figure an upper bound.
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $at = [memory_get_usage(), $DB->perf_get_reads(), $DB->perf_get_writes(), $DB->perf_get_queries_time(), hrtime(true)];
        $phase($given);
        $wall = (hrtime(true) - $at[4]) / 1e6;
        $now = [memory_get_peak_usage(), $DB->perf_get_reads(), $DB->perf_get_writes(), $DB->perf_get_queries_time()];
        try {
            $transaction->rollback(new \moodle_exception('error'));
        } catch (\moodle_exception $e) {
            unset($e);
        }
        if ($i === 0) {
            // The first fills PHP's and Moodle's static caches: not a sample.
            continue;
        }
        $samples['wall'][] = $wall;
        $samples['db'][] = 1000 * ($now[3] - $at[3]);
        $samples['reads'][] = $now[1] - $at[1];
        $samples['writes'][] = $now[2] - $at[2];
        $samples['peak'][] = ($now[0] - $at[0]) / 1048576;
    }
    return ['p50ms' => round($quantile($samples['wall'], 0.5), 3), 'p95ms' => round($quantile($samples['wall'], 0.95), 3),
        'dbms' => round($quantile($samples['db'], 0.5), 3), 'reads' => $quantile($samples['reads'], 0.5),
        'writes' => $quantile($samples['writes'], 0.5), 'peakmib' => round($quantile($samples['peak'], 1.0), 2), 'n' => $repeat];
};

$profile = static fn(callable $phase, ?callable $before = null): array => $measure($phase, $before)
    + phase_rows::of($phase, $before);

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
$base = rtrim((string) (get_config('local_catquizlab', 'worker_base_url') ?: $CFG->wwwroot), '/');
// The oracle's web service as a request; its answer must have this key, with this value where one is given.
$rest = static function (array $args, string $key, mixed $value = null) use ($base): bool {
    $curl = new \curl(['ignoresecurity' => true]);
    $answer = json_decode((string) $curl->post($base . '/webservice/rest/server.php', $args + ['moodlewsrestformat' => 'json',
        'wsfunction' => 'local_catquizlab_oracle_answer', 'runid' => 1, 'questionid' => 0, 'attemptid' => 0, 'qubaid' => 0,
        'slot' => 0, 'workerid' => 'phase-profile', 'executionid' => 1]), true);
    if (!is_array($answer) || !array_key_exists($key, $answer) || ($value !== null && $answer[$key] !== $value)) {
        unset($args['wstoken']);
        cli_error('The REST call was not answered as expected: ' . json_encode([$args, $answer]));
    }
    return true;
};
$method = static function (string $name): \ReflectionMethod {
    $method = new \ReflectionMethod(oracle_answer::class, $name);
    $method->setAccessible(true);
    return $method;
};

$out = ['site' => ['db' => $DB->get_dbfamily(), 'moodle' => $CFG->release, 'php' => PHP_VERSION,
    'local_catquizlab' => get_config('local_catquizlab', 'version'), 'local_catquiz' => get_config('local_catquiz', 'version'),
    'mod_adaptivequiz' => get_config('mod_adaptivequiz', 'version')], 'repeat' => $repeat, 'histories' => []];
$rests = [];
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
    $presented = static fn(): array => oracle_binding::presented(
        (int) $sitting->runid,
        (int) $sitting->id,
        $qubaid,
        $slot,
        0,
        'phase-profile',
        $executionid
    );
    $phases = [];
    $phases['oracle: whole function'] = $profile(static function () use ($sitting, $qubaid, $slot, $executionid): void {
        $sittingid = (int) $sitting->id;
        $answer = oracle_answer::execute((int) $sitting->runid, 0, $sittingid, $qubaid, $slot, 'phase-profile', $executionid);
        if (empty($answer['ready'])) {
            cli_error('The oracle did not answer: ' . json_encode($answer));
        }
    }, $inplay);
    $phases['oracle: binding and lookup'] = $profile($presented, $inplay);
    $phases['oracle: config, person, item'] = $profile(
        static fn(array $p): mixed => $method('resolve')->invoke(null, $p['run'], $p['person'], $p['questionid']),
        static function () use ($inplay, $presented): array {
            $inplay();
            return $presented();
        }
    );
    $phases['oracle: computing'] = $profile(
        static fn(array $p): mixed => $method('compute')->invoke(null, $p[0]['run'], $p[0]['questionid'], $p[1]),
        static function () use ($inplay, $presented, $method): array {
            $inplay();
            $p = $presented();
            return [$p, $method('resolve')->invoke(null, $p['run'], $p['person'], $p['questionid'])];
        }
    );
    if ($token !== '') {
        $none = static fn(): bool => $rest([], 'errorcode');
        $refused = static fn(): bool => $rest(['wstoken' => $token], 'ready', false);
        $played = static fn(): bool => $rest(['wstoken' => $token, 'runid' => (int) $sitting->runid,
            'attemptid' => (int) $sitting->id, 'qubaid' => $qubaid, 'slot' => $slot, 'executionid' => $executionid], 'ready', true);
        $phases['REST: no token'] = $measure($none) + phase_rows::of_request($none);
        $phases['REST: token, refused'] = $measure($refused) + phase_rows::of_request($refused);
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
        $back = static function () use ($DB, &$was): void {
            foreach ($was as $table => $record) {
                $DB->update_record($table, $record);
            }
            $was = [];
        };
        \core_shutdown_manager::register_function($back);
        $inplay();
        $phases['REST: answered, the whole call'] = $measure($played) + phase_rows::of_request($played);
        $setup = $phases['REST: no token']['p50ms'];
        $auth = $phases['REST: token, refused']['p50ms'];
        $whole = $phases['REST: answered, the whole call']['p50ms'];
        $rests[$answers] = ['setupms' => $setup, 'authms' => round($auth - $setup, 3), 'oraclems' => round($whole - $auth, 3),
            'wholems' => $whole];
        $back();
    }
    $load = static fn(): \question_usage_by_activity => \question_engine::load_questions_usage_by_activity($qubaid);
    $phases['host: usage loaded'] = $profile($load);
    $phases['host: one question rendered'] = $profile(static function (\question_usage_by_activity $quba) use ($slot): void {
        $display = new \question_display_options();
        $display->context = $quba->get_owning_context();
        $quba->render_question($slot, $display);
    }, $load);
    $answered = static function (\question_usage_by_activity $quba) use ($slot): void {
        $question = $quba->get_question($slot);
        $next = $quba->add_question($question);
        $quba->start_question($next);
        $quba->process_action($next, (array) $quba->get_correct_response($next));
        $quba->finish_question($next);
        \question_engine::save_questions_usage_by_activity($quba);
    };
    $phases['host: next question, answered, saved'] = $profile($answered, $load);

    // The engine's requests of this very sitting, as they were: the first ten that chose a next question, the last ten.
    $traced = [];
    $spans = [];
    if (\local_catquizlab\local\engine_perf::available()) {
        $rows = array_values($DB->get_records(
            'local_catquiz_trace',
            ['adaptiveattemptid' => $sitting->engineattemptid],
            'id',
            'id, kind, requestms, dbqueries, spans'
        ));
        foreach (['first' => array_slice($rows, 1, 10), 'last' => array_slice($rows, -11, 10)] as $part => $some) {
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
        foreach ($traced as $name => $parts) {
            foreach ($parts as $part => $values) {
                $spans[$name][$part] = ['n' => count($values['ms']), 'p50ms' => round($quantile($values['ms'], 0.5), 2),
                    'p95ms' => round($quantile($values['ms'], 0.95), 2), 'queries' => $quantile($values['queries'], 0.5)];
            }
        }
    }
    $out['histories'][$answers] = ['sitting' => (int) $sitting->id, 'answers' => $answers, 'slots' => $slot, 'phases' => $phases,
        'traced' => $spans];
}

$lengths = array_keys($out['histories']);
$short = $out['histories'][$lengths[0]];
$long = $out['histories'][end($lengths)];
$grown = [];
echo 'Replayed, by answers in the history (' . $repeat . " samples each, rolled back)\n";
printf(
    "%-38s %-7s %9s %9s %9s %7s %7s %9s %10s %10s\n",
    'phase',
    'answers',
    'p50 ms',
    'p95 ms',
    'db ms',
    'reads',
    'writes',
    'peak MiB',
    'rows read',
    'returned'
);
foreach ($short['phases'] as $name => $a) {
    $b = $a;
    foreach ($out['histories'] as $answers => $history) {
        $b = $history['phases'][$name] ?? $b;
        $p = $b;
        printf(
            "%-38s %-7d %9.2f %9.2f %9.2f %7s %7d %9.2f %10s %10s\n",
            $name,
            $answers,
            $p['p50ms'],
            $p['p95ms'],
            $p['dbms'],
            $p['queries'] ?? $p['reads'],
            $p['writes'],
            $p['peakmib'],
            $p['rowsread'] ?? '-',
            $p['rowsreturned'] ?? '-'
        );
    }
    $out['growth'][$name] = ['msperanswer' => round(($b['p50ms'] - $a['p50ms']) / max(1, $long['answers'] - $short['answers']), 5),
        'readsperanswer' => round(($b['reads'] - $a['reads']) / max(1, $long['answers'] - $short['answers']), 5),
        'rowsperanswer' => $a['rowsread'] === null || $b['rowsread'] === null ? null
            : round(($b['rowsread'] - $a['rowsread']) / max(1, $long['answers'] - $short['answers']), 5)];
    printf(
        "%-38s growth: %+.4f ms, %+.4f queries and %s rows read per answer of history\n",
        '',
        $out['growth'][$name]['msperanswer'],
        $out['growth'][$name]['readsperanswer'],
        $out['growth'][$name]['rowsperanswer'] === null ? '-' : sprintf('%+.4f', $out['growth'][$name]['rowsperanswer'])
    );
    if (str_starts_with($name, 'oracle')) {
        if ($b['reads'] > $a['reads']) {
            $grown[] = "{$name}: {$a['reads']} → {$b['reads']} reads";
        }
        if ($b['rowsread'] > $a['rowsread']) {
            $grown[] = "{$name}: {$a['rowsread']} → {$b['rowsread']} rows read";
        }
        if ($b['p50ms'] > 2 * $a['p50ms'] && $b['p50ms'] > $a['p50ms'] + 5) {
            $grown[] = "{$name}: {$a['p50ms']} → {$b['p50ms']} ms";
        }
    }
}
echo "\nRows read in the sitting of {$long['answers']} answers, by table; tables read from end to end (a planner does that of its"
    . " own accord\nwith a table of a few pages, whatever index there is: see the rows)\n";
foreach ($long['phases'] as $name => $p) {
    if ($p['tables'] !== [] || $p['scans'] !== []) {
        $said = static fn(array $of): string => implode(', ', array_map(
            static fn(string $table, int $n): string => $table . ' ' . $n,
            array_map('strval', array_keys($of)),
            $of
        ));
        printf("%-38s %s%s\n", $name, $said($p['tables']), $p['scans'] === [] ? '' : ' | whole table: ' . $said($p['scans']));
    }
}
if ($rests !== []) {
    echo "\nThe oracle's REST call, broken down (medians; each step less the one it contains)\n";
    printf("%-8s %14s %18s %14s %14s\n", 'answers', 'server, setup', 'token, user, rights', 'the oracle', 'whole call');
    foreach ($rests as $answers => $r) {
        printf("%-8d %14.2f %18.2f %14.2f %14.2f\n", $answers, $r['setupms'], $r['authms'], $r['oraclems'], $r['wholems']);
    }
}
echo "\nTraced: the engine's spans in the sitting of {$long['answers']} answers, its first ten and last ten requests\n";
printf("%-38s %9s %9s %9s %9s %8s %8s\n", 'span', 'first p50', 'p95', 'last p50', 'p95', 'queries', 'queries');
uasort($long['traced'], static fn(array $x, array $y): int => ($y['last']['p50ms'] ?? 0) <=> ($x['last']['p50ms'] ?? 0));
foreach ($long['traced'] as $name => $p) {
    printf(
        "%-38s %9.1f %9.1f %9.1f %9.1f %8d %8d\n",
        $name,
        $p['first']['p50ms'] ?? 0,
        $p['first']['p95ms'] ?? 0,
        $p['last']['p50ms'] ?? 0,
        $p['last']['p95ms'] ?? 0,
        $p['first']['queries'] ?? 0,
        $p['last']['queries'] ?? 0
    );
}
if ($options['json'] !== '') {
    $out += ['rest' => $rests, 'grown' => $grown];
    file_put_contents((string) $options['json'], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
}
foreach ($grown as $what) {
    echo "GROWS WITH THE HISTORY: {$what}\n";
}
echo $grown === [] ? "PASS: no phase of the oracle grows with the history.\n" : "FAIL\n";
exit($grown === [] ? 0 : 1);
