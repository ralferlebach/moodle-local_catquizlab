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
 * Stored against corrected global standard errors, read only, one run at a time (#197 AK04/DoD03).
 *
 *     php cli/se_audit.php --runid=N [--runid=M …] | --experimentid=E   [--json]
 *
 * For each run: sittings by provenance (se_source), quantiles of the stored and the corrected error and of their
 * difference, coverage by one and two standard errors under each, RMSE, and the sittings that pass the run's maximum
 * standard error under each. Nothing is written.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options] = cli_get_params(['runid' => 0, 'experimentid' => 0, 'json' => false, 'help' => false], ['h' => 'help']);
if ($options['help'] || (!$options['runid'] && !$options['experimentid'])) {
    echo "php cli/se_audit.php --runid=N | --experimentid=E [--json]\n";
    exit(0);
}
$runids = $options['experimentid']
    ? array_map('intval', $DB->get_fieldset_select(
        'local_catquizlab_run',
        'id',
        'experimentid = ?',
        [(int) $options['experimentid']]
    ))
    : [(int) $options['runid']];
$report = [];
foreach ($runids as $runid) {
    $report[] = \local_catquizlab\local\se_audit::run($runid);
}
if ($options['json']) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}
foreach ($report as $run) {
    printf(
        "run %d  root %d  semax %s  rule %d  sittings %d\n",
        $run['runid'],
        $run['rootscaleid'],
        $run['semax'] === null ? '-' : $run['semax'],
        $run['rule'],
        $run['sittings']
    );
    foreach ($run['statuses'] as $status => $count) {
        printf("  %-18s %d\n", $status, $count);
    }
    foreach (['stored', 'corrected', 'difference'] as $kind) {
        $s = $run[$kind];
        printf(
            "  %-10s n=%d mean=%s p05=%s p50=%s p95=%s\n",
            $kind,
            $s['n'],
            var_export($s['mean'], true),
            var_export($s['p05'], true),
            var_export($s['p50'], true),
            var_export($s['p95'], true)
        );
    }
    printf(
        "  coverage stored 1SE=%s 2SE=%s | corrected 1SE=%s 2SE=%s  rmse=%s  semax-pass stored=%s corrected=%s\n",
        var_export($run['coverage']['stored']['one'], true),
        var_export($run['coverage']['stored']['two'], true),
        var_export($run['coverage']['corrected']['one'], true),
        var_export($run['coverage']['corrected']['two'], true),
        var_export($run['rmse'], true),
        var_export($run['semaxpass']['stored'], true),
        var_export($run['semaxpass']['corrected'], true)
    );
}
