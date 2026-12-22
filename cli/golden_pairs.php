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
 * Golden pairs of real sittings (#183 DoD02): the same design played twice, compared step by step and at the end.
 *
 * --list writes one experiment's sittings as a canonical list: per strategy and twin every played step (canonical item
 * key, score, θ and SE after the step) and its end (how it ended, its validity state, number of items, final θ and SE,
 * stop reason),
 * as the step export and the results give them. Run and attempt ids are left out: they differ between two plays of
 * one design. --compare reads two lists and fails on any difference — a sitting in one and not the other, another
 * item, another answer, another θ or SE at any step, another end — and on an empty list. How a sitting got there
 * (executions, reconciliations) is not compared: that is what the second play varies.
 *
 *     php cli/golden_pairs.php --list --experimentid=N --out=FILE
 *     php cli/golden_pairs.php --compare A.csv B.csv
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\results_export;
use local_catquizlab\local\results_query;

[$options, $unrecognised] = cli_get_params(['list' => false, 'compare' => false, 'experimentid' => 0, 'out' => '',
    'help' => false], ['h' => 'help']);

/** @var string[] The columns of a golden list. */
const LOCAL_CATQUIZLAB_GOLDEN = ['strategy', 'twinid', 'step', 'itemkey', 'score', 'theta', 'se', 'status', 'valid',
    'nitems', 'stopreason'];

/**
 * A number as it is stored, exactly: the shortest form that reads back as the same double; '' for none.
 *
 * @param mixed $value The value.
 * @return string
 */
function local_catquizlab_golden_number($value): string {
    if ($value === null || $value === '') {
        return '';
    }

    return is_numeric($value) ? (string) json_encode((float) $value) : (string) $value;
}

if ($options['list'] && (int) $options['experimentid'] > 0 && (string) $options['out'] !== '') {
    $admin = get_admin();
    if (!$admin) {
        cli_error('No site administrator.');
    }
    \core\session\manager::set_user($admin);
    $experimentid = (int) $options['experimentid'];
    $rows = [];
    $query = new results_query(['experimentid' => $experimentid, 'validity' => 'all']);
    foreach ($query->each_observation() as $o) {
        $rows[] = ['strategy' => (string) $o['strategy'], 'twinid' => (string) $o['twinid'], 'step' => 'end',
            'itemkey' => '', 'score' => '', 'theta' => local_catquizlab_golden_number($o['esttheta']),
            'se' => local_catquizlab_golden_number($o['se']), 'status' => (string) $o['endreasoncode'],
            'valid' => (string) $o['validitystate'], 'nitems' => (string) (int) $o['nitems'],
            'stopreason' => (string) $o['stopreason']];
    }
    $steps = results_export::iterate(
        new results_query(['experimentid' => $experimentid, 'validity' => 'all']),
        results_export::LEVEL_STEP
    )['rows'];
    foreach ($steps as $s) {
        $rows[] = ['strategy' => (string) $s['strategy'], 'twinid' => (string) $s['twinid'],
            'step' => sprintf('%04d', (int) $s['step']), 'itemkey' => (string) $s['itemkey'],
            'score' => local_catquizlab_golden_number($s['score']), 'theta' => local_catquizlab_golden_number($s['esttheta']),
            'se' => local_catquizlab_golden_number($s['se']), 'status' => '', 'valid' => '', 'nitems' => '',
            'stopreason' => ''];
    }
    usort($rows, static fn(array $a, array $b): int => [$a['strategy'], $a['twinid'], $a['step']]
        <=> [$b['strategy'], $b['twinid'], $b['step']]);
    $handle = fopen((string) $options['out'], 'w');
    if ($handle === false) {
        cli_error('Cannot write ' . $options['out']);
    }
    fputcsv($handle, LOCAL_CATQUIZLAB_GOLDEN, ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($handle, array_values($row), ',', '"', '');
    }
    fclose($handle);
    $sittings = count(array_filter($rows, static fn(array $r): bool => $r['step'] === 'end'));
    cli_writeln(sprintf(
        'Experiment %d: %d sitting(s), %d step(s) listed in %s.',
        $experimentid,
        $sittings,
        count($rows) - $sittings,
        (string) $options['out']
    ));
    exit($sittings > 0 ? 0 : 1);
}

if ($options['compare'] && count($unrecognised) === 2) {
    $read = static function (string $file): array {
        $out = [];
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return [];
        }
        $header = fgetcsv($handle, null, ',', '"', '');
        if (!is_array($header)) {
            fclose($handle);
            return [];
        }
        $header = array_map('strval', $header);
        while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if (count($line) !== count($header)) {
                continue;
            }
            $row = array_combine($header, array_map('strval', $line));
            $out[$row['strategy'] . '|' . $row['twinid']][$row['step']] = $row;
        }
        fclose($handle);

        return $out;
    };
    $files = array_values(array_filter($unrecognised, 'is_string'));
    $fa = $files[0] ?? '';
    $fb = $files[1] ?? '';
    $a = $read($fa);
    $b = $read($fb);
    $differences = [];
    foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $sitting) {
        if (!isset($a[$sitting]) || !isset($b[$sitting])) {
            $differences[] = "$sitting: only in " . (isset($a[$sitting]) ? 'A' : 'B');
            continue;
        }
        foreach (array_unique(array_merge(array_keys($a[$sitting]), array_keys($b[$sitting]))) as $step) {
            $ra = $a[$sitting][$step] ?? null;
            $rb = $b[$sitting][$step] ?? null;
            if ($ra === null || $rb === null) {
                $differences[] = "$sitting step $step: only in " . ($ra !== null ? 'A' : 'B');
                break;
            }
            $fields = array_filter(LOCAL_CATQUIZLAB_GOLDEN, static fn(string $f): bool => $ra[$f] !== $rb[$f]);
            if ($fields !== []) {
                $differences[] = "$sitting step $step: " . implode(', ', array_map(static fn(string $f): string =>
                    "$f A={$ra[$f]} B={$rb[$f]}", $fields));
                break;
            }
        }
    }
    $steps = array_sum(array_map(static fn(array $s): int => count($s) - 1, $a));
    cli_writeln(sprintf('A %s: %d sitting(s), %d step(s); B %s: %d sitting(s).', $fa, count($a), $steps, $fb, count($b)));
    foreach ($differences as $line) {
        cli_writeln('DIFFERS ' . $line);
    }
    $ok = $a !== [] && $differences === [];
    cli_writeln($ok ? 'IDENTICAL: every sitting, every step (item, answer, θ, SE) and every end.'
        : 'NOT IDENTICAL (' . count($differences) . ' sitting(s) differ' . ($a === [] ? ', A empty' : '') . ').');
    exit($ok ? 0 : 1);
}

echo "php cli/golden_pairs.php --list --experimentid=N --out=FILE | --compare A.csv B.csv\n";
exit($options['help'] ? 0 : 2);
