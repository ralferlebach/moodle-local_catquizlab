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
 * A sitting on hold among others that go on, and its resume, with real workers (#181 DoD04). Beside a running smoke.php
 * (--strategies=…,… with CATQUIZLAB_FAULTS=endexecution@K, so that every sitting has one transient retry):
 *
 * 1. the first sitting of --strategy that waits for its retry with an open engine attempt gets an identity in doubt: the
 *    engine attempt points to a question usage that does not exist (the link is put back in step 3). Its binding, its
 *    answers and their count stay as they are, so no figure of the progress page may move for it;
 * 2. a real worker claims it and the server refuses the identity: the sitting must be put on hold (identity_mismatch),
 *    not retried. For --hold seconds it must stay so while the others are played: no engine attempt started or answered
 *    for it, and every progress snapshot must count it as held, never the run or the experiment as finished;
 * 3. a person's repair and decision — the link back, the attempt confirmed as the sitting's (sitting_recovery) — and the
 *    sitting put back as the run page does: played on by a real worker in the same engine attempt to its regular end, the
 *    answers kept, none twice.
 *
 * Prints every step and the forecast of the run beside it; exit 0 with PASS, 1 with FAIL. Only for a test site.
 *
 *     php local/catquizlab/cli/hold_sitting_check.php [--after=E] [--strategy=classic] [--hold=40] [--minutes=20]
 *
 * --after: the newest experiment with an id above E is the one watched (default: the newest there is at the start).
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
use local_catquizlab\local\live_progress;
use local_catquizlab\local\sitting_integrity;
use local_catquizlab\local\sitting_recovery;

[$options] = cli_get_params(
    ['help' => false, 'after' => -1, 'strategy' => 'classic', 'hold' => 40, 'minutes' => 20],
    ['h' => 'help']
);
if ($options['help']) {
    echo "php cli/hold_sitting_check.php [--after=E] [--strategy=classic] [--hold=40] [--minutes=20] (see the file header)\n";
    exit(0);
}
\local_catquizlab\local\cli_admin::login();
$t0 = time();
$deadline = $t0 + 60 * max(1, (int) $options['minutes']);
$problems = [];
$say = static function (string $what) use ($t0): void {
    cli_writeln(sprintf('%+5ds  %s', time() - $t0, $what));
};
$until = static function (callable $done, string $what, int $every = 1) use ($deadline, $say): mixed {
    while (true) {
        $value = $done();
        if ($value) {
            $say('reached: ' . $what);
            return $value;
        }
        if (time() >= $deadline) {
            $say('FAIL: time limit waiting for: ' . $what);
            exit(1);
        }
        sleep(max(1, $every));
    }
};
$after = (int) $options['after'] >= 0 ? (int) $options['after']
    : (int) $DB->get_field_sql('SELECT MAX(id) FROM {local_catquizlab_experiment}');
$experimentid = $until(static fn(): int => (int) $DB->get_field_sql(
    'SELECT MAX(id) FROM {local_catquizlab_experiment} WHERE id > ?',
    [$after]
), "an experiment after {$after}");

// 1. The sitting that waits for its retry; its identity put in doubt while nobody has it (the claim is conditional too).
$sql = "SELECT a.id, a.runid, a.engineattemptid, a.tries
          FROM {local_catquizlab_attempt} a
          JOIN {local_catquizlab_run} r ON r.id = a.runid
         WHERE r.experimentid = :e AND a.status = :queued AND a.engineattemptid > 0 AND " . $DB->sql_like('r.cellkey', ':s') . "
           AND EXISTS (SELECT 1 FROM {local_catquizlab_attemptlog} l WHERE l.attemptid = a.id AND l.outcome = :failed)
      ORDER BY a.id";
$sitting = null;
$usage = 0;
while ($sitting === null) {
    $candidate = $until(static function () use ($DB, $sql, $experimentid, $options): mixed {
        $rows = $DB->get_records_sql($sql, ['e' => $experimentid, 'queued' => attempt_scheduler::STATUS_QUEUED,
            's' => '%' . $options['strategy'] . '%', 'failed' => attempt_history::FAILED], 0, 1);
        return $rows === [] ? null : reset($rows);
    }, 'a ' . $options['strategy'] . ' sitting waiting for its retry');
    $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', 20);
    if (!$lock) {
        continue;
    }
    try {
        $now = $DB->get_record('local_catquizlab_attempt', ['id' => $candidate->id], 'status, engineattemptid', MUST_EXIST);
        if ((int) $now->status === attempt_scheduler::STATUS_QUEUED && $now->engineattemptid === $candidate->engineattemptid) {
            $usage = (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['id' => $candidate->engineattemptid]);
            $nowhere = 1000000000 + (int) $DB->get_field_sql('SELECT MAX(id) FROM {question_usages}');
            $DB->set_field('adaptivequiz_attempt', 'uniqueid', $nowhere, ['id' => $candidate->engineattemptid]);
            $sitting = $candidate;
        }
    } finally {
        $lock->release();
    }
}
$id = (int) $sitting->id;
$own = (int) $sitting->engineattemptid;
$answered = static fn(): int => (int) $DB->get_field('adaptivequiz_attempt', 'questionsattempted', ['id' => $own]);
$kept = $answered();
$say("experiment {$experimentid}, run {$sitting->runid}, sitting {$id}: engine attempt {$own} ({$kept} answered), its "
    . "question usage {$usage} no longer found");

// 2. On hold by the worker's report, and nothing of it played while the others go on.
$last = static function () use ($DB, $id): string {
    $rows = $DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $id], 'id DESC', 'id, outcome, reasoncode', 0, 1);
    return $rows === [] ? '' : reset($rows)->outcome . ':' . reset($rows)->reasoncode;
};
$until(static fn(): bool => (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $id])
    === attempt_scheduler::STATUS_FAILED, "sitting {$id} closed");
// The report writes the status first and its line of the history right after: read a moment later.
for ($i = 0; $i < 20 && $last() !== attempt_history::HELD . ':identity_mismatch'; $i++) {
    usleep(250000);
}
if ($last() !== attempt_history::HELD . ':identity_mismatch') {
    $problems[] = 'the sitting is not on hold for its identity: ' . $last();
}
$userid = (int) $DB->get_field('adaptivequiz_attempt', 'userid', ['id' => $own]);
$instance = (int) $DB->get_field('adaptivequiz_attempt', 'instance', ['id' => $own]);
$engines = static fn(): array => $DB->get_fieldset_select(
    'adaptivequiz_attempt',
    'id',
    'userid = ? AND instance = ?',
    [$userid, $instance]
);
$before = $engines();
$others = static fn(): int => (int) $DB->get_field_sql('SELECT SUM(q.questionsattempted) FROM {adaptivequiz_attempt} q
    JOIN {local_catquizlab_attempt} a ON a.engineattemptid = q.id JOIN {local_catquizlab_run} r ON r.id = a.runid
    WHERE r.experimentid = ? AND a.id <> ?', [$experimentid, $id]);
$went = $others();
$end = time() + max(5, (int) $options['hold']);
while (time() < $end) {
    $s = live_progress::snapshot($experimentid);
    $mine = array_column($s['runs'], null, 'runid')[(int) $sitting->runid] ?? [];
    $say(sprintf(
        'on hold: experiment %s, %d/%d done, %d on hold; run %d%s, %d/%d, %d on hold, forecast %s',
        $s['state'] ?? '?',
        $s['done'] ?? -1,
        $s['total'] ?? -1,
        $s['now']['heldsittings'] ?? -1,
        $sitting->runid,
        !empty($mine['complete']) ? ' COMPLETE' : '',
        $mine['done'] ?? -1,
        $mine['total'] ?? -1,
        $mine['heldsittings'] ?? -1,
        json_encode($mine['time'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    ));
    if ((int) ($s['now']['heldsittings'] ?? 0) !== 1) {
        $problems['onhold'] = 'the snapshot does not count the sitting as on hold: '
            . json_encode($s['now']['heldsittings'] ?? null);
    }
    if (!empty($mine['complete']) || (int) ($mine['heldsittings'] ?? 0) !== 1) {
        $problems['run'] = 'the run does not show its sitting on hold, or reads as complete';
    }
    if ((int) ($s['done'] ?? 0) >= (int) ($s['total'] ?? 0) || ($s['state'] ?? '') === 'finished') {
        $problems['finished'] = 'the experiment reads as finished with a sitting on hold';
    }
    if ($answered() !== $kept || $engines() !== $before) {
        $problems['played'] = 'something was played for the sitting on hold';
    }
    sleep(5);
}
$say('meanwhile the other sittings answered ' . ($others() - $went) . ' question(s)');
if ($others() <= $went) {
    $problems[] = 'nothing else went on while the sitting was on hold';
}
if ((int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $id]) !== attempt_scheduler::STATUS_FAILED) {
    $problems[] = 'the sitting on hold was taken up by itself';
}

// 3. The decision, and the sitting put back as the run page does.
$DB->set_field('adaptivequiz_attempt', 'uniqueid', $usage, ['id' => $own]);
$decided = sitting_recovery::decide(
    $id,
    sitting_recovery::BIND,
    'the attempt is the sitting\'s (#181 hold check)',
    $own,
    (int) \local_catquizlab\local\cli_admin::user()->id
);
$say('decision: ' . json_encode(array_intersect_key($decided, array_flip(['ok', 'changed', 'reason']))));
if (empty($decided['ok'])) {
    $problems[] = 'the decision was refused: ' . ($decided['reason'] ?? '');
}
attempt_history::record($id, attempt_history::REQUEUED, ['detail' => 'hold_sitting_check']);
$DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0,
    'nextruntime' => 0, 'lasterror' => null, 'leaseowner' => null, 'leaseexpires' => 0, 'timemodified' => time()]);
\local_catquizlab\local\run_lifecycle::reopen_for_work((int) $sitting->runid);
$until(
    static fn(): bool => in_array(
        (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $id]),
        [attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED, attempt_scheduler::STATUS_FAILED],
        true
    ),
    "sitting {$id} ended after the resume",
    3
);
$row = $DB->get_record('local_catquizlab_attempt', ['id' => $id], 'status, engineattemptid, completionjson', MUST_EXIST);
$completion = json_decode((string) $row->completionjson, true) ?: [];
$check = sitting_integrity::check($own);
$say("ended: status {$row->status}, engine attempt {$row->engineattemptid}, " . ($completion['class'] ?? '?')
    . ", {$check['answered']} answered, {$check['distinct']} distinct");
if ((int) $row->engineattemptid !== $own || ($completion['class'] ?? '') !== completion_contract::REGULAR) {
    $problems[] = 'not the regular end of the same engine attempt';
}
if (!$check['ok'] || $check['answered'] <= $kept) {
    $problems[] = 'the resumed attempt is not in order: ' . json_encode($check['problems']);
}
if ($engines() !== [(string) $own] && array_map('intval', $engines()) !== [$own]) {
    $problems[] = 'another engine attempt was started';
}
$outcomes = $DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $id], 'id ASC', 'id, outcome, reasoncode');
$say('history: ' . implode(' → ', array_map(
    static fn(\stdClass $l): string => $l->outcome . ($l->reasoncode ? '(' . $l->reasoncode . ')' : ''),
    $outcomes
)));
foreach ($problems as $problem) {
    $say('PROBLEM: ' . $problem);
}
cli_writeln($problems === [] ? 'PASS' : 'FAIL');
exit($problems === [] ? 0 : 1);
