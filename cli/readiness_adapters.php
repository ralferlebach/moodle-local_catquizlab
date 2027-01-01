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
 * The database readiness check against real database servers, as a user without extra rights (R2-P1-1, #182 DoD03,
 * AK07): MariaDB, MySQL and PostgreSQL, each through Moodle's own DML driver.
 *
 * For each target a connection with Moodle's driver for it (mariadb, mysqli, pgsql) is opened as the given user — one
 * that has rights on its own schema only: no PROCESS, no SUPER, no pg_read_all_stats — and, with that connection as the
 * site's database, db_readiness::read() and evaluate() are run. The target's schema holds a few tables under the
 * prefix "m_" (local_catquizlab_attempt with two traces, question_attempts, a MyISAM table where the server has
 * MyISAM) and one without it. Checked: every read done, nothing refused; the server told apart (vendor, version); the
 * variables the version has read and the ones it does not have said absent; the site's tables only by their prefix,
 * the schema beside them; tables not on InnoDB counted; the traces read; a finding for every key; no write.
 *
 *   php local/catquizlab/cli/readiness_adapters.php --targets=targets.json [--report=FILE]
 *
 * targets.json: [{"name": "mysql80", "driver": "mysqli", "host": "127.0.0.1", "port": 3308, "user": "rdy",
 *   "pass": "rdy", "dbname": "rdy", "vendor": "mysql", "myisam": 1}, …]
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\db_readiness;

[$options] = cli_get_params(['targets' => '', 'report' => '']);
$targets = json_decode((string) @file_get_contents((string) $options['targets']), true);
if (!is_array($targets) || $targets === []) {
    cli_error('--targets=FILE: a JSON list of targets.');
}
$sitedb = $DB;
// The settings the check is made with are the site's: read now, from the site's database, so that read() and evaluate()
// find them in the config cache while $DB is a target's (found on 04.12.2026 with an empty cache: the target was asked
// for m_config_plugins).
get_config('local_catquizlab');
$report = ['time' => gmdate('c'), 'targets' => []];
$fails = 0;
foreach ($targets as $t) {
    $name = (string) $t['name'];
    $problems = [];
    // Per target: a figure of an earlier target must not be reported for one whose read failed.
    $cost = null;
    $db = moodle_database::get_driver_instance((string) $t['driver'], 'native');
    if ($db === null) {
        $report['targets'][$name] = ['connected' => false, 'error' => 'no driver ' . $t['driver']];
        cli_writeln("{$name}: FAIL, no driver " . $t['driver']);
        $fails++;
        continue;
    }
    try {
        $db->connect(
            (string) $t['host'],
            (string) $t['user'],
            (string) $t['pass'],
            (string) $t['dbname'],
            'm_',
            ['dbport' => (int) $t['port'], 'dbpersist' => false]
        );
    } catch (\Throwable $e) {
        $report['targets'][$name] = ['connected' => false, 'error' => $e->getMessage()];
        cli_writeln("{$name}: FAIL, no connection: " . $e->getMessage());
        $fails++;
        continue;
    }
    $DB = $db;
    try {
        $writes = $db->perf_get_writes();
        $queries = $db->perf_get_queries();
        $facts = db_readiness::read();
        $cost = $db->perf_get_queries() - $queries;
        $findings = db_readiness::evaluate($facts, ['workers' => 20]);
        if ($db->perf_get_writes() !== $writes) {
            $problems[] = 'read() wrote';
        }
    } catch (\Throwable $e) {
        $facts = null;
        $findings = [];
        $debuginfo = $e instanceof \moodle_exception ? trim((string) $e->debuginfo) : '';
        $problems[] = 'read failed: ' . get_class($e) . ': ' . $e->getMessage()
            . ($debuginfo === '' ? '' : ' (' . $debuginfo . ')');
    } finally {
        $DB = $sitedb;
    }
    if ($facts !== null) {
        if ($facts['errors'] !== []) {
            $problems[] = 'reads refused or failed: ' . json_encode($facts['errors']);
        }
        if ((string) $facts['vendor'] !== (string) $t['vendor']) {
            $problems[] = "vendor {$facts['vendor']}, expected {$t['vendor']}";
        }
        $want = $t['vendor'] === 'postgres' ? ['shared_buffers', 'max_connections'] : ['innodb_buffer_pool_size',
            'max_connections', 'innodb_flush_log_at_trx_commit', 'innodb_log_file_size', 'version'];
        foreach ($want as $variable) {
            if (!array_key_exists($variable, $facts['variables'])) {
                $problems[] = "variable {$variable} not read";
            }
        }
        if ($t['vendor'] === 'mysql') {
            foreach (['innodb_buffer_pool_size_max', 'innodb_buffer_pool_size_auto_min'] as $variable) {
                if (!in_array($variable, $facts['absent'], true)) {
                    $problems[] = "{$variable} should be absent on MySQL";
                }
            }
        }
        if ($t['vendor'] === 'mariadb' && db_readiness::has_pool_limits($facts['version'])) {
            foreach (['innodb_buffer_pool_size_max', 'innodb_buffer_pool_size_auto_min'] as $variable) {
                if (!array_key_exists($variable, $facts['variables'])) {
                    $problems[] = "{$variable} not read on {$facts['version']}";
                }
            }
        }
        if ($t['vendor'] !== 'postgres' && !isset($facts['status']['max_used_connections'])) {
            $problems[] = 'status counters not read';
        }
        $expectedtables = $t['vendor'] === 'postgres' ? 2 : 3;
        if ((int) $facts['sizes']['tables'] !== $expectedtables) {
            $problems[] = "site tables {$facts['sizes']['tables']}, expected {$expectedtables} (prefix m_ only)";
        }
        if ((int) $facts['sizes']['schema'] <= (int) $facts['sizes']['total']) {
            $problems[] = 'the schema should hold more than the site (other_table)';
        }
        if ($t['vendor'] !== 'postgres' && (int) $facts['sizes']['noninnodb'] !== (int) ($t['myisam'] ?? 0)) {
            $problems[] = "noninnodb {$facts['sizes']['noninnodb']}, expected " . (int) ($t['myisam'] ?? 0);
        }
        if ((int) $facts['traces']['sittings'] !== 2 || (int) $facts['traces']['bytes'] !== 4000) {
            $problems[] = 'traces ' . json_encode($facts['traces']);
        }
        $keys = array_column($findings, 'key');
        foreach (['coverage', 'connections', 'hostmemory'] as $key) {
            if (!in_array($key, $keys, true)) {
                $problems[] = "no finding {$key}";
            }
        }
        if ($cost !== null && $cost > 8) {
            $problems[] = "{$cost} queries";
        }
    }
    $fails += $problems === [] ? 0 : 1;
    $report['targets'][$name] = ['connected' => true, 'facts' => $facts ?? [], 'queries' => $cost,
        'findings' => array_map(static fn(array $f): array => array_intersect_key($f, array_flip(['key', 'status', 'value',
            'wanted', 'text'])), $findings), 'problems' => $problems];
    $sizes = $facts['sizes'] ?? [];
    cli_writeln(sprintf(
        '%s: %s — %s %s, %d variables, absent [%s], %d site tables, %s on InnoDB of the schema, %d not InnoDB, '
        . '%d queries; findings %s',
        $name,
        $problems === [] ? 'PASS' : 'FAIL: ' . implode('; ', $problems),
        $facts['vendor'] ?? '?',
        $facts['version'] ?? '?',
        count($facts['variables'] ?? []),
        implode(', ', $facts['absent'] ?? []),
        (int) ($sizes['tables'] ?? 0),
        db_readiness::human(isset($sizes['schemainnodb']) ? (string) $sizes['schemainnodb'] : null, 'bytes'),
        (int) ($sizes['noninnodb'] ?? 0),
        $cost ?? 0,
        implode(' ', array_map(static fn(array $f): string => $f['key'] . '=' . $f['status'], $findings))
    ));
    $db->dispose();
}
if ((string) $options['report'] !== '') {
    file_put_contents((string) $options['report'], json_encode($report, JSON_PRETTY_PRINT));
}
cli_writeln($fails === 0 ? 'PASS: every target.' : "FAIL: {$fails} target(s).");
exit($fails === 0 ? 0 : 1);
