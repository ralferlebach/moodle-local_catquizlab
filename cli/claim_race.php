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
 * Several claimers at the same instant: no sitting may be handed out twice.
 *
 * The claim read the oldest queued sitting and then marked it running, inside
 * a transaction that did not make the pair atomic. Eight processes claiming at
 * once got 62 sittings 200 times; in a load test two executions played the same
 * sitting and Moodle refused the second's answers (HTTP 404, out of sequence).
 * Since 0.7.42 claims are serialised by a lock. This script is the regression
 * check: it starts --processes copies of itself, each claiming --claims times
 * from the same instant, counts the sittings handed out more than once and
 * fails when there is one. The run's sittings are failed afterwards, so that no
 * real worker plays what the claimers took. Since 0.7.85 the population guard
 * (#174 AK04) limits how many of a run's sittings are played at once (the
 * engine's threshold, 50): the race is for that many, and every claim beyond is
 * checked to have been refused by the guard.
 *
 * Options: --runid=N (a run with queued sittings, e.g. from e2e_prepare.php),
 * --processes=8, --claims=25. Internal: --child, --workerid, --start.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options] = cli_get_params([
    'runid' => 0, 'processes' => 8, 'claims' => 25,
    'child' => false, 'workerid' => '', 'start' => 0,
    // How often a claim that found the queue held is asked again, as a worker does, before it counts as not served.
    'retries' => 100,
]);

\local_catquizlab\local\cli_admin::login();

if (!empty($options['child'])) {
    // A claimer: wait for the common start, claim, print what was handed out.
    while (microtime(true) < (float) $options['start']) {
        usleep(1000);
    }
    for ($i = 0; $i < (int) $options['claims']; $i++) {
        // Asked again while the queue is held by another claim — as a worker does, but a bounded number of times:
        // a claim still not served after that is reported, never waited for without end (#133 re-audit).
        $tries = 0;
        do {
            $claim = \local_catquizlab\external\job_claim::execute(
                (string) $options['workerid'],
                \local_catquizlab\external\job_claim::WORKER_CONTRACT,
                \local_catquizlab\local\worker_registry::generation_of((string) $options['workerid'])
            );
            $busy = empty($claim['hasjob']) && !empty($claim['retry']);
            if ($busy) {
                usleep(20000);
            }
        } while ($busy && ++$tries <= (int) $options['retries']);
        if (!empty($claim['hasjob'])) {
            echo (int) $claim['attemptid'], "\n";
        } else {
            echo 'none:', $busy ? 'busy' : (!empty($claim['nextdue']) ? 'notdue' : 'empty'), "\n";
        }
    }
    exit(0);
}

$runid = (int) $options['runid'];
if ($runid <= 0) {
    cli_error('--runid=N is required: a run with queued sittings.');
}
$processes = max(2, (int) $options['processes']);
$claims = max(1, (int) $options['claims']);
$queued = $DB->count_records('local_catquizlab_attempt', [
    'runid' => $runid, 'status' => \local_catquizlab\local\attempt_scheduler::STATUS_QUEUED,
]);
// A claim hands out only sittings of the experiment holding the execution line (#163): this run's experiment takes
// its front for the race, openly, and gives it back afterwards, however the race ends.
$experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid], MUST_EXIST);
$front = \local_catquizlab\local\execution_queue::take_front($experimentid, 'cli/claim_race.php', 15 * MINSECS);
if (empty($front['ok'])) {
    cli_error('The execution line could not be taken for the race (' . $front['reason'] . ').');
}
// The claimers are workers like any other (#184 AK01, 0.7.96): one the server does not know is admitted only into a
// free slot within the limit in force, else it gets nothing — not a refusal of the guard, and not what this race is
// about. For the race the limit has room for every claimer above the slots live workers hold, and the load guard is an
// untripped one checked now (as identity_race does); both are put back, and the claimers' registrations removed.
$busy = 0;
for ($slot = 1; $slot <= 1000; $slot++) {
    $busy += \local_catquizlab\local\worker_registry::slot_is_busy($slot) ? 1 : 0;
}
$kept = ['worker_concurrency' => get_config('local_catquizlab', 'worker_concurrency'),
    'loadguard' => get_config('local_catquizlab', 'loadguard')];
set_config('worker_concurrency', max((int) $kept['worker_concurrency'], $busy + $processes), 'local_catquizlab');
set_config('loadguard', json_encode(['checked' => time(), 'throttled' => false]), 'local_catquizlab');
register_shutdown_function(static function () use ($experimentid, $kept): void {
    global $DB;
    \local_catquizlab\local\execution_queue::release_front($experimentid, 'cli/claim_race.php ended');
    $DB->delete_records_select('local_catquizlab_worker', $DB->sql_like('workerid', '?'), ['claimrace-%']);
    foreach ($kept as $name => $value) {
        if ($value === false) {
            unset_config($name, 'local_catquizlab');
        } else {
            set_config($name, $value, 'local_catquizlab');
        }
    }
});

// Simulated persons stay independent (#174 AK04): a run hands out no more sittings at once than keep the admissible
// abilities in its contexts, plus those being played, below the engine's threshold. That many can be raced for, no
// more; the rest must be refused by the guard, not lost — counted apart below.
$guard = \local_catquizlab\local\population_guard::state($runid);
// Switched off in the engine (local_catquiz #181, threshold 0): the guard holds nothing back.
$unbounded = $guard['threshold'] === null || ($guard['policy'] ?? '') === 'disabled';
$headroom = $unbounded ? PHP_INT_MAX : max(0, (int) $guard['threshold'] - $guard['admissible'] - $guard['running']);

$start = microtime(true) + 2.0;
$children = [];
for ($p = 1; $p <= $processes; $p++) {
    $command = [PHP_BINARY, __FILE__, '--child', '--workerid=claimrace-' . $p, '--claims=' . $claims, '--start=' . $start,
        '--retries=' . (int) $options['retries']];
    $handle = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($handle)) {
        cli_error('Could not start claimer ' . $p);
    }
    $children[] = [$handle, $pipes];
}
$handedout = [];
$unserved = [];
$errors = [];
foreach ($children as [$handle, $pipes]) {
    $lines = preg_split('/\R/', (string) stream_get_contents($pipes[1]), -1, PREG_SPLIT_NO_EMPTY);
    foreach ($lines === false ? [] : $lines as $line) {
        if (str_starts_with($line, 'none:')) {
            $reason = substr($line, 5);
            $unserved[$reason] = ($unserved[$reason] ?? 0) + 1;
        } else {
            $handedout[] = (int) $line;
        }
    }
    $error = trim((string) stream_get_contents($pipes[2]));
    if ($error !== '') {
        $errors[] = $error;
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($handle);
}

$counts = array_count_values($handedout);
// Which runs the sittings came from: the claim takes the line holder's next sitting — this run's experiment, which may
// have other runs with queued sittings.
$fromrun = $handedout === [] ? 0 : $DB->count_records_select(
    'local_catquizlab_attempt',
    'runid = :runid AND id IN (' . implode(',', array_map('intval', array_unique($handedout))) . ')',
    ['runid' => $runid]
);
$twice = array_filter($counts, static fn(int $n): bool => $n > 1);
// Every claim beyond the guard's headroom refused because of it: the guard blocks the run once the race has ended
// (read before the sittings the claimers took are given back).
$guardafter = \local_catquizlab\local\population_guard::state($runid);
// What the claimers took is not for a real worker to play.
\local_catquizlab\local\attempt_scheduler::abort($runid);

// Every claim must be served while sittings are queued: as many of this run's sittings handed out as asked for, up to
// what it had queued; a claim not served must have found the queue empty or not due, never held to the end of its
// retries. A run where most claims found the queue held and gave up is not a pass because the few it got were distinct
// (#133 re-audit, 18.10.2026).
$expected = min($queued, $processes * $claims, $headroom);
cli_writeln(sprintf(
    'Run %d: %d queued; %d claimers × %d claims at once: %d handed out (%d of this run, %d expected), %d distinct, '
        . '%d handed out more than once, %d not served (%s).',
    $runid,
    $queued,
    $processes,
    $claims,
    count($handedout),
    $fromrun,
    $expected,
    count($counts),
    count($twice),
    array_sum($unserved),
    $unserved === [] ? 'none' : implode(', ', array_map(
        static fn($r, $n) => $r . ' ' . $n,
        array_keys($unserved),
        $unserved
    ))
));
cli_writeln(sprintf(
    '  Population guard (#174 AK04): threshold %s, %d admissible, %d running before the race: room for %s; after it %s.',
    $guard['threshold'] === null ? 'unknown' : (string) $guard['threshold'],
    $guard['admissible'],
    $guard['running'],
    $headroom === PHP_INT_MAX ? 'any number' : (string) $headroom,
    $guardafter['blocked'] ? 'blocked' : 'open'
));
foreach (array_slice($twice, 0, 10, true) as $id => $n) {
    cli_writeln(sprintf('  sitting %d handed out %d times', $id, $n));
}
foreach (array_slice($errors, 0, 5) as $error) {
    cli_writeln('  claimer error: ' . substr($error, 0, 300));
}
if ($handedout === []) {
    cli_writeln('FAIL: nothing was handed out, so nothing was tested.');
    exit(1);
}
$busy = ($unserved['busy'] ?? 0);
$pass = $twice === [] && $errors === [] && $busy === 0 && $fromrun >= $expected
    && count($handedout) + array_sum($unserved) === $processes * $claims
    // Claims refused beyond the headroom only while the guard holds the run: never a sitting lost to the race.
    && ($fromrun >= min($queued, $processes * $claims) || $guardafter['blocked']);
if ($fromrun < min($queued, $processes * $claims) && !$guardafter['blocked']) {
    cli_writeln('  claims were refused although the population guard does not hold the run.');
}
if ($fromrun < $expected) {
    cli_writeln(sprintf(
        '  %d claim(s) short: %d of this run\'s %d queued sittings handed out, %d expected.',
        $expected - $fromrun,
        $fromrun,
        $queued,
        $expected
    ));
}
if ($busy > 0) {
    cli_writeln(sprintf('  %d claim(s) found the queue held through %d retries.', $busy, (int) $options['retries']));
}
cli_writeln($pass ? 'PASS' : 'FAIL');
exit($pass ? 0 : 1);
