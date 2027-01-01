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
 * Under which engine a run was really played (#198 AK02).
 *
 * A run's manifest names the versions installed when the run was set up. Its sittings are played later, and an update of
 * the engine may lie between: set up under A, played under B, and the manifest still says A. So every execution writes
 * the engine it begins under into the sitting's history, at its claim and again when it is bound to its engine attempt,
 * a resumed one included. For executions of before that, Moodle's upgrade log proves the version over the time they were
 * played — from the first claim to the last end, not to when the sittings were made. What neither proves is unknown, and
 * a run played under two engines has no one version. Nothing is written back into a manifest, nothing is guessed.
 *
 * The commit is told apart in three (re-audit 2026122400): recorded with the executions; none, because the engine was
 * installed without git; and not known. The upgrade log speaks of versions, never of commits, and the commit in a
 * manifest is that of the setup: an engine that is a checkout moves to another commit without either of them saying so.
 * The setup's commit is kept as what it is, a note on the setup, and stands for no execution.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class engine_use {
    /** @var string[] The components whose version decides what an engine answers. */
    public const COMPONENTS = ['local_catquiz', 'mod_adaptivequiz', 'adaptivequizcatmodel_catquiz'];

    /** @var string[] The history rows an engine is written into: an execution begins, or goes on. */
    public const STAMPED = [attempt_history::STARTED, attempt_history::BOUND];

    /** @var string[] The history rows that say when an execution was at work: its beginning and its ends. */
    protected const PLAYED = [attempt_history::STARTED, attempt_history::BOUND, attempt_history::COLLECTED,
        attempt_history::TRACE_PENDING, attempt_history::FAILED, attempt_history::REQUEUED, attempt_history::ABANDONED,
        attempt_history::CANCELLED, attempt_history::INTERRUPTED, attempt_history::RECOVERED];

    /** @var string In place of a version that is not there, or of the commit of an engine installed without git. */
    public const NONE = '-';

    /** @var string In place of a commit that is not known. */
    public const UNKNOWN = '?';

    /** @var string|null The engine of now, once per request. */
    protected static ?string $now = null;

    /**
     * Forget the engine of now (tests, and an upgrade within one process).
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$now = null;
    }

    /**
     * The engine of now as the history keeps it: the components' versions and, where it is a git checkout, the commit.
     *
     * @return string version/version/version/commit; "-" for what is not there, "?" for a commit that cannot be read.
     */
    public static function now(): string {
        if (self::$now === null) {
            $parts = array_map(static fn(string $component): string =>
                (string) get_config($component, 'version') ?: '-', self::COMPONENTS);
            $commit = manifest::engine_checkout();
            $parts[] = $commit === false ? self::UNKNOWN : ($commit ?? self::NONE);
            self::$now = implode('/', $parts);
        }

        return self::$now;
    }

    /**
     * What the history holds of the engines of runs, and when their executions were at work: two queries for all of them.
     *
     * @param int[] $runids The runs.
     * @return array<int, array{stamps: string[], first: int, last: int, unstamped: int}> By run; first 0 without a history.
     */
    public static function recorded(array $runids): array {
        global $DB;

        $out = array_fill_keys($runids, ['stamps' => [], 'first' => 0, 'last' => 0, 'unstamped' => 0]);
        foreach (array_chunk($runids, 500) as $chunk) {
            [$inruns, $runparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            [$stamped, $params] = $DB->get_in_or_equal(self::STAMPED, SQL_PARAMS_NAMED, 'st');
            $rows = $DB->get_recordset_sql(
                "SELECT DISTINCT runid, engine FROM {local_catquizlab_attemptlog}
                  WHERE runid $inruns AND outcome $stamped AND engine IS NOT NULL
               ORDER BY runid, engine",
                $runparams + $params
            );
            $stamps = [];
            foreach ($rows as $row) {
                $stamps[(int) $row->runid][] = (string) $row->engine;
            }
            $rows->close();
            [$played, $params] = $DB->get_in_or_equal(self::PLAYED, SQL_PARAMS_NAMED, 'pl');
            $rows = $DB->get_records_sql(
                "SELECT runid, MIN(timecreated) AS first, MAX(timecreated) AS last,
                        SUM(CASE WHEN outcome = :started AND engine IS NULL THEN 1 ELSE 0 END) AS unstamped
                   FROM {local_catquizlab_attemptlog} WHERE runid $inruns AND outcome $played
               GROUP BY runid",
                $runparams + $params + ['started' => attempt_history::STARTED]
            );
            foreach ($rows as $row) {
                // A stamp is written at an execution's start, which is one of these: no stamp is without its times.
                $out[(int) $row->runid] = ['stamps' => $stamps[(int) $row->runid] ?? [], 'first' => (int) $row->first,
                    'last' => (int) $row->last, 'unstamped' => (int) $row->unstamped];
            }
        }

        return $out;
    }

    /**
     * The engine each run was played under, and what is not proven about it.
     *
     * @param \stdClass[] $runs Run records (id, timecreated, manifestjson).
     * @param mixed[][]|null $recorded recorded() of them, where the caller has it.
     * @return array<int, array{plugins: array<string, string|null>, commit: string|null|false, problems: string[],
     *     proof: string, setupcommit: string|null}> By run. commit: null for an engine installed without git, false where
     *     it is not known; proof: what says so — "history", "upgrade-log", or both for a run with executions of either
     *     kind; setupcommit: what the manifest noted at the setup.
     */
    public static function of_runs(array $runs, ?array $recorded = null): array {
        global $DB;

        $byid = [];
        foreach ($runs as $run) {
            $byid[(int) $run->id] = $run;
        }
        $recorded ??= self::recorded(array_keys($byid));
        // No history at all: some time between the setup and the last change of a sitting.
        $silent = array_keys(array_filter(
            array_intersect_key($recorded, $byid),
            static fn(array $r): bool => $r['first'] === 0
        ));
        $touched = [];
        foreach (array_chunk($silent, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $touched += $DB->get_records_sql_menu(
                "SELECT runid, MAX(timemodified) FROM {local_catquizlab_attempt} WHERE runid $insql GROUP BY runid",
                $params
            );
        }
        $log = $byid === [] ? [] : self::upgrades();
        $out = [];
        foreach ($byid as $runid => $run) {
            $r = $recorded[$runid];
            $made = (int) $run->timecreated;
            [$from, $until] = $r['first'] > 0 ? [$r['first'], $r['last']]
                : [$made, max($made, (int) ($touched[$runid] ?? 0))];
            $out[$runid] = self::evidence(
                array_map(static fn(string $s): array => array_pad(explode('/', $s), 4, self::NONE), $r['stamps']),
                $r['stamps'] === [] || $r['unstamped'] > 0,
                [$made, $from, $until],
                json_decode((string) $run->manifestjson, true) ?: [],
                $log
            );
        }

        return $out;
    }

    /**
     * What stamps and upgrade log say together of one run.
     *
     * @param string[][] $stamps The engines written into the history, each once, in their parts.
     * @param bool $unstamped Whether executions without a stamp are to be proven by the upgrade log.
     * @param int[] $times When the run was set up, when its first execution began, when its last one ended.
     * @param mixed[] $manifest Its manifest.
     * @param \stdClass[][] $log upgrades().
     * @return array{plugins: array<string, string|null>, commit: string|null|false, problems: string[], proof: string,
     *     setupcommit: string|null}
     */
    protected static function evidence(array $stamps, bool $unstamped, array $times, array $manifest, array $log): array {
        [$made, $from, $until] = $times;
        $setup = $manifest['engine']['githash'] ?? null;
        $out = ['plugins' => [], 'commit' => false, 'problems' => [],
            'proof' => implode('+', array_filter([$stamps !== [] ? 'history' : '', $unstamped ? 'upgrade-log' : ''])),
            'setupcommit' => is_string($setup) && $setup !== '' ? $setup : null];
        $named = (array) ($manifest['plugins'] ?? []);
        foreach (self::COMPONENTS as $i => $component) {
            $versions = array_column($stamps, $i);
            $history = self::installed($log[$component] ?? [], $from, $until);
            if ($unstamped) {
                $versions[] = $history['version'] ?? self::NONE;
                // Unchanged from the setup to the end, and yet the manifest names another one or none: a run of another
                // site, or a log that is not this site's. Neither is believed over the other.
                if (
                    array_key_exists($component, $named) && (string) $named[$component] !== (string) $history['version']
                    && !self::installed($log[$component] ?? [], $made, $until)['changed']
                ) {
                    $versions[] = self::NONE;
                }
            }
            $versions = array_values(array_unique($versions));
            $changed = $history['changed'] || count(array_diff($versions, [self::NONE])) > 1;
            $out['plugins'][$component] = $changed || count($versions) !== 1 || $versions[0] === self::NONE ? null : $versions[0];
            if ($out['plugins'][$component] === null) {
                $out['problems'][] = ($changed ? 'engine-changed-while-played:' : 'engine-version-unproven:') . $component;
            }
        }
        $commits = array_column($stamps, 3);
        if ($unstamped) {
            // What the upgrade log proves of an execution without a stamp is a version. Its commit is known only where
            // there was none to know: the setup noted an engine without git, and nothing was installed from then on.
            $commits[] = is_array($manifest['engine'] ?? null) && array_key_exists('githash', $manifest['engine'])
                && $setup === null && !self::installed($log[self::COMPONENTS[0]] ?? [], $made, $until)['changed']
                ? self::NONE : self::UNKNOWN;
        }
        $commits = array_values(array_unique($commits));
        if (count(array_diff($commits, [self::UNKNOWN])) > 1) {
            $out['problems'][] = 'engine-changed-while-played:commit';
        } else if (in_array(self::UNKNOWN, $commits, true)) {
            // Where not even the version is proven, that is what is said.
            $out['problems'] = $out['problems'] ?: ['engine-commit-unproven:' . self::COMPONENTS[0]];
        } else {
            $out['commit'] = $commits[0] === self::NONE ? null : $commits[0];
        }

        return $out;
    }

    /**
     * One line of what is proven of a run's engine, in the form the history keeps it.
     *
     * @param mixed[] $use Of of_runs().
     * @return string version/version/version/commit; "-" and "?" as in now(), "?" for a version not proven too.
     */
    public static function line(array $use): string {
        $parts = array_map(static fn(?string $v): string => $v ?? self::UNKNOWN, array_values($use['plugins']));
        $parts[] = $use['commit'] === false ? self::UNKNOWN : ($use['commit'] ?? self::NONE);

        return implode('/', $parts);
    }

    /**
     * Moodle's upgrade log of the engine's components.
     *
     * @return array<string, \stdClass[]> Component => its rows, oldest first.
     */
    protected static function upgrades(): array {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal(self::COMPONENTS, SQL_PARAMS_NAMED, 'c');
        $out = [];
        $rows = $DB->get_records_select(
            'upgrade_log',
            'plugin ' . $insql,
            $params,
            'id ASC',
            'id, plugin, targetversion, info, timemodified'
        );
        foreach ($rows as $row) {
            $out[(string) $row->plugin][] = $row;
        }

        return $out;
    }

    /**
     * What Moodle's upgrade log says of a component over a time: the version that stood at its beginning, and whether
     * anything of it was changed from then to the end (a second shared with a change counts as changed).
     *
     * @param \stdClass[] $rows The component's rows (upgrades()).
     * @param int $from The beginning.
     * @param int $until The end.
     * @return array{version: string|null, changed: bool} version null where the log proves none.
     */
    protected static function installed(array $rows, int $from, int $until): array {
        $out = ['version' => null, 'changed' => false];
        foreach ($from <= 0 ? [] : $rows as $row) {
            if ((int) $row->timemodified > $until) {
                continue;
            }
            if ((int) $row->timemodified >= $from) {
                $out['changed'] = true;
                break;
            }
            // A change begun and not finished before the run proves no version.
            $out['version'] = in_array((string) $row->info, ['Plugin installed', 'Plugin upgraded'], true)
                ? (string) $row->targetversion : null;
        }

        return $out;
    }

    /**
     * What the evidence rests on beside the runs' own history: changed here, a reference is judged again (#199 AK05).
     *
     * @return string
     */
    public static function fingerprint(): string {
        return hash('sha256', (string) json_encode(self::upgrades()));
    }
}
