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
 * Export of the results currently on screen.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Turns the filtered results into flat data files.
 *
 * The export takes the same filter the screen is showing. Anything else would
 * be a trap: a reader looks at one selection, exports, and gets another. The
 * filter is therefore written into the export's own metadata, so a file that
 * has been moved or renamed still says what it contains.
 *
 * Four levels are offered because analyses ask different questions of the same
 * run: the run level for cell comparisons, the attempt level for per-person
 * outcomes, the subscale level for the local diagnostics, and the item level
 * for the ground truth against what the engine was told. Each level is a flat
 * rectangle — no nesting, no repeated headers — so it opens in a statistics
 * package without being reshaped first.
 */
class results_export {
    /** @var string One row per run. */
    public const LEVEL_RUN = 'run';

    /** @var string One row per attempt. */
    public const LEVEL_ATTEMPT = 'attempt';

    /** @var string One row per subscale of an attempt. */
    public const LEVEL_SUBSCALE = 'subscale';

    /** @var string One row per materialised item. */
    public const LEVEL_ITEM = 'item';

    /** @var float Seconds per pool item and step for TI@n, measured on the engine (0.6 µs) with headroom. */
    public const SECONDS_PER_ITEM_STEP = 0.8e-6;

    /** @var int Above this estimate, TI@n is left out of a step export unless asked for (#99). */
    public const ENGINE_INFO_SOFT_LIMIT = 60;

    /** @var int Above this estimate, TI@n is not offered at all: the download would outrun its time limit. */
    public const ENGINE_INFO_HARD_LIMIT = 540;

    /** @var bool Whether the step level computes TI@n and the remaining potential. */
    public static bool $engineinfo = true;

    /**
     * What TI@n in a step export would cost for this selection, before it is started (#99).
     *
     * Steps times the size of each run's item pool times the measured cost of
     * one item's information: the engine computes the information of every
     * pool item at every step.
     *
     * @param results_query $query The selection.
     * @return array{steps: int, items: int, seconds: float}
     */
    public static function engine_info_cost(results_query $query): array {
        $steps = [];
        foreach ($query->each_observation() as $row) {
            $steps[(int) $row['runid']] = ($steps[(int) $row['runid']] ?? 0) + (int) ($row['nitems'] ?? 0);
        }
        $work = 0.0;
        $items = 0;
        $pools = self::pool_sizes(array_keys($steps));
        foreach ($steps as $runid => $count) {
            $items = max($items, $pools[$runid]);
            $work += $count * $pools[$runid];
        }

        return ['steps' => array_sum($steps), 'items' => $items, 'seconds' => $work * self::SECONDS_PER_ITEM_STEP];
    }

    /**
     * How many items each run's pool has: counted for all of them together (#199 AK02).
     *
     * @param int[] $runids The runs.
     * @return array<int, int> Run => items, 0 included.
     */
    protected static function pool_sizes(array $runids): array {
        global $DB;

        $out = array_fill_keys($runids, 0);
        foreach (array_chunk($runids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $counts = $DB->get_records_sql_menu(
                "SELECT runid, COUNT(1) AS n FROM {local_catquizlab_item} WHERE runid {$insql} GROUP BY runid",
                $params
            );
            foreach ($counts as $runid => $n) {
                $out[(int) $runid] = (int) $n;
            }
        }

        return $out;
    }

    /**
     * The row counts of every level that is counted from the sittings, and the cost of TI@n, in one pass (#147).
     *
     * The export tab used to read the whole selection once per level: four passes for four numbers, and a fifth
     * for the cost estimate.
     *
     * @param results_query $query The selection.
     * @return array{counts: array<string, int>, cost: array{steps: int, items: int, seconds: float}}
     */
    public static function all_row_counts(results_query $query): array {
        global $DB;

        $runs = [];
        $steps = [];
        $sittings = 0;
        foreach ($query->each_observation() as $row) {
            $sittings++;
            $runid = (int) $row['runid'];
            $runs[$runid] = true;
            $steps[$runid] = ($steps[$runid] ?? 0) + (int) ($row['nitems'] ?? 0);
        }
        $work = 0.0;
        $pool = 0;
        $sizes = self::pool_sizes(array_keys($steps));
        foreach ($steps as $runid => $count) {
            $pool = max($pool, $sizes[$runid]);
            $work += $count * $sizes[$runid];
        }
        // The run and item downloads are per run of the selection, whatever validity its sittings have: one row per
        // run (with its count of sittings, 0 included) and one per materialised item of those runs. The tab counted
        // runs with a sitting of the chosen validity and item uses of sittings - 605 000 for a download of 1 250 rows
        // (provenance snapshot, audit 11.11.2026, #115).
        $selectionruns = array_keys($query->runs());
        $itemrows = 0;
        if ($selectionruns !== []) {
            [$inruns, $runparams] = $DB->get_in_or_equal($selectionruns, SQL_PARAMS_NAMED, 'run');
            $itemrows = $DB->count_records_select('local_catquizlab_item', 'runid ' . $inruns, $runparams);
        }
        $counts = [
            self::LEVEL_RUN => count($selectionruns),
            // The rows the export of this selection has: one per sitting of the chosen validity. The size check
            // counts every sitting with a trace, valid or not, and the table said so for an export of fewer rows.
            self::LEVEL_ATTEMPT => $sittings,
            self::LEVEL_STEP => array_sum($steps),
            // At most: which of them have an estimate and are of the chosen validity is decided scale by scale.
            self::LEVEL_SUBSCALE => self::most_subscale_rows($selectionruns),
            self::LEVEL_ITEM => $itemrows,
        ];
        foreach (array_keys(self::levels()) as $level) {
            if (!array_key_exists($level, $counts)) {
                $counts[$level] = self::row_count($query, $level);
            }
        }

        return ['counts' => $counts, 'cost' => ['steps' => array_sum($steps), 'items' => $pool,
            'seconds' => $work * self::SECONDS_PER_ITEM_STEP]];
    }

    /** @var string One row per step of every sitting (#106). */
    public const LEVEL_STEP = 'step';

    /** @var string Export level: mode-specific detection, one row per scale result (#114). */
    public const LEVEL_DETECTION = 'detection';

    /** @var string Export level: mode-specific detection, the summary per mode and baseline (#114). */
    public const LEVEL_DETECTIONSUMMARY = 'detectionsummary';

    /** @var string Export level: mode-specific detection, the plotted points — one per twin and common subscale (#144). */
    public const LEVEL_DETECTIONPOINTS = 'detectionpoints';

    /** @var string Export level: one row per execution of a sitting, failed ones included, with its cause (#134). */
    public const LEVEL_EXECUTION = 'execution';

    /** @var string Export level: one row per new measurement of a sitting, beside the one it replaced (#215). */
    public const LEVEL_REMEASUREMENT = 'remeasurement';

    /** @var string[] The columns of the execution level. */
    public const EXECUTION_COLUMNS = [
        'attemptid', 'runid', 'tryno', 'outcome', 'reasoncode', 'reasonlabel', 'workerid', 'correlationid',
        'engineattemptid', 'runtimems', 'time', 'detail',
    ];

    /** @var string[] The columns of the step level. */
    public const STEP_COLUMNS = [
        'attemptid', 'runid', 'strategy', 'step', 'questionid', 'subscaleid', 'score',
        'esttheta', 'se', 'ti_played', 'ti_at_n', 'ti_remaining_min', 'ti_remaining_max', 'scales_estimated',
        // After the step, from the engine's record of every change (#106): empty where it kept none.
        'scales_active', 'scales_locked', 'scales_dropped',
        // The pairing keys (#155 AK5): the same twin and the same canonical item in every strategy cell of a
        // replication, and the RNG schema the answer was drawn under (1: per run; 2: common per twin and item).
        'replication', 'twinid', 'itemkey', 'rngschema',
        // How the answer was drawn, for runs under RNG schema 2 (#155 AK5), empty for runs before: the seed, the
        // common random number u from it, the true ability the item asked for, the true category probabilities
        // ("p0;p1;…"), the category drawn and its score fraction. Dichotomous: correct when u < p1; polytomous:
        // the smallest k with u < p0 + … + pk. score is what the engine recorded; oraclefraction what was drawn.
        'rngseed', 'uniform', 'trueability', 'trueprobs', 'responsecategory', 'oraclefraction',
        // The engine's record of the answer (#156 AK4), empty where it kept none: the question's slot in the
        // sitting, when the answer was stored (Unix time), the question state after it, and what was answered.
        'slot', 'steptime', 'responsestate', 'responsesummary',
    ];

    /**
     * The levels an export can be taken at.
     *
     * @return array<string, string> Level => language string key.
     */
    public static function levels(): array {
        return [
            self::LEVEL_RUN      => 'export:levelrun',
            self::LEVEL_ATTEMPT  => 'export:levelattempt',
            self::LEVEL_SUBSCALE => 'export:levelsubscale',
            self::LEVEL_ITEM     => 'export:levelitem',
            self::LEVEL_STEP     => 'export:levelstep',
            self::LEVEL_DETECTION => 'export:leveldetection',
            self::LEVEL_DETECTIONSUMMARY => 'export:leveldetectionsummary',
            self::LEVEL_DETECTIONPOINTS => 'export:leveldetectionpoints',
            self::LEVEL_EXECUTION => 'export:levelexecution',
            self::LEVEL_REMEASUREMENT => 'export:levelremeasurement',
        ];
    }

    /**
     * The most rows the subscale level can have: a sitting has at most one per subscale of its run.
     *
     * The tab used to add up every scale a sitting's trace names — the root and the categories too, which have no row
     * (20 for a download of 6). The exact number is known only once every sitting's scales have been judged, which is the
     * download itself; so the bound is told, and told as one.
     *
     * @param int[] $runids The runs of the selection.
     * @return int
     */
    public static function most_subscale_rows(array $runids): int {
        global $DB;

        $total = 0;
        foreach (array_chunk($runids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $scales = $DB->get_records_sql_menu("SELECT runid, COUNT(DISTINCT catscaleid) AS n FROM {local_catquizlab_scalemap}
                WHERE runid {$insql} AND level = :level AND categoryindex IS NOT NULL AND subscaleindex IS NOT NULL
             GROUP BY runid", $params + ['level' => scale_provisioner::LEVEL_SUBSCALE]);
            $sittings = $DB->get_records_sql_menu("SELECT runid, COUNT(1) AS n FROM {local_catquizlab_attempt}
                WHERE runid {$insql} AND status IN (:collected, :validated) GROUP BY runid", $params + [
                'collected' => attempt_scheduler::STATUS_COLLECTED, 'validated' => attempt_scheduler::STATUS_VALIDATED]);
            foreach ($scales as $runid => $n) {
                $total += (int) $n * (int) ($sittings[$runid] ?? 0);
            }
        }

        return $total;
    }

    /**
     * How many rows an export would have, without building it.
     *
     * Opening the export tab used to build all four datasets — run, sitting,
     * subscale and item — so that four numbers could be printed beside four
     * download links. On a large experiment that is the whole export, four
     * times over, to answer "how big is it".
     *
     * @param results_query $query The selection.
     * @param string $level One of the LEVEL_ constants.
     * @return int
     */
    public static function row_count(results_query $query, string $level): int {
        global $DB;

        // Counted from the stream, never from a materialised selection.
        $observations = $query->each_observation();

        switch ($level) {
            case self::LEVEL_RUN:
            case self::LEVEL_ITEM:
            case self::LEVEL_ATTEMPT:
                // As the download has them (#115): all_row_counts() counts them so.
                return self::all_row_counts($query)['counts'][$level];

            case self::LEVEL_STEP:
                // One row per question each sitting was asked.
                $total = 0;
                foreach ($observations as $row) {
                    $total += (int) ($row['nitems'] ?? 0);
                }

                return $total;

            case self::LEVEL_SUBSCALE:
                return self::most_subscale_rows(array_keys($query->runs()));

            case self::LEVEL_DETECTION:
            case self::LEVEL_DETECTIONSUMMARY:
            case self::LEVEL_DETECTIONPOINTS:
                // Known once it is computed: every sitting of every validity is read for it.
                return -1;

            case self::LEVEL_EXECUTION:
                [$where, $params] = self::execution_select($query);
                return $where === '' ? 0 : $DB->count_records_select('local_catquizlab_attemptlog', $where, $params);

            case self::LEVEL_REMEASUREMENT:
                [$where, $params] = self::execution_select($query);
                return $where === '' ? 0 : $DB->count_records_select('local_catquizlab_remeasure', $where, $params);

            default:
                return 0;
        }
    }

    /**
     * An export's columns and a stream of its rows.
     *
     * The same rows as {@see dataset()}, yielded one at a time for the two
     * levels that grow with the number of sittings. The download and the raw
     * data view read this; nothing then holds the export in memory.
     *
     * @param results_query $query The selection.
     * @param string $level One of the LEVEL_ constants.
     * @return array{columns: string[], rows: iterable<mixed>}
     */
    public static function iterate(results_query $query, string $level): array {
        switch ($level) {
            case self::LEVEL_STEP:
                return ['columns' => self::STEP_COLUMNS, 'rows' => self::step_rows($query)];
            case self::LEVEL_ATTEMPT:
                return ['columns' => self::ATTEMPT_COLUMNS, 'rows' => self::attempt_rows(
                    $query->each_observation(),
                    array_map('intval', array_keys($query->runs()))
                )];
            case self::LEVEL_SUBSCALE:
                return self::subscales($query, true);
            case self::LEVEL_DETECTION:
                return mode_detection::export($query);
            case self::LEVEL_EXECUTION:
                return ['columns' => self::EXECUTION_COLUMNS, 'rows' => self::execution_rows($query)];
            default:
                return self::dataset($query, $level);
        }
    }

    /**
     * The executions of the selection's runs, as a condition on local_catquizlab_attemptlog.
     *
     * Every execution, whatever became of it: a failed one is the point of this level.
     *
     * @param results_query $query The selection.
     * @return array<mixed> [string $where, array $params]; '' where the selection has no run.
     */
    protected static function execution_select(results_query $query): array {
        global $DB;

        $runids = array_map('intval', array_keys($query->runs()));
        if ($runids === []) {
            return ['', []];
        }
        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'exrun');

        return ['runid ' . $insql, $params];
    }

    /**
     * One row per execution: when, by whom, how it ended and why (#134).
     *
     * @param results_query $query The selection.
     * @return \Generator<array<mixed>>
     */
    protected static function execution_rows(results_query $query): \Generator {
        global $DB;

        [$where, $params] = self::execution_select($query);
        if ($where === '') {
            return;
        }
        $labels = [];
        $records = $DB->get_recordset_select('local_catquizlab_attemptlog', $where, $params, 'runid ASC, attemptid ASC, id ASC');
        try {
            foreach ($records as $record) {
                $code = (string) ($record->reasoncode ?? '');
                $labels[$code] ??= $code === '' ? '' : reason_catalog::label($code);
                yield [
                    'attemptid' => (int) $record->attemptid,
                    'runid' => (int) $record->runid,
                    'tryno' => (int) $record->tryno,
                    'outcome' => (string) $record->outcome,
                    'reasoncode' => $code,
                    'reasonlabel' => $labels[$code],
                    'workerid' => (string) ($record->workerid ?? ''),
                    'correlationid' => (string) ($record->correlationid ?? ''),
                    'engineattemptid' => (int) ($record->engineattemptid ?? 0),
                    'runtimems' => (int) ($record->runtimems ?? 0),
                    'time' => date('c', (int) $record->timecreated),
                    'detail' => attempt_history::redact((string) ($record->detail ?? '')),
                ];
            }
        } finally {
            $records->close();
        }
    }

    /** @var string[] The columns of the sitting-level export. */
    public const ATTEMPT_COLUMNS = [
        'attemptid', 'runid', 'personid', 'twinid', 'replication', 'tier',
        'strategy', 'model', 'variant', 'strength', 'stratum', 'severity',
        'truetheta', 'esttheta', 'error', 'nitems', 'se', 'stopreason',
        'stopreached', 'runtimems',
        // How and where each sitting ended (#106).
        'endreasoncode', 'endreasonlabel', 'finalti', 'activescalesatend',
        // How the true abilities were drawn, and the scale range they and the
        // engine's estimates live in (#102) — on every row, so that a CSV
        // without metadata still says it. Appended: no column moves.
        'abilitydistribution', 'abilitymean', 'abilitysd', 'abilitymin', 'abilitymax',
        // TI@n at the end (#106): the n most informative pool items at the
        // final estimate, n the test length — from the engine. finalti above
        // is the information of the items played.
        'finaltiatn',
        // Three things kept apart (#118): did the engine finish, did it end as
        // the design planned, may it go into the figures — and why not.
        'valid', 'validityreason', 'enginefinished', 'designstopreached',
        // Both verdicts (#112): the engine's definitions for every strategy, and
        // the engine's own verdict word for word (empty where it gave none).
        'uniformvalid', 'enginevalid',
        // The limits of its test this sitting broke, as rule keys (#123): empty where none.
        'contractviolations',
        // Valid, invalid or unknown under the rule in force, and the engine's verdict in the same three
        // words, with why it gave none (re-audit 16.10., AK 7). Appended: no column moves.
        'validitystate', 'engineverdict', 'engineunknownreason',
        // The engine's productive item count beside nitems (#123), and whether the engine gave a verdict at all
        // (#112) — each separately checkable. Appended: no column moves.
        'productiveitems', 'engineverdictavailable',
        // The statistical rules alone, apart from the end of the test (#112). Appended: no column moves.
        'statisticalvalid',
        // Three levels of how a sitting ended, kept apart (#134, audit 11.11.2026): the terminal code from the
        // history (the collected row's; the last failure's only where nothing was collected), the transport events
        // of executions that failed and were retried, the answer submissions reconciled and continued, and how
        // many executions it took. Appended: no column moves.
        'terminalreasoncode', 'transportevents', 'recoveredevents', 'executions',
        // Where the global standard error comes from (#197): se is the engine's of the root scale of the same
        // attempt — for an older sitting the root's error it kept where the stored value was a subscale's —, sestored
        // the value the sitting stored, unchanged, sesource the provenance (se_source), serule its version.
        // Appended: no column moves.
        'sestored', 'sesource', 'serule',
        // Measured again (#215): how often, how the sitting ended the first time, and whether the items came in the same
        // order as in the measurement before ('same', 'prefix', 'different'). 0 and empty for every other sitting.
        // Appended: no column moves.
        'remeasurements', 'originalend', 'itemsequence',
    ];

    /** @var string[] One row per subscale of a sitting. */
    public const SUBSCALE_COLUMNS = [
        'attemptid', 'runid', 'personid', 'twinid', 'strategy', 'variant',
        'stratum', 'severity', 'category', 'subscale',
        'truetheta', 'esttheta', 'truedelta', 'estdelta', 'error',
        'localse', 'items', 'within1se', 'within2se',
        // Validity per scale (#112): by the engine's definitions, why not,
        // and the engine's own verdict.
        'fraction', 'scalevalid', 'scalereasons', 'enginescalevalid', 'enginescalereasons',
        // The column 'items' is what was administered on the scale, from the
        // sitting's own steps (#113): empty where that is not known, 0 only where it
        // is certain. Where it is from, why it is not known, its diagnostic
        // class, and the engine's count of answered items beside it.
        'itemssource', 'itemsreason', 'itemclass', 'itemsanswered',
        // In the figures or not (#115): a valid scale result of a valid sitting; and its state, by which the filters
        // "invalid" and "unknown" select (#157, 0.7.71).
        'valid', 'validitystate',
        // Why there is no deviation, no error and no coverage: the sitting's global reference is not known (#197 AK03).
        'referencereason',
    ];

    /**
     * @var array<int, array{distribution: string, mean: float, sd: ?float, min: float, max: float}> Ability distribution
     *     and range by run, for this request.
     */
    protected static array $abilities = [];

    /**
     * @var array<int, array{replication: int, rngschema: int, items: array<mixed>, run: ?\stdClass,
     *     truth: array<int, \stdClass>}> The run in hand: replication, RNG schema, its items' keys and ground truth by
     *     question.
     */
    protected static array $pairing = [];

    /**
     * TI@n at the end of a sitting, from the engine; null where its pool is not there.
     *
     * @param mixed[] $observation The observation.
     * @return float|null
     */
    protected static function final_ti_at_n(array $observation): ?float {
        global $DB;

        $runid = (int) $observation['runid'];
        $n = (int) ($observation['nitems'] ?? 0);
        if ($observation['esttheta'] === null || $n < 1 || !engine_information::available()) {
            return null;
        }
        if (!array_key_exists($runid, self::$finalpools)) {
            $root = self::$roots[$runid][0] ?? (int) $DB->get_field_sql(
                'SELECT catscaleid FROM {local_catquizlab_scalemap}
                  WHERE runid = ? AND parentcatscaleid = 0 ORDER BY generation DESC',
                [$runid],
                IGNORE_MULTIPLE
            );
            // The engine's own name of the model: the observation carries the plugin's key ('2pl').
            $model = model_catalog::has((string) ($observation['model'] ?? ''))
                ? model_catalog::engine_key((string) $observation['model']) : '';
            self::$finalpools[$runid] = $root > 0 && $model !== ''
                ? engine_information::pool($runid, $root, $model, self::$roots[$runid][1] ?? null) : null;
        }

        $pool = self::$finalpools[$runid];

        return engine_information::step((float) $observation['esttheta'], $pool, $n, [], 0)['tiatn'];
    }

    /** @var array<int, mixed> Item pools by run, for TI@n at the end. */
    protected static array $finalpools = [];

    /** @var array<int, array{0: int, 1: int}> By run read ahead: its newest root scale and that scale's context. */
    protected static array $roots = [];

    /** @var array<int, array{remeasurements: int, originalend: string, itemsequence: string}> Sittings measured again. */
    protected static array $remeasured = [];

    /** @var int Runs whose settings are read together: their items are in memory at once. */
    protected const AHEAD = 20;

    /**
     * What the rows of a run need of the run, read for it and the next ones together (#199 AK02): nine queries a run before.
     *
     * @param int $runid The run in hand.
     * @param int[] $runids The runs of the selection, in their order; empty: this one only.
     * @return void
     */
    protected static function ahead(int $runid, array $runids): void {
        global $DB;

        if (isset(self::$roots[$runid])) {
            return;
        }
        $at = array_search($runid, $runids, true);
        $chunk = $at === false ? [$runid] : array_slice($runids, (int) $at, self::AHEAD);
        // The items' scales for all of them, when the first is asked for.
        engine_validity::preload($chunk);
        [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
        $records = $DB->get_records_list('local_catquizlab_run', 'id', $chunk);
        $counts = $DB->get_records_sql_menu(
            "SELECT runid, COUNT(1) AS n FROM {local_catquizlab_item} WHERE runid {$insql} GROUP BY runid",
            $params
        );
        $found = array_fill_keys($chunk, [0, 0]);
        $scales = $DB->get_records_select(
            'local_catquizlab_scalemap',
            "runid {$insql} AND parentcatscaleid = 0",
            $params,
            'generation ASC, id DESC',
            'id, runid, catscaleid, contextid'
        );
        foreach ($scales as $scale) {
            $found[(int) $scale->runid] = [(int) $scale->catscaleid, (int) $scale->contextid];
        }
        self::$roots = $found + self::$roots;
        self::$remeasured += remeasure::of_sittings($chunk);
        foreach ($records as $id => $record) {
            self::run_ability((int) $id, $record);
            run_contract::remember((int) $id, $record, (int) ($counts[$id] ?? 0));
        }
    }

    /**
     * One page of a level's rows, and how many there are.
     *
     * Of the sittings only those of the page are made into rows: the others are counted, and nothing is looked up for them.
     *
     * @param results_query $query The selection.
     * @param string $level The level.
     * @param int $first The first row.
     * @param int $count How many.
     * @return array{columns: string[], rows: array<array<mixed>>, total: int}
     */
    public static function page(results_query $query, string $level, int $first, int $count): array {
        $rows = [];
        $total = 0;
        if ($level === self::LEVEL_ATTEMPT) {
            foreach ($query->each_observation() as $observation) {
                if ($total >= $first && $total < $first + $count) {
                    array_push($rows, ...iterator_to_array(self::attempt_rows([$observation]), false));
                }
                $total++;
            }

            return ['columns' => self::ATTEMPT_COLUMNS, 'rows' => $rows, 'total' => $total];
        }
        $dataset = self::iterate($query, $level);
        foreach ($dataset['rows'] as $row) {
            if ($total >= $first && $total < $first + $count) {
                $rows[] = $row;
            }
            $total++;
        }

        return ['columns' => $dataset['columns'], 'rows' => $rows, 'total' => $total];
    }

    /**
     * Forget what this request has looked up — for tests, which reuse run ids.
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$abilities = [];
        self::$roots = [];
        self::$remeasured = [];
        self::$finalpools = [];
        self::$pairing = [];
        test_flow::reset_caches();
    }

    /**
     * A run's ability distribution and scale range, as its definition sets them (#102).
     *
     * @param int $runid The run.
     * @param \stdClass|null $record Its row, where it is at hand.
     * @return array{distribution: string, mean: float, sd: ?float, min: float, max: float}
     */
    public static function run_ability(int $runid, ?\stdClass $record = null): array {
        global $DB;

        if (!isset(self::$abilities[$runid])) {
            $record ??= $DB->get_record('local_catquizlab_run', ['id' => $runid]);
            $d = ability_distribution::of($record ? run_registry::definition_for($record) : []);
            self::$abilities[$runid] = [
                'distribution' => (string) $d['distribution'],
                'mean' => (float) $d['mean'],
                'sd' => $d['distribution'] === ability_distribution::UNIFORM ? null : (float) $d['sd'],
                'min' => (float) $d['min'],
                'max' => (float) $d['max'],
            ];
        }

        return self::$abilities[$runid];
    }

    /**
     * One row per step, with SE and TI@n where they agree with the engine (#106).
     *
     * Row by row: a step level of fifty thousand sittings is a million rows.
     *
     * @param results_query $query The selection.
     * @return \Generator
     */
    protected static function step_rows(results_query $query): \Generator {
        // Every sitting's steps: whole traces, in batches, not one query per sitting (#147).
        $query->whole_traces();
        foreach ($query->each_observation() as $observation) {
            // Step by step: the whole trace.
            $detail = $observation + results_query::detail($observation, true);
            $flow = test_flow::steps($detail);
            if (self::$engineinfo) {
                $flow = test_flow::with_engine_information(
                    $flow,
                    (array) ($detail['trace'] ?? []),
                    (int) $observation['runid'],
                    results_query::run_maxitems((int) $observation['runid'])
                );
            }
            $pairing = self::run_pairing((int) $observation['runid']);
            $person = (object) ['id' => (int) ($observation['personid'] ?? 0),
                'twinid' => (string) ($observation['twinid'] ?? '')];
            foreach ($flow['steps'] as $step) {
                $questionid = (int) $step['questionid'];
                $drawn = self::drawn($pairing, $person, (array) ($detail['profile'] ?? []), $questionid);
                yield [
                    'attemptid'        => (int) $observation['attemptid'],
                    'runid'            => (int) $observation['runid'],
                    'strategy'         => (string) $observation['strategy'],
                    'step'             => (int) $step['step'],
                    'questionid'       => (int) $step['questionid'],
                    'subscaleid'       => (int) $step['scaleid'],
                    'score'            => $step['fraction'],
                    'esttheta'         => $step['ability'],
                    'se'               => $step['se'],
                    // The information of the items played, and TI@n — the n most
                    // informative items of the pool — as the engine computes it.
                    'ti_played'        => $step['ti'],
                    'ti_at_n'          => $step['tiatn'] ?? null,
                    'ti_remaining_min' => $step['tiremainingmin'] ?? null,
                    'ti_remaining_max' => $step['tiremaining'] ?? null,
                    'scales_estimated' => $step['scalesestimated'],
                    'scales_active'    => $step['activescales'] ?? null,
                    'scales_locked'    => $step['lockedscales'] ?? null,
                    'scales_dropped'   => $step['droppedscales'] ?? null,
                    'replication'      => $pairing['replication'],
                    'twinid'           => (string) ($observation['twinid'] ?? ''),
                    'itemkey'          => (string) ($pairing['items'][$questionid]['itemkey'] ?? ''),
                    'rngschema'        => $pairing['rngschema'],
                ] + $drawn + [
                    'slot'             => $step['slot'] ?? null,
                    'steptime'         => $step['time'] ?? null,
                    'responsestate'    => $step['state'] ?? null,
                    'responsesummary'  => $step['responsesummary'] ?? null,
                ];
            }
        }
    }

    /**
     * The run in hand's replication, RNG schema, item keys and, under schema 2, its items' ground truth.
     *
     * One run at a time: the observations come run by run, and every run's pool held at once would grow with the
     * experiment.
     *
     * @param int $runid The run.
     * @return array{replication: int, rngschema: int, items: array<mixed>, run: ?\stdClass, truth: array<int, \stdClass>}
     */
    public static function run_pairing(int $runid): array {
        global $DB;

        if (!isset(self::$pairing[$runid])) {
            $chunk = self::pairing_group($runid);
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $runs = $DB->get_records_select(
                'local_catquizlab_run',
                "id $insql",
                $params,
                '',
                'id, masterseed, replication, manifestjson'
            );
            $schemas = [];
            foreach ($chunk as $id) {
                $schemas[$id] = isset($runs[$id])
                    ? seed_domains::rng_schema(json_decode((string) $runs[$id]->manifestjson, true) ?: []) : 1;
            }
            $truth = array_fill_keys($chunk, []);
            $drawn = array_keys(array_filter($schemas, static fn(int $schema): bool => $schema >= 2));
            if ($drawn !== []) {
                [$insql, $params] = $DB->get_in_or_equal($drawn, SQL_PARAMS_NAMED, 'run');
                $rows = $DB->get_recordset_select('local_catquizlab_item', "runid $insql", $params, '', 'id, runid, questionid, '
                    . 'itemkey, model, truedifficulty, discrimination, guessing, stepsjson, truecategory, truesubscale');
                foreach ($rows as $row) {
                    $of = (int) $row->runid;
                    unset($row->runid);
                    $truth[$of][(int) $row->questionid] = $row;
                }
                $rows->close();
            }
            $items = item_identity::for_runs($chunk);
            self::$pairing = [];
            foreach ($chunk as $id) {
                self::$pairing[$id] = [
                    'replication' => isset($runs[$id]) ? (int) $runs[$id]->replication : 0,
                    'rngschema' => $schemas[$id],
                    'items' => $items[$id] ?? [],
                    'run' => $runs[$id] ?? null,
                    'truth' => $truth[$id],
                ];
            }
        }

        return self::$pairing[$runid];
    }

    /** @var int Items of several runs held together by run_pairing(). */
    protected const PAIRED_ITEMS = 10000;

    /** @var array<int, int> The runs whose pairing will be asked for, in that order => their items. */
    protected static array $pairingahead = [];

    /**
     * Name the runs run_pairing() will be asked for next: it reads them several at once then (#199 AK02).
     *
     * @param int[] $runids The runs, in the order they come.
     * @return void
     */
    public static function pairings_ahead(array $runids): void {
        global $DB;

        self::$pairingahead = array_fill_keys($runids, 0);
        foreach (array_chunk($runids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $counts = $DB->get_records_sql_menu(
                "SELECT runid, COUNT(1) AS n FROM {local_catquizlab_item} WHERE runid {$insql} GROUP BY runid",
                $params
            );
            foreach ($counts as $runid => $n) {
                self::$pairingahead[(int) $runid] = (int) $n;
            }
        }
    }

    /**
     * A run and those named after it, as many as may be held together.
     *
     * @param int $runid The run in hand.
     * @return int[]
     */
    protected static function pairing_group(int $runid): array {
        $out = [$runid];
        $at = array_search($runid, array_keys(self::$pairingahead), true);
        if ($at !== false) {
            $items = self::$pairingahead[$runid];
            foreach (array_slice(self::$pairingahead, (int) $at + 1, null, true) as $next => $n) {
                $items += $n;
                if ($items > self::PAIRED_ITEMS) {
                    break;
                }
                $out[] = (int) $next;
            }
        }

        return $out;
    }

    /**
     * How a step's answer was drawn (#155 AK5), recomputed by the function that drew it: only under RNG schema 2 and
     * for items with their ground truth. Runs from before keep empty cells — their answers are not reconstructed.
     *
     * @param mixed[] $pairing From run_pairing().
     * @param \stdClass $person The person (id, twinid).
     * @param mixed[] $profile The person's profile.
     * @param int $questionid The question.
     * @return array<mixed> rngseed, uniform, trueability, trueprobs, responsecategory, oraclefraction.
     */
    public static function drawn(array $pairing, \stdClass $person, array $profile, int $questionid): array {
        $truth = $pairing['truth'][$questionid] ?? null;
        // Lab items always know their true category; without it the oracle would look the scale up, a query a step.
        if (
            $pairing['rngschema'] < 2 || $truth === null || $pairing['run'] === null || (string) $truth->itemkey === ''
                || (int) $truth->truecategory <= 0 || $person->twinid === '' || $profile === []
        ) {
            return ['rngseed' => '', 'uniform' => '', 'trueability' => '', 'trueprobs' => '', 'responsecategory' => '',
                'oraclefraction' => ''];
        }
        $draw = twin_response::draw($pairing['run'], $person, $profile, $truth, [], $questionid);

        return [
            'rngseed' => $draw['seed'],
            'uniform' => round($draw['uniform'], 9),
            'trueability' => round($draw['ability'], 6),
            'trueprobs' => implode(';', array_map(static fn(float $p): string => sprintf('%.6f', $p), $draw['probabilities'])),
            'responsecategory' => $draw['category'],
            'oraclefraction' => $draw['fraction'],
        ];
    }

    /**
     * Sitting-level export rows from observations.
     *
     * @param iterable $observations Rows or a stream of rows. (Shape: iterable<mixed>.)
     * @param int[] $runids The runs of the selection, in their order: what a run's rows need is read for several at once.
     * @return \Generator<array<mixed>>
     */
    protected static function attempt_rows(iterable $observations, array $runids = []): \Generator {
        foreach ($observations as $observation) {
            self::ahead((int) $observation['runid'], $runids);
            $row = [];
            foreach (self::ATTEMPT_COLUMNS as $column) {
                $value = $observation[$column] ?? null;
                // Booleans are written as 0 and 1: a statistics package reads
                // those, and "true"/"" would silently become a factor level.
                $row[$column] = is_bool($value) ? (int) $value : $value;
            }
            $row['finaltiatn'] = self::final_ti_at_n($observation);
            $row['valid'] = !empty($observation['valid']) ? 1 : 0;
            $row['validityreason'] = (string) ($observation['validityreason'] ?? '');
            $row['enginefinished'] = !empty($observation['enginefinished']) ? 1 : 0;
            $row['designstopreached'] = !empty($observation['designstopreached']) ? 1 : 0;
            $row['uniformvalid'] = !empty($observation['uniformvalid']) ? 1 : 0;
            $row['enginevalid'] = $observation['enginevalid'] === null ? '' : ((int) $observation['enginevalid']);
            $ability = self::run_ability((int) $observation['runid']);
            $row['abilitydistribution'] = $ability['distribution'];
            $row['abilitymean'] = $ability['mean'];
            $row['abilitysd'] = $ability['sd'];
            $row['abilitymin'] = $ability['min'];
            $row['abilitymax'] = $ability['max'];
            $row['contractviolations'] = implode(' ', run_contract::check_observation($observation));
            $row['serule'] = se_source::VERSION;
            $row['validitystate'] = (string) ($observation['validitystate'] ?? '');
            $row['engineverdict'] = $observation['enginevalid'] === null ? result_validity::UNKNOWN
                : ($observation['enginevalid'] ? result_validity::VALID : result_validity::INVALID);
            $row['engineunknownreason'] = (string) ($observation['engineunknownreason'] ?? '');
            $productive = $observation['productiveitems'] ?? null;
            $row['productiveitems'] = $productive === null ? '' : (int) $productive;
            $row['engineverdictavailable'] = $observation['enginevalid'] === null ? 0 : 1;
            $row['statisticalvalid'] = !empty($observation['statisticalvalid']) ? 1 : 0;
            $row['terminalreasoncode'] = (string) ($observation['storedreasoncode'] ?? '');
            $row['transportevents'] = (string) ($observation['transportevents'] ?? '');
            $row['recoveredevents'] = (string) ($observation['recoveredevents'] ?? '');
            $row['executions'] = (int) ($observation['executions'] ?? 0);
            $row = array_replace($row, self::$remeasured[(int) $observation['attemptid']] ?? ['remeasurements' => 0,
                'originalend' => '', 'itemsequence' => '']);
            yield $row;
        }
    }

    /**
     * Build the dataset of one level under a filter.
     *
     * @param results_query $query The filtered data source.
     * @param string $level One of the LEVEL_* constants.
     * @return array{columns: string[], rows: array<array<mixed>>}
     * @throws \coding_exception If the level is unknown.
     */
    public static function dataset(results_query $query, string $level): array {
        switch ($level) {
            case self::LEVEL_RUN:
                return self::runs($query);
            case self::LEVEL_ATTEMPT:
                return self::attempts($query);
            case self::LEVEL_SUBSCALE:
                return self::subscales($query);
            case self::LEVEL_ITEM:
                return self::items($query);
            case self::LEVEL_STEP:
                return ['columns' => self::STEP_COLUMNS, 'rows' => iterator_to_array(self::step_rows($query), false)];
            case self::LEVEL_DETECTION:
                $detection = mode_detection::export($query);
                return ['columns' => $detection['columns'], 'rows' => iterator_to_array($detection['rows'], false)];
            case self::LEVEL_DETECTIONSUMMARY:
                return mode_detection::summary_rows(mode_detection::analysis_of($query));
            case self::LEVEL_DETECTIONPOINTS:
                return mode_detection::point_rows(mode_detection::analysis_of($query));
            case self::LEVEL_EXECUTION:
                return ['columns' => self::EXECUTION_COLUMNS, 'rows' => iterator_to_array(self::execution_rows($query), false)];
            case self::LEVEL_REMEASUREMENT:
                return ['columns' => remeasure::COLUMNS, 'rows' => remeasure::rows(array_keys($query->runs()))];
            default:
                throw new \coding_exception('Unknown export level: ' . $level);
        }
    }

    /**
     * One row per run, with its coordinates and aggregate outcomes.
     *
     * @param results_query $query The data source.
     * @return array{columns: string[], rows: array<array<mixed>>}
     */
    protected static function runs(results_query $query): array {
        $columns = [
            'runid', 'experimentid', 'experiment', 'cellkey', 'replication', 'tier',
            'strategy', 'model', 'variant', 'strength', 'stratum', 'severity',
            'attempts', 'rmse', 'bias', 'correlation', 'meanse', 'meanitems',
            'stopsuccess', 'meanruntimems',
        ];

        // Streamed, without the item lists no figure here reads (#147): the whole selection with every item of every
        // sitting was most of this export's memory.
        $byrun = [];
        foreach ($query->each_observation() as $observation) {
            unset($observation['items']);
            $byrun[$observation['runid']][] = $observation;
        }

        $rows = [];
        foreach ($query->runs() as $runid => $run) {
            $members = $byrun[$runid] ?? [];
            $outcomes = $members === [] ? [] : robustness_analysis::outcomes($members);
            $rows[] = [
                'runid'         => $runid,
                'experimentid'  => $run['experimentid'],
                'experiment'    => $run['experiment'],
                'cellkey'       => $run['cellkey'],
                'replication'   => $run['replication'],
                'tier'          => $run['tier'] ?? '',
                'strategy'      => $run['strategy'],
                'model'         => $run['model'],
                'variant'       => $run['variant'],
                'strength'      => $run['strength'],
                'stratum'       => $run['stratum'],
                'severity'      => $run['severity'],
                'attempts'      => count($members),
                'rmse'          => $outcomes['rmse'] ?? null,
                'bias'          => $outcomes['bias'] ?? null,
                'correlation'   => $outcomes['correlation'] ?? null,
                'meanse'        => $outcomes['se'] ?? null,
                'meanitems'     => $outcomes['nitems'] ?? null,
                'stopsuccess'   => $outcomes['stopsuccess'] ?? null,
                'meanruntimems' => $outcomes['runtimems'] ?? null,
            ];
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * One row per attempt.
     *
     * @param results_query $query The data source.
     * @return array{columns: string[], rows: array<array<mixed>>}
     */
    protected static function attempts(results_query $query): array {
        // One column list for both paths, streamed and built: a second copy of
        // it drifted the first time a column was added (#106).
        return [
            'columns' => self::ATTEMPT_COLUMNS,
            'rows'    => iterator_to_array(self::attempt_rows(
                $query->each_observation(),
                array_map('intval', array_keys($query->runs()))
            ), false),
        ];
    }

    /**
     * One row per subscale of an attempt.
     *
     * @param results_query $query The data source.
     * @param bool $stream Rows as a stream rather than an array.
     * @return ($stream is true ? array{columns: string[], rows: \Generator<array<mixed>>}
     *     : array{columns: string[], rows: list<array<mixed>>})
     */
    protected static function subscales(results_query $query, bool $stream = false): array {
        $columns = self::SUBSCALE_COLUMNS;

        // The rows of the analysis itself, by its rule (#115): a valid scale
        // result of a valid sitting, unless the invalid ones or all are asked
        // for — which then come with their reasons, the certain zeros included.
        $rows = (static function () use ($query, $columns): \Generator {
            foreach ($query->each_subscale_observation(true) as $observation) {
                $observation['scalereasons'] = implode(',', (array) $observation['scalereasons']);
                $observation['enginescalereasons'] = implode(',', (array) ($observation['enginescalereasons'] ?? []));
                $row = [];
                foreach ($columns as $column) {
                    $value = $observation[$column] ?? null;
                    $row[$column] = is_bool($value) ? (int) $value : $value;
                }
                yield $row;
            }
        })();

        return ['columns' => $columns, 'rows' => $stream ? $rows : iterator_to_array($rows, false)];
    }

    /**
     * One row per materialised item: the ground truth beside the engine's view.
     *
     * @param results_query $query The data source.
     * @return array{columns: string[], rows: array<array<mixed>>}
     */
    protected static function items(results_query $query): array {
        return export_dataset::items(array_keys($query->runs()));
    }

    /**
     * The metadata that travels with an export.
     *
     * A results file outlives the screen it came from. Without the filter, the
     * aggregation level and the versions it was produced under, a reader cannot
     * tell what the numbers refer to — and a file whose provenance is unclear
     * is not usable as evidence.
     *
     * @param results_query $query The data source.
     * @param string $level The export level.
     * @param bool $afterrows Written after the rows: the provenance is taken from the pass that read them.
     * @param int|null $rows The rows already written and counted; null to count them here.
     * @return array<mixed> The metadata block.
     */
    public static function metadata(results_query $query, string $level, bool $afterrows = false, ?int $rows = null): array {
        global $CFG, $USER;

        $plugin = new \stdClass();
        require($CFG->dirroot . '/local/catquizlab/version.php');

        // After the rows of a level that reads every sitting, from that pass.
        $provenance = $query->provenance($afterrows && in_array($level, [self::LEVEL_ATTEMPT, self::LEVEL_SUBSCALE], true));

        // The columns and the count, not the dataset: metadata used to build
        // the whole export to say how many rows it had, and the JSON download
        // then built it a second time to write them.
        // Counted while they were written, where they were: counting them here
        // read the whole level once more — every sitting and every scale of it.
        $stream = self::iterate($query, $level);
        $count = $rows;
        if ($count === null) {
            $count = 0;
            foreach ($stream['rows'] as $unused) {
                $count++;
            }
        }
        $dataset = ['columns' => $stream['columns']];

        return [
            'schema'        => 'local_catquizlab/results',
            'schemaversion' => 1,
            'level'         => $level,
            'leveldescription' => get_string(self::levels()[$level], 'local_catquizlab'),
            'filter'        => $query->get_filter(),
            'runs'          => $provenance['runs'],
            'attempts'      => $provenance['attempts'],
            'replications'  => $provenance['replications'],
            'people'        => $provenance['people'],
            'cells'         => $provenance['cells'],
            'rows'          => $count,
            'columns'       => $dataset['columns'],
            'dispersion'    => $provenance['dispersion'],
            // How the intervals were computed and over which unit (#127).
            'uncertainty'   => [
                'interval' => get_string('dispersion:interval', 'local_catquizlab'),
                'unit' => get_string('dispersion:unit', 'local_catquizlab'),
                'se' => get_string('dispersion:se', 'local_catquizlab'),
                'rmse' => get_string('dispersion:rmse', 'local_catquizlab'),
                'description' => get_string('dispersion:ci95', 'local_catquizlab'),
            ],
            // Per run: the distribution of the true abilities, its parameters,
            // the share expected outside the range, and the range written to
            // the engine's root scale (#102) — as the manifest records them.
            'ability'       => self::ability_by_run($query),
            // What the rows are made of, from the plan down (#115): sittings
            // planned, started, failed, collected, valid; why the others are
            // not; where the design lost something — and, for a level made of
            // scale results, the same for those. Counted by the pass that
            // wrote the rows, so the two cannot differ.
            'population'    => analysis_population::metadata($query, $query->scale_coverage_if_read()),
            'exported'      => date('c'),
            'exportedby'    => (int) ($USER->id ?? 0),
            'plugin'        => [
                'component' => 'local_catquizlab',
                'version'   => $plugin->version ?? null,
                'release'   => $plugin->release ?? null,
            ],
            'environment'   => [
                'moodlerelease' => $CFG->release ?? null,
                'phpversion'    => PHP_VERSION,
            ],
            // The engine version is part of what a result depends on, and it
            // is recorded per run in the manifest; the export points at that
            // rather than duplicating a lookup.
            'engine'        => ['available' => environment::engine_available()],
        ];
    }

    /**
     * The ability block of every run in the selection, as in its manifest (#102).
     *
     * @param results_query $query The selection.
     * @return array<int, array<mixed>>
     */
    protected static function ability_by_run(results_query $query): array {
        global $DB;

        $out = [];
        $configs = [];
        foreach (array_chunk(array_map('intval', array_keys($query->runs())), 100) as $chunk) {
            $records = $DB->get_records_list('local_catquizlab_run', 'id', $chunk, '', 'id, experimentid, manifestjson');
            // In the order of the selection, whatever the order the database lists them in.
            foreach ($chunk as $runid) {
                if (isset($records[$runid])) {
                    $definition = run_registry::definition_for($records[$runid], $configs);
                    $out[$runid] = test_provisioner::effective_parameters($definition)['ability'];
                }
            }
        }

        return $out;
    }

    /**
     * Render a dataset as CSV.
     *
     * @param mixed[] $dataset A dataset from {@see self::dataset()}.
     * @return string
     */
    public static function to_csv(array $dataset): string {
        $lines = [implode(',', $dataset['columns'])];

        foreach ($dataset['rows'] as $row) {
            $cells = [];
            foreach ($dataset['columns'] as $column) {
                $value = $row[$column] ?? null;
                if ($value === null) {
                    // An empty field, not the string "null": a missing value
                    // must not arrive as a category of its own.
                    $cells[] = '';
                    continue;
                }
                if (is_bool($value)) {
                    $cells[] = (int) $value;
                    continue;
                }
                if (is_float($value) || is_int($value)) {
                    $cells[] = (string) $value;
                    continue;
                }
                $cells[] = '"' . str_replace('"', '""', (string) $value) . '"';
            }
            $lines[] = implode(',', $cells);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Render a dataset as JSON, with its metadata attached.
     *
     * @param results_query $query The data source.
     * @param string $level The export level.
     * @return string
     */
    public static function to_json(results_query $query, string $level): string {
        $dataset = self::dataset($query, $level);

        return json_encode(
            [
                'metadata' => self::metadata($query, $level),
                'data'     => $dataset['rows'],
            ],
            // What cannot be encoded is an error, not an empty export.
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
                | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Write an export straight to the client, a row at a time.
     *
     * A download used to hold the dataset and the finished string at once: for
     * a large experiment that is the export twice over in memory, to send it
     * once. Rows go out as they are formatted and the buffer is flushed, so
     * what is held is one row.
     *
     * The dataset itself is still built in one piece — that is RESULTS-001,
     * and it is bounded for now by the size ceiling on the page.
     *
     * Writing only: the caller sends the headers, which keeps this testable
     * and keeps one job in one place.
     *
     * @param results_query $query The selection.
     * @param string $level One of the LEVEL_ constants.
     * @param string $format csv or json.
     * @param string $target Where it goes: the answer, or a file.
     * @return void
     */
    public static function stream(
        results_query $query,
        string $level,
        string $format,
        string $target = 'php://output'
    ): void {
        // A stream of rows, not a dataset: nothing here holds the export.
        $dataset = self::iterate($query, $level);

        $out = fopen($target, 'w');
        if ($out === false) {
            throw new \coding_exception('The output stream cannot be opened for the export');
        }

        if ($format === 'csv') {
            spreadsheet_csv::row($out, $dataset['columns']);
            foreach ($dataset['rows'] as $row) {
                $line = [];
                foreach ($dataset['columns'] as $column) {
                    $line[] = $row[$column] ?? '';
                }
                spreadsheet_csv::row($out, $line);
            }
        } else {
            // Written by hand rather than json_encode() on the whole thing,
            // which would build the very string this exists to avoid.
            // The metadata last: it counts the sittings, and the rows have just
            // been read — written first, it read every sitting once more
            // beforehand. The order of keys means nothing in JSON.
            fwrite($out, '{"columns":' . json_encode($dataset['columns']));
            fwrite($out, ',"rows":[');
            $first = true;
            $written = 0;
            foreach ($dataset['rows'] as $row) {
                fwrite($out, ($first ? '' : ',') . json_encode($row, JSON_UNESCAPED_SLASHES));
                $first = false;
                $written++;
            }
            fwrite($out, '],"metadata":' . json_encode(self::metadata($query, $level, true, $written), JSON_UNESCAPED_SLASHES)
                . '}');
        }

        fclose($out);
    }

    /**
     * Write an export to a file of this request, of one state of the results from its first row to its last (#199 AK05).
     *
     * What changes while it is read ends the reading; it is then read once more from the beginning. A file sent row by
     * row could not take back the rows it had sent.
     *
     * @param mixed[] $filter The selection.
     * @param string $level One of the LEVEL_ constants.
     * @param string $format csv or json.
     * @return string The file.
     */
    public static function to_file(array $filter, string $level, string $format): string {
        $file = make_request_directory() . '/export.' . $format;
        try {
            self::stream(new results_query($filter), $level, $format, $file);
        } catch (\moodle_exception $e) {
            if ($e->errorcode !== 'snapshot:changed') {
                throw $e;
            }
            result_snapshots::afresh();
            self::stream(new results_query($filter), $level, $format, $file);
        }

        return $file;
    }

    /**
     * A file name that carries the level and the filter.
     *
     * @param results_query $query The data source.
     * @param string $level The export level.
     * @param string $extension The file extension without a dot.
     * @return string
     */
    public static function filename(results_query $query, string $level, string $extension): string {
        $parts = ['catquizlab', $level];
        foreach ($query->get_filter() as $key => $value) {
            $parts[] = $key . '-' . clean_param((string) $value, PARAM_ALPHANUMEXT);
        }
        $parts[] = date('Ymd-His');

        return implode('_', $parts) . '.' . $extension;
    }
}
