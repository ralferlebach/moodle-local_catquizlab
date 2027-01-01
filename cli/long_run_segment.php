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
 * One segment of a long run that does not fit into one CI job (R2-P0-3, #172 DoD02).
 *
 * Twenty classical sittings of 2502 items at once take a CI runner's four cores longer than the 360 minutes GitHub
 * gives a job (CI of 0.7.92: twenty of 1101 took 181 minutes; the engine's time per answer grows with the answers
 * given). The run is therefore played in segments, each a job of its own: the experiment is played until the segment's
 * time is up, then stopped exactly as "Stop experiment" stops it (the open sittings cancelled, their engine attempts
 * left open on the host), the site's database and data directory are handed to the next job, which restores them and
 * resumes the experiment exactly as "Resume experiment" does — every sitting continues its own engine attempt from the
 * engine's count. Nothing is substituted: the same twenty sittings reach 2502 answers each, in parallel; the stop and
 * the resume between segments are the operator's own controls, and every one is in the run's log and the sittings'
 * histories.
 *
 *   php local/catquizlab/cli/long_run_segment.php --experimentid=E --minutes=300 --concurrency=20 [--resume]
 *       [--summary=FILE]
 *
 * Plays (after --resume: resumes, then plays) until every sitting has ended or the minutes are up; then, if any is
 * still open, stops the experiment and waits for its workers to leave. The summary (JSON) says whether the run is done,
 * the sittings by status and the engine's count of every sitting's attempt. Exit 0 when the segment did what it could
 * (done or stopped cleanly), 1 when the stop or the resume was refused, a sitting failed, or nothing moved at all.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\experiment_resume;
use local_catquizlab\local\experiment_stop;
use local_catquizlab\local\worker_launcher;
use local_catquizlab\local\worker_registry;

[$options] = cli_get_params(['experimentid' => 0, 'minutes' => 300, 'concurrency' => 0, 'resume' => false, 'summary' => '',
    'help' => false], ['h' => 'help']);
$experimentid = (int) $options['experimentid'];
if ($options['help'] || $experimentid <= 0) {
    echo "One segment of a long run: --experimentid=E --minutes=N [--concurrency=N] [--resume] [--summary=FILE]\n";
    exit($experimentid <= 0 ? 2 : 0);
}
\local_catquizlab\local\cli_admin::login();
$deadline = time() + max(1, (int) $options['minutes']) * MINSECS;
$say = static function (string $line): void {
    cli_writeln(date('H:i:s') . ' ' . $line);
};
$summary = ['experimentid' => $experimentid, 'resumed' => null, 'stopped' => null, 'done' => false, 'problems' => []];

/**
 * The experiment's sittings with their engine attempts' counts.
 *
 * @param int $experimentid The experiment.
 * @return array<mixed> id => {status, tries, engineattemptid, answered, hoststate}
 */
function long_run_segment_sittings(int $experimentid): array {
    global $DB;

    $rows = $DB->get_records_sql(
        "SELECT a.id, a.status, a.tries, a.engineattemptid, aa.questionsattempted AS answered, aa.attemptstate AS hoststate
           FROM {local_catquizlab_attempt} a
           JOIN {local_catquizlab_run} r ON r.id = a.runid
      LEFT JOIN {adaptivequiz_attempt} aa ON aa.id = a.engineattemptid
          WHERE r.experimentid = :experimentid
       ORDER BY a.id",
        ['experimentid' => $experimentid]
    );
    $out = [];
    foreach ($rows as $row) {
        $out[(int) $row->id] = ['status' => (int) $row->status, 'tries' => (int) $row->tries,
            'engineattemptid' => (int) $row->engineattemptid, 'answered' => $row->answered === null ? null : (int) $row->answered,
            'hoststate' => (string) ($row->hoststate ?? '')];
    }

    return $out;
}

$open = static fn(array $s): bool => in_array($s['status'], [attempt_scheduler::STATUS_QUEUED, attempt_scheduler::STATUS_RUNNING,
    attempt_scheduler::STATUS_TRACEPENDING], true);
$before = long_run_segment_sittings($experimentid);
$summary['before'] = $before;
if ($before === []) {
    cli_error('The experiment has no sittings.');
}

if (!empty($options['resume'])) {
    $preview = experiment_resume::preview($experimentid);
    $resumed = experiment_resume::resume($experimentid);
    $summary['resumed'] = array_diff_key($resumed, ['queue' => 1]) + ['preview' => $preview['totals'] ?? []];
    $say('resumed: ' . json_encode($summary['resumed']));
    // Nothing to resume because every sitting has ended (the last segment finished them): done, not a refusal.
    $ended = array_filter($before, static fn(array $s): bool => in_array($s['status'], [attempt_scheduler::STATUS_COLLECTED,
        attempt_scheduler::STATUS_VALIDATED], true));
    if (empty($resumed['ok']) && (string) $resumed['reason'] === 'nothing' && count($ended) === count($before)) {
        $summary['done'] = true;
        $say('nothing to resume: every sitting has ended.');
    } else if (empty($resumed['ok'])) {
        $summary['problems'][] = 'resume refused: ' . $resumed['reason'];
    }
}

// The experiment holds the execution line for the segment, and plays at the concurrency asked for.
$front = \local_catquizlab\local\execution_queue::take_front(
    $experimentid,
    'cli/long_run_segment.php',
    (max(1, (int) $options['minutes']) + 15) * MINSECS
);
if (empty($front['ok'])) {
    $summary['problems'][] = 'execution line not taken: ' . $front['reason'];
}
register_shutdown_function(static function () use ($experimentid): void {
    \local_catquizlab\local\execution_queue::release_front($experimentid, 'cli/long_run_segment.php ended');
});
if ((int) $options['concurrency'] > 0) {
    set_config('worker_concurrency', (int) $options['concurrency'], 'local_catquizlab');
}

$kicked = 0;
$last = '';
while (!$summary['done'] && $summary['problems'] === [] && time() < $deadline) {
    if (time() - $kicked >= 60) {
        $kicked = time();
        worker_registry::reap();
        worker_launcher::launch_pool(worker_launcher::config_from_settings());
    }
    $now = long_run_segment_sittings($experimentid);
    $left = count(array_filter($now, $open));
    $answered = array_sum(array_map(static fn(array $s): int => (int) $s['answered'], $now));
    $line = sprintf('%d open, %d answered in all', $left, $answered);
    if ($line !== $last) {
        $say($line);
        $last = $line;
    }
    if ($left === 0) {
        $summary['done'] = true;
        break;
    }
    sleep(15);
}

if (!$summary['done'] && $summary['problems'] === []) {
    // Time is up: the operator's stop, then the workers leave (they hear it at their next heartbeat).
    $summary['stopped'] = experiment_stop::stop($experimentid);
    $say('stopped: ' . json_encode($summary['stopped']));
    for ($i = 0; $i < 36 && worker_registry::summary()['live'] > 0; $i++) {
        sleep(5);
        worker_registry::reap();
    }
    $summary['workersleft'] = worker_registry::summary()['live'];
}

$after = long_run_segment_sittings($experimentid);
// The last sittings may end while the time runs out: then the segment ended the cell, whatever the last look said.
if (!$summary['done'] && $summary['problems'] === [] && array_filter($after, $open) === []) {
    $cancelled = array_filter($after, static fn(array $s): bool => $s['status'] === attempt_scheduler::STATUS_CANCELLED);
    $summary['done'] = $cancelled === [];
}
$summary['after'] = $after;
$summary['counts'] = array_count_values(array_map(static fn(array $s): int => $s['status'], $after));
$failed = array_filter($after, static fn(array $s): bool => $s['status'] === attempt_scheduler::STATUS_FAILED);
if ($failed !== []) {
    $summary['problems'][] = count($failed) . ' sitting(s) failed';
    // Why, in the log itself (CI 04.12.2026: "2 sitting(s) failed" and nothing more without the artefacts): each failed
    // sitting's tries, answers, how each try ended and the last lines of its history (#172, re-audit 2026121703: the
    // last four lines alone missed the end of the third try in M5 segment 2).
    foreach (array_keys($failed) as $sittingid) {
        $lines = \local_catquizlab\local\attempt_history::story_of_failure((int) $sittingid);
        $why = array_map(static fn(\stdClass $l): string => sprintf(
            '%s try %d %s%s',
            userdate((int) $l->timecreated, '%H:%M:%S'),
            (int) $l->tryno,
            $l->outcome,
            ($l->reasoncode ? ' ' . $l->reasoncode : '') . ($l->detail ? ': '
            . core_text::substr((string) preg_replace('/\s+/', ' ', (string) $l->detail), 0, 160) : '')
        ), $lines);
        $summary['failedwhy'][$sittingid] = $why;
        $say(sprintf(
            'failed sitting %d (%d tries, %s answered): %s',
            $sittingid,
            $failed[$sittingid]['tries'],
            $failed[$sittingid]['answered'] ?? '-',
            implode(' | ', $why)
        ));
    }
}
$movedbefore = array_sum(array_map(static fn(array $s): int => (int) $s['answered'], $before));
$movedafter = array_sum(array_map(static fn(array $s): int => (int) $s['answered'], $after));
$summary['answeredbefore'] = $movedbefore;
$summary['answeredafter'] = $movedafter;
if (!$summary['done'] && $movedafter <= $movedbefore) {
    $summary['problems'][] = 'nothing was answered in this segment';
}
if ((string) $options['summary'] !== '') {
    file_put_contents((string) $options['summary'], json_encode($summary, JSON_PRETTY_PRINT));
}
$say(($summary['done'] ? 'DONE' : 'SEGMENT ENDED') . sprintf(': %d → %d answers', $movedbefore, $movedafter)
    . ($summary['problems'] === [] ? '' : '; problems: ' . implode('; ', $summary['problems'])));
exit($summary['problems'] === [] ? 0 : 1);
