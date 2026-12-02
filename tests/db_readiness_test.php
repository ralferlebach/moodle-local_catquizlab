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

use local_catquizlab\local\db_readiness;

/**
 * Database readiness (#182, order of 01.12.2026 §5.2): the findings for fixed profiles, and a real read of this site's
 * database that writes nothing and costs the same whatever the data.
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

    /**
     * MariaDB facts of a profile.
     *
     * @param int|null $pool Buffer pool bytes.
     * @param int|null $max Its maximum.
     * @param int|null $automin Its automatic minimum.
     * @param array $more Further variables.
     * @param array $status Status counters.
     * @return array
     */
    protected function mariadb(?int $pool, ?int $max, ?int $automin, array $more = [], array $status = []): array {
        $v = array_filter(['innodb_buffer_pool_size' => $pool, 'innodb_buffer_pool_size_max' => $max,
            'innodb_buffer_pool_size_auto_min' => $automin], static fn($x): bool => $x !== null);

        return ['time' => 1, 'family' => 'mysql', 'version' => '11.4.7-MariaDB', 'errors' => [],
            'variables' => array_map('strval', $v) + $more + ['innodb_log_file_size' => (string) (96 * 1048576),
                'max_connections' => '151', 'innodb_lock_wait_timeout' => '50', 'innodb_flush_log_at_trx_commit' => '1',
                'performance_schema' => 'OFF', 'thread_handling' => 'one-thread-per-connection'],
            'status' => $status + ['threads_connected' => '12', 'max_used_connections' => '151', 'innodb_log_waits' => '0'],
            'sizes' => ['total' => (int) round(17.77 * self::GIB), 'groups' => [], 'rows' => [], 'noninnodb' => 0]];
    }

    /**
     * One finding by key.
     *
     * @param array $findings As evaluate().
     * @param string $key The key.
     * @return array
     */
    protected function finding(array $findings, string $key): array {
        return array_values(array_filter($findings, static fn(array $f): bool => $f['key'] === $key))[0];
    }

    /**
     * CLARA before (128 MiB pool on 17.77 GiB, 151 connections, 100 workers): coverage and connections warn, with the
     * values and what would do. CLARA after (8/16/4 GiB): the pool relation in order, coverage said as coverage —
     * no promise beyond it. 8/16/16: the server does not shrink under pressure. 8/16/0: not judged, the version said.
     * An older server without the variables: not applicable, nothing asked of it.
     *
     * @return void
     */
    public function test_the_clara_profiles(): void {
        $this->resetAfterTest();
        $old = db_readiness::evaluate($this->mariadb(128 * 1048576, null, null), ['workers' => 100]);
        $coverage = $this->finding($old, 'coverage');
        $this->assertSame('warn', $coverage['status']);
        $this->assertSame(0.7, $coverage['a']['share']);
        $this->assertStringContainsString('128 MiB', $coverage['text']);
        $connections = $this->finding($old, 'connections');
        // 100 workers and the reserve fit below 151 — but the limit was reached already (most so far 151).
        $this->assertSame(['warn', '151', '120', 'reached'], [$connections['status'], $connections['value'],
            $connections['wanted'], $connections['a']['rule']]);
        $short = $this->finding(
            db_readiness::evaluate($this->mariadb(128 * 1048576, null, null), ['workers' => 140]),
            'connections'
        );
        $this->assertSame(['warn', 'short'], [$short['status'], $short['a']['rule']]);
        $this->assertSame('na', $this->finding($old, 'poolrelation')['status'], 'no maximum, no minimum: an older server');
        $this->assertSame('warn', db_readiness::overall($old));

        $new = db_readiness::evaluate($this->mariadb(8 * self::GIB, 16 * self::GIB, 4 * self::GIB), ['workers' => 100]);
        $this->assertSame('ok', $this->finding($new, 'poolrelation')['status']);
        $this->assertSame('ok', $this->finding($new, 'coverage')['status']);
        $this->assertStringContainsString('not a cache hit rate', $this->finding($new, 'coverage')['text']);

        $nopressure = db_readiness::evaluate($this->mariadb(8 * self::GIB, 16 * self::GIB, 16 * self::GIB), ['workers' => 20]);
        $this->assertSame(['warn', 'autominatmax'], [$this->finding($nopressure, 'poolrelation')['status'],
            $this->finding($nopressure, 'poolrelation')['a']['rule']]);
        $zero = db_readiness::evaluate($this->mariadb(8 * self::GIB, 16 * self::GIB, 0), ['workers' => 20]);
        $this->assertSame('unknown', $this->finding($zero, 'poolrelation')['status']);
        $this->assertStringContainsString('11.4.7-MariaDB', $this->finding($zero, 'poolrelation')['text']);
        $above = db_readiness::evaluate($this->mariadb(8 * self::GIB, 16 * self::GIB, 12 * self::GIB), ['workers' => 20]);
        $this->assertSame('autominabovecurrent', $this->finding($above, 'poolrelation')['a']['rule']);
        $over = db_readiness::evaluate($this->mariadb(20 * self::GIB, 16 * self::GIB, 4 * self::GIB), ['workers' => 20]);
        $this->assertSame('currentabovemax', $this->finding($over, 'poolrelation')['a']['rule']);
    }

    /**
     * Unreadable values are unknown, never OK; durability other than 1 warns without anything changed; log waits warn
     * as a count, not as a rate; tables not on InnoDB are said; PostgreSQL gets no InnoDB finding.
     *
     * @return void
     */
    public function test_unknown_values_other_settings_and_postgresql(): void {
        $this->resetAfterTest();
        $none = ['time' => 1, 'family' => 'mysql', 'version' => '10.6', 'errors' => ['variables', 'status', 'sizes'],
            'variables' => [], 'status' => [], 'sizes' => ['total' => null, 'groups' => [], 'rows' => [], 'noninnodb' => 0]];
        $findings = db_readiness::evaluate($none, ['workers' => 10]);
        foreach (['coverage', 'durability', 'connections', 'redo', 'lockwait'] as $key) {
            $this->assertSame('unknown', $this->finding($findings, $key)['status'], $key);
        }
        $this->assertNotSame('ok', db_readiness::overall($findings));

        $facts = $this->mariadb(8 * self::GIB, null, null, ['innodb_flush_log_at_trx_commit' => '2'], ['innodb_log_waits' => '37']);
        $facts['sizes']['noninnodb'] = 2;
        $findings = db_readiness::evaluate($facts, ['workers' => 10]);
        $this->assertSame('warn', $this->finding($findings, 'durability')['status']);
        $this->assertSame('warn', $this->finding($findings, 'redo')['status']);
        $this->assertStringContainsString('37', $this->finding($findings, 'redo')['text']);
        $this->assertSame('warn', $this->finding($findings, 'noninnodb')['status']);

        $pg = ['time' => 1, 'family' => 'postgres', 'version' => '16.4', 'errors' => [],
            'variables' => ['shared_buffers' => (string) (128 * 1048576), 'max_connections' => '100'],
            'status' => ['connections' => 7],
            'sizes' => ['total' => 4 * self::GIB, 'groups' => [], 'rows' => [], 'noninnodb' => 0]];
        $findings = db_readiness::evaluate($pg, ['workers' => 100]);
        $this->assertSame('warn', $this->finding($findings, 'coverage')['status']);
        $this->assertSame('warn', $this->finding($findings, 'connections')['status']);
        foreach (['poolrelation', 'durability', 'redo', 'noninnodb'] as $key) {
            $this->assertSame('na', $this->finding($findings, $key)['status'], 'no InnoDB finding on PostgreSQL: ' . $key);
        }
    }

    /**
     * This site's database, read for real: the backend's values, this site's own tables only, nothing written, the
     * same number of queries whatever is stored, kept for the TTL and read again on request; the check reports it.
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
        $this->assertGreaterThan(0, (int) $facts['sizes']['total'], json_encode($facts['errors']));
        $this->assertArrayHasKey('max_connections', $facts['variables']);
        $this->assertGreaterThan(0, $facts['sizes']['groups']['lab'] ?? 0);
        // More data: the same queries.
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        for ($i = 0; $i < 20; $i++) {
            $generator->create_run();
        }
        $queries = $DB->perf_get_queries();
        db_readiness::read();
        $this->assertSame($cost, $DB->perf_get_queries() - $queries);

        $kept = db_readiness::facts(true);
        $queries = $DB->perf_get_queries();
        $this->assertSame($kept['time'], db_readiness::facts()['time'], 'kept');
        $this->assertLessThanOrEqual(1, $DB->perf_get_queries() - $queries);

        $check = new \local_catquizlab\check\db_readiness();
        $result = $check->get_result();
        $this->assertContains($result->get_status(), [\core\check\result::OK, \core\check\result::WARNING,
            \core\check\result::UNKNOWN]);
        $this->assertStringContainsString('data-region="catquizlab-dbreadiness"', $result->get_details());
        $this->assertContains(\local_catquizlab\check\db_readiness::class, array_map(
            'get_class',
            local_catquizlab_performance_checks()
        ));
    }

    /**
     * The plan and the growth: sittings not yet collected, their answers at most, bytes from this site's own sizes; with
     * nothing stored to measure from, unknown — never a size made up from the item count.
     *
     * @return void
     */
    public function test_the_growth_is_estimated_or_said_unknown(): void {
        $this->resetAfterTest();
        $facts = $this->mariadb(8 * self::GIB, null, null);
        $need = db_readiness::need(6000 * 25, 6000, $facts);
        $this->assertNull($need['bytes']);
        $this->assertSame('unknown', $this->finding(db_readiness::evaluate($facts, ['workers' => 20], $need), 'growth')['status']);

        $facts['sizes']['rows'] = ['question_attempts' => ['bytes' => 100 * 1048576, 'rows' => 100000],
            'question_attempt_steps' => ['bytes' => 200 * 1048576, 'rows' => 200000],
            'question_attempt_step_data' => ['bytes' => 100 * 1048576, 'rows' => 200000]];
        $need = db_readiness::need(6000 * 25, 6000, $facts);
        $this->assertGreaterThan(0, $need['bytes']);
        // 1 × 1048.6 + 2 × 1048.6 + 2 × 524.3 bytes per answer.
        $this->assertEqualsWithDelta(4194.3, $need['perquba'], 1);
        $this->assertEqualsWithDelta(150000 * 4194.3, $need['bytes'], 150000);
        $growth = $this->finding(db_readiness::evaluate($facts, ['workers' => 20], $need), 'growth');
        $this->assertSame('ok', $growth['status']);
        $this->assertStringContainsString('150000', $growth['text']);
    }

    /**
     * The plan of an experiment or a run: the sittings not yet collected and the answers they give at most (here the
     * run's pool, no maximum in its design), with the configured worker slots.
     *
     * @return void
     */
    public function test_the_plan_counts_what_is_left(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('worker_concurrency', 7, 'local_catquizlab');
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        for ($q = 1; $q <= 25; $q++) {
            $DB->insert_record('local_catquizlab_item', (object) ['runid' => $run->id, 'itemkey' => 'i' . $q,
                'questionid' => 9000 + $q, 'truedifficulty' => 0.0, 'discrimination' => 1.0, 'timecreated' => time()]);
        }
        foreach (
            [\local_catquizlab\local\attempt_scheduler::STATUS_QUEUED => 4,
                \local_catquizlab\local\attempt_scheduler::STATUS_COLLECTED => 3,
                \local_catquizlab\local\attempt_scheduler::STATUS_FAILED => 1] as $status => $n
        ) {
            for ($i = 0; $i < $n; $i++) {
                $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id, 'personid' => 0,
                    'status' => $status, 'tries' => 0, 'timecreated' => time(), 'timemodified' => time()]);
            }
        }
        $plan = db_readiness::plan(0, (int) $run->id);
        $this->assertSame(7, $plan['workers']);
        $this->assertSame(5, $plan['sittings'], 'queued and failed, not collected');
        $max = \local_catquizlab\local\results_query::run_maxitems((int) $run->id);
        $this->assertSame(5 * ($max > 0 ? $max : 25), $plan['answers'], 'five sittings at the run\'s maximum, else its pool');
        $this->assertSame(db_readiness::plan((int) $run->experimentid)['sittings'], 5);
    }
}
