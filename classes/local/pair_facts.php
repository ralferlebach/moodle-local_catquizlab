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
 * What a comparison with a CLASSIC reference needs to know of each run by itself (#198, #199 AK02/AK04).
 *
 * Whether two runs pair is decided from facts of the one and facts of the other: the pool, the scales and the people of
 * a run, the engine its executions recorded, its sittings checked answer by answer against the oracle. None of them
 * depends on the other side. So they are read for all runs of an experiment together — a fixed number of queries,
 * whatever the number of runs — and kept once per run: a source finished long ago is not read again for every view of a
 * target that still plays, and of the target only the runs that changed are.
 *
 * What is kept is derived: fingerprints, counts, verdicts, the scale results of a sitting. No answer and no trace is
 * copied; which item a sitting answered how stays where it was stored.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pair_facts {
    /** @var int Items and people held at once while the facts of several runs are computed. */
    protected const ROWS = 20000;

    /** @var int Runs whose sittings are taken in hand together. */
    public const RUNS = 20;

    /**
     * Figures of what a setup wrote for each run — its items, its scales, its people —, added up in the database: rows
     * nothing in the lab changes afterwards. Another number, another newest row or another sum is another content.
     *
     * A net below the runs' counters, not a proof: a change by SQL that keeps every one of these figures is not seen.
     * The lab has no such way; every way it has raises the counter (run_revision) or ends in another newest row.
     *
     * @param int[] $runids The runs.
     * @return array<int, mixed[]> Run => its figures.
     */
    public static function marks(array $runids): array {
        global $DB;

        $figures = [
            'item' => 'MIN(contentfp) AS a, MAX(contentfp) AS b, MIN(fingerprint) AS c, MAX(fingerprint) AS d',
            'scalemap' => 'SUM(catscaleid) AS a, MIN(nodekey) AS b, MAX(nodekey) AS c',
            'person' => 'SUM(abilityglobal) AS a, SUM(' . $DB->sql_length('profilejson') . ') AS b,'
                . ' MIN(stratum) AS c, MAX(stratum) AS d',
        ];
        $out = array_fill_keys($runids, []);
        foreach (array_chunk($runids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            foreach ($figures as $table => $sql) {
                $rows = $DB->get_records_sql(
                    "SELECT runid, COUNT(1) AS n, MAX(id) AS last, $sql
                       FROM {local_catquizlab_$table} WHERE runid $insql GROUP BY runid",
                    $params
                );
                foreach ($rows as $row) {
                    $out[(int) $row->runid][$table] = (array) $row;
                }
            }
        }

        return $out;
    }

    /**
     * The runs in groups whose items and people fit into memory together.
     *
     * @param int[] $runids The runs.
     * @param mixed[][] $marks marks() of them.
     * @return array<int[]>
     */
    protected static function groups(array $runids, array $marks): array {
        $out = [];
        $rows = 0;
        foreach ($runids as $runid) {
            $own = (int) ($marks[$runid]['item']['n'] ?? 0) + (int) ($marks[$runid]['person']['n'] ?? 0);
            if ($out === [] || $rows + $own > self::ROWS) {
                $out[] = [];
                $rows = 0;
            }
            $out[count($out) - 1][] = $runid;
            $rows += $own;
        }

        return $out;
    }

    /**
     * The scientific identity of each run as it was set up: its pool, its scales, its people. The same while it plays.
     *
     * @param int[] $experiments Run => its experiment.
     * @return array<int, array{pool: string|null, print: string, poolproblems: string[], scales: string[]|null,
     *     people: array<string, string[]>, n: int}> By run. pool: the fingerprint over every item's key, content and
     *     realisation, null without canonical keys; poolproblems: what makes it no pool to compare; people: twin => the
     *     fingerprints of the profiles that carry its id.
     */
    public static function identities(array $experiments): array {
        $marks = self::marks(array_keys($experiments));

        return result_snapshots::facts(
            'identity',
            static fn(array $runids): array => array_map(
                static fn(array $mark): string => hash('sha256', (string) json_encode($mark)),
                self::marks($runids)
            ),
            static function (array $runids) use ($marks): array {
                $out = [];
                foreach (self::groups($runids, $marks) as $group) {
                    $out += self::identities_of($group, $marks);
                }

                return $out;
            },
            $experiments
        );
    }

    /**
     * The identities of a group of runs, computed.
     *
     * @param int[] $runids The runs.
     * @param mixed[][] $marks marks() of them.
     * @return array<int, array<mixed>>
     */
    protected static function identities_of(array $runids, array $marks): array {
        global $DB;

        $items = item_identity::for_runs($runids);
        $scales = self::scale_keys($runids);
        $people = array_fill_keys($runids, []);
        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'run');
        $rows = $DB->get_recordset_select(
            'local_catquizlab_person',
            "runid $insql",
            $params,
            'runid ASC, id ASC',
            'id, runid, twinid, stratum, severity, profilejson'
        );
        foreach ($rows as $row) {
            $twin = (string) ($row->twinid ?? '');
            if ($twin === '') {
                continue;
            }
            $profile = json_decode((string) $row->profilejson, true);
            $people[(int) $row->runid][$twin][] = is_array($profile) && $profile !== []
                ? hash('sha256', json_encode([classic_reference::canonical($profile), (string) $row->stratum,
                    (string) $row->severity], JSON_THROW_ON_ERROR))
                : '';
        }
        $rows->close();
        $out = [];
        foreach ($runids as $runid) {
            // The pool, item by item: canonical key, true parameters (content) and the realised item (fingerprint). A key
            // twice, or an item without its fingerprints, is no pool to compare: said, never the last one standing.
            $problems = [];
            $pool = self::pool($items[$runid] ?? [], $problems);
            $prints = [];
            foreach ($items[$runid] ?? [] as $row) {
                $prints[(string) $row['itemkey']] = (string) $row['fingerprint'];
            }
            $out[$runid] = [
                'pool' => $pool === [] || isset($pool['']) ? null : hash('sha256', (string) json_encode($pool)),
                'print' => item_identity::pool_fingerprint($prints), 'poolproblems' => $problems,
                'scales' => $scales[$runid], 'people' => $people[$runid], 'n' => (int) ($marks[$runid]['person']['n'] ?? 0)];
        }

        return $out;
    }

    /**
     * A pool as it is compared: item key => content and realisation, sorted.
     *
     * @param mixed[][] $items The items of a run (item_identity::for_runs()).
     * @param string[] $problems What makes it no pool to compare, added to.
     * @return array<string, string>
     */
    public static function pool(array $items, array &$problems = []): array {
        $out = [];
        foreach ($items as $row) {
            $key = (string) $row['itemkey'];
            if (array_key_exists($key, $out)) {
                $problems[] = 'pool-item-key-twice:' . $key;
            }
            if ((string) $row['contentfp'] === '' || (string) $row['fingerprint'] === '') {
                $problems[] = 'pool-item-without-fingerprint:' . $key;
            }
            $out[$key] = (string) $row['contentfp'] . '/' . (string) $row['fingerprint'];
        }
        ksort($out);

        return $out;
    }

    /**
     * The canonical subscale keys of runs, null where two engine scales share one or a map is missing.
     *
     * @param int[] $runids The runs.
     * @return array<int, string[]|null>
     */
    protected static function scale_keys(array $runids): array {
        global $DB;

        $keys = $engine = array_fill_keys($runids, []);
        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'run');
        $rows = $DB->get_recordset_select(
            'local_catquizlab_scalemap',
            "runid $insql AND level = :level",
            $params + ['level' => scale_provisioner::LEVEL_SUBSCALE],
            '',
            'id, runid, catscaleid, categoryindex, subscaleindex'
        );
        foreach ($rows as $row) {
            $keys[(int) $row->runid][] = (int) $row->categoryindex . ':' . (int) $row->subscaleindex;
            $engine[(int) $row->runid][] = (int) $row->catscaleid;
        }
        $rows->close();
        $out = [];
        foreach ($runids as $runid) {
            // One to one both ways: a canonical key twice, or one engine scale behind two keys, is no structure.
            $one = $keys[$runid] !== [] && count($keys[$runid]) === count(array_unique($keys[$runid]))
                && count($engine[$runid]) === count(array_unique($engine[$runid]));
            sort($keys[$runid]);
            $out[$runid] = $one ? $keys[$runid] : null;
        }

        return $out;
    }

    /**
     * What the history of each run recorded of its engine (engine_use::recorded()): of a run that has ended, read once.
     *
     * @param int[] $experiments Run => its experiment.
     * @return array<int, array{stamps: string[], first: int, last: int, unstamped: int}>
     */
    public static function engines(array $experiments): array {
        return result_snapshots::facts(
            'engine',
            [result_snapshots::class, 'run_tokens'],
            [engine_use::class, 'recorded'],
            $experiments
        );
    }

    /**
     * What the database says of the sittings of runs apart from their traces: how many each twin has — every one not
     * failed or cancelled, those are no result that could compete with another —, the engine attempt of each, and which
     * engine attempts more than one lab sitting names.
     *
     * @param int[] $runids The runs.
     * @return array<int, array{twins: array<string, int>, engine: array<int, int>, shared: array<int, bool>}>
     */
    public static function sittings(array $runids): array {
        global $DB;

        [$twins, $engine, $shared] = [[], [], []];
        foreach (array_chunk($runids, self::RUNS) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $rows = $DB->get_recordset_sql(
                "SELECT a.id, a.runid, a.engineattemptid, a.status, p.twinid
                   FROM {local_catquizlab_attempt} a
              LEFT JOIN {local_catquizlab_person} p ON p.id = a.personid
                  WHERE a.runid $insql
               ORDER BY a.id",
                $params
            );
            foreach ($rows as $row) {
                $runid = (int) $row->runid;
                $engine[$runid][(int) $row->id] = (int) $row->engineattemptid;
                $none = [attempt_scheduler::STATUS_FAILED, attempt_scheduler::STATUS_CANCELLED];
                if ($row->twinid !== null && !in_array((int) $row->status, $none, true)) {
                    $twins[$runid][(string) $row->twinid] = ($twins[$runid][(string) $row->twinid] ?? 0) + 1;
                }
            }
            $rows->close();
            // Of the engine attempts these sittings name, those that more than one sitting names, of whatever run. Grouped and
            // not joined to itself: the column has no index, and a join went through the table once for every sitting.
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $twice = $DB->get_fieldset_sql(
                "SELECT engineattemptid
                   FROM {local_catquizlab_attempt}
                  WHERE engineattemptid IN (SELECT engineattemptid FROM {local_catquizlab_attempt}
                                             WHERE runid $insql AND engineattemptid > 0)
               GROUP BY engineattemptid
                 HAVING COUNT(1) > 1",
                $params
            );
            $twice = array_map('intval', $twice);
            foreach ($chunk as $runid) {
                $shared[$runid] = array_fill_keys(array_intersect($engine[$runid] ?? [], $twice), true);
            }
        }
        $out = [];
        foreach ($runids as $runid) {
            $out[$runid] = ['twins' => $twins[$runid] ?? [], 'engine' => $engine[$runid] ?? [], 'shared' => $shared[$runid]];
        }

        return $out;
    }

    /**
     * The sittings of runs as the comparison of the modes takes them (mode_detection::sitting()), each with what keeps it
     * out of a pair with a reference on its own account: every answer checked against the oracle's draw.
     *
     * @param results_query $query A query over every validity whose selection holds the runs.
     * @param int[] $experiments Run => its experiment, in the order wanted.
     * @param string $side "source" for the sittings of a reference, "target" for those compared with one, "" where no
     *     reference is assigned and no answer is to be checked.
     * @param string $rule The validity rule.
     * @param float $threshold The threshold in logits.
     * @return array<int, array{sittings: array<array<mixed>>, twins: array<string, int>, seen: array<string, int>}> By run:
     *     the sittings in their order, each with "own" — the reason, or null —; how many sittings each twin has in the
     *     database, and how many of them could be observed.
     */
    public static function mode_sittings(
        results_query $query,
        array $experiments,
        string $side,
        string $rule,
        float $threshold
    ): array {
        $kept = result_snapshots::facts(
            "modes|$side|$rule|$threshold",
            [result_snapshots::class, 'run_tokens'],
            static fn(array $runids): array => self::mode_sittings_of($query, $runids, $side, $rule, $threshold),
            $experiments
        );
        foreach ($kept as &$run) {
            foreach ($run['sittings'] as &$sitting) {
                $sitting['scales'] = (string) base64_decode((string) $sitting['scales'], true);
            }
        }

        return $kept;
    }

    /**
     * The sittings of some runs, computed; their packed scale results as text.
     *
     * @param results_query $query The query.
     * @param int[] $runids The runs.
     * @param string $side See mode_sittings().
     * @param string $rule The validity rule.
     * @param float $threshold The threshold in logits.
     * @return array<int, array{sittings: array<array<mixed>>, twins: array<string, int>, seen: array<string, int>}>
     */
    protected static function mode_sittings_of(
        results_query $query,
        array $runids,
        string $side,
        string $rule,
        float $threshold
    ): array {
        [$sittings, $twins, $seen] = [[], [], []];
        $maps = $query->scale_maps();
        foreach (array_chunk($runids, self::RUNS) as $chunk) {
            $facts = $side === '' ? [] : self::sittings($chunk);
            foreach ($facts as $runid => $of) {
                $twins[$runid] = $of['twins'];
            }
            results_export::pairings_ahead($side === '' ? [] : $chunk);
            // Whole traces where the answers are checked: what each item was answered is in them, and in no digest.
            $pass = (clone $query)->only_runs($chunk)->whole_traces($side !== '');
            foreach ($pass->each_observation() as $observation) {
                $runid = (int) $observation['runid'];
                $twin = (string) ($observation['twinid'] ?? '');
                $seen[$runid][$twin] = ($seen[$runid][$twin] ?? 0) + 1;
                $map = $maps[$runid] ?? [];
                if (
                    mode_detection::role((string) $observation['strategy']) === null
                    || $side !== 'source' && $map === []
                ) {
                    continue;
                }
                $detail = $observation + results_query::detail($observation, $side !== '');
                $sitting = mode_detection::sitting($detail, $map, $rule, $threshold);
                if ($sitting === null) {
                    continue;
                }
                $sitting['scales'] = base64_encode($sitting['scales']);
                $sitting['replication'] = (int) ($observation['replication'] ?? 0);
                $sitting['why'] = (string) ($observation['validityreason'] ?? '');
                $sitting['own'] = $side === 'source' ? classic_reference::source_problem($sitting, $detail, $facts[$runid])
                    : ($side === 'target' && in_array($sitting['role'], mode_detection::TARGETS, true)
                        ? classic_reference::target_problem($sitting, $detail, $facts[$runid]) : null);
                $sittings[$runid][] = $sitting;
            }
        }
        $out = [];
        foreach ($runids as $runid) {
            $out[$runid] = ['sittings' => $sittings[$runid] ?? [], 'twins' => $twins[$runid] ?? [],
                'seen' => $seen[$runid] ?? []];
        }

        return $out;
    }
}
