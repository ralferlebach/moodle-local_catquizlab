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
 * Snapshots of finished results (#199 AK04/AK05): what a results view computed from sittings that cannot change any
 * more, kept so that opening it again reads no trace and computes nothing.
 *
 * Two kinds, both derived data and nothing else (no HTML, no session, no access decision, no raw trace):
 *
 * - blocks: the observations of one finished run, as the results pass makes them, for every selection and both validity
 *   rules apart. A selection of finished and playing runs reads the blocks of the finished ones and the sittings of the
 *   others.
 * - views: one aggregate (the overview, the scale results, the mode comparison, …) of one selection whose runs have all
 *   finished.
 *
 * Every entry is keyed by what it is of (run or experiment, name, normalised selection) and names the revision it was
 * read at: run_revision's counters, the CLASSIC reference with its source, the settings and the engine's test settings,
 * the versions of lab and engine and the format here. An entry of another revision is not served. It is replaced only by
 * a build that read a revision still in force when it is stored, under a lock per entry; an older build never replaces
 * a newer one.
 *
 * Built in the background (task\build_snapshots), when an experiment has finished or when a page asks for it by its own
 * POST. A page view reads and never writes. Bounded in size; what is not used longest goes first, and is built again.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class result_snapshots {
    /** @var int The format: raised when what is stored, or how it is computed, changes without a new plugin version. */
    public const FORMAT = 4;

    /** @var int Sittings per block. */
    public const BLOCK = 200;

    /** @var int|null Smaller blocks, for tests; null in production. */
    public static ?int $block = null;

    /** @var int Most bytes of one stored entry. */
    public const MAXENTRY = 16777216;

    /** @var int Most bytes of all entries, when the setting names none. */
    public const MAXTOTAL = 268435456;

    /** @var string[] The classes an entry may hold: the lab's own aggregates, nothing else is ever revived. */
    protected const CLASSES = ['stream_summary' => stream_summary::class, 'subscale_store' => subscale_store::class];

    /** @var bool Whether this process may store (the background build); a page view never does. */
    protected static bool $building = false;

    /** @var int|null When the running build began. */
    protected static ?int $since = null;

    /** @var callable|null Tests only: runs between the computation of facts and the lock they are stored under. */
    public static $beforepublishing = null;

    /** @var int[] Reads and hits of this request, for the request profile and the tests. */
    public static array $figures = ['hit' => 0, 'miss' => 0, 'stored' => 0, 'kept' => 0, 'read' => 0];

    /** @var array<string, array{token: string|null, runs: array<int, int>, finished: array<int, bool>, engine: string[]}> Per request. */
    protected static array $states = [];

    /**
     * Forget what this request asked (tests; a build after its own writes).
     *
     * @return void
     */
    public static function reset(): void {
        self::$states = [];
        self::$figures = ['hit' => 0, 'miss' => 0, 'stored' => 0, 'kept' => 0, 'read' => 0];
        self::$block = null;
        self::$wait = null;
        self::$beforepublishing = null;
    }

    /**
     * Ask the runs' states again: a build before it stores.
     *
     * @return void
     */
    public static function forget_states(): void {
        self::$states = [];
    }

    /**
     * Forget all that this process looked up of runs and references: before figures are computed anew in a process that did so
     * before — cron runs one build after another —, or what was read then is stored as what is true now (#199 AK05).
     *
     * @return void
     */
    public static function afresh(): void {
        self::$states = [];
        classic_reference::reset_caches();
        engine_use::reset_caches();
        engine_validity::reset();
        results_query::reset_caches();
        results_export::reset_caches();
    }

    /**
     * Run a build: what is computed in it is stored.
     *
     * @param callable $build The build.
     * @return mixed What it returned.
     */
    public static function building(callable $build): mixed {
        $before = self::$building;
        $since = self::$since;
        self::$building = true;
        self::$since ??= time();
        self::$states = [];
        try {
            return $build();
        } finally {
            self::$building = $before;
            self::$since = $since;
            self::$states = [];
        }
    }

    /**
     * The time figures computed now are said to be of: in a build its start, one time for all that it stores (#199 AK04).
     * A clock read for each view made two tabs of the same build say two times.
     *
     * @return int
     */
    public static function computed_at(): int {
        return self::$since ?? time();
    }

    /**
     * Whether a build is running in this process.
     *
     * @return bool
     */
    public static function is_building(): bool {
        return self::$building;
    }

    /**
     * What every entry depends on beside its runs: versions, format, settings, language.
     *
     * @param bool $spoken Whether the entry holds text: without, it is the same in every language.
     * @return string
     */
    public static function algorithm(bool $spoken = true): string {
        $versions = [];
        foreach (['local_catquizlab', 'local_catquiz', 'mod_adaptivequiz', 'adaptivequizcatmodel_catquiz'] as $component) {
            $versions[$component] = (string) get_config($component, 'version');
        }

        return hash('sha256', (string) json_encode([self::FORMAT, $versions, live_revision::settings_fingerprint(true),
            $spoken ? current_language() : '']));
    }

    /**
     * The state of runs: their revisions, which have finished, and the token of all of them together.
     *
     * @param int[] $runids The runs.
     * @param int $experimentid The experiment of the selection, or 0: its CLASSIC reference is part of the token.
     * @return array{token: string|null, runs: array<int, int>, finished: array<int, bool>, engine: string[]} token null
     *     while any run plays.
     */
    public static function state(array $runids, int $experimentid = 0): array {
        global $DB;

        $runids = array_values(array_unique(array_map('intval', $runids)));
        sort($runids);
        $key = $experimentid . '|' . implode(',', $runids);
        if (isset(self::$states[$key])) {
            return self::$states[$key];
        }
        // The counters first: a change that commits after this read is a newer revision than the one named here.
        $revisions = run_revision::of($runids);
        $finished = [];
        $rows = [];
        foreach (array_chunk($runids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            foreach (
                $DB->get_records_select('local_catquizlab_run', 'id ' . $insql, $params, 'id', 'id, status') as $run
            ) {
                $rows[(int) $run->id] = $run;
                $finished[(int) $run->id] = registry::is_terminal((int) $run->status) && isset($revisions[(int) $run->id]);
            }
            $open = $DB->get_fieldset_sql(
                "SELECT DISTINCT runid FROM {local_catquizlab_attempt}
                  WHERE runid $insql AND status IN (:queued, :running, :pending)",
                $params + ['queued' => attempt_scheduler::STATUS_QUEUED, 'running' => attempt_scheduler::STATUS_RUNNING,
                    'pending' => attempt_scheduler::STATUS_TRACEPENDING]
            );
            foreach ($open as $runid) {
                $finished[(int) $runid] = false;
            }
        }
        ksort($finished);
        $engine = in_array(true, $finished, true) ? self::engine_settings(array_keys(array_filter($finished))) : [];
        ksort($engine);
        $token = null;
        if ($runids !== [] && count($rows) === count($runids) && !in_array(false, $finished, true)) {
            $token = hash('sha256', (string) json_encode([$revisions, $engine, self::rests_on($experimentid)]));
        }

        return self::$states[$key] = ['token' => $token, 'runs' => $revisions, 'finished' => $finished,
            'engine' => $engine];
    }

    /**
     * The engine's settings of the runs' tests, which the validity rules read: changed there, the results change.
     *
     * @param int[] $runids The runs.
     * @return array<int, string> Run => fingerprint.
     */
    protected static function engine_settings(array $runids): array {
        return array_map(
            static fn(array $settings): string => hash('sha256', (string) json_encode($settings)),
            provisioning_check::engine_settings_of($runids)
        );
    }

    /**
     * The experiment as defined: its configuration decides labels, tiers and what is expected.
     *
     * @param int $experimentid The experiment.
     * @return string
     */
    protected static function experiment_fingerprint(int $experimentid): string {
        global $DB;

        $row = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid]);
        if (!$row) {
            return '';
        }
        unset($row->timemodified);

        return hash('sha256', (string) json_encode($row));
    }

    /**
     * An aggregate of a selection: from its snapshot where one of the current revision is there, computed otherwise.
     *
     * @param string $name What is computed.
     * @param mixed[] $selection What it depends on beside the runs: filter and arguments.
     * @param int[] $runids The runs it is made of (the whole scope: a filter's other runs are part of what a view says).
     * @param int $experimentid The experiment, or 0.
     * @param callable $build Computes it.
     * @return mixed
     */
    public static function view(string $name, array $selection, array $runids, int $experimentid, callable $build): mixed {
        $state = self::state($runids, $experimentid);
        if ($state['token'] === null) {
            return $build();
        }
        ksort($selection);
        $key = hash('sha256', (string) json_encode(['view', $name, $experimentid, $selection, array_keys($state['runs']),
            current_language()]));
        $stored = self::read([$key], $state['token'])[$key] ?? null;
        if ($stored !== null) {
            return $stored[0];
        }
        self::demanded($runids);

        return self::build($key, $experimentid, 0, $name, $state['token'], $build, static function () use (
            $runids,
            $experimentid
        ): ?string {
            self::$states = [];

            return self::state($runids, $experimentid)['token'];
        });
    }

    /**
     * What the ended runs of an experiment come to while others of it still play (#199 AK04): from its entry where one
     * of their revision is there. One entry a selection: the next run that ends takes the place of the one before.
     *
     * @param string $name What is computed.
     * @param mixed[] $selection What it depends on beside the runs.
     * @param int[] $runids Every run of the experiment.
     * @param int $experimentid The experiment.
     * @param callable $build Computes it over the ended runs.
     * @return array<mixed>
     */
    public static function part(string $name, array $selection, array $runids, int $experimentid, callable $build): array {
        $token = static function (bool $again) use ($runids, $experimentid): string {
            if ($again) {
                self::$states = [];
            }
            $state = self::state($runids, $experimentid);
            $ended = array_filter($state['finished']);

            return hash('sha256', (string) json_encode([array_intersect_key($state['runs'], $ended),
                array_intersect_key($state['engine'], $ended), self::rests_on($experimentid)]));
        };
        ksort($selection);
        $key = hash('sha256', (string) json_encode(['part', $name, $experimentid, $selection, current_language()]));
        $now = $token(false);
        $stored = self::read([$key], $now)[$key] ?? null;
        if ($stored !== null) {
            return $stored[0];
        }
        self::demanded($runids);

        return self::build($key, $experimentid, 0, 'part-' . $name, $now, $build, static fn(): string => $token(true));
    }

    /**
     * A figure of one run that has ended: from its entry, or computed. Of one that plays: computed.
     *
     * @param string $name What.
     * @param int $runid The run.
     * @param int $experimentid Its experiment.
     * @param callable $build Computes it.
     * @return mixed
     */
    public static function of_run(string $name, int $runid, int $experimentid, callable $build): mixed {
        $token = self::run_token($runid);
        if ($token === null) {
            return $build();
        }
        $key = self::key_of_run($name, $runid);
        $stored = self::read([$key], $token)[$key] ?? null;

        return $stored !== null ? $stored[0] : self::build(
            $key,
            $experimentid,
            $runid,
            $name,
            $token,
            $build,
            static function () use ($runid): ?string {
                self::$states = [];

                return self::run_token($runid);
            }
        );
    }

    /**
     * Which of these runs have ended.
     *
     * @param int[] $runids The runs.
     * @return int[]
     */
    public static function ended(array $runids): array {
        return $runids === [] ? [] : array_keys(array_filter(self::state($runids)['finished']));
    }

    /**
     * A figure of several runs that have ended, in one query: of_run() for those that have an entry of now.
     *
     * @param string $name What.
     * @param int[] $runids The runs, as many as may be held at once.
     * @return array<int, mixed> Run => the figure; a run without an entry is left out.
     */
    public static function of_runs(string $name, array $runids): array {
        if ($runids === []) {
            return [];
        }
        [$state, $keys] = self::keys_of_runs($name, $runids);
        $out = [];
        foreach ($keys === [] ? [] : self::read_raw(array_keys($keys)) as $key => $row) {
            $runid = $keys[$key];
            $value = (string) $row->revision === self::stamp(self::run_token_from($runid, $state)) ? self::unpack($row) : null;
            if ($value !== null) {
                $out[$runid] = $value[0];
            }
        }
        self::$figures['hit'] += count($out);
        self::$figures['miss'] += count($keys) - count($out);

        return $out;
    }

    /**
     * Which of these runs have such a figure of now; none is read.
     *
     * @param string $name What.
     * @param int[] $runids The runs.
     * @return int[]
     */
    public static function runs_with(string $name, array $runids): array {
        global $DB;

        $out = [];
        [$state, $keys] = $runids === [] ? [[], []] : self::keys_of_runs($name, $runids);
        foreach (array_chunk(array_keys($keys), 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'key');
            $rows = $DB->get_records_select_menu('local_catquizlab_snapshot', "entrykey $insql", $params, '', 'entrykey, revision');
            foreach ($rows as $key => $revision) {
                if ((string) $revision === self::stamp(self::run_token_from($keys[$key], $state))) {
                    $out[] = $keys[$key];
                }
            }
        }

        return $out;
    }

    /**
     * The tokens of runs that have ended, for facts(); null for one that plays.
     *
     * @param int[] $runids The runs.
     * @return array<int, string|null>
     */
    public static function run_tokens(array $runids): array {
        $out = [];
        $state = $runids === [] ? [] : self::state($runids);
        foreach ($runids as $runid) {
            $out[$runid] = empty($state['finished'][$runid]) ? null : self::run_token_from($runid, $state);
        }

        return $out;
    }

    /**
     * Facts of many runs, each kept by itself under a token its caller names: what is there is read in one query, the
     * others are computed together, and a build stores them (#199 AK02/AK04).
     *
     * Without text, and so the same in every language. A run whose token is null is computed and never stored.
     *
     * @param string $name What they are, with what they depend on beside the run.
     * @param callable $tokens The runs' tokens now: run => token or null. Asked again before anything is stored.
     * @param callable $compute Computes the facts of some of the runs: int[] => run => fact.
     * @param int[] $experiments Run => its experiment, in the order wanted.
     * @return array<int, mixed> Run => its fact, in that order.
     */
    public static function facts(string $name, callable $tokens, callable $compute, array $experiments): array {
        $runids = array_keys($experiments);
        if ($runids === []) {
            return [];
        }
        $now = $tokens($runids);
        $keys = [];
        foreach ($runids as $runid) {
            if ($now[$runid] !== null) {
                $keys[hash('sha256', "facts|$name|$runid")] = $runid;
            }
        }
        $there = self::facts_there($keys, $now);
        // Counted apart from the entries a page shows: facts found, and facts read now.
        self::$figures['kept'] += count($there);
        self::$figures['read'] += count($runids) - count($there);
        $missing = array_values(array_diff($runids, array_keys($there)));
        if ($missing !== []) {
            // One that plays is read live by every view; the others are a build's.
            self::demanded(array_values(array_filter($missing, static fn(int $id): bool => $now[$id] !== null)));
            $there += self::$building
                ? self::facts_built($name, $tokens, $compute, $experiments, $keys, $now, $missing)
                : $compute($missing);
        }
        $out = [];
        foreach ($runids as $runid) {
            $out[$runid] = $there[$runid];
        }

        return $out;
    }

    /**
     * The stored facts of these runs that are of the revision of now.
     *
     * @param mixed[] $keys Entry key => run.
     * @param mixed[] $now Run => its token now.
     * @return array<int, mixed> Run => its fact.
     */
    protected static function facts_there(array $keys, array $now): array {
        $there = [];
        foreach (array_chunk($keys, 500, true) as $chunk) {
            $rows = self::read_raw(array_keys($chunk));
            foreach ($chunk as $key => $runid) {
                $row = $rows[$key] ?? null;
                $value = $row !== null && (string) $row->revision === self::stamp((string) $now[$runid], false)
                    ? self::unpack($row) : null;
                if ($value !== null) {
                    $there[$runid] = $value[0];
                }
            }
        }

        return $there;
    }

    /**
     * Compute the missing facts in a build and store them: one build at a time (#199 AK04). Who waited takes what the
     * other stored; only what is missing even then is computed.
     *
     * @param string $name What they are.
     * @param callable $tokens The runs' tokens now.
     * @param callable $compute Computes the facts of some of the runs.
     * @param int[] $experiments Run => its experiment.
     * @param mixed[] $keys Entry key => run, of those that may be stored.
     * @param mixed[] $now Run => the token it is computed under.
     * @param int[] $missing The runs whose fact is missing.
     * @return array<int, mixed> Run => its fact.
     * @throws snapshot_pending Where another build is still at it.
     */
    protected static function facts_built(
        string $name,
        callable $tokens,
        callable $compute,
        array $experiments,
        array $keys,
        array $now,
        array $missing
    ): array {
        $lock = self::lock('compute-facts|' . hash('sha256', $name), self::$wait ?? self::WAIT);
        if ($lock === null) {
            throw new snapshot_pending(count($missing), true);
        }
        try {
            // Under the revisions the caller asked for: one that has changed since is not stored (publish_facts()).
            $there = self::facts_there(array_intersect($keys, $missing), $now);
            $left = array_values(array_diff($missing, array_keys($there)));
            if ($left === []) {
                return $there;
            }
            $start = microtime(true);
            $made = $compute($left);
            $took = (int) round((microtime(true) - $start) * 1000 / count($left));
            self::publish_facts($name, $tokens, array_intersect_key($now, $made), $made, $experiments, $took);

            return $there + $made;
        } finally {
            $lock->release();
        }
    }

    /**
     * Store facts computed under a token, unless they are of yesterday's state by now (#199 AK05).
     *
     * One view and the scheduled build compute the same facts under locks of their own. What decides is therefore asked
     * again here, with the facts' own lock held: the token of now, and what is stored. A build overtaken by a change —
     * and perhaps by the build that followed it — stores nothing, so an older revision never takes the place of a newer
     * one, and what another build has stored of the same revision is left as it is.
     *
     * @param string $name What they are.
     * @param callable $tokens The runs' tokens now: run => token or null.
     * @param mixed[] $computed Run => the token its fact was computed under.
     * @param mixed[] $made Run => its fact.
     * @param int[] $experiments Run => its experiment.
     * @param int $took Milliseconds one of them took.
     * @return void
     */
    protected static function publish_facts(
        string $name,
        callable $tokens,
        array $computed,
        array $made,
        array $experiments,
        int $took
    ): void {
        $computed = array_filter($computed, static fn(?string $token): bool => $token !== null);
        if ($computed === []) {
            return;
        }
        if (self::$beforepublishing !== null) {
            (self::$beforepublishing)($name);
        }
        $lock = self::lock('facts|' . hash('sha256', $name), self::WAIT);
        if ($lock === null) {
            // Others are at it: the next reader finds theirs, or computes.
            return;
        }
        try {
            self::$states = [];
            $keys = [];
            foreach ($tokens(array_keys($computed)) as $runid => $token) {
                if ($token !== null && $token === $computed[$runid]) {
                    $keys[hash('sha256', "facts|$name|$runid")] = (int) $runid;
                }
            }
            foreach (array_chunk($keys, 500, true) as $chunk) {
                $there = self::read_raw(array_keys($chunk));
                foreach ($chunk as $key => $runid) {
                    $stored = $there[$key] ?? null;
                    if (
                        $stored !== null && (string) $stored->revision === self::stamp((string) $computed[$runid], false)
                            && self::unpack($stored) !== null
                    ) {
                        continue;
                    }
                    self::write(
                        $key,
                        $experiments[$runid],
                        $runid,
                        'facts',
                        (string) $computed[$runid],
                        $made[$runid],
                        $took,
                        0,
                        false
                    );
                }
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * The runs' state and the keys of a figure of those that have ended.
     *
     * @param string $name What.
     * @param int[] $runids The runs.
     * @return array{0: mixed[], 1: array<string, int>} state(); key => run.
     */
    protected static function keys_of_runs(string $name, array $runids): array {
        $state = self::state($runids);
        $keys = [];
        foreach (array_keys(array_filter($state['finished'])) as $runid) {
            $keys[self::key_of_run($name, (int) $runid)] = (int) $runid;
        }

        return [$state, $keys];
    }

    /**
     * The key of a run's figure.
     *
     * @param string $name What.
     * @param int $runid The run.
     * @return string
     */
    protected static function key_of_run(string $name, int $runid): string {
        return hash('sha256', "run|$name|$runid|" . current_language());
    }

    /**
     * What a selection of an experiment rests on beside its runs: the CLASSIC reference, the experiment's definition.
     *
     * @param int $experimentid The experiment, or 0.
     * @return string[]
     */
    protected static function rests_on(int $experimentid): array {
        return $experimentid > 0 ? [classic_reference::revision($experimentid), self::experiment_fingerprint($experimentid)]
            : ['', ''];
    }

    /** @var int Sittings up to which a page view computes figures nobody has stored; the setting snapshot_direct. */
    public const DIRECT = 2000;

    /** @var int|null How many sittings the request may compute itself; null: any number (CLI, tasks, a view asked to). */
    protected static ?int $direct = null;

    /**
     * Draw a page view that computes no large selection itself (#199 AK04): what is not stored is asked for apart.
     *
     * @param callable $view Draws it.
     * @return mixed What it returned.
     * @throws snapshot_pending Where figures of a larger selection are missing.
     */
    public static function demanding(callable $view): mixed {
        $before = self::$direct;
        $most = get_config('local_catquizlab', 'snapshot_direct');
        self::$direct = $most === false || $most === '' ? self::DIRECT : max(0, (int) $most);
        try {
            return $view();
        } finally {
            self::$direct = $before;
        }
    }

    /**
     * Whether figures of these runs may be computed here: ends the view where they may not.
     *
     * @param int[] $runids The runs.
     * @return void
     */
    public static function demanded(array $runids): void {
        global $DB;

        if (self::$direct === null || self::$building || $runids === []) {
            return;
        }
        $n = 0;
        foreach (array_chunk($runids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $n += $DB->count_records_select('local_catquizlab_attempt', 'runid ' . $insql, $params);
        }
        if ($n > self::$direct) {
            throw new snapshot_pending($n);
        }
    }

    /**
     * A finished run is still of the revision it was read at, or the reading ends.
     *
     * @param int $runid The run.
     * @param string $stamp Its stamp (stored()).
     * @return void
     */
    public static function hold(int $runid, string $stamp): void {
        self::$states = [];
        $token = self::run_token($runid);
        if ($token === null || self::stamp($token) !== $stamp) {
            throw new \moodle_exception('snapshot:changed', 'local_catquizlab');
        }
    }

    /**
     * The tokens of whole experiments' progress, for many at once: those whose runs have all ended (#199 AK04).
     *
     * @param int[][] $runids Experiment => its runs.
     * @param \stdClass[] $experiments The experiments' whole records.
     * @return array<int, string> Experiment => token; one still playing, or without a run, is left out.
     */
    public static function experiment_tokens(array $runids, array $experiments): array {
        $all = $runids === [] ? [] : array_merge(...array_values($runids));
        $state = self::state($all);
        $out = [];
        foreach ($runids as $id => $own) {
            $revisions = [];
            foreach ($own as $runid) {
                if (empty($state['finished'][$runid])) {
                    continue 2;
                }
                $revisions[$runid] = $state['runs'][$runid];
            }
            if ($revisions !== [] && isset($experiments[$id])) {
                ksort($revisions);
                $record = (array) $experiments[$id];
                unset($record['timemodified']);
                $out[(int) $id] = hash('sha256', (string) json_encode([$revisions, $record]));
            }
        }

        return $out;
    }

    /**
     * One entry of several experiments, those stored at their current revision, in one query.
     *
     * @param string $name What.
     * @param string[] $tokens Experiment => token (experiment_tokens()).
     * @return array<int, mixed>
     */
    public static function of_experiments(string $name, array $tokens): array {
        if ($tokens === []) {
            return [];
        }
        $keys = [];
        foreach (array_keys($tokens) as $id) {
            $keys[self::key_of_experiment($name, (int) $id)] = (int) $id;
        }
        $out = [];
        foreach (self::read_raw(array_keys($keys)) as $key => $row) {
            $id = $keys[$key];
            $value = (string) $row->revision === self::stamp($tokens[$id]) ? self::unpack($row) : null;
            if ($value !== null) {
                $out[$id] = $value[0];
            }
        }
        self::$figures['hit'] += count($out);
        self::$figures['miss'] += count($tokens) - count($out);

        return $out;
    }

    /**
     * Store an experiment's entry (background build only), unless the experiment moved on while it was made.
     *
     * @param string $name What.
     * @param int $experimentid The experiment.
     * @param callable $token Its token now, or null.
     * @param callable $build Computes the entry.
     * @return void
     */
    public static function store_experiment(string $name, int $experimentid, callable $token, callable $build): void {
        $before = $token();
        if ($before !== null) {
            self::build(self::key_of_experiment($name, $experimentid), $experimentid, 0, $name, $before, $build, $token);
        }
    }

    /**
     * The key of an experiment's entry.
     *
     * @param string $name What.
     * @param int $experimentid The experiment.
     * @return string
     */
    protected static function key_of_experiment(string $name, int $experimentid): string {
        return hash('sha256', "experiment|$name|$experimentid|" . current_language());
    }

    /**
     * The token of one run's blocks.
     *
     * @param int $runid The run.
     * @return string|null Null while it plays.
     */
    protected static function run_token(int $runid): ?string {
        $state = self::state([$runid]);

        return empty($state['finished'][$runid]) ? null : self::run_token_from($runid, $state);
    }

    /**
     * The token of one run out of the state of several.
     *
     * @param int $runid The run.
     * @param mixed[] $state
     *     state().
     * @return string
     */
    protected static function run_token_from(int $runid, array $state): string {
        return hash('sha256', $runid . '|' . $state['runs'][$runid] . '|' . ($state['engine'][$runid] ?? ''));
    }

    /**
     * The runs of a selection whose observations are stored, all of them and of the current revision (#199 AK02/AK04).
     *
     * @param int[] $runids The runs.
     * @param string $rule The validity rule.
     * @return array<int, array{keys: string[], bytes: int[], stamp: string}> Run => its blocks; other runs are left out.
     */
    public static function stored(array $runids, string $rule): array {
        global $DB;

        if ($runids === [] || !$DB->record_exists('local_catquizlab_snapshot', ['name' => 'blocks'])) {
            return [];
        }
        $state = self::state($runids);
        $tokens = [];
        foreach (array_keys(array_filter($state['finished'])) as $runid) {
            $tokens[$runid] = self::run_token_from($runid, $state);
        }
        $out = [];
        foreach (array_chunk(array_keys($tokens), 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $there = [];
            $rows = $DB->get_records_select(
                'local_catquizlab_snapshot',
                "runid $insql",
                $params,
                '',
                'entrykey, runid, name, revision, bytes, entries'
            );
            foreach ($rows as $row) {
                if ((string) $row->revision === self::stamp($tokens[(int) $row->runid])) {
                    $there[(string) $row->entrykey] = $row;
                }
            }
            foreach ($chunk as $runid) {
                $head = $there[self::key_of_block($runid, $rule, -1)] ?? null;
                if ($head === null) {
                    continue;
                }
                $keys = [];
                $bytes = [];
                for ($i = 0; $i < (int) $head->entries; $i++) {
                    $key = self::key_of_block($runid, $rule, $i);
                    // All there and of this revision, or none: a run read half from one revision is no run.
                    if (!isset($there[$key])) {
                        continue 2;
                    }
                    $keys[] = $key;
                    $bytes[] = (int) $there[$key]->bytes;
                }
                $out[$runid] = ['keys' => $keys, 'bytes' => $bytes, 'stamp' => self::stamp($tokens[$runid])];
            }
        }

        return $out;
    }

    /** @var int Seconds a build waits for another one of the same entry. */
    protected const WAIT = 60;

    /** @var int|null Another waiting time, for tests; null in production. */
    public static ?int $wait = null;

    /** @var int Bytes of stored blocks read ahead in one query. */
    protected const AHEAD = 4194304;

    /**
     * The blocks of stored runs, in order, several in one query as far as their bytes allow.
     *
     * @param mixed[][] $stored From stored().
     * @param int[] $runids The runs wanted, in the order wanted.
     * @return \Generator<int, array<array<mixed>>|null> Run => a block of rows (a run comes once per block); null for
     *     one that cannot be read as it was written: the run's rows from there on are to be computed.
     */
    public static function blocks(array $stored, array $runids): \Generator {
        $list = [];
        foreach ($runids as $runid) {
            foreach ($stored[$runid]['keys'] as $i => $key) {
                $list[] = [$runid, $key, $stored[$runid]['bytes'][$i]];
            }
        }
        for ($at = 0; $at < count($list);) {
            $group = [];
            $bytes = 0;
            while ($at < count($list) && ($group === [] || $bytes + $list[$at][2] <= self::AHEAD)) {
                $bytes += $list[$at][2];
                $group[] = $list[$at++];
            }
            $read = self::read_raw(array_column($group, 1));
            foreach ($group as [$runid, $key]) {
                $row = $read[$key] ?? null;
                unset($read[$key]);
                if ($row === null || (string) $row->revision !== $stored[$runid]['stamp']) {
                    // Rebuilt or taken out under the reader: said, not shown half.
                    throw new \moodle_exception('snapshot:changed', 'local_catquizlab');
                }
                $value = self::unpack($row);
                self::$figures[$value === null ? 'miss' : 'hit']++;
                yield $runid => $value === null ? null : $value[0];
            }
        }
    }

    /**
     * Whether a run's observations are stored at its current revision.
     *
     * @param int $runid The run.
     * @param string $rule The validity rule.
     * @param bool $read Whether to read them too: a damaged block is none (the builder asks so).
     * @return bool
     */
    public static function has_blocks(int $runid, string $rule, bool $read = false): bool {
        $stored = self::stored([$runid], $rule);
        if (!isset($stored[$runid])) {
            return false;
        }
        if ($read) {
            foreach (self::blocks($stored, [$runid]) as $block) {
                if ($block === null) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Store the observations of a finished run (background build only).
     *
     * @param int $runid The run.
     * @param int $experimentid Its experiment.
     * @param string $rule The validity rule.
     * @param callable $rows Reads them: the rows of the pass, every validity.
     * @return bool Whether they were stored: not when the run changed while it was read.
     */
    public static function store_blocks(int $runid, int $experimentid, string $rule, callable $rows): bool {
        $token = self::run_token($runid);
        if (!self::$building || $token === null) {
            return false;
        }
        $lock = self::lock('blocks-' . $runid . '-' . $rule, self::WAIT);
        if ($lock === null) {
            return false;
        }
        if (self::has_blocks($runid, $rule, true)) {
            // Stored while this one waited.
            $lock->release();

            return true;
        }
        $store = static fn(int $n, array $block): bool => self::write(
            self::key_of_block($runid, $rule, $n),
            $experimentid,
            $runid,
            'block',
            $token,
            $block,
            0
        );
        try {
            $n = 0;
            $block = [];
            $fits = true;
            foreach ($rows() as $row) {
                $block[] = $row;
                if (count($block) >= (self::$block ?? self::BLOCK)) {
                    $fits = $fits && $store($n++, $block);
                    $block = [];
                }
            }
            if ($block !== []) {
                $fits = $fits && $store($n++, $block);
            }
            self::$states = [];
            if (!$fits || self::run_token($runid) !== $token) {
                return false;
            }

            // The head last: without it no block is read.
            return self::write(self::key_of_block($runid, $rule, -1), $experimentid, $runid, 'blocks', $token, $n, 0, $n);
        } finally {
            $lock->release();
        }
    }

    /**
     * The key of a block, or of the head that names how many there are.
     *
     * @param int $runid The run.
     * @param string $rule The rule.
     * @param int $i The block; -1 the head.
     * @return string
     */
    protected static function key_of_block(int $runid, string $rule, int $i): string {
        return hash('sha256', "block|$runid|$rule|$i|" . current_language());
    }

    /**
     * The revision stamp of an entry: the token of its runs and what every entry depends on.
     *
     * @param string $token The token.
     * @param bool $spoken Whether the entry holds text.
     * @return string
     */
    protected static function stamp(string $token, bool $spoken = true): string {
        return hash('sha256', $token . '|' . self::algorithm($spoken));
    }

    /**
     * Entries of the current revision.
     *
     * @param string[] $keys Their keys.
     * @param string $token The token they must be of.
     * @return array<string, array{0: mixed}> Key => the value, in an array (a value may be null).
     */
    protected static function read(array $keys, string $token): array {
        $out = [];
        foreach (self::read_raw($keys) as $key => $row) {
            $value = (string) $row->revision === self::stamp($token) ? self::unpack($row) : null;
            if ($value !== null) {
                $out[$key] = $value;
            }
        }
        self::$figures['hit'] += count($out);
        self::$figures['miss'] += count($keys) - count($out);

        return $out;
    }

    /**
     * Stored rows by key, whatever their revision.
     *
     * @param string[] $keys The keys.
     * @return array<string, \stdClass>
     */
    protected static function read_raw(array $keys): array {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal($keys, SQL_PARAMS_NAMED, 'key');

        return $DB->get_records_select(
            'local_catquizlab_snapshot',
            'entrykey ' . $insql,
            $params,
            '',
            'entrykey, revision, checksum, payload'
        );
    }

    /**
     * What a stored row holds, or null where it is not what was written: computed again then, never shown.
     *
     * @param \stdClass $row The row.
     * @return array{0: mixed}|null
     */
    protected static function unpack(\stdClass $row): ?array {
        $packed = base64_decode((string) $row->payload, true);
        if ($packed === false || hash('sha256', $packed) !== (string) $row->checksum) {
            return null;
        }
        $value = json_decode((string) gzuncompress($packed), true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($value) || !array_key_exists(0, $value)) {
            return null;
        }

        $revived = self::revive($value);

        return array_key_exists(0, $revived) ? [$revived[0]] : null;
    }

    /**
     * An entry's value from what was read: the lab's own aggregates made again where one was written (their marker),
     * everything else as it is. Nothing but the classes listed here is ever made.
     *
     * @param mixed[] $value What was read.
     * @return mixed[]
     */
    protected static function revive(array $value): array {
        foreach ($value as $key => $part) {
            if (!is_array($part)) {
                continue;
            }
            $class = self::CLASSES[$part['@aggregate'] ?? ''] ?? null;
            $value[$key] = $class !== null ? $class::from_stored((array) $part['state']) : self::revive($part);
        }

        return $value;
    }

    /**
     * Compute an entry and, in a background build, store it: one builder at a time, and only what was read at a
     * revision still in force.
     *
     * @param string $key The key.
     * @param int $experimentid The experiment.
     * @param int $runid The run, or 0.
     * @param string $name What it is.
     * @param string $token The token before the build.
     * @param callable $build Computes it.
     * @param callable $now The token now, read again.
     * @return mixed
     */
    protected static function build(
        string $key,
        int $experimentid,
        int $runid,
        string $name,
        string $token,
        callable $build,
        callable $now
    ): mixed {
        if (!self::$building) {
            return $build();
        }
        // Somebody else building the same is waited for, and what that one stored is taken (one computation for all).
        $lock = self::lock($key, self::$wait ?? self::WAIT);
        if ($lock === null) {
            // Still at it after all that time: not computed a second time beside it (#199 AK04). Who asked is told that the
            // figures are on their way, and asks again.
            $stored = self::read([$key], $token)[$key] ?? null;
            if ($stored !== null) {
                return $stored[0];
            }
            throw new snapshot_pending(0, true);
        }
        try {
            // Built while this one waited.
            $stored = self::read([$key], $token)[$key] ?? null;
            if ($stored !== null) {
                return $stored[0];
            }
            $start = microtime(true);
            $value = $build();
            if ($now() === $token) {
                self::write($key, $experimentid, $runid, $name, $token, $value, (int) round((microtime(true) - $start) * 1000));
            }

            return $value;
        } finally {
            $lock->release();
        }
    }

    /**
     * Store an entry in place of an older one of its key.
     *
     * @param string $key The key.
     * @param int $experimentid The experiment.
     * @param int $runid The run, or 0.
     * @param string $name What it is.
     * @param string $token The token it was read at.
     * @param mixed $value The value.
     * @param int $buildms What it took.
     * @param int $entries For the head of a run's blocks: how many there are.
     * @param bool $spoken Whether it holds text.
     * @return bool Whether it was stored (not when it is larger than an entry may be).
     */
    protected static function write(
        string $key,
        int $experimentid,
        int $runid,
        string $name,
        string $token,
        mixed $value,
        int $buildms,
        int $entries = 0,
        bool $spoken = true
    ): bool {
        global $DB;

        // As JSON, floats exact and told from integers. What JSON cannot say (a NAN, foreign bytes) is not stored.
        $json = json_encode([$value], JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return false;
        }
        $packed = (string) gzcompress($json, 6);
        $payload = base64_encode($packed);
        if (strlen($payload) > self::MAXENTRY) {
            return false;
        }
        $now = time();
        $row = (object) ['entrykey' => $key, 'experimentid' => $experimentid, 'runid' => $runid, 'name' => $name,
            'revision' => self::stamp($token, $spoken), 'checksum' => hash('sha256', $packed), 'bytes' => strlen($payload),
            'buildms' => $buildms, 'entries' => $entries, 'payload' => $payload, 'timecreated' => $now, 'timeused' => $now];
        // The builder holds the entry's lock: found is found, and the unique key stands behind it.
        $id = $DB->get_field('local_catquizlab_snapshot', 'id', ['entrykey' => $key]);
        if ($id !== false) {
            $row->id = (int) $id;
            $DB->update_record('local_catquizlab_snapshot', $row);
        } else {
            $DB->insert_record('local_catquizlab_snapshot', $row);
        }
        self::$figures['stored']++;

        return true;
    }

    /**
     * The lock of an entry's build, or null when somebody holds it.
     *
     * @param string $name What is built.
     * @param int $wait Seconds to wait for it.
     * @return \core\lock\lock|null
     */
    protected static function lock(string $name, int $wait = 0): ?\core\lock\lock {
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_snapshot')->get_lock($name, $wait);

        return $lock === false ? null : $lock;
    }

    /**
     * Take out what no page can use any more, and what is above the size allowed, the longest unused first.
     *
     * @param int|null $maxbytes The size allowed; null: the setting.
     * @return array{stale: int, evicted: int, bytes: int}
     */
    public static function clean(?int $maxbytes = null): array {
        global $DB;

        $maxbytes ??= ((int) get_config('local_catquizlab', 'snapshot_maxmb') ?: self::MAXTOTAL >> 20) << 20;
        // Of runs and experiments that are gone, and views nobody asked for in 30 days.
        $gone = $DB->get_fieldset_sql(
            "SELECT s.id FROM {local_catquizlab_snapshot} s
          LEFT JOIN {local_catquizlab_run} r ON r.id = s.runid
          LEFT JOIN {local_catquizlab_experiment} e ON e.id = s.experimentid
              WHERE (s.runid > 0 AND r.id IS NULL) OR (s.experimentid > 0 AND e.id IS NULL) OR s.timeused < :old",
            ['old' => time() - 30 * DAYSECS]
        );
        foreach (array_chunk($gone, 500) as $chunk) {
            $DB->delete_records_list('local_catquizlab_snapshot', 'id', $chunk);
        }
        $bytes = (int) $DB->get_field_sql('SELECT SUM(bytes) FROM {local_catquizlab_snapshot}');
        $evicted = 0;
        if ($bytes > $maxbytes) {
            $rows = $DB->get_records('local_catquizlab_snapshot', null, 'timeused ASC, id ASC', 'id, bytes');
            foreach ($rows as $row) {
                if ($bytes <= $maxbytes) {
                    break;
                }
                $DB->delete_records('local_catquizlab_snapshot', ['id' => $row->id]);
                $bytes -= (int) $row->bytes;
                $evicted++;
            }
        }

        return ['stale' => count($gone), 'evicted' => $evicted, 'bytes' => $bytes];
    }

    /**
     * Drop the entries of an experiment or of a run.
     *
     * @param int $experimentid The experiment, or 0.
     * @param int $runid The run, or 0.
     * @return void
     */
    public static function drop(int $experimentid = 0, int $runid = 0): void {
        global $DB;

        if ($runid > 0) {
            $DB->delete_records('local_catquizlab_snapshot', ['runid' => $runid]);
        }
        if ($experimentid > 0) {
            $DB->delete_records('local_catquizlab_snapshot', ['experimentid' => $experimentid]);
        }
    }

    /**
     * Note that the entries of an experiment are in use (by the page's own POST, never by a page view).
     *
     * @param int $experimentid The experiment.
     * @return void
     */
    public static function touch(int $experimentid): void {
        global $DB;

        // What its CLASSIC reference rests on is kept with the source, and used here.
        [$insql, $params] = $DB->get_in_or_equal(array_filter([$experimentid,
            (int) (classic_reference::active($experimentid)->sourceexperimentid ?? 0)]), SQL_PARAMS_NAMED, 'ex');
        $DB->set_field_select(
            'local_catquizlab_snapshot',
            'timeused',
            time(),
            "experimentid $insql AND timeused < :day",
            $params + ['day' => time() - DAYSECS]
        );
    }
}
