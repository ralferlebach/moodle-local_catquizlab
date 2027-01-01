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
 * One Continue, then nobody: an experiment whose setups failed is set up and played to its end (#186 DoD02).
 *
 * The experiment comes from cli/seed_setup_failure.php (six strategies, one run finished, five whose materialisation
 * failed and which got the circuit breaker's reset, as on CLARA). This script presses Continue once, as a person does
 * — after reading the preview —, and from then on only runs what an installation runs: --runners parallel task
 * processes once (the five setups at the same time, with the experiment's pool), then cron as separate processes
 * every --every seconds; and watches.
 *
 * PASS (exit 0) only when, before --minutes run out:
 *   - every run is finished, every planned sitting collected (the plan, not what happened to exist), result rows there;
 *   - no question twice: per run as many questions with its ID number as items;
 *   - the finished run untouched: its sittings, people, items, activity and engine items as before (a hash);
 *   - the experiment's place in the line closed as finished, every setup task gone;
 *   - before the Continue the experiment was not "complete" and its denominator was the plan.
 * Otherwise FAIL (exit 3), with the timeline.
 *
 *     php local/catquizlab/cli/continue_check.php --experimentid=N --finishedrunid=M [--runners=5] [--minutes=60]
 *         [--every=20] [--json=/path]
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\execution_queue;
use local_catquizlab\local\experiment_continue;
use local_catquizlab\local\experiment_runner;
use local_catquizlab\local\experiment_status;
use local_catquizlab\local\registry;

[$options] = cli_get_params(['help' => false, 'experimentid' => 0, 'finishedrunid' => 0, 'runners' => 5, 'minutes' => 60,
    'every' => 20, 'json' => '', 'play-only' => false, 'played' => false], ['h' => 'help']);
$experimentid = (int) $options['experimentid'];
$finishedrunid = (int) $options['finishedrunid'];
if ($options['help'] || $experimentid <= 0 || $finishedrunid <= 0) {
    cli_writeln('php continue_check.php --experimentid=N --finishedrunid=M [--runners=5 --minutes=60 --every=20]');
    exit($options['help'] ? 0 : 1);
}
\local_catquizlab\local\cli_admin::login();
$t0 = time();
$timeline = [];
$say = static function (string $what) use (&$timeline, $t0): void {
    $line = sprintf('%+5ds  %s', time() - $t0, $what);
    $timeline[] = $line;
    cli_writeln($line);
};
$core = static function (string $script) use ($CFG): string {
    return array_values(array_filter(
        [($CFG->root ?? '') . '/admin/cli/' . $script, $CFG->dirroot . '/admin/cli/' . $script],
        static fn(string $file): bool => is_readable($file)
    ))[0] ?? '';
};
$cronlog = make_request_directory() . '/cron.log';
$cron = static function () use ($core, $cronlog): void {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($core('cron.php')) . ' --keep-alive=0 >> '
        . escapeshellarg($cronlog) . ' 2>&1');
};
$fingerprint = static function (int $runid): string {
    global $DB;

    // What a finished run is (re-audit 03.12.2026 §3.5, #186 AK06): its sittings with the hashes of their traces and
    // digests and their engine attempts, its result rows, people, items, activity and engine items; the host attempts
    // its sittings are bound to, their question usages and the CAT model's attempts of them; the people's parameters.
    $sittings = $DB->get_records(
        'local_catquizlab_attempt',
        ['runid' => $runid],
        'id',
        'id, personid, status, completionjson, engineattemptid, tracejson, digestjson'
    );
    foreach ($sittings as $s) {
        $s->tracejson = $s->tracejson === null ? null : sha1((string) $s->tracejson);
        $s->digestjson = $s->digestjson === null ? null : sha1((string) $s->digestjson);
    }
    $hosts = array_filter(array_map(static fn(\stdClass $s): int => (int) $s->engineattemptid, $sittings));
    $hostrows = $hosts === [] ? [] : $DB->get_records_list(
        'adaptivequiz_attempt',
        'id',
        array_values($hosts),
        'id',
        'id, userid, instance, uniqueid, attemptstate, questionsattempted, measure, standarderror, timecreated'
    );
    $usages = array_filter(array_map(static fn(\stdClass $h): int => (int) $h->uniqueid, $hostrows));
    $users = $DB->get_fieldset_select('local_catquizlab_person', 'moodleuserid', 'runid = ?', [$runid]);

    return sha1(json_encode([
        $sittings,
        $DB->get_records('local_catquizlab_result', ['runid' => $runid], 'id'),
        $DB->get_records('local_catquizlab_person', ['runid' => $runid], 'id', 'id, moodleuserid'),
        $DB->get_records('local_catquizlab_item', ['runid' => $runid], 'id', 'id, questionid, itemkey'),
        $DB->get_record('local_catquizlab_run', ['id' => $runid], 'id, status, testcmid, seed, cellkey'),
        $DB->get_records_sql('SELECT i.id, i.componentid, i.activeparamid FROM {local_catquiz_items} i
            JOIN {local_catquizlab_scalemap} m ON m.catscaleid = i.catscaleid WHERE m.runid = ? ORDER BY i.id', [$runid]),
        $hostrows,
        $usages === [] ? [] : $DB->get_records_list(
            'question_attempts',
            'questionusageid',
            array_values($usages),
            'id',
            'id, questionusageid, slot, questionid, responsesummary'
        ),
        $hosts === [] ? [] : $DB->get_records_list(
            'local_catquiz_attempts',
            'attemptid',
            array_values($hosts),
            'id',
            'id, attemptid, userid, status, number_of_testitems_used, personability_after_attempt'
        ),
        $users === [] ? [] : $DB->get_records_list(
            'local_catquiz_personparams',
            'userid',
            $users,
            'id',
            'id, userid, catscaleid, contextid, ability, standarderror'
        ),
    ], JSON_THROW_ON_ERROR));
};
$problems = [];

// The installation, not the experiment: ready to play, as the smoke test and one_start_check.php make it.
$base = (string) getenv('CATLAB_BASE_URL');
if ($base === '') {
    $base = (string) $CFG->wwwroot !== '' ? (string) $CFG->wwwroot : 'http://127.0.0.1:8000';
}
set_config('worker_base_url', rtrim($base, '/'), 'local_catquizlab');
$node = (string) getenv('CATLAB_NODE');
if ($node === '') {
    $node = trim((string) @exec('command -v node 2>/dev/null'));
}
if ($node !== '' && is_executable($node)) {
    set_config('worker_node_path', $node, 'local_catquizlab');
}
\local_catquizlab\local\setup_wizard::run(true);
if (
    !\local_catquizlab\local\system_health::worker_modules_installed()
        || !\local_catquizlab\local\worker_runtime::browser_present()
) {
    \local_catquizlab\local\worker_runtime::ensure();
}

// Option --play-only: the run that worked, played for real first (#186 DoD02, re-audit 05.12.2026 §4: no protection claimed
// for a run finished by a status alone): the experiment in the line, cron and the workers, until it is finished with its
// traces and results. Then what the operator did on CLARA to the five failed setups: the breaker's reset.
if (!empty($options['play-only'])) {
    $queued = execution_queue::enqueue($experimentid);
    execution_queue::advance_now('continue-check-play');
    $say('played run ' . $finishedrunid . ': in the line ' . json_encode(array_intersect_key($queued, array_flip(['ok',
        'reason', 'place']))));
    $playdeadline = time() + 60 * max(1, (int) $options['minutes']);
    while (
        time() < $playdeadline
            && (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $finishedrunid]) !== registry::STATUS_FINISHED
    ) {
        $cron();
        sleep(max(5, (int) $options['every']));
    }
    $playedtraces = $DB->count_records_select(
        'local_catquizlab_attempt',
        'runid = ? AND COALESCE(tracebytes, 0) > 0',
        [$finishedrunid]
    );
    $playedsittings = $DB->count_records('local_catquizlab_attempt', ['runid' => $finishedrunid]);
    $playedresults = $DB->count_records('local_catquizlab_result', ['runid' => $finishedrunid]);
    $say("played run {$finishedrunid}: status " . $DB->get_field('local_catquizlab_run', 'status', ['id' => $finishedrunid])
        . ", {$playedtraces}/{$playedsittings} sittings with a trace, {$playedresults} result rows");
    if (
        (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $finishedrunid]) !== registry::STATUS_FINISHED
            || $playedsittings === 0 || $playedtraces !== $playedsittings || $playedresults === 0
    ) {
        cli_writeln('FAIL: the run to protect was not played to its end with traces and results');
        exit(1);
    }
    foreach (
        $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ? AND id <> ?', [$experimentid,
            $finishedrunid]) as $runid
    ) {
        $reset = \local_catquizlab\local\circuit_breaker::reset_and_continue((int) $runid);
        $say("run {$runid}: breaker reset " . (!empty($reset['ok']) ? 'done' : 'refused: ' . ($reset['reason'] ?? '')));
    }
    $DB->delete_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run']);
    cli_writeln('PLAYED');
    exit(0);
}

// Before: what a person sees.
$before = $fingerprint($finishedrunid);
$status = experiment_status::snapshot($experimentid, true);
if ($status === null) {
    cli_error("No experiment {$experimentid}.");
}
$say("before: phase {$status['phase']}, {$status['sittings']}, next {$status['next']['kind']}");
if (in_array($status['phase'], ['complete', 'completefailures'], true)) {
    $problems[] = 'before the Continue the experiment read ' . $status['phase'];
}
$preview = experiment_continue::preview($experimentid);
foreach ($preview['runs'] as $run) {
    $say(sprintf(
        '  run %d %s: %s, setup %s, %d/%d sittings%s',
        $run['runid'],
        $run['cellkey'],
        $run['statuslabel'],
        $run['setup'],
        $run['sittings'],
        $run['planned'],
        ' → ' . $run['action'] . ($run['blocker'] !== '' ? ': '
        . $run['blocker'] : '')
    ));
}
$plannedtotal = (int) $preview['totals']['planned'];
if ((int) $status['total'] !== $plannedtotal) {
    $problems[] = "denominator before the Continue {$status['total']}, planned {$plannedtotal}";
}

// A person: Continue, once.
$result = experiment_continue::continue($experimentid);
$say('continue: ' . json_encode(array_diff_key($result, ['queue' => 1])));
if (empty($result['ok'])) {
    $problems[] = 'continue refused: ' . $result['reason'];
}

// Nobody from here on: the setups in parallel task processes, then cron.
$adhoc = $core('adhoc_task.php');
/** @var list<array{0: resource, 1: array<int, resource>}> $processes */
$processes = [];
for ($i = 0; $i < max(1, (int) $options['runners']); $i++) {
    $handle = proc_open(
        [PHP_BINARY, $adhoc, '--execute', '--classname=\\local_catquizlab\\task\\orchestrate_run'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($handle)) {
        cli_error('Could not start a task runner.');
    }
    $processes[] = [$handle, $pipes];
}
$tasklog = '';
foreach ($processes as [$handle, $pipes]) {
    $tasklog .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($handle);
}
$setups = substr_count($tasklog, 'setup ok');
$say("setup tasks in {$options['runners']} parallel processes: {$setups} 'setup ok'");
$deadline = $t0 + 60 * max(1, (int) $options['minutes']);
$phase = '';
while (time() < $deadline) {
    experiment_status::reset();
    $status = experiment_status::snapshot($experimentid, true);
    if ($status === null) {
        cli_error("The experiment {$experimentid} is gone.");
    }
    if ($status['phase'] !== $phase) {
        $phase = $status['phase'];
        $say("phase {$phase} — {$status['sittings']}");
    }
    if ((int) $status['total'] !== $plannedtotal) {
        $problems[] = "denominator {$status['total']} at phase {$phase}, planned {$plannedtotal}";
        break;
    }
    if (
        in_array($phase, ['complete', 'completefailures', 'blocked', 'stopped'], true)
            && experiment_runner::state($experimentid)['state'] !== experiment_runner::STATE_RUNNING
    ) {
        break;
    }
    $cron();
    sleep(max(5, (int) $options['every']));
}

// The verdict.
$runner = experiment_runner::state($experimentid);
if ($runner['state'] !== experiment_runner::STATE_FINISHED) {
    $problems[] = 'not finished: ' . $runner['state'] . ' (' . $phase . ')';
}
$collected = (int) $runner['attempts']['collected'];
if ($collected !== $plannedtotal) {
    $problems[] = "sittings collected {$collected} of {$plannedtotal} planned";
}
$runs = $DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC', 'id');
$perrun = [];
foreach (array_map('intval', array_keys($runs)) as $runid) {
    $items = $DB->count_records('local_catquizlab_item', ['runid' => $runid]);
    $questions = $DB->count_records_select('question_bank_entries', $DB->sql_like('idnumber', ':p'), ['p' => 'r' . $runid . '-%']);
    $results = $DB->count_records('local_catquizlab_result', ['runid' => $runid]);
    $traces = $DB->count_records_select('local_catquizlab_attempt', "runid = ? AND COALESCE(tracebytes, 0) > 0", [$runid]);
    $perrun[$runid] = ['items' => $items, 'questions' => $questions, 'results' => $results, 'traces' => $traces];
    if ($questions !== $items) {
        $problems[] = "run {$runid}: {$questions} questions for {$items} items";
    }
    // The protected run too, when it was played (--played, after --play-only): its results are there, unchanged.
    if (($runid !== $finishedrunid || !empty($options['played'])) && $results === 0) {
        $problems[] = "run {$runid}: no result rows";
    }
    $say(sprintf(
        'run %d: %d items, %d questions, %d result rows, %d sittings with a trace',
        $runid,
        $items,
        $questions,
        $results,
        $traces
    ));
}
if ($fingerprint($finishedrunid) !== $before) {
    $problems[] = "the finished run {$finishedrunid} changed";
}
$entry = $DB->get_records('local_catquizlab_execqueue', ['experimentid' => $experimentid], 'id DESC', '*', 0, 1);
$entry = reset($entry);
if (!$entry || $entry->state !== execution_queue::FINISHED) {
    $problems[] = 'its place in the line is ' . ($entry ? $entry->state . ' (' . $entry->reason . ')' : 'gone');
}
$left = $DB->count_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run']);
if ($left > 0) {
    $problems[] = "{$left} setup task(s) left";
}
$say(sprintf('end: %s, %d/%d sittings, line %s', $runner['state'], $collected, $plannedtotal, $entry ? $entry->state : '-'));
foreach ($problems as $problem) {
    cli_writeln('  FAIL: ' . $problem);
}
if ((string) $options['json'] !== '') {
    file_put_contents((string) $options['json'], json_encode(['experimentid' => $experimentid, 'finishedrunid' => $finishedrunid,
        'preview' => $preview, 'continue' => $result, 'runs' => $perrun, 'timeline' => $timeline, 'problems' => $problems,
        'tasklog' => \core_text::substr($tasklog, 0, 20000)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}
cli_writeln($problems === [] ? 'PASS: one Continue, everything else by itself.' : 'FAIL');
exit($problems === [] ? 0 : 3);
