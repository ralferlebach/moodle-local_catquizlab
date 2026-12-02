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

namespace local_catquizlab;

use local_catquizlab\local\queue_simulation;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\queue_simulation::class)]
/**
 * The forecast's queue against a ground truth (order of 01.12.2026 §4.3, #181): experiment 27 — six strategies of
 * 1000 sittings, CLASSIC with 2500 questions —, 100 slots, the population guard at 50 per run, CLASSIC sittings in
 * flight, a late group of retries, interleaved claim order; played once by queue_simulation (cohorts) and once by a
 * reference written here sitting by sitting, slot by slot. The two must agree to the second; the overlap must beat a
 * strictly serial plan and the CLASSIC tail must decide the end.
 *
 * Deterministic: no database, no clock.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\queue_simulation
 */
final class queue_ground_truth_test extends \basic_testcase {
    /** @var float The clock. */
    protected const NOW = 1000000.0;

    /**
     * The reference: every sitting on its own, every slot on its own, the claim rule written out again.
     *
     * @param int $slots Slots.
     * @param array $runs Run id => mean, rank, scope, inflight ([left, n] list).
     * @param array $caps Scope => cap.
     * @param array $groups Claim order: runid, due, n, units.
     * @return array<int, float> Run id => its last sitting's end.
     */
    protected function reference(int $slots, array $runs, array $caps, array $groups): array {
        $ends = [];
        $busy = [];
        $inplay = [];
        $end = [];
        foreach ($runs as $runid => $run) {
            foreach ($run['inflight'] as [$left, $n]) {
                for ($i = 0; $i < $n; $i++) {
                    $busy[] = ['end' => self::NOW + $left, 'runid' => $runid];
                    if ($run['scope'] !== null) {
                        $inplay[$run['scope']] = ($inplay[$run['scope']] ?? 0) + 1;
                    }
                    $end[$runid] = max($end[$runid] ?? 0.0, self::NOW + $left);
                }
            }
        }
        $queue = [];
        foreach ($groups as $g) {
            for ($i = 0; $i < $g['n']; $i++) {
                $queue[] = ['runid' => $g['runid'], 'due' => (float) $g['due'],
                    'seconds' => $runs[$g['runid']]['mean'] * $g['units'] / $g['n']];
            }
        }
        $t = self::NOW;
        while ($queue !== [] || $busy !== []) {
            foreach ($busy as $k => $b) {
                if ($b['end'] <= $t) {
                    $scope = $runs[$b['runid']]['scope'];
                    if ($scope !== null) {
                        $inplay[$scope]--;
                    }
                    unset($busy[$k]);
                }
            }
            $rank = null;
            foreach (array_merge($queue, $busy) as $x) {
                $rank = $rank === null ? $runs[$x['runid']]['rank'] : min($rank, $runs[$x['runid']]['rank']);
            }
            foreach ($queue as $k => $s) {
                if (count($busy) >= $slots) {
                    break;
                }
                $scope = $runs[$s['runid']]['scope'];
                if (
                    $runs[$s['runid']]['rank'] !== $rank || $s['due'] > $t
                        || ($scope !== null && ($inplay[$scope] ?? 0) >= ($caps[$scope] ?? 0))
                ) {
                    continue;
                }
                $busy[] = ['end' => $t + $s['seconds'], 'runid' => $s['runid']];
                if ($scope !== null) {
                    $inplay[$scope] = ($inplay[$scope] ?? 0) + 1;
                }
                $end[$s['runid']] = max($end[$s['runid']] ?? 0.0, $t + $s['seconds']);
                unset($queue[$k]);
            }
            // The next moment anything can change: an end, or a due time ahead.
            $next = null;
            foreach ($busy as $b) {
                $next = $next === null ? $b['end'] : min($next, $b['end']);
            }
            foreach ($queue as $s) {
                if ($s['due'] > $t) {
                    $next = $next === null ? $s['due'] : min($next, $s['due']);
                }
            }
            if ($next === null || $next <= $t) {
                break;
            }
            $t = $next;
        }

        return $end;
    }

    /**
     * Experiment 27 as the queue holds it.
     *
     * @param bool $guard With the population guard at 50 per run (false: switched off, 0).
     * @return array{0: array, 1: array, 2: array}
     */
    protected function experiment27(bool $guard): array {
        $means = [1 => 7500.0, 2 => 60.0, 3 => 75.0, 4 => 90.0, 5 => 45.0, 6 => 120.0];
        $runs = [];
        $caps = [];
        foreach ($means as $runid => $mean) {
            $runs[$runid] = ['mean' => $mean, 'rank' => 0, 'scope' => $guard ? 'run:' . $runid : null, 'inflight' => []];
            if ($guard) {
                $caps['run:' . $runid] = 50;
            }
        }
        // 50 CLASSIC sittings in flight, 3000 s left; the rest queued, interleaved in claim order.
        $runs[1]['inflight'] = [[3000.0, 50]];
        $groups = [['runid' => 1, 'due' => 0, 'n' => 400, 'units' => 400.0]];
        foreach ([2, 3, 4, 5, 6] as $runid) {
            $groups[] = ['runid' => $runid, 'due' => 0, 'n' => 500, 'units' => 500.0];
        }
        $groups[] = ['runid' => 1, 'due' => 0, 'n' => 550, 'units' => 550.0];
        foreach ([2, 3, 4, 5, 6] as $runid) {
            $groups[] = ['runid' => $runid, 'due' => 0, 'n' => 480, 'units' => 480.0];
        }
        // Late retries: 20 per short run, due in 20 000 s; one of them keeping half its questions (credit 0.5).
        foreach ([2, 3, 4, 5, 6] as $runid) {
            $groups[] = ['runid' => $runid, 'due' => self::NOW + 20000, 'n' => 20, 'units' => $runid === 2 ? 19.5 : 20.0];
        }

        return [$runs, $caps, $groups];
    }

    /**
     * With the guard: the simulation and the reference agree for every run; CLASSIC plays 50 at a time and its tail
     * decides the end; the short runs finish on the other 50 slots long before; overlapping beats strictly serial.
     *
     * @return void
     */
    public function test_experiment_27_with_the_guard_matches_the_ground_truth(): void {
        [$runs, $caps, $groups] = $this->experiment27(true);
        $sim = queue_simulation::run(self::NOW, 100, $runs, $caps, $groups);
        $truth = $this->reference(100, $runs, $caps, $groups);
        $this->assertTrue($sim['complete']);
        foreach ($truth as $runid => $end) {
            $this->assertEqualsWithDelta($end, $sim['runs'][$runid]['end'], 1e-6, "run {$runid}");
        }
        // CLASSIC: 50 in flight end at +3000, then 950 more at 50 at a time: 19 waves of 7500 s.
        $this->assertEqualsWithDelta(self::NOW + 3000 + 19 * 7500, $sim['runs'][1]['end'], 1e-6);
        foreach ([2, 3, 4, 5, 6] as $runid) {
            $this->assertLessThan($sim['runs'][1]['end'], $sim['runs'][$runid]['end'], "short run {$runid} before the tail");
            $this->assertGreaterThanOrEqual(self::NOW + 20000, $sim['runs'][$runid]['end'], 'its late retries count');
        }
        // Strictly serial: one run after the other, each at its cap.
        $serial = 3000.0;
        foreach ($runs as $runid => $run) {
            $n = array_sum(array_column(array_filter($groups, static fn($g) => $g['runid'] === $runid), 'n'));
            $serial += ceil($n / 50) * $run['mean'];
        }
        $last = max(array_column($sim['runs'], 'end'));
        $this->assertLessThan(self::NOW + $serial, $last, 'overlapping is faster than strictly serial');
    }

    /**
     * Without the guard (minimum 0, order of 01.12.2026 §2.1): CLASSIC may take every free slot; still the same as the
     * ground truth, and its end earlier than with the guard.
     *
     * @return void
     */
    public function test_experiment_27_without_the_guard_matches_the_ground_truth(): void {
        [$runs, $caps, $groups] = $this->experiment27(false);
        $sim = queue_simulation::run(self::NOW, 100, $runs, $caps, $groups);
        $truth = $this->reference(100, $runs, $caps, $groups);
        foreach ($truth as $runid => $end) {
            $this->assertEqualsWithDelta($end, $sim['runs'][$runid]['end'], 1e-6, "run {$runid}");
        }
        [$gruns, $gcaps, $ggroups] = $this->experiment27(true);
        $guarded = queue_simulation::run(self::NOW, 100, $gruns, $gcaps, $ggroups);
        $this->assertLessThan($guarded['runs'][1]['end'], $sim['runs'][1]['end']);
    }
}
