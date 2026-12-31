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
 * Database readiness for an experiment (#182, order of 01.12.2026 §5.2, R2-P1-1): read-only, the values in force,
 * compared with what the planned work needs — and never an all-clear on data it does not have.
 *
 * What it reads, with Moodle's DML and nothing else, as the site's own database user (no PROCESS, no SUPER, no extra
 * grant):
 * - MariaDB and MySQL: SHOW GLOBAL VARIABLES and SHOW GLOBAL STATUS for a fixed list of names (both servers, any
 *   version; information_schema.GLOBAL_VARIABLES is MariaDB's and not MySQL 8's), information_schema.TABLES of the
 *   current schema for sizes (data and indexes apart, the server's estimates).
 * - PostgreSQL: pg_settings, pg_stat_activity of the current database, pg_database_size(), and per relation of the
 *   current schema pg_relation_size() / pg_indexes_size().
 * No SET, no DDL, no server change, no other schema. Each read on its own: a read refused (rights) or failing leaves its
 * values unknown — said as denied or failed — and the others stand; a variable the server does not have in this version
 * is "absent", never 0.
 *
 * Findings: ok, warn, unknown or na (not applicable to this backend or version), with the value in force, the value
 * wanted or recommended, the unit, how it was derived and what an operator can do. Unknown wins over ok whenever a value
 * a statement needs is missing. Nothing is blocked because of a finding, nothing tuned.
 *
 * Kept for TTL seconds in the plugin's config (facts only — numbers and names, no secrets, no paths): the one write this
 * class makes, and only facts() makes it; read(), evaluate(), plan() and need() write nothing. The snapshot before is
 * kept beside it, so that counters can be compared as deltas over the time between two snapshots — a single snapshot
 * gives counts since the server started, never a rate.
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

    /** @var int A snapshot this many seconds old or older is kept as the one before (counter deltas). */
    protected const DELTA_MIN = 10;

    /** @var int A snapshot before older than this gives no delta (the server may have restarted since). */
    protected const DELTA_MAX = 86400;

    /** @var string[] MariaDB/MySQL variables read (#182 AK01). */
    public const MARIADB_VARIABLES = ['innodb_buffer_pool_size', 'innodb_buffer_pool_size_max',
        'innodb_buffer_pool_size_auto_min', 'innodb_log_file_size', 'max_connections', 'innodb_lock_wait_timeout',
        'innodb_flush_log_at_trx_commit', 'performance_schema', 'thread_handling', 'version'];

    /** @var string[] MariaDB/MySQL status counters read (#182 AK05). */
    public const MARIADB_STATUS = ['threads_connected', 'max_used_connections', 'innodb_buffer_pool_reads',
        'innodb_buffer_pool_read_requests', 'innodb_log_waits', 'innodb_row_lock_waits', 'aborted_connects', 'uptime',
        'uptime_since_flush_status'];

    /** @var string[] Counters compared as deltas between two snapshots. */
    public const DELTAS = ['innodb_log_waits', 'innodb_row_lock_waits', 'innodb_buffer_pool_reads',
        'innodb_buffer_pool_read_requests', 'aborted_connects'];

    /**
     * @var string[] The tables an answer writes to, read for the bytes per answer (#182 AK04): the question engine's
     *     three, and the CAT engine's progress events where the engine keeps them (local_catquiz #177).
     */
    public const ANSWER_TABLES = ['question_attempts', 'question_attempt_steps', 'question_attempt_step_data',
        'local_catquiz_progress_steps'];

    /** @var string[] PostgreSQL settings read. */
    public const POSTGRES_SETTINGS = ['shared_buffers', 'max_connections', 'effective_cache_size', 'server_version',
        'max_wal_size'];

    /**
     * @var array<string, string> MariaDB versions from which innodb_buffer_pool_size_max and _auto_min exist, by
     *     release line (#182 AK02); older lines of these series and other servers do not have them.
     */
    public const POOL_LIMIT_VERSIONS = ['10.11' => '10.11.12', '11.4' => '11.4.6', '11.8' => '11.8.2'];

    /** @var array<string, string> Table groups by name after the prefix (#182 AK03). */
    public const GROUPS = ['local_catquizlab_' => 'lab', 'local_catquiz_' => 'engine', 'question_attempt' => 'quba',
        'question_usages' => 'quba', 'adaptivequiz' => 'host'];

    /** @var float Default share of the site's data and indexes below which the pool warns (configurable). */
    public const COVERAGE_WARN = 0.25;

    /** @var int Default connections kept free beyond the worker slots: cron, the interface, other clients. */
    public const RESERVE = 20;

    /** @var float Share added for indexes, free space and growth beyond the estimated rows. */
    public const DISK_RESERVE = 0.2;

    /**
     * The share of the site's data the buffer pool should cover before it is said to be enough (setting
     * dbreadiness_coverage, percent; default 25). A reference of this site's operator, not a universal minimum.
     *
     * @return float
     */
    public static function coverage_threshold(): float {
        $set = get_config('local_catquizlab', 'dbreadiness_coverage');

        return is_numeric($set) && (float) $set > 0 ? min(1.0, (float) $set / 100) : self::COVERAGE_WARN;
    }

    /**
     * Connections kept free beyond the worker slots (setting dbreadiness_reserve; default 20): a conservative model.
     *
     * @return int
     */
    public static function reserve(): int {
        $set = get_config('local_catquizlab', 'dbreadiness_reserve');

        return is_numeric($set) && (int) $set >= 0 ? (int) $set : self::RESERVE;
    }

    /**
     * This site's reference profile for the buffer pool (setting dbreadiness_profile): "pool/max/auto_min" in GiB, a
     * part left empty or "-" not compared; null when none is set or it cannot be read.
     *
     * @return array{pool: ?int, max: ?int, automin: ?int}|null Bytes.
     */
    public static function profile(): ?array {
        return self::parse_profile(trim((string) get_config('local_catquizlab', 'dbreadiness_profile')));
    }

    /**
     * Read a reference profile as it is written in the setting.
     *
     * @param string $set "pool/max/auto_min" in GiB.
     * @return array{pool: ?int, max: ?int, automin: ?int}|null Bytes; null when it cannot be read.
     */
    public static function parse_profile(string $set): ?array {
        if ($set === '') {
            return null;
        }
        $parts = array_map('trim', explode('/', $set));
        if (count($parts) !== 3) {
            return null;
        }
        $out = [];
        foreach (['pool', 'max', 'automin'] as $i => $key) {
            if ($parts[$i] === '' || $parts[$i] === '-') {
                $out[$key] = null;
            } else if (is_numeric($parts[$i]) && (float) $parts[$i] >= 0) {
                $out[$key] = (int) round((float) $parts[$i] * 1024 * 1024 * 1024);
            } else {
                return null;
            }
        }

        return $out;
    }

    /**
     * The facts, kept for TTL seconds (the one write of this class: the plugin's config).
     *
     * A request that only reads stores nothing (#199 DoD03): it is given the kept reading whatever its age, marked with
     * 'stale' when it is older than TTL, and without a kept one reads for itself. New values are stored by a task, a CLI
     * script or the operator's own "read again" (POST).
     *
     * @param bool $refresh Read again now.
     * @return array<mixed>
     */
    public static function facts(bool $refresh = false): array {
        $kept = json_decode((string) get_config('local_catquizlab', self::KEPT), true);
        if (!$refresh && is_array($kept) && (int) ($kept['time'] ?? 0) > time() - self::TTL) {
            return ['stale' => false] + $kept;
        }
        if (request_mode::read_only()) {
            return is_array($kept) && $kept !== [] ? ['stale' => true] + $kept : ['stale' => false] + static::read();
        }
        $facts = static::read();
        // The snapshot before, for deltas: the kept one, or the one it kept, whichever is at least DELTA_MIN old.
        if (is_array($kept)) {
            $previous = (int) ($kept['time'] ?? 0) <= $facts['time'] - self::DELTA_MIN ? $kept : ($kept['previous'] ?? null);
            if (is_array($previous) && (int) ($previous['time'] ?? 0) >= $facts['time'] - self::DELTA_MAX) {
                $facts['previous'] = ['time' => (int) $previous['time'], 'status' => (array) ($previous['status'] ?? []),
                    'bootepoch' => $previous['bootepoch'] ?? null, 'version' => (string) ($previous['version'] ?? ''),
                    'family' => (string) ($previous['family'] ?? '')];
            }
        }
        kept_state::put(self::KEPT, (string) json_encode($facts));

        return ['stale' => false] + $facts;
    }

    /** @var int Seconds two readings of a server's start may differ and still be the same start. */
    public const EPOCH_TOLERANCE = 120;

    /**
     * Whether the snapshot before is of the same run of the same server as these facts (#182 AK05, re-audit 05.12.2026).
     *
     * @param mixed[] $facts facts() with 'previous'.
     * @return bool
     */
    public static function comparable(array $facts): bool {
        $previous = $facts['previous'] ?? null;
        if (!is_array($previous)) {
            return false;
        }
        $now = $facts['bootepoch'] ?? null;
        $before = $previous['bootepoch'] ?? null;
        if ($now === null || $before === null || !is_numeric($now) || !is_numeric($before)) {
            return false;
        }
        if (
            ($previous['family'] ?? $facts['family'] ?? '') !== ($facts['family'] ?? '')
                || ($previous['version'] ?? $facts['version'] ?? '') !== ($facts['version'] ?? '')
        ) {
            return false;
        }

        if (abs((int) $now - (int) $before) > self::EPOCH_TOLERANCE) {
            return false;
        }

        // The same counter base too (re-audit 08.12.2026): PostgreSQL's stats_reset, MariaDB's FLUSH STATUS. A reset
        // between the two snapshots starts the counters again without a restart.
        $base = self::counter_base($facts);
        $basebefore = self::counter_base($previous);

        return $base !== null && $basebefore !== null && abs($base - $basebefore) <= self::EPOCH_TOLERANCE;
    }

    /**
     * When the counters of a snapshot started, as far as the server says: PostgreSQL's last stats_reset, MariaDB's
     * time of the last FLUSH STATUS (from Uptime_since_flush_status), else the server's start.
     *
     * @param mixed[] $facts A snapshot (facts() or its 'previous').
     * @return int|null An epoch (whole seconds, within EPOCH_TOLERANCE of another reading of the same base); null when not
     *     known.
     */
    public static function counter_base(array $facts): ?int {
        $status = (array) ($facts['status'] ?? []);
        if (is_numeric($status['statsreset'] ?? null)) {
            return (int) $status['statsreset'];
        }
        if (is_numeric($status['uptime_since_flush_status'] ?? null) && isset($facts['time'])) {
            return (int) $facts['time'] - (int) $status['uptime_since_flush_status'];
        }
        $boot = $facts['bootepoch'] ?? null;

        return is_numeric($boot) ? (int) $boot : null;
    }

    /**
     * Read the facts now. Writes nothing.
     *
     * @return array{time: int, family: string, vendor: string, version: string, variables: array<mixed>, absent: string[],
     *     status: array<mixed>, sizes: array<mixed>, traces: array<mixed>, errors: array<string, string>, bootepoch?: int}
     */
    public static function read(): array {
        global $DB;

        $family = $DB->get_dbfamily();
        /** @var array<string, string> $errors */
        $errors = [];
        $facts = ['time' => time(), 'family' => $family, 'vendor' => '', 'version' => '', 'variables' => [], 'absent' => [],
            'status' => [], 'sizes' => static::nosizes(), 'traces' => ['bytes' => null, 'sittings' => 0], 'errors' => $errors];
        try {
            $facts['vendor'] = (string) $DB->get_dbvendor();
            $info = $DB->get_server_info();
            $facts['version'] = (string) ($info['version'] ?? '');
        } catch (\Throwable $e) {
            $facts['errors']['version'] = 'failed';
        }
        $prefix = $DB->get_prefix();
        if ($family === 'mysql') {
            // Which server: the driver's vendor, or the version string (MariaDB says so in it).
            if (
                $facts['vendor'] !== 'mariadb' && stripos($facts['version'], 'mariadb') !== false
            ) {
                $facts['vendor'] = 'mariadb';
            }
            $facts['variables'] = static::show('SHOW GLOBAL VARIABLES', self::MARIADB_VARIABLES, $facts['errors'], 'variables');
            if (stripos((string) ($facts['variables']['version'] ?? ''), 'mariadb') !== false) {
                $facts['vendor'] = 'mariadb';
            } else if ($facts['vendor'] !== 'mariadb') {
                $facts['vendor'] = 'mysql';
            }
            if (($facts['variables']['version'] ?? '') !== '') {
                $facts['version'] = (string) $facts['variables']['version'];
            }
            $facts['status'] = static::show('SHOW GLOBAL STATUS', self::MARIADB_STATUS, $facts['errors'], 'status');
            // When this server run began (#182 AK05, re-audit 05.12.2026): its counters count from there.
            if (isset($facts['status']['uptime']) && is_numeric($facts['status']['uptime'])) {
                $facts['bootepoch'] = $facts['time'] - (int) $facts['status']['uptime'];
            }
            if (!isset($facts['errors']['variables'])) {
                $facts['absent'] = array_values(array_diff(self::MARIADB_VARIABLES, array_keys($facts['variables'])));
            }
            $facts['sizes'] = static::sizes(
                "SELECT TABLE_NAME AS name, COALESCE(DATA_LENGTH, 0) AS databytes, COALESCE(INDEX_LENGTH, 0) AS indexbytes,
                        COALESCE(TABLE_ROWS, 0) AS nrows, ENGINE AS engine
                   FROM information_schema.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'",
                $prefix,
                $facts['errors']
            );
        } else if ($family === 'postgres') {
            $facts['vendor'] = 'postgres';
            $facts['variables'] = static::pairs(
                "SELECT name, CASE WHEN unit = '8kB' THEN (setting::bigint * 8192)::text
                                   WHEN unit = 'kB' THEN (setting::bigint * 1024)::text ELSE setting END AS value
                   FROM pg_settings WHERE name ",
                self::POSTGRES_SETTINGS,
                $facts['errors'],
                'variables'
            );
            if (!isset($facts['errors']['variables'])) {
                $facts['absent'] = array_values(array_diff(self::POSTGRES_SETTINGS, array_keys($facts['variables'])));
            }
            try {
                $facts['status']['connections'] = (int) $DB->get_field_sql(
                    'SELECT COUNT(1) FROM pg_stat_activity WHERE datname = current_database()'
                );
                $facts['status']['databasebytes'] = (int) $DB->get_field_sql('SELECT pg_database_size(current_database())');
                // When this server run began, and with it its counters (#182 AK05, re-audit 05.12.2026).
                $start = (int) $DB->get_field_sql('SELECT FLOOR(EXTRACT(EPOCH FROM pg_postmaster_start_time()))');
                if ($start > 0) {
                    $facts['bootepoch'] = $start;
                    $facts['status']['uptime'] = max(0, $facts['time'] - $start);
                }
            } catch (\dml_exception $e) {
                $facts['errors']['status'] = static::why($e);
            }
            // Checkpoint pressure (#182 AK05, re-audit 05.12.2026): checkpoints the server had to request because the WAL
            // filled up, beside those of its timer — PostgreSQL 17 keeps them in pg_stat_checkpointer, before in
            // pg_stat_bgwriter. A counter, judged only as a delta between two snapshots (evaluate()); not readable:
            // unknown, never fine. Readable for every role (no pg_monitor needed). The view by the server's version, as the
            // connection reports it (no query): a failed first try cost PostgreSQL 16 a query beyond the budget (2026120900,
            // #182 DoD03, readiness adapters on Moodle 5.3: 9 queries for 8). The other view stays the fallback.
            $major = (int) ($DB->get_server_info()['version'] ?? 0);
            $views = [
                "SELECT num_requested AS requested, num_timed AS timed,
                        FLOOR(EXTRACT(EPOCH FROM stats_reset)) AS statsreset FROM pg_stat_checkpointer",
                "SELECT checkpoints_req AS requested, checkpoints_timed AS timed,
                        FLOOR(EXTRACT(EPOCH FROM stats_reset)) AS statsreset FROM pg_stat_bgwriter",
            ];
            if ($major > 0 && $major < 17) {
                $views = array_reverse($views);
            }
            foreach ($views as $sql) {
                try {
                    $row = $DB->get_record_sql($sql);
                    if ($row) {
                        $facts['status']['checkpoints_req'] = (int) $row->requested;
                        $facts['status']['checkpoints_timed'] = (int) $row->timed;
                        // When these counters were last reset (re-audit 08.12.2026): a reset without a restart starts them
                        // again from 0; two snapshots across it are not a delta.
                        if (is_numeric($row->statsreset ?? null)) {
                            $facts['status']['statsreset'] = (int) $row->statsreset;
                        }
                        break;
                    }
                } catch (\dml_exception $e) {
                    $facts['errors']['checkpoints'] = static::why($e);
                }
            }
            if (isset($facts['status']['checkpoints_req'])) {
                unset($facts['errors']['checkpoints']);
            }
            $facts['sizes'] = static::sizes(
                "SELECT c.relname AS name, pg_table_size(c.oid) AS databytes, pg_indexes_size(c.oid) AS indexbytes,
                        GREATEST(c.reltuples, 0)::bigint AS nrows, 'heap' AS engine
                   FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                  WHERE n.nspname = current_schema() AND c.relkind = 'r'",
                $prefix,
                $facts['errors']
            );
        }
        // The lab's own traces: bytes per collected sitting (one aggregate, kept with the facts — not per page view).
        try {
            $trace = $DB->get_record_sql(
                "SELECT SUM(COALESCE(tracebytes, 0)) AS bytes, COUNT(1) AS n FROM {local_catquizlab_attempt}
                  WHERE status IN (:collected, :validated) AND tracebytes > 0",
                ['collected' => attempt_scheduler::STATUS_COLLECTED, 'validated' => attempt_scheduler::STATUS_VALIDATED],
                MUST_EXIST
            );
            $facts['traces'] = ['bytes' => (int) ($trace->n ?? 0) > 0 ? (int) $trace->bytes : null,
                'sittings' => (int) ($trace->n ?? 0)];
        } catch (\dml_exception $e) {
            $facts['errors']['traces'] = static::why($e);
        }

        return $facts;
    }

    /**
     * Why a read failed: refused for want of rights, or failed otherwise.
     *
     * @param \Throwable $e The error.
     * @return string denied or failed.
     */
    protected static function why(\Throwable $e): string {
        $text = $e->getMessage() . ' ' . ($e instanceof \moodle_exception ? (string) $e->debuginfo : '');

        return preg_match('/denied|permission|privilege|not allowed/i', $text) ? 'denied' : 'failed';
    }

    /**
     * SHOW GLOBAL VARIABLES/STATUS for a fixed list of names (MariaDB and MySQL alike, no extra rights).
     *
     * @param string $show SHOW GLOBAL VARIABLES or SHOW GLOBAL STATUS.
     * @param string[] $names The names.
     * @param string[] $errors Where a failure is said.
     * @param string $what Which read.
     * @return array<string, string>
     */
    protected static function show(string $show, array $names, array &$errors, string $what): array {
        global $DB;

        try {
            [$insql, $params] = $DB->get_in_or_equal($names, SQL_PARAMS_QM);
            $rows = $DB->get_recordset_sql($show . ' WHERE Variable_name ' . $insql, $params);
            $out = [];
            foreach ($rows as $row) {
                $row = array_values((array) $row);
                $out[strtolower((string) ($row[0] ?? ''))] = (string) ($row[1] ?? '');
            }
            $rows->close();

            return $out;
        } catch (\dml_exception $e) {
            $errors[$what] = static::why($e);

            return [];
        }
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
            $errors[$what] = static::why($e);

            return [];
        }
    }

    /**
     * Sizes not read.
     *
     * @return array<mixed>
     */
    protected static function nosizes(): array {
        return ['total' => null, 'data' => null, 'index' => null, 'schema' => null, 'schemainnodb' => null, 'groups' => [],
            'rows' => [], 'noninnodb' => null, 'tables' => 0, 'innodb' => null, 'innodbdata' => null, 'innodbindex' => null];
    }

    /**
     * The tables of the current schema: this site's (by its prefix) with data and index bytes apart and by group, and
     * the whole schema beside it; the server's row estimates. One query, bounded by the number of tables; no table is
     * scanned.
     *
     * @param string $sql The query (name, databytes, indexbytes, nrows, engine).
     * @param string $prefix The site's table prefix.
     * @param string[] $errors Where a failure is said.
     * @return array<mixed>
     */
    protected static function sizes(string $sql, string $prefix, array &$errors): array {
        global $DB;

        $out = static::nosizes();
        try {
            $rows = $DB->get_records_sql($sql);
        } catch (\dml_exception $e) {
            $errors['sizes'] = static::why($e);

            return $out;
        }
        $out = ['total' => 0, 'data' => 0, 'index' => 0, 'schema' => 0, 'schemainnodb' => 0, 'groups' => [], 'rows' => [],
            'noninnodb' => 0, 'tables' => 0, 'innodb' => 0, 'innodbdata' => 0, 'innodbindex' => 0];
        $length = \core_text::strlen($prefix);
        foreach ($rows as $row) {
            $bytes = (int) $row->databytes + (int) $row->indexbytes;
            $engine = $row->engine === null ? null : strtolower((string) $row->engine);
            $out['schema'] += $bytes;
            $out['schemainnodb'] += in_array($engine, ['innodb', 'heap'], true) ? $bytes : 0;
            // This site's tables: those that start with its prefix (an empty prefix takes the whole schema).
            if ($prefix !== '' && \core_text::substr((string) $row->name, 0, $length) !== $prefix) {
                continue;
            }
            $name = \core_text::substr((string) $row->name, $length);
            $out['tables']++;
            $out['total'] += $bytes;
            $out['data'] += (int) $row->databytes;
            $out['index'] += (int) $row->indexbytes;
            // What the buffer pool can hold of this site: its InnoDB tables only, data and indexes apart (re-audit
            // 03.12.2026 §3.12, #182 AK03); other engines and other schemas' tables are said beside it, not mixed in.
            if (in_array($engine, ['innodb', 'heap'], true)) {
                $out['innodb'] += $bytes;
                $out['innodbdata'] += (int) $row->databytes;
                $out['innodbindex'] += (int) $row->indexbytes;
            }
            foreach (self::GROUPS as $start => $group) {
                if (str_starts_with($name, $start)) {
                    $out['groups'][$group] = ($out['groups'][$group] ?? 0) + $bytes;
                    break;
                }
            }
            if (in_array($name, self::ANSWER_TABLES, true)) {
                $out['rows'][$name] = ['bytes' => $bytes, 'rows' => (int) $row->nrows, 'index' => (int) $row->indexbytes];
            }
            if ($engine === null) {
                // A table whose engine the server does not say (a view, a broken table): not counted as InnoDB.
                $out['noninnodb']++;
            } else if (!in_array($engine, ['innodb', 'heap'], true)) {
                $out['noninnodb']++;
            }
        }

        return $out;
    }

    /**
     * What the planned work adds to the database (#182 AK04): answers and bytes, from the plan and what this site has
     * stored so far. Writes nothing; reads nothing beyond the facts.
     *
     * The bytes per answer, calibrated on this site (re-audit 08.12.2026: no longer one question attempt with an assumed
     * two steps and two data rows): the size (data and indexes) of each table an answer writes to over the question
     * attempts stored — what an answer has cost here, steps and data as many as there really are, the CAT engine's
     * progress events included where it keeps them. Its index part apart (qubaindex). The lab's trace bytes per sitting
     * from what it collected. A range from the plan's least and most remaining answers; a reserve for free space and
     * growth said apart. Without stored answers there is nothing to measure from: unknown; without traces or a table of
     * the question engine: partial.
     *
     * @param int|mixed[] $plan As plan(), or (older callers) the answers at most.
     * @param int $sittings With an int $plan: the sittings.
     * @param mixed[] $facts As facts().
     * @return array{answers: int, answersmin: int, sittings: int, perquba: ?float, perindex: ?float, pertrace: ?float,
     *     quba: ?int, qubaindex: ?int, qubamin: ?int, traces: ?int, reserve: ?int, bytes: ?int, basis: string,
     *     missingbasis: string[]}
     */
    public static function need($plan, int $sittings, array $facts): array {
        if (!is_array($plan)) {
            $plan = ['answers' => (int) $plan, 'answersmin' => (int) $plan, 'sittings' => $sittings];
        }
        $answers = (int) ($plan['answers'] ?? 0);
        $answersmin = (int) ($plan['answersmin'] ?? $answers);
        $sittings = (int) ($plan['sittings'] ?? $sittings);
        $rows = $facts['sizes']['rows'] ?? [];
        $perquba = $perindex = null;
        // Which of the question engine's three tables the estimate stands on: one without rows (or not read) is a missing
        // basis, not 0 bytes (re-audit 03.12.2026 §3.12, #182 AK04) — the estimate is then partial, and says which is
        // missing. The CAT engine's progress events count where they are; an engine without them writes none.
        $missingbasis = [];
        $attempts = is_array($rows) ? (int) ($rows['question_attempts']['rows'] ?? 0) : 0;
        if ($attempts > 0) {
            $perquba = $perindex = 0.0;
            foreach (self::ANSWER_TABLES as $t) {
                $r = $rows[$t] ?? null;
                if ($r !== null && (int) $r['rows'] > 0) {
                    $perquba += (int) $r['bytes'] / $attempts;
                    $perindex += (int) ($r['index'] ?? 0) / $attempts;
                } else if ($t !== 'local_catquiz_progress_steps') {
                    $missingbasis[] = $t;
                }
            }
        }
        $traced = (int) ($facts['traces']['sittings'] ?? 0);
        $pertrace = $traced > 0 && ($facts['traces']['bytes'] ?? null) !== null ? (float) $facts['traces']['bytes'] / $traced
            : null;
        $quba = $perquba === null ? null : (int) round($answers * $perquba);
        $qubaindex = $perindex === null ? null : (int) round($answers * $perindex);
        $qubamin = $perquba === null ? null : (int) round($answersmin * $perquba);
        $traces = $pertrace === null ? null : (int) round($sittings * $pertrace);
        $bytes = $quba === null ? null : $quba + (int) $traces;
        $reserve = $bytes === null ? null : (int) round($bytes * self::DISK_RESERVE);

        return ['answers' => $answers, 'answersmin' => $answersmin, 'sittings' => $sittings, 'perquba' => $perquba,
            'perindex' => $perindex, 'pertrace' => $pertrace, 'quba' => $quba, 'qubaindex' => $qubaindex,
            'qubamin' => $qubamin, 'traces' => $traces, 'reserve' => $reserve,
            'bytes' => $bytes, 'missingbasis' => $missingbasis,
            // Planned sittings whose answer budget is not known (a run not set up whose design has no maximum): the
            // estimate is partial, never complete (#182 AK04).
            'basis' => $perquba === null ? 'none'
                : ($pertrace === null || $missingbasis !== [] || (int) ($plan['budgetunknown'] ?? 0) > 0 ? 'partial'
                : 'estimate')];
    }

    /**
     * The plan of an experiment or a run (#182 AK04): its worker slots, the sittings not ended, the answers each may
     * still give — the run's whole budget for each, less what its engine attempt has stored already (a resumed sitting
     * goes on from there) — at most (maximum items, else the pool) and at least (minimum items). Bounded: what is stored
     * is read in one go (reads()), however many sittings, runs or experiments; per run its design.
     *
     * @param int $experimentid The experiment (0: use $runid).
     * @param int $runid The run (with $experimentid 0).
     * @return array{workers: int, live: int, sittings: int, unbuilt: int, budget: int, stored: int, answers: int,
     *     answersmin: int, runs: array<int, array<string, int>>, missingruns?: int, budgetunknown?: int}
     */
    public static function plan(int $experimentid, int $runid = 0): array {
        $reads = $experimentid > 0 ? self::reads('r.experimentid = :id', ['id' => $experimentid])
            : self::reads('r.id = :id', ['id' => $runid]);

        return self::plan_from(
            $experimentid,
            $reads['runs'],
            $reads['rows'],
            $reads['stored'],
            $reads['pools'],
            $reads['live']
        );
    }

    /**
     * What the plan of some runs is made of, in one read each for all of them: the runs, their sittings (all and not
     * ended), the answers stored already, the pools, and the workers alive.
     *
     * Until 2026122900 this was read once per experiment, and the answers stored in the same statement as the counts: for
     * each open sitting with an engine attempt it searched the whole table of sittings for a second one bound to the same
     * attempt, by a column without an index. The settings page reads the plan of every experiment in the line.
     *
     * @param string $where Which runs (alias r).
     * @param mixed[] $params Its named parameters.
     * @return array{runs: array<int, \stdClass>, rows: array<int, \stdClass>, stored: array<int, int>, pools: array<int, int>,
     *     live: int}
     */
    protected static function reads(string $where, array $params): array {
        global $DB;

        // Every run of the plan, also those with no sitting yet (re-audit 03.12.2026 §3.12, #182 AK04): a run not set up
        // still plans its sittings, they count as open.
        $runs = $DB->get_records_sql("SELECT r.* FROM {local_catquizlab_run} r WHERE {$where}", $params);
        $rows = [];
        $stored = [];
        $pools = [];
        if ($runs !== []) {
            $ended = ['collected' => attempt_scheduler::STATUS_COLLECTED, 'validated' => attempt_scheduler::STATUS_VALIDATED,
                'cancelled' => attempt_scheduler::STATUS_CANCELLED];
            // From the index over run and status alone: no row of a sitting (they carry the traces) is read for a count.
            $rows = $DB->get_records_sql(
                "SELECT a.runid, COUNT(1) AS total,
                        SUM(CASE WHEN a.status NOT IN (:collected, :validated, :cancelled) THEN 1 ELSE 0 END) AS n
                   FROM {local_catquizlab_attempt} a
                  WHERE a.runid IN (SELECT r.id FROM {local_catquizlab_run} r WHERE {$where})
               GROUP BY a.runid",
                $params + $ended
            );
            $stored = self::stored_answers($where, $params + $ended);
            $pools = array_map('intval', $DB->get_records_sql_menu(
                "SELECT i.runid, COUNT(1) FROM {local_catquizlab_item} i JOIN {local_catquizlab_run} r ON r.id = i.runid
                  WHERE {$where} GROUP BY i.runid",
                $params
            ));
        }
        // Workers live now (a fresh heartbeat), for the connections' comparison: one count.
        $live = $DB->count_records_select('local_catquizlab_worker', 'status IN (:starting, :running) AND heartbeat > :since', [
            'starting' => worker_registry::STATUS_STARTING, 'running' => worker_registry::STATUS_RUNNING,
            'since' => time() - worker_registry::HEARTBEAT_TIMEOUT]);

        return ['runs' => $runs, 'rows' => $rows, 'stored' => $stored, 'pools' => $pools, 'live' => $live];
    }

    /**
     * The answers stored already for the open sittings of some runs, per run: only of the engine attempt a sitting is
     * bound to, of its own account on its run's activity (no foreign or doubled credit). An engine attempt bound to two
     * sittings — the defect of #178 — credits neither (#182 AK04, re-audit 05.12.2026): its answers are not taken as the
     * open work of both.
     *
     * @param string $where Which runs (alias r).
     * @param mixed[] $params Its named parameters, and the states of an ended sitting.
     * @return array<int, int> Answers by run; a run without any is not in it.
     */
    protected static function stored_answers(string $where, array $params): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            return [];
        }
        $bound = $DB->get_records_sql(
            "SELECT a.id, a.runid, a.engineattemptid, COALESCE(aa.questionsattempted, 0) AS answers
               FROM {local_catquizlab_run} r
               JOIN {local_catquizlab_attempt} a ON a.runid = r.id
               JOIN {local_catquizlab_person} p ON p.id = a.personid
               JOIN {course_modules} cm ON cm.id = r.testcmid
               JOIN {adaptivequiz_attempt} aa ON aa.id = a.engineattemptid AND aa.userid = p.moodleuserid
                    AND aa.instance = cm.instance
              WHERE {$where} AND a.status NOT IN (:collected, :validated, :cancelled)",
            $params
        );
        // Bound twice, anywhere on the site and in any state: asked for these attempts only, by their index, in shares.
        $twice = [];
        foreach (array_chunk(array_unique(array_column($bound, 'engineattemptid')), 1000) as $share) {
            [$insql, $inparams] = $DB->get_in_or_equal($share, SQL_PARAMS_NAMED, 'ea');
            $twice += $DB->get_records_sql_menu(
                "SELECT engineattemptid, COUNT(1) FROM {local_catquizlab_attempt}
                  WHERE engineattemptid {$insql} GROUP BY engineattemptid HAVING COUNT(1) > 1",
                $inparams
            );
        }
        $out = [];
        foreach ($bound as $sitting) {
            if (!isset($twice[$sitting->engineattemptid])) {
                $out[(int) $sitting->runid] = ($out[(int) $sitting->runid] ?? 0) + (int) $sitting->answers;
            }
        }

        return $out;
    }

    /**
     * The plan of an experiment (or of one run) from what was read for it.
     *
     * @param int $experimentid The experiment, 0 for a single run.
     * @param \stdClass[] $runs Its runs.
     * @param \stdClass[] $rows The sittings of each run: total, and n not ended (reads()).
     * @param int[] $credit The answers stored already, by run.
     * @param int[] $pools The items, by run.
     * @param int $live The workers alive.
     * @return array{workers: int, live: int, sittings: int, unbuilt: int, budget: int, stored: int, answers: int,
     *     answersmin: int, runs: array<int, array<string, int>>, missingruns?: int, budgetunknown?: int}
     */
    protected static function plan_from(
        int $experimentid,
        array $runs,
        array $rows,
        array $credit,
        array $pools,
        int $live
    ): array {
        $configs = [];
        $out = ['workers' => worker_capacity::configured(), 'live' => $live, 'sittings' => 0, 'budget' => 0,
            'stored' => 0, 'answers' => 0, 'answersmin' => 0, 'unbuilt' => 0, 'runs' => []];
        foreach ($runs as $run) {
            $id = (int) $run->id;
            $row = $rows[$id] ?? null;
            $manifest = json_decode((string) ($run->manifestjson ?? ''), true) ?: [];
            $planned = setup_evidence::planned_sittings($manifest);
            $total = $row !== null ? (int) $row->total : 0;
            // Planned and not created: open work of a run not (or not wholly) set up, unless it is finished or stopped.
            $unbuilt = in_array((int) $run->status, [registry::STATUS_FINISHED, registry::STATUS_CANCELLED], true) ? 0
                : max(0, $planned - $total);
            $n = ($row !== null ? (int) $row->n : 0) + $unbuilt;
            if ($n === 0) {
                continue;
            }
            $definition = run_registry::definition_for($run, $configs);
            $options = $definition === [] ? [] : test_provisioner::options_from_definition($definition);
            $pool = (int) ($pools[$id] ?? 0);
            $max = (int) ($options['maxquestions'] ?? 0);
            $max = $max > 0 ? $max : $pool;
            $min = (int) ($options['minquestions'] ?? 0);
            $min = $min > 0 ? min($min, $max) : $max;
            $stored = $credit[$id] ?? 0;
            $out['sittings'] += $n;
            $out['unbuilt'] += $unbuilt;
            $out['budget'] += $n * max(0, $max);
            $out['stored'] += $stored;
            $out['answers'] += max(0, $n * max(0, $max) - $stored);
            $out['answersmin'] += max(0, $n * max(0, $min) - $stored);
            $out['runs'][$id] = ['sittings' => $n, 'unbuilt' => $unbuilt, 'max' => $max, 'min' => $min, 'pool' => $pool,
                'stored' => $stored];
        }
        // The planned runs that have no row yet (#182 AK04, #186 AK01): their sittings are open work too, with the
        // budget of their own design — the pool of a run not set up is not known, so a design without a maximum adds
        // its sittings and says the budget is unknown (budgetunknown), never 0 answers.
        if ($experimentid > 0) {
            // Before the first row, the whole plan: the need of an experiment not created yet (re-audit 08.12.2026).
            foreach (experiment_service::planned_without_rows($experimentid, $runs) as $cell) {
                $definition = ($cell['definition'] ?? []);
                $options = $definition === [] ? [] : test_provisioner::options_from_definition($definition);
                $max = (int) ($options['maxquestions'] ?? 0);
                $max = max(0, $max);
                $min = (int) ($options['minquestions'] ?? 0);
                $min = $max > 0 ? min(max(0, $min), $max) : 0;
                $n = (int) $cell['sittings'];
                $out['sittings'] += $n;
                $out['unbuilt'] += $n;
                $out['missingruns'] = ($out['missingruns'] ?? 0) + 1;
                if ($max === 0) {
                    $out['budgetunknown'] = ($out['budgetunknown'] ?? 0) + $n;
                }
                $out['budget'] += $n * $max;
                $out['answers'] += $n * $max;
                $out['answersmin'] += $n * $min;
            }
        }

        return $out;
    }

    /**
     * The plan of the whole site: the experiments in the execution line, waiting or running, with the workers
     * configured (#182 AK06, a change of parallelism). Without an experiment in the line: the workers and nothing
     * planned — the connections are judged, the growth is not.
     *
     * @return array<mixed> As plan().
     */
    public static function plan_site(): array {
        global $DB;

        $ids = $DB->get_manager()->table_exists('local_catquizlab_execqueue') ? $DB->get_fieldset_select(
            'local_catquizlab_execqueue',
            'DISTINCT experimentid',
            'state IN (:waiting, :running)',
            ['waiting' => execution_queue::WAITING, 'running' => execution_queue::RUNNING]
        ) : [];

        return self::plan_for(array_map('intval', $ids));
    }

    /**
     * The plan of several experiments together (#182, #195): a batch start judged as what will be in the line with it,
     * the same way a single start is — not a second rule.
     *
     * @param int[] $experimentids The experiments.
     * @return array<mixed> As plan().
     */
    public static function plan_for(array $experimentids): array {
        global $DB;

        $ids = array_values(array_unique(array_map('intval', $experimentids)));
        if ($ids === []) {
            return self::plan(0, 0);
        }
        // Read once for all of them, not once per experiment (2026122900): forty in the line were forty times the site's
        // sittings.
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'exp');
        $reads = self::reads('r.experimentid ' . $insql, $params);
        $byexperiment = [];
        foreach ($reads['runs'] as $runid => $run) {
            $byexperiment[(int) $run->experimentid][$runid] = $run;
        }
        $plans = [];
        foreach ($ids as $id) {
            $plans[] = self::plan_from(
                $id,
                $byexperiment[$id] ?? [],
                $reads['rows'],
                $reads['stored'],
                $reads['pools'],
                $reads['live']
            );
        }
        $out = array_shift($plans);
        foreach ($plans as $plan) {
            foreach (['sittings', 'budget', 'stored', 'answers', 'answersmin', 'unbuilt', 'missingruns', 'budgetunknown'] as $key) {
                $mine = $out[$key] ?? 0;
                $theirs = $plan[$key] ?? 0;
                $out[$key] = (is_int($mine) ? $mine : 0) + (is_int($theirs) ? $theirs : 0);
            }
            $out['runs'] += $plan['runs'];
        }

        return $out;
    }

    /**
     * The findings for the whole site's plan (plan_site()), with the growth only when something is planned.
     *
     * @param bool $refresh Read the facts again now.
     * @return array<mixed> As evaluate().
     */
    public static function site_findings(bool $refresh = false): array {
        $facts = static::facts($refresh);
        $plan = self::plan_site();

        return static::evaluate($facts, $plan, (int) $plan['sittings'] > 0 ? static::need($plan, 0, $facts) : []);
    }

    /**
     * A run's least number of items per sitting from its design (0 when the design does not say).
     *
     * @param int $runid The run.
     * @return int
     */
    protected static function run_minitems(int $runid): int {
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        $definition = $run ? run_registry::definition_for($run) : [];
        if ($definition === []) {
            return 0;
        }
        $options = test_provisioner::options_from_definition($definition);

        return (int) ($options['minquestions'] ?? 0);
    }

    /**
     * Whether a MariaDB version has innodb_buffer_pool_size_max and _auto_min (#182 AK02).
     *
     * @param string $version The server's version string.
     * @return bool|null True, false, or null when the version cannot be told.
     */
    public static function has_pool_limits(string $version): ?bool {
        if (!preg_match('/^(\d+)\.(\d+)\.(\d+)/', $version, $m)) {
            return null;
        }
        $line = $m[1] . '.' . $m[2];
        $full = $m[1] . '.' . $m[2] . '.' . $m[3];
        if (isset(self::POOL_LIMIT_VERSIONS[$line])) {
            return version_compare($full, self::POOL_LIMIT_VERSIONS[$line], '>=');
        }
        // A line after the last one listed has them; one before 10.11, or between the listed ones, does not.
        return version_compare($line, '11.8', '>');
    }

    /**
     * The findings for the facts and the plan.
     *
     * @param mixed[] $facts As facts().
     * @param mixed[] $plan The planned worker slots (workers), answers and sittings (plan()).
     * @param mixed[] $need As need(), or [] when not asked.
     * @return array<int, array{key: string, status: string, value: ?string, wanted: ?string, unit: string, a: array<mixed>,
     *     text: string}>
     */
    public static function evaluate(array $facts, array $plan, array $need = []): array {
        $out = [];
        $v = $facts['variables'] ?? [];
        $s = $facts['status'] ?? [];
        $absent = (array) ($facts['absent'] ?? []);
        $errors = (array) ($facts['errors'] ?? []);
        $add = static function (
            string $key,
            string $status,
            mixed $value,
            mixed $wanted,
            string $unit,
            array $a = []
        ) use (&$out): void {
            $out[] = ['key' => $key, 'status' => $status, 'value' => $value === null ? null : (string) $value,
                'wanted' => $wanted === null ? null : (string) $wanted, 'unit' => $unit, 'a' => $a, 'text' => ''];
        };
        $sizes = $facts['sizes'] ?? static::nosizes();
        // The coverage compares the pool with this site's InnoDB tables (#182 AK03); for PostgreSQL the site's tables.
        $data = isset($sizes['innodb']) && (string) ($facts['family'] ?? '') === 'mysql' ? $sizes['innodb']
            : ($sizes['total'] ?? null);
        $workers = max(0, (int) ($plan['workers'] ?? 0));
        $reserve = static::reserve();
        $threshold = static::coverage_threshold();
        $vendor = (string) ($facts['vendor'] ?? '');
        $family = (string) ($facts['family'] ?? '');
        // A counter compared with the snapshot before, when there is one; else since the server started.
        // Comparable only within one run of the same server (#182 AK05, re-audit 05.12.2026): the same family and version,
        // and the same start — known on both sides and within two minutes of each other (the epoch is read through the
        // uptime in whole seconds). A restart in between, a server that cannot say when it started, another server:
        // no rate from the snapshot before, whatever the counters do (a restart with a higher counter included).
        $comparable = static::comparable($facts);
        $delta = static function (string $name) use ($facts, $s, $comparable): ?array {
            if (!isset($s[$name]) || !is_numeric($s[$name])) {
                return null;
            }
            $before = $facts['previous']['status'][$name] ?? null;
            if ($comparable && $before !== null && is_numeric($before)) {
                if ((int) $s[$name] < (int) $before) {
                    // The counter went back within one run of the server: reset by hand. No rate, no total — unknown.
                    return null;
                }
                return ['n' => (int) $s[$name] - (int) $before,
                    'seconds' => (int) $facts['time'] - (int) $facts['previous']['time'],
                    'since' => 'snapshot'];
            }
            // Since the counters started: the last reset where the server says it, else its start (re-audit 08.12.2026).
            $seconds = null;
            if (is_numeric($s['statsreset'] ?? null)) {
                $seconds = max(0, (int) $facts['time'] - (int) $s['statsreset']);
            } else if (is_numeric($s['uptime_since_flush_status'] ?? null)) {
                $seconds = (int) $s['uptime_since_flush_status'];
            } else if (isset($s['uptime'])) {
                $seconds = (int) $s['uptime'];
            }

            return ['n' => (int) $s[$name], 'seconds' => $seconds, 'since' => 'start'];
        };
        $read = static function (string $name) use ($v, $absent, $errors): array {
            if (array_key_exists($name, $v)) {
                return ['value', $v[$name]];
            }
            if (isset($errors['variables'])) {
                return [$errors['variables'], null];
            }

            return [in_array($name, $absent, true) ? 'absent' : 'missing', null];
        };

        if ($family === 'mysql') {
            $pool = isset($v['innodb_buffer_pool_size']) ? (int) $v['innodb_buffer_pool_size'] : null;
            if ($pool === null || $data === null || $data <= 0) {
                $add('coverage', 'unknown', $pool, null, 'bytes', ['why' => $pool === null ? $read('innodb_buffer_pool_size')[0]
                    : ($errors['sizes'] ?? 'missing')]);
            } else {
                $share = $pool / $data;
                $add(
                    'coverage',
                    $share < $threshold ? 'warn' : 'ok',
                    $pool,
                    (int) ceil($data * $threshold),
                    'bytes',
                    ['share' => round(100 * $share, 1), 'data' => static::human((string) $data, 'bytes'),
                    'threshold' => round(100 * $threshold),
                    'schema' => static::human(
                        (string) $sizes['schemainnodb'],
                        'bytes'
                    ),
                    'innodbdata' => static::human((string) ($sizes['innodbdata'] ?? 0), 'bytes'),
                    'innodbindex' => static::human((string) ($sizes['innodbindex'] ?? 0), 'bytes'),
                    'other' => static::human((string) max(0, (int) ($sizes['total'] ?? 0) - (int) $data), 'bytes')]
                );
            }
            // The pool's limits: MariaDB from 10.11.12/11.4.6/11.8.2; MySQL has no such variables.
            $max = isset($v['innodb_buffer_pool_size_max']) ? (int) $v['innodb_buffer_pool_size_max'] : null;
            $min = isset($v['innodb_buffer_pool_size_auto_min']) ? (int) $v['innodb_buffer_pool_size_auto_min'] : null;
            $haslimits = $vendor === 'mariadb' ? static::has_pool_limits((string) ($facts['version'] ?? '')) : false;
            if ($max === null && $min === null) {
                if ($vendor === 'mysql') {
                    $add('poolrelation', 'na', null, null, 'bytes', ['rule' => 'mysql']);
                } else if ($haslimits === false) {
                    $add('poolrelation', 'na', null, null, 'bytes', ['rule' => 'olderversion']);
                } else {
                    // A version that should have them, or one that cannot be told: not read is not "fine".
                    $add('poolrelation', 'unknown', null, null, 'bytes');
                }
            } else if ($pool === null || $max === null || $min === null) {
                $add('poolrelation', 'unknown', $pool, null, 'bytes');
            } else if ($max > 0 && $pool > $max) {
                $add('poolrelation', 'warn', $pool, $max, 'bytes', ['rule' => 'currentabovemax']);
            } else if ($min === 0) {
                // What 0 does under memory pressure depends on the version (#182 AK02); see docs/dev/db-readiness.md.
                $add('poolrelation', 'unknown', 0, null, 'bytes', ['rule' => 'autominzero']);
            } else if ($max > 0 && $min >= $max) {
                $add('poolrelation', 'warn', $min, $max, 'bytes', ['rule' => 'autominatmax']);
            } else if ($min > $pool) {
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
                's',
                ['rowlockwaits' => ($d = $delta('innodb_row_lock_waits')) === null ? '?' : $d['n']]
            );
            // The performance_schema: off limits diagnosis only — never a fault.
            $add('perfschema', isset($v['performance_schema']) ? 'ok' : 'unknown', $v['performance_schema'] ?? null, null, '');
            $add('threads', isset($v['thread_handling']) ? 'ok' : 'unknown', $v['thread_handling'] ?? null, null, '');
            // Redo: log waits as a delta between two snapshots, or since the start; a missing counter is unknown.
            $waits = $delta('innodb_log_waits');
            if (!isset($v['innodb_log_file_size']) || $waits === null) {
                $add('redo', 'unknown', $v['innodb_log_file_size'] ?? null, null, 'bytes', ['logwaits' => '?']);
            } else {
                // Log waits judged only between two snapshots of known distance (re-audit 03.12.2026 §3.12, #182 AK05):
                // a count since the server started has no time reference for this experiment — said, not judged.
                $add(
                    'redo',
                    $waits['n'] === 0 ? 'ok' : ($waits['since'] === 'snapshot' ? 'warn' : 'unknown'),
                    $v['innodb_log_file_size'],
                    null,
                    'bytes',
                    ['logwaits' => $waits['n'], 'seconds' => $waits['seconds'] ?? '?']
                        + ($waits['n'] === 0 || $waits['since'] === 'snapshot' ? ['rule' => $waits['since']] : [])
                );
            }
            $maxconn = isset($v['max_connections']) ? (int) $v['max_connections'] : null;
            $used = isset($s['max_used_connections']) && is_numeric($s['max_used_connections'])
                ? (int) $s['max_used_connections'] : null;
            $now = isset($s['threads_connected']) && is_numeric($s['threads_connected']) ? (int) $s['threads_connected'] : null;
            $live = (int) ($plan['live'] ?? 0);
            // Modelled, not measured: the connections open now (the live workers' among them), one for each worker still
            // to come, and the reserve for cron, the interface and other clients — no worker taken for a connection it
            // already holds. A counter missing: unknown, never an all-clear.
            $coming = max(0, $workers - $live);
            $connections = $now === null ? null : $now + $coming + $reserve;
            $rule = $maxconn === null ? null : ($connections !== null && $connections > $maxconn ? 'short'
                : ($used !== null && $used >= $maxconn ? 'reached' : null));
            $add(
                'connections',
                $maxconn === null ? 'unknown' : ($rule !== null ? 'warn' : ($used === null || $now === null ? 'unknown' : 'ok')),
                $maxconn,
                $connections,
                '',
                ['workers' => $workers, 'reserve' => $reserve, 'used' => $used ?? '?', 'now' => $now ?? '?',
                'live' => $live, 'coming' => $coming] + ($rule === null ? [] : ['rule' => $rule])
            );
            if ($sizes['noninnodb'] === null) {
                $add('noninnodb', 'unknown', null, 0, '');
            } else {
                $add('noninnodb', $sizes['noninnodb'] > 0 ? 'warn' : 'ok', $sizes['noninnodb'], 0, '');
            }
        } else if ($family === 'postgres') {
            $buffers = isset($v['shared_buffers']) ? (int) $v['shared_buffers'] : null;
            if ($buffers === null || $data === null || $data <= 0) {
                $add('coverage', 'unknown', $buffers, null, 'bytes');
            } else {
                // The shared_buffers are no measure of PostgreSQL's cache (the operating system's caches the rest): below the
                // site's reference a hint, above it no all-clear — not judged.
                $share = $buffers / $data;
                $add(
                    'coverage',
                    $share < $threshold ? 'warn' : 'na',
                    $buffers,
                    (int) ceil($data * $threshold),
                    'bytes',
                    ['share' => round(100 * $share, 1), 'data' => static::human((string) $data, 'bytes'),
                    'threshold' => round(100 * $threshold), 'rule' => 'postgres',
                    'schema' => static::human(
                        isset($s['databasebytes']) ? (string) $s['databasebytes'] : null,
                        'bytes'
                    )]
                );
            }
            foreach (['poolrelation', 'durability', 'noninnodb', 'threads'] as $key) {
                $add($key, 'na', null, null, '');
            }
            // The WAL's size against the writing (#182 AK05, re-audit 05.12.2026): checkpoints requested because the WAL
            // was full, compared with the timed ones — between two snapshots only; since the server started there is no
            // time reference for this experiment, and that is said, not judged.
            $requested = $delta('checkpoints_req');
            $timed = $delta('checkpoints_timed');
            if ($requested === null || $timed === null) {
                $add('redo', 'unknown', $v['max_wal_size'] ?? null, null, 'bytes', ['logwaits' => '?']);
            } else if ($requested['since'] !== 'snapshot') {
                $add('redo', 'unknown', $v['max_wal_size'] ?? null, null, 'bytes', ['rule' => 'pgstart',
                    'requested' => $requested['n'], 'timed' => $timed['n']]);
            } else {
                $add('redo', $requested['n'] > $timed['n'] ? 'warn' : 'ok', $v['max_wal_size'] ?? null, null, 'bytes', [
                    'rule' => 'pgsnapshot', 'requested' => $requested['n'], 'timed' => $timed['n'],
                    'seconds' => $requested['seconds'] ?? '?']);
            }
            // The same model as above; PostgreSQL keeps no most-so-far counter, the backends open now are counted.
            $maxconn = isset($v['max_connections']) ? (int) $v['max_connections'] : null;
            $now = isset($s['connections']) && is_numeric($s['connections']) ? (int) $s['connections'] : null;
            $live = (int) ($plan['live'] ?? 0);
            $coming = max(0, $workers - $live);
            $connections = $now === null ? null : $now + $coming + $reserve;
            $short = $maxconn !== null && $connections !== null && $connections > $maxconn;
            $add(
                'connections',
                $maxconn === null || $now === null ? 'unknown' : ($short ? 'warn' : 'ok'),
                $maxconn,
                $connections,
                '',
                ['workers' => $workers, 'reserve' => $reserve, 'used' => '?', 'now' => $now ?? '?', 'live' => $live,
                'coming' => $coming] + ($short ? ['rule' => 'short'] : [])
            );
        } else {
            $add('backend', 'na', $family, null, '');
        }
        // This site's reference profile for the buffer pool (#182 AK01, re-audit 03.12.2026 §3.12): what the operator
        // decided for this installation (setting dbreadiness_profile, "pool/max/auto_min" in GiB, e.g. CLARA's 8/16/4),
        // compared variable by variable — no general minimum; without a profile not judged.
        $profile = static::profile();
        if ($profile === null) {
            $add('profile', 'na', null, null, '');
        } else if ($family !== 'mysql') {
            $add('profile', 'na', null, null, '', ['family' => $family]);
        } else {
            $names = ['pool' => 'innodb_buffer_pool_size', 'max' => 'innodb_buffer_pool_size_max',
                'automin' => 'innodb_buffer_pool_size_auto_min'];
            $off = [];
            $unread = [];
            foreach ($names as $part => $variable) {
                $want = $profile[$part] ?? null;
                if ($want === null) {
                    continue;
                }
                if (!isset($v[$variable]) || !is_numeric($v[$variable])) {
                    $unread[] = $variable;
                } else if ((int) $v[$variable] !== $want) {
                    $off[] = $variable . ' ' . static::human((string) $v[$variable], 'bytes') . ' ≠ '
                        . static::human((string) $want, 'bytes');
                }
            }
            $add(
                'profile',
                $off !== [] ? 'warn' : ($unread !== [] ? 'unknown' : 'ok'),
                implode('/', array_map(static fn($b) => $b === null ? '-' : static::human((string) $b, 'bytes'), $profile)),
                null,
                '',
                ['off' => implode('; ', $off), 'unread' => implode(', ', $unread)]
            );
        }
        // The database host's memory: only what an operator says (setting dbreadiness_hostmemory, bytes) — the web
        // server's memory is not the database server's.
        $hostmemory = get_config('local_catquizlab', 'dbreadiness_hostmemory');
        $poolbytes = $family === 'mysql' ? ($v['innodb_buffer_pool_size'] ?? null) : ($v['shared_buffers'] ?? null);
        if (!is_numeric($hostmemory) || (int) $hostmemory <= 0 || $poolbytes === null) {
            $add('hostmemory', 'unknown', null, null, 'bytes');
        } else {
            $share = (int) $poolbytes / (int) $hostmemory;
            $add(
                'hostmemory',
                $share > 0.8 ? 'warn' : 'ok',
                $poolbytes,
                (int) $hostmemory,
                'bytes',
                ['share' => round(100 * $share, 1)]
            );
        }
        if ($need !== []) {
            if ($need['bytes'] === null) {
                $add('growth', 'unknown', null, null, 'bytes', ['answers' => $need['answers']]);
            } else {
                $add('growth', $need['basis'] === 'partial' ? 'unknown' : 'ok', $need['bytes'], null, 'bytes', [
                    'answers' => $need['answers'], 'answersmin' => $need['answersmin'] ?? $need['answers'],
                    'perquba' => round((float) $need['perquba']),
                    'quba' => static::human((string) $need['quba'], 'bytes'),
                    'qubaindex' => static::human($need['qubaindex'] === null ? null : (string) $need['qubaindex'], 'bytes'),
                    'qubamin' => static::human((string) ($need['qubamin'] ?? $need['quba']), 'bytes'),
                    'traces' => static::human($need['traces'] === null ? null : (string) $need['traces'], 'bytes'),
                    'reserve' => static::human((string) $need['reserve'], 'bytes'),
                    'rule' => $need['basis'] === 'partial' ? 'partial' : 'estimate',
                ]);
            }
        }
        foreach ($out as $i => $f) {
            $id = 'dbready:' . $f['key'] . '_' . $f['status'] . (isset($f['a']['rule']) ? '_' . $f['a']['rule'] : '');
            $out[$i]['text'] = get_string($id, 'local_catquizlab', (object) ($f['a'] + [
                'value' => static::human($f['value'], $f['unit']), 'wanted' => static::human($f['wanted'], $f['unit']),
                'version' => $facts['version'] ?? '', 'why' => '']));
        }

        return $out;
    }

    /**
     * The worst status of the findings: warn before unknown before ok; na alone is na.
     *
     * @param mixed[] $findings As evaluate().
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
