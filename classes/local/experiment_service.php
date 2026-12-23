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

/**
 * The experiment service: the one entry point CLI, web UI and API share.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Saving, validating, previewing and expanding an experiment.
 *
 * The web UI must not become a second implementation of the experiment logic.
 * If it were, a sweep started from a form and the same sweep started from
 * cli/sweep.php could produce different cells, and the results would not be
 * comparable — which defeats the purpose of the suite.
 *
 * So the entry points stay thin: they resolve parameters, check the capability
 * for the action they perform, call one method here and render what comes back.
 * Everything factual — validation, normalisation, cell expansion, seeds — lives
 * behind this class and is reached the same way from every direction.
 */
class experiment_service {
    /** @var array<int, int> missing_sittings() of this request, per experiment. */
    protected static array $missingmemo = [];

    /** @var array<int, array{ok: bool, cells: array<mixed>}> The plans read with them (planned_runs()). */
    protected static array $planmemo = [];

    /** @var array<int, array{sittings: int, runs: int, rows: bool}> absent() of this request, per experiment. */
    protected static array $absentmemo = [];

    /** @var int Draft: editable, never executed. */
    public const STATUS_DRAFT = 0;

    /** @var int Validated: passed validation, no runs yet. */
    public const STATUS_VALIDATED = 10;

    /** @var int Executed: runs exist, so the definition is history and immutable. */
    /**
     * Status: the sweep was expanded, run records exist, nothing has run.
     *
     * This is the state the interface used to call "Executed", which hid the
     * fact that execution had never begun. Creating runs is not running them.
     *
     * @var int
     */
    public const STATUS_EXPANDED = 15;

    /** @var int Status: at least one run is on its way, not all are done. */
    public const STATUS_RUNNING = 18;

    /** @var int Status: every run reached a terminal state, at least one finished. */
    public const STATUS_EXECUTED = 20;

    /** @var int Status: every run reached a terminal state, none finished. */
    public const STATUS_FAILED = 25;

    /** @var int Archived: kept for the record, not offered for new sweeps. */
    public const STATUS_ARCHIVED = 30;

    /** @var int Above this many runs a sweep is flagged as large. */
    public const LARGE_SWEEP_RUNS = 10000;

    /**
     * Validate a definition without storing anything.
     *
     * @param mixed[] $definition The definition as written.
     * @return array{valid: bool, errors: string[], warnings: string[], normalised: array<mixed>}
     */
    public static function validate(array $definition): array {
        $object = new experiment_definition($definition);
        $result = $object->validate();
        $result['normalised'] = $object->get_normalised();

        return $result;
    }

    /**
     * Save an experiment, creating or updating it.
     *
     * An experiment with runs is not updated in place: its definition is the
     * record of what those runs actually did, and rewriting it would make the
     * stored results describe a configuration that never ran.
     *
     * @param mixed[] $definition The definition as written.
     * @param int|null $id The experiment to update, or null to create.
     * @param bool $force Allow updating an experiment that already has runs.
     * @return array{id: int, created: bool, valid: bool, errors: string[], warnings: string[], normalised: array<mixed>}
     * @throws \moodle_exception If the experiment has runs and $force is not set.
     */
    public static function save(array $definition, ?int $id = null, bool $force = false): array {
        global $DB, $USER;

        $result = self::validate($definition);
        $now = time();
        $normalised = $result['normalised'];

        $record = (object) [
            'name'         => (string) ($normalised['name'] ?? get_string('experiment:untitled', 'local_catquizlab')),
            'tier'         => (string) ($normalised['tier'] ?? 'baseline'),
            // PRESERVE_ZERO_FRACTION keeps a discrimination of 1.0 a float;
            // without it the stored definition differs in type from the one
            // that was validated.
            'configjson'   => json_encode(
                $definition,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
            ),
            'status'       => $result['valid'] ? self::STATUS_VALIDATED : self::STATUS_DRAFT,
            'usermodified' => (int) ($USER->id ?? 0),
            'timemodified' => $now,
        ];

        if ($id === null) {
            $record->timecreated = $now;
            $newid = (int) $DB->insert_record('local_catquizlab_experiment', $record);

            return ['id' => $newid, 'created' => true] + $result;
        }

        $existing = $DB->get_record('local_catquizlab_experiment', ['id' => $id], '*', MUST_EXIST);
        if (!$force && self::run_count($id) > 0) {
            throw new \moodle_exception('experiment:hasruns', 'local_catquizlab', '', $existing->name);
        }

        $record->id = $id;
        if (self::run_count($id) > 0) {
            $record->status = self::STATUS_EXPANDED;
        }
        $DB->update_record('local_catquizlab_experiment', $record);

        return ['id' => $id, 'created' => false] + $result;
    }

    /**
     * A cell's factors in words: "strategy fastest · model 2pl".
     *
     * @param mixed[] $factors Factor => level.
     * @return string
     */
    public static function factor_text(array $factors): string {
        $parts = [];
        foreach ($factors as $name => $level) {
            $parts[] = $name . ' ' . (is_array($level) ? json_encode($level) : (string) $level);
        }

        return implode(' · ', $parts);
    }

    /**
     * The effective budgets of every planned run, one row each.
     *
     * @param mixed[] $expansion What sweep::expand() returned.
     * @param mixed[] $overrides The experiment's per-strategy budgets.
     * @param mixed[] $cellbudgets The experiment's per-cell budgets.
     * @return array<array<mixed>>
     */
    protected static function budget_preview(array $expansion, array $overrides = [], array $cellbudgets = []): array {
        $rows = [];
        $seen = [];
        $factors = [];
        foreach ((array) ($expansion['cells'] ?? []) as $cell) {
            $factors[(string) $cell['cellkey']] = (array) ($cell['factors'] ?? []);
        }

        foreach ((array) ($expansion['runs'] ?? []) as $run) {
            $definition = (array) ($run['definition'] ?? []);
            $key = (string) ($run['cellkey'] ?? '');

            // One row per cell: replications of the same cell share budgets.
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $global = (array) ($definition['budgets']['global'] ?? []);
            $subscale = (array) ($definition['budgets']['subscale'] ?? []);
            $se = (array) ($definition['budgets']['se'] ?? []);
            $strategy = (string) ($definition['strategy'] ?? '');
            $na = get_string('form:na_short', 'local_catquizlab');

            $rows[] = [
                'cellkey'      => $key,
                'strategy'     => strategy_catalog::has($strategy)
                    ? strategy_catalog::label($strategy)
                    : $strategy,
                // The classical test plays every item: no number, in words.
                'globalmin'    => strategy_catalog::uses($strategy, 'globalmax')
                    ? (string) ($global['minitems'] ?? '') : get_string('form:allitems_short', 'local_catquizlab'),
                'globalmax'    => strategy_catalog::uses($strategy, 'globalmax')
                    ? self::budget_text($global['maxitems'] ?? null) : get_string('form:allitems_short', 'local_catquizlab'),
                // Marked n/a where the strategy has no subscale budget: an empty cell
                // would read as "not set", which is a different statement.
                'subscalemin'  => strategy_catalog::uses_subscales($strategy)
                    ? (string) ($subscale['minitems'] ?? '')
                    : get_string('form:na_short', 'local_catquizlab'),
                'subscalemax'  => strategy_catalog::uses_subscales($strategy)
                    ? self::budget_text($subscale['maxitems'] ?? null)
                    : get_string('form:na_short', 'local_catquizlab'),
                // The model and the precision target of the cell (#96), n/a
                // where the strategy has none.
                'model'        => (string) ($definition['model'] ?? ''),
                'semin'        => strategy_catalog::uses_standard_error($strategy) && isset($se['min'])
                    ? format_float((float) $se['min'], 2) : $na,
                'semax'        => strategy_catalog::uses_standard_error($strategy) && isset($se['max'])
                    ? format_float((float) $se['max'], 2) : $na,
                'factors'      => self::factor_text($factors[$key] ?? []),
                // From the experiment: a run's own definition holds the applied
                // result, not the per-strategy block it came from (#101).
                'overridden'   => isset($overrides[$strategy]),
                'cellbudget'   => isset($cellbudgets[$key]),
            ];
        }

        return $rows;
    }

    /**
     * A budget maximum as the preview shows it.
     *
     * @param mixed $value The stored value.
     * @return string
     */
    protected static function budget_text($value): string {
        if (experiment_definition::is_unlimited($value)) {
            return get_string('budget:unlimited', 'local_catquizlab');
        }

        return $value === null ? '' : (string) $value;
    }

    /**
     * Duplicate an experiment as a fresh draft.
     *
     * @param int $id The experiment to copy.
     * @param string|null $name Name of the copy; defaults to the original plus a suffix.
     * @return int The new experiment id.
     */
    public static function duplicate(int $id, ?string $name = null): int {
        global $DB;

        $source = $DB->get_record('local_catquizlab_experiment', ['id' => $id], '*', MUST_EXIST);
        $definition = json_decode((string) $source->configjson, true) ?: [];
        $definition['name'] = $name ?? get_string('experiment:copyname', 'local_catquizlab', $source->name);

        return (int) self::save($definition)['id'];
    }

    /**
     * Archive an experiment.
     *
     * @param int $id The experiment.
     * @return void
     */
    public static function archive(int $id): void {
        global $DB;

        $DB->set_field('local_catquizlab_experiment', 'status', self::STATUS_ARCHIVED, ['id' => $id]);
        $DB->set_field('local_catquizlab_experiment', 'timemodified', time(), ['id' => $id]);
    }

    /**
     * Delete an experiment that has never been executed.
     *
     * @param int $id The experiment.
     * @return void
     * @throws \moodle_exception If runs exist for the experiment.
     */
    public static function delete(int $id): void {
        global $DB;

        if (self::run_count($id) > 0) {
            throw new \moodle_exception('experiment:hasruns', 'local_catquizlab', '', (string) $id);
        }
        // Out of the execution queue too: an entry for an experiment that no longer exists held the line for
        // everything queued after it (incident 2026-11-09).
        execution_queue::forget($id, 'orphaned: experiment deleted');
        $DB->delete_records('local_catquizlab_experiment', ['id' => $id]);
    }

    /**
     * Preview the sweep a definition expands to, without creating anything.
     *
     * The counts come from the same expansion the sweep itself uses, so what
     * the preview promises is what gets created.
     *
     * @param mixed[] $definition The definition as written.
     * @return array{cells: int, replications: int, runs: int, attempts: int, large: bool,
     *               excluded: int, errors: string[], warnings: string[], factors: array<mixed>, twins: int|null,
     *               twinsvary: bool, runpersons: int, sittings: int, budgetrows: array<array<mixed>>}
     */
    public static function preview(array $definition): array {
        $validation = self::validate($definition);
        if (!$validation['valid']) {
            return [
                'cells'        => 0,
                'replications' => 0,
                'runs'         => 0,
                'attempts'     => 0,
                'large'        => false,
                'excluded'     => 0,
                'errors'       => $validation['errors'],
                'warnings'     => $validation['warnings'],
                'factors'      => [],
                // The same fields as a valid preview, empty: a caller reads one shape (#190 AK01, from Psalm).
                'twins'        => null,
                'twinsvary'    => false,
                'runpersons'   => 0,
                'sittings'     => 0,
                'budgetrows'   => [],
            ];
        }

        $normalised = $validation['normalised'];
        $expansion = sweep::expand(self::sweep_spec($normalised));
        $runs = count($expansion['runs'] ?? []);
        $capacity = (array) ($expansion['capacity'] ?? []);

        $warnings = $validation['warnings'];
        if ($runs > self::LARGE_SWEEP_RUNS) {
            $warnings[] = get_string('sweep:large', 'local_catquizlab', number_format($runs));
        }

        // People, run-persons and sittings, kept apart (#117) — each derived
        // from the definition, and the sweep's own count checked against it.
        $population = population_plan::plan($expansion);
        if ((int) ($capacity['attempts'] ?? 0) !== $population['sittings']) {
            $warnings[] = get_string('plan:capacitymismatch', 'local_catquizlab', (object) [
                'capacity' => (int) ($capacity['attempts'] ?? 0), 'plan' => $population['sittings'],
            ]);
        }

        return [
            'cells'        => count($expansion['cells'] ?? []),
            'replications' => (int) ($normalised['replications'] ?? 1),
            'runs'         => $runs,
            'attempts'     => $population['sittings'],
            'twins'        => $population['twins'],
            'twinsvary'    => $population['twins'] === null && $population['runs'] > 0,
            'runpersons'   => $population['runpersons'],
            'sittings'     => $population['sittings'],
            'large'        => $runs > self::LARGE_SWEEP_RUNS,
            'excluded'     => (int) ($expansion['excluded'] ?? 0),
            // What each run would actually use, after the factors and after
            // the per-strategy budgets. A preview that shows only how many
            // runs there will be does not say whether "classic" kept its
            // unlimited ceiling — which is the thing somebody is checking.
            'budgetrows'   => self::budget_preview(
                $expansion,
                (array) ($normalised['budgetsbystrategy'] ?? []),
                (array) ($normalised['budgetsbycell'] ?? [])
            ),
            'errors'       => [],
            'warnings'     => $warnings,
            'factors'      => (array) ($normalised['sweep']['factors'] ?? []),
        ];
    }

    /**
     * The row of one planned run, as the expansion gives it.
     *
     * @param int $experimentid The experiment.
     * @param mixed[] $run One run of sweep::expand().
     * @param mixed[] $normalised The normalised definition.
     * @param int $master The master seed.
     * @param int $now The clock.
     * @return \stdClass
     */
    protected static function run_row(int $experimentid, array $run, array $normalised, int $master, int $now): \stdClass {
        return (object) [
            'experimentid' => $experimentid,
            'cellkey'      => (string) ($run['cellkey'] ?? ''),
            'masterseed'   => $master,
            'seed'         => (int) ($run['seed'] ?? $master),
            'replication'  => (int) ($run['replication'] ?? 1),
            'status'       => registry::STATUS_DRAFT,
            'manifestjson' => json_encode(
                manifest::build_for_run((array) ($run['definition'] ?? $normalised), [
                    'cellkey'     => (string) ($run['cellkey'] ?? ''),
                    'replication' => (int) ($run['replication'] ?? 1),
                    'seeds'       => seed_domains::manifest_block(
                        $master,
                        (int) ($run['replication'] ?? 1),
                        (string) ($run['definition']['persons']['stratum'] ?? 'conforming'),
                        (string) ($run['definition']['persons']['severity'] ?? 'none'),
                        (string) ($run['definition']['pool']['variant'] ?? 'ideal'),
                        (string) ($run['definition']['model'] ?? '2pl')
                    ),
                ]),
                JSON_UNESCAPED_SLASHES
            ),
            'courseid'     => null,
            'testcmid'     => null,
            'usermodified' => 0,
            'timecreated'  => $now,
            'timemodified' => $now,
        ];
    }

    /**
     * The runs the experiment's stored definition plans (#186 AK01/AK05, re-audit 03.12.2026 §3.5): the authoritative
     * plan, cell and replication each, with the sittings each plans — whatever rows exist.
     *
     * @param int $experimentid The experiment.
     * @return array{ok: bool, cells: array<string, array{cellkey: string, replication: int, sittings: int,
     *     definition: array<mixed>}>}
     *     Keyed by "cellkey|replication". Not ok: no such experiment, or a definition that does not validate.
     */
    public static function planned_runs(int $experimentid): array {
        global $DB;

        if (isset(self::$planmemo[$experimentid])) {
            return self::$planmemo[$experimentid];
        }
        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid], 'id, configjson');
        if (!$experiment) {
            return ['ok' => false, 'cells' => []];
        }

        return self::plan_of((string) $experiment->configjson);
    }

    /**
     * The plan of an experiment's stored definition: its cells and the sittings each plans.
     *
     * @param string $configjson The experiment's configjson.
     * @return array{ok: bool, cells: array<string, array{cellkey: string, replication: int, sittings: int,
     *     definition: array<mixed>}>}
     */
    protected static function plan_of(string $configjson): array {
        $validation = self::validate(json_decode($configjson, true) ?: []);
        if (!$validation['valid']) {
            return ['ok' => false, 'cells' => []];
        }
        $normalised = $validation['normalised'];
        $cells = [];
        foreach (sweep::expand(self::sweep_spec($normalised))['runs'] ?? [] as $run) {
            $definition = (array) ($run['definition'] ?? $normalised);
            $key = (string) ($run['cellkey'] ?? '') . '|' . (int) ($run['replication'] ?? 1);
            $cells[$key] = ['cellkey' => (string) ($run['cellkey'] ?? ''), 'replication' => (int) ($run['replication'] ?? 1),
                'sittings' => self::planned_sittings($definition), 'definition' => $definition];
        }

        return ['ok' => true, 'cells' => $cells];
    }

    /**
     * The planned runs whose rows are missing (#186 AK01): the plan's cells no row has. Only where the plan is this
     * experiment's plan — every existing row one of its cells; rows of another plan (a definition edited since, an
     * import, a copy) make it no authority, and nothing is said missing then.
     *
     * @param int $experimentid The experiment.
     * @param \stdClass[] $runs Its run rows (cellkey, replication).
     * @return array<string, array{cellkey: string, replication: int, sittings: int, definition: array<mixed>}> Keyed by
     *     "cellkey|replication".
     */
    public static function missing_runs(int $experimentid, array $runs): array {
        if ($runs === []) {
            return [];
        }

        return self::missing_of(self::planned_runs($experimentid), $runs);
    }

    /**
     * The planned sittings of the planned runs whose rows are missing, for many experiments (#186 AK01/AK05, found by
     * the setup-recovery E2E on 04.12.2026: the status said "2 of 10" for a plan of 12): two queries for the list,
     * remembered for the request, so that a page of many experiments and each experiment's own snapshot ask once.
     *
     * @param int[] $experimentids The experiments.
     * @return array<int, int> Per experiment, the sittings its missing runs plan (0 when none is missing).
     */
    public static function missing_sittings(array $experimentids): array {
        global $DB;

        $ask = array_values(array_diff(array_map('intval', $experimentids), array_keys(self::$missingmemo)));
        if ($ask !== []) {
            [$insql, $params] = $DB->get_in_or_equal($ask, SQL_PARAMS_NAMED, 'ms');
            $configs = $DB->get_records_select_menu(
                'local_catquizlab_experiment',
                "id {$insql}",
                $params,
                '',
                'id, configjson'
            );
            $byexperiment = [];
            $rows = $DB->get_recordset_select(
                'local_catquizlab_run',
                "experimentid {$insql}",
                $params,
                '',
                'id, experimentid, cellkey, replication'
            );
            foreach ($rows as $row) {
                $byexperiment[(int) $row->experimentid][(int) $row->id] = $row;
            }
            $rows->close();
            foreach ($ask as $id) {
                $runs = $byexperiment[$id] ?? [];
                $plan = isset($configs[$id]) ? self::plan_of((string) $configs[$id]) : ['ok' => false, 'cells' => []];
                // Read for all of them here: whoever says what an experiment without a run plans asks one by one.
                self::$planmemo[$id] = $plan;
                $missing = $runs === [] ? [] : self::missing_of($plan, $runs);
                self::$missingmemo[$id] = (int) array_sum(array_column($missing, 'sittings'));
                // Before the first row (#186 AK05, re-audit 08.12.2026): every planned cell is planned, not yet created.
                $absent = $runs === [] ? ($plan['ok'] ? $plan['cells'] : []) : $missing;
                self::$absentmemo[$id] = ['sittings' => (int) array_sum(array_column($absent, 'sittings')),
                    'runs' => count($absent), 'rows' => $runs !== []];
            }
        }

        return array_intersect_key(self::$missingmemo, array_flip(array_map('intval', $experimentids)));
    }

    /**
     * The planned cells without a row, for many experiments, as shown and counted (#186 AK05, re-audit 08.12.2026):
     * the missing runs of missing_sittings() and, for an experiment without any run row yet, every planned cell —
     * planned, not created yet (the line creates them at the experiment's turn). 1 of 6 runs and 0 of 6 before the
     * first are both a planned denominator; 0/0 is never what a valid plan shows.
     *
     * @param int[] $experimentids The experiments.
     * @return array<int, array{sittings: int, runs: int, rows: bool}> Per experiment: the sittings and runs planned
     *     without a row, and whether it has any run row.
     */
    public static function absent(array $experimentids): array {
        $ids = array_map('intval', $experimentids);
        if (array_diff($ids, array_keys(self::$absentmemo)) !== []) {
            // Asked again for the ones not remembered: missing_sittings() fills both.
            foreach (array_diff($ids, array_keys(self::$absentmemo)) as $id) {
                unset(self::$missingmemo[$id]);
            }
            self::missing_sittings($ids);
        }

        return array_intersect_key(self::$absentmemo, array_flip($ids));
    }

    /**
     * The planned cells that have no row, for what is shown and counted (#186 AK05, re-audit 08.12.2026): those
     * missing_runs() names and, for an experiment without any run row yet, every planned cell. Not for what is
     * created: create_missing_runs() keeps to missing_runs(), and an experiment without runs gets them from
     * create_sweep() at its turn in the line.
     *
     * @param int $experimentid The experiment.
     * @param \stdClass[] $runs Its run rows (cellkey, replication).
     * @return array<string, array{cellkey: string, replication: int, sittings: int, definition: array<mixed>}> Keyed by
     *     "cellkey|replication".
     */
    public static function planned_without_rows(int $experimentid, array $runs): array {
        if ($runs !== []) {
            return self::missing_runs($experimentid, $runs);
        }
        $plan = self::planned_runs($experimentid);

        return $plan['ok'] ? $plan['cells'] : [];
    }

    /**
     * Forget what missing_sittings() remembered for this request.
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$missingmemo = [];
        self::$planmemo = [];
        self::$absentmemo = [];
    }

    /**
     * The plan's cells no row has, where the plan is the experiment's (see missing_runs()).
     *
     * @param mixed[] $plan planned_runs() or plan_of().
     * @param \stdClass[] $runs The run rows (cellkey, replication).
     * @return array<string, array{cellkey: string, replication: int, sittings: int, definition: array<mixed>}>
     */
    protected static function missing_of(array $plan, array $runs): array {
        if (!$plan['ok']) {
            return [];
        }
        $have = [];
        foreach ($runs as $run) {
            $key = (string) $run->cellkey . '|' . (int) ($run->replication ?? 1);
            if (!isset($plan['cells'][$key])) {
                return [];
            }
            $have[$key] = true;
        }

        return array_diff_key((array) ($plan['cells'] ?? []), $have);
    }

    /**
     * The sittings one run of a definition plans: one per run-person (population_plan, person_generator).
     *
     * @param mixed[] $definition The run's definition.
     * @return int
     */
    public static function planned_sittings(array $definition): int {
        return max(0, person_generator::planned_count($definition));
    }

    /**
     * Create, once, the runs the definition plans and the experiment does not have (#186 AK01): a cell whose row is
     * missing — never written, or lost — is added as a draft with the cell's seed and manifest; every existing row, in
     * whatever state, is left as it is. Only where the plan is the experiment's (missing_runs()); an experiment without
     * runs gets them from create_sweep(). Under a lock per experiment, so that two presses add each run once.
     *
     * @param int $experimentid The experiment.
     * @return array{ok: bool, created: int[], reason: string}
     */
    public static function create_missing_runs(int $experimentid): array {
        global $DB;

        self::$missingmemo = [];
        self::$planmemo = [];
        self::$absentmemo = [];

        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_runs')->get_lock('e' . $experimentid, 10);
        if (!$lock) {
            return ['ok' => false, 'created' => [], 'reason' => 'busy'];
        }
        try {
            $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid], '*');
            if (!$experiment) {
                return ['ok' => false, 'created' => [], 'reason' => 'noexperiment'];
            }
            $validation = self::validate(json_decode((string) $experiment->configjson, true) ?: []);
            if (!$validation['valid']) {
                return ['ok' => false, 'created' => [], 'reason' => 'invalid'];
            }
            $normalised = $validation['normalised'];
            $missing = self::missing_runs($experimentid, $DB->get_records(
                'local_catquizlab_run',
                ['experimentid' => $experimentid],
                '',
                'id, cellkey, replication'
            ));
            $master = (int) ($normalised['seed'] ?? 42);
            $now = time();
            $created = [];
            // One commit with the admission (re-audit 11.12.2026, #194): stopped, resuming or blocked, no run is
            // planned from any path — page, task or command line; paused, the plan is kept (as an order in the line is)
            // and nothing of it is set up until a resume (run_lifecycle::start_drafts() admits each setup).
            $transaction = $DB->start_delegated_transaction();
            $hold = global_control::admit();
            if ($hold !== '' && $hold !== global_control::hold_reason(global_control::PAUSED)) {
                $transaction->allow_commit();

                return ['ok' => false, 'created' => [], 'reason' => $hold];
            }
            foreach (sweep::expand(self::sweep_spec($normalised))['runs'] ?? [] as $run) {
                $key = (string) ($run['cellkey'] ?? '') . '|' . (int) ($run['replication'] ?? 1);
                if (!isset($missing[$key])) {
                    continue;
                }
                $created[] = run_revision::start((int) $DB->insert_record('local_catquizlab_run', self::run_row(
                    $experimentid,
                    $run,
                    $normalised,
                    $master,
                    $now
                )));
                unset($missing[$key]);
            }
            if ($created !== []) {
                run_lifecycle::refresh_experiment_by_id($experimentid);
            }
            $transaction->allow_commit();

            return ['ok' => true, 'created' => $created, 'reason' => ''];
        } finally {
            $lock->release();
        }
    }

    /**
     * Expand an experiment into runs and persist them — once (#186 AK02/AK03, finding of 09.12.2026): under the same lock
     * per experiment as create_missing_runs(), each planned cell (cell key and replication) is inserted only when no row
     * for it exists, read again under the lock. Two starts, a start beside a prepare, a retried task: each run once. Rows
     * that exist are left as they are, whatever their state; nothing is deleted.
     *
     * @param int $experimentid The experiment.
     * @return array{created: int, cells: int, runs: int[]} runs: every planned run's id, created now or before.
     * @throws \moodle_exception If the stored definition does not validate, or another process holds the lock.
     */
    public static function create_sweep(int $experimentid): array {
        global $DB;

        self::$missingmemo = [];
        self::$planmemo = [];
        self::$absentmemo = [];

        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_runs')->get_lock('e' . $experimentid, 10);
        if (!$lock) {
            // Nothing written without the lock; the caller's task is retried by Moodle, a page says so.
            throw new \moodle_exception('experiment:runsbusy', 'local_catquizlab');
        }
        try {
            $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid], '*', MUST_EXIST);
            $definition = json_decode((string) $experiment->configjson, true) ?: [];
            $validation = self::validate($definition);
            if (!$validation['valid']) {
                throw new \moodle_exception(
                    'experiment:invalid',
                    'local_catquizlab',
                    '',
                    implode('; ', $validation['errors'])
                );
            }

            $normalised = $validation['normalised'];
            $expansion = sweep::expand(self::sweep_spec($normalised));
            $master = (int) ($normalised['seed'] ?? 42);
            $now = time();

            $existing = [];
            $rows = $DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id', 'id, cellkey, replication');
            foreach ($rows as $row) {
                $key = (string) $row->cellkey . '|' . (int) $row->replication;
                // The oldest row of a cell stands for it; a duplicate from before is kept, not added to.
                $existing[$key] = $existing[$key] ?? (int) $row->id;
            }
            $runids = [];
            $created = 0;
            $transaction = $DB->start_delegated_transaction();
            // The admission in the same commit (re-audit 11.12.2026, #194): no path — page, task, command line — plans
            // runs while all execution is stopped, resuming or blocked. Paused: kept as a plan, set up after a resume.
            $hold = global_control::admit();
            if ($hold !== '' && $hold !== global_control::hold_reason(global_control::PAUSED)) {
                $transaction->allow_commit();
                throw new \moodle_exception('global:refused_' . $hold, 'local_catquizlab');
            }
            foreach ($expansion['runs'] ?? [] as $run) {
                $key = (string) ($run['cellkey'] ?? '') . '|' . (int) ($run['replication'] ?? 1);
                if (isset($existing[$key])) {
                    $runids[] = $existing[$key];
                    continue;
                }
                $existing[$key] = run_revision::start((int) $DB->insert_record('local_catquizlab_run', self::run_row(
                    $experimentid,
                    $run,
                    $normalised,
                    $master,
                    $now
                )));
                $runids[] = $existing[$key];
                $created++;
            }
            // Expanded, not executed: the runs exist, none of them has run. The
            // status is then kept in step with the runs by run_lifecycle, so the
            // two can never tell different stories.
            run_lifecycle::refresh_experiment_by_id($experimentid);
            $transaction->allow_commit();
        } finally {
            $lock->release();
        }

        // Runs now depend on whatever building blocks the definition cited, so
        // those blocks may no longer be edited in place.
        foreach (['poolpreset', 'personspreset'] as $field) {
            $presetid = (int) ($normalised[$field] ?? 0);
            if ($presetid > 0) {
                preset_library::record_use($presetid, true);
            }
        }

        return [
            'created' => $created,
            'cells'   => count($expansion['cells'] ?? []),
            'runs'    => $runids,
        ];
    }

    /**
     * Build the sweep specification from a normalised definition.
     *
     * The definition carries its own sweep block; everything else the expander
     * needs is the definition itself as the non-swept base. Keeping this in one
     * place is what guarantees the UI and the CLI expand to the same cells.
     *
     * @param mixed[] $normalised The normalised experiment definition.
     * @return array<mixed> The sweep specification.
     */
    public static function sweep_spec(array $normalised): array {
        $sweep = (array) ($normalised['sweep'] ?? []);

        return [
            'base'                        => $normalised,
            'factors'                     => (array) ($sweep['factors'] ?? []),
            'exclude'                     => (array) ($sweep['exclude'] ?? []),
            'replications'                => (int) ($normalised['replications'] ?? 1),
            'seed'                        => (int) ($normalised['seed'] ?? 42),
            'estimatedsecondsperattempt'  => (int) ($sweep['estimatedsecondsperattempt'] ?? 30),
            'maxcells'                    => $sweep['maxcells'] ?? null,
        ];
    }

    /**
     * The number of runs an experiment has.
     *
     * @param int $experimentid The experiment.
     * @return int
     */
    public static function run_count(int $experimentid): int {
        global $DB;

        return (int) $DB->count_records('local_catquizlab_run', ['experimentid' => $experimentid]);
    }

    /**
     * A summary row per experiment, for the overview table.
     *
     * @param mixed[] $conditions Optional field conditions.
     * @return array<array<mixed>> One row per experiment.
     */
    public static function overview(array $conditions = []): array {
        global $DB;

        $rows = [];
        // The runs of all of them counted once (#199 AK02: a query an experiment).
        $counts = $DB->get_records_sql_menu(
            'SELECT experimentid, COUNT(1) FROM {local_catquizlab_run} GROUP BY experimentid'
        );
        foreach ($DB->get_records('local_catquizlab_experiment', $conditions, 'timemodified DESC') as $record) {
            $definition = json_decode((string) $record->configjson, true) ?: [];
            $normalised = (new experiment_definition($definition))->get_normalised();
            $model = (string) ($normalised['model'] ?? '');
            $strategy = (string) ($normalised['strategy'] ?? '');

            $rows[] = [
                'id'           => (int) $record->id,
                'name'         => (string) $record->name,
                'tier'         => (string) $record->tier,
                'status'       => (int) $record->status,
                'statuslabel'  => self::status_label((int) $record->status),
                'model'        => $model,
                'modellabel'   => model_catalog::has($model) ? model_catalog::label($model) : $model,
                'strategy'     => $strategy,
                'strategylabel' => strategy_catalog::has($strategy)
                    ? strategy_catalog::label($strategy)
                    : $strategy,
                'variant'      => (string) ($normalised['pool']['variant'] ?? 'ideal'),
                'stratum'      => (string) ($normalised['persons']['stratum'] ?? ''),
                'severity'     => (string) ($normalised['persons']['severity'] ?? 'none'),
                'replications' => (int) ($normalised['replications'] ?? 1),
                'cells'        => self::cell_count($normalised),
                'runs'         => (int) ($counts[$record->id] ?? 0),
                'timemodified' => (int) $record->timemodified,
            ];
        }

        return $rows;
    }

    /**
     * How many experimental cells a definition expands to.
     *
     * Expanding can fail on an invalid definition, and a draft is allowed to be
     * invalid, so the overview reports a dash rather than refusing to render.
     *
     * @param mixed[] $normalised The normalised definition.
     * @return int|string The cell count, or an em dash when it cannot be determined.
     */
    public static function cell_count(array $normalised) {
        try {
            $expansion = sweep::expand(self::sweep_spec($normalised));
            return count($expansion['cells'] ?? []);
        } catch (\Throwable $e) {
            return '—';
        }
    }

    /**
     * The human-readable name of an experiment status.
     *
     * @param int $status One of the STATUS_* constants.
     * @return string
     */
    public static function status_label(int $status): string {
        $keys = [
            self::STATUS_DRAFT     => 'status:draft',
            self::STATUS_VALIDATED => 'status:validated',
            self::STATUS_EXPANDED  => 'status:expanded',
            self::STATUS_RUNNING   => 'status:experimentrunning',
            self::STATUS_EXECUTED  => 'status:executed',
            self::STATUS_FAILED    => 'status:experimentfailed',
            self::STATUS_ARCHIVED  => 'status:archived',
        ];

        return get_string($keys[$status] ?? 'status:draft', 'local_catquizlab');
    }
}
