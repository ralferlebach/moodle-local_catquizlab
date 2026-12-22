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
 * A CLASSIC reference across campaigns, assigned explicitly (#198).
 *
 * The targeted modes of an experiment are compared with the classical test the same digital twin sat under the same
 * conditions (mode_detection). Until now that twin's CLASSIC sitting had to be in the same experiment: the pairing key
 * holds the experiment. A later campaign (Middle, Long) of the same design would have to collect its CLASSIC sittings
 * again, although the answers of a twin to the same items are the same draws (RNG schema 2, common random numbers).
 *
 * Here an operator assigns the CLASSIC sittings of one experiment (the source) as the reference of another (the
 * target), explicitly and revocably. Nothing of either experiment is changed or copied: the source is read. Pairing
 * without an active assignment stays within the experiment, as before. A source sitting pairs only when
 *
 * - its cell is the target cell's in every condition but strategy and budget (the contrasts): tier, model, pool
 *   variant, disturbance strength, person stratum, severity and replication; both runs under RNG schema 2, the same
 *   master seed, the same engine and plugin versions, the same pool item by item (canonical key, content and realised
 *   fingerprint) and the same scale structure (canonical "category:subscale" keys, one to one);
 * - its twin is the target twin: the same twin id, and the same stored ground-truth profile, stratum and severity —
 *   never the twin id alone, nor the master seed, nor the number of people;
 * - it is the only sitting of that twin in the source run, it is valid by the results' own rule, and every answer
 *   it stored is the oracle's draw for that twin and item (results_export::drawn()): an answer that cannot be checked
 *   (schema 1, no ground truth) or differs makes the sitting unpairable, never an answer of its own;
 * - the target sitting answered the items both sittings share with the same scores (the common random numbers held).
 *
 * Anything missing or ambiguous is said, with its reason, per cell, twin and sitting: what is missing can be
 * collected again for exactly those twins (an operator's decision). The pairs exist only in a selection of exactly
 * one target experiment: two campaigns compared with one reference are two contrasts, never a pooled sample in which
 * the same CLASSIC sitting counts twice.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class classic_reference {
    /** @var int An assignment in force. */
    public const ACTIVE = 1;

    /** @var int An assignment taken back (the row stays: who, when, why). */
    public const REVOKED = 0;

    /** @var string The strategy of the reference. */
    public const STRATEGY = 'classic';

    /** @var string[] The conditions a reference cell shares with its target cell: all but strategy and budget. */
    public const CONDITIONS = ['tier', 'model', 'variant', 'strength', 'stratum', 'severity', 'replication'];

    /**
     * @var array<string, array{active: bool, assignment: ?\stdClass, current: bool, problems: string[],
     *     sittings: array<string, array<mixed>>, excluded: array<array<mixed>>, cells: array<string, array<mixed>>,
     *     itemscores: array<string, array<string, float>>}> Per target, rule and threshold, per request: the
     *     reference as checked (sittings()).
     */
    protected static array $cache = [];

    /**
     * The active assignment of a target experiment, or null.
     *
     * @param int $targetid The target experiment.
     * @return \stdClass|null
     */
    public static function active(int $targetid): ?\stdClass {
        global $DB;

        $rows = $DB->get_records(
            'local_catquizlab_classicref',
            ['targetexperimentid' => $targetid, 'status' => self::ACTIVE],
            'id ASC'
        );
        if (count($rows) > 1) {
            // Never more than one (assign() refuses a second): two would be no reference, but a choice.
            throw new \coding_exception('classic_reference: experiment ' . $targetid . ' has ' . count($rows)
                . ' active references');
        }

        return $rows ? reset($rows) : null;
    }

    /**
     * Every assignment of a target, the revoked ones included, newest first.
     *
     * @param int $targetid The target experiment.
     * @return \stdClass[]
     */
    public static function history(int $targetid): array {
        global $DB;

        return array_values($DB->get_records('local_catquizlab_classicref', ['targetexperimentid' => $targetid], 'id DESC'));
    }

    /**
     * The targets an experiment is the active reference of.
     *
     * @param int $sourceid The source experiment.
     * @return int[] Target experiment ids.
     */
    public static function targets_of(int $sourceid): array {
        global $DB;

        return array_map('intval', $DB->get_fieldset_select(
            'local_catquizlab_classicref',
            'targetexperimentid',
            'sourceexperimentid = :source AND status = :active',
            ['source' => $sourceid, 'active' => self::ACTIVE]
        ));
    }

    /**
     * Forget what this request checked (tests, and after an assignment or a revocation).
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$cache = [];
    }

    /**
     * The condition signature of a run: what its reference must share.
     *
     * @param mixed[] $run A run row of results_query::runs().
     * @return string
     */
    public static function condition_of(array $run): string {
        $parts = [];
        foreach (self::CONDITIONS as $field) {
            $value = $run[$field] ?? '';
            $parts[] = $field . '=' . (is_array($value) ? json_encode($value) : (string) $value);
        }

        return implode('|', $parts);
    }

    /**
     * Whether the source can be the target's CLASSIC reference, cell by cell and twin by twin.
     *
     * @param int $targetid The target experiment.
     * @param int $sourceid The source experiment.
     * @return array{ok: bool, problems: string[], cells: array<string, array<mixed>>, hash: string}
     */
    public static function compatibility(int $targetid, int $sourceid): array {
        global $DB;

        $problems = [];
        $out = ['ok' => false, 'problems' => &$problems, 'cells' => [], 'hash' => ''];
        if ($targetid <= 0 || $sourceid <= 0) {
            $problems[] = 'no-experiment';
            return $out;
        }
        if ($targetid === $sourceid) {
            $problems[] = 'same-experiment';
            return $out;
        }
        foreach (['target' => $targetid, 'source' => $sourceid] as $side => $id) {
            $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $id], 'id, timedeleting');
            if (!$experiment) {
                $problems[] = $side . '-missing';
            } else if ((int) $experiment->timedeleting > 0) {
                $problems[] = $side . '-deleting';
            }
        }
        if ($problems !== []) {
            return $out;
        }

        $sourceruns = (new results_query(['experimentid' => $sourceid]))->runs();
        $targetruns = (new results_query(['experimentid' => $targetid]))->runs();
        $references = [];
        foreach ($sourceruns as $run) {
            if ((string) $run['strategy'] === self::STRATEGY) {
                $references[self::condition_of($run)][] = $run;
            }
        }
        if ($references === []) {
            $problems[] = 'source-without-classic';
            return $out;
        }
        $cells = [];
        foreach ($targetruns as $run) {
            if ((string) $run['strategy'] === self::STRATEGY) {
                // The target's own classical runs stay its own: they pair within the experiment as before.
                continue;
            }
            $cells[self::condition_of($run)][] = $run;
        }
        if ($cells === []) {
            $problems[] = 'target-without-targeted-runs';
            return $out;
        }

        $identity = [];
        foreach ($cells as $condition => $runs) {
            $cell = ['condition' => $condition, 'source' => null, 'targets' => array_map(
                static fn(array $r): int => (int) $r['id'],
                $runs
            ), 'ok' => false, 'problems' => [], 'twins' => ['compatible' => [], 'missing' => [], 'differs' => []]];
            $candidates = $references[$condition] ?? [];
            if ($candidates === []) {
                $cell['problems'][] = 'no-classic-run-for-condition';
            } else if (count($candidates) > 1) {
                // Two classical runs of one condition: which one is the reference would be a guess.
                $cell['problems'][] = 'ambiguous-classic-runs:' . implode(',', array_map(
                    static fn(array $r): int => (int) $r['id'],
                    $candidates
                ));
            } else {
                $source = $candidates[0];
                $cell['source'] = (int) $source['id'];
                foreach ($runs as $target) {
                    foreach (self::compare_runs($source, $target) as $problem) {
                        $cell['problems'][] = 'run ' . (int) $target['id'] . ': ' . $problem;
                    }
                    $twins = self::compare_twins((int) $source['id'], (int) $target['id']);
                    foreach ($twins as $key => $list) {
                        $cell['twins'][$key] = array_values(array_unique(array_merge($cell['twins'][$key], $list)));
                    }
                }
                sort($cell['twins']['compatible']);
                if ($cell['twins']['compatible'] === []) {
                    $cell['problems'][] = 'no-compatible-twin';
                }
                $identity[$condition] = self::identity($source, $runs);
            }
            $cell['ok'] = $cell['problems'] === [];
            $out['cells'][$condition] = $cell;
        }
        ksort($out['cells']);
        ksort($identity);
        $out['ok'] = count(array_filter($out['cells'], static fn(array $c): bool => $c['ok'])) > 0;
        if (!$out['ok']) {
            $problems[] = 'no-compatible-cell';
        }
        $out['hash'] = hash('sha256', json_encode(['source' => $sourceid, 'target' => $targetid, 'cells' => $out['cells'],
            'identity' => $identity], JSON_THROW_ON_ERROR));
        unset($out['problems']);
        $out['problems'] = $problems;

        return $out;
    }

    /**
     * What a source run and a target run of one condition must share, said where they do not.
     *
     * @param mixed[] $source The source's classical run.
     * @param mixed[] $target A target run.
     * @return string[] Problems, none when they share it.
     */
    public static function compare_runs(array $source, array $target): array {
        global $DB;

        $problems = [];
        $records = $DB->get_records_list(
            'local_catquizlab_run',
            'id',
            [(int) $source['id'], (int) $target['id']],
            '',
            'id, masterseed, manifestjson'
        );
        $s = $records[(int) $source['id']] ?? null;
        $t = $records[(int) $target['id']] ?? null;
        if ($s === null || $t === null) {
            return ['run-missing'];
        }
        $sm = json_decode((string) $s->manifestjson, true) ?: [];
        $tm = json_decode((string) $t->manifestjson, true) ?: [];
        foreach (['source' => $sm, 'target' => $tm] as $side => $manifest) {
            if (seed_domains::rng_schema($manifest) < 2) {
                // Without common random numbers the same twin's answers are not the same draws.
                $problems[] = $side . '-rng-schema-1';
            }
        }
        if ((int) $s->masterseed === 0 || (int) $s->masterseed !== (int) $t->masterseed) {
            $problems[] = 'masterseed-differs';
        }
        $crn = seed_domains::DOMAIN_RESPONSE_CRN;
        if (($sm['config']['seeds'][$crn] ?? null) != ($tm['config']['seeds'][$crn] ?? null)) {
            $problems[] = 'response-seeds-differ';
        }
        if (($sm['engine']['githash'] ?? null) !== ($tm['engine']['githash'] ?? null)) {
            $problems[] = 'engine-differs';
        }
        foreach (['local_catquiz', 'local_catquizlab', 'mod_adaptivequiz'] as $plugin) {
            if (($sm['plugins'][$plugin] ?? null) !== ($tm['plugins'][$plugin] ?? null)) {
                $problems[] = 'plugin-version-differs:' . $plugin;
            }
        }
        // The pool, item by item: canonical key, true parameters (content) and the realised item (fingerprint).
        $items = item_identity::for_runs([(int) $s->id, (int) $t->id]);
        $pool = static function (array $rows): array {
            $out = [];
            foreach ($rows as $row) {
                $out[(string) $row['itemkey']] = (string) $row['contentfp'] . '/' . (string) $row['fingerprint'];
            }
            ksort($out);
            return $out;
        };
        $sp = $pool($items[(int) $s->id] ?? []);
        $tp = $pool($items[(int) $t->id] ?? []);
        if ($sp === [] || isset($sp['']) || isset($tp[''])) {
            $problems[] = 'pool-without-canonical-keys';
        } else if ($sp !== $tp) {
            $differ = count(array_diff_assoc($sp, $tp)) + count(array_diff_key($tp, $sp));
            $problems[] = 'pool-differs:' . $differ;
        }
        // The scale structure, canonical and one to one.
        $smap = self::scale_keys((int) $s->id);
        $tmap = self::scale_keys((int) $t->id);
        if ($smap === null || $tmap === null) {
            $problems[] = 'scale-map-ambiguous';
        } else if ($smap !== $tmap) {
            $problems[] = 'scale-structure-differs';
        }

        return $problems;
    }

    /**
     * The canonical subscale keys of a run, null where two engine scales share one or a map is missing.
     *
     * @param int $runid The run.
     * @return string[]|null
     */
    public static function scale_keys(int $runid): ?array {
        global $DB;

        $rows = $DB->get_records('local_catquizlab_scalemap', ['runid' => $runid,
            'level' => scale_provisioner::LEVEL_SUBSCALE], '', 'id, catscaleid, categoryindex, subscaleindex');
        $keys = [];
        foreach ($rows as $row) {
            $keys[] = (int) $row->categoryindex . ':' . (int) $row->subscaleindex;
        }
        if ($keys === [] || count($keys) !== count(array_unique($keys))) {
            return null;
        }
        sort($keys);

        return $keys;
    }

    /**
     * The twins of a target run against the source run: compatible, missing, or with another profile.
     *
     * @param int $sourceid The source run.
     * @param int $targetid The target run.
     * @return array{compatible: string[], missing: string[], differs: string[]}
     */
    public static function compare_twins(int $sourceid, int $targetid): array {
        global $DB;

        $out = ['compatible' => [], 'missing' => [], 'differs' => []];
        $people = static function (int $runid) use ($DB): array {
            $byid = [];
            $rows = $DB->get_recordset(
                'local_catquizlab_person',
                ['runid' => $runid],
                'id ASC',
                'id, twinid, stratum, severity, profilejson'
            );
            foreach ($rows as $row) {
                $twin = (string) ($row->twinid ?? '');
                if ($twin === '') {
                    continue;
                }
                $profile = json_decode((string) $row->profilejson, true);
                $byid[$twin][] = is_array($profile) && $profile !== []
                    ? hash('sha256', json_encode([self::canonical($profile), (string) $row->stratum,
                        (string) $row->severity], JSON_THROW_ON_ERROR))
                    : '';
            }
            $rows->close();
            return $byid;
        };
        $source = $people($sourceid);
        foreach ($people($targetid) as $twin => $hashes) {
            if (!isset($source[$twin])) {
                $out['missing'][] = $twin;
            } else if (
                count($source[$twin]) !== 1 || count($hashes) !== 1 || $hashes[0] === ''
                    || $source[$twin][0] !== $hashes[0]
            ) {
                // Another profile, none, or the twin twice: not the same simulated person, whatever its id says.
                $out['differs'][] = $twin;
            } else {
                $out['compatible'][] = $twin;
            }
        }

        return $out;
    }

    /**
     * A profile in a canonical form (keys sorted, numbers as the store keeps them), for its fingerprint.
     *
     * @param mixed $value A profile or a part of it.
     * @return mixed
     */
    protected static function canonical($value) {
        if (!is_array($value)) {
            return is_float($value) ? round($value, 9) : $value;
        }
        if (array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value);
        }

        return array_map(static fn(mixed $v): mixed => self::canonical($v), $value);
    }

    /**
     * The identities of a cell that the assignment's fingerprint covers.
     *
     * @param mixed[] $source The source run.
     * @param mixed[] $targets The target runs.
     * @return array<mixed>
     */
    protected static function identity(array $source, array $targets): array {
        global $DB;

        $ids = array_merge([(int) $source['id']], array_map(static fn(array $r): int => (int) $r['id'], $targets));
        $items = item_identity::for_runs($ids);
        $out = [];
        foreach ($ids as $id) {
            $pool = [];
            foreach ($items[$id] ?? [] as $row) {
                $pool[(string) $row['itemkey']] = (string) $row['fingerprint'];
            }
            $out[$id] = ['pool' => item_identity::pool_fingerprint($pool), 'scales' => self::scale_keys($id),
                'people' => $DB->count_records('local_catquizlab_person', ['runid' => $id])];
        }

        return $out;
    }

    /**
     * Assign the source's CLASSIC sittings as the target's reference.
     *
     * @param int $targetid The target experiment.
     * @param int $sourceid The source experiment.
     * @param string $note Why (the operator's words).
     * @param int $userid Who.
     * @return \stdClass The assignment.
     * @throws \moodle_exception When not allowed, already assigned, or not compatible.
     */
    public static function assign(int $targetid, int $sourceid, string $note, int $userid): \stdClass {
        global $DB;

        self::require_edit($userid);
        $transaction = $DB->start_delegated_transaction();
        if (self::active($targetid) !== null) {
            throw new \moodle_exception('classicref:alreadyassigned', 'local_catquizlab');
        }
        $compat = self::compatibility($targetid, $sourceid);
        if (!$compat['ok']) {
            throw new \moodle_exception(
                'classicref:incompatible',
                'local_catquizlab',
                '',
                implode(', ', $compat['problems'])
            );
        }
        $row = (object) ['targetexperimentid' => $targetid, 'sourceexperimentid' => $sourceid,
            'status' => self::ACTIVE, 'compatjson' => json_encode($compat, JSON_THROW_ON_ERROR),
            'compathash' => $compat['hash'], 'note' => trim($note), 'usercreated' => $userid,
            'timecreated' => time(), 'userrevoked' => 0, 'timerevoked' => 0, 'revokereason' => null];
        $row->id = $DB->insert_record('local_catquizlab_classicref', $row);
        $transaction->allow_commit();
        self::reset_caches();

        return $row;
    }

    /**
     * Take an assignment back: the row stays, marked revoked, with who, when and why.
     *
     * @param int $id The assignment.
     * @param int $userid Who.
     * @param string $reason Why.
     * @return void
     * @throws \moodle_exception When not allowed or not active.
     */
    public static function revoke(int $id, int $userid, string $reason): void {
        global $DB;

        self::require_edit($userid);
        $done = $DB->execute(
            "UPDATE {local_catquizlab_classicref}
                SET status = :revoked, userrevoked = :user, timerevoked = :now, revokereason = :reason
              WHERE id = :id AND status = :active",
            ['revoked' => self::REVOKED, 'user' => $userid, 'now' => time(), 'reason' => trim($reason), 'id' => $id,
                'active' => self::ACTIVE]
        );
        if (
            !$done || (int) $DB->get_field('local_catquizlab_classicref', 'status', ['id' => $id]) !== self::REVOKED
                || (int) $DB->get_field('local_catquizlab_classicref', 'userrevoked', ['id' => $id]) !== $userid
        ) {
            throw new \moodle_exception('classicref:notactive', 'local_catquizlab');
        }
        self::reset_caches();
    }

    /**
     * Assigning and revoking take the edit capability (system context, as every lab capability).
     *
     * @param int $userid Who.
     * @return void
     */
    protected static function require_edit(int $userid): void {
        if ($userid <= 0 || !has_capability('local/catquizlab:edit', \context_system::instance(), $userid)) {
            throw new \required_capability_exception(
                \context_system::instance(),
                'local/catquizlab:edit',
                'nopermissions',
                ''
            );
        }
    }

    /**
     * The revision of a target's reference: of the assignment and of the data it pairs with (for caches, #199).
     *
     * @param int $targetid The target experiment.
     * @return string Empty without an active assignment.
     */
    public static function revision(int $targetid): string {
        global $DB;

        $row = self::active($targetid);
        if ($row === null) {
            return '';
        }
        $source = $DB->get_record_sql(
            "SELECT COUNT(a.id) AS n, COALESCE(MAX(a.timemodified), 0) AS changed
               FROM {local_catquizlab_attempt} a
               JOIN {local_catquizlab_run} r ON r.id = a.runid
              WHERE r.experimentid = :source",
            ['source' => (int) $row->sourceexperimentid]
        );

        if (!$source) {
            return '';
        }

        return hash('sha256', implode('|', [(int) $row->id, (string) $row->compathash, (int) $source->n,
            (int) $source->changed]));
    }

    /**
     * The reference as it holds now: its cells, its sittings ready to pair, and every sitting or twin that is out.
     *
     * Fail-closed: an assignment whose identities changed since it was made (another pool, another twin, a run gone)
     * pairs nothing until it is checked and assigned again.
     *
     * @param int $targetid The target experiment.
     * @param string $rule engine_validity::RULE_UNIFORM or RULE_ENGINE.
     * @param float $threshold The threshold in logits.
     * @return array{active: bool, assignment: ?\stdClass, current: bool, problems: string[], sittings: array<string,
     *     array<mixed>>, excluded: array<array<mixed>>, cells: array<string, array<mixed>>, itemscores: array<string,
     *     array<string, float>>}
     */
    public static function sittings(
        int $targetid,
        string $rule = engine_validity::RULE_UNIFORM,
        float $threshold = local_analysis::DEFAULT_DEFICIT_THRESHOLD
    ): array {
        $cachekey = $targetid . '|' . $rule . '|' . $threshold;
        if (isset(self::$cache[$cachekey])) {
            return self::$cache[$cachekey];
        }
        $out = ['active' => false, 'assignment' => null, 'current' => false, 'problems' => [], 'sittings' => [],
            'excluded' => [], 'cells' => [], 'itemscores' => []];
        $row = self::active($targetid);
        if ($row === null) {
            return self::$cache[$cachekey] = $out;
        }
        $out['active'] = true;
        $out['assignment'] = $row;
        $compat = self::compatibility($targetid, (int) $row->sourceexperimentid);
        $out['cells'] = $compat['cells'];
        if ($compat['hash'] !== (string) $row->compathash) {
            $out['problems'][] = 'changed-since-assignment';
            return self::$cache[$cachekey] = $out;
        }
        $out['current'] = true;
        $sourceid = (int) $row->sourceexperimentid;
        foreach ($compat['cells'] as $cell) {
            if (!$cell['ok'] || $cell['source'] === null) {
                continue;
            }
            $compatible = array_flip($cell['twins']['compatible']);
            $query = new results_query(['experimentid' => $sourceid, 'runid' => (int) $cell['source'],
                'validity' => result_validity::ALL]);
            $maps = $query->scale_maps();
            $map = $maps[(int) $cell['source']] ?? [];
            $query->whole_traces();
            $seen = [];
            $candidates = [];
            foreach ($query->each_observation() as $observation) {
                $twin = (string) ($observation['twinid'] ?? '');
                $seen[$twin] = ($seen[$twin] ?? 0) + 1;
                $candidates[] = $observation;
            }
            foreach ($candidates as $observation) {
                $twin = (string) ($observation['twinid'] ?? '');
                $reason = self::sitting_problem($observation, $compatible, $seen[$twin] ?? 0);
                $detail = null;
                $scores = [];
                if ($reason === null) {
                    $detail = $observation + results_query::detail($observation, true);
                    [$reason, $scores] = self::answer_integrity($detail);
                }
                $ref = ['sourceexperimentid' => $sourceid, 'sourcerunid' => (int) $cell['source'],
                    'sourceattemptid' => (int) $observation['attemptid'], 'twinid' => $twin,
                    'replication' => (int) ($observation['replication'] ?? 0), 'condition' => $cell['condition']];
                if ($reason !== null) {
                    $out['excluded'][] = $ref + ['reason' => $reason];
                    continue;
                }
                // Keyed as the target's twin under the target's conditions: the key the target's sittings carry.
                $keyed = array_merge($observation, ['experimentid' => $targetid]);
                $sitting = $detail === null ? null : mode_detection::sitting($detail, $map, $rule, $threshold);
                if ($sitting === null) {
                    continue;
                }
                $sitting['pairkey'] = mode_detection::pair_key($keyed);
                $sitting['reference'] = $ref;
                $out['sittings'][$sitting['pairkey']] = $sitting;
                $out['itemscores'][$sitting['pairkey']] = $scores;
            }
            // A compatible twin without a collected sitting in the source (aborted, failed, not yet played): said, so
            // that exactly this twin can be collected again.
            foreach ($cell['twins']['compatible'] as $twin) {
                if (!isset($seen[$twin])) {
                    $out['excluded'][] = ['sourceexperimentid' => $sourceid, 'sourcerunid' => (int) $cell['source'],
                        'sourceattemptid' => null, 'twinid' => $twin, 'replication' => null,
                        'condition' => $cell['condition'], 'reason' => 'no-collected-sitting'];
                }
            }
            foreach (array_merge($cell['twins']['missing'], $cell['twins']['differs']) as $twin) {
                $out['excluded'][] = ['sourceexperimentid' => $sourceid, 'sourcerunid' => (int) $cell['source'],
                    'sourceattemptid' => null, 'twinid' => $twin, 'replication' => null,
                    'condition' => $cell['condition'], 'reason' => in_array($twin, $cell['twins']['missing'], true)
                        ? 'twin-missing-in-source' : 'twin-profile-differs'];
            }
        }
        foreach ($compat['cells'] as $cell) {
            if (!$cell['ok']) {
                $out['excluded'][] = ['sourceexperimentid' => $sourceid, 'sourcerunid' => $cell['source'],
                    'sourceattemptid' => null, 'twinid' => null, 'replication' => null,
                    'condition' => $cell['condition'], 'reason' => 'cell: ' . implode('; ', $cell['problems'])];
            }
        }

        return self::$cache[$cachekey] = $out;
    }

    /** @var string[] Columns of the pair list (export, research package, R re-analysis). */
    public const PAIR_COLUMNS = ['assignmentid', 'compathash', 'targetexperimentid', 'contrast', 'strategy',
        'targetrunid', 'targetattemptid', 'twinid', 'replication', 'referenceexperimentid', 'referencerunid',
        'referenceattemptid', 'pairstatus', 'pairreason'];

    /**
     * Every pair of a target with its reference, and every sitting or twin that is out, with why (#198 AK05).
     *
     * One row per targeted-mode sitting of the target (its contrast against the reference): paired, or excluded with
     * its reason; then one row per reference-side exclusion (a twin, a sitting or a cell of the source). What the
     * results page compares, row for row: an external re-analysis pairs from this list, not by a key of its own.
     *
     * @param int $targetid The target experiment.
     * @param string $rule The validity rule.
     * @param float $threshold The threshold in logits.
     * @return \Generator<array<string, mixed>>
     */
    public static function pair_rows(
        int $targetid,
        string $rule = engine_validity::RULE_UNIFORM,
        float $threshold = local_analysis::DEFAULT_DEFICIT_THRESHOLD
    ): \Generator {
        $reference = self::sittings($targetid, $rule, $threshold);
        if (!$reference['active']) {
            return;
        }
        $row = $reference['assignment'];
        if ($row === null) {
            return;
        }
        $base = ['assignmentid' => (int) $row->id, 'compathash' => (string) $row->compathash,
            'targetexperimentid' => $targetid];
        $query = new results_query(['experimentid' => $targetid, 'validityrule' => $rule]);
        // The target's own CLASSIC sittings by key: one of the same twin makes the pair ambiguous.
        $own = [];
        $targets = [];
        foreach (mode_detection::sittings($query, $threshold) as $sitting) {
            if ($sitting === null || isset($sitting['reference'])) {
                continue;
            }
            if ($sitting['role'] === mode_detection::CLASSIC && $sitting['valid']) {
                $own[$sitting['pairkey']] = true;
            } else if (in_array($sitting['role'], mode_detection::TARGETS, true)) {
                $targets[] = $sitting;
            }
        }
        foreach ($targets as $sitting) {
            $key = (string) $sitting['pairkey'];
            $ref = $reference['current'] ? ($reference['sittings'][$key] ?? null) : null;
            $reason = '';
            if (!$reference['current']) {
                $reason = 'reference-suspended:' . implode(',', $reference['problems']);
            } else if (!$sitting['valid']) {
                $reason = 'target-invalid';
            } else if ($key === '') {
                $reason = 'target-without-twin';
            } else if ($ref === null) {
                $reason = 'no-reference-for-twin';
            } else if (isset($own[$key])) {
                $reason = 'ambiguous-own-classic-sitting';
            } else if (!empty($sitting['noclassic'])) {
                $reason = (string) $sitting['noclassic'];
            }
            yield $base + ['contrast' => $sitting['role'], 'strategy' => $sitting['strategy'],
                'targetrunid' => (int) $sitting['runid'],
                'targetattemptid' => (int) $sitting['attemptid'], 'twinid' => (string) $sitting['twinid'],
                'replication' => $ref['reference']['replication']
                    ?? (preg_match('/^r(\d{3})-/', (string) $sitting['twinid'], $m) ? (int) $m[1] : null),
                'referenceexperimentid' => $ref === null ? null : (int) $ref['reference']['sourceexperimentid'],
                'referencerunid' => $ref === null ? null : (int) $ref['reference']['sourcerunid'],
                'referenceattemptid' => $ref === null ? null : (int) $ref['reference']['sourceattemptid'],
                'pairstatus' => $reason === '' ? 'paired' : 'excluded', 'pairreason' => $reason];
        }
        foreach ($reference['excluded'] as $excluded) {
            yield $base + ['contrast' => '', 'strategy' => self::STRATEGY, 'targetrunid' => null,
                'targetattemptid' => null, 'twinid' => $excluded['twinid'], 'replication' => $excluded['replication'],
                'referenceexperimentid' => (int) $excluded['sourceexperimentid'],
                'referencerunid' => $excluded['sourcerunid'], 'referenceattemptid' => $excluded['sourceattemptid'],
                'pairstatus' => 'reference-excluded', 'pairreason' => (string) $excluded['reason']];
        }
    }

    /**
     * Why a source sitting cannot be a reference before its answers are read, or null.
     *
     * @param mixed[] $observation The observation.
     * @param int[] $compatible The compatible twins (twin key => 1).
     * @param int $sittings How many sittings its twin has in the run.
     * @return string|null
     */
    protected static function sitting_problem(array $observation, array $compatible, int $sittings): ?string {
        $twin = (string) ($observation['twinid'] ?? '');
        if ($twin === '') {
            return 'no-twin';
        }
        if (!isset($compatible[$twin])) {
            return 'twin-not-compatible';
        }
        if ($sittings !== 1) {
            // Two sittings of one twin in one run are no reference but a choice: neither is taken.
            return 'twin-sat-' . $sittings . '-times';
        }
        if (empty($observation['valid'])) {
            return 'invalid:' . (string) ($observation['validityreason'] ?? '');
        }

        return null;
    }

    /**
     * Whether every answer a sitting stored is the oracle's draw for its twin and item, and its scores by item.
     *
     * @param mixed[] $detail The observation with its whole detail.
     * @return array{0: string|null, 1: array<string, float>} The problem (null: none), item key => stored score.
     */
    public static function answer_integrity(array $detail): array {
        $flow = test_flow::steps($detail);
        $pairing = results_export::run_pairing((int) $detail['runid']);
        if ((int) $pairing['rngschema'] < 2) {
            return ['rng-schema-1', []];
        }
        $person = (object) ['id' => (int) ($detail['personid'] ?? 0), 'twinid' => (string) ($detail['twinid'] ?? '')];
        $scores = [];
        if ($flow['steps'] === []) {
            return ['no-answers', []];
        }
        $presented = [];
        foreach ($flow['steps'] as $step) {
            $questionid = (int) $step['questionid'];
            $itemkey = (string) ($pairing['items'][$questionid]['itemkey'] ?? '');
            if ($itemkey === '') {
                return ['answer-without-item-key', []];
            }
            $presented[$itemkey] = ($presented[$itemkey] ?? 0) + 1;
            if ($presented[$itemkey] > 1) {
                // A classical test shows every item once: a second presentation is a different draw.
                return ['item-presented-twice:' . $itemkey, []];
            }
            $drawn = results_export::drawn($pairing, $person, (array) ($detail['profile'] ?? []), $questionid);
            if ($drawn['oraclefraction'] === '' || $step['fraction'] === null) {
                return ['answer-not-verifiable:' . $itemkey, []];
            }
            if (abs((float) $step['fraction'] - (float) $drawn['oraclefraction']) > 1e-9) {
                // The engine stored something else than the twin answered: the sitting is no reference.
                return ['score-differs-from-oracle:' . $itemkey, []];
            }
            $scores[$itemkey] = (float) $step['fraction'];
        }

        return [null, $scores];
    }

    /**
     * The scores a target sitting stored, by canonical item key (for the common items of a pair).
     *
     * @param mixed[] $observation A target observation.
     * @return array<string, float>|null Null where an answer has no item key.
     */
    public static function target_scores(array $observation): ?array {
        $detail = $observation + results_query::detail($observation, true);
        $pairing = results_export::run_pairing((int) $observation['runid']);
        $scores = [];
        foreach (test_flow::steps($detail)['steps'] as $step) {
            $itemkey = (string) ($pairing['items'][(int) $step['questionid']]['itemkey'] ?? '');
            if ($itemkey === '' || $step['fraction'] === null) {
                return null;
            }
            $scores[$itemkey] = (float) $step['fraction'];
        }

        return $scores;
    }

    /**
     * Whether the common items of a target sitting and its reference carry the same scores.
     *
     * @param float[]|null $target The target's scores by item key.
     * @param float[] $reference The reference's scores by item key.
     * @return string|null The problem, or null.
     */
    public static function common_items_problem(?array $target, array $reference): ?string {
        if ($target === null) {
            return 'target-answer-without-item-key';
        }
        $common = array_intersect_key($target, $reference);
        if ($common === []) {
            return 'no-common-item';
        }
        foreach ($common as $key => $score) {
            if (abs($score - $reference[$key]) > 1e-9) {
                return 'common-item-score-differs:' . $key;
            }
        }

        return null;
    }
}
