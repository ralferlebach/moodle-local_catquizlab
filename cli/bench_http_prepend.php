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
 * Loaded before every request of a benchmark's own web server (auto_prepend_file), and by nothing else: at the end of the
 * request one JSON line to CATQUIZLAB_BENCH_LOG with the script, its time and peak memory, the database reads, writes and
 * time, the bytes of traces and digests read, Moodle's caches and the snapshots used. No user, no parameters, no
 * session. Without the variable it does nothing. See cli/bench_http.php.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal,moodle.Files.RequireLogin
$catquizlabbenchlog = getenv('CATQUIZLAB_BENCH_LOG');
if (PHP_SAPI !== 'cli' && is_string($catquizlabbenchlog) && $catquizlabbenchlog !== '') {
    $catquizlabbenchstart = microtime(true);
    register_shutdown_function(static function () use ($catquizlabbenchlog, $catquizlabbenchstart): void {
        $db = $GLOBALS['DB'] ?? null;
        $figures = class_exists('\local_catquizlab\local\result_snapshots', false)
            ? \local_catquizlab\local\result_snapshots::$figures : [];
        file_put_contents($catquizlabbenchlog, json_encode([
            'script' => $_SERVER['SCRIPT_NAME'] ?? '',
            'ms' => round((microtime(true) - $catquizlabbenchstart) * 1000, 1),
            'mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            'reads' => $db instanceof \moodle_database ? $db->perf_get_reads() : 0,
            'writes' => $db instanceof \moodle_database ? $db->perf_get_writes() : 0,
            'dbms' => $db instanceof \moodle_database ? round($db->perf_get_queries_time() * 1000, 1) : 0,
            'hit' => $figures['hit'] ?? 0,
            'miss' => $figures['miss'] ?? 0,
            // Bytes of the sittings' traces and digests as the reader took them from the database: not blocks, not rows.
            'tracebytes' => class_exists('\local_catquizlab\local\trace_reader', false)
                ? \local_catquizlab\local\trace_reader::figures()['read'] : 0,
        ]) . "\n", FILE_APPEND | LOCK_EX);
    });
}
