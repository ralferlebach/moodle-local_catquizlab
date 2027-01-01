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
 * An experiment caught in one state of its execution, for the progress interface test (#125, #128).
 *
 * Two runs (fastest, allsubs), twenty sittings each, with an execution history
 * dated back from now. Nothing is played: the state is written as the worker
 * and the scheduler would have left it.
 *
 * Options: --state=running|calculating|blocked|finished|empty|parallel. Prints
 * PROGRESS_<STATE>_EXPERIMENTID=<id>. --state=overview seeds three experiments for "All experiments" (#158),
 * --state=library 55 planned ones for the A–Z order (#153); they print OVERVIEW_* and LIBRARY_* lines.
 * --state=batch: two small planned experiments for the batch start (#195), BATCH_NAMES and BATCH_IDS.
 * --state=stopped: the CLARA case, six runs of 1000 stopped with 1018 collected (#141, #158, #166).
 * --state=technical: finished, but nine sittings of the first run collected as technical ends — the CLARA run 128 case
 * after its reconciliation (order of 01.12.2026 §4.1): "Finished, incomplete", results counted apart.
 * --state=rows: the run rows 120–125 (R2, #181 DoD03): held, failed, CLASSIC past 1000 answers, complete, stopped,
 * aggregating — one run each.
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
use local_catquizlab\local\completion_contract;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_lifecycle;

\local_catquizlab\local\cli_admin::login();
global $DB;

// A collected sitting carries the completion contract's verdict, as every sitting the collector has taken in since
// 0.7.85. Since 0.7.90 only a sitting judged regular is a duration sample (#181 AK01); one without a verdict is counted
// apart as collected before the contract. The seeded ones are regular, and say that they were seeded.
$regular = json_encode(['class' => completion_contract::REGULAR, 'source' => 'seed']);

[$options] = cli_get_params(['state' => 'running']);
$state = (string) $options['state'];
if (
    !in_array($state, ['running', 'calculating', 'blocked', 'finished', 'technical', 'empty', 'parallel', 'overview', 'library',
        'stopped', 'rows', 'batch'], true)
) {
    cli_error('--state must be running, calculating, blocked, finished, technical, empty, parallel, overview, library, stopped,'
        . ' rows or batch');
}

// Issue #195 DoD03 (re-audit 2026121702: batch_select.spec.js was skipped on all three lines for want of them): two
// small planned experiments, startable together from the library — one strategy, two persons each, so that starting
// them puts little into the line; the spec stops them again when it is done. Prints BATCH_NAMES=<a>,<b> and
// BATCH_IDS=<id>,<id>.
if ($state === 'batch') {
    $stamp = date('Ymd-His');
    $names = [];
    $ids = [];
    foreach (['A', 'B'] as $letter) {
        $definition = experiment_definition::example_baseline();
        $definition['name'] = 'Batch ' . $stamp . ' ' . $letter;
        $definition['persons']['count'] = 2;
        $definition['replications'] = 1;
        $definition['strategy'] = 'fastest';
        unset($definition['sweep']);
        $saved = experiment_service::save($definition);
        $id = (int) ($saved['id'] ?? 0);
        if ($id <= 0) {
            cli_error('Not defined: ' . json_encode($saved));
        }
        $names[] = $definition['name'];
        $ids[] = $id;
    }
    cli_writeln('BATCH_NAMES=' . implode(',', $names));
    cli_writeln('BATCH_IDS=' . implode(',', $ids));
    exit(0);
}

// The run rows 120–125 of CLARA (R2, #181 DoD03): one experiment, six runs of 50 sittings in the states those rows had —
// 49 collected and 1 held; 49 collected and 1 failed for good; ten CLASSIC sittings of a 2500-item form in play with
// more than 1000 answers each (and 40 queued); all 50 collected; stopped with 20 collected; all collected and being
// aggregated. Prints ROWS_EXPERIMENTID and ROWS_RUNS=<id:kind,…> in run order.
if ($state === 'rows') {
    $now = time();
    $definition = experiment_definition::example_baseline();
    $definition['name'] = '0 Rows 120-125 ' . date('Ymd-His');
    $experimentid = (int) experiment_service::save($definition)['id'];
    $module = (int) $DB->get_field('modules', 'id', ['name' => 'adaptivequiz']);
    $out = [];
    foreach (['held', 'failed', 'classic', 'complete', 'stopped', 'aggregating'] as $r => $kind) {
        $strategy = $kind === 'classic' ? 'classic' : 'fastest';
        $runid = (int) $DB->insert_record('local_catquizlab_run', (object) ['experimentid' => $experimentid,
            'cellkey' => 'strategy=' . $strategy . '|row' . (120 + $r), 'seed' => 1, 'replication' => 1,
            'status' => registry::STATUS_RUNNING,
            'manifestjson' => json_encode(['config' => ['strategy' => ['key' => $strategy],
                'definition' => ['strategy' => $strategy] + ($strategy === 'classic' ? [] : ['budgets' => ['global' =>
                    ['minitems' => 15, 'maxitems' => 25]]])]]),
            'usermodified' => 0, 'timecreated' => $now - DAYSECS, 'timemodified' => $now]);
        $instance = 900000 + $runid;
        if ($kind === 'classic') {
            // A 2500-item form, an activity to count the engine's answers in (the host attempts below).
            $cmid = (int) $DB->insert_record('course_modules', (object) ['course' => SITEID, 'module' => $module,
                'instance' => $instance, 'section' => 0, 'added' => $now]);
            // The full binding the claim checks (#187): course module, its course and the instance recorded with the run.
            $DB->set_field('local_catquizlab_run', 'testcmid', $cmid, ['id' => $runid]);
            $DB->set_field('local_catquizlab_run', 'courseid', SITEID, ['id' => $runid]);
            $DB->set_field('local_catquizlab_run', 'testinstance', $instance, ['id' => $runid]);
            $items = [];
            for ($q = 1; $q <= 2500; $q++) {
                $items[] = (object) ['runid' => $runid, 'itemkey' => 'i' . $q, 'questionid' => 800000 + $q,
                    'truedifficulty' => 0.0, 'discrimination' => 1.0, 'timecreated' => $now];
            }
            $DB->insert_records('local_catquizlab_item', $items);
        }
        for ($i = 1; $i <= 50; $i++) {
            $userid = 0;
            if ($kind === 'classic' && $i <= 10) {
                $userid = (int) $DB->insert_record('user', (object) ['username' => 'rows' . $runid . 'u' . $i,
                    'auth' => 'nologin', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
                    'firstname' => 'Row', 'lastname' => (string) $i, 'email' => 'rows' . $runid . 'u' . $i . '@example.invalid',
                    'timecreated' => $now, 'timemodified' => $now]);
            }
            $personid = (int) $DB->insert_record('local_catquizlab_person', (object) ['runid' => $runid,
                'twinid' => sprintf('r%03d-t%05d', $r, $i), 'twinindex' => $i, 'stratum' => 'conforming', 'severity' => 'none',
                'abilityglobal' => 0.0, 'profilejson' => json_encode(['global' => 0.0, 'categories' => []]),
                'moodleuserid' => $userid ?: null, 'timecreated' => $now, 'timemodified' => $now]);
            $collected = ['held' => 49, 'failed' => 49, 'classic' => 0, 'complete' => 50, 'stopped' => 20,
                'aggregating' => 50][$kind];
            $status = $i <= $collected ? attempt_scheduler::STATUS_COLLECTED : attempt_scheduler::STATUS_QUEUED;
            if (in_array($kind, ['held', 'failed'], true) && $i === 50) {
                $status = attempt_scheduler::STATUS_FAILED;
            }
            if ($kind === 'classic' && $i <= 10) {
                $status = attempt_scheduler::STATUS_RUNNING;
            }
            $engine = null;
            if ($kind === 'classic' && $i <= 10) {
                $usage = (int) $DB->insert_record('question_usages', (object) ['contextid' => 1,
                    'component' => 'mod_adaptivequiz', 'preferredbehaviour' => 'deferredfeedback']);
                $engine = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => $instance,
                    'userid' => $userid, 'uniqueid' => $usage, 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '',
                    'questionsattempted' => 1100 + 10 * $i, 'timecreated' => $now - 3 * HOURSECS, 'timemodified' => $now]);
            }
            $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $runid,
                'personid' => $personid, 'status' => $status, 'engineattemptid' => $engine,
                'tries' => $status === attempt_scheduler::STATUS_QUEUED ? 0 : 1,
                'leaseowner' => $status === attempt_scheduler::STATUS_RUNNING ? 'seed-worker' : null,
                'leaseexpires' => $status === attempt_scheduler::STATUS_RUNNING ? $now + DAYSECS : 0,
                'nextruntime' => $status === attempt_scheduler::STATUS_QUEUED ? $now + 30 * DAYSECS : 0,
                'runtimems' => $status === attempt_scheduler::STATUS_COLLECTED ? 60000 : 0,
                'completionjson' => $status === attempt_scheduler::STATUS_COLLECTED ? $regular : null,
                'lasterror' => $status === attempt_scheduler::STATUS_FAILED ? 'seeded end' : null,
                'timecreated' => $now - DAYSECS, 'timemodified' => $now]);
            if ($status === attempt_scheduler::STATUS_QUEUED) {
                continue;
            }
            $begin = $now - 20000 + 300 * $i;
            $execution = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid,
                'runid' => $runid, 'tryno' => 1, 'outcome' => attempt_history::STARTED, 'workerid' => 'seed-worker',
                'timecreated' => $begin]);
            $DB->set_field('local_catquizlab_attemptlog', 'executionid', $execution, ['id' => $execution]);
            $DB->set_field('local_catquizlab_attempt', 'executionid', $execution, ['id' => $attemptid]);
            if ($status === attempt_scheduler::STATUS_COLLECTED) {
                $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid, 'runid' => $runid,
                    'tryno' => 1, 'outcome' => attempt_history::COLLECTED, 'workerid' => 'seed-worker', 'runtimems' => 60000,
                    'executionid' => $execution, 'timecreated' => $begin + 60]);
            } else if ($status === attempt_scheduler::STATUS_FAILED) {
                $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid, 'runid' => $runid,
                    'tryno' => 1, 'outcome' => attempt_history::FAILED, 'workerid' => 'seed-worker', 'runtimems' => 30000,
                    'executionid' => $execution, 'reasoncode' => 'budget_violation', 'timecreated' => $begin + 30]);
                if ($kind === 'held') {
                    $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid, 'runid' => $runid,
                        'tryno' => 1, 'outcome' => attempt_history::HELD, 'reasoncode' => 'budget_violation',
                        'timecreated' => $begin + 31]);
                }
            } else {
                // Bound at its first question with the server's count then, as the worker binds it (#173, #181).
                $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid, 'runid' => $runid,
                    'tryno' => 1, 'outcome' => attempt_history::BOUND, 'executionid' => $execution, 'engineattemptid' => $engine,
                    'diagnosis' => json_encode(['server' => ['found' => true, 'questionsattempted' => 0]]),
                    'timecreated' => $begin]);
            }
        }
        if ($kind === 'complete') {
            run_lifecycle::set_status($runid, registry::STATUS_FINISHED, 'seeded');
        } else if ($kind === 'aggregating') {
            run_lifecycle::set_status($runid, registry::STATUS_AGGREGATING, 'seeded');
        } else if ($kind === 'stopped') {
            run_lifecycle::set_status($runid, registry::STATUS_CANCELLED, 'seeded');
            \local_catquizlab\local\experiment_stop::close_sittings([$runid]);
        }
        $out[] = $runid . ':' . $kind;
    }
    cli_writeln('ROWS_EXPERIMENTID=' . $experimentid);
    cli_writeln('ROWS_RUNS=' . implode(',', $out));
    exit(0);
}

// The CLARA case of 15.11.2026 (#141 DoD-CLARA-02, #158, #166): six runs of 1000 sittings, stopped by the operator
// with 1018 collected — 997 in the third run, 21 in the sixth, none in the others. Stopped the real way
// (experiment_stop::stop(), as "Stop experiment" does), so that every page reads what a stop leaves. Prints
// STOPPED_EXPERIMENTID and STOPPED_RUNS=<id:collected,…> in run order.
if ($state === 'stopped') {
    $now = time();
    $definition = experiment_definition::example_baseline();
    // A name A–Z puts first, so that "All experiments" shows it on its first page wherever it runs.
    $definition['name'] = '0 Stopped six ' . date('Ymd-His');
    $experimentid = (int) experiment_service::save($definition)['id'];
    $runs = [];
    foreach ([0, 0, 997, 0, 0, 21] as $r => $collected) {
        $strategy = $r % 2 ? 'fastest' : 'classic';
        $runid = (int) $DB->insert_record('local_catquizlab_run', (object) ['experimentid' => $experimentid,
            'cellkey' => 'strategy=' . $strategy . '|r' . $r, 'seed' => 1, 'replication' => 1,
            'status' => registry::STATUS_RUNNING,
            'manifestjson' => json_encode(['config' => ['strategy' => ['key' => $strategy],
                'definition' => ['strategy' => $strategy]]]),
            'usermodified' => 0, 'timecreated' => $now - HOURSECS, 'timemodified' => $now]);
        $rows = [];
        for ($i = 0; $i < 1000; $i++) {
            $done = $i < $collected;
            $rows[] = (object) ['runid' => $runid, 'personid' => 0,
                'status' => $done ? attempt_scheduler::STATUS_COLLECTED : attempt_scheduler::STATUS_QUEUED,
                'tries' => $done ? 1 : 0, 'runtimems' => $done ? 20000 : null, 'leaseexpires' => 0,
                'completionjson' => $done ? $regular : null,
                'nextruntime' => 0, 'timecreated' => $now - HOURSECS, 'timemodified' => $now];
        }
        $DB->insert_records('local_catquizlab_attempt', $rows);
        $runs[] = $runid . ':' . $collected;
    }
    \local_catquizlab\local\experiment_stop::stop($experimentid);
    cli_writeln('STOPPED_EXPERIMENTID=' . $experimentid);
    cli_writeln('STOPPED_RUNS=' . implode(',', $runs));
    exit(0);
}

// Issue #153: 55 planned experiments under one prefix, with umlauts, case, numbers and equal names, so the library,
// the selector and the overview can be checked for A–Z past 50.
if ($state === 'library') {
    $prefix = 'Order ' . date('Ymd-His') . ' ';
    $names = ['zebra', 'Äpfel', 'apfel', 'Apfel', 'Öl', 'oel', 'Run 10', 'Run 9', 'beta', 'Beta', 'ätzend', 'Zürich'];
    for ($i = 1; count($names) < 55; $i++) {
        $names[] = 'Experiment ' . $i;
    }
    foreach ($names as $name) {
        $definition = experiment_definition::example_baseline();
        $definition['name'] = $prefix . $name;
        experiment_service::save($definition);
    }
    cli_writeln('LIBRARY_COUNT=' . count($names));
    cli_writeln('LIBRARY_PREFIX=' . $prefix);
    exit(0);
}

// Issue #158: three experiments for "All experiments", named so they sort A-Z apart from everything else here.
// Not started (two draft runs), running (30 runs, one paused, one held) and finished (two runs). Queued sittings
// are due in thirty days: nothing on the installation touches them.
if ($state === 'overview') {
    $now = time();
    $stamp = date('Ymd-His');
    $ids = [];
    foreach (['a running' => 30, 'b finished' => 2, 'c planned' => 2] as $label => $runs) {
        $definition = experiment_definition::example_baseline();
        $definition['name'] = 'Overview ' . $stamp . ' ' . $label;
        $experimentid = (int) experiment_service::save($definition)['id'];
        $ids[$label] = $experimentid;
        for ($r = 0; $r < $runs; $r++) {
            $strategy = $r % 2 ? 'fastest' : 'classic';
            $status = $label === 'c planned' ? registry::STATUS_DRAFT
                : ($label === 'b finished' ? registry::STATUS_FINISHED : registry::STATUS_RUNNING);
            $runid = (int) $DB->insert_record('local_catquizlab_run', (object) ['experimentid' => $experimentid,
                'cellkey' => 'strategy=' . $strategy . '|r' . $r, 'seed' => 1, 'replication' => 1, 'status' => $status,
                'manifestjson' => json_encode(['config' => ['strategy' => ['key' => $strategy],
                    'definition' => ['strategy' => $strategy]]]),
                'usermodified' => 0, 'timecreated' => $now, 'timemodified' => $now]);
            for ($i = 0; $i < 4; $i++) {
                $done = $label === 'b finished' || ($label === 'a running' && $i < 2);
                $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $runid,
                    'personid' => 0, 'status' => $done ? attempt_scheduler::STATUS_COLLECTED : attempt_scheduler::STATUS_QUEUED,
                    'tries' => $done ? 1 : 0, 'runtimems' => $done ? 20000 : null, 'leaseexpires' => 0,
                    'completionjson' => $done ? $regular : null,
                    'nextruntime' => $done ? 0 : $now + 30 * DAYSECS, 'timecreated' => $now, 'timemodified' => $now]);
                if ($done) {
                    // One whole execution, with the identity job_claim gives it (#181 AK01: a duration sample is a
                    // start and the collection of that very start).
                    $execution = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid,
                        'runid' => $runid, 'tryno' => 1, 'outcome' => attempt_history::STARTED,
                        'timecreated' => $now - 600 + 30 * $i]);
                    $DB->set_field('local_catquizlab_attemptlog', 'executionid', $execution, ['id' => $execution]);
                    $DB->set_field('local_catquizlab_attempt', 'executionid', $execution, ['id' => $attemptid]);
                    $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid,
                        'runid' => $runid, 'tryno' => 1, 'outcome' => attempt_history::COLLECTED, 'runtimems' => 20000,
                        'executionid' => $execution, 'timecreated' => $now - 580 + 30 * $i]);
                }
            }
            if ($label === 'a running' && $r === 3) {
                run_lifecycle::set_paused($runid, true, 'seeded');
            }
            if ($label === 'a running' && $r === 5) {
                run_lifecycle::set_paused($runid, true, 'circuit_breaker:submit_http_5xx', ['seeded' => true]);
            }
        }
    }
    foreach ($ids as $label => $id) {
        cli_writeln('OVERVIEW_' . strtoupper(explode(' ', $label)[1]) . '_EXPERIMENTID=' . $id);
    }
    cli_writeln('OVERVIEW_PREFIX=Overview ' . $stamp);
    exit(0);
}

$definition = experiment_definition::example_baseline();
$definition['name'] = 'Progress ' . $state . ' ' . date('Ymd-His');
$definition['sweep']['factors']['strategy'] = ['fastest', 'allsubs'];
$definition['persons']['count'] = 20;
$experimentid = (int) experiment_service::save($definition)['id'];
if ($state === 'empty') {
    cli_writeln('PROGRESS_EMPTY_EXPERIMENTID=' . $experimentid);
    exit(0);
}
experiment_service::create_sweep($experimentid);

// How many sittings of each run are collected, in flight; their durations.
$plan = [
    'running'     => [[20, 0], [8, 2]],
    'calculating' => [[1, 2], [0, 0]],
    'blocked'     => [[20, 0], [5, 0]],
    'finished'    => [[20, 0], [20, 0]],
    'technical'   => [[20, 0], [20, 0]],
    // Issue #160: the first run nearly done (17 of 20, its last three created first), the second being played.
    'parallel'    => [[17, 0], [5, 2]],
][$state];
$durations = [12, 45];

$now = time();
// Run 1 takes 120 s in two slots, run 2's eight take 180 s: the last ones end just now.
$start = $now - ($state === 'calculating' ? 30 : (in_array($state, ['finished', 'technical'], true) ? 1200 : 305));
$runs = array_values($DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC'));
if (count($runs) !== 2) {
    cli_error('The seed plans two runs; the experiment has ' . count($runs) . '.');
}
[$firstrun, $secondrun] = $runs;
foreach ($runs as $index => $run) {
    [$collected, $inflight] = $plan[$index];
    $seconds = $durations[$index];
    run_lifecycle::set_status((int) $run->id, registry::STATUS_RUNNING, 'seeded');
    // Run 1 first, then run 2, in two slots: as the queue hands them out.
    $clock = $index === 0 ? $start : $start + 120;
    for ($i = 1; $i <= 20; $i++) {
        $personid = $DB->insert_record('local_catquizlab_person', (object) [
            'runid' => $run->id, 'twinid' => sprintf('r001-t%05d', $i), 'twinindex' => $i,
            'stratum' => 'conforming', 'severity' => 'none', 'abilityglobal' => 0.0,
            'profilejson' => json_encode(['global' => 0.0, 'categories' => []]),
            'timecreated' => $now, 'timemodified' => $now,
        ]);
        $status = attempt_scheduler::STATUS_QUEUED;
        if ($i <= $collected) {
            $status = attempt_scheduler::STATUS_COLLECTED;
        } else if ($i <= $collected + $inflight) {
            $status = attempt_scheduler::STATUS_RUNNING;
        }
        $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid' => $run->id, 'personid' => $personid, 'status' => $status,
            'tries' => $status === attempt_scheduler::STATUS_QUEUED ? 0 : 1,
            'leaseowner' => $status === attempt_scheduler::STATUS_RUNNING ? 'seed-worker' : null,
            // Held for a day, and the queued ones due in thirty: nothing on the
            // installation (a worker, the stale-lease task) touches a seeded state.
            'leaseexpires' => $status === attempt_scheduler::STATUS_RUNNING ? $now + DAYSECS : 0,
            'nextruntime' => $status === attempt_scheduler::STATUS_QUEUED ? $now + 30 * DAYSECS : 0,
            'runtimems' => $status === attempt_scheduler::STATUS_COLLECTED ? $seconds * 1000 : 0,
            'completionjson' => $status === attempt_scheduler::STATUS_COLLECTED ? $regular : null,
            // The nearly finished run's last sittings were created first: first in the claim order (#160).
            'timecreated' => $state === 'parallel' && $index === 0 ? $now - HOURSECS : $now, 'timemodified' => $now,
        ]);
        if ($status === attempt_scheduler::STATUS_QUEUED) {
            continue;
        }
        $begin = $state === 'calculating' ? $start + $i : $clock + intdiv($i - 1, 2) * $seconds;
        // The execution's identity, as job_claim writes it (#181 AK01).
        $execution = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid,
            'runid' => $run->id, 'tryno' => 1, 'outcome' => attempt_history::STARTED, 'workerid' => 'seed-worker',
            'timecreated' => $begin]);
        $DB->set_field('local_catquizlab_attemptlog', 'executionid', $execution, ['id' => $execution]);
        $DB->set_field('local_catquizlab_attempt', 'executionid', $execution, ['id' => $attemptid]);
        if ($status === attempt_scheduler::STATUS_COLLECTED) {
            // In a running experiment the last ones end just now, so the capacity window sees them.
            $end = in_array($state, ['running', 'blocked', 'parallel'], true) ? min($now - 1, $begin + $seconds)
                : $begin + $seconds;
            $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $attemptid, 'runid' => $run->id,
                'tryno' => 1, 'outcome' => attempt_history::COLLECTED, 'workerid' => 'seed-worker',
                'runtimems' => $seconds * 1000, 'executionid' => $execution, 'timecreated' => $end]);
        }
    }
    if (in_array($state, ['finished', 'technical'], true)) {
        run_lifecycle::set_status((int) $run->id, registry::STATUS_FINISHED, 'seeded');
    }
}
if ($state === 'technical') {
    // Nine of the first run's sittings ended by the host's time limit: collected as diagnoses, not results.
    $ids = array_keys($DB->get_records('local_catquizlab_attempt', ['runid' => $firstrun->id], 'id ASC', 'id', 1, 9));
    [$insql, $params] = $DB->get_in_or_equal($ids);
    $DB->set_field_select('local_catquizlab_attempt', 'completionjson', json_encode(['class' => 'technical',
        'technical' => 'host_timeout']), "id {$insql}", $params);
}
if ($state === 'blocked') {
    run_lifecycle::set_paused((int) $secondrun->id, true, 'circuit_breaker:submit_http_5xx', ['seeded' => true]);
}

// The worker playing it (#181 AK07, 0.7.98): the capacity is the workers admitted now, not the leases — a lease nobody
// may renew is no slot. A running experiment is played by a live worker, so the lease owner is registered as one,
// playing its first sitting in flight, with a heartbeat now; any other state removes it (a calculating or blocked state
// has no admitted worker). Its heartbeat runs out after the registry's timeout, as a stopped worker's does.
$DB->delete_records('local_catquizlab_worker', ['workerid' => 'seed-worker']);
if (in_array($state, ['running', 'parallel'], true)) {
    [$insql, $inparams] = $DB->get_in_or_equal(array_map(static fn($run) => (int) $run->id, $runs));
    $playing = (int) $DB->get_field_select(
        'local_catquizlab_attempt',
        'MIN(id)',
        "runid {$insql} AND status = ? AND leaseowner = ?",
        array_merge($inparams, [attempt_scheduler::STATUS_RUNNING, 'seed-worker'])
    );
    $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => 'seed-worker', 'slot' => 1,
        'status' => \local_catquizlab\local\worker_registry::STATUS_RUNNING, 'hostname' => 'seed_progress',
        'workerstate' => 'working', 'currentattempt' => $playing, 'heartbeat' => $now, 'timestarted' => $start,
        'generation' => random_string(32), 'timecreated' => $start, 'timemodified' => $now]);
}

if (in_array($state, ['running', 'parallel'], true)) {
    // A forecast is what these states are seeded for, and a forecast plays the execution line through: a running
    // experiment is the one holding it. Seeded runs are started outside the line, so they only got a place at its end,
    // behind whatever an earlier spec left holding it — then "no reliable estimate" is the right answer, and the
    // check of the estimate failed (CI 0.7.94 and locally 03.12.2026 on Moodle 5.3, held by an experiment an earlier
    // spec had started). The seed takes the front for two minutes, as the smoke and load tools do, openly and limited;
    // then the experiment it displaced holds the line again. Until build 2026121703 only the parallel state did: the
    // running state failed the same way (#181, interface CI on Moodle 5.3, 17.12.2026: "unreliable", eta:whyguard,
    // behind an experiment the population guard holds).
    $front = \local_catquizlab\local\execution_queue::take_front($experimentid, 'cli/seed_progress.php', 2 * MINSECS);
    if (empty($front['ok'])) {
        cli_error('The execution line could not be taken for the seeded experiment: ' . $front['reason']);
    }
}
cli_writeln('PROGRESS_' . strtoupper($state) . '_EXPERIMENTID=' . $experimentid);
