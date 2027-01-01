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
 * Listing, filtering and comparing runs.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Reads the run registry for the UI: filtered listings, run detail and the
 * cell-level aggregation a comparison needs.
 *
 * A run's experimental coordinates — strategy, model, pool variant, stratum,
 * severity — are not columns on the run row; they live in the definition the
 * cell was expanded from. Rather than denormalise them into the table, this
 * class resolves them per run and offers them as filters. That keeps the stored
 * run as the record of what happened and the definition as the single source
 * for what it means.
 *
 * The aggregation groups by cell rather than by run, because a cell with
 * replications is the unit the design compares: one mean with its spread, not
 * a hundred individual numbers.
 */
class run_registry {
    /** @var string[] The filters a caller may apply. */
    public const FILTERS = [
        'experimentid', 'status', 'strategy', 'model', 'variant', 'stratum', 'severity', 'replication',
    ];

    /** @var int Rows returned per page by default. */
    public const PER_PAGE = 50;

    /**
     * List runs, resolved and filtered.
     *
     * @param mixed[] $filters Field => value, restricted to {@see self::FILTERS}.
     * @param int $page Zero-based page number.
     * @param int $perpage Rows per page.
     * @return array{rows: array<array<mixed>>, total: int} The page of rows and the filtered total.
     */
    public static function listing(array $filters = [], int $page = 0, int $perpage = self::PER_PAGE): array {
        global $DB;

        // Only the experiment, status and replication are real columns, so only
        // those narrow the query; the rest are resolved from the definition and
        // filtered in PHP.
        $conditions = [];
        if (!empty($filters['experimentid'])) {
            $conditions['experimentid'] = (int) $filters['experimentid'];
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $conditions['status'] = (int) $filters['status'];
        }
        if (!empty($filters['replication'])) {
            $conditions['replication'] = (int) $filters['replication'];
        }

        // The page first, then what is said of its runs (#199 AK02): every run of the site used to be described with four
        // questions each, and fifty of them shown.
        $perpage = max(1, $perpage);
        $offset = max(0, $page) * $perpage;
        if (array_filter(array_intersect_key($filters, array_flip(self::DESIGN_FILTERS))) === []) {
            $total = $DB->count_records('local_catquizlab_run', $conditions);
            $records = $DB->get_records('local_catquizlab_run', $conditions, 'id DESC', '*', $offset, $perpage);

            return ['rows' => array_values(self::describe_many($records)), 'total' => $total];
        }

        // A filter on the design is answered from the definitions, which are read a few hundred at a time and not kept.
        $ids = [];
        foreach (self::each_design($conditions, 'id DESC') as $runid => $design) {
            if (self::matches($design, $filters)) {
                $ids[] = $runid;
            }
        }
        $wanted = array_slice($ids, $offset, $perpage);
        $records = $wanted === [] ? [] : $DB->get_records_list('local_catquizlab_run', 'id', $wanted, 'id DESC');

        return ['rows' => array_values(self::describe_many($records)), 'total' => count($ids)];
    }

    /** @var string[] The filters answered from a run's definition; the others are columns. */
    protected const DESIGN_FILTERS = ['strategy', 'model', 'variant', 'stratum', 'severity'];

    /**
     * The design coordinates of runs, one after the other: from their definitions alone, nothing counted.
     *
     * @param mixed[] $conditions Column conditions.
     * @param string $sort The order.
     * @return \Generator<int, array<string, string>> Run => strategy, model, variant, stratum, severity, replication.
     */
    protected static function each_design(array $conditions, string $sort): \Generator {
        global $DB;

        $configs = [];
        $ids = array_keys($DB->get_records('local_catquizlab_run', $conditions, $sort, 'id'));
        foreach (array_chunk($ids, 200) as $chunk) {
            $records = $DB->get_records_list('local_catquizlab_run', 'id', $chunk);
            foreach ($chunk as $id) {
                if (!isset($records[$id])) {
                    continue;
                }
                $definition = self::definition_for($records[$id], $configs);
                yield (int) $id => [
                    'strategy' => (string) ($definition['strategy'] ?? ''),
                    'model' => (string) ($definition['model'] ?? ''),
                    'variant' => (string) ($definition['pool']['variant'] ?? 'ideal'),
                    'stratum' => (string) ($definition['persons']['stratum'] ?? ''),
                    'severity' => (string) ($definition['persons']['severity'] ?? 'none'),
                    'replication' => (string) (int) $records[$id]->replication,
                    'experimentid' => (string) (int) $records[$id]->experimentid,
                    'status' => (string) (int) $records[$id]->status,
                ];
            }
        }
    }

    /**
     * Describe one run: its coordinates, status and progress.
     *
     * @param \stdClass $record The run record.
     * @param mixed[]|null $known What {@see describe_many()} counted for it: attempts, done, failed, experiment.
     * @param mixed[][] $configs The experiments' definitions read so far (definition_for()).
     * @return array<mixed>
     */
    public static function describe(\stdClass $record, ?array $known = null, array &$configs = []): array {
        global $DB;

        $definition = self::definition_for($record, $configs);
        $model = (string) ($definition['model'] ?? '');
        $strategy = (string) ($definition['strategy'] ?? '');
        if ($known !== null) {
            $attempts = (int) ($known['attempts'] ?? 0);
            $done = (int) ($known['done'] ?? 0);
            $experiment = (string) ($known['experiment'] ?? '');
        } else {
            $attempts = $DB->count_records('local_catquizlab_attempt', ['runid' => $record->id]);
            // Collected or validated (#141): the sitting statuses, not the run's. ">= run finished (30)" counted the
            // validated, failed and cancelled sittings as done and the collected ones (20) not at all.
            $done = $DB->count_records_select(
                'local_catquizlab_attempt',
                'runid = :runid AND status IN (:collected, :validated)',
                ['runid' => $record->id, 'collected' => attempt_scheduler::STATUS_COLLECTED,
                    'validated' => attempt_scheduler::STATUS_VALIDATED]
            );
            $experiment = (string) $DB->get_field('local_catquizlab_experiment', 'name', ['id' => $record->experimentid]);
        }

        return [
            'id'            => (int) $record->id,
            'experimentid'  => (int) $record->experimentid,
            'experiment'    => $experiment,
            'cellkey'       => (string) $record->cellkey,
            'replication'   => (int) $record->replication,
            'seed'          => (int) $record->seed,
            'masterseed'    => (int) ($record->masterseed ?? 0),
            'status'        => (int) $record->status,
            // Paused by the circuit breaker and finished with failures are not
            // "running" and "finished" (#133): said with their cause and count.
            'statuslabel'   => self::status_label_of($record, $attempts - $done, $known['failed'] ?? null),
            'actions'       => registry::allowed_actions((int) $record->status),
            'terminal'      => registry::is_terminal((int) $record->status),
            'strategy'      => $strategy,
            'strategylabel' => strategy_catalog::has($strategy) ? strategy_catalog::label($strategy) : $strategy,
            'model'         => $model,
            'modellabel'    => model_catalog::has($model) ? model_catalog::label($model) : $model,
            'variant'       => (string) ($definition['pool']['variant'] ?? 'ideal'),
            'recipe'        => (array) ($definition['pool']['recipe'] ?? []),
            'budget'        => self::budget_key($definition),
            'strength'      => self::disturbance_strength(
                (string) ($definition['pool']['variant'] ?? 'ideal'),
                (array) ($definition['pool']['recipe'] ?? [])
            ),
            'stratum'       => (string) ($definition['persons']['stratum'] ?? ''),
            'severity'      => (string) ($definition['persons']['severity'] ?? 'none'),
            'attempts'      => $attempts,
            'attemptsdone'  => $done,
            // Rounded down: 997 of 1000 is 99 %, not 100 % — only all of them is all (#141, #166).
            'progress'      => $attempts > 0 ? (int) floor(100 * $done / $attempts) : 0,
            'timecreated'   => (int) $record->timecreated,
            'timemodified'  => (int) $record->timemodified,
            'duration'      => max(0, (int) $record->timemodified - (int) $record->timecreated),
        ];
    }

    /**
     * Describe many runs, with what {@see describe()} counts per run read in three queries for all of them (#147):
     * a selection of three hundred runs asked four questions per run before anything else.
     *
     * @param \stdClass[] $records The run records.
     * @return array<int, array<mixed>> Run id => description, in the order given.
     */
    public static function describe_many(array $records): array {
        global $DB;

        if ($records === []) {
            return [];
        }
        $runids = array_map(static fn(\stdClass $r): int => (int) $r->id, $records);
        $known = array_fill_keys($runids, ['attempts' => 0, 'done' => 0, 'failed' => 0, 'cancelled' => 0, 'experiment' => '']);
        foreach (array_chunk($runids, 1000) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $counts = $DB->get_records_sql(
                'SELECT runid, COUNT(1) AS attempts,
                        SUM(CASE WHEN status IN (:collected, :validated) THEN 1 ELSE 0 END) AS done,
                        SUM(CASE WHEN status = :failed THEN 1 ELSE 0 END) AS failed,
                        SUM(CASE WHEN status = :cancelled THEN 1 ELSE 0 END) AS cancelled
                   FROM {local_catquizlab_attempt}
                  WHERE runid ' . $in . '
               GROUP BY runid',
                // The sitting statuses (#141), not the run's.
                $params + ['collected' => attempt_scheduler::STATUS_COLLECTED,
                    'validated' => attempt_scheduler::STATUS_VALIDATED, 'failed' => attempt_scheduler::STATUS_FAILED,
                    'cancelled' => attempt_scheduler::STATUS_CANCELLED]
            );
            foreach ($counts as $runid => $count) {
                $known[(int) $runid] = ['attempts' => (int) $count->attempts, 'done' => (int) $count->done,
                    'failed' => (int) $count->failed, 'cancelled' => (int) $count->cancelled, 'experiment' => ''];
            }
        }
        $experimentids = array_values(array_unique(array_map(
            static fn(\stdClass $r): int => (int) $r->experimentid,
            $records
        )));
        [$in, $params] = $DB->get_in_or_equal($experimentids, SQL_PARAMS_NAMED, 'exp');
        $names = $DB->get_records_select_menu('local_catquizlab_experiment', 'id ' . $in, $params, '', 'id, name');
        $out = [];
        $configs = [];
        foreach ($records as $record) {
            $facts = $known[(int) $record->id];
            $facts['experiment'] = (string) ($names[(int) $record->experimentid] ?? '');
            $out[(int) $record->id] = self::describe($record, $facts, $configs);
        }

        return $out;
    }

    /**
     * The item budget of a run as one comparable token.
     *
     * Written as "global 20-25 / subscale 3-5": the two ends of a budget only
     * mean something together, so a filter has to offer the condition rather
     * than four separate numbers.
     *
     * @param mixed[] $definition The normalised definition.
     * @return string
     */
    public static function budget_key(array $definition): string {
        $global = (array) ($definition['budgets']['global'] ?? []);
        $subscale = (array) ($definition['budgets']['subscale'] ?? []);
        if ($global === [] && $subscale === []) {
            return '';
        }

        return sprintf(
            '%d-%d/%d-%d',
            (int) ($global['minitems'] ?? 0),
            (int) ($global['maxitems'] ?? 0),
            (int) ($subscale['minitems'] ?? 0),
            (int) ($subscale['maxitems'] ?? 0)
        );
    }

    /**
     * The strength of a pool disturbance, on the scale that variant uses.
     *
     * Robustness is read against the size of the disturbance, so the design
     * needs one number per run that says how badly the pool was disturbed. Each
     * variant measures that differently — a share of affected items, a shift in
     * logits, a stretch factor — so the figure is only comparable within a
     * variant, which is how the robustness view groups it.
     *
     * @param string $variant The pool variant.
     * @param mixed[] $recipe The variant recipe.
     * @return float|null The strength, or null for the ideal pool and unknown variants.
     */
    public static function disturbance_strength(string $variant, array $recipe): ?float {
        $recipe = pool_mutator::apply_recipe_defaults($variant, $recipe);

        switch ($variant) {
            case 'depleted':
            case 'taggingerror':
            case 'calibrationerror':
                return isset($recipe['fraction']) ? round((float) $recipe['fraction'], 6) : null;
            case 'shifted':
                return isset($recipe['shift']) ? round(abs((float) $recipe['shift']), 6) : null;
            case 'stretched':
                return isset($recipe['factor']) ? round((float) $recipe['factor'], 6) : null;
            case 'gappy':
                if (isset($recipe['gapmin'], $recipe['gapmax'])) {
                    return round((float) $recipe['gapmax'] - (float) $recipe['gapmin'], 6);
                }
                return null;
            default:
                // The ideal pool has no disturbance, and 'combined' has several
                // that do not reduce to one number.
                return null;
        }
    }

    /**
     * The unit the strength of a variant is measured in.
     *
     * @param string $variant The pool variant.
     * @return string A language string key suffix, or an empty string when there is no strength.
     */
    public static function strength_unit(string $variant): string {
        $units = [
            'depleted'         => 'share',
            'taggingerror'     => 'share',
            'calibrationerror' => 'share',
            'shifted'          => 'logits',
            'stretched'        => 'factor',
            'gappy'            => 'logits',
        ];

        return $units[$variant] ?? '';
    }

    /**
     * The full detail of one run, for its detail page.
     *
     * @param int $runid The run.
     * @return array{run: array<mixed>, manifest: array<mixed>, metrics: array<mixed>, failure: string|null}
     */
    public static function detail(int $runid): array {
        global $DB;

        $record = $DB->get_record('local_catquizlab_run', ['id' => $runid], '*', MUST_EXIST);
        $manifest = json_decode((string) $record->manifestjson, true) ?: [];

        return [
            'run'      => self::describe($record),
            'manifest' => $manifest,
            'metrics'  => report_builder::run_report($runid)['scopes'] ?? [],
            'failure'  => self::failure_detail($record),
        ];
    }

    /**
     * A diagnostically useful failure description, or null when the run is fine.
     *
     * "Run failed." is not an answer anybody can act on. When a stage recorded
     * why it stopped, that reason is what belongs on the screen.
     *
     * @param \stdClass $record The run record.
     * @return string|null
     */
    protected static function failure_detail(\stdClass $record): ?string {
        if ((int) $record->status !== registry::STATUS_FAILED) {
            return null;
        }
        $manifest = json_decode((string) $record->manifestjson, true) ?: [];
        $reason = $manifest['config']['failure'] ?? null;

        return is_string($reason) && $reason !== ''
            ? $reason
            : get_string('run:failedunknown', 'local_catquizlab');
    }

    /**
     * Aggregate a metric across the cells of an experiment.
     *
     * Groups the runs by the value of the chosen factor, so two strategies or
     * two pool variants can be put side by side with their mean, spread and a
     * 95% interval over the replications.
     *
     * @param int $experimentid The experiment.
     * @param string $metric The metric name, e.g. rmse.
     * @param string $groupby One of {@see self::FILTERS}, e.g. strategy.
     * @param string $scope The result scope, usually 'run'.
     * @return array<array<mixed>> One row per group, sorted by group label.
     */
    public static function compare(
        int $experimentid,
        string $metric,
        string $groupby = 'strategy',
        string $scope = 'run'
    ): array {
        global $DB;

        if (!in_array($groupby, self::FILTERS, true)) {
            throw new \coding_exception('Unknown grouping factor: ' . $groupby);
        }

        $records = $DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC');

        $groups = [];
        // The runs' coordinates and their values, each read once for all of them (#199 AK02).
        $stored = [];
        foreach (array_chunk(array_keys($records), 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $stored += $DB->get_records_select_menu(
                'local_catquizlab_result',
                "runid $insql AND metric = :metric AND scope = :scope",
                $params + ['metric' => $metric, 'scope' => $scope],
                'id DESC',
                'runid, value'
            );
        }
        foreach (self::describe_many($records) as $runid => $row) {
            $key = (string) ($row[$groupby] ?? '');
            $value = $stored[$runid] ?? null;
            if ($value === null) {
                continue;
            }
            $groups[$key][] = (float) $value;
        }

        $rows = [];
        foreach ($groups as $key => $values) {
            $stability = trend_analysis::stability($values);
            $n = count($values);
            $sd = $stability['sd'];
            // A normal-approximation interval on the mean over replications.
            // With fewer than two replications there is no spread to report,
            // and pretending otherwise would suggest a precision that is not there.
            $halfwidth = ($n > 1 && $sd !== null) ? 1.96 * $sd / sqrt($n) : null;

            $rows[] = [
                'group'  => $key,
                'label'  => self::group_label($groupby, $key),
                'n'      => $n,
                'mean'   => $stability['mean'],
                'sd'     => $sd,
                'ci95lo' => $halfwidth === null ? null : round($stability['mean'] - $halfwidth, 6),
                'ci95hi' => $halfwidth === null ? null : round($stability['mean'] + $halfwidth, 6),
            ];
        }

        usort($rows, static fn(array $a, array $b): int => strcmp($a['label'], $b['label']));

        return $rows;
    }

    /** @var array<int, array<string, array<string, string>>> The distinct designs of a scope, read once a request. */
    protected static array $designs = [];

    /**
     * The distinct values a factor takes among an experiment's runs.
     *
     * @param int|null $experimentid Restrict to one experiment, or null for all.
     * @param string $factor One of {@see self::FILTERS}.
     * @return array<string, string> Value => label, for a filter menu.
     */
    public static function factor_values(?int $experimentid, string $factor): array {
        $conditions = $experimentid !== null ? ['experimentid' => $experimentid] : [];
        $values = [];
        // Every factor of a scope from one reading of the definitions: a filter bar asks for five of them.
        $scope = $experimentid ?? 0;
        if (!isset(self::$designs[$scope])) {
            self::$designs = [$scope => []];
            foreach (self::each_design($conditions, 'id ASC') as $design) {
                self::$designs[$scope][implode('|', $design)] = $design;
            }
        }
        foreach (self::$designs[$scope] as $row) {
            $value = (string) ($row[$factor] ?? '');
            if ($value !== '') {
                $values[$value] = self::group_label($factor, $value);
            }
        }
        ksort($values);

        return $values;
    }

    /**
     * The publication label of a factor value.
     *
     * @param string $factor The factor name.
     * @param string $value The value.
     * @return string
     */
    public static function group_label(string $factor, string $value): string {
        if ($factor === 'strategy' && strategy_catalog::has($value)) {
            // Marked where the engine no longer plays it: a historic run keeps
            // its strategy and says so, rather than being renamed or hidden.
            return strategy_catalog::display_label($value);
        }
        if ($factor === 'model' && model_catalog::has($value)) {
            return model_catalog::label($value);
        }
        if ($factor === 'budget' && $value !== '') {
            [$global, $subscale] = array_pad(explode('/', $value), 2, '');

            return get_string('filter:budgetlabel', 'local_catquizlab', (object) [
                'global'   => $global,
                'subscale' => $subscale,
            ]);
        }
        foreach (['variant' => 'variant:', 'stratum' => 'stratum:', 'severity' => 'severity:'] as $name => $prefix) {
            if ($factor === $name) {
                $key = $prefix . $value;
                $manager = get_string_manager();
                if ($manager->string_exists($key, 'local_catquizlab')) {
                    return get_string($key, 'local_catquizlab');
                }
            }
        }

        return $value;
    }

    /**
     * The human-readable name of a run status.
     *
     * @param int $status One of the registry STATUS_* constants.
     * @return string
     */
    public static function status_label(int $status): string {
        $keys = [
            registry::STATUS_DRAFT       => 'status:draft',
            registry::STATUS_SCHEDULED   => 'status:scheduled',
            registry::STATUS_READY       => 'status:ready',
            registry::STATUS_RUNNING     => 'status:running',
            registry::STATUS_AGGREGATING => 'status:aggregating',
            registry::STATUS_FINISHED    => 'status:finished',
            registry::STATUS_FAILED      => 'status:failed',
            registry::STATUS_CANCELLED   => 'status:cancelled',
        ];

        return get_string($keys[$status] ?? 'status:draft', 'local_catquizlab');
    }

    /**
     * A run's status as shown: with the circuit breaker's cause, or the failures it finished with (#133).
     *
     * @param \stdClass $record The run.
     * @param int $notdone Sittings not finished.
     * @param int|null $failed Failed sittings, where the caller counted them already.
     * @return string
     */
    public static function status_label_of(\stdClass $record, int $notdone = 0, ?int $failed = null): string {
        global $DB;

        $status = (int) $record->status;
        $manifest = json_decode((string) ($record->manifestjson ?? ''), true) ?: [];
        $reason = (string) ($manifest['lifecycle']['pausedreason'] ?? '');
        if (!empty($manifest['lifecycle']['paused']) && strpos($reason, circuit_breaker::PAUSE_REASON) === 0) {
            $cause = substr($reason, strlen(circuit_breaker::PAUSE_REASON) + 1);

            return get_string('status:pausedbreaker', 'local_catquizlab', reason_catalog::label($cause));
        }
        if ($status === registry::STATUS_FINISHED) {
            $failed = $failed ?? $DB->count_records(
                'local_catquizlab_attempt',
                ['runid' => (int) $record->id, 'status' => attempt_scheduler::STATUS_FAILED]
            );
            if ($failed > 0) {
                return get_string('status:finishedwithfailures', 'local_catquizlab', $failed);
            }
        }

        return self::status_label($status);
    }

    /**
     * All statuses as a filter menu.
     *
     * @return array<int, string>
     */
    public static function status_menu(): array {
        $menu = [];
        foreach (
            [
            registry::STATUS_DRAFT,
            registry::STATUS_SCHEDULED,
            registry::STATUS_RUNNING,
            registry::STATUS_FINISHED,
            registry::STATUS_FAILED,
            ] as $status
        ) {
            $menu[$status] = self::status_label($status);
        }
        return $menu;
    }

    /**
     * The normalised definition a run was expanded from.
     *
     * @param \stdClass $record The run record.
     * @param mixed[][] $configs The experiments' definitions read so far, by experiment (kept by a caller
     *     that asks for many runs, so that each experiment is read once).
     * @return array<mixed>
     */
    public static function definition_for(\stdClass $record, array &$configs = []): array {
        global $DB;

        // The manifest holds the definition as it was at expansion time, which
        // is what this run actually used. The experiment row is the fallback
        // for runs created before manifests carried it.
        $manifest = json_decode((string) $record->manifestjson, true) ?: [];
        if (isset($manifest['config']['definition']) && is_array($manifest['config']['definition'])) {
            return $manifest['config']['definition'];
        }

        // Read once per experiment where the caller keeps $configs for its runs (#199 AK02: once a run before).
        $experimentid = (int) $record->experimentid;
        if (!array_key_exists($experimentid, $configs)) {
            $configjson = (string) $DB->get_field('local_catquizlab_experiment', 'configjson', ['id' => $experimentid]);
            $configs[$experimentid] = $configjson === '' ? [] : experiment_definition::from_json($configjson)->get_normalised();
        }

        return $configs[$experimentid];
    }

    /**
     * Whether a described run satisfies the PHP-side filters.
     *
     * @param mixed[] $row The described run.
     * @param mixed[] $filters The requested filters.
     * @return bool
     */
    protected static function matches(array $row, array $filters): bool {
        foreach (['strategy', 'model', 'variant', 'stratum', 'severity'] as $key) {
            if (!empty($filters[$key]) && (string) $row[$key] !== (string) $filters[$key]) {
                return false;
            }
        }
        return true;
    }

    /**
     * Bind a run to its activity (#161 AK3, re-audit 08.12.2026): the course module and its adaptive quiz instance
     * together. The instance is what the run owns in the engine — the CAT rows a deep deletion may clean once the
     * course module is gone are those of this instance, never of one derived from CAT attempts.
     *
     * @param int $runid The run.
     * @param int $cmid The adaptive quiz's course module.
     * @return void
     */
    public static function bind_activity(int $runid, int $cmid): void {
        global $DB;

        $instance = $DB->get_field_sql(
            "SELECT cm.instance FROM {course_modules} cm JOIN {modules} m ON m.id = cm.module AND m.name = 'adaptivequiz'
              WHERE cm.id = ?",
            [$cmid]
        );
        // Both in one statement (0.8.0, #161 AK3, re-audit 0.7.99): no reader sees the activity without its instance or
        // the instance of the activity before. Only these two columns: a run's status is written in one place only
        // (run_status_log_test), not here.
        $DB->execute(
            'UPDATE {local_catquizlab_run} SET testcmid = :cmid, testinstance = :instance WHERE id = :id',
            ['cmid' => $cmid, 'instance' => $instance === false ? null : (int) $instance, 'id' => $runid]
        );
        run_revision::bump($runid);
    }
}
