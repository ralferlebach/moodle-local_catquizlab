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
 * productive root items at its θ. Read only; exit 1 on a mismatch or when nothing was checked.
 *
 *     php cli/se_check.php --runid=N[,M…] | --experimentid=E   [--json]
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options] = cli_get_params(['runid' => '', 'experimentid' => 0, 'json' => false, 'help' => false], ['h' => 'help']);
if ($options['help'] || ($options['runid'] === '' && !$options['experimentid'])) {
    echo "php cli/se_check.php --runid=N[,M] | --experimentid=E [--json]\n";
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
    printf("sittings %d, mismatches %d\n", $report['checked'], $report['mismatches']);
}
exit($report['checked'] > 0 && $report['mismatches'] === 0 ? 0 : 1);
