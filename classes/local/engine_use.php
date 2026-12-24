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
     * @return string version/version/version/commit, "-" for what is not there.
     */
    public static function now(): string {
        if (self::$now === null) {
            $parts = array_map(static fn(string $component): string =>
                (string) get_config($component, 'version') ?: '-', self::COMPONENTS);
            $parts[] = manifest::engine_commit() ?? '-';
            self::$now = implode('/', $parts);
        }

        return self::$now;
    }

    /**
     * The engine each run was played under, and what is not proven about it.
     *
     * @param \stdClass[] $runs Run records (id, timecreated, manifestjson).
     * @return array<int, array{plugins: array<string, string|null>, commit: string|null|false, problems: string[]}>
     *     commit: false where the history does not say it, and the manifest's stands.
     */
    public static function of_runs(array $runs): array {
        global $DB;

        $out = [];
        foreach ($runs as $run) {
            $runid = (int) $run->id;
            [$stamped, $params] = $DB->get_in_or_equal(self::STAMPED, SQL_PARAMS_NAMED, 'st');
            [$played, $playedparams] = $DB->get_in_or_equal(self::PLAYED, SQL_PARAMS_NAMED, 'pl');
            $stamps = $DB->get_fieldset_sql(
                "SELECT DISTINCT engine FROM {local_catquizlab_attemptlog}
                  WHERE runid = :run AND outcome $stamped AND engine IS NOT NULL",
                $params + ['run' => $runid]
            );
            $time = $DB->get_record_sql(
                "SELECT MIN(timecreated) AS first, MAX(timecreated) AS last,
                        SUM(CASE WHEN outcome = :started AND engine IS NULL THEN 1 ELSE 0 END) AS unstamped
                   FROM {local_catquizlab_attemptlog} WHERE runid = :run AND outcome $played",
                $playedparams + ['run' => $runid, 'started' => attempt_history::STARTED],
                // An aggregate without GROUP BY: always one row.
                MUST_EXIST
            );
            $from = (int) ($time->first ?? 0);
            $until = (int) ($time->last ?? 0);
            if ($from === 0) {
                // No history at all: some time between the setup and the last change of a sitting.
                $from = (int) $run->timecreated;
                $until = max($from, (int) $DB->get_field_sql(
                    'SELECT MAX(timemodified) FROM {local_catquizlab_attempt} WHERE runid = :run',
                    ['run' => $runid]
                ));
            }
            $out[$runid] = self::evidence(
                array_map(static fn(string $s): array => array_pad(explode('/', $s), 4, '-'), $stamps),
                $stamps === [] || (int) ($time->unstamped ?? 0) > 0,
                (int) $run->timecreated,
                $from,
                $until,
                (array) (json_decode((string) $run->manifestjson, true)['plugins'] ?? [])
            );
        }

        return $out;
    }

    /**
     * What stamps and upgrade log say together of one run.
     *
     * @param string[][] $stamps The engines written into the history, each once, in their parts.
     * @param bool $log Whether executions without a stamp are to be proven by the upgrade log.
     * @param int $made When the run was set up.
     * @param int $from When its first execution began.
     * @param int $until When its last one ended.
     * @param mixed[] $manifest The versions its manifest names.
     * @return array{plugins: array<string, string|null>, commit: string|null|false, problems: string[]}
     */
    protected static function evidence(
        array $stamps,
        bool $log,
        int $made,
        int $from,
        int $until,
        array $manifest
    ): array {
        $out = ['plugins' => [], 'commit' => false, 'problems' => []];
        foreach (self::COMPONENTS as $i => $component) {
            $versions = array_column($stamps, $i);
            $history = self::installed($component, $from, $until);
            if ($log) {
                $versions[] = $history['version'] ?? '-';
                // Unchanged from the setup to the end, and yet the manifest names another one or none: a run of another
                // site, or a log that is not this site's. Neither is believed over the other.
                if (
                    array_key_exists($component, $manifest) && (string) $manifest[$component] !== (string) $history['version']
                    && !self::installed($component, $made, $until)['changed']
                ) {
                    $versions[] = '-';
                }
            }
            $versions = array_values(array_unique($versions));
            $changed = $history['changed'] || count(array_diff($versions, ['-'])) > 1;
            $out['plugins'][$component] = $changed || count($versions) !== 1 || $versions[0] === '-' ? null : $versions[0];
            if ($out['plugins'][$component] === null) {
                $out['problems'][] = ($changed ? 'engine-changed-while-played:' : 'engine-version-unproven:') . $component;
            }
        }
        $commits = array_values(array_unique(array_column($stamps, 3)));
        if (count($commits) > 1) {
            $out['problems'][] = 'engine-changed-while-played:commit';
        } else if ($commits !== [] && !$log) {
            $out['commit'] = $commits[0] === '-' ? null : $commits[0];
        }

        return $out;
    }

    /**
     * What Moodle's upgrade log says of a component over a time: the version that stood at its beginning, and whether
     * anything of it was changed from then to the end (a second shared with a change counts as changed).
     *
     * @param string $component The component.
     * @param int $from The beginning.
     * @param int $until The end.
     * @return array{version: string|null, changed: bool} version null where the log proves none.
     */
    protected static function installed(string $component, int $from, int $until): array {
        global $DB;

        $out = ['version' => null, 'changed' => false];
        $rows = $from <= 0 ? [] : $DB->get_records_select(
            'upgrade_log',
            'plugin = :plugin AND timemodified <= :until',
            ['plugin' => $component, 'until' => $until],
            'id ASC',
            'id, targetversion, info, timemodified'
        );
        foreach ($rows as $row) {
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
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal(self::COMPONENTS, SQL_PARAMS_NAMED, 'c');

        return hash('sha256', (string) json_encode($DB->get_records_select(
            'upgrade_log',
            'plugin ' . $insql,
            $params,
            'id ASC',
            'id, plugin, targetversion, info, timemodified'
        )));
    }
}
