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

    /** @var int Seconds an assign waits for the target's lock. */
    public static int $lockseconds = 10;

    /** @var \core\lock\lock_factory|null Another lock factory (tests: the site's locks are re-entrant in one
     * process, so a held lock cannot be shown there otherwise); null: the site's. */
    public static ?\core\lock\lock_factory $lockfactory = null;

    /** @var string The strategy of the reference. */
    public const STRATEGY = 'classic';

    /** @var string[] The conditions a reference cell shares with its target cell: all but strategy and budget. */
    public const CONDITIONS = ['tier', 'model', 'variant', 'strength', 'stratum', 'severity', 'replication'];

    /**
     * @var array<string, array{active: bool, assignment: ?\stdClass, current: bool, problems: string[],
     *     sittings: array<string, array<mixed>>, excluded: array<array<mixed>>, cells: array<string, array<mixed>>,
     *     itemscores: array<string, array<string, float>>, compatible: array<int, array<string, bool>>}> Per
     *     target, rule and threshold, per request: the reference as checked (sittings()).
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
            ), 'ok' => false, 'problems' => [], 'notes' => [],
                'twins' => ['compatible' => [], 'missing' => [], 'differs' => []], 'twinsbyrun' => []];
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
                    $note = self::lab_versions((int) $source['id'], (int) $target['id']);
                    if ($note !== null) {
                        $cell['notes'][] = 'run ' . (int) $target['id'] . ': ' . $note;
                    }
                    // Per target run (re-audit 2026122200): a twin compatible in one run and another person in the
                    // next is compatible in the first only — the union of the runs is no answer for either.
                    $twins = self::compare_twins((int) $source['id'], (int) $target['id']);
                    $cell['twinsbyrun'][(int) $target['id']] = $twins;
                    foreach ($twins as $key => $list) {
                        $cell['twins'][$key] = array_values(array_unique(array_merge($cell['twins'][$key], $list)));
                    }
                }
                ksort($cell['twinsbyrun']);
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
        foreach (self::provenance_problems($sm, $tm) as $problem) {
            $problems[] = $problem;
        }
        // The pool, item by item: canonical key, true parameters (content) and the realised item (fingerprint). A key
        // twice, or an item without its fingerprints, is no pool to compare: said, never the last one standing.
        $items = item_identity::for_runs([(int) $s->id, (int) $t->id]);
        $pool = static function (array $rows, string $side) use (&$problems): array {
            $out = [];
            foreach ($rows as $row) {
                $key = (string) $row['itemkey'];
                if (array_key_exists($key, $out)) {
                    $problems[] = $side . '-pool-item-key-twice:' . $key;
                }
                if ((string) $row['contentfp'] === '' || (string) $row['fingerprint'] === '') {
                    $problems[] = $side . '-pool-item-without-fingerprint:' . $key;
                }
                $out[$key] = (string) $row['contentfp'] . '/' . (string) $row['fingerprint'];
            }
            ksort($out);
            return $out;
        };
        $sp = $pool($items[(int) $s->id] ?? [], 'source');
        $tp = $pool($items[(int) $t->id] ?? [], 'target');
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

    /** @var string[] The engine's components: their versions must be recorded on both sides and the same. */
    public const ENGINE_COMPONENTS = ['local_catquiz', 'mod_adaptivequiz'];

    /**
     * What the provenance of two runs says about their compatibility (#198 AK02, re-audit 2026122200), fail-closed.
     *
     * The contract, evaluated and documented (docs/classic-reference.md):
     * - the engine: the same git commit where both runs recorded one; where neither did (a ZIP install), the same
     *   recorded versions of every engine component stand in for it — never two missing values taken as the same;
     *   one side with a commit and the other without is no evidence of sameness;
     * - the engine components' versions: recorded on both sides and the same;
     * - the lab (local_catquizlab): recorded on both sides. Another lab version is no reason to refuse by itself: the
     *   answers a reference sitting gives are checked one by one against this build's oracle (answer_integrity(),
     *   every stored score the twin's draw), the pool item by item and the scale structure one to one, and the
     *   response seeds and the RNG schema here. What the lab version could change of a sitting is thereby checked on
     *   the sitting itself. The difference is kept in the cell (lab-version-differs, part of the assignment's hash).
     *
     * @param mixed[] $sm The source run's manifest.
     * @param mixed[] $tm The target run's manifest.
     * @return string[] Problems, none when compatible.
     */
    public static function provenance_problems(array $sm, array $tm): array {
        $problems = [];
        $sh = $sm['engine']['githash'] ?? null;
        $th = $tm['engine']['githash'] ?? null;
        $known = static fn(mixed $v): bool => is_string($v) && $v !== '' || is_int($v);
        if ($known($sh) && $known($th)) {
            if ($sh !== $th) {
                $problems[] = 'engine-differs';
            }
        } else if ($known($sh) || $known($th)) {
            $problems[] = 'engine-provenance-one-sided';
        }
        foreach (self::ENGINE_COMPONENTS as $plugin) {
            $a = $sm['plugins'][$plugin] ?? null;
            $b = $tm['plugins'][$plugin] ?? null;
            if (!$known($a) || !$known($b)) {
                $problems[] = 'plugin-version-missing:' . $plugin;
            } else if ((string) $a !== (string) $b) {
                $problems[] = 'plugin-version-differs:' . $plugin;
            }
        }
        $la = $sm['plugins']['local_catquizlab'] ?? null;
        $lb = $tm['plugins']['local_catquizlab'] ?? null;
        if (!$known($la) || !$known($lb)) {
            $problems[] = 'plugin-version-missing:local_catquizlab';
        }

        return $problems;
    }

    /**
     * The lab-version note of a source and a target run (lab_version_note() of their manifests).
     *
     * @param int $sourceid The source run.
     * @param int $targetid The target run.
     * @return string|null
     */
    protected static function lab_versions(int $sourceid, int $targetid): ?string {
        global $DB;

        $records = $DB->get_records_list('local_catquizlab_run', 'id', [$sourceid, $targetid], '', 'id, manifestjson');
        if (!isset($records[$sourceid], $records[$targetid])) {
            return null;
        }

        return self::lab_version_note(
            json_decode((string) $records[$sourceid]->manifestjson, true) ?: [],
            json_decode((string) $records[$targetid]->manifestjson, true) ?: []
        );
    }

    /**
     * Where the lab versions of two runs differ, evaluated as compatible by provenance_problems(): said, not refused.
     *
     * @param mixed[] $sm The source run's manifest.
     * @param mixed[] $tm The target run's manifest.
     * @return string|null 'lab-version-differs:SOURCE->TARGET', or null.
     */
    public static function lab_version_note(array $sm, array $tm): ?string {
        $la = (string) ($sm['plugins']['local_catquizlab'] ?? '');
        $lb = (string) ($tm['plugins']['local_catquizlab'] ?? '');

        return $la !== '' && $lb !== '' && $la !== $lb ? 'lab-version-differs:' . $la . '->' . $lb : null;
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
        $engine = [];
        foreach ($rows as $row) {
            $keys[] = (int) $row->categoryindex . ':' . (int) $row->subscaleindex;
            $engine[] = (int) $row->catscaleid;
        }
        // One to one both ways: a canonical key twice, or one engine scale behind two keys, is no structure.
        if ($keys === [] || count($keys) !== count(array_unique($keys)) || count($engine) !== count(array_unique($engine))) {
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
     * A profile in a canonical form (keys sorted, numbers exactly as the store keeps them), for its fingerprint.
     *
     * No rounding (re-audit 2026122200): two profiles that differ in any stored digit are two ground truths. The
     * store keeps the generated values as JSON text; decoded and encoded again, a number is the same shortest
     * round-trip form (serialize_precision -1), so the same stored profile always gives the same fingerprint.
     *
     * @param mixed $value A profile or a part of it.
     * @return mixed
     */
    public static function canonical($value) {
        if (!is_array($value)) {
            return $value;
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
        // Serialised per target (#198 AK01, re-audit 2026122200): the check and the insert under one lock, and the
        // database's unique activetarget as the invariant behind it — two concurrent assigns cannot both be stored,
        // whatever the lock factory of the site.
        $lock = (self::$lockfactory ?? \core\lock\lock_config::get_lock_factory('local_catquizlab_classicref'))
            ->get_lock('target-' . $targetid, self::$lockseconds);
        if ($lock === false) {
            throw new \moodle_exception('classicref:busy', 'local_catquizlab');
        }
        try {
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
                'timecreated' => time(), 'userrevoked' => 0, 'timerevoked' => 0, 'revokereason' => null,
                'activetarget' => $targetid];
            try {
                $row->id = $DB->insert_record('local_catquizlab_classicref', $row);
            } catch (\dml_write_exception $e) {
                // The unique activetarget: another assign of this target was stored first.
                throw new \moodle_exception('classicref:alreadyassigned', 'local_catquizlab');
            }
            $transaction->allow_commit();
        } finally {
            $lock->release();
        }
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
                SET status = :revoked, userrevoked = :user, timerevoked = :now, revokereason = :reason,
                    activetarget = NULL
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
     *     array<string, float>>, compatible: array<int, array<string, bool>>}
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
            'excluded' => [], 'cells' => [], 'itemscores' => [], 'compatible' => []];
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
            foreach ($cell['twinsbyrun'] as $targetrun => $twins) {
                foreach ($twins['compatible'] as $twin) {
                    $out['compatible'][(int) $targetrun][(string) $twin] = true;
                }
            }
            $compatible = array_flip($cell['twins']['compatible']);
            $query = new results_query(['experimentid' => $sourceid, 'runid' => (int) $cell['source'],
                'validity' => result_validity::ALL]);
            $maps = $query->scale_maps();
            $map = $maps[(int) $cell['source']] ?? [];
            $query->whole_traces();
            // Every sitting of a twin in the source run, from the database (re-audit 2026122200 AK03): the
            // observation stream leaves out a sitting without a person or a trace, so a twin with two sittings, one
            // of them without its trace, would look like a twin with one.
            $stored = self::sittings_per_twin((int) $cell['source']);
            $seen = [];
            $candidates = [];
            foreach ($query->each_observation() as $observation) {
                $twin = (string) ($observation['twinid'] ?? '');
                $seen[$twin] = ($seen[$twin] ?? 0) + 1;
                $candidates[] = $observation;
            }
            foreach ($stored as $twin => $n) {
                $seen[$twin] = max($seen[$twin] ?? 0, $n);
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
            $visible = array_flip(array_map(static fn(array $o): string => (string) ($o['twinid'] ?? ''), $candidates));
            foreach ($cell['twins']['compatible'] as $twin) {
                if (!isset($visible[$twin]) && ($seen[$twin] ?? 0) <= 1) {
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
     * @param mixed[] $filter The selection (results filter) the list is of: the same as the dashboard's and the
     *     export's, its experiment always the target (re-audit 2026122200 AK05).
     * @return \Generator<array<string, mixed>>
     */
    public static function pair_rows(
        int $targetid,
        string $rule = engine_validity::RULE_UNIFORM,
        float $threshold = local_analysis::DEFAULT_DEFICIT_THRESHOLD,
        array $filter = []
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
        $query = new results_query(['experimentid' => $targetid, 'validityrule' => $rule] + $filter);
        // The target's own CLASSIC sittings by key: one of the same twin makes the pair ambiguous; two target
        // sittings of one key in one contrast are both out (no first-wins, the dashboard's rule).
        $own = [];
        $targets = [];
        $count = [];
        foreach (mode_detection::sittings($query, $threshold) as $sitting) {
            if ($sitting === null || isset($sitting['reference'])) {
                continue;
            }
            if ($sitting['role'] === mode_detection::CLASSIC && $sitting['valid']) {
                $own[$sitting['pairkey']] = true;
            } else if (in_array($sitting['role'], mode_detection::TARGETS, true)) {
                $targets[] = $sitting;
                if ($sitting['valid'] && (string) $sitting['pairkey'] !== '') {
                    $slot = $sitting['role'] . '|' . $sitting['pairkey'];
                    $count[$slot] = ($count[$slot] ?? 0) + 1;
                }
            }
        }
        foreach ($targets as $sitting) {
            $key = (string) $sitting['pairkey'];
            $times = $count[$sitting['role'] . '|' . $key] ?? 0;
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
            } else if ($times > 1) {
                $reason = 'target-twin-sat-' . $times . '-times';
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
     * The sittings each twin of a run has in the database, with or without a trace: every one not failed or
     * cancelled (those are no result that could compete with another).
     *
     * @param int $runid The run.
     * @return array<string, int> Twin id => sittings.
     */
    protected static function sittings_per_twin(int $runid): array {
        global $DB;

        $rows = $DB->get_records_sql(
            "SELECT p.twinid, COUNT(a.id) AS n
               FROM {local_catquizlab_attempt} a
               JOIN {local_catquizlab_person} p ON p.id = a.personid
              WHERE a.runid = :run AND p.twinid IS NOT NULL AND a.status <> :failed AND a.status <> :cancelled
           GROUP BY p.twinid",
            ['run' => $runid, 'failed' => attempt_scheduler::STATUS_FAILED,
                'cancelled' => attempt_scheduler::STATUS_CANCELLED]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->twinid] = (int) $row->n;
        }

        return $out;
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
        // The whole pool, each item once (re-audit 2026122200 AK03): a classical sitting that ended short of its pool,
        // or answered an item outside it, is no reference — not "the items it happened to answer".
        $pool = [];
        foreach ($pairing['items'] as $item) {
            $pool[(string) $item['itemkey']] = true;
        }
        if ($pool === [] || array_diff_key($pool, $scores) !== [] || array_diff_key($scores, $pool) !== []) {
            return ['classic-items-incomplete:' . count(array_intersect_key($scores, $pool)) . '/' . count($pool), []];
        }

        return [null, $scores];
    }

    /**
     * The scores a target sitting stored, by canonical item key (for the common items of a pair).
     *
     * @param mixed[] $observation A target observation.
     * @return array<string, float>|null Null where an answer has no item key or a key is answered twice.
     */
    public static function target_scores(array $observation): ?array {
        return self::target_scores_checked($observation)[1];
    }

    /** @var string[] The reasons a target sitting with a reference sitting of its twin is still no pair with it:
     * the same in the pair list, on the dashboard, in the export and in the R re-analysis (detection.R). */
    public const PAIR_REASONS = ['twin-not-compatible-in-run', 'target-answer-without-item-key', 'target-item-key-twice',
        'no-common-item', 'common-item-score-differs'];

    /**
     * Why a target sitting is no pair with the reference sitting of its twin, or null (#198 AK04/AK05).
     *
     * One rule for every consumer: the twin is compatible in the sitting's own run (not in another run of the cell),
     * the sitting stored every answer under its item key once, and the items both sittings answered carry the same
     * scores.
     *
     * @param mixed[] $reference sittings() of the target.
     * @param mixed[] $sitting The target sitting (pairkey, runid, twinid).
     * @param mixed[] $observation The target observation (for its stored scores).
     * @return string|null The reason (one of PAIR_REASONS, with its item where it has one), or null.
     */
    public static function pair_problem(array $reference, array $sitting, array $observation): ?string {
        $key = (string) ($sitting['pairkey'] ?? '');
        if ($key === '' || !isset($reference['sittings'][$key])) {
            return null;
        }
        if (!isset($reference['compatible'][(int) ($sitting['runid'] ?? 0)][(string) ($sitting['twinid'] ?? '')])) {
            return 'twin-not-compatible-in-run';
        }
        [$problem, $scores] = self::target_scores_checked($observation);

        return $problem ?? self::common_items_problem($scores, $reference['itemscores'][$key] ?? []);
    }

    /**
     * The scores of a target sitting by item key, with the reason they are none: an answer without its key, or a key
     * answered twice (no last-wins).
     *
     * @param mixed[] $observation A target observation.
     * @return array{0: string|null, 1: array<string, float>|null}
     */
    public static function target_scores_checked(array $observation): array {
        $detail = $observation + results_query::detail($observation, true);
        $pairing = results_export::run_pairing((int) $observation['runid']);
        $scores = [];
        foreach (test_flow::steps($detail)['steps'] as $step) {
            $itemkey = (string) ($pairing['items'][(int) $step['questionid']]['itemkey'] ?? '');
            if ($itemkey === '' || $step['fraction'] === null) {
                return ['target-answer-without-item-key', null];
            }
            if (array_key_exists($itemkey, $scores)) {
                return ['target-item-key-twice:' . $itemkey, null];
            }
            $scores[$itemkey] = (float) $step['fraction'];
        }

        return [null, $scores];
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
