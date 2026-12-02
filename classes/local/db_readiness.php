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

namespace local_catquizlab\local;

/**
 * Database readiness for an experiment (#182, order of 01.12.2026 §5.2): read-only, the values in force, compared with
 * what the planned work needs.
 *
 * What it reads, with Moodle's DML and nothing else: the server's runtime settings and status counters it is allowed to
 * read without extra privileges (MariaDB/MySQL information_schema.GLOBAL_VARIABLES / GLOBAL_STATUS, PostgreSQL
 * pg_settings, pg_stat_activity), and the size of this Moodle's own tables (information_schema.TABLES of the current
 * schema / pg_total_relation_size of the current schema's relations, by the site's table prefix). No SET, no DDL, no
 * server change, no other schema; a value it cannot read is "unknown", never assumed. A finding is a hint, never a
 * block: nothing is started, stopped or tuned because of it (#177 stays apart: no lock graph, no benchmark).
 *
 * Findings: status ok, warn, unknown or na (not applicable to this backend), with the value in force, the value
 * needed or recommended, the unit, how it was derived and what an operator can do. The CLARA profile of 29.11.2026
 * (8 GiB pool, 16 GiB maximum, 4 GiB auto minimum) is a reference only, not a minimum that fits every site.
 *
 * Kept for TTL seconds in the plugin's config (facts only, no secrets, no paths); refresh() reads again.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class db_readiness {
    /** @var int Seconds the facts are kept. */
    public const TTL = 300;

    /** @var string Config key of the kept facts. */
    protected const KEPT = 'dbreadiness_facts';

    /** @var string[] MariaDB/MySQL variables read (#182 AK01). */
    public const MARIADB_VARIABLES = ['innodb_buffer_pool_size', 'innodb_buffer_pool_size_max',
        'innodb_buffer_pool_size_auto_min', 'innodb_log_file_size', 'max_connections', 'innodb_lock_wait_timeout',
        'innodb_flush_log_at_trx_commit', 'performance_schema', 'thread_handling', 'version'];

    /** @var string[] MariaDB/MySQL status counters read (#182 AK05): one snapshot, no rate claimed from it. */
    public const MARIADB_STATUS = ['threads_connected', 'max_used_connections', 'innodb_buffer_pool_reads',
        'innodb_buffer_pool_read_requests', 'innodb_log_waits', 'innodb_row_lock_waits', 'aborted_connects'];

    /** @var string[] PostgreSQL settings read. */
    public const POSTGRES_SETTINGS = ['shared_buffers', 'max_connections', 'effective_cache_size', 'server_version'];

    /** @var array<string, string> Table groups by name after the prefix (#182 AK03). */
    public const GROUPS = ['local_catquizlab_' => 'lab', 'local_catquiz_' => 'engine', 'question_attempt' => 'quba',
        'question_usages' => 'quba', 'adaptivequiz' => 'host'];

    /** @var float Buffer pool or shared buffers below this share of the site's data and indexes: a warning. */
    public const COVERAGE_WARN = 0.25;

    /** @var int Connections kept free beyond the workers: cron, the interface, other clients. */
    public const RESERVE = 20;

    /**
     * The facts, kept for TTL seconds.
     *
     * @param bool $refresh Read again now.
     * @return array
     */
    public static function facts(bool $refresh = false): array {
        $kept = json_decode((string) get_config('local_catquizlab', self::KEPT), true);
        if (!$refresh && is_array($kept) && (int) ($kept['time'] ?? 0) > time() - self::TTL) {
            return $kept;
        }
        $facts = static::read();
        set_config(self::KEPT, json_encode($facts), 'local_catquizlab');

        return $facts;
    }

    /**
     * Read the facts now: backend, version, settings, counters, sizes. Each read on its own: one that fails (no right,
     * a remote server that says nothing) leaves its values unknown and the others stand.
     *
     * @return array{time: int, family: string, version: string, variables: array, status: array, sizes: array,
     *     errors: string[]}
     */
    public static function read(): array {
        global $DB;

        $family = $DB->get_dbfamily();
        $facts = ['time' => time(), 'family' => $family, 'version' => '', 'variables' => [], 'status' => [],
            'sizes' => ['total' => null, 'groups' => [], 'rows' => []], 'errors' => []];
        $info = $DB->get_server_info();
        $facts['version'] = (string) ($info['version'] ?? '');
        $prefix = $DB->get_prefix();
        if ($family === 'mysql') {
            $facts['variables'] = static::pairs(
                'SELECT LOWER(VARIABLE_NAME) AS name, VARIABLE_VALUE AS value FROM information_schema.GLOBAL_VARIABLES '
                    . 'WHERE LOWER(VARIABLE_NAME) ',
                self::MARIADB_VARIABLES,
                $facts['errors'],
                'variables'
            );
            $facts['status'] = static::pairs(
                'SELECT LOWER(VARIABLE_NAME) AS name, VARIABLE_VALUE AS value FROM information_schema.GLOBAL_STATUS '
                    . 'WHERE LOWER(VARIABLE_NAME) ',
                self::MARIADB_STATUS,
                $facts['errors'],
                'status'
            );
            $facts['sizes'] = static::sizes(
                "SELECT TABLE_NAME AS name, COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0) AS bytes,
                        COALESCE(TABLE_ROWS, 0) AS nrows, ENGINE AS engine
                   FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND LEFT(TABLE_NAME, :len) = :prefix",
                $prefix,
                $facts['errors']
            );
        } else if ($family === 'postgres') {
            $facts['variables'] = static::pairs(
                "SELECT name, CASE WHEN unit = '8kB' THEN (setting::bigint * 8192)::text
                                   WHEN unit = 'kB' THEN (setting::bigint * 1024)::text ELSE setting END AS value
                   FROM pg_settings WHERE name ",
                self::POSTGRES_SETTINGS,
                $facts['errors'],
                'variables'
            );
            try {
                $facts['status']['connections'] = (int) $DB->get_field_sql(
                    'SELECT COUNT(1) FROM pg_stat_activity WHERE datname = current_database()'
                );
            } catch (\dml_exception $e) {
                $facts['errors'][] = 'status';
            }
            $facts['sizes'] = static::sizes(
                "SELECT c.relname AS name, pg_total_relation_size(c.oid) AS bytes, GREATEST(c.reltuples, 0)::bigint AS nrows,
                        'heap' AS engine
                   FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                  WHERE n.nspname = current_schema() AND c.relkind = 'r' AND LEFT(c.relname, :len) = :prefix",
                $prefix,
                $facts['errors']
            );
        }

        return $facts;
    }

    /**
     * Name/value pairs of a fixed list, in one query.
     *
     * @param string $sql The query, up to "name " (the IN list follows).
     * @param string[] $names The names.
     * @param string[] $errors Where a failure is said.
     * @param string $what Which read, for $errors.
     * @return array<string, string>
     */
    protected static function pairs(string $sql, array $names, array &$errors, string $what): array {
        global $DB;

        try {
            [$insql, $params] = $DB->get_in_or_equal($names, SQL_PARAMS_NAMED, 'rn');
            $out = [];
            foreach ($DB->get_records_sql($sql . $insql, $params) as $row) {
                $out[strtolower((string) $row->name)] = (string) $row->value;
            }

            return $out;
        } catch (\dml_exception $e) {
            $errors[] = $what;

            return [];
        }
    }

    /**
     * The site's tables by group: bytes (data and indexes) and the server's row estimate. One query, bounded by the
     * number of tables; no table is scanned.
     *
     * @param string $sql The query (:len, :prefix).
     * @param string $prefix The site's table prefix.
     * @param string[] $errors Where a failure is said.
     * @return array{total: ?int, groups: array<string, int>, rows: array<string, array{bytes: int, rows: int}>,
     *     noninnodb: int}
     */
    protected static function sizes(string $sql, string $prefix, array &$errors): array {
        global $DB;

        $out = ['total' => null, 'groups' => [], 'rows' => [], 'noninnodb' => 0];
        try {
            $rows = $DB->get_records_sql($sql, ['len' => \core_text::strlen($prefix), 'prefix' => $prefix]);
        } catch (\dml_exception $e) {
            $errors[] = 'sizes';

            return $out;
        }
        $total = 0;
        foreach ($rows as $row) {
            $name = \core_text::substr((string) $row->name, \core_text::strlen($prefix));
            $bytes = (int) $row->bytes;
            $total += $bytes;
            foreach (self::GROUPS as $start => $group) {
                if (str_starts_with($name, $start)) {
                    $out['groups'][$group] = ($out['groups'][$group] ?? 0) + $bytes;
                    break;
                }
            }
            if (in_array($name, ['question_attempts', 'question_attempt_steps', 'question_attempt_step_data'], true)) {
                $out['rows'][$name] = ['bytes' => $bytes, 'rows' => (int) $row->nrows];
            }
            if ($row->engine !== null && !in_array(strtolower((string) $row->engine), ['innodb', 'heap'], true)) {
                $out['noninnodb']++;
            }
        }
        $out['total'] = $total;

        return $out;
    }

    /**
     * What the planned work needs from the database: answers and bytes, from the runs' design and the bytes per answer
     * this site has stored so far. Bounded: one aggregate over the lab's sittings, no question engine table scanned.
     *
     * @param int $answers Answers the planned sittings will give at most (their pools or maxima), not yet given.
     * @param int $sittings The planned sittings not yet collected.
     * @param array $facts As facts().
     * @return array{answers: int, sittings: int, perquba: ?float, pertrace: ?float, bytes: ?int, basis: string}
     */
    public static function need(int $answers, int $sittings, array $facts): array {
        global $DB;

        // The question engine's bytes per answer: its three tables' size over their row estimates (one question
        // attempt and about two steps with their data per answer). An estimate, said as one.
        $rows = $facts['sizes']['rows'] ?? [];
        $perquba = null;
        if (!empty($rows['question_attempts']['rows'])) {
            $perquba = 0.0;
            foreach (['question_attempts' => 1, 'question_attempt_steps' => 2, 'question_attempt_step_data' => 2] as $t => $k) {
                $r = $rows[$t] ?? null;
                if ($r !== null && (int) $r['rows'] > 0) {
                    $perquba += $k * (int) $r['bytes'] / (int) $r['rows'];
                }
            }
        }
        // The lab's own trace bytes per answer, from what it collected.
        $trace = $DB->get_record_sql(
            "SELECT SUM(COALESCE(tracebytes, 0)) AS bytes, COUNT(1) AS n FROM {local_catquizlab_attempt}
              WHERE status IN (:collected, :validated) AND tracebytes > 0",
            ['collected' => attempt_scheduler::STATUS_COLLECTED, 'validated' => attempt_scheduler::STATUS_VALIDATED]
        );
        $pertrace = null;
        if ((int) ($trace->n ?? 0) > 0) {
            // Per sitting: the lab stores one trace per sitting.
            $pertrace = (float) $trace->bytes / (int) $trace->n;
        }
        $bytes = $perquba === null ? null : (int) round($answers * $perquba + $sittings * ($pertrace ?? 0.0));

        return ['answers' => $answers, 'sittings' => $sittings, 'perquba' => $perquba, 'pertrace' => $pertrace,
            'bytes' => $bytes, 'basis' => $perquba === null ? 'none' : ($pertrace === null ? 'quba-only' : 'estimate')];
    }

    /**
     * The plan of an experiment or a run: the configured worker slots, the sittings not yet collected and the answers
     * they give at most (each run's maximum, else its pool). One grouped read of the sittings; per run its design.
     *
     * @param int $experimentid The experiment (0: use $runid).
     * @param int $runid The run (with $experimentid 0).
     * @return array{workers: int, sittings: int, answers: int}
     */
    public static function plan(int $experimentid, int $runid = 0): array {
        global $DB;

        [$where, $params] = $experimentid > 0 ? ['r.experimentid = :id', ['id' => $experimentid]]
            : ['r.id = :id', ['id' => $runid]];
        $rows = $DB->get_records_sql(
            "SELECT r.id, COUNT(a.id) AS n
               FROM {local_catquizlab_run} r
               JOIN {local_catquizlab_attempt} a ON a.runid = r.id
              WHERE {$where} AND a.status NOT IN (:collected, :validated, :cancelled)
           GROUP BY r.id",
            $params + ['collected' => attempt_scheduler::STATUS_COLLECTED, 'validated' => attempt_scheduler::STATUS_VALIDATED,
                'cancelled' => attempt_scheduler::STATUS_CANCELLED]
        );
        $sittings = 0;
        $answers = 0;
        foreach ($rows as $row) {
            $n = (int) $row->n;
            $max = results_query::run_maxitems((int) $row->id);
            if ($max <= 0) {
                $max = $DB->count_records('local_catquizlab_item', ['runid' => (int) $row->id]);
            }
            $sittings += $n;
            $answers += $n * max(0, $max);
        }

        return ['workers' => worker_capacity::configured(), 'sittings' => $sittings, 'answers' => $answers];
    }

    /**
     * The findings for the facts and the plan.
     *
     * @param array $facts As facts().
     * @param array $plan The planned worker slots (workers), answers and sittings.
     * @param array $need As need(), or [] when not asked.
     * @return array<int, array{key: string, status: string, value: ?string, wanted: ?string, unit: string,
     *     derivation: string, advice: string}>
     */
    public static function evaluate(array $facts, array $plan, array $need = []): array {
        $out = [];
        $v = $facts['variables'] ?? [];
        $s = $facts['status'] ?? [];
        $add = static function (string $key, string $status, $value, $wanted, string $unit, array $a = []) use (&$out): void {
            $out[] = ['key' => $key, 'status' => $status, 'value' => $value === null ? null : (string) $value,
                'wanted' => $wanted === null ? null : (string) $wanted, 'unit' => $unit, 'a' => $a];
        };
        $data = $facts['sizes']['total'] ?? null;
        $workers = max(0, (int) ($plan['workers'] ?? 0));
        if (($facts['family'] ?? '') === 'mysql') {
            $pool = isset($v['innodb_buffer_pool_size']) ? (int) $v['innodb_buffer_pool_size'] : null;
            if ($pool === null || $data === null || $data <= 0) {
                $add('coverage', 'unknown', $pool, null, 'bytes');
            } else {
                $share = $pool / $data;
                $add(
                    'coverage',
                    $share < self::COVERAGE_WARN ? 'warn' : 'ok',
                    $pool,
                    (int) ceil($data * self::COVERAGE_WARN),
                    'bytes',
                    ['share' => round(100 * $share, 1), 'data' => $data]
                );
            }
            $max = isset($v['innodb_buffer_pool_size_max']) ? (int) $v['innodb_buffer_pool_size_max'] : null;
            $min = isset($v['innodb_buffer_pool_size_auto_min']) ? (int) $v['innodb_buffer_pool_size_auto_min'] : null;
            if ($max === null && $min === null) {
                // Not this server's variables (MySQL, an older MariaDB): nothing to check, nothing asked of it.
                $add('poolrelation', 'na', null, null, 'bytes');
            } else if ($pool !== null && $max !== null && $max > 0 && $pool > $max) {
                $add('poolrelation', 'warn', $pool, $max, 'bytes', ['rule' => 'currentabovemax']);
            } else if ($min !== null && $min === 0) {
                // What 0 means depends on the server version: not judged here.
                $add('poolrelation', 'unknown', 0, null, 'bytes', ['rule' => 'autominzero']);
            } else if ($min !== null && $max !== null && $max > 0 && $min >= $max) {
                $add('poolrelation', 'warn', $min, $max, 'bytes', ['rule' => 'autominatmax']);
            } else if ($min !== null && $pool !== null && $min > $pool) {
                $add('poolrelation', 'warn', $min, $pool, 'bytes', ['rule' => 'autominabovecurrent']);
            } else {
                $add('poolrelation', 'ok', $pool, null, 'bytes', ['rule' => 'ordered']);
            }
            $flush = $v['innodb_flush_log_at_trx_commit'] ?? null;
            $add('durability', $flush === null ? 'unknown' : ($flush === '1' ? 'ok' : 'warn'), $flush, '1', '');
            $add(
                'lockwait',
                isset($v['innodb_lock_wait_timeout']) ? 'ok' : 'unknown',
                $v['innodb_lock_wait_timeout'] ?? null,
                null,
                's'
            );
            $add('perfschema', isset($v['performance_schema']) ? 'ok' : 'unknown', $v['performance_schema'] ?? null, null, '');
            $add('threads', isset($v['thread_handling']) ? 'ok' : 'unknown', $v['thread_handling'] ?? null, null, '');
            $add('redo', isset($v['innodb_log_file_size']) ? ((int) ($s['innodb_log_waits'] ?? 0) > 0 ? 'warn' : 'ok')
                : 'unknown', $v['innodb_log_file_size'] ?? null, null, 'bytes', ['logwaits' => $s['innodb_log_waits'] ?? null]);
            $maxconn = isset($v['max_connections']) ? (int) $v['max_connections'] : null;
            $used = isset($s['max_used_connections']) ? (int) $s['max_used_connections'] : null;
            // Short of the planned slots and the reserve, or the limit already reached since the server started.
            $rule = $maxconn === null ? null : ($workers + self::RESERVE > $maxconn ? 'short'
                : ($used !== null && $used >= $maxconn ? 'reached' : null));
            $add(
                'connections',
                $maxconn === null ? 'unknown' : ($rule === null ? 'ok' : 'warn'),
                $maxconn,
                $workers + self::RESERVE,
                '',
                ['workers' => $workers, 'used' => $used,
                'now' => $s['threads_connected'] ?? null] + ($rule === null ? [] : ['rule' => $rule])
            );
            $add('noninnodb', ($facts['sizes']['noninnodb'] ?? 0) > 0 ? 'warn' : 'ok', $facts['sizes']['noninnodb'] ?? 0, 0, '');
        } else if (($facts['family'] ?? '') === 'postgres') {
            $buffers = isset($v['shared_buffers']) ? (int) $v['shared_buffers'] : null;
            if ($buffers === null || $data === null || $data <= 0) {
                $add('coverage', 'unknown', $buffers, null, 'bytes');
            } else {
                $share = $buffers / $data;
                $add(
                    'coverage',
                    $share < self::COVERAGE_WARN ? 'warn' : 'ok',
                    $buffers,
                    (int) ceil($data * self::COVERAGE_WARN),
                    'bytes',
                    ['share' => round(100 * $share, 1), 'data' => $data]
                );
            }
            foreach (['poolrelation', 'durability', 'redo', 'noninnodb'] as $key) {
                $add($key, 'na', null, null, '');
            }
            $maxconn = isset($v['max_connections']) ? (int) $v['max_connections'] : null;
            $short = $maxconn !== null && $workers + self::RESERVE > $maxconn;
            $add(
                'connections',
                $maxconn === null ? 'unknown' : ($short ? 'warn' : 'ok'),
                $maxconn,
                $workers + self::RESERVE,
                '',
                ['workers' => $workers, 'used' => '?', 'now' => $s['connections'] ?? null] + ($short ? ['rule' => 'short'] : [])
            );
        } else {
            $add('backend', 'na', $facts['family'] ?? '', null, '');
        }
        if ($need !== []) {
            $add(
                'growth',
                $need['bytes'] === null ? 'unknown' : 'ok',
                $need['bytes'],
                null,
                'bytes',
                ['answers' => $need['answers'], 'perquba' => $need['perquba'] === null ? null : round($need['perquba'])]
            );
        }
        foreach ($out as $i => $f) {
            $id = 'dbready:' . $f['key'] . '_' . $f['status'] . (isset($f['a']['rule']) ? '_' . $f['a']['rule'] : '');
            $out[$i]['text'] = get_string($id, 'local_catquizlab', (object) ($f['a'] + [
                'value' => static::human($f['value'], $f['unit']), 'wanted' => static::human($f['wanted'], $f['unit']),
                'version' => $facts['version'] ?? '']));
        }

        return $out;
    }

    /**
     * The worst status of the findings: warn before unknown before ok; na alone is na.
     *
     * @param array $findings As evaluate().
     * @return string
     */
    public static function overall(array $findings): string {
        $statuses = array_column($findings, 'status');
        foreach (['warn', 'unknown', 'ok'] as $status) {
            if (in_array($status, $statuses, true)) {
                return $status;
            }
        }

        return 'na';
    }

    /**
     * A value for people: bytes in MiB/GiB.
     *
     * @param string|null $value The value.
     * @param string $unit Its unit.
     * @return string
     */
    public static function human(?string $value, string $unit): string {
        if ($value === null || $value === '') {
            return '?';
        }
        if ($unit === 'bytes' && is_numeric($value)) {
            $bytes = (float) $value;

            return $bytes >= 1073741824 ? round($bytes / 1073741824, 2) . ' GiB' : round($bytes / 1048576, 1) . ' MiB';
        }

        return $value . ($unit !== '' ? ' ' . $unit : '');
    }
}
