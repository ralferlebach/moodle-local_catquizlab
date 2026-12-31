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
 * The host's time limit on a real site, a resume and an explicit recovery, against a regular adaptive end (#179 DoD03).
 *
 * An experiment prepared with two runs of one sitting each (smoke.php --prepare-only --strategies=A,B --persons=1),
 * played by the installation's own workers and cron, with CATQUIZLAB_FAULTS=endexecution@K in the workers' environment:
 * each sitting's first execution ends after K-1 answers and the sitting waits for its retry. Then, on the real engine:
 *
 * 1. the first run's open engine attempt is closed by the engine's own clean-up task (local_catquiz
 *    cancel_expired_attempts) with the stop code "timelimit" — its activity given a policy of one second for the task's
 *    run, the lab's "none" put back right after; on engines without that policy, the attempt's start moved back past
 *    the site's limit for the task's run;
 * 2. the retry finds it complete: collected as a technical end (host time limit), never as a regular result, no new
 *    generation by itself; the second run's sitting goes on to its regular adaptive end — the positive control;
 * 3. a person's explicit recovery (sitting_recovery, "new generation") and the sitting put back as the run page does:
 *    a new engine attempt played to a regular end, the closed one retired and unchanged;
 * 4. no question presented or answered twice in either engine attempt; one sitting per person; the results of the
 *    first run from the regular end only; the history of the sitting with the host's end and the decision.
 *
 * Prints every step; exit 0 with PASS, 1 with FAIL.
 *
 *     php local/catquizlab/cli/timeout_recovery_check.php --experimentid=N [--minutes=20 --every=5] [--no-recovery]
 *
 * With --no-recovery it ends after step 2: the closed attempt stays what the sitting is, with its last question presented
 * and not answered — the unanswered case of the SE regression (#197, cli/se_unanswered.sh).
 *
 * With --remeasure step 3 is the choice of the page "Measure again" instead (#215): the preview shows this one sitting of the
 * experiment, the confirmation puts it back, a late report of the old execution is refused, and what is played then is
 * compared with what was: another engine attempt of the same person, every question met in both answered the same, the
 * questions in the same order as far as the first attempt went, the control's sitting the same to the byte.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\completion_contract;
use local_catquizlab\local\execution_queue;
use local_catquizlab\local\remeasure;
use local_catquizlab\local\sitting_integrity;
use local_catquizlab\local\sitting_recovery;

[$options] = cli_get_params(['help' => false, 'experimentid' => 0, 'minutes' => 20, 'every' => 5,
    'no-recovery' => false, 'remeasure' => false], ['h' => 'help']);
$experimentid = (int) $options['experimentid'];
if ($options['help'] || $experimentid <= 0) {
    cli_writeln('php timeout_recovery_check.php --experimentid=N [--minutes=20 --every=5] [--no-recovery | --remeasure]'
        . ' (see the file header)');
    exit($options['help'] ? 0 : 1);
}
\local_catquizlab\local\cli_admin::login();
// None of the workers of an earlier check, which keep that one's faults, plays this one's sittings (#201).
\local_catquizlab\local\check_workers::begin();
global $DB, $CFG;
$t0 = time();
$problems = [];
$say = static function (string $what) use ($t0): void {
    cli_writeln(sprintf('%+5ds  %s', time() - $t0, $what));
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
$deadline = $t0 + 60 * max(1, (int) $options['minutes']);
$until = static function (callable $done, string $what) use ($cron, $deadline, $options, $say): bool {
    while (!$done()) {
        if (time() >= $deadline) {
            $say('TIMEOUT waiting for: ' . $what);
            return false;
        }
        $cron();
        sleep(max(2, (int) $options['every']));
    }
    $say('reached: ' . $what);
    return true;
};

$runs = array_values($DB->get_records(
    'local_catquizlab_run',
    ['experimentid' => $experimentid],
    'id ASC',
    'id, testcmid, cellkey'
));
if (count($runs) !== 2) {
    cli_error('Two runs of one sitting each are needed (smoke.php --prepare-only --strategies=A,B --persons=1).');
}
[$timed, $control] = $runs;
$sittingof = static fn(\stdClass $run): \stdClass => $DB->get_record(
    'local_catquizlab_attempt',
    ['runid' => (int) $run->id],
    '*',
    MUST_EXIST
);
$a = $sittingof($timed);
$b = $sittingof($control);
$instance = (int) $DB->get_field('course_modules', 'instance', ['id' => (int) $timed->testcmid], MUST_EXIST);
$say("runs: timed {$timed->id} ({$timed->cellkey}, sitting {$a->id}), control {$control->id} ({$control->cellkey}, "
    . "sitting {$b->id})");

// The installation, ready to play, as continue_check.php makes it; the experiment in the line.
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
execution_queue::enqueue($experimentid);
execution_queue::advance_now('timeout-recovery-check');

// 1. Both sittings past their first execution (ended by the fault), waiting for the retry.
$failedonce = static function (int $sitting): bool {
    global $DB;
    $row = $DB->get_record('local_catquizlab_attempt', ['id' => $sitting], 'status, engineattemptid');
    return (int) $row->engineattemptid > 0 && (int) $row->status === attempt_scheduler::STATUS_QUEUED
        && $DB->record_exists('local_catquizlab_attemptlog', ['attemptid' => $sitting, 'outcome' => attempt_history::FAILED]);
};
if (!$until(static fn(): bool => $failedonce((int) $a->id), "sitting {$a->id} ended once, its engine attempt open")) {
    $problems[] = 'the timed sitting never waited for its retry with an open engine attempt';
}
$host = (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $a->id]);
$hostbefore = $DB->get_record('adaptivequiz_attempt', ['id' => $host]);
$say("timed sitting {$a->id}: engine attempt {$host}, {$hostbefore->attemptstate}, {$hostbefore->questionsattempted} answered");

// The engine's own clean-up closes it: a policy of one second for the run of its task, then "none" again.
$policyclass = \local_catquiz\local\attempt\expiry_policy::class;
$taskclass = '\\local_catquiz\\task\\cancel_expired_attempts';
if (!class_exists($taskclass)) {
    cli_error('The engine has no cancel_expired_attempts task: the host\'s time limit cannot be tested here.');
}
if (class_exists($policyclass) && method_exists($policyclass, 'set_for_activity')) {
    $policyclass::set_for_activity($instance, 1);
    sleep(2);
    ob_start();
    (new $taskclass())->execute();
    $tasklog = ob_get_clean();
    $policyclass::set_for_activity($instance, $policyclass::NONE);
} else {
    $hours = get_config('local_catquiz', 'maximum_attempt_duration_hours');
    set_config('maximum_attempt_duration_hours', 1, 'local_catquiz');
    $DB->set_field('adaptivequiz_attempt', 'timecreated', time() - 2 * HOURSECS, ['id' => $host]);
    ob_start();
    (new $taskclass())->execute();
    $tasklog = ob_get_clean();
    set_config('maximum_attempt_duration_hours', $hours === false ? null : $hours, 'local_catquiz');
}
$say('engine task: ' . trim((string) preg_replace('/\s+/', ' ', (string) $tasklog)));
$closed = $DB->get_record('adaptivequiz_attempt', ['id' => $host], '*', MUST_EXIST);
if ($closed->attemptstate !== 'complete') {
    $problems[] = "the engine's task did not close engine attempt {$host} ({$closed->attemptstate})";
}
$say("engine attempt {$host}: {$closed->attemptstate}, stop " . ($closed->stopcode ?? '–') . ", "
    . "{$closed->questionsattempted} answered");

// 2. The retry: collected as the host's technical end; the control to its regular end.
$terminal = static fn(int $sitting): bool => in_array((int) $DB->get_field(
    'local_catquizlab_attempt',
    'status',
    ['id' => $sitting]
), [attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED,
    attempt_scheduler::STATUS_FAILED], true);
$until(static fn(): bool => $terminal((int) $a->id) && $terminal((int) $b->id), 'both sittings ended');
$completion = static fn(int $sitting): array => json_decode((string) $DB->get_field(
    'local_catquizlab_attempt',
    'completionjson',
    ['id' => $sitting]
), true) ?: [];
$ca = $completion((int) $a->id);
$cb = $completion((int) $b->id);
$say('timed: ' . json_encode(array_intersect_key($ca, array_flip(['class', 'technical', 'hoststate']))) . '; control: '
    . json_encode(array_intersect_key($cb, array_flip(['class', 'technical', 'hoststate']))));
if (($ca['class'] ?? '') !== completion_contract::TECHNICAL || ($ca['technical'] ?? '') !== completion_contract::HOST_TIMEOUT) {
    $problems[] = 'the closed attempt was not collected as the host\'s technical end: ' . json_encode($ca);
}
if ((int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $a->id]) !== $host) {
    $problems[] = 'the retry started another engine attempt by itself';
}
if (($cb['class'] ?? '') !== completion_contract::REGULAR) {
    $problems[] = 'the control did not end regularly: ' . json_encode($cb);
}
$counts = (new \local_catquizlab\local\results_query(['experimentid' => $experimentid, 'runid' => (int) $timed->id]))
    ->validity_counts();
$say('timed run before the recovery, evaluated: ' . (int) $counts['total'] . ', valid: ' . (int) $counts['valid']);
if ((int) $counts['valid'] !== 0) {
    $problems[] = 'the technical end counts as a valid result';
}

if ($options['no-recovery']) {
    $check = sitting_integrity::check($host);
    $say("engine attempt {$host}: {$check['answered']} answered, {$check['presented']} presented");
    if ($check['presented'] !== $check['answered'] + 1) {
        $problems[] = 'the closed attempt has no question left unanswered';
    }
    foreach ($problems as $problem) {
        $say('PROBLEM: ' . $problem);
    }
    cli_writeln($problems === [] ? 'PASS (closed mid-question, not recovered)' : 'FAIL');
    exit($problems === [] ? 0 : 1);
}

// 3. A person's explicit recovery: a new generation, the sitting put back as the run page does.
$controlrow = json_encode($DB->get_record('local_catquizlab_attempt', ['id' => $b->id]));
if ($options['remeasure']) {
    $before = $DB->get_record('local_catquizlab_attempt', ['id' => $a->id]);
    $choice = remeasure::choice($experimentid);
    $shown = remeasure::assess($choice);
    $say('preview: ' . json_encode(['eligible' => $shown['eligible'], 'totals' => array_filter($shown['totals']),
        'why' => array_column($shown['runs'], 'why')]));
    if (array_map('intval', array_keys($shown['rows'])) !== [(int) $a->id] || $shown['eligible'] !== 1) {
        $problems[] = 'the preview does not show exactly the timed sitting';
    }
    $done = remeasure::accept($choice, $shown['fingerprint'], random_string(20), 'closed by the time limit (#215)', (int)
        \local_catquizlab\local\cli_admin::user()->id);
    $say('confirmation: ' . json_encode($done));
    $queued = $DB->get_record('local_catquizlab_attempt', ['id' => $a->id]);
    if (!$done['ok'] || (int) $queued->status !== attempt_scheduler::STATUS_QUEUED || $queued->tracejson !== null) {
        $problems[] = 'the confirmed sitting is not back in the queue as new';
    }
    \local_catquizlab\external\job_complete::execute((int) $a->id, 'finished', 1, $host, '', '', 'late-worker', '', (int)
        $before->executionid);
    if (json_encode($queued) !== json_encode($DB->get_record('local_catquizlab_attempt', ['id' => $a->id]))) {
        $problems[] = 'a late report of the old execution changed the sitting';
    }
} else {
    $decided = sitting_recovery::decide(
        (int) $a->id,
        sitting_recovery::NEW_GENERATION,
        'closed by the time limit (#179)',
        0,
        (int) \local_catquizlab\local\cli_admin::user()->id
    );
    $say('decision: ' . json_encode(array_intersect_key($decided, array_flip(['ok', 'reason', 'retired']))));
    if (empty($decided['ok'])) {
        $problems[] = 'the recovery decision was refused: ' . ($decided['reason'] ?? '');
    }
    attempt_history::record((int) $a->id, attempt_history::REQUEUED, ['detail' => 'timeout_recovery_check']);
    $DB->update_record('local_catquizlab_attempt', (object) ['id' => (int) $a->id, 'status' => attempt_scheduler::STATUS_QUEUED,
        'tries' => 0, 'nextruntime' => 0, 'lasterror' => null, 'leaseowner' => null, 'leaseexpires' => 0,
        'timemodified' => time()]);
    \local_catquizlab\local\run_lifecycle::reopen_for_work((int) $timed->id);
}
execution_queue::enqueue($experimentid);
execution_queue::advance_now('timeout-recovery-check');
$until(static fn(): bool => $terminal((int) $a->id), 'the recovered sitting ended');
$new = (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $a->id]);
$ca = $completion((int) $a->id);
$say("recovered: engine attempt {$new}, " . json_encode(array_intersect_key($ca, array_flip(['class', 'technical']))));
if ($new <= 0 || $new === $host) {
    $problems[] = 'no new engine attempt after the recovery';
}
if (($ca['class'] ?? '') !== completion_contract::REGULAR) {
    $problems[] = 'the recovered sitting did not end regularly: ' . json_encode($ca);
}
if (json_encode($DB->get_record('adaptivequiz_attempt', ['id' => $host])) !== json_encode($closed)) {
    $problems[] = "the retired engine attempt {$host} changed";
}

// 4. Nothing twice; one sitting each; the results from the regular end; the history.
$controlengine = (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $b->id]);
foreach (array_filter([$host, $new, $controlengine]) as $engine) {
    $check = sitting_integrity::check($engine);
    $say("engine attempt {$engine}: {$check['answered']} answered, {$check['presented']} presented, {$check['distinct']} distinct"
        . ($check['problems'] === [] ? '' : ' (' . implode(', ', $check['problems']) . ')'));
    // The attempt the time limit closed had its next question on the page: presented, not answered — that one question,
    // never one twice. The others: every question presented answered, each once.
    $closedmidquestion = $engine === $host && $check['presented'] === $check['answered'] + 1
        && $check['distinct'] === $check['presented']
        && array_diff($check['problems'], ['answered-presented-differ', 'answer-steps-differ']) === [];
    if (!$check['ok'] && !$closedmidquestion) {
        $problems[] = "engine attempt {$engine}: " . implode(', ', $check['problems']);
    }
}
foreach ($runs as $run) {
    if ($DB->count_records('local_catquizlab_attempt', ['runid' => (int) $run->id]) !== 1) {
        $problems[] = "run {$run->id}: not one sitting";
    }
}
$counts = (new \local_catquizlab\local\results_query(['experimentid' => $experimentid, 'runid' => (int) $timed->id]))
    ->validity_counts();
$say('timed run after the recovery, evaluated: ' . (int) $counts['total']);
if ((int) $counts['total'] !== 1) {
    $problems[] = 'the timed run is evaluated over ' . (int) $counts['total'] . ' sittings, not its one regular end';
}
$outcomes = $DB->get_fieldset_select('local_catquizlab_attemptlog', 'outcome', 'attemptid = ?', [(int) $a->id]);
if (json_encode($DB->get_record('local_catquizlab_attempt', ['id' => $b->id])) !== $controlrow) {
    $problems[] = "the control's sitting changed";
}
if ($options['remeasure']) {
    $rows = remeasure::rows([(int) $timed->id]);
    $row = (array) reset($rows);
    $say('compared: ' . json_encode(array_intersect_key($row, array_flip(['previousitems', 'followingitems', 'commonitems',
        'sameanswers', 'itemsequence', 'previousend', 'followingend', 'number']))));
    if (count($rows) !== 1 || (int) $row['commonitems'] < 1 || $row['commonitems'] !== $row['sameanswers']) {
        $problems[] = 'a question met in both measurements was not answered the same';
    }
    if ($row['itemsequence'] !== 'prefix') {
        $problems[] = 'the questions did not come in the same order: ' . $row['itemsequence'];
    }
    $again = remeasure::assess(remeasure::choice($experimentid));
    if ($again['eligible'] + $again['blocked'] !== 0) {
        $problems[] = 'a sitting is still offered to be measured again';
    }
}
foreach ([attempt_history::HOST_CLOSED, attempt_history::DECIDED] as $outcome) {
    if (!in_array($outcome, $outcomes, true)) {
        $problems[] = "the sitting's history has no {$outcome}";
    }
}

foreach ($problems as $problem) {
    cli_writeln('FAIL: ' . $problem);
}
cli_writeln($problems === [] ? 'PASS' : 'FAIL');
exit($problems === [] ? 0 : 1);
