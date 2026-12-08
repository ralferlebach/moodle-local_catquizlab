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
 * Failed or queued sittings whose bound engine attempt the host completed: what the server would do, and doing it for
 * the sittings an operator names (order of 01.12.2026 §3; #173, #174, #175, #179).
 *
 * A dry run by default: lists every failed or queued, bound sitting of the run with what the host holds, how the
 * completion contract would judge its end (regular, technical, incomplete), and what would be done — collected, or
 * waiting for its trace — or why nothing (not bound, retired, another account or activity, the usage not the
 * activity's, host still open, the trace given up: cli/recover_traces.php). Writes nothing.
 *
 * --apply collects only the sittings named with the engine attempt approved for each (--sittings=48453:31100,…), with a
 * note; a sitting whose state changed since is refused. Nothing is played again, requeued or deleted; the person's
 * engine parameters go only after the trace is stored. Applying twice changes nothing the second time.
 *
 *     php local/catquizlab/cli/reconcile_hosts.php --runid=128 [--json]
 *     php local/catquizlab/cli/reconcile_hosts.php --apply --sittings=48453:31100 --note="CLARA run 128, approved by …"
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\host_reconciliation;

[$options] = cli_get_params(
    ['runid' => 0, 'sittings' => '', 'apply' => false, 'note' => '', 'json' => false, 'help' => false],
    ['h' => 'help']
);
$pairs = [];
foreach (array_filter(array_map('trim', explode(',', (string) $options['sittings']))) as $pair) {
    if (!preg_match('/^(\d+)(?::(\d+))?$/', $pair, $m)) {
        cli_error('--sittings takes sitting:engineattempt pairs, separated by commas: ' . $pair);
    }
    $pairs[(int) $m[1]] = isset($m[2]) ? (int) $m[2] : 0;
}
if ($options['help'] || ((int) $options['runid'] <= 0 && $pairs === [])) {
    echo "Failed or queued sittings whose bound engine attempt the host completed (order of 01.12.2026 §3).\n"
        . "  --runid=N                 Dry run: the run's failed or queued, bound sittings and what would be done.\n"
        . "  --sittings=S:E,…          Only these sittings; with --apply, E is the engine attempt approved for S.\n"
        . "  --apply --note=\"…\"        Collect the named sittings. Without --apply nothing is written.\n"
        . "  --json                    As JSON.\n";
    exit(0);
}

if ($options['apply']) {
    if ($pairs === [] || in_array(0, $pairs, true)) {
        cli_error('--apply needs --sittings with the approved engine attempt of each sitting (sitting:engineattempt).');
    }
    if (trim((string) $options['note']) === '') {
        cli_error('--apply needs --note: why, and who approved it.');
    }
    $results = [];
    foreach ($pairs as $sitting => $engine) {
        $results[$sitting] = host_reconciliation::apply(
            $sitting,
            $engine,
            (string) $options['note'],
            (int) \local_catquizlab\local\cli_admin::user()->id
        );
    }
    if ($options['json']) {
        echo json_encode(['applied' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit(0);
    }
    foreach ($results as $sitting => $r) {
        cli_writeln(sprintf(
            '  sitting %d: %s%s',
            $sitting,
            $r['changed'] ? 'collected, status ' . $r['status'] . ', end judged ' . ($r['verdict'] ?? '?')
                : ($r['ok'] ? 'nothing to do' : 'refused'),
            $r['reason'] !== '' ? ' (' . $r['reason'] . ')' : ''
        ));
    }
    exit(0);
}

$assessed = (int) $options['runid'] > 0 ? host_reconciliation::inventory((int) $options['runid']) : [];
foreach (array_keys($pairs) as $sitting) {
    $assessed[$sitting] = host_reconciliation::assess($sitting);
}
ksort($assessed);
if ($options['json']) {
    echo json_encode(
        ['dryrun' => true, 'runid' => (int) $options['runid'], 'sittings' => $assessed],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
    ) . PHP_EOL;
    exit(0);
}
$collect = array_filter($assessed, static fn(array $a): bool => $a['action'] === host_reconciliation::COLLECT);
cli_writeln(sprintf(
    'Dry run: %d sitting(s) looked at, %d would be collected. Nothing was written.',
    count($assessed),
    count($collect)
));
foreach ($assessed as $id => $a) {
    cli_writeln(sprintf(
        '  sitting %d (status %d, %d tries), engine attempt %s: %s',
        $id,
        $a['status'],
        $a['tries'],
        $a['engineattemptid'] ?: '-',
        $a['action'] === host_reconciliation::COLLECT
            ? sprintf(
                'host %s, %d answered; end judged %s%s; would be %s',
                (string) ($a['host']['state'] ?? '?'),
                (int) ($a['host']['answered'] ?? 0),
                (string) ($a['verdict'] ?? '?'),
                $a['technical'] !== '' ? ' (' . $a['technical'] . ')' : '',
                $a['outcome'] . ($a['defects'] !== [] ? ' [' . implode(',', $a['defects']) . ']' : '')
            )
            : 'nothing (' . $a['reason'] . ')'
    ));
}
if ($collect !== []) {
    cli_writeln('To apply, name each sitting with its engine attempt: --apply --sittings='
        . implode(',', array_map(static fn(array $a): string => $a['sitting'] . ':' . $a['engineattemptid'], $collect))
        . ' --note="…"');
}
