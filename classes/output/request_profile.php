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

namespace local_catquizlab\output;

use local_catquizlab\local\resource_guard;
use local_catquizlab\local\result_snapshots;
use local_catquizlab\local\results_query;
use local_catquizlab\local\sql_statistics;
use local_catquizlab\local\trace_reader;

/**
 * What a results request took, step by step: for administrators, with ?profile=1 (#147, AK3).
 *
 * The same figures the fatal-error line carries, for a request that did not fail: each phase and step of the page
 * with its time, its database queries and the peak memory at its end; the passes over the selection, the bytes read,
 * the sittings read one at a time; and the process's memory as the system sees it. A measurement on the live server
 * is then one page load, in the web server's own PHP.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_profile {
    /** @var array<string, array<string, mixed>>|null The database's statement statistics when the request began. */
    protected static ?array $before = null;

    /** @var mixed The site's own setting of the performance details, put back before the page ends. */
    protected static mixed $perfdebug = null;

    /** @var int Statements listed. */
    protected const LISTED = 15;

    /**
     * Begin a profile: what Moodle's caches do is counted from here on, and the database's statistics are read once.
     *
     * @return void
     */
    public static function begin(): void {
        global $CFG;

        // Moodle counts the use of a cache only where the performance details are asked for; the page does not show them.
        self::$perfdebug = $CFG->perfdebug ?? null;
        $CFG->perfdebug = max(15, (int) $CFG->perfdebug);
        self::$before = sql_statistics::read();
    }

    /**
     * The uses of Moodle's caches by this request, added up; nothing named by a key.
     *
     * @return array<string, int>
     */
    protected static function cache_facts(): array {
        $out = ['cachehits' => 0, 'cachemisses' => 0, 'cachesets' => 0];
        foreach (\cache_helper::get_stats() as $definition) {
            foreach ((array) ($definition['stores'] ?? []) as $store) {
                $out['cachehits'] += (int) ($store['hits'] ?? 0);
                $out['cachemisses'] += (int) ($store['misses'] ?? 0);
                $out['cachesets'] += (int) ($store['sets'] ?? 0);
            }
        }

        return $out;
    }

    /**
     * The statements the database served since the request began, by their normalised text: calls, rows, time and tables.
     * They are the whole database's of that time, and said to be.
     *
     * @return string
     */
    protected static function statements(): string {
        $component = 'local_catquizlab';
        $after = self::$before === null ? null : sql_statistics::read();
        if (self::$before === null || $after === null) {
            return \html_writer::tag('p', get_string('profile:nostatements', $component), ['class' => 'small text-muted']);
        }
        $between = sql_statistics::between(self::$before, $after);
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = [get_string('profile:fingerprint', $component), get_string('profile:calls', $component),
            get_string('profile:rows', $component), get_string('profile:ms', $component),
            get_string('profile:tables', $component), get_string('profile:statement', $component)];
        foreach (array_slice($between, 0, self::LISTED, true) as $key => $row) {
            $table->data[] = [s($key), $row['calls'], $row['rows'], format_float($row['ms'], 1),
                s(implode(', ', sql_statistics::tables($row['sql']))),
                \html_writer::tag('code', s($row['sql']), ['class' => 'small'])];
        }

        return \html_writer::tag('p', get_string('profile:statements', $component, (object) ['n' => count($between),
            'listed' => min(self::LISTED, count($between))]), ['class' => 'small text-muted mt-3',
                'data-region' => 'catquizlab-profile-statements'])
            . accessible_table::render($table);
    }

    /**
     * The profile as a table, folded.
     *
     * @return string
     */
    public static function render(): string {
        global $CFG, $DB;

        if (self::$before !== null || self::$perfdebug !== null) {
            $CFG->perfdebug = self::$perfdebug;
        }

        $component = 'local_catquizlab';
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->head = [
            get_string('profile:step', $component),
            get_string('profile:ms', $component),
            get_string('profile:queries', $component),
            get_string('profile:peak', $component),
        ];
        foreach (resource_guard::marks() as $name => $mark) {
            $table->data[] = [s($name), $mark['ms'], $mark['queries'], resource_guard::megabytes($mark['peak'])];
        }
        $read = trace_reader::figures();
        $started = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        $facts = [
            'php' => PHP_VERSION . ' ' . PHP_SAPI,
            'db' => $DB->get_dbfamily(),
            'memorylimit' => (string) ini_get('memory_limit'),
            'maxexec' => (string) ini_get('max_execution_time'),
            'runtime' => (int) round(1000 * (microtime(true) - $started)) . ' ms',
            'queries' => (int) $DB->perf_get_queries(),
            'peak' => resource_guard::megabytes(memory_get_peak_usage()),
            'passes' => results_query::$passes,
            'onebyone' => results_query::$detailqueries,
            'read' => resource_guard::megabytes((int) $read['read']),
            'batches' => (int) $read['batches'],
            'largestbatch' => resource_guard::megabytes((int) $read['largest']),
            // What the page took from a store instead of computing it, and what the database did for it (#199 AK01).
            'snapshothits' => result_snapshots::$figures['hit'],
            'snapshotmisses' => result_snapshots::$figures['miss'],
            'dbreads' => (int) $DB->perf_get_reads(),
            'dbwrites' => (int) $DB->perf_get_writes(),
            'dbtime' => (int) round(1000 * $DB->perf_get_queries_time()) . ' ms',
        ] + self::cache_facts() + resource_guard::process_memory();
        $statements = self::statements();
        $summary = [];
        foreach ($facts as $name => $value) {
            $summary[] = $name . '=' . $value;
        }

        return \html_writer::tag(
            'details',
            \html_writer::tag('summary', get_string('profile:heading', $component))
            . \html_writer::tag('p', get_string('profile:explain', $component), ['class' => 'small text-muted'])
            . \html_writer::tag('p', s(implode(' · ', $summary)), ['class' => 'small', 'data-region' => 'catquizlab-profile-facts'])
            . accessible_table::render($table) . $statements,
            ['class' => 'mt-4', 'data-region' => 'catquizlab-profile', 'data-facts' => json_encode($facts),
                'data-marks' => json_encode(resource_guard::marks())]
        );
    }
}
