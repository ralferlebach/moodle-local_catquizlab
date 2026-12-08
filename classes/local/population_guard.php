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

namespace local_catquizlab\local;

/**
 * Simulated persons stay independent of one another: no one's estimate is another's prior (#174 AK04, re-audit
 * 27.11.2026).
 *
 * The engine reads the admissible abilities of everybody in a test's context (catquiz::get_person_abilities()) and,
 * once there are at least as many as its thresholds — updatepersonability::NUM_ESTIMATION_THRESHOLD for the prior's
 * mean and spread, firstquestionselector::MINIMUM_PARAMS_FOR_ESTIMATE for the start; 50 in both engine lines — takes
 * them as the population a new estimate starts from. A simulated person's prior would then depend on which other twins
 * happened to have finished and not yet been collected: the order of the queue and the speed of the server would
 * become part of the result. The lab removes a person's parameters once its trace is stored (attempt_collector), so
 * the context is empty in the normal course; between the engine's end of an attempt and its collection — a report on
 * its way, a trace that waits (TRACE_PENDING), a trace given up — they are there.
 *
 * Guarded by construction, not by timing: a run hands out a sitting only while the admissible abilities in its
 * contexts, plus the run's other sittings being played (each of which may end before it is collected), stay below the
 * engine's threshold. Then no estimate of any sitting can start from a population, whatever finishes when.
 *
 * Fail-closed since 0.7.89 (#174 AK04, order of 30.11.2026): a run whose threshold or contexts the guard cannot
 * establish is held, with the reason ("unknown": "threshold" or "context") — until 0.7.88 an unreadable threshold
 * let everything through. The contexts are the run's scale map; a run without one is taken at its test's CAT context
 * and scale; a run with a test whose context cannot be read is held. A run with neither scale map nor test has no
 * engine context at all — no engine attempt can be started for it, so no population can arise: the guard does not
 * apply ("context": "none"), and says so.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class population_guard {
    /** @var string The engine's threshold for the prior's population. */
    protected const PRIOR = '\local_catquiz\teststrategy\preselect_task\updatepersonability::NUM_ESTIMATION_THRESHOLD';

    /** @var string The engine's threshold for the start from the population. */
    protected const START = '\local_catquiz\teststrategy\preselect_task\firstquestionselector::MINIMUM_PARAMS_FOR_ESTIMATE';

    /** @var string The engine's policy of the minimum population, where it has one (local_catquiz #181). */
    protected const POLICY = '\local_catquiz\local\population_policy';

    /**
     * The engine's minimum population in force, as the engine itself reads it (#174 AK04, order of 01.12.2026 §2.1).
     *
     * - Engine with the policy (local_catquiz #181, since 2026120100/2026120101): population_policy::effective(), the
     *   reading the engine's start and prior use. A positive minimum is the threshold exactly — no min(50, n) any more
     *   (0.7.92 bounded it by the old default, so 400 stayed 50). 0 switches the population off: the engine reads no
     *   population for its start or prior, so there is nothing to guard ("disabled").
     * - Engine without the policy (older pins): its two constants, 50 in both lines ("legacy").
     * - Neither, or an answer of the policy that is not a policy: "unknown", held (fail-safe).
     *
     * @return array{state: string, threshold: ?int, source: string} state enabled, disabled or unknown; threshold the
     *     minimum (0 when disabled, null when unknown); source engine:config, engine:default, engine:default-invalid,
     *     legacy or unknown.
     */
    public static function policy(): array {
        $unknown = ['state' => 'unknown', 'threshold' => null, 'source' => 'unknown'];
        $policy = static::POLICY;
        if (class_exists($policy)) {
            try {
                $effective = $policy::effective();
            } catch (\Throwable $e) {
                return $unknown;
            }
            $threshold = $effective['threshold'] ?? null;
            if (!is_array($effective) || !is_bool($effective['enabled'] ?? null) || !is_int($threshold) || $threshold < 0) {
                return $unknown;
            }
            $source = 'engine:' . preg_replace('/[^a-z-]/', '', (string) ($effective['source'] ?? ''));
            if (!$effective['enabled']) {
                return ['state' => 'disabled', 'threshold' => 0, 'source' => $source];
            }
            // Enabled with a minimum of 0 is no reading the engine gives; taken as not established.
            return $threshold > 0 ? ['state' => 'enabled', 'threshold' => $threshold, 'source' => $source] : $unknown;
        }
        $values = [];
        foreach ([static::PRIOR, static::START] as $constant) {
            [$class] = explode('::', $constant);
            if (class_exists($class) && defined($constant)) {
                $values[] = (int) constant($constant);
            }
        }
        if ($values === [] || min($values) <= 0) {
            return $unknown;
        }

        return ['state' => 'enabled', 'threshold' => min($values), 'source' => 'legacy'];
    }

    /**
     * The fewest admissible abilities from which the engine uses a population: 0 when it uses none (switched off), null
     * when it cannot be read.
     *
     * @return int|null
     */
    public static function threshold(): ?int {
        return static::policy()['threshold'];
    }

    /**
     * Where a run stands: admissible abilities in its contexts, the sittings being played in them, the threshold.
     *
     * @param int $runid The run.
     * @param int $exclude A sitting not to count among those being played (the one asked about).
     * @return array{blocked: bool, admissible: int, running: int, threshold: ?int, unknown: string, context: string,
     *     policy: string, source: string}
     */
    public static function state(int $runid, int $exclude = 0): array {
        global $DB;

        $policy = static::policy();
        $threshold = $policy['threshold'];
        $admissible = 0;
        $unknown = $policy['state'] === 'unknown' ? 'threshold' : '';
        $context = 'none';
        // Switched off in the engine: it reads no population, so none is read here either (order of 01.12.2026 §2.1).
        if (
            $policy['state'] !== 'disabled' && class_exists('\local_catquiz\catquiz')
                && $DB->get_manager()->table_exists('local_catquizlab_scalemap')
        ) {
            [$scales, $context] = static::scales($runid);
            if ($context === 'unknown' && $unknown === '') {
                $unknown = 'context';
            }
            $seen = [];
            foreach ($scales as $scale) {
                $key = (int) $scale->contextid . ':' . (int) $scale->catscaleid;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $admissible = max($admissible, count(\local_catquiz\catquiz::get_person_abilities(
                    (int) $scale->contextid,
                    [(int) $scale->catscaleid]
                )));
            }
        }
        // Every sitting being played in a context this run shares — of this run or another on the same contexts.
        $runids = [$runid];
        $contextids = array_map('intval', $DB->get_fieldset_select(
            'local_catquizlab_scalemap',
            'DISTINCT contextid',
            'runid = :runid AND contextid > 0',
            ['runid' => $runid]
        ));
        if ($contextids !== []) {
            [$insql, $params] = $DB->get_in_or_equal($contextids, SQL_PARAMS_NAMED, 'ctx');
            $runids = array_values(array_unique(array_merge($runids, array_map('intval', $DB->get_fieldset_select(
                'local_catquizlab_scalemap',
                'DISTINCT runid',
                'contextid ' . $insql,
                $params
            )))));
        }
        [$inruns, $runparams] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'run');
        $running = $DB->count_records_select(
            'local_catquizlab_attempt',
            "runid {$inruns} AND status = :running AND id <> :exclude",
            $runparams + ['running' => attempt_scheduler::STATUS_RUNNING, 'exclude' => $exclude]
        );

        return [
            // Unknown is held, never let through (#174 AK04). Switched off: nothing to guard.
            'blocked' => $policy['state'] !== 'disabled' && $context !== 'none'
                && ($unknown !== '' || $admissible + $running >= $threshold),
            'admissible' => $admissible,
            'running' => $running,
            'threshold' => $threshold,
            'unknown' => $unknown,
            // Where the contexts came from: scalemap, test, none (no engine context, or not read: switched off), unknown.
            'context' => $context,
            // The engine's policy as read (state, source): enabled, disabled or unknown.
            'policy' => $policy['state'],
            'source' => $policy['source'],
        ];
    }

    /**
     * The guard scopes of runs, for the forecast's queue (#181 AK11, 0.7.90): which runs share a count of sittings in
     * play, and how many that count may reach.
     *
     * The same conditions as state(), read for many runs at once: runs that share an engine context share one count (a
     * scope); a scope hands out while fewer than the engine's threshold are in play in it. A run whose threshold or
     * contexts cannot be established is a scope of its own that hands out nothing (0), as state() holds it. A run with
     * no engine context, or a site without the engine, has no scope (null): the guard does not apply. Neither does it
     * when the engine's population is switched off (source "disabled", order of 01.12.2026 §2.1): no cap at all.
     *
     * The admissible abilities already in a scope's contexts count as state() counts them (order of 01.12.2026 §2.1,
     * 0.7.93): a scope's cap is the threshold less the most admissible abilities of one of its contexts — at a threshold
     * of 50 with 10 admissible, 40 sittings in play, not 50. Until 0.7.92 the cap was the threshold.
     *
     * @param int[] $runids The runs.
     * @return array{threshold: ?int, policy: string, runs: array<int, array{scope: ?string, source: string}>,
     *     caps: array<string, int>, admissible: array<string, int>}
     */
    public static function scopes(array $runids): array {
        global $DB;

        $runids = array_values(array_unique(array_map('intval', $runids)));
        $policy = static::policy();
        $threshold = $policy['threshold'];
        $out = ['threshold' => $threshold, 'policy' => $policy['state'], 'runs' => [], 'caps' => [], 'admissible' => []];
        if ($runids === []) {
            return $out;
        }
        if (
            $policy['state'] === 'disabled' || !class_exists('\local_catquiz\catquiz')
                || !$DB->get_manager()->table_exists('local_catquizlab_scalemap')
        ) {
            foreach ($runids as $runid) {
                $out['runs'][$runid] = ['scope' => null, 'source' => $policy['state'] === 'disabled' ? 'disabled' : 'none'];
            }

            return $out;
        }
        // Every run's contexts in one read; a run without a scale map is read as state() reads it.
        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'gs');
        $contexts = [];
        $rows = $DB->get_recordset_sql(
            "SELECT DISTINCT runid, contextid FROM {local_catquizlab_scalemap} WHERE runid {$insql} AND contextid > 0",
            $params
        );
        foreach ($rows as $row) {
            $contexts[(int) $row->runid][] = (int) $row->contextid;
        }
        $rows->close();
        // The root scales whose admissible abilities state() counts, in one read as well.
        $roots = [];
        $rows = $DB->get_recordset_sql(
            "SELECT DISTINCT runid, contextid, catscaleid FROM {local_catquizlab_scalemap}
              WHERE runid {$insql} AND contextid > 0 AND level = 0",
            $params
        );
        foreach ($rows as $row) {
            $roots[(int) $row->runid][] = [(int) $row->contextid, (int) $row->catscaleid];
        }
        $rows->close();
        // Runs sharing a context share a scope: the scope is named after the smallest context of its runs.
        $parent = [];
        $find = static function (string $x) use (&$parent, &$find): string {
            return ($parent[$x] ?? $x) === $x ? $x : ($parent[$x] = $find($parent[$x]));
        };
        $sources = [];
        // The tests of runs without a scale map, in one read too: a run with neither has no engine context, without a
        // query of its own (#181 AK08: the overview does not cost more with more runs).
        $unmapped = array_values(array_diff($runids, array_keys($contexts)));
        $tests = $unmapped === [] ? [] : $DB->get_records_list('local_catquizlab_run', 'id', $unmapped, '', 'id, testcmid');
        foreach ($runids as $runid) {
            if (isset($contexts[$runid])) {
                $sources[$runid] = 'scalemap';
                continue;
            }
            if ((int) ($tests[$runid]->testcmid ?? 0) <= 0) {
                $sources[$runid] = 'none';
                continue;
            }
            // A test without a scale map: read as state() reads it (rare: a materialised run has its scale map).
            [$scales, $source] = static::scales($runid);
            $sources[$runid] = $source;
            foreach ($scales as $scale) {
                $roots[$runid][] = [(int) $scale->contextid, (int) $scale->catscaleid];
            }
            if ($source === 'test') {
                // Without a scale map, state() counts only the run itself.
                $contexts[$runid] = [];
            }
        }
        foreach ($contexts as $runid => $list) {
            $node = 'run:' . $runid;
            foreach ($list as $contextid) {
                $a = $find($node);
                $b = $find('ctx:' . $contextid);
                if ($a !== $b) {
                    $parent[$a > $b ? $a : $b] = $a > $b ? $b : $a;
                }
            }
        }
        // The admissible abilities of each root scale (as state() reads them), in one read for all (#181 AK08: the
        // overview does not cost more with more runs).
        $counts = static::admissible_counts(array_merge(...array_values($roots ?: [[]])));
        foreach ($runids as $runid) {
            $source = $sources[$runid];
            if ($source === 'none') {
                $out['runs'][$runid] = ['scope' => null, 'source' => 'none'];
                continue;
            }
            $known = $policy['state'] === 'enabled' && $source !== 'unknown';
            $scope = $known ? $find('run:' . $runid) : 'held:' . $runid;
            $out['runs'][$runid] = ['scope' => $scope, 'source' => $known ? $source : 'unknown'];
            $admissible = 0;
            foreach ($roots[$runid] ?? [] as [$contextid, $catscaleid]) {
                $admissible = max($admissible, $counts[$contextid . ':' . $catscaleid]);
            }
            $out['admissible'][$scope] = max($out['admissible'][$scope] ?? 0, $admissible);
        }
        foreach ($out['admissible'] as $scope => $admissible) {
            $out['caps'][$scope] = str_starts_with($scope, 'held:') ? 0 : max(0, (int) $threshold - $admissible);
        }

        return $out;
    }

    /**
     * The engine's admissible abilities per context and scale, as catquiz::get_person_abilities() counts them (the
     * newest admissible row per person, personparam_repository::admissible_sql()), for many pairs in one query. An
     * engine without that rule: one call of get_person_abilities() per pair.
     *
     * @param array<mixed> $pairs Pairs of context and scale ([contextid, catscaleid]).
     * @return array<string, int> By "contextid:catscaleid".
     */
    protected static function admissible_counts(array $pairs): array {
        global $DB;

        $counts = [];
        foreach ($pairs as [$contextid, $catscaleid]) {
            $counts[$contextid . ':' . $catscaleid] = 0;
        }
        if ($counts === []) {
            return $counts;
        }
        $repository = \local_catquiz\local\result\personparam_repository::class;
        if (!class_exists($repository) || !method_exists($repository, 'admissible_sql')) {
            foreach (array_keys($counts) as $key) {
                [$contextid, $catscaleid] = array_map('intval', explode(':', $key));
                $counts[$key] = count(\local_catquiz\catquiz::get_person_abilities($contextid, [$catscaleid]));
            }

            return $counts;
        }
        $contexts = array_values(array_unique(array_map(static fn(array $p): int => (int) $p[0], $pairs)));
        $scales = array_values(array_unique(array_map(static fn(array $p): int => (int) $p[1], $pairs)));
        [$ctxsql, $ctxparams] = $DB->get_in_or_equal($contexts, SQL_PARAMS_NAMED, 'acx');
        [$scalesql, $scaleparams] = $DB->get_in_or_equal($scales, SQL_PARAMS_NAMED, 'asc');
        $admissible = $repository::admissible_sql('pp2');
        $rows = $DB->get_recordset_sql(
            "SELECT pp.contextid, pp.catscaleid, COUNT(1) AS n
               FROM {local_catquiz_personparams} pp
              WHERE pp.contextid {$ctxsql} AND pp.catscaleid {$scalesql}
                AND pp.id = (
                    SELECT MAX(pp2.id)
                      FROM {local_catquiz_personparams} pp2
                     WHERE pp2.userid = pp.userid
                       AND pp2.contextid = pp.contextid
                       AND pp2.catscaleid = pp.catscaleid
                       AND {$admissible})
           GROUP BY pp.contextid, pp.catscaleid",
            $ctxparams + $scaleparams
        );
        foreach ($rows as $row) {
            $key = (int) $row->contextid . ':' . (int) $row->catscaleid;
            if (isset($counts[$key])) {
                $counts[$key] = (int) $row->n;
            }
        }
        $rows->close();

        return $counts;
    }

    /**
     * The run's root scales and their contexts: its scale map, else its test's CAT context and scale.
     *
     * @param int $runid The run.
     * @return array{0: array<int, \stdClass>, 1: string} The scales (contextid, catscaleid) and where they came from:
     *     scalemap, test, none (no scale map and no test: no engine context) or unknown (a test whose context cannot
     *     be read).
     */
    protected static function scales(int $runid): array {
        global $DB;

        $scales = array_values($DB->get_records_select(
            'local_catquizlab_scalemap',
            'runid = :runid AND contextid > 0 AND level = 0',
            ['runid' => $runid],
            '',
            'id, contextid, catscaleid'
        ));
        if ($scales !== []) {
            return [$scales, 'scalemap'];
        }
        $testcmid = (int) $DB->get_field('local_catquizlab_run', 'testcmid', ['id' => $runid]);
        if ($testcmid <= 0) {
            return [[], 'none'];
        }
        $config = test_binder::read_test_config($testcmid);
        if ($config !== null && (bool) ($config['contextid'] ?? false) && (bool) ($config['catscaleid'] ?? false)) {
            return [[(object) ['id' => 0, 'contextid' => (int) $config['contextid'],
                'catscaleid' => (int) $config['catscaleid']]], 'test'];
        }

        return [[], 'unknown'];
    }
}
