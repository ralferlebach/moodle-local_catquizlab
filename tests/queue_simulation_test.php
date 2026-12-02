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

use local_catquizlab\local\queue_simulation;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\queue_simulation::class)]
/**
 * The queue simulation against a slot-by-slot reference (#181 AK11, DoD06; 0.7.90).
 *
 * queue_simulation steps from one end of sittings to the next with counts. The reference here hands out one sitting
 * at a time to the slot free first, as job_claim does for each worker — a different way to the same schedule. Both
 * must give every run the same end and the same last claim.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\queue_simulation
 */
final class queue_simulation_test extends \basic_testcase {
    /**
     * The reference: one sitting at a time to the slot that is free first.
     *
     * @param float $now The clock.
     * @param int $slots Slots.
     * @param array $runs As queue_simulation::run().
     * @param array $caps As queue_simulation::run().
     * @param array $groups As queue_simulation::run().
     * @return array<int, array{end: ?float, lastclaim: ?float, fluid: float, blocked: int}>
     */
    protected function reference(float $now, int $slots, array $runs, array $caps, array $groups): array {
        $out = [];
        $free = array_fill(0, $slots, $now);
        // Bound by the processors: the work at $slots worker seconds a second, in the order handed out, none before due.
        $fluid = $now;
        // Every sitting handed out or in flight: [start, end, runid].
        $sittings = [];
        $slot = 0;
        foreach ($runs as $runid => $run) {
            $out[$runid] = ['end' => null, 'lastclaim' => null, 'fluid' => $now, 'blocked' => 0];
            foreach ($run['inflight'] as [$left, $n]) {
                for ($i = 0; $i < $n; $i++) {
                    $fluid += $left / $slots;
                    $free[$slot++] = $now + $left;
                    $sittings[] = [$now - 1, $now + $left, $runid];
                    $out[$runid]['end'] = max($out[$runid]['end'] ?? $now, $now + $left);
                }
            }
        }
        foreach ($out as $runid => $o) {
            $out[$runid]['fluid'] = $fluid;
        }
        $left = [];
        foreach ($groups as $i => $g) {
            $left[$i] = $g['n'];
        }
        while (true) {
            $s = array_keys($free, min($free))[0];
            $t = $free[$s];
            $inplay = array_filter($sittings, static fn(array $x): bool => $x[1] > $t);
            $rank = null;
            foreach ($groups as $i => $g) {
                if ($left[$i] > 0) {
                    $rank = min($rank ?? PHP_INT_MAX, $runs[$g['runid']]['rank']);
                }
            }
            foreach ($inplay as $x) {
                $rank = min($rank ?? PHP_INT_MAX, $runs[$x[2]]['rank']);
            }
            if ($rank === null) {
                break;
            }
            $picked = null;
            $wake = [];
            foreach ($groups as $i => $g) {
                if ($left[$i] === 0 || $runs[$g['runid']]['rank'] !== $rank) {
                    continue;
                }
                if ($g['due'] > $t) {
                    $wake[] = $g['due'];
                    continue;
                }
                $scope = $runs[$g['runid']]['scope'];
                if ($scope !== null) {
                    $count = count(array_filter($inplay, static fn(array $x): bool => $runs[$x[2]]['scope'] === $scope));
                    if ($count >= ($caps[$scope] ?? 0)) {
                        continue;
                    }
                }
                $picked = $i;
                break;
            }
            if ($picked !== null) {
                $g = $groups[$picked];
                $seconds = $runs[$g['runid']]['mean'] * $g['units'] / $g['n'];
                $left[$picked]--;
                $sittings[] = [$t, $t + $seconds, $g['runid']];
                $free[$s] = $t + $seconds;
                $out[$g['runid']]['lastclaim'] = $t;
                $fluid = max($fluid, $g['due']) + $seconds / $slots;
                $out[$g['runid']]['fluid'] = $fluid;
                $out[$g['runid']]['end'] = max($out[$g['runid']]['end'] ?? $t, $t + $seconds);
                continue;
            }
            foreach ($inplay as $x) {
                $wake[] = $x[1];
            }
            if ($wake === []) {
                foreach ($groups as $i => $g) {
                    $out[$g['runid']]['blocked'] += $left[$i];
                }
                break;
            }
            $free[$s] = min($wake);
        }

        return $out;
    }

    /**
     * A queue with nothing special: the runs one after the other in claim order, each on every slot.
     *
     * @return void
     */
    public function test_serial_runs_add_up(): void {
        $runs = [
            1 => ['mean' => 100.0, 'rank' => 0, 'scope' => null, 'inflight' => [[40.0, 2]]],
            2 => ['mean' => 10.0, 'rank' => 0, 'scope' => null, 'inflight' => []],
        ];
        $groups = [['runid' => 1, 'due' => 0, 'n' => 4, 'units' => 4.0], ['runid' => 2, 'due' => 0, 'n' => 6, 'units' => 6.0]];
        $sim = queue_simulation::run(0.0, 2, $runs, [], $groups)['runs'];
        // Run 1: its two in flight end at 40, its four queued in two waves: 140, 240. Run 2 after: 240 + 3 × 10.
        $this->assertEquals([240.0, 140.0], [$sim[1]['end'], $sim[1]['lastclaim']]);
        $this->assertEquals([270.0, 260.0], [$sim[2]['end'], $sim[2]['lastclaim']]);
        $reference = $this->reference(0.0, 2, $runs, [], $groups);
        $this->assertSame(['end' => 270.0, 'lastclaim' => 260.0, 'fluid' => 270.0, 'blocked' => 0], $reference[2]);
        // Bound by the processors: (2 × 40 + 4 × 100 + 6 × 10) / 2 = 270 s of work on two, run 1's share first.
        $this->assertEquals([240.0, 270.0], [$sim[1]['fluid'], $sim[2]['fluid']]);
    }

    /**
     * A guard scope that is full lets the next run in the line take the free slots meanwhile; a scope that hands out
     * nothing holds its run, and the next experiment waits behind it.
     *
     * @return void
     */
    public function test_a_full_scope_lets_the_next_run_take_the_free_slots(): void {
        $runs = [
            1 => ['mean' => 1000.0, 'rank' => 0, 'scope' => 'a', 'inflight' => []],
            2 => ['mean' => 10.0, 'rank' => 0, 'scope' => 'b', 'inflight' => []],
        ];
        $groups = [['runid' => 1, 'due' => 0, 'n' => 4, 'units' => 4.0], ['runid' => 2, 'due' => 0, 'n' => 20, 'units' => 20.0]];
        $sim = queue_simulation::run(0.0, 4, $runs, ['a' => 2, 'b' => 2], $groups)['runs'];
        // Run 1 plays two at a time: 2000. Run 2 on the other two slots meanwhile: ten waves of 10 s.
        $this->assertEquals(2000.0, $sim[1]['end']);
        $this->assertEquals(100.0, $sim[2]['end']);

        $runs[3] = ['mean' => 10.0, 'rank' => 1, 'scope' => null, 'inflight' => []];
        $groups[] = ['runid' => 3, 'due' => 0, 'n' => 1, 'units' => 1.0];
        $held = queue_simulation::run(0.0, 4, $runs, ['a' => 0, 'b' => 2], $groups);
        $this->assertFalse($held['complete']);
        $this->assertSame([4, 0, 1], [$held['runs'][1]['blocked'], $held['runs'][2]['blocked'], $held['runs'][3]['blocked']]);
        $this->assertNull($held['runs'][3]['end']);
    }

    /**
     * A retry not yet due keeps its place in the claim order; what is due behind it goes first meanwhile.
     *
     * @return void
     */
    public function test_a_retry_is_taken_at_its_place_once_due(): void {
        $runs = [
            1 => ['mean' => 10.0, 'rank' => 0, 'scope' => null, 'inflight' => []],
            2 => ['mean' => 10.0, 'rank' => 0, 'scope' => null, 'inflight' => []],
        ];
        $groups = [['runid' => 1, 'due' => 25, 'n' => 1, 'units' => 1.0], ['runid' => 2, 'due' => 0, 'n' => 5, 'units' => 5.0]];
        $sim = queue_simulation::run(0.0, 1, $runs, [], $groups)['runs'];
        // Run 2 at 0, 10, 20; the retry once due, at the next free slot (30); run 2's last two after it.
        $this->assertEquals([40.0, 30.0], [$sim[1]['end'], $sim[1]['lastclaim']]);
        $this->assertEquals(60.0, $sim[2]['end']);

        // A retry due long after everything else: bound by the processors too, it is not done before it is due plus
        // its own time (until 0.7.90's first draft: 60 s of work over the slots, done "at 60 s").
        $groups[0]['due'] = 1000;
        $sim = queue_simulation::run(0.0, 2, $runs, [], $groups, 2.0)['runs'];
        $this->assertEquals([1010.0, 1000.0, 1005.0], [$sim[1]['end'], $sim[1]['lastclaim'], $sim[1]['fluid']]);
    }

    /**
     * Seeded queues of every kind against the reference: slots, ranks, scopes and caps, sittings in flight, retries,
     * credit. Each run's end, last claim and sittings never handed out are the same.
     *
     * @return void
     */
    public function test_the_same_schedule_as_one_sitting_at_a_time(): void {
        mt_srand(181);
        for ($case = 0; $case < 300; $case++) {
            $slots = mt_rand(1, 9);
            $runs = [];
            $groups = [];
            $free = $slots;
            $nruns = mt_rand(1, 4);
            for ($r = 1; $r <= $nruns; $r++) {
                $inflight = [];
                if ($free > 0 && mt_rand(0, 1)) {
                    $n = mt_rand(1, $free);
                    $free -= $n;
                    $inflight[] = [(float) mt_rand(0, 50), $n];
                }
                $runs[$r] = ['mean' => (float) [5, 10, 30, 60][mt_rand(0, 3)], 'rank' => mt_rand(0, 1),
                    'scope' => [null, 'a', 'b', 'a'][mt_rand(0, 3)], 'inflight' => $inflight];
                for ($g = mt_rand(0, 3); $g > 0; $g--) {
                    $n = mt_rand(1, 12);
                    $groups[] = ['runid' => $r, 'due' => mt_rand(0, 2) ? 0 : mt_rand(1, 120), 'n' => $n,
                        'units' => (float) ($n - (mt_rand(0, 3) ? 0 : mt_rand(0, $n - 1)))];
                }
            }
            // Claim order: by rank, then as listed.
            usort($groups, static fn(array $a, array $b): int => $runs[$a['runid']]['rank'] <=> $runs[$b['runid']]['rank']);
            $caps = ['a' => mt_rand(0, 4), 'b' => mt_rand(1, 6)];
            $result = queue_simulation::run(0.0, $slots, $runs, $caps, $groups);
            $sim = $result['runs'];
            $ref = $this->reference(0.0, $slots, $runs, $caps, $groups);
            $label = "case {$case}: " . json_encode([$slots, $runs, $caps, $groups]);
            // Complete exactly when nothing is left that a scope never hands out.
            $this->assertSame(array_sum(array_column($ref, 'blocked')) === 0, $result['complete'], $label);
            foreach ($runs as $runid => $run) {
                $label = "case {$case}, run {$runid}: " . json_encode([$slots, $runs, $caps, $groups]);
                $this->assertSame($ref[$runid]['blocked'], $sim[$runid]['blocked'], $label);
                $this->assertEqualsWithDelta($ref[$runid]['end'], $sim[$runid]['end'], 1e-6, $label);
                $this->assertEqualsWithDelta($ref[$runid]['lastclaim'], $sim[$runid]['lastclaim'], 1e-6, $label);
                $this->assertEqualsWithDelta($ref[$runid]['fluid'], $sim[$runid]['fluid'], 1e-6, $label);
            }
        }
    }
}
