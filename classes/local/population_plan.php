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
 * People, digital twins and sittings: the plan, and what was materialised.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Three numbers kept apart (#117).
 *
 * Digital twins are the ground-truth profiles, per replication; the same twins
 * are used in every cell, which is what pairs a comparison. A run-person is a
 * twin in one run; a sitting is one run-person taking the test. Fifty twins in
 * six cells are fifty twins — and three hundred run-persons and three hundred
 * sittings. Each number follows from the definition, and each can be compared
 * with what was stored.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class population_plan {
    /** @var string A run not yet provisioned: nothing to compare yet. */
    public const PENDING = 'pending';

    /** @var string A run as planned. */
    public const OK = 'ok';

    /** @var string A twin more than once in the run. */
    public const DUPLICATE_TWINS = 'duplicate_twins';

    /** @var string More or fewer people than planned. */
    public const PEOPLE_MISMATCH = 'people_mismatch';

    /** @var string More or fewer sittings than people. */
    public const SITTINGS_MISMATCH = 'sittings_mismatch';

    /**
     * What an expansion plans, before anything is created.
     *
     * @param mixed[] $expansion What sweep::expand() returned.
     * @return array{twins: ?int, twinspercell: array<mixed>, cells: int, replications: int, runs: int, runpersons: int,
     *     sittings: int}
     */
    public static function plan(array $expansion): array {
        $percell = [];
        $runpersons = 0;
        $replications = [];
        foreach ((array) ($expansion['runs'] ?? []) as $run) {
            $count = person_generator::planned_count((array) $run['definition']);
            $percell[(string) $run['cellkey']] = $count;
            $runpersons += $count;
            $replications[(int) ($run['replication'] ?? 1)] = true;
        }
        $distinct = array_unique(array_values($percell));

        return [
            // One number when every cell has the same twins; otherwise per cell.
            'twins'        => count($distinct) === 1 ? (int) reset($distinct) : null,
            'twinspercell' => count($distinct) > 1 ? $percell : [],
            'cells'        => count($percell),
            'replications' => count($replications),
            'runs'         => count((array) ($expansion['runs'] ?? [])),
            'runpersons'   => $runpersons,
            // One sitting per run-person: the test each of them takes.
            'sittings'     => $runpersons,
        ];
    }

    /**
     * The runs of experiments against their plan, for all of them at once (#199 AK02): grouped queries over the runs,
     * their number growing with neither the experiments nor the runs beyond the 500 a list may hold.
     *
     * @param int[] $experimentids The experiments.
     * @return array<int, array<array<mixed>>> Experiment => its runs, each with its state.
     */
    public static function runs_of(array $experimentids): array {
        global $DB;

        $out = array_fill_keys(array_map('intval', $experimentids), []);
        $configs = [];
        foreach (array_chunk(array_keys($out), 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'e');
            $records = $DB->get_records_select(
                'local_catquizlab_run',
                'experimentid ' . $in,
                $params,
                'id ASC',
                'id, experimentid, manifestjson'
            );
            $plans = [];
            foreach ($records as $run) {
                $plans[(int) $run->id] = person_generator::planned_count(run_registry::definition_for($run, $configs));
            }
            $checks = person_integrity::check_runs(array_keys($plans), $plans);
            $persitting = $records === [] ? [] : $DB->get_records_sql_menu(
                "SELECT a.runid, COUNT(1) FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r ON r.id = a.runid
                  WHERE r.experimentid $in GROUP BY a.runid",
                $params
            );
            foreach ($records as $run) {
                $expected = $plans[(int) $run->id];
                $check = $checks[(int) $run->id];
                $sittings = (int) ($persitting[(int) $run->id] ?? 0);
                $state = self::OK;
                if ($check['rows'] === 0 && $sittings === 0) {
                    $state = self::PENDING;
                } else if ($check['duplicates'] !== []) {
                    $state = self::DUPLICATE_TWINS;
                } else if ($check['rows'] !== $expected) {
                    $state = self::PEOPLE_MISMATCH;
                } else if ($sittings > 0 && $sittings !== $check['rows']) {
                    $state = self::SITTINGS_MISMATCH;
                }
                $out[(int) $run->experimentid][] = [
                    'runid' => (int) $run->id, 'expected' => $expected, 'materialised' => $check['rows'],
                    'distinct' => $check['distinct'], 'sittings' => $sittings, 'state' => $state,
                    'duplicates' => count($check['duplicates']),
                ];
            }
        }

        return $out;
    }

    /**
     * What is wrong with the population of experiments, in words; an experiment as planned is left out.
     *
     * @param int[] $experimentids The experiments.
     * @return array<int, string[]>
     */
    public static function problems(array $experimentids): array {
        if (count($experimentids) === 1) {
            // A view of one experiment, the common one: from its snapshot when it has ended. Everybody in it was counted
            // again for every view of a finished experiment otherwise (0.2 s of 50,000 people on MariaDB, 24.12.2026).
            $experimentid = (int) reset($experimentids);

            return array_filter([$experimentid => self::problems_of(self::kept($experimentid)['runs'])]);
        }

        return array_filter(array_map(
            static fn(array $runs): array => self::problems_of($runs),
            self::runs_of($experimentids)
        ));
    }

    /**
     * The problems of one experiment's runs.
     *
     * @param mixed[][] $runs Its runs (runs_of()).
     * @return string[]
     */
    protected static function problems_of(array $runs): array {
        $problems = [];
        foreach ($runs as $run) {
            if (!in_array($run['state'], [self::OK, self::PENDING], true)) {
                $problems[] = get_string('plan:runproblem_' . $run['state'], 'local_catquizlab', (object) $run);
            }
        }

        return $problems;
    }

    /**
     * What was materialised for an experiment, run by run, against its plan.
     *
     * @param int $experimentid The experiment.
     * @return array{consistent: bool, twins: int, runs: array<array<mixed>>, expected: int, materialised: int,
     *     sittings: int, started: int, collected: int, failed: int, cancelled: int}
     */
    public static function actual(int $experimentid): array {
        global $DB;

        $runs = self::runs_of([$experimentid])[$experimentid];
        $totals = [];
        foreach (['expected', 'materialised', 'sittings'] as $figure) {
            $totals[$figure] = (int) array_sum(array_column($runs, $figure));
        }
        $consistent = array_diff(array_column($runs, 'state'), [self::OK, self::PENDING]) === [];
        [$in, $params] = $runs === [] ? ['= 0', []]
            : $DB->get_in_or_equal(array_column($runs, 'runid'), SQL_PARAMS_NAMED, 'run');
        $twins = (int) $DB->count_records_sql(
            "SELECT COUNT(DISTINCT twinid) FROM {local_catquizlab_person}
              WHERE runid {$in} AND twinid IS NOT NULL AND twinid <> ''",
            $params
        );
        $bystatus = $DB->get_records_sql_menu(
            "SELECT status, COUNT(1) FROM {local_catquizlab_attempt} WHERE runid {$in} GROUP BY status",
            $params
        );
        $collected = (int) ($bystatus[attempt_scheduler::STATUS_COLLECTED] ?? 0)
            + (int) ($bystatus[attempt_scheduler::STATUS_VALIDATED] ?? 0);
        $failed = (int) ($bystatus[attempt_scheduler::STATUS_FAILED] ?? 0);
        $queued = (int) ($bystatus[attempt_scheduler::STATUS_QUEUED] ?? 0);
        // Closed by an operator (#166); those closed while still queued never started.
        $cancelled = (int) ($bystatus[attempt_scheduler::STATUS_CANCELLED] ?? 0);
        $neverstarted = $cancelled > 0 ? $DB->count_records_select(
            'local_catquizlab_attempt',
            "runid {$in} AND status = :cancelled AND tries = 0",
            $params + ['cancelled' => attempt_scheduler::STATUS_CANCELLED]
        ) : 0;

        return [
            'consistent' => $consistent, 'twins' => $twins, 'runs' => $runs,
            'expected' => $totals['expected'], 'materialised' => $totals['materialised'], 'sittings' => $totals['sittings'],
            // Started: every sitting that has left the queue to be played.
            'started' => $totals['sittings'] - $queued - $neverstarted, 'collected' => $collected, 'failed' => $failed,
            'cancelled' => $cancelled,
        ];
    }

    /**
     * actual(), from the experiment's snapshot when it has ended.
     *
     * @param int $experimentid The experiment.
     * @return mixed[]
     */
    protected static function kept(int $experimentid): array {
        return (new results_query(['experimentid' => $experimentid]))
            ->snapshot('population', [], static fn(): array => self::actual($experimentid));
    }

    /**
     * The population of an experiment in one sentence, and what is wrong with it.
     *
     * The same words on the progress page and on the results, from the same
     * numbers (#117).
     *
     * @param int $experimentid The experiment.
     * @return array{text: string, problems: string[], consistent: bool}
     */
    public static function describe(int $experimentid): array {
        $component = 'local_catquizlab';
        $actual = self::kept($experimentid);

        return [
            'text' => get_string('plan:actual', $component, (object) [
                'twins' => $actual['twins'], 'runs' => count($actual['runs']), 'expected' => $actual['expected'],
                'materialised' => $actual['materialised'], 'sittings' => $actual['sittings'],
                'started' => $actual['started'], 'collected' => $actual['collected'], 'failed' => $actual['failed'],
                'cancelled' => $actual['cancelled'],
            ]),
            'problems' => self::problems_of($actual['runs']),
            'consistent' => $actual['consistent'],
        ];
    }
}
