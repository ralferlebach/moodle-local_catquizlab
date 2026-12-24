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
 * The rows a step costs the database: read from its tables and returned to PHP (#183 AK04).
 *
 * A step in this process is counted on this connection: PostgreSQL counts per table within the transaction, MariaDB in
 * all within the session. It runs in a transaction that is rolled back, after a first run that fills the caches; what
 * the counting itself reads is taken off. A request is another connection's: counted by the server's statistics, where the
 * site has them, so nothing else may run meanwhile.
 *
 * A table read from end to end is named with its rows: a planner does that of its own accord with a table of a few pages,
 * whatever index there is.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class phase_rows {
    /**
     * The rows of a step in this process.
     *
     * @param callable $step The step; it is given what $before returned.
     * @param callable|null $before What it needs, not counted.
     * @return array{queries: int|null, rowsread: int|null, rowsreturned: int|null, tables: int[], scans: int[]} tables and
     *     scans: rows read, and reads from end to end, by table without the prefix ('all' where the database has no
     *     count per table).
     */
    public static function of(callable $step, ?callable $before = null): array {
        self::count($step, $before);
        $empty = self::count(null, $before);
        $got = self::count($step, $before);
        $tables = self::less($got['read'], $empty['read']);

        return [
            'queries' => null,
            'rowsread' => (int) array_sum($tables),
            'rowsreturned' => $got['returned'] === null ? null : max(0, $got['returned'] - (int) $empty['returned']),
            'tables' => $tables,
            'scans' => self::less($got['scans'], $empty['scans']),
        ];
    }

    /**
     * What is left of counts after others are taken off, the most first.
     *
     * @param int[] $counts By table.
     * @param int[] $off By table.
     * @return int[] Those above zero.
     */
    protected static function less(array $counts, array $off): array {
        $left = [];
        foreach ($counts as $table => $n) {
            $n -= $off[$table] ?? 0;
            if ($n > 0) {
                $left[$table] = $n;
            }
        }
        arsort($left);

        return $left;
    }

    /**
     * The rows of a request, by the server's statistics; null where there are none.
     *
     * @param callable $request Makes the request.
     * @return array{queries: int|null, rowsread: int|null, rowsreturned: int|null, tables: int[], scans: int[]}
     */
    public static function of_request(callable $request): array {
        $request();
        $before = sql_statistics::read();
        $request();
        $after = sql_statistics::read();
        $out = ['queries' => null, 'rowsread' => null, 'rowsreturned' => null, 'tables' => [], 'scans' => []];
        if ($before === null || $after === null) {
            return $out;
        }
        $statements = sql_statistics::between($before, $after);
        $examined = array_column($statements, 'examined');
        $out['queries'] = (int) array_sum(array_column($statements, 'calls'));
        $out['rowsreturned'] = (int) array_sum(array_column($statements, 'rows'));
        $out['rowsread'] = in_array(null, $examined, true) ? null : (int) array_sum($examined);

        return $out;
    }

    /**
     * One run of a step, or of nothing, between two readings; rolled back.
     *
     * @param callable|null $step The step.
     * @param callable|null $before What it needs.
     * @return array{read: int[], scans: int[], returned: int|null}
     */
    protected static function count(?callable $step, ?callable $before): array {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $given = $before !== null ? $before() : null;
        // PostgreSQL does not count per connection what it returned.
        $server = $DB->get_dbfamily() === 'postgres';
        $statements = $server ? sql_statistics::read() : null;
        $a = self::counters();
        if ($step !== null) {
            $step($given);
        }
        $b = self::counters();
        $after = $server ? sql_statistics::read() : null;
        try {
            $transaction->rollback(new \moodle_exception('error'));
        } catch (\moodle_exception $e) {
            unset($e);
        }
        $out = ['read' => [], 'scans' => [], 'returned' => null];
        foreach ($b['read'] as $table => $n) {
            $out['read'][$table] = $n - ($a['read'][$table] ?? 0);
        }
        foreach ($b['scans'] as $table => $n) {
            $out['scans'][$table] = $n - ($a['scans'][$table] ?? 0);
        }
        if ($b['returned'] !== null) {
            $out['returned'] = $b['returned'] - (int) $a['returned'];
        } else if ($statements !== null && $after !== null) {
            $out['returned'] = (int) array_sum(array_column(sql_statistics::between($statements, $after), 'rows'));
        }

        return $out;
    }

    /**
     * What this connection has read so far.
     *
     * @return array{read: int[], scans: int[], returned: int|null}
     */
    protected static function counters(): array {
        global $CFG, $DB;

        $out = ['read' => [], 'scans' => [], 'returned' => null];
        if ($DB->get_dbfamily() === 'postgres') {
            $rows = $DB->get_records_sql('SELECT relname, COALESCE(seq_tup_read, 0) + COALESCE(idx_tup_fetch, 0) AS nread,
                    COALESCE(seq_scan, 0) AS scans FROM pg_stat_xact_user_tables');
            foreach ($rows as $name => $row) {
                $table = substr((string) $name, strlen((string) $CFG->prefix));
                $out['read'][$table] = (int) $row->nread;
                $out['scans'][$table] = (int) $row->scans;
            }

            return $out;
        }
        $rows = array_change_key_case($DB->get_records_sql_menu(
            "SHOW SESSION STATUS WHERE Variable_name IN ('Rows_read', 'Rows_sent', 'Select_scan')"
        ));
        $out['read']['all'] = (int) ($rows['rows_read'] ?? 0);
        $out['scans']['all'] = (int) ($rows['select_scan'] ?? 0);
        $out['returned'] = (int) ($rows['rows_sent'] ?? 0);

        return $out;
    }
}
