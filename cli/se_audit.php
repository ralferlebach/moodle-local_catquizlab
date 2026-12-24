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
 * For each run (se_audit): its provenance (manifest versions, the sittings' own roots), sittings by source
 * (se_source), and apart, each with its own denominator: the stored values and the verified ones (unknown ones only
 * counted) — quantiles, coverage by one and two SE, RMSE, within the maximum SE, over all and over the valid sittings
 * (the results' validity filter). The raw rows are fingerprinted before and after. Nothing is written.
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
$fmt = static fn(mixed $v): string => $v === null ? '-' : (string) $v;
$roots = static function (array $roots): string {
    $out = [];
    foreach ($roots as $root => $n) {
        $out[] = ($root === 0 ? 'unknown' : (string) $root) . ':' . $n;
    }
    return implode(', ', $out);
};
foreach ($report as $run) {
    printf(
        "run %d  rule %d  semax %s  sittings %d  unknown %d  roots %s%s  plugins %s  raw rows %s\n",
        $run['runid'],
        $run['rule'],
        $fmt($run['semax']),
        $run['sittings'],
        $run['unknown'],
        $roots($run['provenance']['roots']),
        $run['provenance']['reprovisioned'] ? ' (provisioned again)' : '',
        json_encode($run['provenance']['plugins']),
        $run['unchanged'] ? 'unchanged' : 'CHANGED'
    );
    foreach ($run['statuses'] as $status => $count) {
        printf("  %-18s %d\n", $status, $count);
    }
    foreach (['stored', 'verified'] as $set) {
        foreach (['all', 'valid'] as $subset) {
            $f = $run[$set][$subset];
            printf(
                "  %-8s %-5s n=%d p05=%s p50=%s p95=%s cov1=%s cov2=%s (n=%d) rmse=%s within-semax=%s\n",
                $set,
                $subset,
                $f['n'],
                $fmt($f['p05']),
                $fmt($f['p50']),
                $fmt($f['p95']),
                $fmt($f['coverage1']),
                $fmt($f['coverage2']),
                $f['coveragen'],
                $fmt($f['rmse']),
                $fmt($f['withinsemax'])
            );
        }
    }
}
