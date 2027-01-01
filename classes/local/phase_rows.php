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
 * The rows a step costs the database, told apart by how they were met, and whether they grow with a history (#183 AK04).
 *
 * Three figures that are not one another:
 * - fetched: rows an index led to and the step then read;
 * - scanned: rows met while a table was read from end to end, whatever became of them — a figure of the table's size, not of
 *   what the step wanted;
 * - returned: rows the server gave to PHP.
 *
 * A step in this process is counted on this connection: PostgreSQL counts per table within the transaction, MariaDB in
 * all within the session (then the table is called "all"). It runs in a transaction that is rolled back, after a first run
 * that fills the caches; what the counting itself reads is taken off. A request is another connection's: counted by the
 * server's statistics, where the site has them, so nothing else may run meanwhile.
 *
 * What is not measured is null and never zero, and judge() says so.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class phase_rows {
    /**
     * @var int Pages up to which a table read from end to end is a table's size and no fault. An index costs a planner two
     *     to three pages of random reading at four units each, a page in sequence one: up to about here the whole table is
     *     the cheaper plan, whatever index there is.
     */
    public const SMALL_PAGES = 12;

    /**
     * The rows of a step in this process.
     *
     * @param callable $step The step; it is given what $before returned.
     * @param callable|null $before What it needs, not counted.
     * @param bool $byindex PostgreSQL: with reading from end to end made unattractive — the counter-check of a plan that did,
     *     never in its place.
     * @return array{fetched: int[], scanned: int[], scans: int[], returned: int|null, sizes: array<string, array{rows: int,
     *     pages: int}>} By table without the prefix, what is zero left out; scans: how often it was read from end to end;
     *     sizes: of the tables that were.
     */
    public static function of(callable $step, ?callable $before = null, bool $byindex = false): array {
        self::count($step, $before, $byindex);
        $empty = self::count(null, $before, $byindex);
        $got = self::count($step, $before, $byindex);
        $out = [];
        foreach (['fetched', 'scanned', 'scans'] as $what) {
            $out[$what] = self::less($got[$what], $empty[$what]);
        }
        $out['returned'] = $got['returned'] === null || $empty['returned'] === null ? null
            : max(0, $got['returned'] - $empty['returned']);
        $out['sizes'] = self::sizes(array_keys($out['scans']));

        return $out;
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
     * How large tables are now: their rows, and the pages a reading from end to end goes through.
     *
     * @param string[] $tables Without the prefix.
     * @return array<string, array{rows: int, pages: int}> None where the database does not count per table.
     */
    protected static function sizes(array $tables): array {
        global $CFG, $DB;

        $out = [];
        if ($DB->get_dbfamily() !== 'postgres') {
            return $out;
        }
        foreach ($tables as $table) {
            $out[$table] = ['rows' => $DB->count_records($table), 'pages' => (int) $DB->get_field_sql(
                'SELECT pg_relation_size(CAST(CAST(:name AS text) AS regclass)) / 8192',
                ['name' => $CFG->prefix . $table]
            )];
        }

        return $out;
    }

    /**
     * Whether a step's work grows with the history it is asked in, by measurements at histories of several lengths.
     *
     * Bounded is: as many queries at every length; as many rows fetched by index; as many tables read from end to end, each
     * of them small (SMALL_PAGES) and none of them holding the history itself, no scan of more rows than its table has —
     * and, where a table was read from end to end, the same step led by the indexes instead with a bounded number of rows
     * at every length and no scan. How many rows a scan met says how large the table is: reported with it, not judged as
     * growth of the history. A figure that is missing, or not a number of rows at all, is no pass.
     *
     * @param mixed[][] $lengths Answers in the history => of() with "reads" (queries) and, where a table was
     *     read from end to end, "byindex": of() of the counter-check.
     * @param string[] $history Tables that hold a history: never to be read from end to end.
     * @return array{grows: string[], missing: string[], small: string[]} What grows, what is not measured, and the whole
     *     tables that were read because they are small. Bounded is a step with neither of the first two.
     */
    public static function judge(array $lengths, array $history = []): array {
        ksort($lengths);
        $out = ['grows' => [], 'missing' => [], 'small' => []];
        if (count($lengths) < 2) {
            return ['missing' => ['histories of two lengths']] + $out;
        }
        $first = null;
        foreach ($lengths as $answers => $of) {
            foreach (['reads', 'returned'] as $what) {
                if (!is_numeric($of[$what] ?? null) || $of[$what] < 0) {
                    $out['missing'][] = "$what at $answers answers";
                }
            }
            $scans = (array) ($of['scans'] ?? []);
            foreach ($scans as $table => $n) {
                $size = $of['sizes'][$table] ?? null;
                $met = (int) ($of['scanned'][$table] ?? 0);
                if (in_array($table, $history, true)) {
                    $out['grows'][] = "$table holds the history and is read from end to end at $answers answers";
                } else if ($size === null) {
                    $out['missing'][] = "the size of $table, read from end to end at $answers answers";
                } else if ($size['pages'] > self::SMALL_PAGES) {
                    $out['grows'][] = "$table is read from end to end at $answers answers: {$size['rows']} rows, "
                        . "{$size['pages']} pages";
                } else if ($met > $n * $size['rows']) {
                    $out['grows'][] = "$table: $met rows met in $n reading(s) of a table of {$size['rows']}";
                } else {
                    $out['small'][$table] = "$table: {$size['rows']} rows on {$size['pages']} page(s)";
                }
            }
            if ($scans !== [] && !is_array($of['byindex'] ?? null)) {
                $out['missing'][] = "the counter-check by index at $answers answers";
            } else if ($scans !== [] && ($of['byindex']['scans'] ?? []) !== []) {
                $out['grows'][] = 'no index leads to ' . implode(', ', array_keys($of['byindex']['scans']))
                    . " at $answers answers";
            }
            $now = ['queries' => (int) ($of['reads'] ?? 0), 'rows returned' => (int) ($of['returned'] ?? 0),
                'whole tables read' => (int) array_sum($scans),
                // The plan by index where there is one: it has every row the step wants, however the tables were read.
                'rows fetched by index' => (int) array_sum($scans !== [] ? (array) ($of['byindex']['fetched'] ?? [])
                    : (array) ($of['fetched'] ?? []))];
            foreach ($first ?? [] as $what => $n) {
                if ($now[$what] > $n) {
                    $out['grows'][] = "$what: $n at " . array_key_first($lengths) . " answers, {$now[$what]} at $answers";
                }
            }
            $first ??= $now;
        }
        $out['small'] = array_values($out['small']);

        return $out;
    }

    /**
     * The rows of a request, by the server's statistics; null where there are none.
     *
     * @param callable $request Makes the request.
     * @return array{queries: int|null, examined: int|null, returned: int|null} examined: MariaDB only.
     */
    public static function of_request(callable $request): array {
        $request();
        $before = sql_statistics::read();
        $request();
        $after = sql_statistics::read();
        $out = ['queries' => null, 'examined' => null, 'returned' => null];
        if ($before === null || $after === null) {
            return $out;
        }
        $statements = sql_statistics::between($before, $after);
        $examined = array_column($statements, 'examined');
        $out['queries'] = (int) array_sum(array_column($statements, 'calls'));
        $out['returned'] = (int) array_sum(array_column($statements, 'rows'));
        $out['examined'] = in_array(null, $examined, true) ? null : (int) array_sum($examined);

        return $out;
    }

    /**
     * One run of a step, or of nothing, between two readings; rolled back.
     *
     * @param callable|null $step The step.
     * @param callable|null $before What it needs.
     * @param bool $byindex See of().
     * @return array{fetched: int[], scanned: int[], scans: int[], returned: int|null}
     */
    protected static function count(?callable $step, ?callable $before, bool $byindex): array {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $server = $DB->get_dbfamily() === 'postgres';
        $given = $before !== null ? $before() : null;
        if ($byindex && $server) {
            // Of this transaction only.
            $DB->execute('SET LOCAL enable_seqscan TO off');
        }
        // PostgreSQL does not count per connection what it returned.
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
        $out = ['returned' => null];
        foreach (['fetched', 'scanned', 'scans'] as $what) {
            $out[$what] = [];
            foreach ($b[$what] as $table => $n) {
                $out[$what][$table] = $n - ($a[$what][$table] ?? 0);
            }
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
     * @return array{fetched: int[], scanned: int[], scans: int[], returned: int|null}
     */
    protected static function counters(): array {
        global $CFG, $DB;

        $out = ['fetched' => [], 'scanned' => [], 'scans' => [], 'returned' => null];
        if ($DB->get_dbfamily() === 'postgres') {
            $rows = $DB->get_records_sql('SELECT relname, COALESCE(seq_tup_read, 0) AS scanned, COALESCE(seq_scan, 0) AS scans,
                    COALESCE(idx_tup_fetch, 0) AS fetched FROM pg_stat_xact_user_tables');
            foreach ($rows as $name => $row) {
                $table = substr((string) $name, strlen((string) $CFG->prefix));
                foreach (['fetched', 'scanned', 'scans'] as $what) {
                    $out[$what][$table] = (int) $row->$what;
                }
            }

            return $out;
        }
        $rows = array_map('intval', array_change_key_case($DB->get_records_sql_menu(
            "SHOW SESSION STATUS WHERE Variable_name IN ('Rows_sent', 'Select_scan', 'Handler_read_first', 'Handler_read_key',
                'Handler_read_last', 'Handler_read_next', 'Handler_read_prev', 'Handler_read_rnd', 'Handler_read_rnd_next')"
        )));
        $scanned = $rows['handler_read_rnd_next'] ?? 0;
        $out['scanned']['all'] = $scanned;
        $out['scans']['all'] = $rows['select_scan'] ?? 0;
        $out['returned'] = $rows['rows_sent'] ?? 0;
        unset($rows['rows_sent'], $rows['select_scan'], $rows['handler_read_rnd_next']);
        $out['fetched']['all'] = (int) array_sum($rows);

        return $out;
    }
}
