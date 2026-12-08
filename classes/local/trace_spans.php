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
 * Every span of the engine's request traces, taken apart by name, by question position and in time (#177, 0.7.89).
 *
 * Until 0.7.88 the trace report summarised three spans (strategy, strategy:select_question, pool:cache_lookup). The
 * CLARA analysis of 30.11.2026 needed all of them: the pool reload (pool:query) of two waves, the host's QUBA load and
 * save, progress and feedback, each growing with the question position. Here, from the traces as the engine stored
 * them, nothing estimated:
 *
 * - per trace and span name, the spans of that name summed (a request may load the QUBA twice), their queries, memory
 *   growth and the highest peak;
 * - per span name over the traces that have it: count, mean, quantiles, maximum of the summed time and of its queries;
 * - per question-position bucket (2–100 … 2001–2500, beyond): medians of request time, queries, PHP peak and of the
 *   larger spans;
 * - a least-squares line of the request's queries against the question position (descriptive, not a cause);
 * - the pool reloads in time: per minute, how many traces reloaded the pool (a cache stampede shows as a wave).
 *
 * A value the engine did not write is missing, never zero: a span without "queries" adds nothing to the query sum,
 * and a sum of none is null.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class trace_spans {
    /** @var array<int, int> The question-position buckets: lower bound => upper bound (inclusive). */
    public const BUCKETS = [1 => 100, 101 => 250, 251 => 625, 626 => 1000, 1001 => 1500, 1501 => 2000, 2001 => 2500,
        2501 => PHP_INT_MAX];

    /**
     * One trace's spans, by name.
     *
     * @param array<mixed> $spans The decoded spans of a trace.
     * @return array<string, array{n: int, ms: float, queries: ?int, memdeltakb: ?float, peakkb: ?float,
     *     meta: array<string, array<string, int>>}>
     */
    public static function per_trace(array $spans): array {
        $named = [];
        foreach ($spans as $span) {
            if (!is_array($span) || !isset($span['name'])) {
                continue;
            }
            $name = (string) $span['name'];
            $row = $named[$name] ?? ['n' => 0, 'ms' => 0.0, 'queries' => null, 'memdeltakb' => null, 'peakkb' => null,
                'meta' => []];
            $row['n']++;
            if (isset($span['ms']) && is_numeric($span['ms'])) {
                $row['ms'] += (float) $span['ms'];
            }
            if (isset($span['queries']) && is_numeric($span['queries'])) {
                $row['queries'] = (int) ($row['queries'] ?? 0) + (int) $span['queries'];
            }
            if (isset($span['memdeltakb']) && is_numeric($span['memdeltakb'])) {
                $row['memdeltakb'] = (float) ($row['memdeltakb'] ?? 0) + (float) $span['memdeltakb'];
            }
            foreach (['peakkb', 'memorypeakkb'] as $peak) {
                $value = $span[$peak] ?? $span['meta'][$peak] ?? null;
                if (is_numeric($value)) {
                    $row['peakkb'] = max((float) ($row['peakkb'] ?? 0), (float) $value);
                }
            }
            // Short labels the engine counts by (pool_cache: hit/miss): how often each, per name.
            foreach ((array) ($span['meta'] ?? []) as $key => $value) {
                if (is_string($value) && strlen($value) <= 32 && in_array($key, ['pool_cache', 'reason', 'result'], true)) {
                    $row['meta'][$key][$value] = ($row['meta'][$key][$value] ?? 0) + 1;
                }
            }
            $named[$name] = $row;
        }

        return $named;
    }

    /**
     * The summaries over the traces of a window.
     *
     * @param array<mixed> $rows One per trace: id, time (unix), kind, position (question number, null when unknown),
     *     requestms (null when unknown), dbqueries (null when unknown), spans (per_trace()).
     * @return array{spans: array<mixed>, buckets: array<mixed>, regression: ?array<mixed>, poolwaves: array<mixed>,
     *     quantile: string}
     */
    public static function summary(array $rows): array {
        $ms = [];
        $queries = [];
        $peaks = [];
        foreach ($rows as $row) {
            foreach ($row['spans'] as $name => $span) {
                $ms[$name][] = $span['ms'];
                if ($span['queries'] !== null) {
                    $queries[$name][] = (float) $span['queries'];
                }
                if ($span['peakkb'] !== null) {
                    $peaks[$name][] = $span['peakkb'];
                }
            }
        }
        $spans = [];
        ksort($ms);
        foreach ($ms as $name => $values) {
            $spans[$name] = ['traces' => count($values), 'ms' => self::stats($values),
                'queries' => isset($queries[$name]) ? self::stats($queries[$name]) : null,
                'peakkbmax' => isset($peaks[$name]) ? max($peaks[$name]) : null];
        }

        return ['spans' => $spans, 'buckets' => self::buckets($rows), 'regression' => self::regression($rows),
            'poolwaves' => self::pool_waves($rows), 'quantile' => 'nearest-rank'];
    }

    /**
     * Medians per question-position bucket.
     *
     * @param array<mixed> $rows As summary().
     * @return array<string, array<mixed>> "low–high" => n, requestms, dbqueries, peakkb and the medians of the spans present.
     */
    public static function buckets(array $rows): array {
        $out = [];
        foreach (self::BUCKETS as $low => $high) {
            $in = array_filter($rows, static fn(array $r): bool => $r['position'] !== null && $r['position'] >= $low
                && $r['position'] <= $high);
            if ($in === []) {
                continue;
            }
            $label = $high === PHP_INT_MAX ? "{$low}+" : "{$low}–{$high}";
            $spanms = [];
            $peak = [];
            foreach ($in as $row) {
                foreach ($row['spans'] as $name => $span) {
                    $spanms[$name][] = $span['ms'];
                }
                $peak[] = $row['spans']['request']['peakkb'] ?? null;
            }
            $out[$label] = [
                'n' => count($in),
                'requestms' => self::median(array_column($in, 'requestms')),
                'dbqueries' => self::median(array_column($in, 'dbqueries')),
                'peakkb' => self::median($peak),
                'spans' => array_map([self::class, 'median'], $spanms),
            ];
        }

        return $out;
    }

    /**
     * A least-squares line of the request's queries against the question position: descriptive, not a cause.
     *
     * @param array<mixed> $rows As summary().
     * @return array{n: int, intercept: float, slope: float}|null Null with fewer than two positions.
     */
    public static function regression(array $rows): ?array {
        $points = array_values(array_filter($rows, static fn(array $r): bool => $r['position'] !== null
            && $r['dbqueries'] !== null));
        $n = count($points);
        if ($n < 2) {
            return null;
        }
        $mx = array_sum(array_column($points, 'position')) / $n;
        $my = array_sum(array_column($points, 'dbqueries')) / $n;
        $sxy = 0.0;
        $sxx = 0.0;
        foreach ($points as $p) {
            $sxy += ($p['position'] - $mx) * ($p['dbqueries'] - $my);
            $sxx += ($p['position'] - $mx) ** 2;
        }
        if ($sxx == 0.0) {
            return null;
        }
        $slope = $sxy / $sxx;

        return ['n' => $n, 'intercept' => $my - $slope * $mx, 'slope' => $slope];
    }

    /**
     * The pool reloads in time: per minute, the traces that reloaded the pool (span pool:query), and their time.
     *
     * @param array<mixed> $rows As summary().
     * @return array<int, array{minute: string, traces: int, ms: float}> In time order; minutes without reload left out.
     */
    public static function pool_waves(array $rows): array {
        $waves = [];
        foreach ($rows as $row) {
            if (!isset($row['spans']['pool:query'])) {
                continue;
            }
            $minute = intdiv((int) $row['time'], 60) * 60;
            $waves[$minute] = $waves[$minute] ?? ['minute' => gmdate('Y-m-d\TH:i\Z', $minute), 'traces' => 0, 'ms' => 0.0];
            $waves[$minute]['traces']++;
            $waves[$minute]['ms'] += $row['spans']['pool:query']['ms'];
        }
        ksort($waves);

        return array_values($waves);
    }

    /**
     * The median of the known values, null when none is known.
     *
     * @param array<mixed> $values Values, null for unknown.
     * @return float|null
     */
    public static function median(array $values): ?float {
        $known = array_values(array_map('floatval', array_filter($values, static fn($v): bool => $v !== null)));
        if ($known === []) {
            return null;
        }
        sort($known);
        $n = count($known);

        $half = intdiv($n, 2);
        return $n % 2 === 1 ? $known[$half] : ($known[$half - 1] + $known[$half]) / 2;
    }

    /**
     * Count, mean, standard deviation, a 95 % interval of the mean, nearest-rank quantiles and maximum of all values.
     *
     * @param float[] $values The values.
     * @return array{n: int, mean: float, sd: float, cilow: float, cihigh: float, p50: float, p95: float, p99: float,
     *     max: float}
     */
    public static function stats(array $values): array {
        $values = array_map('floatval', $values);
        sort($values);
        $n = count($values);
        $mean = array_sum($values) / max(1, $n);
        $var = $n > 1 ? array_sum(array_map(static fn(float $v): float => ($v - $mean) ** 2, $values)) / ($n - 1) : 0.0;
        $sd = sqrt($var);
        // 1.96 for large samples; for small ones Student's t at 97.5 %, read from a short table.
        $t = $n >= 120 ? 1.96 : ([2 => 12.71, 3 => 4.30, 4 => 3.18, 5 => 2.78, 6 => 2.57, 8 => 2.36, 10 => 2.26,
            15 => 2.14, 20 => 2.09, 30 => 2.05, 60 => 2.00][array_reduce(
                [2, 3, 4, 5, 6, 8, 10, 15, 20, 30, 60],
                static fn(int $c, int $k): int => $n >= $k ? $k : $c,
                2
            )]);
        $half = $n > 1 ? $t * $sd / sqrt($n) : 0.0;
        $q = static fn(float $p): float => $n === 0 ? 0.0 : $values[(int) min($n - 1, max(0, ceil($p * $n) - 1))];

        return ['n' => $n, 'mean' => $mean, 'sd' => $sd, 'cilow' => $mean - $half, 'cihigh' => $mean + $half,
            'p50' => $q(0.5), 'p95' => $q(0.95), 'p99' => $q(0.99), 'max' => $n === 0 ? 0.0 : $values[$n - 1]];
    }
}
