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
 * The single data source behind every results view.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Resolves the results filter into observations, and aggregates them.
 *
 * Every tab, table and chart reads from here. That is a requirement rather than
 * tidiness: a figure in a chart and the same figure in the table below it must
 * come from one computation, or a reader has no way to tell which of two
 * disagreeing numbers to believe.
 *
 * The unit of observation is one attempt — one simulated person taking one
 * test. Aggregation happens afterwards and always says which level it is on,
 * because an aggregated point must not look like a single observation.
 */
class results_query {
    /** @var string[] The filters a results view understands. */
    public const FILTERS = [
        'experimentid', 'tier', 'model', 'strategy', 'variant', 'stratum', 'severity',
        'replication', 'cellkey', 'budget', 'validityrule',
        // One run, and which sittings by validity (#118). Both were dropped here
        // without a word: a query for one run read every run, and "all" read
        // only the valid ones.
        'runid', 'validity',
    ];

    /** @var string Dispersion reported as the standard deviation over replications. */
    public const DISPERSION_SD = 'sd';

    /** @var string Dispersion reported as a 95% confidence interval on the mean. */
    public const DISPERSION_CI95 = 'ci95';

    /** @var string Dispersion reported as median and interquartile range. */
    public const DISPERSION_IQR = 'iqr';

    /** @var array<mixed> The active filter. */
    protected array $filter;

    /** @var string The sitting and person whose detail is cached. */
    protected static string $detailfor = '';

    /** @var array{profile: array<mixed>, trace: array<mixed>} The cached detail of that attempt. */
    protected static array $detail = ['profile' => [], 'trace' => []];

    /** @var array<mixed>|null Cached observations. */
    protected ?array $observations = null;

    /** @var array<int, array<mixed>>|null The runs of the scope before any factor filter, read once (#122). */
    protected ?array $scoperuns = null;

    /**
     * Construct for a filter.
     *
     * @param mixed[] $filter Field => value, restricted to {@see self::FILTERS}.
     */
    public function __construct(array $filter = []) {
        $this->filter = array_intersect_key($filter, array_flip(self::FILTERS));
        // A new evaluation reads the engine's thresholds and scales afresh (#112).
        engine_validity::begin();
    }

    /**
     * The active filter, as applied.
     *
     * @return array<mixed>
     */
    public function get_filter(): array {
        return $this->filter;
    }

    /**
     * The runs the filter selects, keyed by run id.
     *
     * @return array<array<mixed>> Run coordinate rows from {@see run_registry::describe()}.
     */
    public function runs(): array {
        global $DB;

        $conditions = [];
        if (!empty($this->filter['experimentid'])) {
            $conditions['experimentid'] = (int) $this->filter['experimentid'];
        }
        // One run: asked for by the aggregator and by the export's context, and
        // ignored until 0.7.28 — a query for one run read every run (#118).
        if (!empty($this->filter['runid'])) {
            $conditions['id'] = (int) $this->filter['runid'];
        }
        if (!empty($this->filter['replication'])) {
            $conditions['replication'] = (int) $this->filter['replication'];
        }

        // Once per request (#147): every pass asked again, and every run four questions of its own.
        if ($this->runscache !== null) {
            return $this->runscache;
        }
        $runs = [];
        $records = $DB->get_records('local_catquizlab_run', $conditions, 'id ASC');
        foreach (run_registry::describe_many($records) as $runid => $row) {
            $row['tier'] = $this->tier_of($records[$runid]);
            if ($this->matches($row)) {
                $runs[$row['id']] = $row;
            }
        }

        return $this->runscache = $runs;
    }

    /**
     * The stop rules in force, per strategy, for the runs of the selection.
     *
     * Read from each run's own definition through the same function that
     * provisioned it, so the results report what the engine was given — and
     * only what applies: a classical test reports no precision target, a
     * strategy without subscales no limit per subscale (#101).
     *
     * @return array<string, array{key: string, label: string, rules: string[], runs: int}> Keyed by strategy and rule set.
     */
    public function stop_rules(): array {
        global $DB;

        $groups = [];
        $ids = array_keys($this->runs());
        if ($ids === []) {
            return $groups;
        }

        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'run');
        $records = $DB->get_records_select('local_catquizlab_run', 'id ' . $insql, $params, 'id ASC');
        foreach ($records as $record) {
            $definition = run_registry::definition_for($record);
            if (!isset($definition['strategy'])) {
                continue;
            }
            $effective = test_provisioner::effective_parameters($definition);
            $rules = strategy_parameters::stop_rules($effective);
            $key = $definition['strategy'] . '|' . implode('|', $rules);
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'key'   => (string) $definition['strategy'],
                    'label' => strategy_catalog::display_label((string) $definition['strategy']),
                    'rules' => $rules,
                    'runs'  => 0,
                ];
            }
            $groups[$key]['runs']++;
        }

        return $groups;
    }

    /**
     * The ability distributions of the selection's runs, in words (#105).
     *
     * @return array<string, int> Description => number of runs.
     */
    public function ability_distributions(): array {
        global $DB;

        $out = [];
        $ids = array_keys($this->runs());
        if ($ids === []) {
            return $out;
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'run');
        foreach ($DB->get_records_select('local_catquizlab_run', 'id ' . $insql, $params) as $record) {
            $text = ability_distribution::describe(ability_distribution::of(run_registry::definition_for($record)));
            $out[$text] = ($out[$text] ?? 0) + 1;
        }

        return $out;
    }

    /** @var array<int, array{0: int, 1: int}> By run: its effective question limits, of the test and of a subscale. */
    protected static array $maxitems = [];

    /**
     * Forget the per-run lookups of this request — for tests, which reuse run ids.
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$maxitems = [];
        self::$detail = ['profile' => [], 'trace' => []];
        self::$detailfor = '';
        self::$inhand = null;
        self::$batchpeople = [];
        self::$batchprofiles = null;
        self::$prefetched = [];
        self::$prefetchedprofiles = [];
    }

    /** @var array<int, \stdClass|false> Run records this query has read (#147). */
    protected array $runrecords = [];

    /**
     * A run's record, read once per query (#147): every pass asked for it again, per run and per figure. Per query,
     * not per request: a static cache outlives the data it was read from, in tests and in long CLI processes.
     *
     * @param int $runid The run.
     * @return \stdClass|false
     */
    protected function run_record(int $runid) {
        global $DB;

        if (!array_key_exists($runid, $this->runrecords)) {
            // The selection's runs in one read the first time one is asked for (#199 AK02: one get_record a run).
            // Only where the selection's runs are known already: asking runs() for one record would cost more.
            $wanted = $this->runscache === null ? [] : array_values(array_diff(
                array_map('intval', array_keys($this->runscache)),
                array_map('intval', array_keys($this->runrecords))
            ));
            if (!in_array($runid, $wanted, true)) {
                $wanted[] = $runid;
            }
            foreach (array_chunk($wanted, 500) as $chunk) {
                $rows = $DB->get_records_list('local_catquizlab_run', 'id', $chunk);
                foreach ($chunk as $id) {
                    $this->runrecords[$id] = $rows[$id] ?? false;
                }
            }
        }

        return $this->runrecords[$runid];
    }

    /**
     * The simulated local deviations of the selected runs' people, each person once: a twin's first row stands for it.
     *
     * @return array{people: int, deltas: float[]} How many people; true subscale ability less true global ability, each.
     */
    public function local_deviations(): array {
        $runids = array_map('intval', array_keys($this->runs()));

        return $this->snapshot('deviations', [], static function () use ($runids): array {
            global $DB;

            $ids = [];
            foreach (array_chunk($runids, 500) as $chunk) {
                [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
                // One row a twin, chosen by the database: the others' profiles are not read (fifty thousand of them for
                // five hundred people).
                $firsts = $DB->get_recordset_sql(
                    "SELECT MIN(id) AS id, twinid FROM {local_catquizlab_person}
                      WHERE runid $in AND twinid IS NOT NULL AND twinid <> '' GROUP BY twinid",
                    $params
                );
                foreach ($firsts as $row) {
                    $ids['twin:' . $row->twinid] = min((int) $row->id, $ids['twin:' . $row->twinid] ?? PHP_INT_MAX);
                }
                $firsts->close();
                $single = $DB->get_fieldset_select(
                    'local_catquizlab_person',
                    'id',
                    "runid $in AND (twinid IS NULL OR twinid = '')",
                    $params
                );
                foreach ($single as $id) {
                    $ids['person:' . $id] = (int) $id;
                }
            }
            sort($ids);
            $deltas = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                $people = $DB->get_records_list(
                    'local_catquizlab_person',
                    'id',
                    $chunk,
                    'id ASC',
                    'id, abilityglobal, profilejson'
                );
                foreach ($people as $person) {
                    $profile = json_decode((string) $person->profilejson, true) ?: [];
                    foreach ((array) ($profile['categories'] ?? []) as $category) {
                        foreach ((array) ($category['subscales'] ?? []) as $subscale) {
                            $deltas[] = (float) $subscale['theta'] - (float) $person->abilityglobal;
                        }
                    }
                }
            }

            return ['people' => count($ids), 'deltas' => $deltas];
        });
    }

    /**
     * A run's effective questions per subscale, as provisioned; -1 for none (#109).
     *
     * @param int $runid The run.
     * @return int
     */
    public static function run_subscale_maxitems(int $runid): int {
        self::read_limits([$runid]);

        return self::$maxitems[$runid][1];
    }

    /**
     * Read the effective question limits of several runs together (#199 AK02): those read before stay.
     *
     * @param int[] $runids The runs.
     * @return void
     */
    public static function read_limits(array $runids): void {
        global $DB;

        $configs = [];
        foreach (array_chunk(array_values(array_diff($runids, array_keys(self::$maxitems))), 100) as $chunk) {
            $records = $DB->get_records_list('local_catquizlab_run', 'id', $chunk, '', 'id, experimentid, manifestjson');
            foreach ($chunk as $runid) {
                $definition = isset($records[$runid]) ? run_registry::definition_for($records[$runid], $configs) : [];
                $options = $definition === [] ? [] : test_provisioner::options_from_definition($definition);
                self::$maxitems[$runid] = [(int) ($options['maxquestions'] ?? -1),
                    (int) ($options['maxquestionspersubscale'] ?? -1)];
            }
        }
    }

    /**
     * A run's effective maximum number of questions, as provisioned; -1 for none.
     *
     * @param int $runid The run.
     * @return int
     */
    public static function run_maxitems(int $runid): int {
        self::read_limits([$runid]);

        return self::$maxitems[$runid][0];
    }

    /**
     * A scale and every scale below it, in a run's provisioned tree (#109).
     *
     * @param int $runid The run.
     * @param int $scaleid The catscale.
     * @return int[]
     */
    public static function scale_subtree(int $runid, int $scaleid): array {
        global $DB;

        $children = [];
        $rows = $DB->get_records('local_catquizlab_scalemap', ['runid' => $runid], 'id ASC', 'id, catscaleid, parentcatscaleid');
        foreach ($rows as $row) {
            $children[(int) $row->parentcatscaleid][] = (int) $row->catscaleid;
        }
        $subtree = [$scaleid];
        for ($i = 0; $i < count($subtree); $i++) {
            foreach ($children[$subtree[$i]] ?? [] as $child) {
                if (!in_array($child, $subtree, true)) {
                    $subtree[] = $child;
                }
            }
        }

        return $subtree;
    }

    /** @var array<mixed> The counts of a pass before it has read anything. */
    protected const EMPTY_COUNTS = [
        'unknown' => 0, 'uniformvalid' => 0, 'enginevalid' => 0, 'engineinvalid' => 0, 'engineunknown' => 0,
        'invalidreasons' => [], 'unknownreasons' => [],
        'total' => 0, 'valid' => 0, 'invalid' => 0, 'designstops' => 0, 'reasons' => [], 'bystrategy' => [], 'bycell' => [],
        // Per run, for the analysis population (#115).
        'byrun' => [],
        // Where the sittings' global standard errors come from, by se_source status (#197).
        'sesources' => [],
    ];

    /** @var array<string, array<string, bool>> The twins with a valid sitting, by strategy, of the last whole pass. */
    protected array $validtwins = [];

    /** @var array<string, bool> Every twin the last whole pass read a sitting of. */
    protected array $alltwins = [];

    /**
     * Of the simulated people of the selection, how many have a valid sitting in every strategy of it (#115).
     *
     * A comparison of strategies is a comparison of the same people only for
     * those; the others enter one side and not the other.
     *
     * @return array{complete: int, twins: int, strategies: int}
     */
    public function twin_completeness(): array {
        $this->validity_counts();
        $strategies = array_keys($this->available('strategy'));
        $complete = 0;
        foreach (array_keys($this->alltwins) as $twin) {
            foreach ($strategies as $strategy) {
                if (empty($this->validtwins[$strategy][$twin])) {
                    continue 2;
                }
            }
            $complete++;
        }

        return ['complete' => $complete, 'twins' => count($this->alltwins), 'strategies' => count($strategies)];
    }

    /** @var array<int, ?int> The engine's status number by engine attempt, for the batch being read. */
    protected array $enginestatus = [];

    /** @var array<int, ?string> Engine attempts of the batch without a row of the engine, each with why once it was asked for. */
    protected array $withoutengine = [];

    /** @var array<int, array<mixed>> What each run's design says about its end: min, max, SE target, strategy, pool. */
    protected array $runfacts = [];

    /** @var array<mixed> Every collected sitting the last whole pass read, by validity and end — before any filter. */
    protected array $validitycounts = self::EMPTY_COUNTS;

    /** @var array<int, ?array<mixed>> Engine measures read in this request, by sitting. */
    protected array $enginemeasures = [];

    /** @var array<int, string> Why the engine had nothing for a sitting, by sitting id (AK 7). */
    protected array $engineunknown = [];

    /**
     * The engine's validity measures of a sitting collected before they were kept in its trace (#112).
     *
     * Read from the engine once and added to the trace, so that the next view
     * does not read them again: they are the engine's data of a finished
     * sitting and do not change. Where it has none, why is kept in $engineunknown.
     *
     * @param \stdClass $attempt The sitting (id, engineattemptid, tracejson).
     * @return array<mixed>|null
     */
    protected function engine_measure(\stdClass $attempt): ?array {
        global $DB;

        $id = (int) $attempt->id;
        if (!array_key_exists($id, $this->enginemeasures)) {
            $engineid = (int) ($attempt->engineattemptid ?? 0);
            if (array_key_exists($engineid, $this->withoutengine)) {
                if ($this->withoutengine[$engineid] === null) {
                    $this->withoutengine = engine_validity::reasons_without_cat_attempt(array_keys($this->withoutengine));
                }
                $measure = null;
                $this->engineunknown[$id] = (string) $this->withoutengine[$engineid];
            } else {
                $measure = engine_validity::measure($engineid);
                if ($measure === null) {
                    $this->engineunknown[$id] = engine_validity::unmeasured_reason($engineid);
                }
            }
            if ($measure !== null && !request_mode::read_only()) {
                // Kept in the trace and its digest alike — by a request that may write (the export task, a CLI, the
                // backfill task backfill_engine_measures); a view keeps it for itself (#199, re-audit 2026122200).
                // The row in hand may carry only the digest (#147): the trace is read for this one sitting, once —
                // the next pass finds the measure in the digest.
                $stored = isset($attempt->tracejson)
                    ? (string) $attempt->tracejson
                    : (string) $DB->get_field('local_catquizlab_attempt', 'tracejson', ['id' => $id]);
                $trace = json_decode($stored, true);
                if (is_array($trace)) {
                    $trace['enginevalidity'] = $measure;
                    trace_digest::replace_if_unchanged($id, $stored, (string) json_encode($trace));
                }
            }
            $this->enginemeasures[$id] = $measure;
        }

        return $this->enginemeasures[$id];
    }

    /**
     * The facts of a run's design that decide whether an end is a regular one (#118).
     *
     * A run without a definition — from before definitions were kept — has no
     * minimum to hold it to: nothing is assumed for it.
     *
     * @param int $runid The run.
     * @return array<mixed>
     */
    protected function run_facts(int $runid): array {
        global $DB;

        if (!isset($this->runfacts[$runid])) {
            $record = $this->run_record($runid);
            $definition = $record ? run_registry::definition_for($record, $this->configs) : [];
            if ($definition === []) {
                $this->runfacts[$runid] = [];
            } else {
                $options = test_provisioner::options_from_definition($definition);
                $strategy = (string) ($definition['strategy'] ?? '');
                $this->runfacts[$runid] = [
                    'strategy' => $strategy,
                    'minitems' => strategy_catalog::uses($strategy, 'globalmin') ? (int) $options['minquestions'] : 0,
                    'maxitems' => (int) $options['maxquestions'],
                    'semin' => strategy_catalog::uses_standard_error($strategy) ? (float) $options['se_min'] : null,
                    'poolsize' => $this->run_pool_size($runid),
                ];
            }
        }

        return $this->runfacts[$runid];
    }

    /**
     * The tier of a run row as the observation carries it.
     *
     * @param mixed[] $run A run row from runs().
     * @return string
     */
    protected function tier_of_run(array $run): string {
        return (string) ($run['tier'] ?? '');
    }

    /**
     * The success of the stop rules: sittings that ended on a criterion, of all collected (#118).
     *
     * Of all, not of the valid ones: those are the ones that may enter the
     * figures, and an end before the minimum is exactly a stop rule not met.
     *
     * @param string $level '' for the whole selection, 'bystrategy' or 'bycell'.
     * @param string $key The strategy or the cell key.
     * @return float|null Percent, null where nothing was collected.
     */
    public function stop_success(string $level = '', string $key = ''): ?float {
        $counts = $this->validity_counts();
        $node = $level === '' ? $counts : ($counts[$level][$key] ?? ['total' => 0, 'designstops' => 0]);

        return (int) $node['total'] === 0 ? null : 100.0 * (int) $node['designstops'] / (int) $node['total'];
    }

    /**
     * How many sittings the last whole pass read: valid, invalid, by end — before any filter (#118).
     *
     * @return array<string, mixed> total, valid, invalid, designstops, unknown, uniformvalid, enginevalid, engineinvalid,
     *     engineunknown (counts); reasons, invalidreasons, unknownreasons (code => count); bystrategy, bycell, byrun.
     */
    public function validity_counts(): array {
        if ($this->validitycounts['total'] === 0) {
            $this->snapshot('counts', [], function (): bool {
                // A pass for what the query counts itself.
                $this->pass_over('counts', [], new item_count_pass(false));

                return true;
            });
        }

        return $this->validitycounts;
    }

    /** @var int[]|null Restrict the observations to these sittings, or null for all. */
    protected ?array $onlyattempts = null;

    /**
     * The observations of some sittings only, fetched as themselves.
     *
     * @param int[] $attemptids The sittings.
     * @return array<array<mixed>>
     */
    public function observations_of(array $attemptids): array {
        $this->onlyattempts = array_values(array_unique(array_map('intval', $attemptids)));
        try {
            return iterator_to_array($this->each_observation(), false);
        } finally {
            $this->onlyattempts = null;
        }
    }

    /** @var array<int, string> End reason codes of the batch being read, by sitting: the terminal one (#134). */
    protected array $endreasons = [];

    /**
     * @var array<int, array<mixed>> What else the history of each sitting in the batch records (#134, audit 11.11.2026):
     *      'transport' the codes of executions that failed and were retried, 'recovered' the codes of answer
     *      submissions reconciled and continued, 'executions' how many times it was started. Kept apart from the
     *      terminal code, so a sitting that lost a response on the way and then ran out of questions says both.
     */
    protected array $endhistory = [];

    /** @var int Observations beyond which an unfiltered selection is refused. */
    public const TOO_MANY = 50000;

    /**
     * @var int Bytes the analysis reads above which the results page declines a selection (#147): digests, or traces
     *     where a sitting has no digest yet. The memory a page needs does not grow with them (they are read in bounded
     *     batches), but the time does: every byte is read and decoded at least once per page.
     */
    public const TOO_MANY_BYTES = 4294967296;

    /**
     * Whether this selection is larger than a page can honestly analyse.
     *
     * "All experiments" on an installation with a year of work behind it is
     * not a question anybody means to ask, and answering it badly — a blank
     * page after the tabs have already rendered, which is what a memory
     * failure looks like mid-output — is worse than declining.
     *
     * @return array{toolarge: bool, count: int, limit: int, bytes: int, bytelimit: int}
     */
    public function size_check(): array {
        global $DB;

        $runs = $this->runs();
        $none = ['toolarge' => false, 'count' => 0, 'limit' => self::TOO_MANY, 'bytes' => 0,
            'bytelimit' => self::TOO_MANY_BYTES];
        if ($runs === []) {
            return $none;
        }

        [$insql, $params] = $DB->get_in_or_equal(array_keys($runs), SQL_PARAMS_NAMED, 'run');
        $params['collected'] = attempt_scheduler::STATUS_COLLECTED;
        $params['validated'] = attempt_scheduler::STATUS_VALIDATED;

        $row = $DB->get_record_sql(
            'SELECT COUNT(1) AS sittings, SUM(' . trace_reader::digest_bytes_sql('a') . ') AS bytes
               FROM {local_catquizlab_attempt} a
              WHERE a.runid ' . $insql . ' AND a.status IN (:collected, :validated) AND a.tracejson IS NOT NULL
                AND ' . progress_provenance::included_sql('a'),
            $params,
            MUST_EXIST
        );
        $count = (int) ($row->sittings ?? 0);
        $bytes = (int) ($row->bytes ?? 0);

        return [
            'toolarge'  => $count > self::TOO_MANY || $bytes > self::TOO_MANY_BYTES,
            'count'     => $count,
            'limit'     => self::TOO_MANY,
            'bytes'     => $bytes,
            'bytelimit' => self::TOO_MANY_BYTES,
        ];
    }

    /**
     * The observations of the selection, as one array.
     *
     * For the analyses that need every observation at once. A page that only
     * needs sums, means or quantiles walks {@see each_observation()} instead
     * and never holds the rows.
     *
     * @return array<array<mixed>>
     */
    public function observations(): array {
        if ($this->observations !== null) {
            return $this->observations;
        }

        return $this->observations = iterator_to_array($this->each_observation(), false);
    }

    /**
     * What the overview needs, gathered in one pass without holding sittings.
     *
     * Each sitting contributes a handful of numbers and its group labels; its
     * item list is counted into the exposure tally and then dropped. The
     * medians and quartiles the overview reports need the values, so the
     * values are kept — as numbers, not as observations.
     *
     * @param int $maxpoints The most points the scatter sample keeps.
     * @return array<mixed> Summaries (all, strategy, cell), itemcounts, points, sample, sampled, people (key => true ability),
     *     outside and n.
     */
    public function overview(int $maxpoints = 2000): array {
        return $this->snapshot('overview', [$maxpoints], fn(): array => $this->pass_over(
            'overview',
            [$maxpoints],
            new overview_pass($maxpoints, fn(int $runid): mixed => $this->run_record($runid))
        ));
    }

    /**
     * The observations of the selection, one at a time.
     *
     * Read from a recordset and yielded as they are built, so that what is in
     * memory is one sitting rather than all of them. Fifty thousand sittings
     * of a large experiment are an analysis, not an array.
     *
     * @return \Generator<array<mixed>>
     */
    public function each_observation(): \Generator {
        global $DB;

        self::$detailfor = '';
        self::$detail = ['profile' => [], 'trace' => []];
        // The counts are those of this pass — of a whole one, not of the few
        // sittings a comparison fetches as themselves.
        if ($this->onlyattempts === null) {
            [$this->validitycounts, $this->validtwins, $this->alltwins] = $this->carry !== null
                ? array_slice($this->carry, 0, 3) : [self::EMPTY_COUNTS, [], []];
        }
        $this->lastpass = null;
        // Going on after the runs that have ended (pass_over()): from what they came to.
        $pass = $this->carry[3] ?? ['attempts' => 0, 'replications' => [], 'people' => [], 'cells' => []];
        if ($this->onlyattempts === null) {
            self::$passes++;
        }

        $runs = $this->runs();
        if ($this->onlyruns !== null) {
            $runs = array_intersect_key($runs, array_flip($this->onlyruns));
        }
        if ($runs === []) {
            $this->lastpass = $this->carry !== null ? $pass : null;
            return;
        }

        // People are fetched as they are needed and kept in a small cache.
        // Every person of every run used to be held at once, profile JSON
        // included: nine thousand people at roughly three kilobytes each is
        // twenty-five megabytes before a single number is computed, and with
        // the sittings beside them the page ran out of memory. Only people who
        // actually sat the test are read now.
        $persons = [];
        // Two fields, not the profile. The profile is three kilobytes of JSON
        // per person and the row never reads it — detail() fetches it for the
        // one observation that needs it. Caching it for every person of a run
        // is what made the stream grow to 48 MB while keeping no rows.
        $personfields = 'id, twinid, abilityglobal, stratum';

        // A recordset, and only sittings that have something to report. Every
        // sitting of every run used to be loaded at once — nine thousand rows
        // carrying a full trace each — and the page died of exhausted memory
        // before it computed anything. A recordset holds one row at a time;
        // what stays is one small array per observation.
        // Run by run, and within a run in batches of a few hundred by id. A
        // single recordset over everything is not a stream: the database
        // drivers buffer it — Moodle's PostgreSQL driver fetches up to a
        // hundred thousand rows at a time by default — so walking nine
        // thousand sittings peaked at 48 MB while keeping none of them. The
        // person cache is per run for the same reason: across nine runs of a
        // thousand people it was nine thousand profiles.
        // Batches bounded by sittings and by bytes of trace (#147): a fixed five hundred sittings of several
        // hundred questions each were more than a web request's memory, and on MySQL/MariaDB the driver holds the
        // whole result of a query in PHP's memory before the first row is read. See {@see trace_reader}.
        $rule = (string) ($this->filter['validityrule'] ?? engine_validity::RULE_UNIFORM);
        // A finished run from its stored observations (#199 AK04): no trace, no digest, nothing decided again. Not where
        // a few sittings or whole traces are asked for. The runs in their order; consecutive runs of one kind together.
        $stored = $this->onlyattempts === null && !$this->wholetraces && !$this->keep
            ? result_snapshots::stored(array_keys($runs), $rule) : [];
        // What has ended does not change while it is read: checked at the end, so that no figure mixes two revisions.
        $ended = [];
        if ($this->onlyattempts === null && !$this->keep) {
            $ended = array_intersect_key(
                result_snapshots::state(array_keys($runs))['runs'],
                array_filter(result_snapshots::state(array_keys($runs))['finished'])
            );
        }
        $groups = [];
        $kinds = [];
        $n = -1;
        foreach (array_keys($runs) as $runid) {
            $kind = isset($stored[$runid]);
            if ($n < 0 || $kinds[$n] !== $kind || count($groups[$n]) >= 500) {
                $n++;
                $kinds[$n] = $kind;
                $groups[$n] = [];
            }
            $groups[$n][] = (int) $runid;
        }
        foreach ($groups as $n => $group) {
            $kind = $kinds[$n];
            if ($kind) {
                foreach ($this->stored_rows($stored, $group, $runs) as $row) {
                    $pass['attempts']++;
                    $pass['replications'][$row['replication']] = true;
                    $pass['people'][self::unit_key($row)] = true;
                    $pass['cells'][self::cell_key($row)] = true;
                    yield $row;
                }
                continue;
            }
            self::$batchattempts = [];
            // Restricted to given sittings where asked (#99): a twin family
            // of a few tests is fetched as itself, not found by reading all.
            // Without the sittings left out for their provenance (#168 AK3: another sitting's progress, not re-derived).
            [$inruns, $runparams] = $DB->get_in_or_equal($group, SQL_PARAMS_NAMED, 'run');
            $where = 'a.runid ' . $inruns . ' AND a.status IN (:collected, :validated) AND a.tracejson IS NOT NULL AND '
                . progress_provenance::included_sql('a');
            $batchparams = $runparams + [
                'collected' => attempt_scheduler::STATUS_COLLECTED,
                'validated' => attempt_scheduler::STATUS_VALIDATED,
            ];
            if ($this->onlyattempts !== null) {
                [$onlyin, $onlyparams] = $DB->get_in_or_equal($this->onlyattempts ?: [0], SQL_PARAMS_NAMED, 'only');
                $where .= ' AND a.id ' . $onlyin;
                $batchparams += $onlyparams;
            }
            // The digest, not the trace (#147): the end of each sitting, its items and responses, without the
            // engine's record of every step — a tenth of the bytes of a long sitting.
            $batches = trace_reader::batches(
                $where,
                $batchparams,
                'a.id, a.runid, a.personid, a.runtimems, a.engineattemptid, '
                    . ($this->wholetraces ? 'NULL AS digestjson, a.tracejson' : trace_reader::digest_fields('a')),
                '',
                !$this->wholetraces,
                true
            );
            $window = [];
            foreach ($batches as $batch) {
                // Only the people of the batch are held; what the rules need of its runs is read together.
                $persons = [];
                $batchruns = array_values(array_unique(array_map(static fn($a): int => (int) $a->runid, $batch)));
                if (array_diff($batchruns, $window) !== []) {
                    // For the next runs too: a run of five hundred sittings is a batch of its own.
                    $at = (int) array_search($batchruns[0] ?? 0, $group, true);
                    $window = array_values(array_unique(array_merge($batchruns, array_slice($group, $at, self::AHEAD))));
                    engine_validity::preload($window);
                    se_source::preload($window);
                }
                // The end reason of every sitting in the batch, in one query
                // (#106): the latest code each one's history carries.
                $this->endreasons = [];
                // The engine's own end code of every sitting in the batch (#118):
                // a number, whatever language the stop text was written in.
                $this->enginestatus = [];
                $this->withoutengine = [];
                $engineids = array_filter(array_map(static fn($a): int => (int) ($a->engineattemptid ?? 0), $batch));
                if ($engineids !== [] && $DB->get_manager()->table_exists('local_catquiz_attempts')) {
                    [$inengine, $engineparams] = $DB->get_in_or_equal(array_values($engineids), SQL_PARAMS_NAMED, 'eng');
                    $statuses = $DB->get_records_select_menu(
                        'local_catquiz_attempts',
                        "component IN ('adaptivequiz', 'mod_adaptivequiz') AND attemptid " . $inengine,
                        $engineparams,
                        '',
                        'attemptid, status'
                    );
                    foreach ($statuses as $engineattemptid => $status) {
                        $this->enginestatus[(int) $engineattemptid] = $status === null ? null : (int) $status;
                    }
                    // Those the engine no longer has are not asked for sitting by sitting (#199 AK02): read when one is needed.
                    $this->withoutengine = array_fill_keys(array_diff($engineids, array_keys($this->enginestatus)), null);
                }
                $this->endhistory = [];
                if ($batch !== [] && $DB->get_manager()->table_exists('local_catquizlab_attemptlog')) {
                    [$inreason, $reasonparams] = $DB->get_in_or_equal(array_keys($batch), SQL_PARAMS_NAMED, 'att');
                    $codes = $DB->get_records_select(
                        'local_catquizlab_attemptlog',
                        'attemptid ' . $inreason,
                        $reasonparams,
                        'id ASC',
                        'id, attemptid, outcome, reasoncode'
                    );
                    $fallback = [];
                    foreach ($codes as $code) {
                        $id = (int) $code->attemptid;
                        $this->endhistory[$id] ??= ['transport' => [], 'recovered' => [], 'executions' => 0];
                        $reason = (string) ($code->reasoncode ?? '');
                        switch ((string) $code->outcome) {
                            case attempt_history::STARTED:
                                $this->endhistory[$id]['executions']++;
                                break;
                            case attempt_history::COLLECTED:
                                // The terminal end: the engine's stop, written onto the collected row.
                                if ($reason !== '') {
                                    $this->endreasons[$id] = $reason;
                                }
                                break;
                            case attempt_history::RECOVERED:
                                if ($reason !== '') {
                                    $this->endhistory[$id]['recovered'][] = $reason;
                                }
                                break;
                            case attempt_history::FAILED:
                            case attempt_history::ABANDONED:
                                if ($reason !== '') {
                                    $this->endhistory[$id]['transport'][] = $reason;
                                    // A sitting never collected ends with its last failure, and only then.
                                    $fallback[$id] = $reason;
                                }
                                break;
                        }
                    }
                    foreach ($fallback as $id => $reason) {
                        $this->endreasons[$id] ??= $reason;
                    }
                }
                // The batch's people in one query (#147), not one query per sitting; their profiles, which only some
                // views read, in one query when the first of them is asked for (detail()).
                self::$batchpeople = array_values(array_unique(array_map(
                    static fn($a): int => (int) $a->personid,
                    $batch
                )));
                self::$batchprofiles = null;
                $wanted = [];
                foreach ($batch as $attempt) {
                    $wanted[(int) $attempt->personid] = true;
                }
                if ($wanted !== []) {
                    [$inpeople, $peopleparams] = $DB->get_in_or_equal(array_keys($wanted), SQL_PARAMS_NAMED, 'person');
                    $found = $DB->get_records_select(
                        'local_catquizlab_person',
                        'id ' . $inpeople,
                        $peopleparams,
                        '',
                        $personfields
                    );
                    foreach (array_keys($wanted) as $personid) {
                        $persons[$personid] = $found[$personid] ?? null;
                    }
                }
                foreach ($batch as $attempt) {
                    // The sitting in hand, for detail() while the caller looks at its row.
                    self::$inhand = $attempt;
                    foreach ($this->observation_row($attempt, $runs, $persons, $personfields) as $row) {
                        $pass['attempts']++;
                        $pass['replications'][$row['replication']] = true;
                        $pass['people'][self::unit_key($row)] = true;
                        $pass['cells'][self::cell_key($row)] = true;
                        yield $row;
                    }
                    // Read: the trace goes, so that the batch shrinks as it is walked.
                    self::$inhand = null;
                    $attempt->tracejson = null;
                    $attempt->digestjson = null;
                }
                unset($batch);
            }
        }
        $read = array_diff_key($ended, $stored);
        if ($read !== [] && run_revision::of(array_keys($read)) !== $read) {
            throw new \moodle_exception('snapshot:changed', 'local_catquizlab');
        }
        // A whole pass, read to its end: what it yielded is the provenance, and
        // a caller that has just read it need not read everything again.
        if ($this->onlyattempts === null) {
            // When it was read is kept with it (#199): a page made of stored figures says when they were computed, not when
            // the page was opened.
            $this->lastpass = ['computed' => result_snapshots::computed_at()] + $pass;
        }
    }

    /**
     * The observations of stored blocks: each counted and filtered as the pass does it, with the run as it is described
     * now (a renamed experiment is said by its new name).
     *
     * @param mixed[][] $stored result_snapshots::stored().
     * @param int[] $group The runs of them wanted, in their order.
     * @param mixed[] $runs The runs' rows.
     * @return \Generator<array<mixed>>
     */
    protected function stored_rows(array $stored, array $group, array $runs): \Generator {
        $mode = (string) ($this->filter['validity'] ?? result_validity::VALID);
        $window = [];
        foreach ($this->batched_blocks($stored, $group) as $runid => $block) {
            $run = $runs[$runid];
            if (!in_array($runid, $window, true)) {
                $window = array_slice($group, (int) array_search($runid, $group, true), self::AHEAD);
                engine_validity::ahead($window);
            }
            foreach ($block as $row) {
                engine_validity::remember((int) $row['attemptid'], $row['_measure']);
                $counted = $row['_counted'];
                unset($row['_measure'], $row['_counted']);
                foreach (self::RUN_FIELDS as $field) {
                    $row[$field] = $run[$field] ?? ($field === 'budget' ? '' : null);
                }
                $row['endreasonlabel'] = $row['endreasoncode'] !== '' ? reason_catalog::label($row['endreasoncode']) : '';
                $this->count_validity($row, $counted, $run);
                if ($mode === result_validity::ALL || $mode === $row['validitystate']) {
                    yield $row;
                }
            }
        }
    }

    /**
     * The stored blocks, with their sittings and people named for detail() a block's worth at a time: runs of a few sittings
     * share the queries a run of many needs for a block of its own (#199 AK02).
     *
     * @param mixed[][] $stored result_snapshots::stored().
     * @param int[] $group The runs wanted, in the order wanted.
     * @return \Generator<int, array<array<mixed>>>
     */
    protected function batched_blocks(array $stored, array $group): \Generator {
        $held = [];
        $rows = 0;
        $last = [];
        $give = static function (array $held): \Generator {
            $all = array_merge(...array_column($held, 1));
            self::$batchpeople = array_values(array_unique(array_map(static fn(array $r): int => (int) $r['personid'], $all)));
            self::$batchprofiles = null;
            self::$batchattempts = array_map(static fn(array $r): int => (int) $r['attemptid'], $all);
            foreach ($held as [$runid, $block]) {
                yield $runid => $block;
            }
        };
        foreach ($this->whole_blocks($stored, $group, $last) as $runid => $block) {
            // Said at once: what is computed in place of a damaged block goes on from here.
            $last[$runid] = (int) end($block)['attemptid'];
            if ($held !== [] && $rows + count($block) > (result_snapshots::$block ?? result_snapshots::BLOCK)) {
                yield from $give($held);
                [$held, $rows] = [[], 0];
            }
            $held[] = [$runid, $block];
            $rows += count($block);
        }
        if ($held !== []) {
            yield from $give($held);
        }
    }

    /** @var string[] The fields of an observation that are its run's. */
    protected const RUN_FIELDS = ['experimentid', 'experiment', 'cellkey', 'replication', 'tier', 'strategy', 'model',
        'variant', 'strength', 'budget', 'stratum', 'severity'];

    /**
     * The stored blocks, and in place of one that is damaged the rest of its run, computed a block at a time (#199 AK05).
     *
     * The rest is what comes after the last sitting handed out, not after so many rows: rows are in the order of their
     * sittings. It is of the revision the blocks before it are of, or the reading ends: checked before and after.
     *
     * @param mixed[][] $stored result_snapshots::stored().
     * @param int[] $group The runs wanted, in the order wanted.
     * @param int[] $last Run => the last sitting handed out, kept by the caller.
     * @return \Generator<int, non-empty-array<array<mixed>>>
     */
    protected function whole_blocks(array $stored, array $group, array &$last): \Generator {
        $rule = (string) ($this->filter['validityrule'] ?? engine_validity::RULE_UNIFORM);
        $computed = [];
        foreach (result_snapshots::blocks($stored, $group) as $runid => $block) {
            if (isset($computed[$runid]) || $block === []) {
                continue;
            }
            if ($block !== null) {
                yield $runid => $block;
                continue;
            }
            $computed[$runid] = true;
            result_snapshots::hold($runid, $stored[$runid]['stamp']);
            $after = $last[$runid] ?? 0;
            $rest = [];
            foreach (self::rows_for_blocks($runid, $rule) as $row) {
                if ((int) $row['attemptid'] <= $after) {
                    continue;
                }
                $rest[] = $row;
                if (count($rest) >= (result_snapshots::$block ?? result_snapshots::BLOCK)) {
                    // Before they are handed out: what is read of a run that has moved on is not shown beside the rest.
                    result_snapshots::hold($runid, $stored[$runid]['stamp']);
                    yield $runid => $rest;
                    $rest = [];
                }
            }
            result_snapshots::hold($runid, $stored[$runid]['stamp']);
            if ($rest !== []) {
                yield $runid => $rest;
            }
        }
    }

    /**
     * The observations of one run with what the blocks need beside them, every validity (background build only).
     *
     * @param int $runid The run.
     * @param string $rule The validity rule.
     * @return \Generator<array<mixed>>
     */
    public static function rows_for_blocks(int $runid, string $rule): \Generator {
        $query = new self(['runid' => $runid, 'validityrule' => $rule, 'validity' => result_validity::ALL]);
        $query->keep = true;
        yield from $query->each_observation();
    }

    /** @var int Runs whose settings and scales a pass reads ahead. */
    protected const AHEAD = 20;

    /** @var bool Whether the rows carry their measure and their count data (rows_for_blocks()). */
    protected bool $keep = false;

    /** @var int[] The sittings of the stored block a pass is yielding from: their digests come in one query. */
    protected static array $batchattempts = [];

    /**
     * Count a sitting for the validity figures of this pass, whatever the filter shows of it.
     *
     * @param mixed[] $row The observation.
     * @param mixed[] $counted What the row does not say itself.
     * @param mixed[] $run The run's row.
     * @return void
     */
    protected function count_validity(array $row, array $counted, array $run): void {
        if ($this->onlyattempts !== null) {
            return;
        }
        $this->validitycounts['total']++;
        self::plus($this->validitycounts['sesources'], $counted['sestatus']);
        // Valid, invalid or unknown — unknown is not counted as invalid (AK 7).
        $this->validitycounts[$row['validitystate']]++;
        $this->validitycounts['uniformvalid'] += $row['uniformvalid'] ? 1 : 0;
        $this->validitycounts['enginevalid'] += $row['enginevalid'] === true ? 1 : 0;
        $this->validitycounts['engineinvalid'] += $row['enginevalid'] === false ? 1 : 0;
        $this->validitycounts['engineunknown'] += $row['enginevalid'] === null ? 1 : 0;
        if ($row['engineunknownreason'] !== null) {
            $why = $row['engineunknownreason'];
            self::plus($this->validitycounts['unknownreasons'], $why);
        }
        if ($row['validitystate'] === result_validity::INVALID) {
            foreach ($counted['reasons'] as $reason) {
                self::plus($this->validitycounts['invalidreasons'], $reason);
            }
        }
        $runid = (int) $row['runid'];
        $this->validitycounts['byrun'][$runid] ??= ['total' => 0, 'valid' => 0];
        self::plus($this->validitycounts['byrun'][$runid], 'total');
        self::plus($this->validitycounts['byrun'][$runid], 'valid', $row['valid'] ? 1 : 0);
        // The simulated person, whatever the strategy: for what is paired (#115).
        if ($row['twinid'] !== '') {
            $twin = mode_detection::pair_key(['twinid' => $row['twinid'], 'tier' => $this->tier_of_run($run)] + $run);
            $this->alltwins[$twin] = true;
            if ($row['valid']) {
                $this->validtwins[(string) $run['strategy']][$twin] = true;
            }
        }
        $this->validitycounts['designstops'] += $row['stopreached'] ? 1 : 0;
        self::plus($this->validitycounts['reasons'], $row['endreasoncode']);
        // Per strategy and per cell as well: the success of the stop rules is
        // a share of all sittings, invalid ones included, at every level.
        // The cell as the overview keys it: tier, strategy, model, variant, stratum, severity.
        $cell = implode('|', [$this->tier_of_run($run), $run['strategy'], $run['model'], $run['variant'],
            $run['stratum'], $run['severity']]);
        foreach (['bystrategy' => (string) $run['strategy'], 'bycell' => $cell] as $level => $key) {
            $this->validitycounts[$level][$key] ??= ['total' => 0, 'designstops' => 0];
            self::plus($this->validitycounts[$level][$key], 'total');
            self::plus($this->validitycounts[$level][$key], 'designstops', $row['stopreached'] ? 1 : 0);
        }
    }

    /**
     * Raise a figure of a tally.
     *
     * @param int[] $tally The figures.
     * @param string|int $key Which one, new or there.
     * @param int $by By how much.
     * @return void
     */
    private static function plus(array &$tally, string|int $key, int $by = 1): void {
        $tally[$key] = ($tally[$key] ?? 0) + $by;
    }

    /** @var array{0: array<mixed>, 1: int}|null The scale coverage the last pass counted, before it is summed up. */
    protected ?array $coveragesofar = null;

    /**
     * @var array{0: array{measured: int, included: int, frominvalid: int, unestimated: int, reasons: int[], uniformvalid: int,
     *     enginevalid: int, engineunknown: int, sittings: int, sources: int[], diagnosis: int[], unknownitems: int,
     *     unknownreference: int, withoutitems: int, chain: int[], spread: mixed[]}, 1: int}|null Where a pass over the scale
     *     results goes on from: the coverage and the scale results without an estimate of the runs that have ended.
     */
    protected ?array $coveragefrom = null;

    /** @var int[]|null The runs a pass is held to: those that have ended, or the others (pass_over()). */
    protected ?array $onlyruns = null;

    /** @var array<mixed>|null What the query itself has counted of the ended runs: a pass over the others goes on from it. */
    protected ?array $carry = null;

    /**
     * A pass over the selection that adds up to an aggregate.
     *
     * Of an experiment still playing, the runs that have ended first and then the others: what the ended ones come to is
     * stored (the background build does it when a run ends), and only the others are read again (#199 AK04).
     *
     * @param string $name What is added up; the stored part is found by it.
     * @param mixed[] $args What it depends on beside the filter.
     * @param pass_aggregate $aggregate The aggregate, empty.
     * @return mixed Its result.
     */
    protected function pass_over(string $name, array $args, pass_aggregate $aggregate): mixed {
        $part = $this->ended_part($name, $args, function () use ($aggregate): array {
            foreach ($this->each_observation() as $row) {
                $aggregate->add($row);
            }

            return $aggregate->state();
        });
        try {
            if ($part !== null) {
                $aggregate->resume($part);
            }
            foreach ($this->each_observation() as $row) {
                $aggregate->add($row);
            }
        } finally {
            [$this->onlyruns, $this->carry] = [null, null];
        }

        return $aggregate->result();
    }

    /**
     * What the ended runs of an experiment still playing come to: stored, or computed here; the query is then set to go on
     * with the other runs.
     *
     * @param string $name What.
     * @param mixed[] $args What it depends on beside the filter.
     * @param callable $build Computes the state, the query held to the ended runs.
     * @return array<mixed>|null Null where nothing is to be put together: the pass is one.
     */
    protected function ended_part(string $name, array $args, callable $build): ?array {
        $experimentid = (int) ($this->filter['experimentid'] ?? 0);
        if ($this->onlyattempts !== null || $this->wholetraces || $this->keep || $experimentid <= 0) {
            return null;
        }
        $scope = $this->scope_run_ids();
        $finished = array_keys(array_filter(result_snapshots::state($scope, $experimentid)['finished']));
        if ($finished === [] || count($finished) === count($scope)) {
            return null;
        }
        $filter = $this->filter + ['validity' => result_validity::VALID, 'validityrule' => engine_validity::RULE_UNIFORM];
        ksort($filter);
        try {
            $part = result_snapshots::part(
                $name,
                ['filter' => array_map('strval', $filter), 'args' => $args],
                $scope,
                $experimentid,
                function () use ($build, $finished): array {
                    $this->onlyruns = $finished;
                    $state = $build();

                    return ['state' => $state, 'carry' => [$this->validitycounts, $this->validtwins, $this->alltwins,
                        $this->lastpass]];
                }
            );
        } finally {
            $this->onlyruns = null;
        }
        $this->onlyruns = array_values(array_diff($scope, $finished));
        $this->carry = $part['carry'];

        return $part['state'];
    }

    /**
     * An aggregate of this selection from its snapshot, or computed (result_snapshots::view()).
     *
     * What a pass leaves in this object beside its result — the validity counts, the twins, the provenance — is part of
     * the entry and put back, so that a view reads the same whichever way it came.
     *
     * @param string $name What.
     * @param mixed[] $args What it depends on beside the filter.
     * @param callable $build Computes it.
     * @return mixed
     */
    public function snapshot(string $name, array $args, callable $build): mixed {
        $experimentid = (int) ($this->filter['experimentid'] ?? 0);
        if ($this->onlyattempts !== null || $this->wholetraces || $experimentid <= 0 && empty($this->filter['runid'])) {
            // A selection of the whole site is of no experiment: computed (from the blocks of the runs that have ended).
            return $build();
        }
        // The whole scope, not only the runs the filter leaves: what a selection says of the others is part of it.
        $scope = $this->scope_run_ids();
        $filter = $this->filter + ['validity' => result_validity::VALID, 'validityrule' => engine_validity::RULE_UNIFORM];
        ksort($filter);
        $built = false;
        $entry = result_snapshots::view(
            $name,
            ['filter' => array_map('strval', $filter), 'args' => $args],
            $scope,
            $experimentid,
            function () use ($build, &$built): array {
                $built = true;
                $result = $build();

                return ['result' => $result, 'state' => [$this->validitycounts, $this->validtwins, $this->alltwins,
                    $this->lastpass, $this->scalecoverage]];
            }
        );
        if (!$built) {
            [$counts, $valid, $all, $last, $coverage] = $entry['state'];
            if (($counts['total'] ?? 0) > 0) {
                [$this->validitycounts, $this->validtwins, $this->alltwins] = [$counts, $valid, $all];
            }
            $this->lastpass = $last ?? $this->lastpass;
            $this->scalecoverage = $coverage ?? $this->scalecoverage;
        }

        return $entry['result'];
    }

    /** @var int[]|null Every run of the experiment (or the one run) this selection is of. */
    protected ?array $scopeids = null;

    /**
     * Every run of the scope the filter selects from.
     *
     * @return int[]
     */
    protected function scope_run_ids(): array {
        global $DB;

        if ($this->scopeids === null) {
            $where = !empty($this->filter['experimentid']) ? ['experimentid' => (int) $this->filter['experimentid']]
                : ['id' => (int) $this->filter['runid']];
            $this->scopeids = array_map('intval', array_keys($DB->get_records(
                'local_catquizlab_run',
                $where,
                'id ASC',
                'id'
            )));
        }

        return $this->scopeids;
    }

    /** @var array<array<mixed>>|null The runs of the selection, once read. */
    protected ?array $runscache = null;

    /** @var array<int, string> Tiers of experiments, once read. */
    protected array $tiers = [];

    /** @var array<mixed>|null What the last whole pass yielded: attempts and replications; null until one ended. */
    protected ?array $lastpass = null;

    /** @var bool Whether passes read whole traces instead of digests: for the step-by-step export (#147). */
    protected bool $wholetraces = false;

    /**
     * Read whole traces in the passes of this query, in batches, rather than digests: for a reader that needs every
     * sitting's steps — the step export — and fetched them one query per sitting (#147).
     *
     * @param bool $whole Whole traces.
     * @return self
     */
    public function whole_traces(bool $whole = true): self {
        $this->wholetraces = $whole;

        return $this;
    }

    /**
     * Hold the passes of this query to some of its runs.
     *
     * @param int[] $runids The runs.
     * @return self
     */
    public function only_runs(array $runids): self {
        $this->onlyruns = $runids;

        return $this;
    }

    /** @var \stdClass|null The sitting a pass is yielding now, with its digest (#147). */
    protected static ?\stdClass $inhand = null;

    /** @var array<int, \stdClass> Sittings fetched ahead for detail(), by id (#147). */
    protected static array $prefetched = [];

    /** @var array<int, string> Profiles fetched ahead for detail(), by person. */
    protected static array $prefetchedprofiles = [];

    /**
     * Fetch the digests and profiles of these observations ahead, in two queries, for {@see detail()} — where they are
     * looked at one by one outside a pass, a query each was a query per sitting (#147). Replaces what was fetched
     * ahead before; an empty list forgets it.
     *
     * @param mixed[][] $observations Rows of {@see each_observation()}.
     * @return void
     */
    public static function prefetch(array $observations): void {
        global $DB;

        self::$prefetched = [];
        self::$prefetchedprofiles = [];
        $attemptids = array_values(array_unique(array_map(static fn(array $o): int => (int) $o['attemptid'], $observations)));
        $personids = array_values(array_unique(array_map(
            static fn(array $o): int => (int) ($o['personid'] ?? 0),
            $observations
        )));
        if ($attemptids !== []) {
            [$in, $params] = $DB->get_in_or_equal($attemptids, SQL_PARAMS_NAMED, 'pre');
            self::$prefetched = $DB->get_records_sql('SELECT a.id, ' . trace_reader::digest_fields('a')
                . ' FROM {local_catquizlab_attempt} a WHERE a.id ' . $in, $params);
        }
        if (array_filter($personids) !== []) {
            [$in, $params] = $DB->get_in_or_equal(array_values(array_filter($personids)));
            self::$prefetchedprofiles = $DB->get_records_select_menu(
                'local_catquizlab_person',
                'id ' . $in,
                $params,
                '',
                'id, profilejson'
            );
        }
    }

    /** @var int[] The people of the batch a pass is reading (#147). */
    protected static array $batchpeople = [];

    /** @var array<int, string>|null Their profiles, once one was asked for. */
    protected static ?array $batchprofiles = null;

    /** @var int Whole passes over the selection begun in this request (#147). */
    public static int $passes = 0;

    /** @var int Sittings read one at a time by {@see detail()} in this request (#147). */
    public static int $detailqueries = 0;

    /** @var int Sittings read per query while streaming; bytes bound it as well, see {@see trace_reader}. */
    public const BATCH = trace_reader::ROWS;

    /**
     * One observation from one sitting.
     *
     * @param \stdClass $attempt The sitting row.
     * @param mixed[] $runs The runs of the selection.
     * @param mixed[] $persons The person cache of the current run.
     * @param string $personfields The person fields to read.
     * @return \Generator<array<mixed>>
     */
    protected function observation_row(\stdClass $attempt, array $runs, array &$persons, string $personfields): \Generator {
        global $DB;

        $trace = trace_digest::decode($attempt);

        $personid = (int) $attempt->personid;
        if (!array_key_exists($personid, $persons)) {
            $persons[$personid] = $DB->get_record(
                'local_catquizlab_person',
                ['id' => $personid],
                $personfields
            ) ?: null;
        }
        $person = $persons[$personid];
        if ($person === null || $trace === []) {
            // An attempt without a trace has no outcome to report. Counting
            // it as a zero would quietly bias every mean it entered.
            return;
        }
        $run = $runs[(int) $attempt->runid];

        $truetheta = (float) $person->abilityglobal;
        // No final ability is a missing value, never a zero (#156 AK7): the sitting is invalid for it
        // (NO_FINAL_THETA), and its row says so with an empty estimate and error, not with an estimate of 0.
        // A final θ the engine's own result row contradicts is no estimate either (#197 AK03, finalthetasource).
        $esttheta = se_source::theta($trace);
        // The global standard error from its one source, the engine's root scale of the same attempt (#197): a value
        // an older trace stored from a subscale is replaced by the root's it kept, and says so; the stored one stays.
        $sesource = se_source::global($trace);
        $se = $sesource['se'];

        // How it ended and whether its result counts, decided here for every
        // view alike (#118) — from the engine's code and the run's design, not
        // from the code stored at collection, which knew neither the minimum
        // number of questions nor the engine's code.
        $run = $runs[(int) $attempt->runid];
        $facts = $this->run_facts((int) $attempt->runid) + [
            'played' => (int) ($trace['nitems'] ?? count((array) ($trace['items'] ?? []))),
            'finalse' => $se,
            // The decision itself, so that the rules read the same source as the pages, exports and plots (#197 AK03).
            'sesource' => $sesource,
            'dropped' => count((array) ($trace['progress']['droppedscales'] ?? [])),
            'enginestatus' => $trace['enginestatus']
                ?? ($this->enginestatus[(int) ($attempt->engineattemptid ?? 0)] ?? null),
            'hoststopcode' => $trace['hoststopcode'] ?? null,
        ];
        // Valid or not: decided in one place for every view alike (#112) —
        // the end against the design, the engine's definitions of SE, items
        // and response pattern, uniformly and as the engine's own verdict.
        $measure = $trace['enginevalidity'] ?? $this->engine_measure($attempt)
            ?? engine_validity::measure_from_trace($trace, (int) $attempt->runid);
        engine_validity::remember((int) $attempt->id, $measure);
        // Why the engine had nothing, where it had nothing: recorded at collection, or found just now (AK 7).
        $facts['engineunknown'] = $trace['enginevalidityunknown'] ?? ($this->engineunknown[(int) $attempt->id] ?? null);
        // The engine's count of answered productive questions, for the minimum (#141).
        if (($measure['source'] ?? '') !== 'trace' && isset($measure['n']) && is_numeric($measure['n'])) {
            $facts['answered'] = (int) $measure['n'];
        }
        $rule = (string) ($this->filter['validityrule'] ?? engine_validity::RULE_UNIFORM);
        // The rules of the run, read against the root of this sitting's own test (#197, re-audits 2026121700/01): a run
        // provisioned again has another root, and the newest one is not the scale an older sitting was measured on;
        // where the sitting's root is not known, none is (0) — the SE rule then cannot be judged (ROOT_UNKNOWN).
        $thresholds = ['rootscaleid' => $sesource['rootscaleid']] + engine_validity::thresholds((int) $attempt->runid);
        $validity = result_validity::evaluate_attempt(
            $trace,
            $facts,
            $measure,
            $thresholds,
            $rule
        );
        $endcode = $validity['endcode'];
        $reasons = $validity['reasons'];
        $uniformvalid = $validity['uniformvalid'];
        $enginevalid = $validity['enginevalid'];
        $valid = $validity['valid'];
        $validity['reason'] = implode(',', $reasons);
        $counted = ['sestatus' => $sesource['status'], 'reasons' => $reasons];
        $mode = (string) ($this->filter['validity'] ?? result_validity::VALID);
        // Every sitting is counted; only one the filter keeps gets its row, which costs more than the count.
        $this->count_validity([
            'validitystate' => $validity['state'],
            'uniformvalid' => $uniformvalid,
            'enginevalid' => $enginevalid,
            'engineunknownreason' => $validity['engineunknownreason'] ?? null,
            'runid' => (int) $attempt->runid,
            'valid' => $valid,
            'twinid' => (string) ($person->twinid ?? ''),
            'stopreached' => $validity['criterionstop'] ?? null,
            'endreasoncode' => $endcode,
        ], $counted, $run);
        if ($mode !== result_validity::ALL && $mode !== $validity['state']) {
            return;
        }
        $row = [
            'nscales'     => count((array) ($trace['scaleabilities'] ?? [])),
            'attemptid'   => (int) $attempt->id,
            'runid'       => (int) $attempt->runid,
            'personid'    => (int) $attempt->personid,
            'twinid'      => (string) ($person->twinid ?? ''),
            // The person's own stratum: a run's people need not all share the run's.
            'personstratum' => (string) ($person->stratum ?? ''),
            'experimentid' => $run['experimentid'],
            'experiment'  => $run['experiment'],
            'cellkey'     => $run['cellkey'],
            'replication' => $run['replication'],
            'tier'        => $run['tier'],
            'strategy'    => $run['strategy'],
            'model'       => $run['model'],
            'variant'     => $run['variant'],
            'strength'    => $run['strength'] ?? null,
            // The budget as one comparable token. A study that varies the
            // budget needs to filter on the condition, not on two numbers
            // that only mean something together.
            'budget'      => $run['budget'] ?? '',
            'stratum'     => $run['stratum'],
            'severity'    => $run['severity'],
            'truetheta'   => $truetheta,
            'esttheta'    => $esttheta,
            'error'       => $esttheta === null ? null : $esttheta - $truetheta,
            'nitems'      => (int) ($trace['nitems'] ?? count((array) ($trace['items'] ?? []))),
            'se'          => $se,
            'sestored'    => $sesource['stored'],
            'sesource'    => $sesource['status'],
            'stopreason'  => (string) ($trace['stopreason'] ?? ''),
            // The stop rule succeeded when the engine stopped on a
            // criterion of its own rather than running out of items.
            // A criterion met — what the stop rules' success counts — and,
            // apart from it, any planned end, the maximum included (#118).
            'stopreached' => $validity['criterionstop'] ?? null,
            'designstopreached' => $validity['designstop'],
            'enginefinished' => $validity['enginefinished'],
            'valid' => $validity['valid'],
            'validitystate' => $validity['state'],
            'engineunknownreason' => $validity['engineunknownreason'] ?? null,
            // The engine's count of answered productive questions (#123); null where it had none to give.
            'productiveitems' => isset($facts['answered']) ? (int) $facts['answered'] : null,
            'validityreason' => $validity['reason'],
            'uniformvalid' => $uniformvalid,
            'statisticalvalid' => $validity['statisticalvalid'],
            'enginevalid' => $enginevalid,
            'runtimems'   => (int) ($attempt->runtimems ?? 0),
            // How it ended, as a code and in words, and where it ended (#106).
            'endreasoncode'  => $endcode,
            // The terminal code the history records (the collected row's; a failure's only where nothing was
            // collected), and apart from it what happened on the way (#134): retried executions and reconciled
            // submissions. A transport event is never the end of a sitting that went on to finish.
            'storedreasoncode' => $this->endreasons[(int) $attempt->id] ?? '',
            'transportevents' => implode(';', $this->endhistory[(int) $attempt->id]['transport'] ?? []),
            'recoveredevents' => implode(';', $this->endhistory[(int) $attempt->id]['recovered'] ?? []),
            'executions' => (int) ($this->endhistory[(int) $attempt->id]['executions'] ?? 0),
            'endreasonlabel' => $endcode !== ''
                ? reason_catalog::label($endcode)
                : '',
            'finalti'        => isset($trace['information']) && is_numeric($trace['information'])
                ? (float) $trace['information']
                : null,
            'activescalesatend' => isset($trace['progress']['activescales'])
                ? count((array) $trace['progress']['activescales'])
                : null,
            'items'       => (array) ($trace['items'] ?? []),
        ];

        yield $this->keep ? $row + ['_measure' => $measure, '_counted' => $counted] : $row;
    }

    /**
     * Whether a stop reason counts as the stop rule having succeeded.
     *
     * @param string $reason The engine's stop criterion.
     * @return bool
     */
    public static function stop_reached(string $reason): bool {
        if ($reason === '') {
            return false;
        }
        // Running out of items or of the budget is the rule failing to bite,
        // not succeeding.
        // Matching on substrings has to be careful: "standarderror" is the
        // precision criterion doing its job and contains the word "error".
        $exhausted = [
            'maxquestions', 'maxitems', 'nomoreitems', 'noremainingquestions',
            'nomorequestions', 'abort', 'cancelled', 'timeout',
            // The host activity reports "An error occured" whenever the engine
            // returns no question — including when every subscale has simply
            // reached its own maximum. That is not the stop rule succeeding,
            // and counting it as such would inflate the success rate with runs
            // that ran out of room.
            'an error occured', 'error occurred',
        ];
        foreach ($exhausted as $needle) {
            if (stripos($reason, $needle) !== false) {
                return false;
            }
        }
        if (strcasecmp($reason, 'error') === 0) {
            return false;
        }

        return true;
    }

    /**
     * Summarise one numeric field over a set of observations.
     *
     * @param mixed[] $rows Observations.
     * @param string $field The numeric field.
     * @return array{n: int, mean: float|null, sd: float|null, se: float|null,
     *               ci95lo: float|null, ci95hi: float|null, median: float|null,
     *               q1: float|null, q3: float|null, min: float|null, max: float|null, units: int, unit: string}
     */
    public static function summarise(array $rows, string $field): array {
        $values = [];
        $clusters = [];
        foreach ($rows as $row) {
            if (isset($row[$field]) && is_numeric($row[$field])) {
                $values[] = (float) $row[$field];
                $clusters[] = self::unit_key($row);
            }
        }

        return self::describe_values($values, $clusters);
    }

    /** @var string The unit an interval is computed over: the simulated person, a twin in a replication (#127). */
    public const UNIT_PERSON = 'person';

    /**
     * Descriptive statistics of a list of values — and the 95 % interval of their mean over independent units.
     *
     * The independent unit is the simulated person (a twin in a replication):
     * people are drawn independently, and the sittings of one person — the same
     * twin under several strategies, a repeated measure — are not independent
     * of each other (#127). Where a person contributes more than one value, the
     * standard error of the mean is taken from the person means, and n is the
     * number of people. The mean, median and quartiles stay those of the values.
     *
     * @param mixed[] $values Numeric values.
     * @param mixed[]|null $clusters For each value (same order), the key of its person; null: every value its own.
     * @return array{n: int, mean: float|null, sd: float|null, se: float|null,
     *               ci95lo: float|null, ci95hi: float|null, median: float|null,
     *               q1: float|null, q3: float|null, min: float|null, max: float|null, units: int, unit: string} The
     *     statistics, with units (independent units) and unit; every field null when there is nothing.
     */
    public static function describe_values(array $values, ?array $clusters = null): array {
        $values = array_values($values);
        $n = count($values);
        $empty = [
            'n' => 0, 'mean' => null, 'sd' => null, 'se' => null,
            'ci95lo' => null, 'ci95hi' => null, 'median' => null,
            'q1' => null, 'q3' => null, 'min' => null, 'max' => null,
            'units' => 0, 'unit' => self::UNIT_PERSON,
        ];
        if ($n === 0) {
            return $empty;
        }

        // The person means, where people contribute more than one value.
        $unitvalues = $values;
        if ($clusters !== null && count($clusters) === $n) {
            $sums = [];
            $counts = [];
            foreach (array_values($clusters) as $i => $key) {
                $sums[$key] = ($sums[$key] ?? 0.0) + (float) $values[$i];
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
            if (count($sums) < $n) {
                $unitvalues = [];
                foreach ($sums as $key => $sum) {
                    $unitvalues[] = $sum / $counts[$key];
                }
            }
        }
        $units = count($unitvalues);

        sort($values);
        $mean = array_sum($values) / $n;

        $sd = null;
        $stderr = null;
        $ci95lo = null;
        $ci95hi = null;
        if ($n > 1) {
            $variance = 0.0;
            foreach ($values as $value) {
                $variance += ($value - $mean) ** 2;
            }
            $sd = sqrt($variance / ($n - 1));
        }
        if ($units > 1) {
            // Over the independent units, normal approximation. With one unit
            // there is no dispersion to report, and inventing one would suggest
            // a precision the data does not have.
            $unitmean = array_sum($unitvalues) / $units;
            $unitvariance = 0.0;
            foreach ($unitvalues as $value) {
                $unitvariance += ($value - $unitmean) ** 2;
            }
            $stderr = sqrt($unitvariance / ($units - 1)) / sqrt($units);
            $ci95lo = $mean - 1.96 * $stderr;
            $ci95hi = $mean + 1.96 * $stderr;
        }

        return [
            'n'      => $n,
            'mean'   => round($mean, 6),
            'sd'     => $sd === null ? null : round($sd, 6),
            'se'     => $stderr === null ? null : round($stderr, 6),
            'ci95lo' => $ci95lo === null ? null : round($ci95lo, 6),
            'ci95hi' => $ci95hi === null ? null : round($ci95hi, 6),
            'median' => round(self::quantile($values, 0.5), 6),
            'q1'     => round(self::quantile($values, 0.25), 6),
            'q3'     => round(self::quantile($values, 0.75), 6),
            // Sorted above: the first and the last.
            'min'    => round((float) ($values[0] ?? 0.0), 6),
            'max'    => round((float) ($values[$n - 1] ?? 0.0), 6),
            'units'  => $units,
            'unit'   => self::UNIT_PERSON,
        ];
    }

    /**
     * The independent unit an observation belongs to: its simulated person in its replication (#127).
     *
     * A twin id names a person within one experiment and one population: "r001-t00001" of another experiment, or
     * of another stratum or severity, is somebody else. Those are part of the key, so that a selection over several
     * experiments or strata does not merge different people into one cluster. Design factors a person is tested
     * under (strategy, model, tier, variant) are not: the same person under two of them is one unit, counted once.
     *
     * @param mixed[] $row An observation.
     * @return string
     */
    public static function unit_key(array $row): string {
        $twin = (string) ($row['twinid'] ?? '');
        if ($twin === '') {
            return 'a' . (int) ($row['attemptid'] ?? 0);
        }

        return implode('|', [
            (int) ($row['experimentid'] ?? 0),
            (string) ($row['stratum'] ?? ''),
            (string) ($row['severity'] ?? ''),
            (int) ($row['replication'] ?? 0),
            $twin,
        ]);
    }

    /**
     * The experimental cell of an observation: tier, strategy, model, variant, stratum, severity (#127).
     *
     * @param mixed[] $row An observation.
     * @return string
     */
    public static function cell_key(array $row): string {
        return implode('|', [
            $row['tier'] ?? '', $row['strategy'] ?? '', $row['model'] ?? '',
            $row['variant'] ?? '', $row['stratum'] ?? '', $row['severity'] ?? '',
        ]);
    }

    /**
     * Group observations by a coordinate and summarise a field in each group.
     *
     * @param mixed[] $rows Observations.
     * @param string $groupby A coordinate field, e.g. strategy.
     * @param string $field The numeric field to summarise.
     * @return array<array<mixed>> One row per group: group, label, plus the statistics.
     */
    public static function group(array $rows, string $groupby, string $field): array {
        $groups = [];
        foreach ($rows as $row) {
            $key = (string) ($row[$groupby] ?? '');
            $groups[$key][] = $row;
        }

        $out = [];
        foreach ($groups as $key => $members) {
            $out[] = array_merge(
                [
                    'group' => $key,
                    'label' => run_registry::group_label($groupby, $key),
                ],
                self::summarise($members, $field)
            );
        }
        usort($out, static fn(array $a, array $b): int => strcmp($a['label'], $b['label']));

        return $out;
    }

    /**
     * Exposure and its concentration across the filtered attempts.
     *
     * @return array<mixed> The exposure statistics, including the concentration block.
     */
    public function exposure(): array {
        return $this->snapshot('exposure', [], fn(): array => $this->compute_exposure());
    }

    /**
     * exposure(), computed.
     *
     * @return array<mixed>
     */
    protected function compute_exposure(): array {
        // Counted as the sittings pass (#99): what metrics::exposure() does,
        // without holding every sitting and a copy of every item list — that
        // was most of the global tab's 230 MB for 50,000 sittings.
        ['counts' => $counts, 'n' => $n] = $this->pass_over('items', [], new item_count_pass());

        return metrics::exposure_from_counts($counts, $n, $this->pool_size());
    }

    /**
     * The decoded trace and person profile of one observation.
     *
     * Kept out of the observation itself: both are large once PHP has them as
     * arrays — about 54 kB a row together for a hundred-subscale experiment —
     * and most of the page computes means that need neither. Read here for the
     * row being looked at, and cached for that row only, so the tabs that walk
     * every observation hold one decoded pair at a time instead of all of them.
     *
     * The digest of the trace unless $whole is asked for (#147): every reader but the step-by-step test flow needs
     * only the digest. While a pass is reading the sitting, it comes from the row in hand, not from another query —
     * a query per sitting was a full trace per sitting, read one at a time, on every subscale and test flow tab.
     *
     * @param mixed[] $observation One row of {@see observations()}.
     * @param bool $whole The whole trace, with the engine's record of every step.
     * @return array{profile: array<mixed>, trace: array<mixed>}
     */
    public static function detail(array $observation, bool $whole = false): array {
        global $DB;

        // Keyed by sitting and person together, and forgotten whenever a new
        // stream begins. Keyed by the sitting alone, a cache from an earlier
        // selection answered for a later sitting that happened to reuse the
        // id — twelve subscale rows went missing in a test run that way.
        $attemptid = (int) ($observation['attemptid'] ?? 0);
        $key = $attemptid . ':' . (int) ($observation['personid'] ?? 0) . ($whole ? ':whole' : '');
        if ($attemptid > 0 && $key === self::$detailfor) {
            return self::$detail;
        }

        $trace = [];
        $profile = [];

        if (self::$inhand === null && !$whole && in_array($attemptid, self::$batchattempts, true)) {
            // A pass over stored observations whose reader wants the traces after all: the block's digests in one query.
            [$in, $params] = $DB->get_in_or_equal(self::$batchattempts, SQL_PARAMS_NAMED, 'blk');
            self::$prefetched = $DB->get_records_sql('SELECT a.id, ' . trace_reader::digest_fields('a')
                . ' FROM {local_catquizlab_attempt} a WHERE a.id ' . $in, $params);
            self::$batchattempts = [];
        }
        $inhand = self::$inhand !== null && (int) self::$inhand->id === $attemptid ? self::$inhand
            : (self::$prefetched[$attemptid] ?? null);
        if ($attemptid > 0 && !$whole && $inhand !== null) {
            $trace = trace_digest::decode($inhand);
        } else if (
            $attemptid > 0 && $whole && $inhand !== null && empty($inhand->digestjson)
                && !empty($inhand->tracejson)
        ) {
            // A pass of whole traces has the whole trace in hand.
            $trace = json_decode((string) $inhand->tracejson, true) ?: [];
        } else if ($attemptid > 0 && !$whole) {
            $row = $DB->get_record_sql('SELECT a.id, ' . trace_reader::digest_fields('a')
                . ' FROM {local_catquizlab_attempt} a WHERE a.id = :id', ['id' => $attemptid]);
            $trace = $row ? trace_digest::decode($row) : [];
            self::$detailqueries++;
        } else if ($attemptid > 0) {
            $json = $DB->get_field('local_catquizlab_attempt', 'tracejson', ['id' => $attemptid]);
            $trace = json_decode((string) $json, true) ?: [];
            self::$detailqueries++;
        }
        $personid = (int) ($observation['personid'] ?? 0);
        if ($personid > 0 && isset(self::$prefetchedprofiles[$personid])) {
            $profile = json_decode((string) self::$prefetchedprofiles[$personid], true) ?: [];
        } else if ($personid > 0 && in_array($personid, self::$batchpeople, true)) {
            if (self::$batchprofiles === null) {
                [$in, $params] = $DB->get_in_or_equal(self::$batchpeople);
                self::$batchprofiles = $DB->get_records_select_menu(
                    'local_catquizlab_person',
                    'id ' . $in,
                    $params,
                    '',
                    'id, profilejson'
                );
            }
            $profile = json_decode((string) (self::$batchprofiles[$personid] ?? ''), true) ?: [];
        } else if ($personid > 0) {
            $json = $DB->get_field('local_catquizlab_person', 'profilejson', ['id' => $personid]);
            $profile = json_decode((string) $json, true) ?: [];
        }

        self::$detailfor = $key;

        return self::$detail = ['profile' => $profile, 'trace' => $trace];
    }

    /** @var array<int, mixed[]> The experiments' definitions read for runs without their own (#199 AK02). */
    protected array $configs = [];

    /** @var array<int, int>|null The pool size of every selected run, read once (#199 AK02). */
    protected ?array $poolsizes = null;

    /**
     * The number of items of a run's pool: the selection's runs counted in one grouped query.
     *
     * @param int $runid The run.
     * @return int
     */
    protected function run_pool_size(int $runid): int {
        global $DB;

        if ($this->poolsizes === null || !array_key_exists($runid, $this->poolsizes)) {
            $runids = array_values(array_unique(array_merge(
                array_map('intval', array_keys($this->runscache ?? [])),
                [$runid]
            )));
            $this->poolsizes = array_fill_keys($runids, 0);
            foreach (array_chunk($runids, 500) as $chunk) {
                [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
                foreach (
                    $DB->get_records_sql_menu(
                        "SELECT runid, COUNT(1) FROM {local_catquizlab_item} WHERE runid {$in} GROUP BY runid",
                        $params
                    ) as $id => $n
                ) {
                    $this->poolsizes[(int) $id] = (int) $n;
                }
            }
        }

        return $this->poolsizes[$runid];
    }

    /**
     * The engine-scale to subscale-key map of every selected run.
     *
     * @return array<int, array<int, string>> Run id => engine scale id => "category:subscale".
     */
    public function scale_maps(): array {
        global $DB;

        $maps = [];
        $runids = array_map('intval', array_keys($this->runs()));
        foreach ($runids as $runid) {
            $maps[$runid] = [];
        }
        // Every selected run's map in one query per chunk (#199 AK02: one a run), in a fixed order (by id: the
        // generations as they were made), not as the database happens to list them.
        foreach (array_chunk($runids, 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $rows = $DB->get_recordset_select(
                'local_catquizlab_scalemap',
                "runid {$in} AND level = :level",
                $params + ['level' => scale_provisioner::LEVEL_SUBSCALE],
                'runid ASC, id ASC',
                'id, runid, catscaleid, categoryindex, subscaleindex'
            );
            foreach ($rows as $row) {
                if ($row->categoryindex !== null && $row->subscaleindex !== null) {
                    $maps[(int) $row->runid][(int) $row->catscaleid] = (int) $row->categoryindex . ':'
                        . (int) $row->subscaleindex;
                }
            }
            $rows->close();
        }

        return $maps;
    }

    /**
     * The per-subscale observations behind the local diagnostics.
     *
     * @return subscale_store The rows of {@see local_analysis::rows()}.
     */
    public function subscale_store(): subscale_store {
        if ($this->scalestore === null) {
            $store = $this->snapshot('scales', [], function (): subscale_store {
                $read = function (subscale_store $store): subscale_store {
                    foreach ($this->each_subscale_observation() as $row) {
                        $store->add($row);
                    }

                    return $store;
                };
                try {
                    // Of an experiment still playing: what the ended runs come to, and then the others (pass_over()).
                    $part = $this->ended_part('scales', [], fn(): array => ['store' => $read(new subscale_store()),
                        'coverage' => $this->coveragesofar]);
                    $this->coveragefrom = $part['coverage'] ?? null;

                    return $read($part['store'] ?? new subscale_store());
                } finally {
                    [$this->onlyruns, $this->carry] = [null, null];
                }
            });
            $this->scalestore = $store instanceof subscale_store ? $store : new subscale_store();
        }

        return $this->scalestore;
    }

    /** @var subscale_store|null The subscale results of the last subscale_store(). */
    protected ?subscale_store $scalestore = null;

    /**
     * The per-subscale observations, as one array: for a caller that needs every field of every row. The subscales tab
     * reads {@see subscale_store()}: a few fields, packed, for selections of a hundred thousand subscale results.
     *
     * @return array<array<mixed>>
     */
    public function subscale_observations(): array {
        // Read once per evaluation: the population block and the tab below it
        // ask for the same rows (#115).
        if ($this->scalerows === null) {
            $this->scalerows = iterator_to_array($this->each_subscale_observation(), false);
        }

        return $this->scalerows;
    }

    /**
     * The coverage before the first row: nothing counted, or what the runs that have ended came to.
     *
     * @return array{measured: int, included: int, frominvalid: int, unestimated: int, reasons: int[], uniformvalid: int,
     *     enginevalid: int, engineunknown: int, sittings: int, sources: int[], diagnosis: int[], unknownitems: int,
     *     unknownreference: int, withoutitems: int, chain: int[], spread: mixed[]}
     */
    protected function coverage_start(): array {
        if ($this->coveragefrom !== null) {
            [$coverage, local_analysis::$unestimated] = $this->coveragefrom;
            $this->coveragefrom = null;

            return $coverage;
        }
        local_analysis::$unestimated = 0;

        return ['measured' => 0, 'included' => 0, 'frominvalid' => 0, 'unestimated' => 0, 'reasons' => [],
            'uniformvalid' => 0, 'enginevalid' => 0, 'engineunknown' => 0,
            // The item counts behind it (#113): where they are from, what was
            // found on the way, and the scale results that are not "measured"
            // — none administered for certain, or not known.
            'sittings' => 0, 'sources' => [], 'diagnosis' => [], 'unknownitems' => 0, 'unknownreference' => 0,
            'withoutitems' => 0,
            // From what there was to what went in, step by step (#112, section 4):
            // of the scale results with an administered item, those of valid
            // sittings; of those, the ones with truth and estimate; of those,
            // the valid ones — and of those, the ones with a standard error,
            // which the figures that need one are made of.
            'chain' => ['fromvalid' => 0, 'paired' => 0, 'valid' => 0, 'withse' => 0],
            // Per strategy, every collected scale result against the valid
            // ones (#112, section 5): the spread of the true and the estimated
            // deviation, their correlation and error.
            'spread' => []];
    }

    /**
     * The per-subscale observations, one at a time — and, once read to the end, what they are made of.
     *
     * The analysis and the export read the same rows by the same rule (#115):
     * what the figures count and what a file holds cannot then differ. After
     * the last row, scale_coverage() says what went in of what there was.
     *
     * @param bool $withzero Also the scale results estimated although no item of the scale was administered —
     *      where not only valid ones are asked for: they are part of the raw data, and of no figure.
     * @return \Generator<array<mixed>>
     */
    public function each_subscale_observation(bool $withzero = false): \Generator {
        // Every sitting is read, valid or not, so that what went in can be said
        // against all there was (#112): the denominator is every scale result
        // with at least one answered item.
        $mode = (string) ($this->filter['validity'] ?? result_validity::VALID);
        $rule = (string) ($this->filter['validityrule'] ?? engine_validity::RULE_UNIFORM);
        $all = new self(['validity' => result_validity::ALL] + $this->filter);
        $coverage = $this->coverage_start();
        $all->onlyruns = $this->onlyruns;
        $maps = $this->scale_maps();
        foreach ($all->each_observation() as $observation) {
            $map = $maps[$observation['runid']] ?? [];
            if ($map === []) {
                continue;
            }
            $attemptvalid = (bool) $observation['valid'];
            $full = $observation + self::detail($observation);
            $exposure = scale_exposure::reconstruct((array) ($full['trace'] ?? []), (int) $observation['runid']);
            $coverage['sittings']++;
            $coverage['sources'][$exposure['source']] = ($coverage['sources'][$exposure['source']] ?? 0) + 1;
            foreach ($exposure['diagnosis'] as $code) {
                $coverage['diagnosis'][$code] = ($coverage['diagnosis'][$code] ?? 0) + 1;
            }
            $unestimatedbefore = local_analysis::$unestimated;
            $strategy = (string) $observation['strategy'];
            foreach (local_analysis::subscale_rows($full + ['exposure' => $exposure], $map) as $row) {
                if ($row['estdelta'] === null) {
                    // No global reference (#197 AK03, re-audit 2026121702): its estimate and the engine's verdict
                    // stay in the row, but there is no deviation — not in the spread, not in a figure, not valid
                    // by either rule; counted apart with its reason.
                    $coverage['unknownreference']++;
                    $coverage['reasons'][(string) $row['referencereason']] =
                        ($coverage['reasons'][(string) $row['referencereason']] ?? 0) + 1;
                    // Its strategy is a group of the spread all the same (re-audit 2026121703, 5.2): a strategy whose
                    // every scale result is without a reference is an empty group (n 0, no figure), as R gives it,
                    // never a group the dashboard leaves out and the re-analysis shows.
                    $coverage['spread'][$strategy] ??= ['all' => null, 'valid' => null];
                    $row['valid'] = false;
                    $row['validitystate'] = result_validity::UNKNOWN;
                    if ($mode === result_validity::ALL || $mode === result_validity::UNKNOWN) {
                        yield $row;
                    }
                    continue;
                }
                // Every collected scale result with an estimate and a reference, whatever became of it.
                self::accumulate($coverage['spread'][$strategy]['all'], $row);
                if ($row['items'] === null) {
                    // Not known is not none (#113): not in the denominator of
                    // scales with administered items, not in the figures —
                    // counted, and shown where everything is.
                    $coverage['unknownitems']++;
                    $row['valid'] = false;
                    $row['validitystate'] = result_validity::UNKNOWN;
                    if ($mode === result_validity::ALL || $mode === result_validity::UNKNOWN) {
                        yield $row;
                    }
                    continue;
                }
                if ($row['items'] <= 0) {
                    // Estimated without an item of its own: nothing local to judge.
                    $coverage['withoutitems']++;
                    $row['valid'] = false;
                    $row['validitystate'] = result_validity::INVALID;
                    if ($withzero && ($mode === result_validity::ALL || $mode === result_validity::INVALID)) {
                        yield $row;
                    }
                    continue;
                }
                $coverage['measured']++;
                $coverage['uniformvalid'] += (bool) $row['scalevalid'] && (bool) $observation['uniformvalid'] ? 1 : 0;
                $coverage['enginevalid'] += $row['enginescalevalid'] === true && $observation['enginevalid'] === true ? 1 : 0;
                $coverage['engineunknown'] += $row['enginescalevalid'] === null ? 1 : 0;
                $scalevalid = $rule === engine_validity::RULE_ENGINE
                    ? $row['enginescalevalid'] === true : (bool) $row['scalevalid'];
                // No engine verdict on the scale is not a negative one (AK 7).
                $scaleunknown = $rule === engine_validity::RULE_ENGINE && $row['enginescalevalid'] === null;
                $valid = $attemptvalid && $scalevalid;
                if (!$attemptvalid) {
                    $coverage['frominvalid']++;
                } else if ($scaleunknown) {
                    $coverage['reasons']['engine_unknown'] = ($coverage['reasons']['engine_unknown'] ?? 0) + 1;
                } else if (!$scalevalid) {
                    foreach ($row['scalereasons'] ?: ['engine'] as $reason) {
                        $coverage['reasons'][$reason] = ($coverage['reasons'][$reason] ?? 0) + 1;
                    }
                }
                $row['valid'] = $valid;
                $row['validitystate'] = $valid ? result_validity::VALID
                    : (($observation['validitystate'] ?? '') === result_validity::UNKNOWN || ($attemptvalid && $scaleunknown)
                        ? result_validity::UNKNOWN : result_validity::INVALID);
                if ($attemptvalid) {
                    $coverage['chain']['fromvalid']++;
                    $coverage['chain']['paired']++;
                }
                if ($valid) {
                    $coverage['chain']['valid']++;
                    $coverage['chain']['withse'] += $row['localse'] !== null ? 1 : 0;
                    self::accumulate($coverage['spread'][$strategy]['valid'], $row);
                }
                if ($mode === result_validity::ALL || $mode === $row['validitystate']) {
                    $coverage['included'] += $valid ? 1 : 0;
                    yield $row;
                }
            }
            // With an item but without an estimate: of a valid sitting, and not a pair.
            if ($attemptvalid) {
                $coverage['chain']['fromvalid'] += local_analysis::$unestimated - $unestimatedbefore;
            }
        }
        $this->coveragesofar = [$coverage, local_analysis::$unestimated];
        // By strategy, as accumulated above.
        /** @var array<string, array<string, array<mixed>|null>> $spread */
        $spread = $coverage['spread'];
        ksort($spread);
        $coverage['spread'] = $spread;
        foreach ($coverage['spread'] as $strategy => $sets) {
            foreach (['all', 'valid'] as $set) {
                $coverage['spread'][$strategy][$set] = self::spread_of($sets[$set] ?? null);
            }
        }
        $coverage['unestimated'] = local_analysis::$unestimated;
        $coverage['measured'] += $coverage['unestimated'];
        $this->scalecoverage = $coverage;
    }

    /**
     * What the last read of the subscale observations was made of — null where none has been read to the end.
     *
     * @return array<mixed>|null
     */
    public function scale_coverage_if_read(): ?array {
        return $this->scalecoverage;
    }

    /** @var array<mixed>|null The rows of the last subscale_observations(). */
    protected ?array $scalerows = null;

    /**
     * Add a scale result to the running sums of a set.
     *
     * @param mixed[]|null $sums The sums so far, by reference.
     * @param mixed[] $row A subscale row.
     * @return void
     */
    protected static function accumulate(?array &$sums, array $row): void {
        $sums = $sums ?? ['n' => 0, 'x' => 0.0, 'y' => 0.0, 'xx' => 0.0, 'yy' => 0.0, 'xy' => 0.0, 'e' => 0.0, 'ee' => 0.0];
        $x = (float) $row['truedelta'];
        $y = (float) $row['estdelta'];
        $sums['n']++;
        $sums['x'] += $x;
        $sums['y'] += $y;
        $sums['xx'] += $x * $x;
        $sums['yy'] += $y * $y;
        $sums['xy'] += $x * $y;
        $sums['e'] += $y - $x;
        $sums['ee'] += ($y - $x) * ($y - $x);
    }

    /**
     * The spread of a set of scale results: described, not explained (#112, section 5).
     *
     * The standard deviation of the true and of the estimated local deviation
     * and their ratio; the correlation and the error beside them. A ratio below
     * one says the estimates vary less than the truth — it does not say why.
     *
     * @param mixed[]|null $sums From accumulate().
     * @return array{n: int, sdtrue: ?float, sdest: ?float, ratio: ?float, correlation: ?float, rmse: ?float, bias: ?float}
     */
    protected static function spread_of(?array $sums): array {
        $sums ??= [];
        $n = (int) ($sums['n'] ?? 0);
        if ($n < 2) {
            return ['n' => $n, 'sdtrue' => null, 'sdest' => null, 'ratio' => null, 'correlation' => null,
                'rmse' => $n > 0 ? round(sqrt($sums['ee'] / $n), 6) : null, 'bias' => $n > 0 ? round($sums['e'] / $n, 6) : null];
        }
        $varx = max(0.0, ($sums['xx'] - $sums['x'] * $sums['x'] / $n) / ($n - 1));
        $vary = max(0.0, ($sums['yy'] - $sums['y'] * $sums['y'] / $n) / ($n - 1));
        $cov = ($sums['xy'] - $sums['x'] * $sums['y'] / $n) / ($n - 1);

        return [
            'n' => $n,
            'sdtrue' => round(sqrt($varx), 6),
            'sdest' => round(sqrt($vary), 6),
            'ratio' => $varx > 1e-12 ? round(sqrt($vary / $varx), 6) : null,
            'correlation' => $varx > 1e-12 && $vary > 1e-12 ? round($cov / sqrt($varx * $vary), 6) : null,
            'rmse' => round(sqrt($sums['ee'] / $n), 6),
            'bias' => round($sums['e'] / $n, 6),
        ];
    }

    /** @var array<mixed>|null What the last subscale_observations() let in, of what there was (#112). */
    protected ?array $scalecoverage = null;

    /**
     * What the last subscale_observations() let in, of what there was.
     *
     * @return array<mixed> measured (scale results with an answered item), included, frominvalid, unestimated,
     *               reasons (code => n), uniformvalid, enginevalid, engineunknown.
     */
    public function scale_coverage(): array {
        if ($this->scalecoverage === null) {
            $this->subscale_store();
        }

        return $this->scalecoverage ?? [];
    }

    /**
     * The number of items materialised for the filtered runs.
     *
     * @return int|null The pool size, or null when it cannot be determined.
     */
    public function pool_size(): ?int {
        global $DB;

        $runs = $this->runs();
        if ($runs === []) {
            return null;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($runs), SQL_PARAMS_NAMED, 'run');
        $count = $DB->count_records_select('local_catquizlab_item', 'runid ' . $insql, $params);

        return $count > 0 ? $count : null;
    }

    /**
     * The distinct values a coordinate takes among the selected runs.
     *
     * The menus offer only what the data actually contains, so a filter cannot
     * be set to a combination that yields nothing.
     *
     * @param string $field A coordinate field.
     * @return array<string, string> Value => label.
     */
    public function available(string $field): array {
        $values = [];
        foreach ($this->runs() as $run) {
            $value = (string) ($run[$field] ?? '');
            if ($value !== '') {
                $values[$value] = run_registry::group_label($field, $value);
            }
        }
        ksort($values);

        return $values;
    }

    /** @var string[] The factors the filter bar offers, each a dropdown (#122). */
    public const FACTORS = ['tier', 'model', 'strategy', 'variant', 'stratum', 'severity'];

    /**
     * The values a factor's dropdown offers: every value of the experiment, whatever is selected (#122).
     *
     * available() reads the runs the current selection leaves, so choosing a
     * strategy left that strategy as the only one in its own dropdown — and
     * every other dropdown cut to the combinations it happened to share.
     * Switching from one strategy to another meant resetting the filter first.
     *
     * Here every value of the experiment (or of the replication, or the run,
     * where one is chosen) is offered, with the number of runs it has under
     * the other factors as currently selected: a combination without data is
     * visible before it is chosen, and still choosable.
     *
     * @param string $field One of FACTORS.
     * @return array<string, array{label: string, runs: int}> Sorted by value.
     */
    public function factor_options(string $field): array {
        $others = array_diff(self::FACTORS, [$field]);
        $options = [];
        foreach ($this->runs_in_scope() as $run) {
            $value = (string) ($run[$field] ?? '');
            if ($value === '') {
                continue;
            }
            $options[$value] ??= [
                'label' => $field === 'tier' ? self::tier_label($value) : run_registry::group_label($field, $value),
                'runs' => 0,
            ];
            $fits = true;
            foreach ($others as $other) {
                if (!empty($this->filter[$other]) && (string) ($run[$other] ?? '') !== (string) $this->filter[$other]) {
                    $fits = false;
                    break;
                }
            }
            foreach (['cellkey', 'budget'] as $other) {
                if (!empty($this->filter[$other]) && (string) ($run[$other] ?? '') !== (string) $this->filter[$other]) {
                    $fits = false;
                }
            }
            if ($fits) {
                $options[$value]['runs']++;
            }
        }
        // A value in the address that the experiment does not have stays
        // visible as what is selected, with no runs — not silently dropped.
        $current = (string) ($this->filter[$field] ?? '');
        if ($current !== '' && !isset($options[$current])) {
            $options[$current] = [
                'label' => $field === 'tier' ? self::tier_label($current) : run_registry::group_label($field, $current),
                'runs' => 0,
            ];
        }
        ksort($options);

        return $options;
    }

    /**
     * The runs of the experiment, replication or run chosen — before any factor filter.
     *
     * @return array<int, array<mixed>> Described runs, by id.
     */
    protected function runs_in_scope(): array {
        global $DB;

        if ($this->scoperuns !== null) {
            return $this->scoperuns;
        }
        $conditions = [];
        if (!empty($this->filter['experimentid'])) {
            $conditions['experimentid'] = (int) $this->filter['experimentid'];
        }
        if (!empty($this->filter['runid'])) {
            $conditions['id'] = (int) $this->filter['runid'];
        }
        if (!empty($this->filter['replication'])) {
            $conditions['replication'] = (int) $this->filter['replication'];
        }
        $this->scoperuns = [];
        $records = $DB->get_records('local_catquizlab_run', $conditions, 'id ASC');
        foreach (run_registry::describe_many($records) as $runid => $row) {
            $row['tier'] = $this->tier_of($records[$runid]);
            $this->scoperuns[(int) $row['id']] = $row;
        }

        return $this->scoperuns;
    }

    /**
     * A tier's name as shown.
     *
     * @param string $tier The tier.
     * @return string
     */
    protected static function tier_label(string $tier): string {
        $key = 'tier:' . $tier;

        return get_string_manager()->string_exists($key, 'local_catquizlab') ? get_string($key, 'local_catquizlab') : $tier;
    }

    /**
     * A description of what the current view rests on.
     *
     * Shown with every table and chart: without the aggregation level and the
     * observation count, a number on screen cannot be interpreted.
     *
     * @param bool $fromlastpass Kept for callers: any whole pass this query has ended is used (#147).
     * @return array{runs: int, attempts: int, replications: int, people: int, cells: int, dispersion: string, computed: int}
     */
    public function provenance(bool $fromlastpass = false): array {
        // From any whole pass this query has read to its end (#147): it counted the same sittings, replications,
        // people and cells, and reading everything again for four counts was a pass of its own on every page.
        if ($this->lastpass !== null) {
            return [
                'runs'         => count($this->runs()),
                'attempts'     => $this->lastpass['attempts'],
                'replications' => count($this->lastpass['replications']),
                'people'       => count($this->lastpass['people']),
                'cells'        => count($this->lastpass['cells']),
                'dispersion'   => self::DISPERSION_CI95,
                'computed'     => (int) ($this->lastpass['computed'] ?? result_snapshots::computed_at()),
            ];
        }
        // Streamed: provenance is two counts and a set of replications, and
        // it used to materialise every observation to get them — the reason
        // the export tab and the JSON download still peaked above 150 MB on
        // fifty thousand sittings after everything else streamed.
        $figures = $this->snapshot('provenance', [], function (): array {
            // A pass for what it counts; read to its end it leaves its figures.
            $this->pass_over('counts', [], new item_count_pass(false));
            $pass = $this->lastpass ?? ['attempts' => 0, 'replications' => [], 'people' => [], 'cells' => []];

            return ['attempts' => $pass['attempts'], 'replications' => count($pass['replications']),
                'people' => count($pass['people']), 'cells' => count($pass['cells']),
                'computed' => (int) ($pass['computed'] ?? result_snapshots::computed_at())];
        });

        return ['runs' => count($this->runs()), 'attempts' => (int) $figures['attempts'],
            'replications' => (int) $figures['replications'], 'people' => (int) $figures['people'],
            'cells' => (int) $figures['cells'], 'dispersion' => self::DISPERSION_CI95, 'computed' => (int) $figures['computed']];
    }

    /**
     * The tier of a run, taken from the definition it was expanded from.
     *
     * @param \stdClass $record The run record.
     * @return string
     */
    protected function tier_of(\stdClass $record): string {
        global $DB;

        $manifest = json_decode((string) $record->manifestjson, true) ?: [];
        $tier = $manifest['config']['experiment']['tier'] ?? null;
        if (is_string($tier) && $tier !== '') {
            return $tier;
        }

        $experimentid = (int) $record->experimentid;
        if (!array_key_exists($experimentid, $this->tiers)) {
            $this->tiers[$experimentid] = (string) $DB->get_field('local_catquizlab_experiment', 'tier', ['id' => $experimentid]);
        }

        return $this->tiers[$experimentid];
    }

    /**
     * The planned runs of the experiment whose rows are missing, as far as the filter selects them (#186 AK05).
     *
     * Their sittings are planned and not created: a denominator without them reads as complete over the runs that
     * happen to exist. A factor the plan's cell does not say (tier, budget) does not exclude it — counted rather than
     * dropped. Only for one experiment and not for one run.
     *
     * @return array<string, array{cellkey: string, replication: int, sittings: int, strategy: string}>
     */
    public function notcreated(): array {
        global $DB;

        $experimentid = (int) ($this->filter['experimentid'] ?? 0);
        if ($experimentid <= 0 || !empty($this->filter['runid'])) {
            return [];
        }
        $runs = $DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC', 'id, cellkey, replication');
        $out = [];
        // Before the first row, every planned run (re-audit 08.12.2026).
        foreach (experiment_service::planned_without_rows($experimentid, $runs) as $key => $cell) {
            $definition = ($cell['definition'] ?? []);
            $row = [
                'strategy' => ($definition['strategy'] ?? ''),
                'model' => ($definition['model'] ?? ''),
                'variant' => ($definition['pool']['variant'] ?? ''),
                'stratum' => ($definition['persons']['stratum'] ?? ''),
                'severity' => ($definition['persons']['severity'] ?? ''),
                'cellkey' => (string) $cell['cellkey'],
            ];
            $selected = true;
            foreach ($row as $factor => $value) {
                if (!empty($this->filter[$factor]) && $value !== '' && $value !== (string) $this->filter[$factor]) {
                    $selected = false;
                }
            }
            if (!empty($this->filter['replication']) && (int) $cell['replication'] !== (int) $this->filter['replication']) {
                $selected = false;
            }
            if ($selected) {
                $out[$key] = ['cellkey' => $row['cellkey'], 'replication' => (int) $cell['replication'],
                    'sittings' => (int) $cell['sittings'], 'strategy' => $row['strategy']];
            }
        }

        return $out;
    }

    /**
     * Whether a run row satisfies the coordinate filters.
     *
     * @param mixed[] $row A described run.
     * @return bool
     */
    protected function matches(array $row): bool {
        foreach (['tier', 'model', 'strategy', 'variant', 'stratum', 'severity', 'cellkey', 'budget'] as $key) {
            if (!empty($this->filter[$key]) && (string) ($row[$key] ?? '') !== (string) $this->filter[$key]) {
                return false;
            }
        }

        return true;
    }

    /**
     * A quantile of a sorted list.
     *
     * @param mixed[] $sorted Ascending values.
     * @param float $q The quantile in [0, 1].
     * @return float
     */
    protected static function quantile(array $sorted, float $q): float {
        $n = count($sorted);
        if ($n === 0) {
            return 0.0;
        }
        if ($n === 1) {
            return (float) $sorted[0];
        }
        $position = $q * ($n - 1);
        $lower = (int) floor($position);
        $upper = (int) ceil($position);
        if ($lower === $upper) {
            return (float) $sorted[$lower];
        }

        return $sorted[$lower] + ($position - $lower) * ($sorted[$upper] - $sorted[$lower]);
    }
}
