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

namespace local_catquizlab;

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\db_readiness;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\db_readiness::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\check\db_readiness::class)]
/**
 * Database readiness (#182, R2-P1-1): the findings for fixed profiles — CLARA before and after, MySQL, PostgreSQL,
 * values that cannot be read or are read only in part —, counters as deltas, the plan of large experiments with what
 * resumable sittings stored already, and a real read of this site's database that writes nothing and costs the same
 * whatever the data.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\db_readiness
 * @covers     \local_catquizlab\check\db_readiness
 */
final class db_readiness_test extends \advanced_testcase {
    /** @var int A GiB. */
    protected const GIB = 1073741824;

    /** @var int A MiB. */
    protected const MIB = 1048576;

    /**
     * MariaDB (or MySQL) facts of a profile.
     *
     * @param int|null $pool Buffer pool bytes.
     * @param int|null $max Its maximum.
     * @param int|null $automin Its automatic minimum.
     * @param mixed[] $more Further variables (null removes one).
     * @param mixed[] $status Status counters (null removes one).
     * @param string $version The server's version.
     * @param string $vendor mariadb or mysql.
     * @return array
     */
    protected function mariadb(
        ?int $pool,
        ?int $max,
        ?int $automin,
        array $more = [],
        array $status = [],
        string $version = '11.4.7-MariaDB',
        string $vendor = 'mariadb'
    ): array {
        $v = array_filter(['innodb_buffer_pool_size' => $pool, 'innodb_buffer_pool_size_max' => $max,
            'innodb_buffer_pool_size_auto_min' => $automin], static fn($x): bool => $x !== null);
        $variables = array_filter(
            array_map('strval', $v) + $more + ['innodb_log_file_size' => (string) (96 * self::MIB),
            'max_connections' => '151', 'innodb_lock_wait_timeout' => '50', 'innodb_flush_log_at_trx_commit' => '1',
            'performance_schema' => 'OFF', 'thread_handling' => 'one-thread-per-connection', 'version' => $version],
            static fn($x): bool => $x !== null
        );
        $counters = array_filter($status + ['threads_connected' => '12', 'max_used_connections' => '151',
            'innodb_log_waits' => '0', 'innodb_row_lock_waits' => '4', 'uptime' => '86400'], static fn($x): bool => $x !== null);

        return ['time' => 1000000, 'family' => 'mysql', 'vendor' => $vendor, 'version' => $version, 'errors' => [],
            // The server's start, as read() derives it from its uptime (#182 AK05, re-audit 05.12.2026).
            'bootepoch' => isset($counters['uptime']) ? 1000000 - (int) $counters['uptime'] : null,
            'variables' => $variables,
            'absent' => array_values(array_diff(db_readiness::MARIADB_VARIABLES, array_keys($variables))),
            'status' => $counters, 'traces' => ['bytes' => null, 'sittings' => 0],
            'sizes' => ['total' => (int) round(17.77 * self::GIB), 'data' => (int) round(12 * self::GIB),
                'index' => (int) round(5.77 * self::GIB), 'schema' => (int) round(17.9 * self::GIB),
                'schemainnodb' => (int) round(17.9 * self::GIB), 'groups' => [], 'rows' => [], 'noninnodb' => 0,
                'tables' => 600]];
    }

    /**
     * One finding by key.
     *
     * @param mixed[] $findings As evaluate().
     * @param string $key The key.
     * @return array
     */
    protected function finding(array $findings, string $key): array {
        return array_values(array_filter($findings, static fn(array $f): bool => $f['key'] === $key))[0];
    }

    /**
     * Status and rule of a finding.
     *
     * @param mixed[] $findings As evaluate().
     * @param string $key The key.
     * @return array{0: string, 1: string}
     */
    protected function verdict(array $findings, string $key): array {
        $f = $this->finding($findings, $key);

        return [$f['status'], (string) ($f['a']['rule'] ?? '')];
    }

    /**
     * #182 DoD01, CLARA before (MariaDB 10.11.6, 128 MiB pool on 17.77 GiB, 151 connections — 150 Apache workers in
     * front — 100 worker slots): coverage and connections warn, with the values and what would do; the version has no
     * pool limits (not applicable). The same pool on a version that should have them but whose limits were not read:
     * unknown, never "fine". CLARA after (11.4.7, 8/16/4 GiB): in order, and coverage said as coverage, no all-clear
     * beyond it. 8/16/16: no shrinking under pressure. 8/16/0: not judged, the version said. Above the maximum, minimum
     * above the current: said.
     *
     * @return void
     */
    public function test_the_clara_profiles(): void {
        $this->resetAfterTest();
        $old = db_readiness::evaluate($this->mariadb(128 * self::MIB, null, null, [], [], '10.11.6-MariaDB'), ['workers' => 100]);
        $coverage = $this->finding($old, 'coverage');
        $this->assertSame('warn', $coverage['status']);
        $this->assertSame(0.7, $coverage['a']['share']);
        $this->assertStringContainsString('128 MiB', $coverage['text']);
        $this->assertStringContainsString('not a cache hit rate', $coverage['text']);
        $connections = $this->finding($old, 'connections');
        // The modelled need — 12 open now, 100 workers to come, reserve 20: 132 — fits below 151, but the limit was reached
        // already (most so far 151).
        $this->assertSame(['warn', '151', '132', 'reached'], [$connections['status'], $connections['value'],
            $connections['wanted'], $connections['a']['rule']]);
        $this->assertSame(['warn', 'short'], $this->verdict(
            db_readiness::evaluate($this->mariadb(128 * self::MIB, null, null), ['workers' => 140]),
            'connections'
        ));
        $this->assertSame(['na', 'olderversion'], $this->verdict($old, 'poolrelation'));
        $this->assertSame('warn', db_readiness::overall($old));
        // 11.4.7 has the limits: not read means not known.
        $unread = db_readiness::evaluate($this->mariadb(128 * self::MIB, null, null), ['workers' => 100]);
        $this->assertSame(['unknown', ''], $this->verdict($unread, 'poolrelation'));

        $new = db_readiness::evaluate($this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB), ['workers' => 100]);
        $this->assertSame(['ok', 'ordered'], $this->verdict($new, 'poolrelation'));
        $this->assertSame('ok', $this->finding($new, 'coverage')['status']);
        $this->assertStringContainsString('no statement about the working set', $this->finding($new, 'coverage')['text']);
        $this->assertSame(['warn', 'autominatmax'], $this->verdict(
            db_readiness::evaluate($this->mariadb(8 * self::GIB, 16 * self::GIB, 16 * self::GIB), ['workers' => 20]),
            'poolrelation'
        ));
        $zero = db_readiness::evaluate($this->mariadb(8 * self::GIB, 16 * self::GIB, 0), ['workers' => 20]);
        $this->assertSame(['unknown', 'autominzero'], $this->verdict($zero, 'poolrelation'));
        $this->assertStringContainsString('11.4.7-MariaDB', $this->finding($zero, 'poolrelation')['text']);
        $this->assertSame(['warn', 'autominabovecurrent'], $this->verdict(
            db_readiness::evaluate($this->mariadb(8 * self::GIB, 16 * self::GIB, 12 * self::GIB), ['workers' => 20]),
            'poolrelation'
        ));
        $this->assertSame(['warn', 'currentabovemax'], $this->verdict(
            db_readiness::evaluate($this->mariadb(20 * self::GIB, 16 * self::GIB, 4 * self::GIB), ['workers' => 20]),
            'poolrelation'
        ));
        // The site's own reference: at 50 % the 8 GiB pool on 17.77 GiB is no longer enough.
        set_config('dbreadiness_coverage', 50, 'local_catquizlab');
        $this->assertSame('warn', $this->finding(
            db_readiness::evaluate($this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB), ['workers' => 20]),
            'coverage'
        )['status']);
    }

    /**
     * Which MariaDB versions have the pool limits (10.11.12, 11.4.6, 11.8.2 and later).
     *
     * @return void
     */
    public function test_the_versions_with_pool_limits(): void {
        $cases = ['10.6.21-MariaDB' => false, '10.11.11-MariaDB' => false, '10.11.12-MariaDB' => true,
            '10.11.14-MariaDB-0ubuntu0.24.04.1' => true, '11.2.6-MariaDB' => false, '11.4.5-MariaDB' => false,
            '11.4.6-MariaDB' => true, '11.4.13-MariaDB' => true, '11.8.1-MariaDB' => false, '11.8.2-MariaDB' => true,
            '12.0.1-MariaDB' => true, 'unknown' => null];
        foreach ($cases as $version => $expected) {
            $this->assertSame($expected, db_readiness::has_pool_limits($version), $version);
        }
    }

    /**
     * #182 AK02/AK05/AK07: unknown wins. Nothing readable (rights refused): every finding that needs a value is unknown,
     * none ok. Read in part — variables without sizes, status without the log wait counter, engines not said — the
     * statements that need the missing part are unknown, the others stand. Missing counters are never taken as 0.
     *
     * @return void
     */
    public function test_unknown_wins_over_ok(): void {
        $this->resetAfterTest();
        $none = ['time' => 1, 'family' => 'mysql', 'vendor' => 'mariadb', 'version' => '11.4.7-MariaDB',
            'errors' => ['variables' => 'denied', 'status' => 'denied', 'sizes' => 'denied'], 'variables' => [], 'absent' => [],
            'status' => [], 'traces' => ['bytes' => null, 'sittings' => 0], 'sizes' => ['total' => null, 'data' => null,
            'index' => null, 'schema' => null, 'schemainnodb' => null, 'groups' => [], 'rows' => [], 'noninnodb' => null,
            'tables' => 0]];
        $findings = db_readiness::evaluate($none, ['workers' => 10]);
        foreach (
            ['coverage', 'poolrelation', 'durability', 'connections', 'redo', 'lockwait', 'noninnodb', 'perfschema',
                'threads', 'hostmemory'] as $key
        ) {
            $this->assertSame('unknown', $this->finding($findings, $key)['status'], $key);
        }
        $this->assertSame('unknown', db_readiness::overall($findings));

        // Sizes unreadable: coverage unknown, engines unknown; the rest as read.
        $partial = $this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB);
        $partial['errors'] = ['sizes' => 'denied'];
        $partial['sizes'] = $none['sizes'];
        $findings = db_readiness::evaluate($partial, ['workers' => 10]);
        $this->assertSame('unknown', $this->finding($findings, 'coverage')['status']);
        $this->assertSame('unknown', $this->finding($findings, 'noninnodb')['status']);
        $this->assertSame('ok', $this->finding($findings, 'durability')['status']);
        // The log wait counter missing: the redo log not judged — 0 is not assumed.
        $findings = db_readiness::evaluate($this->mariadb(
            8 * self::GIB,
            16 * self::GIB,
            4 * self::GIB,
            [],
            ['innodb_log_waits' => null]
        ), ['workers' => 10]);
        $this->assertSame('unknown', $this->finding($findings, 'redo')['status']);
        // Connections without the most-so-far counter: the planned slots still compared, the counter said as unknown —
        // and the finding unknown, never an all-clear without it (re-audit 03.12.2026 §3.12, #182 AK05).
        $findings = db_readiness::evaluate($this->mariadb(
            8 * self::GIB,
            16 * self::GIB,
            4 * self::GIB,
            [],
            ['max_used_connections' => null]
        ), ['workers' => 10]);
        $this->assertSame('unknown', $this->finding($findings, 'connections')['status']);
        $this->assertStringContainsString('most so far ?', $this->finding($findings, 'connections')['text']);
        // Durability other than 1 warns, nothing changed; performance_schema off is no fault.
        $findings = db_readiness::evaluate($this->mariadb(
            8 * self::GIB,
            16 * self::GIB,
            4 * self::GIB,
            ['innodb_flush_log_at_trx_commit' => '2']
        ), ['workers' => 10]);
        $this->assertSame('warn', $this->finding($findings, 'durability')['status']);
        $this->assertSame('ok', $this->finding($findings, 'perfschema')['status']);
        // Tables not on InnoDB are said.
        $facts = $this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB);
        $facts['sizes']['noninnodb'] = 2;
        $this->assertSame('warn', $this->finding(db_readiness::evaluate($facts, ['workers' => 10]), 'noninnodb')['status']);
    }

    /**
     * #182 AK05: counters compared between two readings — log waits in the time between, not since the start; a single
     * reading says "since the server started" and gives no rate.
     *
     * @return void
     */
    public function test_counters_are_deltas_between_two_readings(): void {
        $this->resetAfterTest();
        $start = $this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB, [], ['innodb_log_waits' => '37']);
        // A count since the server started has no time reference: said, not judged (re-audit 03.12.2026 §3.12, AK05).
        $this->assertSame(['unknown', ''], $this->verdict(db_readiness::evaluate($start, ['workers' => 10]), 'redo'));
        $this->assertStringContainsString('37', $this->finding(db_readiness::evaluate($start, ['workers' => 10]), 'redo')['text']);
        $quiet = $start;
        // The reading before, of the same run of the same server (its start, its version).
        $before = ['time' => $start['time'] - 600, 'status' => ['innodb_log_waits' => '37'],
            'bootepoch' => $start['bootepoch'], 'version' => $start['version'], 'family' => $start['family']];
        $quiet['previous'] = $before;
        $this->assertSame(['ok', 'snapshot'], $this->verdict(db_readiness::evaluate($quiet, ['workers' => 10]), 'redo'));
        $busy = $start;
        $busy['status']['innodb_log_waits'] = '40';
        $busy['previous'] = $before;
        $redo = $this->finding(db_readiness::evaluate($busy, ['workers' => 10]), 'redo');
        $this->assertSame(['warn', 'snapshot', 3, 600], [$redo['status'], $redo['a']['rule'], $redo['a']['logwaits'],
            $redo['a']['seconds']]);
        // A counter that went down (a restart in between) is read as since the start: without a time reference, not judged.
        $restart = $busy;
        $restart['previous']['status']['innodb_log_waits'] = '90';
        $this->assertSame(['unknown', ''], $this->verdict(db_readiness::evaluate($restart, ['workers' => 10]), 'redo'));
    }

    /**
     * #182 AK05 (re-audit 05.12.2026, db_readiness.php:153–168, 618–628 of 0.7.97): a rate only between two readings of
     * the same run of the same server. A restart in between whose counters have already grown past the reading before
     * (the CLARA case of 29.11.2026: uptime 7 s, the counters since), another version, a reading without its start: no
     * rate, whatever the counters do — said since the start, not judged. RED with 0.7.97: the restart with the higher
     * counter gave a "rate" over the 600 s.
     *
     * @return void
     */
    public function test_no_rate_across_a_restart_of_the_server(): void {
        $this->resetAfterTest();
        $now = $this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB, [], ['innodb_log_waits' => '50', 'uptime' => '300']);
        $before = ['time' => $now['time'] - 600, 'status' => ['innodb_log_waits' => '37'],
            'bootepoch' => $now['time'] - 86400, 'version' => $now['version'], 'family' => $now['family']];
        $now['previous'] = $before;
        // Restarted 300 s ago, the counter already past the reading before: not a delta.
        $this->assertFalse(db_readiness::comparable($now));
        $redo = $this->finding(db_readiness::evaluate($now, ['workers' => 10]), 'redo');
        $this->assertSame(['unknown', ''], [$redo['status'], (string) ($redo['a']['rule'] ?? '')]);
        // The same run (its start read a few seconds apart): a delta.
        $same = $now;
        $same['status']['uptime'] = '86400';
        $same['bootepoch'] = $now['time'] - 86400 + 3;
        $this->assertTrue(db_readiness::comparable($same));
        $this->assertSame(['warn', 'snapshot'], $this->verdict(db_readiness::evaluate($same, ['workers' => 10]), 'redo'));
        // Another version of the server, the same start (an in-place update needs a restart; read as not comparable).
        $other = $same;
        $other['previous']['version'] = '10.11.6-MariaDB';
        $this->assertFalse(db_readiness::comparable($other));
        // A reading without its start (no uptime), on either side: not comparable.
        $unknown = $same;
        unset($unknown['bootepoch']);
        $this->assertFalse(db_readiness::comparable($unknown));
        $old = $same;
        unset($old['previous']['bootepoch']);
        $this->assertFalse(db_readiness::comparable($old));
        // A reset counter (lower than before): since the start, as before.
        $reset = $same;
        $reset['status']['innodb_log_waits'] = '2';
        $this->assertSame(['unknown', ''], $this->verdict(db_readiness::evaluate($reset, ['workers' => 10]), 'redo'));
        // The real reading of this site keeps its start (both families).
        $this->assertNotNull(db_readiness::read()['bootepoch'] ?? null, 'the start of this database server');
    }

    /**
     * MySQL 8 (#182 AK02, DoD03): no pool limits — not applicable, nothing asked of it; the rest as for MariaDB.
     *
     * @return void
     */
    public function test_mysql(): void {
        $this->resetAfterTest();
        $facts = $this->mariadb(8 * self::GIB, null, null, [], [], '8.0.46-0ubuntu0.24.04.5', 'mysql');
        $findings = db_readiness::evaluate($facts, ['workers' => 20]);
        $this->assertSame(['na', 'mysql'], $this->verdict($findings, 'poolrelation'));
        // MySQL 8 has thread_handling too (read on 8.0.46, 02.12.2026): reported as on MariaDB.
        $this->assertSame(['ok', ''], $this->verdict($findings, 'threads'));
        $this->assertSame('ok', $this->finding($findings, 'coverage')['status']);
        $this->assertSame('ok', $this->finding($findings, 'durability')['status']);
    }

    /**
     * PostgreSQL (#182 AK07): shared_buffers below the site's reference is a hint; above it no all-clear (not judged) —
     * the operating system caches the rest; no InnoDB finding; connections as for MariaDB.
     *
     * @return void
     */
    public function test_postgresql(): void {
        $this->resetAfterTest();
        $pg = ['time' => 1, 'family' => 'postgres', 'vendor' => 'postgres', 'version' => '16.4', 'errors' => [],
            'variables' => ['shared_buffers' => (string) (128 * self::MIB), 'max_connections' => '100'], 'absent' => [],
            'status' => ['connections' => 7, 'databasebytes' => 5 * self::GIB], 'traces' => ['bytes' => null, 'sittings' => 0],
            'sizes' => ['total' => 4 * self::GIB, 'data' => 3 * self::GIB, 'index' => self::GIB, 'schema' => 4 * self::GIB,
                'schemainnodb' => 4 * self::GIB, 'groups' => [], 'rows' => [], 'noninnodb' => 0, 'tables' => 600]];
        $findings = db_readiness::evaluate($pg, ['workers' => 100]);
        $this->assertSame(['warn', 'postgres'], $this->verdict($findings, 'coverage'));
        $this->assertSame('warn', $this->finding($findings, 'connections')['status']);
        foreach (['poolrelation', 'durability', 'noninnodb', 'threads'] as $key) {
            $this->assertSame('na', $this->finding($findings, $key)['status'], 'no InnoDB finding on PostgreSQL: ' . $key);
        }
        // The WAL is judged by its own counters (re-audit 05.12.2026): none read, unknown — never fine, never "na".
        $this->assertSame('unknown', $this->finding($findings, 'redo')['status']);
        $pg['variables']['shared_buffers'] = (string) (2 * self::GIB);
        $findings = db_readiness::evaluate($pg, ['workers' => 20]);
        $this->assertSame(['na', 'postgres'], $this->verdict($findings, 'coverage'), 'never an all-clear');
        $this->assertStringContainsString('operating system', $this->finding($findings, 'coverage')['text']);
        // The host's memory only as the operator says it.
        $this->assertSame('unknown', $this->finding($findings, 'hostmemory')['status']);
        set_config('dbreadiness_hostmemory', 2 * self::GIB, 'local_catquizlab');
        $this->assertSame('warn', $this->finding(db_readiness::evaluate($pg, ['workers' => 20]), 'hostmemory')['status']);
        set_config('dbreadiness_hostmemory', 16 * self::GIB, 'local_catquizlab');
        $this->assertSame('ok', $this->finding(db_readiness::evaluate($pg, ['workers' => 20]), 'hostmemory')['status']);
    }

    /**
     * This site's database, read for real: the backend's values, this site's own tables only (data and indexes apart),
     * the schema beside them, nothing written by read(), the same number of queries whatever is stored; kept for the TTL
     * (facts() writes the plugin config, and only that) and read again on request; the check reports it.
     *
     * @return void
     */
    public function test_a_real_read_writes_nothing_and_is_kept(): void {
        global $DB;
        $this->resetAfterTest();

        $writes = $DB->perf_get_writes();
        $queries = $DB->perf_get_queries();
        $facts = db_readiness::read();
        $cost = $DB->perf_get_queries() - $queries;
        $this->assertSame($writes, $DB->perf_get_writes(), 'read-only');
        $this->assertSame($DB->get_dbfamily(), $facts['family']);
        $this->assertSame([], $facts['errors'], 'the site\'s own user reads all of it');
        $this->assertGreaterThan(0, (int) $facts['sizes']['total']);
        $this->assertSame((int) $facts['sizes']['total'], (int) $facts['sizes']['data'] + (int) $facts['sizes']['index']);
        $this->assertGreaterThanOrEqual((int) $facts['sizes']['total'], (int) $facts['sizes']['schema']);
        $this->assertArrayHasKey('max_connections', $facts['variables']);
        $this->assertGreaterThan(0, $facts['sizes']['groups']['lab'] ?? 0);
        $this->assertContains($facts['vendor'], ['postgres', 'mariadb', 'mysql']);
        // More data: the same queries.
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        for ($i = 0; $i < 20; $i++) {
            $generator->create_run();
        }
        $queries = $DB->perf_get_queries();
        db_readiness::read();
        $this->assertSame($cost, $DB->perf_get_queries() - $queries);
        $this->assertLessThanOrEqual(8, $cost, 'bounded');

        $kept = db_readiness::facts(true);
        $queries = $DB->perf_get_queries();
        $this->assertSame($kept['time'], db_readiness::facts()['time'], 'kept');
        $this->assertLessThanOrEqual(1, $DB->perf_get_queries() - $queries);
        // And evaluate(), plan() and need() write nothing either.
        $runid = (int) $generator->create_run()->id;
        $writes = $DB->perf_get_writes();
        $plan = db_readiness::plan(0, $runid);
        db_readiness::evaluate($kept, $plan, db_readiness::need($plan, 0, $kept));
        $this->assertSame($writes, $DB->perf_get_writes());

        $check = new \local_catquizlab\check\db_readiness();
        $result = $check->get_result();
        $this->assertContains($result->get_status(), [\core\check\result::OK, \core\check\result::WARNING,
            \core\check\result::UNKNOWN]);
        $this->assertStringContainsString('data-region="catquizlab-dbreadiness"', $result->get_details());
        global $CFG;
        require_once($CFG->dirroot . '/local/catquizlab/lib.php');
        $this->assertContains(\local_catquizlab\check\db_readiness::class, array_map(
            'get_class',
            \local_catquizlab_performance_checks()
        ));
    }

    /**
     * A run of the given design with sittings in the given statuses.
     *
     * @param mixed[] $budget global minitems/maxitems.
     * @param int $pool Items.
     * @param mixed[] $sittings Status => count.
     * @return int The run.
     */
    protected function planned_run(array $budget, int $pool, array $sittings): int {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['manifestjson' => json_encode(['config' => ['definition' => [
            'strategy' => $budget['strategy'] ?? 'classic',
            'budgets' => ['global' => array_diff_key($budget, ['strategy' => 1])]]]])]);
        $items = [];
        for ($q = 1; $q <= $pool; $q++) {
            $items[] = (object) ['runid' => $run->id, 'itemkey' => 'i' . $q, 'questionid' => 9000 + $q, 'truedifficulty' => 0.0,
                'discrimination' => 1.0, 'timecreated' => time()];
        }
        $DB->insert_records('local_catquizlab_item', $items);
        $rows = [];
        foreach ($sittings as $status => $n) {
            for ($i = 0; $i < $n; $i++) {
                $rows[] = (object) ['runid' => $run->id, 'personid' => 0, 'status' => $status, 'tries' => 0,
                    'timecreated' => time(), 'timemodified' => time()];
            }
        }
        $DB->insert_records('local_catquizlab_attempt', $rows);

        return (int) $run->id;
    }

    /**
     * #182 AK04, DoD02: the plan of large experiments — six runs of 1000 sittings (one CLASSIC of 2500 items, adaptive
     * 15–25), at 20, 50 and 100 slots — counts every sitting not ended at its whole budget, less what resumable sittings
     * stored already (the resume's credit, never counted twice), as a range from the least to the most; the growth is
     * the question engine's bytes per answer over that range plus the traces, with a reserve apart. Bounded: the same
     * queries for 6000 sittings as for 60, nothing written.
     *
     * @return void
     */
    public function test_the_plan_of_large_experiments(): void {
        global $DB;
        $this->resetAfterTest();
        if (!$DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            $this->markTestSkipped('Needs mod_adaptivequiz.');
        }
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $experiment = (int) $generator->create_experiment()->id;
        $runs = [];
        $runs[] = $this->planned_run(
            ['strategy' => 'classic', 'minitems' => 2500, 'maxitems' => 2500],
            2500,
            [attempt_scheduler::STATUS_QUEUED => 1000]
        );
        for ($i = 0; $i < 5; $i++) {
            $runs[] = $this->planned_run(['strategy' => 'fastest', 'minitems' => 15, 'maxitems' => 25], 400, [
                attempt_scheduler::STATUS_QUEUED => 900, attempt_scheduler::STATUS_COLLECTED => 100]);
        }
        foreach ($runs as $runid) {
            $DB->set_field('local_catquizlab_run', 'experimentid', $experiment, ['id' => $runid]);
        }
        // Twenty CLASSIC sittings resumable with 1200 answers stored in their engine attempts — of their own persons'
        // accounts, on their run's activity (the credit is fenced by ownership since 0.7.96, #182 AK04).
        $cmid = (int) $DB->insert_record('course_modules', (object) ['course' => 1, 'module' => (int) $DB->get_field(
            'modules',
            'id',
            ['name' => 'adaptivequiz']
        ), 'instance' => 1, 'section' => 0, 'added' => time()]);
        $DB->set_field('local_catquizlab_run', 'testcmid', $cmid, ['id' => $runs[0]]);
        $resumable = $DB->get_records('local_catquizlab_attempt', ['runid' => $runs[0]], 'id', 'id', 0, 20);
        foreach (array_keys($resumable) as $id) {
            $user = 500 + $id;
            $person = $generator->create_person(['runid' => $runs[0], 'moodleuserid' => $user]);
            $engine = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => 1, 'userid' => $user,
                'uniqueid' => 0, 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '', 'questionsattempted' => 1200,
                'timecreated' => time(), 'timemodified' => time()]);
            $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'engineattemptid' => $engine,
                'personid' => $person->id, 'status' => attempt_scheduler::STATUS_FAILED]);
        }
        // One more engine attempt bound to a sitting but of another account: no credit (it is not the sitting's).
        $foreign = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => 1, 'userid' => 99999,
            'uniqueid' => 0, 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '', 'questionsattempted' => 700,
            'timecreated' => time(), 'timemodified' => time()]);
        $other = $DB->get_records('local_catquizlab_attempt', ['runid' => $runs[0], 'personid' => 0], 'id', 'id', 0, 1);
        $DB->set_field('local_catquizlab_attempt', 'engineattemptid', $foreign, ['id' => array_key_first($other)]);
        $maxclassic = \local_catquizlab\local\results_query::run_maxitems($runs[0]);
        $this->assertGreaterThan(0, $maxclassic);
        foreach ([20, 50, 100] as $slots) {
            set_config('worker_concurrency', $slots, 'local_catquizlab');
            $writes = $DB->perf_get_writes();
            $queries = $DB->perf_get_queries();
            $plan = db_readiness::plan($experiment);
            $cost = $DB->perf_get_queries() - $queries;
            $this->assertSame($writes, $DB->perf_get_writes());
            $this->assertSame($slots, $plan['workers']);
            $this->assertSame(1000 + 5 * 900, $plan['sittings'], 'every sitting not ended');
            $this->assertSame(20 * 1200, $plan['stored'], 'what the resumable sittings stored');
            $this->assertSame(1000 * $maxclassic + 4500 * 25, $plan['budget']);
            $this->assertSame(1000 * $maxclassic + 4500 * 25 - 24000, $plan['answers'], 'the budget less what is stored');
            $this->assertSame(1000 * min($maxclassic, 2500) + 4500 * 15 - 24000, $plan['answersmin']);
            $this->assertLessThanOrEqual(3 + 2 * count($runs), $cost, 'bounded by the runs, not the sittings');
        }
        // The growth over the range, the traces and a reserve apart.
        $facts = $this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB);
        $facts['sizes']['rows'] = ['question_attempts' => ['bytes' => 100 * self::MIB, 'rows' => 100000],
            'question_attempt_steps' => ['bytes' => 200 * self::MIB, 'rows' => 200000],
            'question_attempt_step_data' => ['bytes' => 100 * self::MIB, 'rows' => 200000]];
        $need = db_readiness::need($plan, 0, $facts);
        $this->assertSame('partial', $need['basis'], 'no traces collected yet: the total is not known');
        $this->assertSame('unknown', $this->finding(db_readiness::evaluate($facts, $plan, $need), 'growth')['status']);
        $facts['traces'] = ['bytes' => 500 * 40000, 'sittings' => 500];
        $need = db_readiness::need($plan, 0, $facts);
        $this->assertEqualsWithDelta(4194.3, $need['perquba'], 1);
        $this->assertEqualsWithDelta($plan['answers'] * 4194.3, $need['quba'], $plan['answers']);
        $this->assertEqualsWithDelta($plan['answersmin'] * 4194.3, $need['qubamin'], $plan['answers']);
        $this->assertSame(5500 * 40000, $need['traces']);
        $this->assertSame((int) round(($need['quba'] + $need['traces']) * 0.2), $need['reserve']);
        $growth = $this->finding(db_readiness::evaluate($facts, $plan, $need), 'growth');
        $this->assertSame(['ok', 'estimate'], [$growth['status'], $growth['a']['rule']]);
        $this->assertStringContainsString((string) $plan['answers'], $growth['text']);
        // Nothing stored on the site to measure from: unknown, never a size made up from the item count.
        $empty = $this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB);
        $this->assertNull(db_readiness::need($plan, 0, $empty)['bytes']);
    }

    /**
     * #182 AK01 (re-audit 03.12.2026 §3.12): this site's buffer pool profile is a setting, compared variable by
     * variable — CLARA's 8/16/4 GiB matches, 8/16/16 differs in its minimum, an unread variable is unknown, no profile
     * or PostgreSQL is not judged. No general minimum.
     *
     * @return void
     */
    public function test_the_site_profile_is_compared_variable_by_variable(): void {
        $this->resetAfterTest();
        $facts = $this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB);
        $this->assertSame('na', $this->finding(db_readiness::evaluate($facts, ['workers' => 20]), 'profile')['status']);
        set_config('dbreadiness_profile', '8/16/4', 'local_catquizlab');
        $this->assertSame('ok', $this->finding(db_readiness::evaluate($facts, ['workers' => 20]), 'profile')['status']);
        $other = db_readiness::evaluate($this->mariadb(8 * self::GIB, 16 * self::GIB, 16 * self::GIB), ['workers' => 20]);
        $profile = $this->finding($other, 'profile');
        $this->assertSame('warn', $profile['status']);
        $this->assertStringContainsString('innodb_buffer_pool_size_auto_min', $profile['text']);
        $unread = db_readiness::evaluate($this->mariadb(8 * self::GIB, null, null), ['workers' => 20]);
        $this->assertSame('unknown', $this->finding($unread, 'profile')['status']);
        // Only the pool compared: what is not compared is not needed.
        set_config('dbreadiness_profile', '8/-/-', 'local_catquizlab');
        $this->assertSame('ok', $this->finding(db_readiness::evaluate(
            $this->mariadb(8 * self::GIB, null, null),
            ['workers' => 20]
        ), 'profile')['status']);
        set_config('dbreadiness_profile', 'eight', 'local_catquizlab');
        $this->assertNull(db_readiness::profile(), 'unreadable: no profile');
    }

    /**
     * #182 AK03/AK05: the coverage is the pool against this site's InnoDB tables, data and indexes apart, other engines
     * said beside it; a connection counter that cannot be read leaves the connections unknown (never "fine"); log waits
     * counted only since the server started are not judged.
     *
     * @return void
     */
    public function test_coverage_connections_and_redo_say_what_they_know(): void {
        $this->resetAfterTest();
        $facts = $this->mariadb(4 * self::GIB, 16 * self::GIB, 4 * self::GIB);
        $facts['sizes']['innodb'] = 8 * self::GIB;
        $facts['sizes']['innodbdata'] = 6 * self::GIB;
        $facts['sizes']['innodbindex'] = 2 * self::GIB;
        $coverage = $this->finding(db_readiness::evaluate($facts, ['workers' => 20]), 'coverage');
        $this->assertSame(50.0, $coverage['a']['share'], 'against the InnoDB tables, not all of the site\'s');
        $this->assertStringContainsString('6 GiB', $coverage['text']);

        $nocounters = $this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB, [], ['threads_connected' => null,
            'max_used_connections' => null]);
        $this->assertSame('unknown', $this->finding(
            db_readiness::evaluate($nocounters, ['workers' => 20]),
            'connections'
        )['status']);

        $waits = $this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB, [], ['innodb_log_waits' => '17']);
        $this->assertSame(
            'unknown',
            $this->finding(db_readiness::evaluate($waits, ['workers' => 20]), 'redo')['status'],
            'since the start only: no time reference'
        );
    }

    /**
     * #182 AK04: a size estimate on a missing basis (no steps or step data measured) is partial, and says which table
     * is missing — not an estimate that counted the missing part as 0 bytes.
     *
     * @return void
     */
    public function test_a_missing_basis_makes_the_estimate_partial(): void {
        $this->resetAfterTest();
        $facts = $this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB);
        $facts['sizes']['rows'] = ['question_attempts' => ['bytes' => 100 * self::MIB, 'rows' => 100000]];
        $facts['traces'] = ['bytes' => 10 * self::MIB, 'sittings' => 100];
        $need = db_readiness::need(['answers' => 1000, 'answersmin' => 500, 'sittings' => 10], 10, $facts);
        $this->assertSame('partial', $need['basis']);
        $this->assertSame(['question_attempt_steps', 'question_attempt_step_data'], $need['missingbasis']);
    }

    /**
     * #182 AK05 (re-audit 05.12.2026): PostgreSQL's checkpoint pressure — checkpoints requested because the WAL was
     * full against the timed ones — judged only between two readings; since the server started it is said, not judged.
     *
     * @return void
     */
    public function test_postgresql_checkpoint_pressure_only_between_two_readings(): void {
        $this->resetAfterTest();
        $pg = ['time' => 1000, 'family' => 'postgres', 'vendor' => 'postgres', 'version' => '17.2', 'errors' => [],
            'variables' => ['shared_buffers' => (string) (128 * self::MIB), 'max_connections' => '100',
                'max_wal_size' => (string) self::GIB], 'absent' => [],
            'status' => ['connections' => 7, 'checkpoints_req' => 40, 'checkpoints_timed' => 10, 'uptime' => 9999],
            'bootepoch' => 1000 - 9999,
            'traces' => ['bytes' => null, 'sittings' => 0],
            'sizes' => ['total' => 4 * self::GIB, 'data' => 3 * self::GIB, 'index' => self::GIB, 'schema' => 4 * self::GIB,
                'schemainnodb' => 4 * self::GIB, 'groups' => [], 'rows' => [], 'noninnodb' => 0, 'tables' => 600]];
        $since = $this->finding(db_readiness::evaluate($pg, ['workers' => 20]), 'redo');
        $this->assertSame(['unknown', 'pgstart'], [$since['status'], $since['a']['rule']], 'no time reference');
        $pg['previous'] = ['time' => 400, 'status' => ['checkpoints_req' => 30, 'checkpoints_timed' => 8],
            'bootepoch' => 1000 - 9999, 'version' => '17.2', 'family' => 'postgres'];
        $pressure = $this->finding(db_readiness::evaluate($pg, ['workers' => 20]), 'redo');
        $this->assertSame(['warn', 'pgsnapshot', 10, 2, 600], [$pressure['status'], $pressure['a']['rule'],
            $pressure['a']['requested'], $pressure['a']['timed'], $pressure['a']['seconds']]);
        $this->assertStringContainsString('max_wal_size', $pressure['text']);
        $pg['previous']['status']['checkpoints_req'] = 39;
        $this->assertSame('ok', $this->finding(db_readiness::evaluate($pg, ['workers' => 20]), 'redo')['status']);
        // On this site's PostgreSQL the counters are readable without extra rights.
        global $DB;
        if ($DB->get_dbfamily() === 'postgres') {
            $facts = db_readiness::read();
            $this->assertArrayHasKey('checkpoints_req', $facts['status'], json_encode($facts['errors']));
            $this->assertArrayHasKey('max_wal_size', $facts['variables']);
        }
    }

    /**
     * #182 AK04 (re-audit 08.12.2026: "QUBA×step assumptions instead of calibrated costs"): the bytes per answer are what
     * an answer has cost on this site — every table an answer writes to over the question attempts stored, as many steps
     * and data rows as there really are, the CAT engine's progress events included, the index part apart. RED with
     * db_readiness.php of 0.7.98: one attempt, two steps and two data rows assumed, 2988.4 bytes instead of 5242.9.
     *
     * @return void
     */
    public function test_the_bytes_per_answer_are_calibrated_on_this_site(): void {
        $this->resetAfterTest();
        $facts = $this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB);
        // Four steps per question attempt and one data row each here; the engine's events 30 MiB, 10 MiB of it indexes.
        $facts['sizes']['rows'] = [
            'question_attempts' => ['bytes' => 100 * self::MIB, 'rows' => 100000, 'index' => 40 * self::MIB],
            'question_attempt_steps' => ['bytes' => 200 * self::MIB, 'rows' => 400000, 'index' => 80 * self::MIB],
            'question_attempt_step_data' => ['bytes' => 170 * self::MIB, 'rows' => 400000, 'index' => 50 * self::MIB],
            'local_catquiz_progress_steps' => ['bytes' => 30 * self::MIB, 'rows' => 100000, 'index' => 10 * self::MIB],
        ];
        $facts['traces'] = ['bytes' => 100 * 40000, 'sittings' => 100];
        $need = db_readiness::need(['answers' => 1000, 'answersmin' => 500, 'sittings' => 10], 10, $facts);
        $this->assertEqualsWithDelta(500 * self::MIB / 100000, $need['perquba'], 0.01, 'all the bytes over the attempts');
        $this->assertEqualsWithDelta(180 * self::MIB / 100000, $need['perindex'], 0.01);
        $this->assertSame((int) round(1000 * 180 * self::MIB / 100000), $need['qubaindex']);
        $this->assertSame(['estimate', []], [$need['basis'], $need['missingbasis']]);
        // An engine without progress events: none counted, not a missing basis.
        unset($facts['sizes']['rows']['local_catquiz_progress_steps']);
        $need = db_readiness::need(['answers' => 1000, 'answersmin' => 500, 'sittings' => 10], 10, $facts);
        $this->assertEqualsWithDelta(470 * self::MIB / 100000, $need['perquba'], 0.01);
        $this->assertSame('estimate', $need['basis']);
        $growth = $this->finding(db_readiness::evaluate($facts, ['workers' => 10], $need), 'growth');
        $this->assertStringContainsString('indexes', $growth['text']);
    }

    /**
     * #182 AK05 (re-audit 08.12.2026: counter resets, PostgreSQL's stats_reset): counters reset without a restart are no
     * delta — between two readings across a reset nothing is judged, and since the reset the time is the reset's, not
     * the server's uptime. A counter that went back within one run is unknown, not a count since the start. MariaDB's
     * FLUSH STATUS likewise (Uptime_since_flush_status). RED with db_readiness.php of 0.7.98: a delta over the reset.
     *
     * @return void
     */
    public function test_a_counter_reset_is_no_delta(): void {
        $this->resetAfterTest();
        $pg = ['time' => 100000, 'family' => 'postgres', 'vendor' => 'postgres', 'version' => '16.4', 'errors' => [],
            'variables' => ['shared_buffers' => (string) (128 * self::MIB), 'max_connections' => '100',
                'max_wal_size' => (string) self::GIB], 'absent' => [],
            'status' => ['connections' => 7, 'checkpoints_req' => 12, 'checkpoints_timed' => 4, 'uptime' => 90000,
                'statsreset' => 99000],
            'bootepoch' => 100000 - 90000,
            'traces' => ['bytes' => null, 'sittings' => 0],
            'sizes' => ['total' => 4 * self::GIB, 'data' => 3 * self::GIB, 'index' => self::GIB, 'schema' => 4 * self::GIB,
                'schemainnodb' => 4 * self::GIB, 'groups' => [], 'rows' => [], 'noninnodb' => 0, 'tables' => 600]];
        // The reading before, of the same server run, before the reset: no delta across it.
        $pg['previous'] = ['time' => 99400, 'status' => ['checkpoints_req' => 3, 'checkpoints_timed' => 1,
            'statsreset' => 50000], 'bootepoch' => 100000 - 90000, 'version' => '16.4', 'family' => 'postgres'];
        $this->assertFalse(db_readiness::comparable($pg));
        $redo = $this->finding(db_readiness::evaluate($pg, ['workers' => 20]), 'redo');
        $this->assertSame(['unknown', 'pgstart'], [$redo['status'], $redo['a']['rule']]);
        // After the reset on both sides: a delta again.
        $pg['previous']['status']['statsreset'] = 99000;
        $this->assertTrue(db_readiness::comparable($pg));
        $this->assertSame('pgsnapshot', $this->finding(db_readiness::evaluate($pg, ['workers' => 20]), 'redo')['a']['rule']);
        // A counter that went back within one run (reset by hand, the reset time not readable): unknown, no count.
        unset($pg['status']['statsreset'], $pg['previous']['status']['statsreset']);
        $pg['previous']['status']['checkpoints_req'] = 30;
        $back = $this->finding(db_readiness::evaluate($pg, ['workers' => 20]), 'redo');
        $this->assertSame('unknown', $back['status']);
        $this->assertArrayNotHasKey('rule', $back['a'], 'not counted since the start either');

        // MariaDB: FLUSH STATUS between the two readings.
        $now = $this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB, [], ['innodb_log_waits' => '5',
            'uptime' => '86400', 'uptime_since_flush_status' => '100']);
        $now['previous'] = ['time' => $now['time'] - 600, 'status' => ['innodb_log_waits' => '1',
            'uptime_since_flush_status' => '86000'], 'bootepoch' => $now['bootepoch'], 'version' => $now['version'],
            'family' => $now['family']];
        $this->assertFalse(db_readiness::comparable($now));
        $this->assertSame(['unknown', ''], $this->verdict(db_readiness::evaluate($now, ['workers' => 10]), 'redo'));
    }

    /**
     * #182 AK04 (re-audit 05.12.2026): an engine attempt bound to two sittings credits neither — its answers are not
     * taken off the open work twice.
     *
     * @return void
     */
    public function test_an_engine_attempt_bound_twice_is_credited_to_neither(): void {
        global $DB;
        $this->resetAfterTest();
        if (!$DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            $this->markTestSkipped('Needs mod_adaptivequiz.');
        }
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $runid = $this->planned_run(
            ['strategy' => 'classic', 'minitems' => 100, 'maxitems' => 100],
            100,
            [attempt_scheduler::STATUS_FAILED => 3]
        );
        $cmid = (int) $DB->insert_record('course_modules', (object) ['course' => 1, 'module' => (int) $DB->get_field(
            'modules',
            'id',
            ['name' => 'adaptivequiz']
        ), 'instance' => 1, 'section' => 0, 'added' => time()]);
        $DB->set_field('local_catquizlab_run', 'testcmid', $cmid, ['id' => $runid]);
        $sittings = array_keys($DB->get_records('local_catquizlab_attempt', ['runid' => $runid], 'id', 'id'));
        $user = 777;
        $engine = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => 1, 'userid' => $user,
            'uniqueid' => 0, 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '', 'questionsattempted' => 40,
            'timecreated' => time(), 'timemodified' => time()]);
        foreach ([$sittings[0], $sittings[1]] as $id) {
            $person = $generator->create_person(['runid' => $runid, 'moodleuserid' => $user]);
            $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'engineattemptid' => $engine,
                'personid' => $person->id]);
        }
        $this->assertSame(0, db_readiness::plan(0, $runid)['stored'], 'bound twice: no credit for either');
        $DB->set_field('local_catquizlab_attempt', 'engineattemptid', null, ['id' => $sittings[1]]);
        $this->assertSame(40, db_readiness::plan(0, $runid)['stored'], 'bound once: its own answers');
    }

    /**
     * The plan of the line is read once for all its experiments, and it does not cost more with every sitting begun.
     *
     * The settings page took ten seconds with forty experiments in the line (29.12.2026): each was read by itself, and each
     * open sitting bound to an engine attempt searched the whole table of sittings. RED with 2026122800.
     *
     * @return void
     */
    public function test_the_plan_of_the_line_is_read_once(): void {
        global $DB;
        $this->resetAfterTest();
        if (!$DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            $this->markTestSkipped('Needs mod_adaptivequiz.');
        }
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $module = (int) $DB->get_field('modules', 'id', ['name' => 'adaptivequiz']);
        $experiments = [];
        for ($e = 0; $e < 6; $e++) {
            $runid = $this->planned_run(
                ['strategy' => 'fastest', 'minitems' => 5, 'maxitems' => 10],
                12,
                [attempt_scheduler::STATUS_QUEUED => 8, attempt_scheduler::STATUS_COLLECTED => 2]
            );
            $cmid = (int) $DB->insert_record('course_modules', (object) ['course' => 1, 'module' => $module,
                'instance' => 700 + $e, 'section' => 0, 'added' => time()]);
            $DB->set_field('local_catquizlab_run', 'testcmid', $cmid, ['id' => $runid]);
            $experiments[(int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid])] = [$runid, 700 + $e];
        }
        $ids = array_keys($experiments);
        $this->assertCount(6, $ids);
        $cost = static function (array $chosen) use ($DB): int {
            $before = $DB->perf_get_queries();
            db_readiness::plan_for($chosen);

            return $DB->perf_get_queries() - $before;
        };
        db_readiness::plan_for($ids);
        $one = $cost([$ids[0]]);
        $six = $cost($ids);
        // An experiment more is at most its own design read from its row, not the line's sittings again.
        $this->assertLessThanOrEqual($one + 5, $six, 'read once for all of them');

        // Three sittings of each begun: own engine attempts with 4 answers. One of them is bound to an ended sitting too.
        foreach ($experiments as [$runid, $instance]) {
            $open = array_keys($DB->get_records('local_catquizlab_attempt', ['runid' => $runid,
                'status' => attempt_scheduler::STATUS_QUEUED], 'id', 'id', 0, 3));
            foreach ($open as $n => $id) {
                $person = $generator->create_person(['runid' => $runid, 'moodleuserid' => 8000 + $id]);
                $engine = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => $instance,
                    'userid' => 8000 + $id, 'uniqueid' => 0, 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '',
                    'questionsattempted' => 4, 'timecreated' => time(), 'timemodified' => time()]);
                $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'engineattemptid' => $engine,
                    'personid' => $person->id]);
                if ($n === 0) {
                    $ended = (int) $DB->get_field('local_catquizlab_attempt', 'MIN(id)', ['runid' => $runid,
                        'status' => attempt_scheduler::STATUS_COLLECTED]);
                    $DB->set_field('local_catquizlab_attempt', 'engineattemptid', $engine, ['id' => $ended]);
                }
            }
        }
        $this->assertSame($six + 1, $cost($ids), 'one query more for all that are bound, however many');
        $all = db_readiness::plan_for($ids);
        $this->assertSame(6 * 2 * 4, $all['stored'], 'an attempt also bound to an ended sitting credits none');
        $sum = ['sittings' => 0, 'budget' => 0, 'stored' => 0, 'answers' => 0, 'answersmin' => 0];
        $runs = [];
        foreach ($ids as $id) {
            $plan = db_readiness::plan($id);
            foreach (array_keys($sum) as $key) {
                $sum[$key] += $plan[$key];
            }
            $runs += $plan['runs'];
        }
        $this->assertSame($sum, array_intersect_key($all, $sum), 'the same as each by itself');
        $this->assertSame($runs, $all['runs']);
        // Looked up by an index: without it each look-up reads every sitting of the site.
        $this->assertContains(['engineattemptid'], array_column($DB->get_indexes('local_catquizlab_attempt'), 'columns'));
    }

    /**
     * A request that only reads stores nothing, whatever the age of the kept reading, and says whether it is current; new
     * values come with the operator's own action (#199 DoD03, re-audit 29.12.2026).
     *
     * @return void
     */
    public function test_a_view_never_stores_a_reading(): void {
        global $DB;
        $this->resetAfterTest();
        $before = \local_catquizlab\local\request_mode::declared();
        \local_catquizlab\local\request_mode::view();
        try {
            // Nothing kept: read for this page alone.
            $writes = $DB->perf_get_writes();
            $facts = db_readiness::facts();
            $this->assertFalse($facts['stale']);
            $this->assertFalse(get_config('local_catquizlab', 'dbreadiness_facts'));
            $this->assertSame($writes, $DB->perf_get_writes());

            // Out of date: shown as such, not replaced.
            $old = ['time' => time() - db_readiness::TTL - 60] + $facts;
            unset($old['stale']);
            set_config('dbreadiness_facts', json_encode($old), 'local_catquizlab');
            $kept = get_config('local_catquizlab', 'dbreadiness_facts');
            $writes = $DB->perf_get_writes();
            $facts = db_readiness::facts();
            $this->assertTrue($facts['stale']);
            $this->assertSame($old['time'], $facts['time']);
            $html = \local_catquizlab\output\db_readiness_view::site();
            $this->assertStringContainsString('data-stale="1"', $html);
            $this->assertStringContainsString(get_string('dbready:stale', 'local_catquizlab'), $html);
            $this->assertSame($writes, $DB->perf_get_writes());
            $this->assertSame($kept, get_config('local_catquizlab', 'dbreadiness_facts'));
        } finally {
            \local_catquizlab\local\request_mode::reset($before);
        }
        // The operator's action.
        $facts = db_readiness::facts(true);
        $this->assertFalse($facts['stale']);
        $this->assertNotSame($kept, get_config('local_catquizlab', 'dbreadiness_facts'));
        $this->assertStringContainsString('data-stale="0"', \local_catquizlab\output\db_readiness_view::site());

        // The settings page does not make them unasked, and its button is a POST with the session key.
        $folded = \local_catquizlab\output\db_readiness_view::folded(5, false);
        $this->assertStringNotContainsString('data-region="catquizlab-dbreadiness"', $folded);
        $this->assertStringContainsString('data-section="dbready"', $folded);
        $this->assertStringContainsString('method="post"', $folded);
        $this->assertStringContainsString('name="sesskey"', $folded);
        $this->assertStringContainsString(
            'data-region="catquizlab-dbreadiness"',
            \local_catquizlab\output\db_readiness_view::folded(5, true)
        );
        // Opened: for those who may run experiments, and for nobody else.
        $this->setAdminUser();
        $this->assertStringContainsString(
            'data-region="catquizlab-dbreadiness"',
            \local_catquizlab\external\section::execute('dbready')['html']
        );
        $viewer = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        assign_capability('local/catquizlab:view', CAP_ALLOW, $role, \context_system::instance());
        role_assign($role, $viewer->id, \context_system::instance());
        $this->setUser($viewer);
        $this->expectException(\required_capability_exception::class);
        \local_catquizlab\external\section::execute('dbready');
    }
}
