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
 * One experiment, start to finish, against a real Moodle.
 *
 * Every other test in this plugin checks a part. This checks that the parts
 * connect: a definition becomes runs, runs become courses and questions and
 * people, a worker opens a real browser and answers real adaptive-quiz
 * questions through Moodle's own question engine, and the answers come back as
 * numbers somebody could put in a paper.
 *
 * It exists because the parts passed while the whole did not. A worker that
 * played exactly one attempt, a heartbeat refused for two releases, a status
 * card claiming a simulation that was not running: none of those were visible
 * to a unit test, and all of them were obvious the moment anybody watched an
 * experiment try to run.
 *
 * Exit code 0 only when attempts were collected and results exist.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_runner;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\registry;
use local_catquizlab\local\worker_launcher;
use local_catquizlab\local\worker_registry;

[$options, $unrecognised] = cli_get_params([
    'help'     => false,
    'strategy' => 'classic',
    'persons'  => 2,
    'minutes'  => 5,
    'minanswers' => 15,
    'keep'     => false,
    'summary'  => '',
    'stall'    => 300,
    'list-strategies' => false,
    'provisioning-only' => false,
    'prepare-only' => false,
    'case' => '',
    'concurrency' => 0,
    'no-navigation-failures' => false,
    'expect-injected-ends' => 0,
    'expect-recovered' => 0,
    'expect-recovered-reasons' => '',
    'expect-server-errors' => 0,
    'expect-reopened' => 0,
    'expect-answers' => 0,
    'budget' => '',
    'pool' => 0,
    'require-all' => false,
    'strategies' => '',
    'eta-probe' => '',
    'watch-page' => '',
    'pairs' => '',
], ['h' => 'help']);

// What --summary=FILE says, written however the test ends (a cli_error() included): verdict "error" unless a later
// step set another.
$GLOBALS['smokesummary'] = ['verdict' => 'error', 'validity' => []];
if ((string) $options['summary'] !== '') {
    $summaryfile = (string) $options['summary'];
    register_shutdown_function(static function () use ($summaryfile): void {
        file_put_contents($summaryfile, json_encode($GLOBALS['smokesummary'], JSON_UNESCAPED_SLASHES) . "\n");
    });
}

if ($options['help']) {
    cli_writeln(<<<EOT
Play one experiment from definition to results.

Options:
  --strategy=classic   Which CAT strategy to smoke.
  --persons=2          How many simulated people.
  --minanswers=15      How many answers an attempt must give to count.
  --minutes=5          How long to wait for the worker.
  --require-all        Fail unless every queued sitting was collected or failed in that time (load matrix).
  --prepare-only       Prepare the experiment and queue its sittings, play nothing (a long run's segments play it).
  --strategies=a,b     A sweep over these strategies: one run each, played by the same workers (#160).
  --eta-probe=FILE     Every 5 s a progress snapshot into FILE (JSON lines), each checked for contradictions; at the
                       end every forecast against the actual end of its run, summary in FILE.summary.json (#160).
  --watch-page=FILE    With --eta-probe: a browser signed in as a temporary manager reads the progress page every
                       5 s while the run is played (header and run rows, as its poll left them, every sixth time
                       freshly loaded) into FILE; each reading is checked against the snapshots (#141 DoD 2).
  --pairs=FILE         With several strategies: every played step from the step export, with its draw (seed, common
                       random number, true probabilities, category), as CSV in FILE. Fails when a twin answers the
                       same item differently in two runs, an answer was recorded otherwise than drawn, no item was
                       shared, or a run is not under RNG schema 2 (#155).
  --expect-injected-ends=N With CATQUIZLAB_FAULTS=…endexecution@K: exactly N executions ended by it (with
                       --no-navigation-failures; those are not navigation failures)
  --expect-recovered=N With CATQUIZLAB_FAULTS for the worker: at least N submissions reconciled, every question answered
                       exactly once (#134).
  --expect-recovered-reasons=CODE:N,…  And exactly N reconciliations with each of these reason codes, e.g.
                       submit_cdp_timeout:2 — one per injected slow response, not a loop of timeouts (#110).
  --expect-server-errors=N With CATQUIZLAB_FAULTS=…resumeerror@1 on a test site ($CFG->local_catquizlab_testfaults):
                       exactly N executions failed on the server error a test asked for, each with its primary
                       error kept and classed as transient (http_error), none held, no run paused, every sitting in
                       one engine attempt and question usage, every question answered exactly once (#187 DoD02).
  --expect-reopened=N  With CATQUIZLAB_FAULTS=…resumeerror@1 on a test site: exactly N pages failed once on the server
                       error a test asked for and opened when the same execution tried again; no execution failed on
                       it, none used a try for it, and the server's own line of the error is kept (#216).
  --expect-answers=N   Every collected sitting has exactly N different questions, each answered once (#216).
  --keep               Leave the experiment behind for inspection.
  --summary=FILE       What the test came to, as JSON in FILE, however it ends: the experiment, sittings queued,
                       collected and failed at the time limit and after it, every sitting not finished at the limit with
                       its answers so far and how long since its last answer, the validity of every collected sitting,
                       and the verdict (pass, deadline, tooshort, noobservations, or error). For the load and trace
                       matrices (#110, #164 re-audit 19.11.2026), which classify a step from it.
  --stall=300          With --summary: a sitting with no answer for this many seconds at the time limit is stalled.
  --pool=N             Items in the pool, over three subscales (default: twice the answer floor); for the
                       engine's cost per pool size (#136 DoD 3).
  --budget=G1,G2,S1,S2,SE1,SE2
                       The run's budgets instead of the smoke defaults (#123):
                       global min/max items, subscale min/max items, SE min/max.
                       The answer floor is then the global minimum.
EOT);
    exit(0);
}

$GLOBALS['USER'] = \local_catquizlab\local\cli_admin::user();

// One at a time. Two of these running together defer each other's queues and
// share the worker slots, so each waits out its timeout on the other's work and
// reports a failure about the test rather than about the plugin. That happened,
// and it cost a strategy an undeserved FAIL.
// Moodle's own lock, not flock: a file lock is inherited by every process this
// script starts, and the worker it launches kept it for as long as it lived —
// so the second strategy found the first one "still running" after it had
// passed and printed its result.
$lockfactory = \core\lock\lock_config::get_lock_factory('local_catquizlab');
$lock = $lockfactory->get_lock('smoke', 5);
if (!$lock) {
    cli_error('Another smoke test is running. They cannot share an installation.');
}
register_shutdown_function(static function () use ($lock): void {
    $lock->release();
});

// Workers of an earlier check keep that one's faults for as long as they live (#201): none of them plays this one.
\local_catquizlab\local\check_workers::begin();

$strategy = (string) $options['strategy'];
$persons = max(1, (int) $options['persons']);
$deadline = time() + (max(1, (int) $options['minutes']) * MINSECS);
$minanswers = max(2, (int) $options['minanswers']);
// The budgets of an end-to-end contract case (#123), as the provisioning read-back test has them.
$budget = null;
if ((string) $options['budget'] !== '') {
    $parts = array_map('trim', explode(',', (string) $options['budget']));
    if (count($parts) !== 6 || array_filter($parts, static fn($v) => !is_numeric($v)) !== []) {
        cli_error('--budget takes six numbers: global min,max, subscale min,max, SE min,max.');
    }
    $budget = ['global' => ['minitems' => (int) $parts[0], 'maxitems' => (int) $parts[1]],
        'subscale' => ['minitems' => (int) $parts[2], 'maxitems' => (int) $parts[3]],
        'se' => ['min' => (float) $parts[4], 'max' => (float) $parts[5]]];
    $minanswers = max(1, (int) $parts[0]);
}

/**
 * Say what is happening, with the time it took.
 *
 * @param string $line What happened.
 * @param float $since When the step started.
 * @return void
 */
function step(string $line, float $since = 0.0): void {
    $suffix = $since > 0 ? sprintf(' (%.1fs)', microtime(true) - $since) : '';
    cli_writeln('  ' . $line . $suffix);
}

// The strategies the installed engine can actually play, one per line. The
// runner used to carry a fixed list with "balanced" in it, which this fork of
// the engine has no class for: readiness refused it, correctly, and the job
// failed for a strategy nobody could have run.
if (!empty($options['list-strategies'])) {
    foreach (\local_catquizlab\local\strategy_catalog::keys() as $key) {
        if (\local_catquizlab\local\strategy_catalog::runnable($key)) {
            cli_writeln($key);
        }
    }
    exit(0);
}

cli_heading('CatQuizLab smoke test: ' . $strategy);

// Set the installation up, then ask whether it is ready. This script used to
// only ask, and relied on whatever the surrounding job had arranged — which
// stopped being enough when readiness grew to cover the worker switch, the PHP
// binary and the browser cache. A test script that cannot prepare its own
// installation reports the job's setup, not the plugin.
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

$setup = \local_catquizlab\local\setup_wizard::run(true);
step('Setup: ' . ($setup['changed'] === [] ? 'nothing to change' : implode(', ', $setup['changed'])));

// The worker's packages and its browser, installed into the dataroot where the
// worker looks for them.
$runtimeready = \local_catquizlab\local\system_health::worker_modules_installed()
    && \local_catquizlab\local\worker_runtime::browser_present();

if (!$runtimeready) {
    $started = microtime(true);
    $runtime = \local_catquizlab\local\worker_runtime::ensure();
    step('Runtime: ' . ($runtime['ok'] ? implode(', ', $runtime['changed']) ?: 'already there'
        : 'FAILED — ' . implode(' | ', array_slice((array) ($runtime['log'] ?? []), 0, 2))), $started);
}

// Cron, really run rather than asserted. Readiness asks whether cron runs at
// all, and on a fresh CI installation it never has — the job drives everything
// itself, so the honest way to satisfy that is to run one pass, not to write
// the timestamp it looks at.
if (!\local_catquizlab\local\setup_wizard::state()['ready']) {
    $started = microtime(true);
    ob_start();
    \core\cron::run_main_process(0);
    ob_end_clean();
    step('Cron: one pass run.', $started);
}

// Can this installation run anything at all. Asking after building an
// experiment is asking too late.
$wizard = \local_catquizlab\local\setup_wizard::state();
if (empty($wizard['ready'])) {
    foreach ($wizard['stages'] as $stage) {
        foreach ($stage['steps'] as $check) {
            if (empty($check['ok'])) {
                cli_writeln('  [ ] ' . $check['label'] . ' — ' . $check['detail']);
            }
        }
    }
    cli_error('Setup is incomplete; nothing can run.');
}
step('Setup complete.');

// 2. Define.
$started = microtime(true);
$definition = experiment_definition::example_baseline();
$definition['name'] = 'Smoke ' . $strategy . ' ' . date('His');
$definition['replications'] = 1;
$definition['persons']['count'] = $persons;
$definition['strategy'] = $strategy;
// Several runs, one per strategy, sharing the workers (#160 DoD04).
$strategies = array_values(array_filter(array_map('trim', explode(',', (string) $options['strategies']))));
if ($strategies !== []) {
    $definition['strategy'] = $strategies[0];
    $definition['sweep']['factors']['strategy'] = $strategies;
    $definition['name'] = 'Smoke ' . implode('+', $strategies) . ' ' . date('His');
}
$probe = (string) $options['eta-probe'] !== '' ? new smoke_eta_probe((string) $options['eta-probe']) : null;
// Enough items to answer $minanswers of them without running the pool dry:
// an attempt that stops because there is nothing left to ask has not been
// stopped by the CAT, and reading that as a short test is reading the wrong
// thing.
$subscales = 3;
// The selection does not take items in order, it takes the one that suits the
// current estimate, so a pool sized exactly to the answer count runs out of
// suitable items well before it runs out of items.
$peritem = max(12, (int) ceil(($minanswers * 2) / $subscales));
if ((int) $options['pool'] > 0) {
    $peritem = max(1, (int) ceil((int) $options['pool'] / $subscales));
    step('Pool: ' . ($peritem * $subscales) . ' items over ' . $subscales . ' subscales (--pool).');
}
$definition['pool']['scales'] = [
    'categories'       => 1,
    'subcategories'    => $subscales,
    'itemspersubscale' => $peritem,
];
// The pool as made, in the summary before anything is played (re-audit 2026121800 5.3): a classical sitting answers all
// of it, so a long run checks its traces against this, and D1 checks it against the effective count its plan
// manifested (d1-segment.sh) — 2502 for 2500 nominal answers over three subscales, never the nominal count.
smoke_summary(['poolitems' => $peritem * $subscales, 'subscales' => $subscales, 'minanswers' => $minanswers]);

$definition['budgets']['global'] = [
    'minitems' => $minanswers,
    'maxitems' => $minanswers + 5,
];

// The allsubs strategy visits every subscale, so each needs a floor high
// enough that the strategy is not finished before it has been anywhere: with
// a per-subscale minimum of one it satisfies itself in three questions and
// stops, which looks like a premature abort and is really the budget being met.
$definition['budgets']['subscale'] = [
    'minitems' => max(2, (int) ceil($minanswers / $subscales)),
    'maxitems' => $minanswers,
];

// The engine's own default precision. An earlier version of this script forced
// it down to 0.05 while chasing a question count that turned out to be a
// counting mistake here; there is no reason for a smoke test to ask for
// precision no real experiment would.
$definition['budgets']['se'] = ['min' => 0.35, 'max' => 1.0];
if ($budget !== null) {
    $definition['budgets'] = $budget + $definition['budgets'];
    step('Budgets of the case: ' . json_encode($budget));
}

// Issue #104's case: a shared maximum of 35 for a sweep over the classical
// test and two adaptive strategies, with 80 and 40 given to the latter as their
// own. The classical test must reach the engine unlimited, the others at 80
// and 40 — checked against the activities actually created.
$case104 = ['classic' => -1, 'allsubs' => 80, 'relsubs' => 40];
if ($options['case'] === '104') {
    $definition['strategy'] = 'classic';
    $definition['sweep']['factors']['strategy'] = array_keys($case104);
    $definition['budgets']['global'] = ['minitems' => 10, 'maxitems' => 35];
    $definition['budgetsbystrategy'] = [
        'allsubs' => ['global' => ['maxitems' => 80]],
        'relsubs' => ['global' => ['maxitems' => 40]],
    ];
}

// Issue #102's case: a range other than the ±3 that used to be hard-wired,
// with a truncated normal distribution. The root scale the engine holds must
// have exactly this range — read back, not assumed.
if ($options['case'] === '102') {
    $definition['persons']['distribution'] = 'truncated_normal';
    $definition['persons']['abilitymean'] = 0.0;
    $definition['persons']['abilitysd'] = 1.5;
    $definition['persons']['abilityrange'] = ['min' => -4.0, 'max' => 4.0];
}

$experimentid = (int) experiment_service::save($definition)['id'];
// From here on, the load guard's decisions belong to this test (#110: a step's verdict names the trips in it).
$experimentsince = time();
step('Defined experiment ' . $experimentid . '.', $started);
smoke_summary(['experimentid' => $experimentid, 'strategy' => $strategy]);

// 3. Prepare, in one action, as a person would.
$started = microtime(true);
$prepared = experiment_runner::prepare($experimentid);
foreach ($prepared['blockers'] as $blocker) {
    cli_writeln('  blocked: run ' . ($blocker['runid'] ?? 0)
        . ' at ' . ($blocker['stage'] ?? '') . ': ' . ($blocker['reason'] ?? ''));
}
if (!$prepared['ok']) {
    cli_error('Preparation failed.');
}
step('Prepared ' . $prepared['prepared'] . '/' . $prepared['total'] . ' runs.', $started);

// What the engine actually holds for each run's test, read back and compared
// with what the definition asks for (#101, #104). A parameter this strategy
// does not use must have reached the engine as its neutral stand-in, and one it
// does use as the definition's value — anything else is a run that tests
// something other than what its manifest says.
$started = microtime(true);
foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC', 'id') as $run) {
    $check = \local_catquizlab\local\provisioning_check::compare((int) $run->id);
    if ($options['case'] === '104') {
        $runstrategy = (string) (\local_catquizlab\local\run_registry::definition_for(
            $DB->get_record('local_catquizlab_run', ['id' => $run->id])
        )['strategy'] ?? '');
        $actualmax = $check['checked']['maxquestions']['actual'] ?? null;
        cli_writeln(sprintf(
            '  case 104: %-8s engine maxquestions %s (expected %d)',
            $runstrategy,
            json_encode($actualmax),
            $case104[$runstrategy] ?? 0
        ));
        if ($actualmax !== ($case104[$runstrategy] ?? null)) {
            cli_error('Case 104: ' . $runstrategy . ' reached the engine with maxquestions '
                . json_encode($actualmax) . ', expected ' . ($case104[$runstrategy] ?? '?') . '.');
        }
    }
    foreach ($check['checked'] as $field => $pair) {
        cli_writeln(sprintf('  engine %-24s %s', $field, json_encode($pair['actual'])));
    }
    if ($options['case'] === '102') {
        $scalemin = $check['checked']['scale_min']['actual'] ?? null;
        $scalemax = $check['checked']['scale_max']['actual'] ?? null;
        cli_writeln(sprintf(
            '  case 102: engine root scale [%s, %s] (expected [-4, 4])',
            json_encode($scalemin),
            json_encode($scalemax)
        ));
        if ($scalemin !== -4.0 || $scalemax !== 4.0) {
            cli_error('Case 102: the root scale reached the engine as [' . json_encode($scalemin) . ', '
                . json_encode($scalemax) . '], expected [-4, 4].');
        }
    }
    if (!$check['ok']) {
        foreach ($check['differences'] as $difference) {
            cli_writeln('  DIFFERENCE: ' . $difference);
        }
        cli_error('The engine holds different settings than the run defines.');
    }
}
step('Engine settings read back and match the definition.', $started);

if (!empty($options['provisioning-only'])) {
    \local_catquizlab\local\purger::delete_experiment($experimentid, true, true);
    cli_writeln('');
    cli_writeln('PASS (provisioning only): engine settings match for ' . $strategy . '.');
    exit(0);
}

$queued = $DB->count_records_select(
    'local_catquizlab_attempt',
    'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = ?)',
    [$experimentid]
);
if ($queued === 0) {
    cli_error('No attempts were queued.');
}
step($queued . ' attempts queued.');
smoke_summary(['queued' => $queued]);
if (!empty($options['prepare-only'])) {
    // Prepared and queued, nothing played (R2-P0-3): a long run's segments play it (cli/long_run_segment.php).
    smoke_summary(['verdict' => 'prepared']);
    cli_writeln('PREPARED: experiment ' . $experimentid . ', ' . $queued . ' sittings queued, nothing played.');
    exit(0);
}

// Every run exactly its planned twins, each once, each with one sitting (#116):
// a setup done twice at once used to store every twin twice and give each copy
// a sitting — ten sittings for five people, and nothing said so.
$populations = [];
foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC') as $run) {
    $planned = \local_catquizlab\local\person_generator::planned_count(
        \local_catquizlab\local\run_registry::definition_for($run)
    );
    $check = \local_catquizlab\local\person_integrity::check_run((int) $run->id, $planned);
    $sittings = $DB->count_records('local_catquizlab_attempt', ['runid' => $run->id]);
    if (!$check['ok'] || $sittings !== $planned) {
        cli_error(sprintf(
            'Run %d: planned %d people, has %d rows for %d twins and %d sittings%s.',
            $run->id,
            $planned,
            $check['rows'],
            $check['distinct'],
            $sittings,
            $check['duplicates'] === [] ? '' : ' — twins more than once: ' . count($check['duplicates'])
        ));
    }
    $populations[] = $planned;
}
step(sprintf(
    'Population: %d runs, each its %s planned twins once, each with one sitting.',
    count($populations),
    implode('/', array_unique($populations))
));

// 4. Run it: a real browser, against real questions.
//
// This test's experiment takes the front of the execution line (#163). A worker claims only the sittings of the
// experiment holding the line, so on a busy installation this test would otherwise wait behind everything queued
// before it. Taken openly — the line says by whom and until when — and given back when the test ends, however it
// ends; whatever held the line before waits at its front and goes on afterwards. Other experiments' sittings are not
// touched: until 0.7.64 they were deferred for the duration instead and given their times back afterwards (#120).
// A deferral a killed older test left behind is given back first.
\local_catquizlab\local\queue_deferral::restore();
$front = \local_catquizlab\local\execution_queue::take_front(
    $experimentid,
    'cli/smoke.php',
    (max(1, (int) $options['minutes']) + 15) * MINSECS
);
if (empty($front['ok'])) {
    cli_error('The execution line could not be taken for this test (' . $front['reason'] . ').');
}
step('This experiment holds the execution line for the test'
    . ($front['preempted'] !== [] ? ' (experiment ' . implode(', ', $front['preempted']) . ' waits at its front meanwhile)' : '')
    . '.');
register_shutdown_function(static function () use ($experimentid): void {
    \local_catquizlab\local\execution_queue::release_front($experimentid, 'cli/smoke.php ended');
});

// For a load test, several workers at once: the race of #100 showed under
// load, not in a single browser.
if ((int) $options['concurrency'] > 0) {
    // For this test only: the installation's own setting comes back when it ends, however it ends.
    $concurrencybefore = get_config('local_catquizlab', 'worker_concurrency');
    register_shutdown_function(static function () use ($concurrencybefore): void {
        set_config('worker_concurrency', $concurrencybefore === false ? null : $concurrencybefore, 'local_catquizlab');
    });
    set_config('worker_concurrency', (int) $options['concurrency'], 'local_catquizlab');
}

$started = microtime(true);
worker_registry::reap();
$launch = worker_launcher::launch_pool(worker_launcher::config_from_settings());

if ((int) $launch['launched'] > 0) {
    step('Worker started and reported.', $started);
} else if (worker_registry::summary()['live'] > 0) {
    // The pipeline starts workers by itself, so on a live installation the
    // slots are often already taken — by processes that will pick these
    // attempts up exactly as a new one would. Refusing to continue here would
    // fail the test for the system working.
    step('Using the ' . worker_registry::summary()['live'] . ' worker(s) already running.', $started);
} else if (smoke_work_taken($experimentid) > 0) {
    // The work was already taken up — by a worker the preparation or the
    // pipeline started before this one. This worker found the queue empty and
    // left, which is correct, and the check above only asks who is running
    // now. Failing here reported a test as broken whose sittings were being
    // played or already collected.
    step('Work already taken up by an earlier worker.', $started);
} else {
    cli_writeln('  worker output: ' . substr((string) $launch['output'], -400));
    cli_error('No worker started and none running (' . $launch['reason'] . ').');
}
// The page as a signed-in person reads it while the run is played (#141 DoD 2).
$watcher = null;
if ($probe !== null && (string) $options['watch-page'] !== '') {
    $watcher = smoke_watch_start($experimentid, (string) $options['watch-page']);
    step('A browser reads the progress page alongside, as user ' . $watcher['username'] . '.');
}

// 5. Wait for it to actually play them.
$started = microtime(true);
$collected = 0;
$failed = 0;
$kicked = time();
while (time() < $deadline) {
    sleep(5);
    $probe?->take($experimentid);
    // What the pipeline tick does every minute (Worker CI on 995b4a7, legacy: the two workers "already running" were
    // the last of an earlier step's, on their way out; nobody took the queued sitting for four minutes): dead workers
    // reaped, free slots filled.
    if (time() - $kicked >= 60) {
        $kicked = time();
        worker_registry::reap();
        worker_launcher::launch_pool(worker_launcher::config_from_settings());
    }

    $collected = $DB->count_records_select(
        'local_catquizlab_attempt',
        'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = ?) AND status = ?',
        [$experimentid, attempt_scheduler::STATUS_COLLECTED]
    );
    $failed = $DB->count_records_select(
        'local_catquizlab_attempt',
        'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = ?) AND status = ?',
        [$experimentid, attempt_scheduler::STATUS_FAILED]
    );

    if ($collected + $failed >= $queued) {
        break;
    }
}
step($collected . ' collected, ' . $failed . ' failed.', $started);
// The last snapshot after the end: finished runs must say so, with nothing left (#160 AK08).
$probe?->take($experimentid);
if ($watcher !== null) {
    // One more reading of the finished state, then the browser is stopped and its user removed.
    sleep(6);
    smoke_watch_stop($watcher);
}
// What did not finish, each sitting with where it stands (audit 11.11.2026, #110/#134): before 0.7.59 a sitting
// left behind said nothing - in the load matrix one of twenty sat out the time limit in a retry's backoff after its
// worker failed ("DOM.resolveNode timed out") and every other worker had left the empty queue.
$unfinished = $DB->get_records_select(
    'local_catquizlab_attempt',
    'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = ?) AND status NOT IN (?, ?)',
    [$experimentid, attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_FAILED],
    'id ASC',
    'id, status, tries, nextruntime, leaseowner'
);
foreach ($unfinished as $sitting) {
    $last = $DB->get_records(
        'local_catquizlab_attemptlog',
        ['attemptid' => $sitting->id],
        'id DESC',
        'id, outcome, reasoncode, detail',
        0,
        1
    );
    $last = reset($last);
    cli_writeln(sprintf(
        '  NOT FINISHED: sitting %d, status %d, tries %d, next run %s, lease %s; last history: %s',
        $sitting->id,
        $sitting->status,
        $sitting->tries,
        (int) $sitting->nextruntime > time() ? 'in ' . ((int) $sitting->nextruntime - time()) . ' s' : 'due',
        (string) ($sitting->leaseowner ?? '') ?: '-',
        $last ? $last->outcome . ' ' . ($last->reasoncode ?? '') . ' ' . substr((string) $last->detail, 0, 120) : 'none'
    ));
}
$notfinished = count($unfinished);
// Where each one stood at the limit: its answers so far and how long since the last (#110, re-audit 19.11.2026): a
// sitting still answering is slow, one that stopped answering is stalled — two different findings.
$atlimit = [];
foreach ($unfinished as $sitting) {
    $engine = $DB->get_record_sql(
        'SELECT aa.id, aa.questionsattempted, aa.timemodified
           FROM {local_catquizlab_person} p
           JOIN {adaptivequiz_attempt} aa ON aa.userid = p.moodleuserid
          WHERE p.id = (SELECT personid FROM {local_catquizlab_attempt} WHERE id = ?)
       ORDER BY aa.id DESC',
        [$sitting->id],
        IGNORE_MULTIPLE
    );
    $atlimit[] = ['sitting' => (int) $sitting->id, 'status' => (int) $sitting->status,
        'answered' => $engine ? (int) $engine->questionsattempted : null,
        'idleseconds' => $engine ? time() - (int) $engine->timemodified : null];
    cli_writeln(sprintf(
        '    at the limit: sitting %d, %s answered, last answer %s',
        $sitting->id,
        $engine ? (string) (int) $engine->questionsattempted : 'nothing',
        $engine ? (time() - (int) $engine->timemodified) . ' s ago' : 'never'
    ));
}
$stall = max(1, (int) $options['stall']);
smoke_summary(['atlimit' => ['collected' => $collected, 'failed' => $failed, 'notfinished' => $notfinished,
    'stalled' => count(array_filter($atlimit, static fn(array $a): bool => $a['idleseconds'] === null
        || $a['idleseconds'] >= $stall)), 'sittings' => $atlimit], 'stallseconds' => $stall]);

// Everything above is the state at the time limit; everything below checks the sittings against each other and must
// not check a moving run (gate 12.11.2026): the workers kept playing after the limit, a sitting was collected between
// the reproduction package and the run's own contract, and the two differed for that alone. So this experiment's queued
// sittings are held back, the ones in play are given time to end, and only then is anything compared.
if ($notfinished > 0) {
    $started = microtime(true);
    $held = smoke_hold_own($experimentid, []);
    register_shutdown_function(static function () use (&$held): void {
        smoke_release_own($held);
    });
    $waituntil = time() + 240;
    $inplay = 0;
    while (($inplay = smoke_in_play($experimentid)) > 0 && time() < $waituntil) {
        sleep(5);
    }
    // A sitting whose execution failed in the meantime is queued again, with its retry's time: held back as well.
    $held = smoke_hold_own($experimentid, $held);
    $runs = 'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = ?) AND status = ?';
    $collected = $DB->count_records_select('local_catquizlab_attempt', $runs, [$experimentid, attempt_scheduler::STATUS_COLLECTED]);
    $failed = $DB->count_records_select('local_catquizlab_attempt', $runs, [$experimentid, attempt_scheduler::STATUS_FAILED]);
    step(sprintf(
        'Time limit: %d queued sitting(s) held back for the checks, %s; now %d collected, %d failed.',
        count($held),
        $inplay > 0 ? $inplay . ' still in play after 240 s' : 'the ones in play have ended',
        $collected,
        $failed
    ), $started);
    smoke_summary(['afterlimit' => ['collected' => $collected, 'failed' => $failed, 'held' => count($held),
        'inplay' => $inplay, 'seconds' => (int) round(microtime(true) - $started)]]);
}

// Every execution counts, not only the final state (#100). A navigation failure
// that a retry covered up is still a navigation failure: under load it is the
// one that, ten times over, stops a run.
if (!empty($options['no-navigation-failures'])) {
    [$insql, $inparams] = $DB->get_in_or_equal(
        array_keys($DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], '', 'id')) ?: [0],
        SQL_PARAMS_NAMED,
        'run'
    );
    $executions = $DB->get_records_select(
        'local_catquizlab_attemptlog',
        'runid ' . $insql . ' AND outcome = :failed',
        $inparams + ['failed' => \local_catquizlab\local\attempt_history::FAILED],
        'id ASC',
        'id, attemptid, tryno, detail'
    );
    $started = microtime(true);
    $navigation = 0;
    // Execution ends a test put there (worker fault "endexecution", the load step "resume"): counted apart, never as
    // a navigation failure, and checked against what was injected (0.7.79).
    $injected = 0;
    foreach ($executions as $execution) {
        if (stripos((string) $execution->detail, 'injected fault: endexecution') !== false) {
            $injected++;
            continue;
        }
        $pattern = '/Execution context was destroyed|did not reach the finish page|No expected state|fetch failed/i';
        if (preg_match($pattern, (string) $execution->detail)) {
            $navigation++;
            cli_writeln('  navigation failure: sitting ' . $execution->attemptid . ' try ' . $execution->tryno
                . ': ' . substr((string) $execution->detail, 0, 200));
        }
    }
    $total = (int) $DB->count_records_select(
        'local_catquizlab_attemptlog',
        'runid ' . $insql . ' AND outcome = :started',
        $inparams + ['started' => \local_catquizlab\local\attempt_history::STARTED]
    );
    step($total . ' executions, ' . count($executions) . ' failed, ' . $navigation . ' of them navigation or transport'
        . ($injected > 0 ? ', ' . $injected . ' ended by an injected fault' : '') . '.', $started);
    $expectends = (int) $options['expect-injected-ends'];
    if ($expectends > 0 && $injected !== $expectends) {
        smoke_summary(['verdict' => 'error']);
        cli_error($injected . ' execution(s) ended by the injected fault, ' . $expectends . ' expected.');
    }
    // Every failed execution by its reason (#107), not only the navigation
    // ones: a load test that passes on navigation can still hide failures of
    // another kind, retried until they succeeded.
    $reasons = $DB->get_records_sql(
        "SELECT COALESCE(reasoncode, 'none') AS reason, COUNT(1) AS n
           FROM {local_catquizlab_attemptlog}
          WHERE runid $insql AND outcome = :failed
       GROUP BY COALESCE(reasoncode, 'none')
       ORDER BY COUNT(1) DESC",
        $inparams + ['failed' => \local_catquizlab\local\attempt_history::FAILED]
    );
    foreach ($reasons as $reason) {
        cli_writeln(sprintf('    %-28s %d', $reason->reason, $reason->n));
    }
    // For the step's verdict (#110, CI d23b39c0): every failed execution by cause, each marked as a capacity cause
    // (the server or the network overloaded, \local_catquizlab\local\circuit_breaker::CAPACITY_CAUSES) or not, and
    // what the load guard did meanwhile — the one place that knows both lists.
    $byreason = [];
    foreach ($reasons as $reason) {
        $byreason[(string) $reason->reason] = ['n' => (int) $reason->n,
            'capacity' => in_array((string) $reason->reason, \local_catquizlab\local\circuit_breaker::CAPACITY_CAUSES, true)];
    }
    $trips = $DB->get_records_select(
        'local_catquizlab_runlog',
        'event = :event AND timecreated >= :since',
        ['event' => \local_catquizlab\local\run_log::LOAD_THROTTLED, 'since' => $experimentsince],
        'id ASC',
        'id, timecreated, detail'
    );
    $drained = $DB->get_records_select(
        'local_catquizlab_runlog',
        'event = :event AND timecreated >= :since',
        ['event' => \local_catquizlab\local\run_log::WORKERS_DRAINING, 'since' => $experimentsince],
        'id ASC',
        'id, detail'
    );
    $askedtostop = 0;
    $drainlimit = null;
    foreach ($drained as $row) {
        $said = json_decode((string) $row->detail, true) ?: [];
        $askedtostop += (int) ($said['workers'] ?? 0);
        $drainlimit = (int) ($said['limit'] ?? 0);
    }
    $guard = ['trips' => count($trips), 'first' => $trips ? (int) reset($trips)->timecreated : null,
        'drained' => $askedtostop, 'limit' => $drainlimit];
    // And each of them, as it was recorded (up to 200): a cause counted is not a cause read (CI d23b39c0 had nine
    // state mismatches and one unknown failure, and no text of any of them in the artefacts).
    $failures = [];
    $failedrows = $DB->get_records_select(
        'local_catquizlab_attemptlog',
        'runid ' . $insql . ' AND outcome = :failed',
        $inparams + ['failed' => \local_catquizlab\local\attempt_history::FAILED],
        'id ASC',
        'id, attemptid, tryno, reasoncode, timecreated, detail',
        0,
        200
    );
    foreach ($failedrows as $row) {
        $failures[] = ['sitting' => (int) $row->attemptid, 'try' => (int) $row->tryno, 'reason' => $row->reasoncode,
            'time' => (int) $row->timecreated, 'detail' => \core_text::substr((string) $row->detail, 0, 600)];
    }
    // Every sitting of the step by the state it ended in, and every execution by its outcome (#110 re-audit
    // 21.11.2026: a step's verdict counts them all, and the counts must add up — nothing may drop out between them).
    $bystatus = $DB->get_records_sql(
        "SELECT status, COUNT(1) AS n FROM {local_catquizlab_attempt} WHERE runid $insql GROUP BY status",
        $inparams
    );
    $sched = \local_catquizlab\local\attempt_scheduler::class;
    $names = [$sched::STATUS_QUEUED => 'queued', $sched::STATUS_RUNNING => 'running', $sched::STATUS_COLLECTED => 'collected',
        $sched::STATUS_TRACEPENDING => 'collected', $sched::STATUS_VALIDATED => 'collected', $sched::STATUS_FAILED => 'failed',
        $sched::STATUS_CANCELLED => 'cancelled'];
    $sittings = ['total' => 0, 'queued' => 0, 'running' => 0, 'collected' => 0, 'failed' => 0, 'cancelled' => 0,
        'other' => 0];
    foreach ($bystatus as $row) {
        $sittings[$names[(int) $row->status] ?? 'other'] += (int) $row->n;
        $sittings['total'] += (int) $row->n;
    }
    // The sittings that failed for good, each with the cause of its last execution.
    $lastcause = [];
    foreach ($failures as $failure) {
        $lastcause[$failure['sitting']] = $failure['reason'];
    }
    $sittings['failedsittings'] = [];
    $failedids = $DB->get_fieldset_select(
        'local_catquizlab_attempt',
        'id',
        'runid ' . $insql . ' AND status = :failedstatus',
        $inparams + ['failedstatus' => $sched::STATUS_FAILED]
    );
    foreach ($failedids as $id) {
        $sittings['failedsittings'][] = ['sitting' => (int) $id, 'cause' => $lastcause[(int) $id] ?? null];
    }
    $outcomes = [];
    $byoutcome = $DB->get_records_sql(
        "SELECT outcome, COUNT(1) AS n FROM {local_catquizlab_attemptlog} WHERE runid $insql GROUP BY outcome",
        $inparams
    );
    foreach ($byoutcome as $row) {
        $outcomes[(string) $row->outcome] = (int) $row->n;
    }
    // The reads a worker sent once more because the server had closed the connection before any response (CI
    // 26.11.2026, c6ec43c2): no failed execution, and still counted and said, not hidden by the resend.
    $resent = \local_catquizlab\local\worker_launcher::resends($experimentsince);
    if ($resent['n'] > 0) {
        cli_writeln('  ' . $resent['n'] . ' read(s) sent once more on a new connection, the server having closed the '
            . 'one used before any response:');
        foreach ($resent['lines'] as $line) {
            cli_writeln('    ' . $line);
        }
    }
    smoke_summary(['executions' => ['total' => $total, 'failed' => count($executions), 'navigation' => $navigation,
        'injected' => $injected, 'resent' => $resent,
        'reasons' => (object) $byreason, 'failures' => $failures, 'outcomes' => (object) $outcomes],
        'sittings' => $sittings, 'loadguard' => $guard]);
    if ($guard['trips'] > 0) {
        cli_writeln(sprintf('  Load guard: tripped %d time(s), first at %s; %d worker(s) asked to finish their sitting and '
            . 'stop, limit %s.', $guard['trips'], gmdate('H:i:s', $guard['first']), $guard['drained'], $guard['limit'] ?? '?'));
    }
    // Still in play after the limit and the wait: the run moves, and a comparison of sittings while it moves compares
    // two states (gate 12.11.2026). Said and stopped here, with what is known: nothing compared.
    if (!empty($inplay)) {
        // How the engine judged the sittings collected so far — read, not compared (CI 20.11.2026: without it the
        // step's verdict said "no valid sitting", having counted none).
        $observations = new \local_catquizlab\local\results_query(['experimentid' => $experimentid, 'validity' => 'all']);
        foreach ($observations->each_observation() as $observation) {
            $state = (string) $observation['validitystate'];
            $GLOBALS['smokesummary']['validity'][$state] = ($GLOBALS['smokesummary']['validity'][$state] ?? 0) + 1;
        }
        smoke_summary(['verdict' => 'overload']);
        cli_error($inplay . ' sitting(s) still in play after the limit and the wait: the run is still moving, no '
            . 'sitting compared' . ($navigation > 0 ? '; ' . $navigation . ' execution(s) failed on navigation or transport' : '')
            . '.');
    }
    $samples = $DB->get_records_select(
        'local_catquizlab_attemptlog',
        'runid ' . $insql . ' AND outcome = :failed',
        $inparams + ['failed' => \local_catquizlab\local\attempt_history::FAILED],
        'id ASC',
        'id, reasoncode, detail',
        0,
        3
    );
    foreach ($samples as $sample) {
        cli_writeln('    e.g. ' . ($sample->reasoncode ?? 'none') . ': ' . substr((string) $sample->detail, 0, 220));
    }
    // Said at the end, after every check of the sittings that were collected (#110, CI d23b39c0: the check stopped
    // the test before any of them, so the step's verdict had nothing to go on but "error").
    $navigationfailed = $navigation;
}

// Issue #134: submissions that ended uncertainly were reconciled with the
// server and continued — and no question was answered twice, none lost. Run
// with CATQUIZLAB_FAULTS set for the worker, e.g. lostresponse@5,lostrequest@9.
$expectrecovered = (int) $options['expect-recovered'];
if ($expectrecovered > 0) {
    [$insql, $inparams] = $DB->get_in_or_equal(
        array_keys($DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], '', 'id')) ?: [0],
        SQL_PARAMS_NAMED,
        'rrun'
    );
    $recovered = $DB->get_records_select(
        'local_catquizlab_attemptlog',
        'runid ' . $insql . ' AND outcome = :recovered',
        $inparams + ['recovered' => \local_catquizlab\local\attempt_history::RECOVERED],
        'id ASC',
        'id, attemptid, reasoncode, detail'
    );
    foreach ($recovered as $row) {
        cli_writeln('  recovered: sitting ' . $row->attemptid . ' ' . $row->reasoncode . ': ' . $row->detail);
    }
    if (count($recovered) < $expectrecovered) {
        cli_error(count($recovered) . ' reconciled submission(s) recorded, ' . $expectrecovered . ' expected.');
    }
    // Exactly as many of each kind as were injected (#110): a slow response is one reconciliation, never a loop of
    // timeouts and retries.
    $byreason = array_count_values(array_map(static fn(\stdClass $row): string => (string) $row->reasoncode, $recovered));
    foreach (array_filter(explode(',', (string) $options['expect-recovered-reasons'])) as $expected) {
        [$code, $n] = array_pad(explode(':', trim($expected), 2), 2, '0');
        $got = $byreason[$code] ?? 0;
        step('reconciled with ' . $code . ': ' . $got . ' (expected ' . (int) $n . ')');
        if ($got !== (int) $n) {
            cli_error($got . ' reconciliation(s) with ' . $code . ', exactly ' . (int) $n . ' expected.');
        }
    }
    // Every question of every collected sitting answered exactly once.
    $sittings = $DB->get_records_select(
        'local_catquizlab_attempt',
        'runid ' . $insql . ' AND engineattemptid > 0',
        $inparams,
        '',
        'id, engineattemptid'
    );
    foreach ($sittings as $sitting) {
        // The same check the unit tests hold the recovery to (sitting_integrity, #133).
        $check = \local_catquizlab\local\sitting_integrity::check((int) $sitting->engineattemptid);
        step('sitting ' . $sitting->id . ': ' . $check['answered'] . ' answered, ' . $check['presented'] . ' presented, '
            . $check['distinct'] . ' distinct questions, answer steps per question '
            . implode('/', array_unique($check['steps'])));
        if (!$check['ok']) {
            cli_error('Sitting ' . $sitting->id . ': a question presented or answered twice, or an answer lost ('
                . implode(', ', $check['problems']) . ').');
        }
    }
}

// Issue #216 AK01: a page that failed once and opened on the second try is no failed execution. What it must leave is the
// evidence: one row a page with the HTTP 500, and the server's own first failure of that execution, asked for by the test.
$expectreopened = (int) $options['expect-reopened'];
if ($expectreopened > 0) {
    $reopened = $DB->get_records_sql(
        "SELECT l.id, l.attemptid, l.tryno, l.executionid, l.diagnosis, l.detail
           FROM {local_catquizlab_attemptlog} l
           JOIN {local_catquizlab_run} r ON r.id = l.runid
          WHERE r.experimentid = :experimentid AND l.outcome = :recovered AND l.reasoncode = :code
       ORDER BY l.id",
        ['experimentid' => $experimentid, 'recovered' => \local_catquizlab\local\attempt_history::RECOVERED,
            'code' => \local_catquizlab\local\attempt_history::PAGE_REOPENED]
    );
    $sittings = [];
    foreach ($reopened as $row) {
        $page = (array) ((json_decode((string) $row->diagnosis, true) ?: [])['reopening'] ?? []);
        step('sitting ' . $row->attemptid . ' try ' . $row->tryno . ' (execution #' . $row->executionid . '): ' . $row->detail);
        if ((array) ($page['statuses'] ?? []) !== [500] || (int) ($page['opened'] ?? 0) !== 2) {
            cli_error('Sitting ' . $row->attemptid . ': one HTTP 500 and a second opening expected, found '
                . json_encode($page) . '.');
        }
        // The execution that met the error is the one that finished: no failure beside it, no further try.
        $of = ['executionid' => $row->executionid];
        $ends = $DB->get_records('local_catquizlab_attemptlog', $of, 'id', 'id, outcome, diagnosis');
        $outcomes = array_column($ends, 'outcome');
        if (
            !in_array(\local_catquizlab\local\attempt_history::COLLECTED, $outcomes, true)
            || in_array(\local_catquizlab\local\attempt_history::FAILED, $outcomes, true)
        ) {
            cli_error('Execution #' . $row->executionid . ' did not go on to its end after the page opened: '
                . implode(', ', $outcomes) . '.');
        }
        $kept = false;
        foreach ($ends as $end) {
            $first = (array) ((json_decode((string) $end->diagnosis, true) ?: [])['earlierfailure'] ?? []);
            $kept = $kept || ((int) ($first['status'] ?? 0) === 500
                && (string) ($first['exception']['errorcode'] ?? '') === 'testfault');
        }
        if (!$kept) {
            cli_error('Execution #' . $row->executionid . ': the server\'s own line of the error is lost.');
        }
        $tries = (int) $DB->get_field('local_catquizlab_attempt', 'tries', ['id' => $row->attemptid]);
        if ($tries !== (int) $row->tryno) {
            cli_error('Sitting ' . $row->attemptid . ' used ' . $tries . ' tries, the page opened again in try '
                . $row->tryno . '.');
        }
        $sittings[(int) $row->attemptid] = true;
    }
    if (count($reopened) !== $expectreopened || count($sittings) !== $expectreopened) {
        cli_error(count($reopened) . ' page(s) opened again in ' . count($sittings) . ' sitting(s), exactly '
            . $expectreopened . ' expected, one a sitting.');
    }
}
$expectanswers = (int) $options['expect-answers'];
if ($expectanswers > 0) {
    $played = $DB->get_records_sql(
        "SELECT a.id, a.engineattemptid
           FROM {local_catquizlab_attempt} a
           JOIN {local_catquizlab_run} r ON r.id = a.runid
          WHERE r.experimentid = :experimentid",
        ['experimentid' => $experimentid]
    );
    foreach ($played as $sitting) {
        $check = \local_catquizlab\local\sitting_integrity::check((int) $sitting->engineattemptid);
        if (!$check['ok'] || (int) $check['answered'] !== $expectanswers || (int) $check['distinct'] !== $expectanswers) {
            cli_error('Sitting ' . $sitting->id . ': ' . $check['answered'] . ' answered, ' . $check['distinct']
                . ' distinct questions, exactly ' . $expectanswers . ' expected.');
        }
    }
    step('answers: ' . count($played) . ' sitting(s) with exactly ' . $expectanswers . ' different questions each');
}

// Issue #187 DoD02: a server error before a page — here asked for by the test, in the second execution of a sitting
// whose first was ended — is the server's, transient: kept as the primary error, retried, never an identity verdict,
// never a pause; the sitting goes on in its engine attempt and question usage, nothing answered twice.
$expectservererrors = (int) $options['expect-server-errors'];
if ($expectservererrors > 0) {
    $runids = array_map('intval', array_keys($DB->get_records(
        'local_catquizlab_run',
        ['experimentid' => $experimentid],
        '',
        'id, manifestjson'
    )));
    [$insql, $inparams] = $DB->get_in_or_equal($runids ?: [0], SQL_PARAMS_NAMED, 'serun');
    $failedrows = $DB->get_records_select(
        'local_catquizlab_attemptlog',
        'runid ' . $insql . ' AND outcome = :failed',
        $inparams + ['failed' => \local_catquizlab\local\attempt_history::FAILED],
        'id ASC',
        'id, attemptid, tryno, executionid, reasoncode, detail, diagnosis'
    );
    $withprimary = 0;
    foreach ($failedrows as $row) {
        $primary = (array) ((json_decode((string) $row->diagnosis, true) ?: [])['primary'] ?? []);
        // The executions the activity page's server error ended; an execution ended otherwise keeps the reconciled
        // answer's error as its first failed request, and its own code.
        $fromtest = (string) ($primary['exception']['errorcode'] ?? '') === 'testfault';
        if (!$fromtest || strpos((string) $row->detail, '[nav:') === false) {
            continue;
        }
        $withprimary++;
        step('sitting ' . $row->attemptid . ' try ' . $row->tryno . ' (execution #' . $row->executionid . '): '
            . $row->reasoncode . ', primary HTTP ' . (int) ($primary['status'] ?? 0) . ' ' . ($primary['path'] ?? ''));
        if ((string) $row->reasoncode !== 'http_error' || (int) ($primary['status'] ?? 0) !== 500) {
            cli_error('Sitting ' . $row->attemptid . ': the server error was classed ' . $row->reasoncode
                . ', not as the transient http_error with its primary HTTP 500.');
        }
    }
    if ($withprimary !== $expectservererrors) {
        cli_error($withprimary . ' execution(s) failed on the server error with its primary error kept, exactly '
            . $expectservererrors . ' expected.');
    }
    $held = $DB->count_records_select(
        'local_catquizlab_attemptlog',
        'runid ' . $insql . ' AND outcome = :held',
        $inparams + ['held' => \local_catquizlab\local\attempt_history::HELD]
    );
    $paused = array_filter($runids, static fn(int $id): bool => \local_catquizlab\local\run_lifecycle::is_paused($id));
    step('held: ' . $held . ', runs paused: ' . count($paused));
    if ($held > 0 || $paused !== []) {
        cli_error('A server error held a sitting or paused a run.');
    }
    // One engine attempt and one question usage per sitting, whatever its executions did; nothing answered twice.
    $engines = $DB->get_records_sql(
        "SELECT attemptid, COUNT(DISTINCT engineattemptid) AS n
           FROM {local_catquizlab_attemptlog}
          WHERE runid {$insql} AND engineattemptid > 0
       GROUP BY attemptid",
        $inparams
    );
    foreach ($engines as $engine) {
        if ((int) $engine->n > 1) {
            cli_error('Sitting ' . $engine->attemptid . ': ' . $engine->n . ' engine attempts over its executions.');
        }
    }
    foreach (
        $DB->get_records_select(
            'local_catquizlab_attempt',
            'runid ' . $insql . ' AND engineattemptid > 0',
            $inparams,
            '',
            'id, engineattemptid'
        ) as $sitting
    ) {
        $check = \local_catquizlab\local\sitting_integrity::check((int) $sitting->engineattemptid);
        $usage = (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['id' => (int) $sitting->engineattemptid]);
        $bound = \local_catquizlab\local\engine_identity::snapshot((int) $sitting->id, 'smoke');
        step('sitting ' . $sitting->id . ': engine attempt ' . $sitting->engineattemptid . ', usage ' . $usage . ' (bound '
            . (int) $bound['qubaid'] . '), ' . $check['answered'] . ' answered, ' . $check['distinct'] . ' distinct');
        if (!$check['ok'] || !$bound['bound'] || (int) $bound['qubaid'] !== $usage) {
            cli_error('Sitting ' . $sitting->id . ': another usage than its own, or a question answered twice or lost ('
                . implode(', ', $check['problems']) . ').');
        }
    }
}

if ($failed > 0) {
    $errors = $DB->get_records_select(
        'local_catquizlab_attempt',
        'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = ?) AND status = ?',
        [$experimentid, attempt_scheduler::STATUS_FAILED],
        'id ASC',
        'id, lasterror',
        0,
        3
    );
    foreach ($errors as $error) {
        cli_writeln('  attempt ' . $error->id . ': ' . substr((string) $error->lasterror, 0, 500));
    }
}

if ($collected === 0) {
    cli_error('No attempt was played to completion.');
}

// 6. More than one question each, or it was not an adaptive test.
// The per-item trace the worker wrote back. One answer proves nothing about an
// adaptive test: the second question is the first one that depended on how the
// first was answered, which is the mechanism under test.
$traces = $DB->get_records_select(
    'local_catquizlab_attempt',
    'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = ?) AND status = ?',
    [$experimentid, attempt_scheduler::STATUS_COLLECTED],
    'id ASC',
    'id, engineattemptid, tracejson'
);

$shortest = PHP_INT_MAX;
$stopreasons = [];
$short = [];
foreach ($traces as $trace) {
    $decoded = json_decode((string) $trace->tracejson, true);

    // The trace's own count, not the number of fields in it. Counting the keys
    // gave a stable 13 for every strategy and every budget — which was the
    // number of things the trace records about an attempt, not the number of
    // questions the attempt answered. It answered twenty.
    $answered = (int) ($decoded['steps'] ?? ($decoded['nitems'] ?? 0));
    $shortest = min($shortest, $answered);
    if ($answered < $minanswers) {
        $short[(int) $trace->id] = ['answered' => $answered, 'stopreason' => (string) ($decoded['stopreason'] ?? ''),
            'engineattemptid' => (int) ($trace->engineattemptid ?? 0)];
    }

    if (!empty($decoded['stopreason'])) {
        $stopreasons[(string) $decoded['stopreason']] = true;
    }
}
if ($traces === []) {
    cli_error('No collected attempt has a trace.');
}
// Too short fails the test too — after the contract and the ends below are checked and printed (#123): why a sitting
// ended early (the pool, a rule, the engine) is what the case is for.
$tooshort = $shortest < $minanswers;
step(($tooshort ? 'TOO SHORT: the shortest attempt answered ' : 'Every collected attempt answered at least ') . $shortest
    . ' questions (needed ' . $minanswers . '); stopped because: '
    . (implode(', ', array_keys($stopreasons)) ?: 'unrecorded') . '.');
// Each sitting that ended short, with the engine's own end code beside the trace's (audit 11.11.2026, #110): the cause
// per sitting, not one line for all of them.
if ($short !== []) {
    $enginestatus = [];
    $engineids = array_filter(array_column($short, 'engineattemptid'));
    if ($engineids !== [] && $DB->get_manager()->table_exists('local_catquiz_attempts')) {
        [$inengine, $engineparams] = $DB->get_in_or_equal(array_values($engineids), SQL_PARAMS_NAMED);
        $enginestatus = $DB->get_records_select_menu(
            'local_catquiz_attempts',
            "component IN ('adaptivequiz', 'mod_adaptivequiz') AND attemptid " . $inengine,
            $engineparams,
            '',
            'attemptid, status'
        );
    }
    foreach ($short as $id => $entry) {
        $status = $enginestatus[$entry['engineattemptid']] ?? null;
        cli_writeln(sprintf(
            '  short: sitting %d answered %d; trace stop "%s"; engine attempt %d status %s%s',
            $id,
            $entry['answered'],
            $entry['stopreason'],
            $entry['engineattemptid'],
            $status === null ? 'unknown' : (string) $status,
            $status !== null && (int) $status === 10 ? ' (the questions ran out before the minimum: the engine\'s end)' : ''
        ));
    }
}

// 7. Results: numbers, not just rows.
$started = microtime(true);
foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid]) as $run) {
    \local_catquizlab\local\result_aggregator::aggregate((int) $run->id);
}

$results = $DB->count_records_select(
    'local_catquizlab_result',
    'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = ?)',
    [$experimentid]
);
if ($results === 0) {
    cli_error('Attempts were collected but produced no results.');
}
step($results . ' result rows.', $started);

// The numbers themselves. Rows existing is not the same as rows meaning
// something: an aggregation that wrote zeros would pass a row count and fail
// anybody trying to use the result.
$metrics = $DB->get_records_select(
    'local_catquizlab_result',
    'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = ?)',
    [$experimentid],
    'metric ASC',
    'id, metric, scope, value'
);

$named = [];
foreach ($metrics as $metric) {
    $named[$metric->metric] = (float) $metric->value;
}

// Recovery of the true ability is what this whole apparatus exists to measure.
// Without it, everything above it ran and produced nothing worth having.
$wanted = ['n', 'rmse', 'bias'];
$missing = [];
foreach ($wanted as $key) {
    if (!array_key_exists($key, $named)) {
        $missing[] = $key;
    }
}

foreach (array_slice($named, 0, 8, true) as $key => $value) {
    cli_writeln(sprintf('  %-16s %.4f', $key, $value));
}

if ($missing !== []) {
    cli_error('Results are missing: ' . implode(', ', $missing));
}

// No valid observation fails the test — after the contract and the ends below are checked and printed (#123): a case
// whose sittings all ended invalid says why, sitting by sitting, instead of stopping before it.
$noobservations = (array_key_exists('n', $named) ? (int) $named['n'] : 0) < 1;

$withestimate = array_key_exists('n', $named) ? (int) $named['n'] : 0;

// Issue #123: every parameter from the cell to the sittings, and every limit a
// sitting broke. Drift or a replaced value is a defect of the chain; a limit
// overstepped is a defect of the engine; a minimum the pool could not supply
// is a design violation, reported and not failed.
$started = microtime(true);
$defects = [];
foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC', 'id') as $run) {
    $contract = \local_catquizlab\local\run_contract::chain((int) $run->id);
    foreach ($contract['rows'] as $row) {
        if (
            in_array($row['status'], [\local_catquizlab\local\run_contract::DRIFT,
                \local_catquizlab\local\run_contract::REPLACED], true)
        ) {
            $defects[] = sprintf(
                'run %d %s: %s (requested %s, effective %s, engine %s)',
                $run->id,
                $row['param'],
                $row['status'],
                json_encode($row['requested']),
                json_encode($row['effective']),
                json_encode($row['provisioned'])
            );
        }
    }
    foreach ($contract['violations'] as $rule => $count) {
        $kind = \local_catquizlab\local\run_contract::RULES[$rule];
        cli_writeln(sprintf('  contract run %d: %s × %d (%s)', $run->id, $rule, $count, $kind));
        if ($kind === 'defect') {
            $defects[] = sprintf('run %d: %s × %d', $run->id, $rule, $count);
        }
    }
}
step('Parameter chain checked: ' . ($defects === [] ? 'no defect.' : count($defects) . ' defect(s).'), $started);
if ($defects !== []) {
    foreach ($defects as $defect) {
        cli_writeln('  DEFECT: ' . $defect);
    }
    cli_error('The run did not keep to its contract (#123).');
}

// Issue #123: the same end and the same length wherever a sitting is shown — the engine's own record, the analysis
// (attempt detail and every tab), the export of sittings, the reproduction package — sitting by sitting.
$started = microtime(true);
$disagreements = smoke_ends_agree($experimentid);
step('Ends compared sitting by sitting (engine, analysis, export, package): '
    . ($disagreements === [] ? 'all agree.' : count($disagreements) . ' disagreement(s).'), $started);
if ($disagreements !== []) {
    foreach ($disagreements as $line) {
        cli_writeln('  DISAGREES: ' . $line);
    }
    cli_error('A sitting ends differently in different places (#123).');
}

// Every place that shows a sitting says the same of it (#136 AK 5, re-audit 19.11.2026), under the dashboard's filter
// and with every sitting: the analysis the tables read, the CSV and the JSON export of the sittings and of the scale
// results, and the plots as drawn — validity, SE, TI@n, the engine's end, the limits broken, the engine's count, the
// items given per scale (the actual scale exposure, from the steps) — against this engine, whichever set is installed.
$started = microtime(true);
$outputs = \local_catquizlab\local\output_agreement::check($experimentid);
step('Outputs compared (analysis and tables, CSV, JSON, plots; filters valid, invalid, unknown, all; provenance): '
    . ($outputs['problems'] === [] ? 'all agree, ' . $outputs['facts'] . '.' : count($outputs['problems'])
    . ' disagreement(s).'), $started);
smoke_summary(['outputs' => $outputs]);
if ($outputs['problems'] !== []) {
    foreach (array_slice($outputs['problems'], 0, 40) as $line) {
        cli_writeln('  DISAGREES: ' . $line);
    }
    cli_error('A sitting is shown differently in different outputs (#136 AK 5).');
}

// The same items in every strategy cell of a replication (#154 DoD4): on this real setup, its runs provisioned in
// parallel by the workers, every pool keyed and every group of runs that must share a pool sharing it to the bit.
$started = microtime(true);
$identity = \local_catquizlab\local\item_identity::compare($experimentid);
foreach ($identity['groups'] as $group) {
    step(
        'Item identity ' . $group['label'] . ': ' . count($group['runs']) . ' run(s), '
        . implode('/', array_unique(array_column($group['runs'], 'items'))) . ' items, '
        . ($group['identical'] ? 'identical, pool ' . substr((string) $group['fingerprint'], 0, 16) : 'NOT identical') . '.',
        $started
    );
}
foreach ($identity['problems'] as $line) {
    cli_writeln('  IDENTITY: ' . $line);
}
if (!$identity['ok'] || $identity['legacy'] !== [] || $identity['groups'] === []) {
    cli_error('The runs of this experiment do not have keyed, identical pools where they must (#154).');
}

// The same twin answers the same item alike in every strategy cell (#155): from the step export, as an analyst reads it.
if ($strategies !== [] && count($strategies) > 1) {
    $started = microtime(true);
    $paired = smoke_paired_answers($experimentid, (string) $options['pairs']);
    step('Paired answers: ' . $paired['steps'] . ' played step(s) in ' . $paired['runs'] . ' runs, '
        . $paired['shared'] . ' item(s) presented to the same twin in two or more runs, '
        . count($paired['disagree']) . ' answered differently, ' . count($paired['unfaithful'])
        . ' recorded otherwise than drawn (RNG schema ' . implode(', ', $paired['schemas']) . ').', $started);
    foreach (array_slice($paired['disagree'], 0, 20) as $line) {
        cli_writeln('  DIFFERS: ' . $line);
    }
    foreach (array_slice($paired['unfaithful'], 0, 20) as $line) {
        cli_writeln('  NOT AS DRAWN: ' . $line);
    }
    if ($paired['schemas'] !== [2]) {
        cli_error('A run of this experiment was not drawn under RNG schema 2 (#155).');
    }
    if ($paired['shared'] === 0) {
        // Nothing compared is no evidence: the strategies never presented one item to one twin twice.
        cli_error('No item was presented to the same twin in two runs: nothing to compare (#155).');
    }
    if ($paired['disagree'] !== []) {
        cli_error('A twin answered the same item differently in two strategy cells (#155).');
    }
    if ($paired['unfaithful'] !== []) {
        cli_error('A played answer differs from the drawn one (#155).');
    }
}

// Every forecast against the actual end of its run (#160 DoD04/DoD05).
if ($probe !== null) {
    $report = $probe->finish($experimentid);
    foreach ($report['lines'] as $line) {
        cli_writeln('  ' . $line);
    }
    step('ETA probe: ' . $report['snapshots'] . ' snapshots, ' . count($report['violations'])
        . ' contradiction(s), ' . $report['parallel'] . ' with two or more runs in flight.');
    foreach ($report['violations'] as $line) {
        cli_writeln('  CONTRADICTS: ' . $line);
    }
    if ($report['violations'] !== []) {
        cli_error('The progress snapshot contradicted itself (#160).');
    }
    if ($report['runs'] >= 2 && $report['parallel'] === 0) {
        cli_error('No snapshot had two runs in flight at once: the parallel case of #160 was not exercised.');
    }
    if ($watcher !== null) {
        $watched = smoke_watch_check($watcher['file'], $probe->snapshots());
        foreach ($watched['lines'] as $line) {
            cli_writeln('  ' . $line);
        }
        step('Page read alongside: ' . $watched['readings'] . ' readings, ' . count($watched['violations'])
            . ' contradiction(s).');
        foreach ($watched['violations'] as $line) {
            cli_writeln('  CONTRADICTS: ' . $line);
        }
        if ($watched['violations'] !== []) {
            cli_error('The progress page contradicted the server (#141).');
        }
    }
}

if (!empty($navigationfailed)) {
    smoke_summary(['verdict' => 'navigation']);
    cli_error($navigationfailed . ' execution(s) failed on navigation or transport.'
        . ($notfinished > 0 ? ' ' . $notfinished . ' of ' . $queued . ' sittings did not finish in the time limit.' : ''));
}
if (!empty($options['require-all']) && $notfinished > 0) {
    smoke_summary(['verdict' => 'deadline']);
    cli_error($notfinished . ' of ' . $queued . ' sittings did not finish in ' . (int) $options['minutes']
        . ' minutes (listed above).');
}
if ($tooshort) {
    smoke_summary(['verdict' => 'tooshort']);
    cli_error('Attempts answered fewer than ' . $minanswers . ' questions (shortest: ' . $shortest . ').');
}
if ($noobservations) {
    smoke_summary(['verdict' => 'noobservations']);
    cli_error('Results report no observations.');
}

// The line goes on with whatever this test displaced.
\local_catquizlab\local\execution_queue::release_front($experimentid, 'cli/smoke.php done');

if (empty($options['keep'])) {
    \local_catquizlab\local\purger::delete_experiment($experimentid, true, true);
    step('Cleaned up.');
}

smoke_summary(['verdict' => 'pass', 'collected' => $collected, 'withestimate' => $withestimate, 'results' => $results]);
cli_writeln('');
cli_writeln('PASS: ' . $collected . ' attempts played, ' . $withestimate
    . ' with estimates, ' . $results . ' result rows.');
exit(0);

/**
 * Add to what --summary=FILE will say; the file is written when the test ends, however it ends.
 *
 * @param mixed[] $fields Fields to set.
 * @return void
 */
function smoke_summary(array $fields): void {
    $GLOBALS['smokesummary'] = $fields + ($GLOBALS['smokesummary'] ?? []);
}

/**
 * Sittings of this experiment already being played or collected.
 *
 * @param int $experimentid The smoke experiment.
 * @return int
 */
function smoke_work_taken(int $experimentid): int {
    global $DB;

    return (int) $DB->count_records_sql(
        'SELECT COUNT(1)
           FROM {local_catquizlab_attempt} a
           JOIN {local_catquizlab_run} r ON r.id = a.runid
          WHERE r.experimentid = :experimentid AND a.status IN (:running, :collected)',
        [
            'experimentid' => $experimentid,
            'running'      => attempt_scheduler::STATUS_RUNNING,
            'collected'    => attempt_scheduler::STATUS_COLLECTED,
        ]
    );
}

/**
 * Every collected sitting's end and length, compared between the engine and every place that shows them (#123).
 *
 * The engine's code is read here from the engine's own tables (its status, the host's stop code) and the trace's stop
 * text, independently of the analysis; the analysis' observation is what the attempt detail and the tabs show; the
 * export row is what a CSV or JSON holds; the package's contract is what a reproduction package holds.
 *
 * @param int $experimentid The smoke experiment.
 * @return string[] One line per disagreement; empty when all agree.
 */
function smoke_ends_agree(int $experimentid): array {
    global $DB;

    $out = [];
    // The sittings first, and only these compared: one collected while the analysis and the export are read would be
    // missing from whichever was read before it - a difference of timing, not of ends.
    $sittings = $DB->get_records_sql(
        'SELECT a.id, a.engineattemptid, a.tracejson
           FROM {local_catquizlab_attempt} a
           JOIN {local_catquizlab_run} r ON r.id = a.runid
          WHERE r.experimentid = ? AND a.status = ?',
        [$experimentid, attempt_scheduler::STATUS_COLLECTED]
    );
    $query = new \local_catquizlab\local\results_query(['experimentid' => $experimentid, 'validity' => 'all']);
    $observations = [];
    foreach ($query->each_observation() as $observation) {
        $observations[(int) $observation['attemptid']] = $observation;
    }
    $export = [];
    foreach (
        \local_catquizlab\local\results_export::iterate(
            new \local_catquizlab\local\results_query(['experimentid' => $experimentid, 'validity' => 'all']),
            \local_catquizlab\local\results_export::LEVEL_ATTEMPT
        )['rows'] as $row
    ) {
        $export[(int) $row['attemptid']] = $row;
    }
    $hasengine = $DB->get_manager()->table_exists('local_catquiz_attempts');
    $hostcolumns = $DB->get_columns('adaptivequiz_attempt');
    foreach ($sittings as $sitting) {
        $id = (int) $sitting->id;
        $trace = json_decode((string) $sitting->tracejson, true) ?: [];
        $status = $hasengine ? $DB->get_field_select(
            'local_catquiz_attempts',
            'status',
            "component IN ('adaptivequiz', 'mod_adaptivequiz') AND attemptid = ?",
            [(int) $sitting->engineattemptid]
        ) : false;
        $host = isset($hostcolumns['stopcode'])
            ? $DB->get_field('adaptivequiz_attempt', 'stopcode', ['id' => (int) $sitting->engineattemptid]) : false;
        $engine = (string) \local_catquizlab\local\reason_catalog::engine_code(
            (string) ($trace['stopreason'] ?? ''),
            $status === false || $status === null ? null : (int) $status,
            $host === false || $host === null ? null : (string) $host
        );
        $observation = $observations[$id] ?? null;
        $row = $export[$id] ?? null;
        if ($observation === null || $row === null) {
            $out[] = 'sitting ' . $id . ': ' . ($observation === null ? 'not in the analysis' : 'not in the export');
            continue;
        }
        // The analysis classifies the engine's end into the lab's outcomes (reason_catalog::outcome()); where the
        // engine's own code fixes the outcome, it must be that one. Analysis, stored history and export say the same.
        $fixed = ['reachedmaximumquestions' => 'max_items_reached', 'exceededmaxattempttime' => 'timeout',
            'attemptclosedbytimelimit' => 'timeout'];
        $seen = ['analysis' => (string) $observation['endreasoncode'], 'export' => (string) $row['endreasoncode']];
        // The end as the history recorded it at collection, where it did: a reason code of a recovered or failed
        // execution before or after it (submit_connect_failed, worker_timeout …) is about that execution, not the end.
        $collectedcode = $DB->get_field_sql(
            'SELECT reasoncode FROM {local_catquizlab_attemptlog}
              WHERE attemptid = ? AND outcome = ? AND reasoncode IS NOT NULL
           ORDER BY id DESC',
            [$id, \local_catquizlab\local\attempt_history::COLLECTED],
            IGNORE_MULTIPLE
        );
        if ($collectedcode !== false && (string) $collectedcode !== '') {
            $seen['history'] = (string) $collectedcode;
        }
        if (count(array_unique($seen)) > 1 || (isset($fixed[$engine]) && $seen['analysis'] !== $fixed[$engine])) {
            $out[] = 'sitting ' . $id . ' end: ' . json_encode(['engine' => $engine] + $seen);
        }
        $lengths = ['trace' => (int) ($trace['nitems'] ?? count((array) ($trace['items'] ?? []))),
            'analysis' => (int) $observation['nitems'], 'export' => (int) $row['nitems']];
        if (count(array_unique($lengths)) > 1) {
            $out[] = 'sitting ' . $id . ' length: ' . json_encode($lengths);
        }
        $state = (string) $observation['validitystate'];
        $GLOBALS['smokesummary']['validity'][$state] = ($GLOBALS['smokesummary']['validity'][$state] ?? 0) + 1;
        cli_writeln(sprintf(
            '    sitting %d: engine status %s, host %s, stop text "%s" -> %s -> %s; %d items, SE %s, %s',
            $id,
            json_encode($status === false ? null : $status),
            json_encode($host === false ? null : $host),
            substr((string) ($trace['stopreason'] ?? ''), 0, 60),
            $engine ?: '?',
            $seen['analysis'],
            $lengths['trace'],
            $observation['se'] === null ? '-' : sprintf('%.3f', $observation['se']),
            $observation['validitystate']
        ));
    }
    // The package holds the same contract as the run - for the same sittings: where a sitting changed state between
    // reading the package and reading the run, the two are read again, and a run that never held still is said so.
    $differs = [];
    for ($try = 1; $try <= 10; $try++) {
        $before = smoke_sitting_states($experimentid);
        $package = \local_catquizlab\local\reproducibility::package($experimentid, false);
        $differs = [];
        foreach ($package['runs'] as $run) {
            $chain = \local_catquizlab\local\run_contract::chain((int) $run['id']);
            if (json_encode($run['contract']) !== json_encode($chain)) {
                $differs[] = (int) $run['id'];
            }
        }
        if (smoke_sitting_states($experimentid) === $before) {
            foreach ($differs as $runid) {
                $out[] = 'run ' . $runid . ': the package holds another contract than the run';
            }
            return $out;
        }
        sleep(2);
    }
    $out[] = 'the package and the runs could not be compared: sittings changed state during each of 10 readings';

    return $out;
}

/**
 * The state of every sitting of an experiment, to tell whether two readings saw the same run.
 *
 * @param int $experimentid The smoke experiment.
 * @return string A digest of id, status and last change of every sitting.
 */
function smoke_sitting_states(int $experimentid): string {
    global $DB;

    $rows = $DB->get_records_sql(
        'SELECT a.id, a.status, a.timemodified
           FROM {local_catquizlab_attempt} a
           JOIN {local_catquizlab_run} r ON r.id = a.runid
          WHERE r.experimentid = ?
       ORDER BY a.id ASC',
        [$experimentid]
    );
    $digest = '';
    foreach ($rows as $row) {
        // The heartbeat refreshes timemodified of a sitting in play; only a settled sitting's time says it changed.
        $digest .= $row->id . ':' . $row->status . ':'
            . ((int) $row->status === attempt_scheduler::STATUS_RUNNING ? '' : $row->timemodified) . ';';
    }

    return sha1($digest);
}

/**
 * Sittings of an experiment being played or waiting for their trace.
 *
 * @param int $experimentid The smoke experiment.
 * @return int
 */
function smoke_in_play(int $experimentid): int {
    global $DB;

    return $DB->count_records_select(
        'local_catquizlab_attempt',
        'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = ?) AND status IN (?, ?)',
        [$experimentid, attempt_scheduler::STATUS_RUNNING, attempt_scheduler::STATUS_TRACEPENDING]
    );
}

/**
 * Hold back an experiment's queued sittings, so no worker claims one while the smoke test checks the run.
 *
 * @param int $experimentid The smoke experiment.
 * @param mixed[] $held Sittings already held, id => their own nextruntime.
 * @return array<mixed> Every sitting held, id => its own nextruntime.
 */
function smoke_hold_own(int $experimentid, array $held): array {
    global $DB;

    $until = time() + DAYSECS;
    $queued = $DB->get_records_sql_menu(
        'SELECT id, nextruntime FROM {local_catquizlab_attempt}
          WHERE status = ? AND nextruntime < ?
            AND runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = ?)',
        [attempt_scheduler::STATUS_QUEUED, $until - HOURSECS, $experimentid]
    );
    foreach (array_chunk(array_keys($queued), 500, true) as $chunk) {
        [$in, $params] = $DB->get_in_or_equal($chunk);
        $DB->execute(
            'UPDATE {local_catquizlab_attempt} SET nextruntime = ? WHERE status = ? AND id ' . $in,
            array_merge([$until, attempt_scheduler::STATUS_QUEUED], $params)
        );
    }

    return $held + array_map('intval', $queued);
}

/**
 * Give held sittings their own time back, where they are still queued: with --keep they are played as any other.
 *
 * @param mixed[] $held Sittings held, id => their own nextruntime.
 */
function smoke_release_own(array $held): void {
    global $DB;

    foreach ($held as $id => $nextruntime) {
        $DB->set_field_select(
            'local_catquizlab_attempt',
            'nextruntime',
            $nextruntime,
            'id = ? AND status = ?',
            [$id, attempt_scheduler::STATUS_QUEUED]
        );
    }
}

/**
 * The same twin's answers to the same item across the runs of a replication, from the exported steps (#155 DoD3).
 *
 * Runs that differ only in their strategy present items in different orders and numbers, but where two of them
 * present the same canonical item to the same twin, the answer must be the same: under RNG schema 2 it is drawn
 * from replication, twin and item alone. Read from the step export, as an analyst would read it: the questions the
 * engine really played, under their own ids per run, joined by twin and item key. Every played answer is also checked
 * against the draw the export recomputes (seed, common random number, true probabilities): what the engine recorded
 * is what the twin was told to answer, also where a response or a request was lost and recovered.
 *
 * @param int $experimentid The experiment.
 * @param string $file Where to write the pairs as CSV, or '' for nowhere.
 * @return array{shared: int, runs: int, steps: int, disagree: string[], unfaithful: string[], schemas: int[]}
 */
function smoke_paired_answers(int $experimentid, string $file): array {
    $seen = [];
    $schemas = [];
    $runs = [];
    $steps = 0;
    $unfaithful = [];
    $rows = \local_catquizlab\local\results_export::iterate(
        new \local_catquizlab\local\results_query(['experimentid' => $experimentid, 'validity' => 'all']),
        \local_catquizlab\local\results_export::LEVEL_STEP
    )['rows'];
    $columns = ['replication', 'twinid', 'itemkey', 'runid', 'strategy', 'attemptid', 'step', 'questionid', 'score',
        'rngschema', 'rngseed', 'uniform', 'trueability', 'trueprobs', 'responsecategory', 'oraclefraction'];
    $csv = $file !== '' ? fopen($file, 'w') : null;
    if ($csv) {
        fputcsv($csv, $columns);
    }
    foreach ($rows as $row) {
        $schemas[(int) $row['rngschema']] = (int) $row['rngschema'];
        if ((string) $row['itemkey'] === '' || (string) $row['twinid'] === '') {
            continue;
        }
        $steps++;
        $runs[(int) $row['runid']] = true;
        $where = 'run ' . $row['runid'] . ' sitting ' . $row['attemptid'] . ' step ' . $row['step'] . ' ('
            . $row['twinid'] . ' ' . $row['itemkey'] . ')';
        if (
            $row['score'] === null || $row['oraclefraction'] === '' || abs((float) $row['score']
                - (float) $row['oraclefraction']) > 1e-6
        ) {
            $unfaithful[] = $where . ': recorded ' . json_encode($row['score']) . ', drawn '
                . json_encode($row['oraclefraction']);
        }
        $seen[$row['replication'] . '|' . $row['twinid'] . '|' . $row['itemkey']][(int) $row['runid']] =
            json_encode([$row['responsecategory'], $row['score'] === null ? null : round((float) $row['score'], 6)]);
        if ($csv) {
            fputcsv($csv, array_map(static fn(string $c): mixed => $row[$c], $columns));
        }
    }
    if ($csv) {
        fclose($csv);
    }
    $shared = 0;
    $disagree = [];
    foreach ($seen as $key => $byrun) {
        if (count($byrun) < 2) {
            continue;
        }
        $shared++;
        if (count(array_unique($byrun)) > 1) {
            $disagree[] = $key . ': ' . json_encode($byrun);
        }
    }
    ksort($schemas);

    return ['shared' => $shared, 'runs' => count($runs), 'steps' => $steps, 'disagree' => $disagree,
        'unfaithful' => $unfaithful, 'schemas' => array_values($schemas)];
}

/**
 * Start a browser that reads the experiment's progress page as a temporary manager (#141 DoD 2).
 *
 * @param int $experimentid The experiment.
 * @param string $file Where its readings go.
 * @return array{process: resource, userid: int, username: string, file: string}
 */
function smoke_watch_start(int $experimentid, string $file): array {
    global $CFG, $DB;

    require_once($CFG->dirroot . '/user/lib.php');
    $config = worker_launcher::config_from_settings();
    $password = 'Wx9!' . random_string(24);
    $user = create_user_record('catquizlab_watch_' . time() . '_' . strtolower(random_string(4)), $password);
    // A complete profile, or the first page after signing in is the profile form, not the progress page.
    $user->firstname = 'Progress';
    $user->lastname = 'Reader';
    $user->email = $user->username . '@example.invalid';
    $DB->update_record('user', (object) ['id' => $user->id, 'firstname' => $user->firstname,
        'lastname' => $user->lastname, 'email' => $user->email]);
    role_assign(
        (int) $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST),
        (int) $user->id,
        \context_system::instance()
    );
    @unlink($file);
    $environment = getenv();
    foreach (worker_launcher::runtime_environment($config) as $pair) {
        [$name, $value] = explode('=', $pair, 2) + [1 => ''];
        $environment[$name] = $value;
    }
    // In the environment, not the argument list: argv is readable by anyone on the machine.
    $environment['CATQUIZLAB_WATCH_USER'] = $user->username;
    $environment['CATQUIZLAB_WATCH_PASSWORD'] = $password;
    $command = [$config['node'] !== '' ? $config['node'] : 'node', $CFG->dirroot . '/local/catquizlab/worker/watch_progress.js',
        '--base-url=' . $config['baseurl'], '--experiment=' . $experimentid, '--out=' . $file];
    $log = ['file', $file . '.log', 'a'];
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log], $pipes, null, $environment);
    if (!is_resource($process)) {
        cli_error('The page reader could not be started.');
    }

    return ['process' => $process, 'userid' => (int) $user->id, 'username' => $user->username, 'file' => $file];
}

/**
 * Stop the page reader and remove its user.
 *
 * @param mixed[] $watcher From smoke_watch_start().
 * @return void
 */
function smoke_watch_stop(array $watcher): void {
    global $DB;

    proc_terminate($watcher['process'], 15);
    for ($i = 0; $i < 40 && proc_get_status($watcher['process'])['running']; $i++) {
        usleep(500000);
    }
    if (proc_get_status($watcher['process'])['running']) {
        proc_terminate($watcher['process'], 9);
    }
    proc_close($watcher['process']);
    $user = $DB->get_record('user', ['id' => $watcher['userid']]);
    if ($user) {
        delete_user($user);
    }
}

/**
 * The page's readings against the snapshots taken in the same minutes (#141 DoD 2).
 *
 * The page shows what its last poll brought, a few seconds old: a reading may be behind the snapshot taken just
 * before it, never behind one taken ten seconds earlier, and never ahead of one taken five seconds later.
 *
 * @param string $file The readings.
 * @param mixed[][] $snapshots The probe's snapshots.
 * @return array{readings: int, violations: string[], lines: string[]}
 */
function smoke_watch_check(string $file, array $snapshots): array {
    $readings = [];
    $errors = [];
    $skipped = 0;
    $lines = is_readable($file) ? file($file) : false;
    foreach ($lines === false ? [] : $lines as $line) {
        $reading = json_decode($line, true);
        if (!is_array($reading)) {
            continue;
        }
        if (isset($reading['error'])) {
            $errors[] = (string) $reading['error'];
        } else if (isset($reading['skipped'])) {
            $skipped++;
        } else if ($reading['questions'] !== null) {
            $readings[] = $reading;
        }
    }
    $violations = [];
    if (count($readings) < 3) {
        $violations[] = 'the page was read ' . count($readings) . ' time(s) with a question count, at least 3 needed'
            . ($errors !== [] ? ': ' . implode('; ', $errors) : '');
    }
    // A retry may drop the answers of the try it replaces: a fall counts only where no sitting failed and no
    // execution broke off (its sitting back in the queue, see smoke_eta_probe::take()).
    $failed = false;
    foreach ($snapshots as $s) {
        $failed = $failed || (int) ($s['interrupted'] ?? 0) > 0;
        foreach ($s['runs'] as $r) {
            $failed = $failed || $r['failed'] > 0;
        }
    }
    $previous = null;
    $rows = [];
    foreach ($readings as $r) {
        $at = '@' . $r['at'] . ' (' . $r['source'] . '): ';
        if ($previous !== null && $r['questions'] < $previous['questions'] && !$failed) {
            $violations[] = $at . 'the header\'s question count fell from ' . $previous['questions'] . ' to '
                . $r['questions'];
        }
        foreach ($r['runs'] as $runid => $done) {
            if ($done !== null && isset($rows[$runid]) && $done < $rows[$runid] && !$failed) {
                $violations[] = $at . 'run ' . $runid . ': the row\'s question count fell from ' . $rows[$runid] . ' to '
                    . $done;
            }
            $rows[$runid] = $done ?? ($rows[$runid] ?? null);
        }
        [$before, $current, $after] = [null, null, null];
        foreach ($snapshots as $s) {
            if ($s['at'] <= $r['at'] - 10) {
                $before = $s;
            }
            if ($s['at'] <= $r['at']) {
                $current = $s;
            }
            if ($after === null && $s['at'] >= $r['at'] + 5) {
                $after = $s;
            }
        }
        if ($before !== null && $r['questions'] < $before['questions'] && !$failed) {
            $violations[] = $at . 'the page shows ' . $r['questions'] . ' questions, the server had '
                . $before['questions'] . ' ten seconds before';
        }
        if ($after !== null && $r['questions'] > $after['questions']) {
            $violations[] = $at . 'the page shows ' . $r['questions'] . ' questions, more than the server had after it ('
                . $after['questions'] . ')';
        }
        if ($current !== null && (int) $r['percent'] >= 100) {
            $queued = 0;
            foreach ($current['runs'] as $run) {
                $queued += max(0, $run['ownsittings'] - $run['inflight'] - $run['tracepending']);
            }
            if ($queued > 0) {
                $violations[] = $at . 'the page shows 100 % of the questions with ' . $queued . ' sittings queued';
            }
        }
        $previous = $r;
    }
    $loads = count(array_filter($readings, static fn(array $r): bool => $r['source'] === 'load'));
    $range = $readings !== [] ? 'from ' . $readings[0]['questions'] . ' to ' . end($readings)['questions'] . ' questions'
        : 'not read';

    return ['readings' => count($readings), 'violations' => $violations, 'lines' => [
        'The page was read ' . count($readings) . ' times while the run was played (' . $loads . ' freshly loaded, '
            . 'the rest as its poll left it; ' . $skipped . ' skipped while it reloaded itself); header ' . $range . '.',
    ]];
}

/**
 * Progress snapshots taken while the workers play, checked for contradictions and against the actual ends (#160).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class smoke_eta_probe {
    /** @var string Where the snapshots go. */
    protected string $file;

    /** @var array<array<mixed>> The compact snapshots. */
    protected array $taken = [];

    /** @var string[] Contradictions found. */
    protected array $violations = [];

    /**
     * Start an empty file.
     *
     * @param string $file Where the snapshots go.
     */
    public function __construct(string $file) {
        $this->file = $file;
        file_put_contents($file, '');
    }

    /**
     * The snapshots taken so far.
     *
     * @return array<array<mixed>>
     */
    public function snapshots(): array {
        return $this->taken;
    }

    /**
     * One snapshot, as the page gets it: kept, written and checked.
     *
     * @param int $experimentid The experiment.
     * @return void
     */
    public function take(int $experimentid): void {
        global $DB;

        \local_catquizlab\local\question_progress::reset_caches();
        $snapshot = \local_catquizlab\local\live_progress::snapshot($experimentid);
        $time = $snapshot['time'];
        $runs = [];
        foreach ($time['runs'] as $run) {
            $row = array_column($snapshot['runs'], null, 'runid')[$run['runid']];
            $runs[] = ['runid' => $run['runid'], 'done' => $row['done'], 'total' => $row['total'],
                'failed' => $row['failed'], 'held' => $row['heldsittings'], 'inflight' => $row['inflight'],
                'tracepending' => $row['tracepending'],
                'questions' => $row['questions']['done'], 'expected' => $row['questions']['expected'],
                'own' => $run['own']['workseconds'], 'ownsittings' => $run['own']['sittings'],
                'ownquestions' => $run['own']['questions'], 'reliability' => $run['reliability'],
                'remaining' => $run['remaining'], 'finish' => $run['finish'], 'margin' => $run['margin']];
        }
        // What the page's poll gets, a moment later (#141 AK6, #160 DoD04): the same figures or further along.
        $poll = \local_catquizlab\external\live_status::execute($experimentid, 0)['progress'];
        $pollruns = [];
        foreach ($poll['runs'] ?? [] as $row) {
            $pollruns[(int) $row['runid']] = ['done' => (int) $row['done'],
                'questions' => (int) ($row['questions']['done'] ?? 0), 'percent' => (int) ($row['questions']['percent'] ?? 0)];
        }
        // Executions that ended without a result so far: every claim adds a try, and a sitting playing or collected
        // accounts for one of them. A sitting whose execution broke off and that went back to the queue keeps its try,
        // so this grows exactly then — also where no sitting failed (gate 0.7.64, moodle53: a worker timed out, its
        // sitting was queued again, the count fell by the 20 questions of that try and the probe called it a
        // contradiction).
        $interrupted = (int) $DB->get_field_sql(
            "SELECT COALESCE(SUM(a.tries), 0) - COALESCE(SUM(CASE WHEN a.status IN (:running, :collected, :tracepending,
                    :validated) THEN 1 ELSE 0 END), 0)
               FROM {local_catquizlab_attempt} a
               JOIN {local_catquizlab_run} r ON r.id = a.runid
              WHERE r.experimentid = :experimentid",
            ['running' => \local_catquizlab\local\attempt_scheduler::STATUS_RUNNING,
                'collected' => \local_catquizlab\local\attempt_scheduler::STATUS_COLLECTED,
                'tracepending' => \local_catquizlab\local\attempt_scheduler::STATUS_TRACEPENDING,
                'validated' => \local_catquizlab\local\attempt_scheduler::STATUS_VALIDATED,
                'experimentid' => $experimentid]
        );
        $line = ['at' => $time['computed'], 'state' => $snapshot['state'], 'done' => $snapshot['done'],
            'interrupted' => $interrupted,
            'total' => $snapshot['total'], 'questions' => $snapshot['questions']['done'],
            'reliability' => $time['reliability'], 'remaining' => $time['remaining'], 'finish' => $time['finish'],
            'range' => $time['range'], 'slots' => $time['capacity']['slots'], 'physical' => $time['capacity']['physical'],
            'runs' => $runs, 'poll' => ['done' => (int) $poll['done'], 'total' => (int) $poll['total'],
                'questions' => (int) ($poll['questions']['done'] ?? 0),
                'qpercent' => (int) ($poll['questions']['percent'] ?? 0), 'runs' => $pollruns]];
        $this->taken[] = $line;
        file_put_contents($this->file, json_encode($line) . "\n", FILE_APPEND);
        $this->check($line);
    }

    /**
     * The contradictions a snapshot must not have (#160 AK08, AK09).
     *
     * @param mixed[] $s A compact snapshot.
     * @return void
     */
    protected function check(array $s): void {
        $at = '@' . $s['at'] . ': ';
        $sum = static fn(string $key): int => array_sum(array_map(static fn(array $r): int => (int) $r[$key], $s['runs']));
        if ($sum('done') !== $s['done'] || $sum('total') !== $s['total']) {
            $this->violations[] = $at . 'the runs\' sittings do not add up to the experiment\'s';
        }
        if ($sum('questions') !== $s['questions']) {
            $this->violations[] = $at . 'the runs\' questions do not add up to the experiment\'s';
        }
        $open = 0;
        $latest = null;
        foreach ($s['runs'] as $r) {
            // Those on hold apart from the failed since 0.7.90 (#181 AK06): neither done nor left to play.
            if ($r['ownsittings'] !== $r['total'] - $r['done'] - $r['failed'] - $r['held']) {
                $this->violations[] = $at . 'run ' . $r['runid'] . ': own sittings are not total - done - failed - on hold';
            }
            if ($r['remaining'] !== null && $r['remaining'] < 0) {
                $this->violations[] = $at . 'run ' . $r['runid'] . ': negative remaining time';
            }
            if ($r['ownsittings'] === 0 && $r['reliability'] !== 'final') {
                $this->violations[] = $at . 'run ' . $r['runid'] . ': nothing left, yet not final';
            }
            if ($r['ownsittings'] > 0) {
                $open++;
                if ($r['remaining'] !== null && ($latest === null || $r['remaining'] > $latest)) {
                    $latest = $r['remaining'];
                }
            }
        }
        if ($open === 0 && $s['reliability'] !== 'final') {
            $this->violations[] = $at . 'every run finished, the experiment is not final';
        }
        if ($s['reliability'] === 'final' && (int) $s['remaining'] !== 0) {
            $this->violations[] = $at . 'final with time remaining';
        }
        // The question count only grows (#141 DoD): a retry may drop the answers of the try it replaces, so a
        // fall is a contradiction only where no sitting failed and no execution broke off in between.
        $previous = count($this->taken) >= 2 ? $this->taken[count($this->taken) - 2] : null;
        if ($previous !== null) {
            $failed = static fn(array $x): int => array_sum(array_map(static fn(array $r): int => (int) $r['failed'], $x['runs']));
            if (
                $s['questions'] < $previous['questions'] && $failed($s) === $failed($previous)
                    && ($s['interrupted'] ?? 0) === ($previous['interrupted'] ?? 0)
            ) {
                $this->violations[] = $at . 'questions answered fell from ' . $previous['questions'] . ' to ' . $s['questions'];
            }
            if ($s['done'] < $previous['done']) {
                $this->violations[] = $at . 'sittings done fell from ' . $previous['done'] . ' to ' . $s['done'];
            }
        }
        // Nothing reads as complete before it is: a run at 100 % of its questions has nothing open.
        foreach ($s['runs'] as $r) {
            $complete = $r['expected'] !== null && $r['questions'] >= $r['expected'];
            // In flight with every question of a fixed form answered is the last submit; queued is not.
            if ($complete && $r['ownsittings'] > $r['inflight'] + $r['tracepending']) {
                $this->violations[] = $at . 'run ' . $r['runid'] . ': all questions counted with sittings still queued';
            }
        }
        if (in_array($s['reliability'], ['estimate', 'provisional'], true) && $s['remaining'] !== $latest) {
            $this->violations[] = $at . 'the experiment\'s remaining time is not its last run\'s';
        }
        // The poll, read just after: the same total, nothing behind the snapshot, no 100 % while a question is open.
        if (isset($s['poll'])) {
            $p = $s['poll'];
            if ($p['total'] !== $s['total'] || $p['done'] < $s['done'] || $p['questions'] < $s['questions']) {
                $this->violations[] = $at . 'the poll disagrees with the snapshot: ' . json_encode($p);
            }
            // Every question answered is not every sitting ended: the last one is still handed in. The rule of the runs above.
            $early = \local_catquizlab\local\question_progress::not_complete($s['runs'], $p['runs']);
            foreach ($p['qpercent'] >= 100 ? $early : [] as $why) {
                $this->violations[] = $at . 'the poll shows 100 % of the questions: ' . $why;
            }
            foreach ($s['runs'] as $r) {
                $pr = $p['runs'][$r['runid']] ?? null;
                if ($pr === null || $pr['done'] < $r['done'] || $pr['questions'] < $r['questions']) {
                    $this->violations[] = $at . 'run ' . $r['runid'] . ': the poll is behind the snapshot';
                }
            }
        }
    }

    /**
     * Every forecast against the actual end of its run, and the summary.
     *
     * @param int $experimentid The experiment.
     * @return array{snapshots: int, runs: int, parallel: int, parallelwithnearlydone: int, forecasts: int,
     *     meanabserror: float|null, medianrelerror: float|null, p90relerror: float|null, withinrange: float|null,
     *     violations: string[], lines: string[]}
     */
    public function finish(int $experimentid): array {
        global $DB;

        // When each run actually ended: its last collected or failed execution, where it has nothing left.
        $ends = [];
        $last = $this->taken === [] ? ['runs' => []] : end($this->taken);
        foreach ($last['runs'] as $r) {
            if ($r['ownsittings'] === 0) {
                $ends[$r['runid']] = (int) $DB->get_field_sql(
                    'SELECT MAX(timecreated) FROM {local_catquizlab_attemptlog} WHERE runid = ? AND outcome IN (?, ?)',
                    [$r['runid'], \local_catquizlab\local\attempt_history::COLLECTED,
                        \local_catquizlab\local\attempt_history::FAILED]
                );
            }
        }
        $errors = [];
        $relative = [];
        $inside = 0;
        $parallel = 0;
        $nearlydone = 0;
        foreach ($this->taken as $s) {
            $flying = array_filter($s['runs'], static fn(array $r): bool => $r['inflight'] > 0);
            if (count($flying) >= 2) {
                $parallel++;
                foreach ($flying as $r) {
                    $nearlydone += $r['total'] > 0 && $r['done'] >= 0.9 * $r['total'] ? 1 : 0;
                }
            }
            foreach ($s['runs'] as $r) {
                if (!isset($ends[$r['runid']]) || $r['finish'] === null || $r['ownsittings'] === 0) {
                    continue;
                }
                $actual = $ends[$r['runid']] - $s['at'];
                if ($actual <= 0) {
                    continue;
                }
                $errors[] = abs($r['finish'] - $ends[$r['runid']]);
                $relative[] = abs($r['remaining'] - $actual) / $actual;
                $margin = (float) $r['margin'];
                $inside += abs($r['remaining'] - $actual) <= $margin * $r['remaining'] ? 1 : 0;
            }
        }
        sort($relative);
        $n = count($errors);
        $summary = [
            'snapshots' => count($this->taken),
            'runs' => count($last['runs']),
            'parallel' => $parallel,
            'parallelwithnearlydone' => $nearlydone,
            'forecasts' => $n,
            'meanabserror' => $n ? round(array_sum($errors) / $n, 1) : null,
            'medianrelerror' => $n ? round($relative[intdiv($n, 2)], 3) : null,
            'p90relerror' => $n ? round($relative[min($n - 1, (int) floor(0.9 * $n))], 3) : null,
            'withinrange' => $n ? round($inside / $n, 3) : null,
            'violations' => $this->violations,
        ];
        file_put_contents($this->file . '.summary.json', json_encode($summary, JSON_PRETTY_PRINT));

        return $summary + ['lines' => [
            'ETA forecasts checked against actual ends: ' . $n . ' (from ' . count($this->taken) . ' snapshots)',
            'mean absolute error of the finish: ' . ($summary['meanabserror'] ?? '–') . ' s; median relative error '
                . ($summary['medianrelerror'] ?? '–') . ', 90th percentile ' . ($summary['p90relerror'] ?? '–')
                . '; actual end within the range: ' . ($summary['withinrange'] ?? '–'),
            'snapshots with two or more runs in flight: ' . $parallel . ' (of those runs ≥ 90 % done: ' . $nearlydone . ')',
        ]];
    }
}
