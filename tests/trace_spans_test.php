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

namespace local_catquizlab;

use local_catquizlab\local\trace_spans;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\trace_spans::class)]
/**
 * Every span of the engine's traces, by name, position and time (#177, 0.7.89).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\trace_spans
 */
final class trace_spans_test extends \basic_testcase {
    /**
     * Spans of one name summed per request; what the engine did not write stays unknown, never zero.
     *
     * @return void
     */
    public function test_spans_of_a_name_are_summed_and_missing_values_stay_unknown(): void {
        $named = trace_spans::per_trace([
            ['name' => 'request', 'ms' => null, 'meta' => ['memorypeakkb' => 40960]],
            ['name' => 'host:quba_load', 'ms' => 100.0, 'queries' => 3, 'peakkb' => 30000],
            ['name' => 'host:quba_load', 'ms' => 150.5, 'queries' => 4, 'peakkb' => 35000],
            ['name' => 'pool:cache_lookup', 'ms' => 0.1, 'meta' => ['pool_cache' => 'miss']],
            ['name' => 'pool:cache_lookup', 'ms' => 0.1, 'meta' => ['pool_cache' => 'hit']],
            ['name' => 'strategy', 'ms' => 3200.0],
            ['no name'],
        ]);
        $this->assertSame(2, $named['host:quba_load']['n']);
        $this->assertSame(250.5, $named['host:quba_load']['ms']);
        $this->assertSame(7, $named['host:quba_load']['queries']);
        $this->assertSame(35000.0, $named['host:quba_load']['peakkb']);
        $this->assertSame(40960.0, $named['request']['peakkb']);
        $this->assertNull($named['strategy']['queries']);
        $this->assertSame(['pool_cache' => ['miss' => 1, 'hit' => 1]], $named['pool:cache_lookup']['meta']);
        $this->assertCount(4, $named);
    }

    /**
     * Buckets by question position, the queries' line against the position, the pool reloads by minute.
     *
     * @return void
     */
    public function test_buckets_line_and_pool_waves(): void {
        $rows = [];
        $t = 1796025600;
        foreach ([2, 50, 120, 700, 1200, 1800, 2400] as $i => $position) {
            $spans = ['request' => ['n' => 1, 'ms' => 0.0, 'queries' => null, 'memdeltakb' => null,
                'peakkb' => 30000.0 + $position, 'meta' => []],
                'strategy' => ['n' => 1, 'ms' => 3000.0, 'queries' => 10, 'memdeltakb' => null, 'peakkb' => null,
                'meta' => []]];
            if ($i < 3) {
                // Three requests within one minute reload the pool: a wave.
                $spans['pool:query'] = ['n' => 1, 'ms' => 10000.0, 'queries' => 1, 'memdeltakb' => null, 'peakkb' => null,
                    'meta' => []];
            }
            $rows[] = ['id' => $i + 1, 'time' => $t + $i * 5, 'kind' => 'next_item', 'position' => $position,
                'requestms' => 3000.0 + $position, 'dbqueries' => 100 + $position, 'spans' => $spans];
        }
        $rows[] = ['id' => 99, 'time' => $t, 'kind' => 'first_item', 'position' => null, 'requestms' => null,
            'dbqueries' => null, 'spans' => []];
        $summary = trace_spans::summary($rows);

        $this->assertSame(
            ['1–100', '101–250', '626–1000', '1001–1500', '1501–2000', '2001–2500'],
            array_keys($summary['buckets'])
        );
        $this->assertSame(2, $summary['buckets']['1–100']['n']);
        $this->assertSame(26.0 + 3000, $summary['buckets']['1–100']['requestms']);
        $this->assertEqualsWithDelta(1.0, $summary['regression']['slope'], 1e-9);
        $this->assertEqualsWithDelta(100.0, $summary['regression']['intercept'], 1e-9);
        $this->assertSame(7, $summary['regression']['n']);
        $this->assertSame([['minute' => '2026-11-30T08:00Z', 'traces' => 3, 'ms' => 30000.0]], $summary['poolwaves']);
        $this->assertSame(3, $summary['spans']['pool:query']['traces']);
        $this->assertSame(7, $summary['spans']['strategy']['traces']);
        $this->assertNull($summary['spans']['request']['queries']);
        $this->assertSame('nearest-rank', $summary['quantile']);
        $this->assertNull(trace_spans::median([null, null]));
        $this->assertNull(trace_spans::regression([]));
    }
}
