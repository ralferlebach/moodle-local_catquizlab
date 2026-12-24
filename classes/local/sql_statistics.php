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

namespace local_catquizlab\local;

/**
 * The statements the database served, by its own normalised text: what a page costs it, statement by statement (#199 AK01).
 *
 * From pg_stat_statements or MariaDB's performance_schema, where the site has them and the database user may read them;
 * null otherwise. The texts carry placeholders, never values: no personal data and no token is in them. The figures are
 * named for what they are: rows returned by both, rows examined by MariaDB only, bytes of the blocks touched by
 * PostgreSQL only — none of them is the size of a trace or of an answer.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sql_statistics {
    /**
     * Forget what was counted (a benchmark's own database only: the counters are the whole server's).
     *
     * @return void
     */
    public static function reset(): void {
        global $DB;

        try {
            if ($DB->get_dbfamily() === 'postgres') {
                $DB->get_field_sql('SELECT 1 AS done FROM (SELECT pg_stat_statements_reset(0, 0, 0)) r');
            } else {
                $DB->change_database_structure('TRUNCATE TABLE performance_schema.events_statements_summary_by_digest');
            }
        } catch (\moodle_exception $e) {
            // No statistics here: read() says so.
            return;
        }
    }

    /**
     * Every statement on this database so far.
     *
     * @return array<string, array{sql: string, calls: int, rows: int, examined: int|null, blockbytes: int|null, ms: float}>|null
     *     By fingerprint; null where the database gives none.
     */
    public static function read(): ?array {
        global $DB;

        $postgres = $DB->get_dbfamily() === 'postgres';
        $sql = $postgres
            ? "SELECT MIN(queryid) AS id, query, SUM(calls) AS calls, SUM(rows) AS nrows, SUM(total_exec_time) AS ms,
                      SUM(shared_blks_hit + shared_blks_read) * 8192 AS extra
                 FROM pg_stat_statements
                WHERE dbid = (SELECT oid FROM pg_database WHERE datname = current_database())
                  AND query NOT LIKE '%pg_stat_statements%'
             GROUP BY query"
            : "SELECT digest AS id, digest_text AS query, count_star AS calls, sum_rows_sent AS nrows,
                      sum_timer_wait / 1000000000 AS ms, sum_rows_examined AS extra
                 FROM performance_schema.events_statements_summary_by_digest
                WHERE schema_name = DATABASE() AND digest_text NOT LIKE '%performance_schema%'";
        try {
            $rows = $DB->get_records_sql($sql);
        } catch (\moodle_exception $e) {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            $text = trim((string) preg_replace('/\s+/', ' ', (string) $row->query));
            // One fingerprint whatever the number of placeholders in a list: a page's paging is no other statement.
            $text = (string) preg_replace('/(\$\d+|\?)(\s*,\s*(\$\d+|\?|\.\.\.))+/', '…', $text);
            $key = substr(hash('sha256', $text), 0, 16);
            $out[$key] ??= ['sql' => $text, 'calls' => 0, 'rows' => 0, 'examined' => $postgres ? null : 0,
                'blockbytes' => $postgres ? 0 : null, 'ms' => 0.0];
            $out[$key]['calls'] += (int) $row->calls;
            $out[$key]['rows'] += (int) $row->nrows;
            $out[$key][$postgres ? 'blockbytes' : 'examined'] += (int) $row->extra;
            $out[$key]['ms'] += (float) $row->ms;
        }

        return $out;
    }

    /**
     * What came between two readings, the most time first.
     *
     * @param mixed[][] $before read() before.
     * @param mixed[][] $after read() after.
     * @return array<string, array<string, mixed>>
     */
    public static function between(array $before, array $after): array {
        $out = [];
        foreach ($after as $key => $row) {
            foreach (['calls', 'rows', 'examined', 'blockbytes', 'ms'] as $field) {
                $row[$field] = $row[$field] === null ? null : max(0, $row[$field] - ($before[$key][$field] ?? 0));
            }
            if ($row['calls'] > 0) {
                $out[$key] = $row;
            }
        }
        uasort($out, static fn(array $a, array $b): int => $b['ms'] <=> $a['ms']);

        return $out;
    }

    /**
     * The tables a statement names, without the site's prefix.
     *
     * @param string $sql The statement.
     * @return string[]
     */
    public static function tables(string $sql): array {
        global $CFG;

        preg_match_all('/\b' . preg_quote((string) $CFG->prefix, '/') . '(\w+)/', $sql, $m);
        $tables = array_values(array_unique($m[1]));
        sort($tables);

        return $tables;
    }
}
