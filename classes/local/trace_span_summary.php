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
 * The summaries of trace_spans::summary(), one trace at a time (CI 134224899386, 16.12.2026).
 *
 * The D1 cell classic-w30 at 625 answers left an empty trace report: about 19,000 traces whose spans the report kept
 * in full (41 KB per trace measured on the dev site, 11 KB of stored JSON each) went past the command line's 1024 MB,
 * and the PHP fatal went to /dev/null. This keeps only what the summaries are computed from — the values of each span
 * name, per question-position bucket the values the medians take, the position and query count of each trace for the
 * line, the pool reloads per minute — and gives the same result as summary() over all rows at once.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class trace_span_summary {
    /** @var array<string, float[]> Span name => summed time per trace. */
    private array $ms = [];
    /** @var array<string, float[]> Span name => queries per trace, where known. */
    private array $queries = [];
    /** @var array<string, float[]> Span name => peak per trace, where known. */
    private array $peaks = [];
    /** @var array<int, array<string, mixed>> Bucket lower bound => n, requestms[], dbqueries[], peakkb[], spans[name][]. */
    private array $buckets = [];
    /** @var float[] The question positions of traces that know their queries. */
    private array $positions = [];
    /** @var float[] Their queries, in the same order. */
    private array $dbqueries = [];
    /** @var array<int, array{minute: string, traces: int, ms: float}> Minute => pool reloads. */
    private array $waves = [];

    /**
     * Adds one trace.
     *
     * @param mixed[] $row id, time (unix), kind, position (null when unknown), requestms (null when unknown), dbqueries
     *     (null when unknown), spans (trace_spans::per_trace()).
     */
    public function add(array $row): void {
        foreach ($row['spans'] as $name => $span) {
            $this->ms[$name][] = $span['ms'];
            if ($span['queries'] !== null) {
                $this->queries[$name][] = (float) $span['queries'];
            }
            if ($span['peakkb'] !== null) {
                $this->peaks[$name][] = $span['peakkb'];
            }
        }
        $position = $row['position'];
        if ($position !== null) {
            foreach (trace_spans::BUCKETS as $low => $high) {
                if ($position < $low || $position > $high) {
                    continue;
                }
                $bucket = $this->buckets[$low] ?? ['n' => 0, 'requestms' => [], 'dbqueries' => [], 'peakkb' => [],
                    'spans' => []];
                $bucket['n']++;
                $bucket['requestms'][] = $row['requestms'];
                $bucket['dbqueries'][] = $row['dbqueries'];
                $bucket['peakkb'][] = $row['spans']['request']['peakkb'] ?? null;
                foreach ($row['spans'] as $name => $span) {
                    $bucket['spans'][$name][] = $span['ms'];
                }
                $this->buckets[$low] = $bucket;
                break;
            }
            if ($row['dbqueries'] !== null) {
                $this->positions[] = (float) $position;
                $this->dbqueries[] = (float) $row['dbqueries'];
            }
        }
        if (isset($row['spans']['pool:query'])) {
            $minute = intdiv((int) $row['time'], 60) * 60;
            $this->waves[$minute] = $this->waves[$minute]
                ?? ['minute' => gmdate('Y-m-d\TH:i\Z', $minute), 'traces' => 0, 'ms' => 0.0];
            $this->waves[$minute]['traces']++;
            $this->waves[$minute]['ms'] += $row['spans']['pool:query']['ms'];
        }
    }

    /**
     * The summaries, as trace_spans::summary() gives them.
     *
     * @return array{spans: array<mixed>, buckets: array<mixed>, regression: ?array<mixed>, poolwaves: array<mixed>,
     *     quantile: string}
     */
    public function result(): array {
        $spans = [];
        $ms = $this->ms;
        ksort($ms);
        foreach ($ms as $name => $values) {
            $peaks = $this->peaks[$name] ?? [];
            $spans[$name] = ['traces' => count($values), 'ms' => trace_spans::stats($values),
                'queries' => isset($this->queries[$name]) ? trace_spans::stats($this->queries[$name]) : null,
                'peakkbmax' => $peaks !== [] ? max($peaks) : null];
        }
        $buckets = [];
        foreach (trace_spans::BUCKETS as $low => $high) {
            if (!isset($this->buckets[$low])) {
                continue;
            }
            $bucket = $this->buckets[$low];
            $label = $high === PHP_INT_MAX ? "{$low}+" : "{$low}–{$high}";
            $buckets[$label] = [
                'n' => $bucket['n'],
                'requestms' => trace_spans::median($bucket['requestms']),
                'dbqueries' => trace_spans::median($bucket['dbqueries']),
                'peakkb' => trace_spans::median($bucket['peakkb']),
                'spans' => array_map([trace_spans::class, 'median'], $bucket['spans']),
            ];
        }
        $waves = $this->waves;
        ksort($waves);

        return ['spans' => $spans, 'buckets' => $buckets, 'regression' => $this->regression(),
            'poolwaves' => array_values($waves), 'quantile' => 'nearest-rank'];
    }

    /**
     * The least-squares line of the queries against the question position, as trace_spans::regression().
     *
     * @return array{n: int, intercept: float, slope: float}|null Null with fewer than two positions.
     */
    private function regression(): ?array {
        $n = count($this->positions);
        if ($n < 2) {
            return null;
        }
        $mx = array_sum($this->positions) / $n;
        $my = array_sum($this->dbqueries) / $n;
        $sxy = 0.0;
        $sxx = 0.0;
        foreach ($this->positions as $i => $x) {
            $sxy += ($x - $mx) * ($this->dbqueries[$i] - $my);
            $sxx += ($x - $mx) ** 2;
        }
        if ($sxx == 0.0) {
            return null;
        }
        $slope = $sxy / $sxx;

        return ['n' => $n, 'intercept' => $my - $slope * $mx, 'slope' => $slope];
    }
}
