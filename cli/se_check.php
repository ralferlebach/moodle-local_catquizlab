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
 * The global θ and SE of collected sittings, everywhere they are shown, against the engine and a Fisher reference
 * (#197 DoD02): engine record | trace | results row | attempt CSV | research package, and 1/√I over the engine's
 * productive root items at its θ; every local scale the engine estimated, engine | trace | subscale CSV | package.
 *
 * Exactly the sittings that must be there (re-audit 2026122100): every one of the runs collected or validated, also
 * one without a trace (a mismatch, not a skip), and nothing shown for a sitting that has not ended. Unknown is a
 * result only where it is unknown everywhere. With --rscript the package's R re-analysis must reproduce the
 * dashboard's figures, its SE figures among them. Read only. Exit 1 unless every expected sitting was checked, none
 * is a mismatch and at least one has the engine's SE; with --expect-unanswered also unless one had a presented
 * question left unanswered.
 *
 *     php cli/se_check.php --runid=N[,M…] | --experimentid=E   [--json] [--rscript=PATH] [--expect-unanswered]
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options] = cli_get_params(['runid' => '', 'experimentid' => 0, 'json' => false, 'rscript' => '',
    'expect-unanswered' => false, 'help' => false], ['h' => 'help']);
if ($options['help'] || ($options['runid'] === '' && !$options['experimentid'])) {
    echo "php cli/se_check.php --runid=N[,M] | --experimentid=E [--json] [--rscript=PATH] [--expect-unanswered]\n";
    exit(0);
}
$admin = get_admin();
if (!$admin) {
    cli_error('No site administrator.');
}
\core\session\manager::set_user($admin);
$runids = $options['experimentid']
    ? array_map('intval', $DB->get_fieldset_select(
        'local_catquizlab_run',
        'id',
        'experimentid = ?',
        [(int) $options['experimentid']]
    ))
    : array_map('intval', explode(',', (string) $options['runid']));
$report = \local_catquizlab\local\se_check::runs($runids);
if ($options['json']) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
} else {
    $f = static fn(mixed $v): string => is_numeric($v) ? sprintf('%.5f', (float) $v) : '-';
    printf(
        "%-7s %-5s %-6s %-8s %-8s %-8s %-8s %-8s %-8s %-8s %-8s %-20s %s\n",
        'sitting',
        'run',
        'root',
        'θ',
        'engine',
        'trace',
        'results',
        'csv',
        'research',
        'fisher',
        'dev',
        'answered/prod/pilot/un',
        'verdict'
    );
    foreach ($report['sittings'] as $s) {
        printf(
            "%-7d %-5d %-6d %-8s %-8s %-8s %-8s %-8s %-8s %-8s %-8s %-20s %s\n",
            $s['sitting'],
            $s['runid'],
            $s['root'],
            $f($s['engine']['thetarow']),
            $f($s['engine']['se']),
            $f($s['shown']['trace']),
            $f($s['shown']['results']),
            $f($s['shown']['csv']),
            $f($s['shown']['research']),
            $f($s['fisher']),
            $s['deviation'] === null ? '-' : sprintf('%+.2f%%', 100 * $s['deviation']),
            implode('/', [$s['counts']['answered'], $s['counts']['productive'], $s['counts']['pilot'],
                $s['counts']['unanswered']]),
            $s['verdict'] . ($s['problems'] ? ' ' . implode('; ', $s['problems']) : '')
        );
    }
    foreach ($report['sittings'] as $s) {
        foreach ($s['local'] as $scale) {
            printf(
                "  sitting %d scale %d (%s): θ %s engine %s trace %s csv %s research %s fisher %s (%d productive, %s)%s\n",
                $s['sitting'],
                $scale['scaleid'],
                $scale['key'],
                $f($scale['theta'] ?? null),
                $f($scale['engine']),
                $f($scale['trace']),
                $f($scale['csv']),
                $f($scale['research']),
                $f($scale['fisher'] ?? null),
                $scale['productive'] ?? 0,
                ($scale['deviation'] ?? null) === null ? '-' : sprintf('%+.2f%%', 100 * $scale['deviation']),
                $scale['problems'] ? ' ' . implode('; ', $scale['problems']) : ''
            );
        }
    }
    printf(
        "expected %d, checked %d: %d match, %d unknown everywhere, %d mismatches; %d with an unanswered question; %d local "
            . "scale results\n",
        $report['expected'],
        $report['checked'],
        $report['matches'],
        $report['unknown'],
        $report['mismatches'],
        $report['unanswered'],
        $report['local']
    );
}
$ok = \local_catquizlab\local\se_check::passes($report);
if ($options['expect-unanswered'] && $report['unanswered'] === 0) {
    echo "No checked sitting had a presented question left unanswered.\n";
    $ok = false;
}
if ((string) $options['rscript'] !== '') {
    $experimentid = (int) $options['experimentid'];
    if ($experimentid <= 0) {
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runids[0]]);
    }
    $r = \local_catquizlab\local\se_check::reanalysis($experimentid, (string) $options['rscript']);
    printf(
        "R re-analysis: exit %d, %d figure(s), %d not as the dashboard; SE figures: %d global, %d local, %d per step\n",
        $r['status'],
        $r['figures'],
        $r['failed'],
        $r['se']['global'],
        $r['se']['local'],
        $r['se']['steps']
    );
    if (!$r['ok']) {
        echo "The R re-analysis does not reproduce the dashboard's SE figures.\n";
        $ok = false;
    }
}
exit($ok ? 0 : 1);
