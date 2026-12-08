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
 * The site's queue played through sitting by sitting, with job_claim's conditions (#181 AK11, DoD06; 0.7.90).
 *
 * Until 0.7.89 the forecast shared all work in flight out over every slot first and then took each run's queued
 * sittings one run after the other, each on every slot. Two things job_claim does were missing:
 * - The population guard (#174): a run hands out a sitting only while fewer than the engine's threshold are being played
 *   in its contexts. With 100 workers and a threshold of 50, a run plays 50 sittings at a time and the next run in the
 *   line takes the other 50 slots meanwhile (experiment 27: a CLASSIC run of 1000 × 2500 questions at 50 at a time,
 *   the short runs behind it on the other half). The old model gave the CLASSIC run all 100 slots — done in half the
 *   time — and made the short runs wait behind all of it.
 * - Work in flight holds its slots; it is not shared out ahead of everything else. A slot set free is taken at once by
 *   the next sitting job_claim would hand out.
 *
 * Here each slot takes the next sitting job_claim would hand out at that moment: the line's holder first (a rank moves
 * on when the one before has nothing queued and nothing in play), within it in claim order (timecreated, id), a sitting
 * not before it is due — and what is due behind it goes first meanwhile —, a run not while its guard scope is full. A
 * sitting takes its run's mean duration, less what a requeued sitting kept (credit). Sittings of a run that start
 * together end together, so the simulation steps from one end to the next with counts, not sitting by sitting.
 *
 * Pure: no database, no clock. eta::forecast() gives it the figures and turns its ends into completion times.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class queue_simulation {
    /** @var int Steps at most: a forecast is cut off, not the page, should the input ever be degenerate. */
    public const MAX_STEPS = 200000;

    /**
     * Plays the queue through.
     *
     * @param float $now The clock.
     * @param int $slots Sittings that can be played at once.
     * @param array<array<mixed>> $runs Run id => mean (seconds a sitting), rank (its experiment's place in the line), scope
     *      (its guard scope, or null where no guard applies), inflight (list of [seconds left, sittings]).
     * @param int[] $caps Guard scope => sittings it may have in play at once (0: it hands out nothing).
     * @param array<array<mixed>> $groups Queued sittings in claim order: runid, due, n, units (sitting units after credit).
     * @param float|null $rate Worker seconds the site does per second when bound by its processors (null: $slots).
     * @return array{runs: array<int, array<mixed>>, steps: int, complete: bool} Per run: end (when its last sitting ends, null
     *      if never), lastclaim (when its last sitting is handed out, null if none is), worked (worker seconds of every
     *      run handed out or in flight up to and including its last sitting), fluid (the processor-bound end: that
     *      work done at $rate in the order it is handed out, none of it before it is due), counts (sittings claimed
     *      per group, at its last claim), blocked (sittings it never gets: its scope hands out nothing). complete:
     *      everything played.
     */
    public static function run(float $now, int $slots, array $runs, array $caps, array $groups, ?float $rate = null): array {
        $out = [];
        $running = [];
        $cohorts = [];
        $worked = 0.0;
        $free = $slots;
        $rate = $rate !== null && $rate > 0 ? $rate : (float) max(1, $slots);
        foreach ($runs as $runid => $run) {
            $out[$runid] = ['end' => null, 'lastclaim' => null, 'worked' => 0.0, 'fluid' => $now, 'counts' => [],
                'blocked' => 0];
            foreach ($run['inflight'] as [$left, $n]) {
                if ($n <= 0) {
                    continue;
                }
                $cohorts[] = ['end' => $now + max(0.0, (float) $left), 'runid' => $runid, 'n' => (int) $n];
                $free -= (int) $n;
                $worked += max(0.0, (float) $left) * (int) $n;
                if ($run['scope'] !== null) {
                    $running[$run['scope']] = ($running[$run['scope']] ?? 0) + (int) $n;
                }
                $out[$runid]['end'] = max(($out[$runid]['end'] ?? $now), $now + max(0.0, (float) $left));
            }
        }
        // Work in flight is done by its own slots whatever comes after: each run's in-flight part counts in full.
        // Bound by the processors, the site works through it at $rate first; a sitting handed out later adds its work
        // from then on, and not before it is due (a sitting cannot be played faster than it can be had).
        $fluid = $now + $worked / $rate;
        foreach ($out as $runid => $o) {
            $out[$runid]['worked'] = $worked;
            $out[$runid]['fluid'] = $fluid;
        }
        $pending = [];
        foreach (array_values($groups) as $i => $group) {
            if (!isset($runs[$group['runid']]) || (int) $group['n'] <= 0) {
                continue;
            }
            $n = (int) $group['n'];
            $pending[$i] = ['runid' => (int) $group['runid'], 'due' => (float) $group['due'], 'left' => $n,
                'seconds' => (float) $runs[$group['runid']]['mean'] * max(0.0, (float) $group['units']) / $n,
                'rank' => (int) $runs[$group['runid']]['rank']];
        }
        $claimed = array_fill_keys(array_keys($pending), 0);

        $t = $now;
        $steps = 0;
        while ($steps++ < self::MAX_STEPS) {
            // What has ended by now sets its slots free first.
            foreach ($cohorts as $k => $c) {
                if ($c['end'] <= $t) {
                    $free += $c['n'];
                    $scope = $runs[$c['runid']]['scope'];
                    if ($scope !== null) {
                        $running[$scope] -= $c['n'];
                    }
                    unset($cohorts[$k]);
                }
            }
            // The rank that holds the line: the lowest with anything queued or in play.
            $rank = null;
            foreach ($pending as $p) {
                $rank = $rank === null ? $p['rank'] : min($rank, $p['rank']);
            }
            foreach ($cohorts as $c) {
                $r = (int) $runs[$c['runid']]['rank'];
                $rank = $rank === null ? $r : min($rank, $r);
            }
            if ($rank === null) {
                break;
            }
            // Hand out what job_claim would hand out now, slot by slot, in claim order.
            $nextdue = null;
            foreach ($pending as $i => $p) {
                if ($free <= 0) {
                    break;
                }
                if ($p['rank'] !== $rank) {
                    continue;
                }
                if ($p['due'] > $t) {
                    $nextdue = $nextdue === null ? $p['due'] : min($nextdue, $p['due']);
                    continue;
                }
                $scope = $runs[$p['runid']]['scope'];
                $room = $scope === null ? $free : max(0, ($caps[$scope] ?? 0) - ($running[$scope] ?? 0));
                $take = min($free, $room, $p['left']);
                if ($take <= 0) {
                    continue;
                }
                $free -= $take;
                $pending[$i]['left'] -= $take;
                $claimed[$i] += $take;
                if ($scope !== null) {
                    $running[$scope] = ($running[$scope] ?? 0) + $take;
                }
                $worked += $take * $p['seconds'];
                $fluid = max($fluid, $p['due']) + $take * $p['seconds'] / $rate;
                $cohorts[] = ['end' => $t + $p['seconds'], 'runid' => $p['runid'], 'n' => $take];
                $o = $out[$p['runid']] ?? [];
                $o['lastclaim'] = $t;
                $o['end'] = max(($o['end'] ?? $t), $t + $p['seconds']);
                $o['worked'] = $worked;
                $o['fluid'] = $fluid;
                $o['counts'] = $claimed;
                $out[$p['runid']] = $o;
                if ($pending[$i]['left'] === 0) {
                    unset($pending[$i]);
                }
            }
            // The next moment anything changes: a sitting ends, or a sitting waiting for its due time may be taken.
            $next = null;
            foreach ($cohorts as $c) {
                $next = $next === null ? $c['end'] : min($next, $c['end']);
            }
            if ($free > 0 && $nextdue !== null) {
                $next = $next === null ? $nextdue : min($next, $nextdue);
            }
            if ($next === null) {
                // Nothing in play and nothing that can be handed out: the rest waits for a scope that hands out nothing.
                // They stay pending: the queue is not complete.
                foreach ($pending as $p) {
                    $out[$p['runid']]['blocked'] = ($out[$p['runid']]['blocked'] ?? 0) + $p['left'];
                }
                break;
            }
            $t = max($t, $next);
        }

        return ['runs' => $out, 'steps' => $steps, 'complete' => $pending === [] && $cohorts === []];
    }
}
