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
 * Reads stored traces in batches bounded by rows and by bytes (#147, #110).
 *
 * A trace is the copy of one sitting's engine record: forty kilobytes for twenty questions, megabytes for a sitting
 * of several hundred questions with many subscales. Batches of a fixed number of sittings were therefore of any size:
 * five hundred long sittings came to more than the 512 MB of a web request. On MySQL and MariaDB this is worse than
 * it looks, because Moodle's driver buffers every result in PHP's own memory (MYSQLI_STORE_RESULT) — a recordset
 * over a run is the whole run in memory, before the first row is read. PostgreSQL buffers outside PHP's limit, which
 * is why the development site never showed it.
 *
 * Each batch here is at most {@see ROWS} sittings and at most {@see BYTES} bytes of trace; a single trace larger
 * than that is a batch of its own. The sizes come from local_catquizlab_attempt.tracebytes, written with the trace,
 * or are measured where an older row has none.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class trace_reader {
    /** @var int Sittings looked at per query. */
    public const ROWS = 500;

    /** @var int Sittings whose sizes are read ahead at once when the runs are walked: an id, a run and a number each. */
    protected const WINDOW = 5000;

    /** @var int Bytes of trace read per query. */
    public const BYTES = 16777216;

    /** @var int|null A smaller byte budget, for tests; null in production. */
    public static ?int $budget = null;

    /** @var int|null A smaller window, for tests; null in production. */
    public static ?int $window = null;

    /** @var int The largest batch read in this request, in bytes of trace. */
    protected static int $largest = 0;

    /** @var int Bytes of trace read in this request. */
    protected static int $read = 0;

    /** @var int Batches read in this request. */
    protected static int $batches = 0;

    /**
     * The size of a trace in SQL: the stored size, or the measured one where an older row has none.
     *
     * @param string $alias The table alias of local_catquizlab_attempt, '' for none.
     * @return string
     */
    public static function bytes_sql(string $alias = 'a'): string {
        global $DB;

        $prefix = $alias === '' ? '' : $alias . '.';

        return 'CASE WHEN ' . $prefix . 'tracebytes IS NULL THEN ' . $DB->sql_length($prefix . 'tracejson')
            . ' ELSE ' . $prefix . 'tracebytes END';
    }

    /**
     * What a reader of digests reads of a sitting, in SQL (#147): the digest, or the trace where a sitting collected
     * before 0.7.57 has no digest yet — never both. {@see trace_digest::decode()} reads the row.
     *
     * @param string $alias The table alias of local_catquizlab_attempt.
     * @return string
     */
    public static function digest_fields(string $alias = 'a'): string {
        return $alias . '.digestjson, CASE WHEN ' . $alias . '.digestjson IS NULL THEN ' . $alias . '.tracejson ELSE NULL END'
            . ' AS tracejson';
    }

    /**
     * The bytes a reader of digests reads of a sitting, in SQL: the digest's size, or the trace's where there is none.
     *
     * @param string $alias The table alias of local_catquizlab_attempt.
     * @return string
     */
    public static function digest_bytes_sql(string $alias = 'a'): string {
        return 'CASE WHEN ' . $alias . '.digestbytes IS NOT NULL THEN ' . $alias . '.digestbytes ELSE '
            . self::bytes_sql($alias) . ' END';
    }

    /**
     * The sittings a condition selects, in id order, batch by batch.
     *
     * @param string $where A condition on local_catquizlab_attempt, aliased "a"; named parameters only.
     * @param mixed[] $params Its parameters.
     * @param string $fields What to read, aliased: "a.id" first.
     * @param string $join Joins for the fields (applied when the rows are read, not when they are chosen).
     * @param bool $digests Whether the fields are {@see digest_fields()}: the budget is then counted in their bytes.
     * @param bool $byrun In the order of the runs, then of the sittings: a selection of many small runs in few batches.
     * @return \Generator<array<int, \stdClass>> Batches keyed by sitting id.
     */
    public static function batches(
        string $where,
        array $params,
        string $fields,
        string $join = '',
        bool $digests = false,
        bool $byrun = false
    ): \Generator {
        global $DB;

        if ($byrun) {
            yield from self::batches_by_run($where, $params, $fields, $join, $digests);
            return;
        }
        $lastid = 0;
        $sizesql = $digests ? self::digest_bytes_sql('a') : self::bytes_sql('a');
        do {
            $sizes = $DB->get_records_sql_menu(
                'SELECT a.id, ' . $sizesql . ' AS bytes
                   FROM {local_catquizlab_attempt} a
                  WHERE (' . $where . ') AND a.id > :tracereaderlastid
               ORDER BY a.id ASC',
                $params + ['tracereaderlastid' => $lastid],
                0,
                self::ROWS
            );
            foreach (self::chunks($sizes, self::$budget ?? self::BYTES) as $ids) {
                // A group is a run of consecutive ids of the selection: read as a range under the same condition,
                // which the database answers from the primary key like the batches before (a list of five hundred
                // ids made the PostgreSQL pass more than twice as slow).
                $rows = $DB->get_records_sql(
                    'SELECT ' . $fields . ' FROM {local_catquizlab_attempt} a ' . $join
                    . ' WHERE (' . $where . ') AND a.id >= :tracereaderfirst AND a.id <= :tracereaderlast'
                    . ' ORDER BY a.id ASC',
                    $params + ['tracereaderfirst' => reset($ids), 'tracereaderlast' => end($ids)]
                );
                $bytes = 0;
                foreach ($ids as $id) {
                    $bytes += (int) $sizes[$id];
                }
                self::$largest = max(self::$largest, $bytes);
                self::$read += $bytes;
                self::$batches++;
                yield $rows;
            }
            if ($sizes !== []) {
                $lastid = (int) array_key_last($sizes);
            }
        } while (count($sizes) === self::ROWS);
    }

    /**
     * batches() over the runs of a selection, run by run and within a run by sitting, a batch holding the end of one run
     * and the beginning of the next (#199 AK02: a selection of a hundred runs of ten sittings was a hundred batches).
     *
     * @param string $where The condition.
     * @param mixed[] $params Its parameters.
     * @param string $fields The fields.
     * @param string $join A join.
     * @param bool $digests Whether digests are read.
     * @return \Generator<array<int, \stdClass>>
     */
    protected static function batches_by_run(
        string $where,
        array $params,
        string $fields,
        string $join,
        bool $digests
    ): \Generator {
        global $DB;

        $sizesql = $digests ? self::digest_bytes_sql('a') : self::bytes_sql('a');
        // The runs in spans of about a window's sittings: each span is sorted once, not all the rest for every window.
        $spans = [];
        $from = 0;
        $window = self::$window ?? self::WINDOW;
        $n = $window;
        $counts = $DB->get_records_sql_menu(
            'SELECT a.runid, COUNT(1) AS n FROM {local_catquizlab_attempt} a WHERE (' . $where . ')
           GROUP BY a.runid ORDER BY a.runid ASC',
            $params
        );
        foreach ($counts as $runid => $count) {
            if ($n + (int) $count > $window) {
                $from = (int) $runid;
                $n = 0;
            }
            $spans[$from] = (int) $runid;
            $n += (int) $count;
        }
        foreach ($spans as $from => $to) {
            [$lastrun, $lastid] = [$from, 0];
            do {
                $rows = $DB->get_records_sql(
                    'SELECT a.id, a.runid, ' . $sizesql . ' AS bytes
                       FROM {local_catquizlab_attempt} a
                      WHERE (' . $where . ') AND a.runid >= :trrun AND a.runid <= :trspan
                        AND (a.runid > :trrunagain OR a.id > :trid)
                   ORDER BY a.runid ASC, a.id ASC',
                    $params + ['trrun' => $lastrun, 'trspan' => $to, 'trrunagain' => $lastrun, 'trid' => $lastid],
                    0,
                    $window
                );
                $sizes = array_map(static fn(\stdClass $r): int => (int) $r->bytes, $rows);
                foreach (self::chunks($sizes, self::$budget ?? self::BYTES, self::ROWS) as $ids) {
                    [$first, $last] = [(int) reset($ids), (int) end($ids)];
                    [$firstrun, $endrun] = [(int) $rows[$first]->runid, (int) $rows[$last]->runid];
                    $batch = $DB->get_records_sql(
                        'SELECT ' . $fields . ' FROM {local_catquizlab_attempt} a ' . $join
                        . ' WHERE (' . $where . ') AND a.runid >= :trfrom AND a.runid <= :trto'
                        . ' AND (a.runid > :trfirstrun OR a.id >= :trfirst) AND (a.runid < :trlastrun OR a.id <= :trlast)'
                        . ' ORDER BY a.runid ASC, a.id ASC',
                        $params + ['trfrom' => $firstrun, 'trto' => $endrun, 'trfirstrun' => $firstrun, 'trfirst' => $first,
                            'trlastrun' => $endrun, 'trlast' => $last]
                    );
                    $bytes = array_sum(array_intersect_key($sizes, array_flip($ids)));
                    self::$largest = max(self::$largest, $bytes);
                    self::$read += $bytes;
                    self::$batches++;
                    yield $batch;
                }
                if ($rows !== []) {
                    $lastid = (int) array_key_last($rows);
                    $lastrun = (int) $rows[$lastid]->runid;
                }
            } while (count($rows) === $window);
        }
    }

    /**
     * Split sittings into consecutive groups of at most a budget of bytes each, one oversized sitting alone.
     *
     * @param mixed[] $sizes Sitting id => bytes, in id order.
     * @param int $budget Bytes a group may hold.
     * @param int $most Sittings a group may hold.
     * @return int[][] Groups of ids.
     */
    public static function chunks(array $sizes, int $budget, int $most = PHP_INT_MAX): array {
        $groups = [];
        $group = [];
        $bytes = 0;
        foreach ($sizes as $id => $size) {
            $size = max(0, (int) $size);
            if ($group !== [] && ($bytes + $size > $budget || count($group) >= $most)) {
                $groups[] = $group;
                $group = [];
                $bytes = 0;
            }
            $group[] = (int) $id;
            $bytes += $size;
        }
        if ($group !== []) {
            $groups[] = $group;
        }

        return $groups;
    }

    /**
     * What this request has read: the largest batch and the total, in bytes of trace.
     *
     * @return array{largest: int, read: int, batches: int}
     */
    public static function figures(): array {
        return ['largest' => self::$largest, 'read' => self::$read, 'batches' => self::$batches];
    }

    /**
     * Forget the figures (tests).
     *
     * @return void
     */
    public static function reset(): void {
        self::$largest = 0;
        self::$read = 0;
        self::$batches = 0;
        self::$budget = null;
        self::$window = null;
    }
}
