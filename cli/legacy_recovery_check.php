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
 * After the upgrade: the run-103 and run-120 states an older version left, read and recovered by this one (#173 DoD05).
 *
 * --seed=FILE, written by seed_legacy_recovery.php on the older installation before the upgrade. On the real engine:
 *
 * 1. the server's view of each sitting: run 103's "ambiguous" (two activity attempts, no binding — never the newest),
 *    run 120's usage, as a worker would show it, "engine-attempt-missing" (the activity attempt its CAT attempt names is
 *    not there — not a foreign usage, not a foreign account), the foreign account's usage "foreign-user"; read with
 *    engine_identity::shown(), the checks of bind() without a lease and without writing;
 * 2. the audit reads run 103's sittings as ambiguous, and reading changes nothing;
 * 3. the engine hygiene's inventory and its decisions, stopping and resuming the experiment: run 103's sittings held,
 *    not played, not bound — the queued one held by the resume with the identity reason, the failed one left failed
 *    with its own error (a resume requeues no failed sitting); no activity attempt started, ended or deleted; run
 *    120's usage and CAT attempt as they were — no silent repair;
 * 4. the foreign account's attempt, usage and CAT attempt unchanged, and every activity attempt, usage and CAT attempt
 *    of the activity unchanged in every column.
 *
 * Prints what it checked; exit 0 with PASS, 1 with FAIL.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\engine_identity;

[$options] = cli_get_params(['seed' => '']);
$seed = json_decode((string) @file_get_contents((string) $options['seed']), true);
if (!is_array($seed) || empty($seed['runid'])) {
    cli_error('--seed=FILE from seed_legacy_recovery.php is required');
}
\local_catquizlab\local\cli_admin::login();

$failures = [];
$check = static function (bool $ok, string $what) use (&$failures): void {
    cli_writeln(($ok ? 'PASS  ' : 'FAIL  ') . $what);
    if (!$ok) {
        $failures[] = $what;
    }
};

// Everything of the engine on the activity, every column: what nothing of the lab may change.
$engine = static function () use ($DB, $seed): string {
    $contextid = (int) \context_module::instance((int) $seed['cmid'])->id;
    $rows = [
        $DB->get_records('adaptivequiz_attempt', ['instance' => (int) $seed['instance']], 'id'),
        $DB->get_records('question_usages', ['contextid' => $contextid], 'id'),
        $DB->get_manager()->table_exists('local_catquiz_attempts')
            ? $DB->get_records('local_catquiz_attempts', ['instanceid' => (int) $seed['instance']], 'id') : [],
        $DB->get_record('user', ['id' => (int) $seed['foreign']['userid']], 'id, username, deleted, suspended'),
    ];

    return sha1(json_encode($rows, JSON_THROW_ON_ERROR));
};
$sittings = static fn(): array => $DB->get_records_list('local_catquizlab_attempt', 'id', array_merge(
    array_column($seed['run103'], 'sitting'),
    [(int) $seed['run120']['sitting']]
), 'id', 'id, status, engineattemptid, tries');
$before = $engine();
$foreign = static fn(): array => [
    $DB->get_record('adaptivequiz_attempt', ['id' => (int) $seed['foreign']['engineattempt']]),
    $DB->get_record('question_usages', ['id' => (int) $seed['foreign']['usage']]),
    (int) $seed['foreign']['catattempt'] > 0
        ? $DB->get_record('local_catquiz_attempts', ['id' => (int) $seed['foreign']['catattempt']]) : null,
];
$foreignbefore = $foreign();
$check($foreignbefore[0] !== false && $foreignbefore[1] !== false, 'the foreign account\'s attempt and usage are there');

// 1. The server's view.
foreach ($seed['run103'] as $s) {
    $state = engine_identity::resolve((int) $s['sitting']);
    $check($state['reason'] === engine_identity::AMBIGUOUS, 'run 103 sitting ' . $s['sitting'] . ': ' . $state['reason']
        . ' (expected ' . engine_identity::AMBIGUOUS . ')');
}
$orphan = engine_identity::shown((int) $seed['run120']['sitting'], (int) $seed['run120']['usage']);
$check(
    $orphan === engine_identity::ENGINE_ATTEMPT_MISSING,
    'run 120 sitting ' . $seed['run120']['sitting'] . ' with usage ' . $seed['run120']['usage'] . ': ' . $orphan
        . ' (expected ' . engine_identity::ENGINE_ATTEMPT_MISSING . ', not ' . engine_identity::FOREIGN_USAGE . ')'
);
$foreignusage = engine_identity::shown((int) $seed['run120']['sitting'], (int) $seed['foreign']['usage']);
$check(
    $foreignusage === engine_identity::FOREIGN_USER,
    'the foreign account\'s usage shown for run 120\'s sitting: ' . $foreignusage . ' (expected '
        . engine_identity::FOREIGN_USER . ': a foreign account, never bound)'
);

// 2. The audit.
$sittingsbefore = $sittings();
$audit = \local_catquizlab\local\resume_integrity::audit((int) $seed['runid']);
$ambiguous = array_filter($audit['sittings'], static fn(array $s): bool => in_array(
    \local_catquizlab\local\resume_integrity::AMBIGUOUS,
    $s['findings'],
    true
));
$check(
    count(array_intersect(array_column($ambiguous, 'sitting'), array_column($seed['run103'], 'sitting'))) === 2,
    'the audit reads both run 103 sittings as ambiguous'
);
$check($engine() === $before && $sittings() == $sittingsbefore, 'reading changed nothing');

// 3. The hygiene and a stop and resume.
$inventory = \local_catquizlab\local\engine_hygiene::inventory(200);
\local_catquizlab\local\engine_hygiene::record_decisions($inventory);
$aborted = \local_catquizlab\local\engine_hygiene::abort_failed_starts($inventory);
cli_writeln('      hygiene: ' . (int) $inventory['count'] . ' attempt(s) in the inventory, '
    . (int) $aborted['aborted'] . ' handed to the host');
$stop = \local_catquizlab\local\experiment_stop::stop((int) $seed['experimentid']);
cli_writeln('      stop: ' . json_encode($stop));
$resume = \local_catquizlab\local\experiment_resume::resume((int) $seed['experimentid']);
cli_writeln('      resume: ' . json_encode(array_intersect_key($resume, array_flip(['ok', 'reason', 'ambiguous', 'requeued',
    'collecting', 'runs']))));
foreach ($seed['run103'] as $s) {
    $row = $DB->get_record(
        'local_catquizlab_attempt',
        ['id' => (int) $s['sitting']],
        'id, status, engineattemptid, lasterror',
        MUST_EXIST
    );
    // The queued sitting is examined by the resume and held with the identity reason; the failed one is not requeued by
    // a resume and keeps its own error.
    $queued = (int) ($s['status'] ?? 0) !== \local_catquizlab\local\attempt_scheduler::STATUS_FAILED;
    $reason = $queued
        ? strpos((string) $row->lasterror, '[identity:' . engine_identity::AMBIGUOUS . ']') === 0
        : (string) $row->lasterror === (string) ($s['lasterror'] ?? '');
    $check(
        (int) $row->status === \local_catquizlab\local\attempt_scheduler::STATUS_FAILED && empty($row->engineattemptid) && $reason,
        'run 103 sitting ' . $s['sitting'] . ' (' . ($queued ? 'queued' : 'failed') . ' before) held, not played, not bound ('
            . (int) $row->status . ', ' . substr((string) $row->lasterror, 0, 60) . ')'
    );
}
$check($engine() === $before, 'no activity attempt, usage or CAT attempt of the activity started, ended, changed or deleted');
$check($foreign() == $foreignbefore, 'the foreign account\'s attempt, usage and CAT attempt unchanged');
$orphanrows = [
    $DB->record_exists('question_usages', ['id' => (int) $seed['run120']['usage']]),
    (int) $seed['run120']['catattempt'] === 0
        || $DB->record_exists('local_catquiz_attempts', ['id' => (int) $seed['run120']['catattempt']]),
];
$check($orphanrows === [true, true], 'run 120\'s usage and CAT attempt kept as they were: no silent repair');

if ($failures !== []) {
    cli_writeln('FAIL: ' . count($failures) . ' check(s)');
    exit(1);
}
cli_writeln('PASS');
exit(0);
