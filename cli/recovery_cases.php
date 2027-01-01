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
 * The recovery cases of #186 DoD02 on a real site (re-audit 03.12.2026 §3.5), for an experiment of
 * cli/seed_setup_failure.php (six strategies, one run finished, five whose setup failed and which got the breaker's
 * reset). For a CI site only: it deletes and breaks what it is told to, in that experiment.
 *
 * --cases=missingcell,noactivity,noperson  — before the one Continue of cli/continue_check.php, each on its own run:
 *   missingcell  a planned run whose row is gone: deleted with everything it had (purger::delete_run, deep), as a
 *                cell the experiment never created;
 *   noactivity   a run set up for real (ready, with its sittings) whose activity then goes (the course module
 *                deleted): ready only with its evidence;
 *   noperson     a run set up for real one of whose people then goes (the person row deleted), the setup ended as
 *                failed: what a setup that got as far as the sittings and died there leaves.
 *   Printed per run before and after: the setup evidence (state, missing). Exit 3 when a case could not be made.
 *
 * --cases=crash  — a Continue whose process dies right after the first reset of a failed setup: the Continue runs in a
 *   child process that kills itself (SIGKILL) at experiment_continue's fault point "afterreset" — the run reset, its
 *   intent written before, not started. Only on a site whose configuration says it is a test site
 *   ($CFG->local_catquizlab_testfaults: config.php, or admin/cli/cfg.php --name=local_catquizlab_testfaults --set=1).
 *   Then nobody but the installation: cron as separate processes every --every seconds, for at most
 *   --minutes, and no second Continue. PASS (exit 0) when the crashed run is set up by the line alone (ready, its
 *   setup evidence complete, no question twice) and the finished run is untouched; the four runs the dead Continue
 *   never reached stay as they were (failed, for the next Continue). Otherwise FAIL (exit 3), with the timeline.
 *
 *     php local/catquizlab/cli/recovery_cases.php --experimentid=N --finishedrunid=M --cases=… [--minutes=30]
 *         [--every=20] [--json=/path]
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\experiment_continue;
use local_catquizlab\local\registry;
use local_catquizlab\local\setup_evidence;

[$options] = cli_get_params(['help' => false, 'experimentid' => 0, 'finishedrunid' => 0, 'cases' => '',
    'minutes' => 30, 'every' => 20, 'json' => '', 'child' => false, 'crash' => false], ['h' => 'help']);
$experimentid = (int) $options['experimentid'];
$finishedrunid = (int) $options['finishedrunid'];
$cases = array_values(array_filter(array_map('trim', explode(',', (string) $options['cases']))));
if (
    $options['help'] || $experimentid <= 0 || ($finishedrunid <= 0 && empty($options['child'])) || ($cases === []
        && empty($options['child']))
) {
    cli_writeln('php recovery_cases.php --experimentid=N --finishedrunid=M --cases=missingcell,noactivity,noperson|crash');
    exit($options['help'] ? 0 : 1);
}
\local_catquizlab\local\cli_admin::login();

// The child: one Continue, as a person presses it; with --crash dying right after its first reset.
if (!empty($options['child'])) {
    if (!empty($options['crash'])) {
        experiment_continue::simulate('afterreset', static function (): void {
            cli_writeln('KILLED after the reset');
            if (function_exists('posix_kill')) {
                posix_kill((int) getmypid(), 9);
            }
            exec('kill -9 ' . getmypid());
        });
    }
    $result = experiment_continue::continue($experimentid);
    cli_writeln('continue: ' . json_encode(array_diff_key($result, ['queue' => 1])));
    exit(0);
}

$t0 = time();
$timeline = [];
$problems = [];
$say = static function (string $what) use (&$timeline, $t0): void {
    $line = sprintf('%+5ds  %s', time() - $t0, $what);
    $timeline[] = $line;
    cli_writeln($line);
};
$evidence = static function (int $runid): string {
    $e = setup_evidence::of_run($runid);

    return $e['state'] . ($e['missing'] === [] ? '' : ' (missing ' . implode(', ', $e['missing']) . ')');
};
$status = static function (int $runid): int {
    global $DB;

    return (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
};
$fingerprint = static function (int $runid): string {
    global $DB;

    return sha1((string) json_encode([
        $DB->get_records(
            'local_catquizlab_attempt',
            ['runid' => $runid],
            'id',
            'id, status, personid, executionid, tracebytes, digestbytes, engineattemptid'
        ),
        $DB->get_records('local_catquizlab_person', ['runid' => $runid], 'id', 'id, moodleuserid'),
        $DB->get_records('local_catquizlab_item', ['runid' => $runid], 'id', 'id, questionid, itemkey'),
        $DB->get_records('local_catquizlab_result', ['runid' => $runid], 'id'),
        $DB->get_record('local_catquizlab_run', ['id' => $runid], 'id, status, testcmid, seed, cellkey'),
    ]));
};
// A setup as the setup task does it (with the engine's transient answers tried again), for the cases that need a run
// with its sittings, people and activity before something of it goes.
$setup = static function (int $runid): array {
    \local_catquizlab\local\run_lifecycle::set_status($runid, registry::STATUS_SCHEDULED, 'recovery_cases');
    for ($try = 0; $try <= 10; $try++) {
        $result = \local_catquizlab\local\run_orchestrator::setup($runid);
        if (empty($result['transient'])) {
            break;
        }
    }

    return $result;
};
$runs = array_map('intval', array_keys($DB->get_records(
    'local_catquizlab_run',
    ['experimentid' => $experimentid],
    'id ASC',
    'id'
)));
$open = array_values(array_filter($runs, static fn(int $id): bool => $id !== $finishedrunid));
$finishedbefore = $fingerprint($finishedrunid);
$report = ['experimentid' => $experimentid, 'finishedrunid' => $finishedrunid, 'cases' => []];

if ($cases !== ['crash']) {
    if (in_array('crash', $cases, true)) {
        cli_error('crash is a case of its own (an experiment of its own)');
    }
    foreach ($cases as $i => $case) {
        $runid = $open[$i] ?? 0;
        if ($runid === 0) {
            $problems[] = "{$case}: no run left for it";
            continue;
        }
        $before = $evidence($runid);
        $sittings = $DB->count_records('local_catquizlab_attempt', ['runid' => $runid]);
        switch ($case) {
            case 'missingcell':
                $cell = (string) $DB->get_field('local_catquizlab_run', 'cellkey', ['id' => $runid]);
                \local_catquizlab\local\purger::delete_run($runid, true, true);
                $gone = !$DB->record_exists('local_catquizlab_run', ['id' => $runid]);
                $state = \local_catquizlab\local\experiment_runner::state($experimentid);
                $say("missingcell: run {$runid} (cell {$cell}, {$sittings} sittings) deleted with all it had: "
                    . ($gone ? 'gone' : 'STILL THERE') . "; the experiment's plan: {$state['runs']['total']} runs, "
                    . "{$state['runs']['missing']} missing, {$state['attempts']['planned']} sittings planned");
                if (!$gone || (int) $state['runs']['missing'] !== 1) {
                    $problems[] = 'missingcell: the cell is not missing in the plan';
                }
                $report['cases'][$case] = ['runid' => $runid, 'cellkey' => $cell, 'before' => $before,
                    'missing' => (int) $state['runs']['missing']];
                break;
            case 'noactivity':
                // Set up for real, ready as the setup leaves it; then its activity goes. Ready only with its evidence.
                $built = $setup($runid);
                \local_catquizlab\local\run_lifecycle::provisioned(
                    $runid,
                    !empty($built['ok']),
                    (string) ($built['reason'] ?? '')
                );
                $sittings = $DB->count_records('local_catquizlab_attempt', ['runid' => $runid]);
                $cmid = (int) $DB->get_field('local_catquizlab_run', 'testcmid', ['id' => $runid]);
                if ($cmid > 0 && $DB->record_exists('course_modules', ['id' => $cmid])) {
                    \local_catquizlab\local\core_compat::delete_module($cmid);
                }
                $after = $evidence($runid);
                $say("noactivity: run {$runid} set up (" . (!empty($built['ok']) ? 'ok' : 'NOT ok: ' . ($built['reason'] ?? ''))
                    . ", status {$status($runid)}, {$sittings} sittings), activity cm {$cmid} deleted: before "
                    . "{$before}, after {$after}");
                if ($sittings === 0 || setup_evidence::of_run($runid)['missing'] === [] || $cmid === 0) {
                    $problems[] = "noactivity: run {$runid} not a run with sittings and no activity ({$after})";
                }
                $report['cases'][$case] = ['runid' => $runid, 'cmid' => $cmid, 'sittings' => $sittings,
                    'before' => $before, 'after' => $after];
                break;
            case 'noperson':
                // Set up for real, then one of its people goes and the setup ends as failed: what a setup that got
                // as far as the sittings and died there leaves.
                $built = $setup($runid);
                \local_catquizlab\local\run_lifecycle::provisioned($runid, false, 'recovery_cases: a person gone');
                $sittings = $DB->count_records('local_catquizlab_attempt', ['runid' => $runid]);
                $person = $DB->get_records('local_catquizlab_person', ['runid' => $runid], 'id ASC', 'id', 0, 1);
                $personid = $person === [] ? 0 : (int) reset($person)->id;
                if ($personid > 0) {
                    $DB->delete_records('local_catquizlab_person', ['id' => $personid]);
                }
                $after = $evidence($runid);
                $say("noperson: run {$runid} set up (" . (!empty($built['ok']) ? 'ok' : 'NOT ok: ' . ($built['reason'] ?? ''))
                    . ", {$sittings} sittings), person " . $personid . " deleted, ended as failed: "
                    . "before {$before}, after {$after}");
                if ($sittings === 0 || $person === [] || setup_evidence::of_run($runid)['missing'] === []) {
                    $problems[] = "noperson: run {$runid} not a run with sittings and a person missing ({$after})";
                }
                $report['cases'][$case] = ['runid' => $runid, 'sittings' => $sittings, 'before' => $before,
                    'after' => $after];
                break;
            default:
                $problems[] = "unknown case {$case}";
        }
    }
} else {
    // The crash. Which run the Continue rebuilds first, and what the others are.
    $before = [];
    foreach ($open as $runid) {
        $before[$runid] = ['status' => $status($runid), 'fingerprint' => $fingerprint($runid)];
    }
    $say('before: ' . json_encode(array_map(static fn(array $b): int => $b['status'], $before)));
    // The Continue in a process of its own that dies right after the first reset, killed as a dying process is
    // (SIGKILL: no shutdown handler, nothing released by it). The site must say that it is a test site
    // ($CFG->local_catquizlab_testfaults), or the fault is refused and the Continue fails before it does anything.
    $child = proc_open(
        [PHP_BINARY, __FILE__, '--child', '--crash', '--experimentid=' . $experimentid],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($child)) {
        cli_error('The crashing child could not be started.');
    }
    $pid = proc_get_status($child)['pid'];
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($child);
    $killed = $exit === 137 || $exit === 9 || $exit === -1 || str_contains($out, 'KILLED');
    // What the dead process left.
    $reset = array_values(array_filter($open, static fn(int $id): bool => $status($id) === registry::STATUS_DRAFT
        && $before[$id]['status'] !== registry::STATUS_DRAFT));
    $marked = experiment_continue::marked_drafts($experimentid);
    $queued = \local_catquizlab\local\execution_queue::state_of($experimentid);
    $tasks = $DB->count_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run']);
    $say(sprintf(
        'the Continue (pid %d) died after the first reset (exit %d%s): reset to draft %s, marked drafts %d, '
            . 'setup tasks %d, in the line: %s',
        $pid,
        $exit,
        $killed ? ', killed' : ', NOT KILLED: ' . trim($out),
        json_encode($reset),
        $marked,
        $tasks,
        $queued === null ? 'no' : json_encode($queued)
    ));
    if (!$killed || count($reset) !== 1 || $marked < 1 || $queued === null) {
        $problems[] = 'the crash was not the one asked for: killed ' . json_encode($killed) . ', reset '
            . json_encode($reset) . ", marked {$marked}, in the line " . json_encode($queued !== null);
    }
    $crashed = $reset[0] ?? 0;
    $report['cases']['crash'] = ['pid' => $pid, 'exit' => $exit, 'killed' => $killed, 'reset' => $reset,
        'marked' => $marked, 'tasks' => $tasks, 'queued' => $queued];

    // Nobody but the installation: cron, no second Continue.
    $core = array_values(array_filter(
        [($CFG->root ?? '') . '/admin/cli/cron.php', $CFG->dirroot . '/admin/cli/cron.php'],
        static fn(string $file): bool => is_readable($file)
    ))[0] ?? '';
    $cronlog = make_request_directory() . '/cron.log';
    $deadline = time() + 60 * max(1, (int) $options['minutes']);
    $ready = false;
    while ($crashed > 0 && time() < $deadline) {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($core) . ' --keep-alive=0 >> ' . escapeshellarg($cronlog)
            . ' 2>&1');
        if (
            in_array(
                $status($crashed),
                [registry::STATUS_READY, registry::STATUS_RUNNING, registry::STATUS_FINISHED],
                true
            ) && setup_evidence::of_run($crashed)['missing'] === []
        ) {
            $ready = true;
            break;
        }
        sleep(max(5, (int) $options['every']));
    }
    $say("crashed run {$crashed}: status " . ($crashed > 0 ? $status($crashed) : '-') . ', setup '
        . ($crashed > 0 ? $evidence($crashed) : '-') . ' — ' . ($ready ? 'set up by the line alone' : 'NOT set up'));
    if (!$ready) {
        $problems[] = "the crashed run {$crashed} was not set up by the line";
    } else {
        $items = $DB->count_records('local_catquizlab_item', ['runid' => $crashed]);
        $questions = $DB->count_records_select(
            'question_bank_entries',
            $DB->sql_like('idnumber', ':p'),
            ['p' => 'r' . $crashed . '-%']
        );
        $say("crashed run {$crashed}: {$items} items, {$questions} questions with its ID number");
        if ($items !== $questions) {
            $problems[] = "crashed run {$crashed}: {$questions} questions for {$items} items";
        }
    }
    // The runs the dead Continue never reached: as they were.
    foreach ($open as $runid) {
        if ($runid === $crashed) {
            continue;
        }
        if ($fingerprint($runid) !== $before[$runid]['fingerprint']) {
            $problems[] = "run {$runid}, not reached by the dead Continue, changed";
        }
    }
    $report['cases']['crash']['ready'] = $ready;
}

if ($fingerprint($finishedrunid) !== $finishedbefore) {
    $problems[] = "the finished run {$finishedrunid} changed";
}
$report['problems'] = $problems;
$report['timeline'] = $timeline;
if ((string) $options['json'] !== '') {
    file_put_contents((string) $options['json'], json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}
if ($problems !== []) {
    cli_writeln('FAIL: ' . implode('; ', $problems));
    exit(3);
}
cli_writeln('PASS');
exit(0);
