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
     *     itemscores: array<string, array<string, float>>, compatible: array<int, array<string, bool>>,
     *     why: string[], conditions: string[]}> Per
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
        self::$facts = [];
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
            'id, masterseed, replication, timecreated, manifestjson'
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
        [$sourceproblem, $sourceseed] = self::response_seed($s, $sm);
        [$targetproblem, $targetseed] = self::response_seed($t, $tm);
        foreach (['source' => $sourceproblem, 'target' => $targetproblem] as $side => $problem) {
            if ($problem !== null) {
                $problems[] = $side . '-' . $problem;
            }
        }
        if ($sourceseed === null || $sourceseed !== $targetseed) {
            $problems[] = 'response-seeds-differ';
        }
        $use = engine_use::of_runs([$s, $t]);
        foreach (['source' => $s, 'target' => $t] as $side => $run) {
            foreach ($use[(int) $run->id]['problems'] as $problem) {
                $problems[] = $side . '-' . $problem;
            }
        }
        $played = [self::with_versions($sm, $use[(int) $s->id]), self::with_versions($tm, $use[(int) $t->id])];
        foreach (self::provenance_problems(...$played) as $problem) {
            $problems[] = $problem;
        }
        foreach (self::design_problems($sm, $tm) as $problem) {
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
    public const ENGINE_COMPONENTS = engine_use::COMPONENTS;

    /** @var string[] Design fields of a run's manifest (config) a reference must share: path => the paths under it that
     * are the intended contrast. The strategy, its budgets, precision and start rule are contrasts and not listed. */
    public const DESIGN_FIELDS = ['model.key', 'model.enginekey', 'model.polytomous', 'model.parameters', 'pool.variant',
        'pool.recipe', 'pool.scales', 'persons.stratum', 'persons.severity', 'persons.severityscale', 'cat.ability'];

    /** @var string[] The design fields every manifest since RNG schema 2 has: missing on either side is no evidence. */
    public const DESIGN_REQUIRED = ['model.key', 'pool.variant', 'pool.scales', 'persons.stratum', 'persons.severity'];

    /**
     * The response seed of a run, recomputed: what its manifest says of the common random numbers, checked against the
     * run's own master seed and replication (re-audit 2026122201 AK02: two empty blocks were "equal").
     *
     * @param \stdClass $run The run (masterseed, replication).
     * @param mixed[] $manifest Its manifest.
     * @return array{0: string|null, 1: int|null} The problem (null: none) and the seed (null with a problem).
     */
    public static function response_seed(\stdClass $run, array $manifest): array {
        $block = $manifest['config']['seeds'][seed_domains::DOMAIN_RESPONSE_CRN] ?? null;
        if (!is_array($block) || !isset($block['seed'], $block['schema'])) {
            return ['response-seed-missing', null];
        }
        if (!is_int($block['schema']) || $block['schema'] !== seed_domains::RNG_SCHEMA) {
            return ['response-seed-schema-unknown', null];
        }
        $expected = seed_domains::derive(
            (int) $run->masterseed,
            seed_domains::DOMAIN_RESPONSE_CRN,
            ['rep' => (int) $run->replication]
        );
        if (!is_int($block['seed']) || $block['seed'] !== $expected) {
            return ['response-seed-not-of-this-run', null];
        }

        return [null, $block['seed']];
    }

    /**
     * Whether a value is a component's version as Moodle keeps it (YYYYMMDDXX, with an optional fraction).
     *
     * @param mixed $value The value.
     * @return bool
     */
    protected static function is_version(mixed $value): bool {
        return (is_int($value) || is_string($value) || is_float($value))
            && preg_match('/^(19|20)\d{8}(\.\d{1,2})?$/', (string) $value) === 1;
    }

    /**
     * A run's manifest with the engine it was really played under in place of the one installed when it was set up
     * (engine_use): what is not proven is not there, and the comparison refuses it.
     *
     * @param mixed[] $manifest The run's manifest.
     * @param mixed[] $use engine_use::of_runs() of the run.
     * @return mixed[]
     */
    public static function with_versions(array $manifest, array $use): array {
        $manifest['plugins'] = $use['plugins'] + (array) ($manifest['plugins'] ?? []);
        if ($use['commit'] !== false) {
            $manifest['engine']['githash'] = $use['commit'];
        }

        return $manifest;
    }

    /**
     * The design conditions of two runs beyond their cell key: said where they differ or are not recorded.
     *
     * The cell key (condition_of()) already asks for tier, model, variant, strength, stratum, severity and replication;
     * here the recorded configuration behind them, field by field, is compared and not assumed. A field neither run
     * recorded is left to the data checks (pool item by item, profiles exactly) unless it is a required one.
     *
     * @param mixed[] $sm The source run's manifest.
     * @param mixed[] $tm The target run's manifest.
     * @return string[] Problems.
     */
    public static function design_problems(array $sm, array $tm): array {
        $missing = new \stdClass();
        $at = static function (array $manifest, string $path) use ($missing): mixed {
            $value = $manifest['config'] ?? $missing;
            foreach (explode('.', $path) as $key) {
                if (!is_array($value) || !array_key_exists($key, $value)) {
                    return $missing;
                }
                $value = $value[$key];
            }

            return $value;
        };
        $problems = [];
        foreach (self::DESIGN_FIELDS as $path) {
            $a = $at($sm, $path);
            $b = $at($tm, $path);
            $empty = static fn(mixed $v): bool => $v === $missing || $v === null || $v === '' || $v === [];
            if (in_array($path, self::DESIGN_REQUIRED, true) && ($empty($a) || $empty($b))) {
                $problems[] = 'design-missing:' . $path;
                continue;
            }
            if ($empty($a) && $empty($b)) {
                continue;
            }
            if ($empty($a) || $empty($b)) {
                $problems[] = 'design-one-sided:' . $path;
            } else if (json_encode(self::canonical($a)) !== json_encode(self::canonical($b))) {
                $problems[] = 'design-differs:' . $path;
            }
        }

        return $problems;
    }

    /**
     * What the provenance of two runs says about their compatibility (#198 AK02, re-audit 2026122200), fail-closed.
     *
     * The contract, evaluated and documented (docs/classic-reference.md):
     * - the engine: the same git commit where both runs recorded one; where neither did (a ZIP install), the same
     *   recorded versions of every engine component stand in for it — never two missing values taken as the same;
     *   one side with a commit and the other without is no evidence of sameness;
     * - the engine components' versions (host, engine and the adapter between them): recorded on both sides as versions
     *   and the same — those the sittings were played under (engine_use), not those installed when the run was set up;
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
        $commit = static fn(mixed $v): bool => is_string($v) && preg_match('/^[0-9a-f]{40}$/', $v) === 1;
        $none = static fn(mixed $v): bool => $v === null || $v === '';
        if (!$commit($sh) && !$none($sh) || !$commit($th) && !$none($th)) {
            $problems[] = 'engine-provenance-unreadable';
        } else if ($commit($sh) && $commit($th)) {
            if ($sh !== $th) {
                $problems[] = 'engine-differs';
            }
        } else if ($commit($sh) || $commit($th)) {
            $problems[] = 'engine-provenance-one-sided';
        }
        foreach (self::ENGINE_COMPONENTS as $plugin) {
            $a = $sm['plugins'][$plugin] ?? null;
            $b = $tm['plugins'][$plugin] ?? null;
            if (!self::is_version($a) || !self::is_version($b)) {
                $problems[] = 'plugin-version-missing:' . $plugin;
            } else if ((string) $a !== (string) $b) {
                $problems[] = 'plugin-version-differs:' . $plugin;
            }
        }
        $la = $sm['plugins']['local_catquizlab'] ?? null;
        $lb = $tm['plugins']['local_catquizlab'] ?? null;
        if (!self::is_version($la) || !self::is_version($lb)) {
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
     * A problem as a person reads it: the code, which names component and run, and what it means where that is not plain.
     *
     * @param string $problem The problem.
     * @return string
     */
    public static function explain(string $problem): string {
        $meaning = ['engine-changed-while-played' => 'classicref:whyenginechanged',
            'engine-version-unproven' => 'classicref:whyengineunproven',
            'plugin-version-differs' => 'classicref:whyenginediffers'];
        foreach ($meaning as $code => $key) {
            if (str_contains($problem, $code . ':')) {
                return $problem . ' — ' . get_string($key, 'local_catquizlab');
            }
        }

        return $problem;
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
        // Serialised per experiment (#198 AK01, DoD02): the check and the insert under the locks of target and source,
        // and the database's unique activetarget as the invariant behind it — two concurrent assigns cannot both be
        // stored, whatever the lock factory of the site. The deletion of either experiment takes the same lock
        // (purger): a source cannot go between its check here and the insert, leaving a reference to nothing.
        $locks = self::lock([$targetid, $sourceid]);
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
            self::unlock($locks);
        }
        self::reset_caches();

        return $row;
    }

    /**
     * The locks of the experiments whose references change: assign, revoke and the deletion of an experiment take the
     * same ones, in the order of their ids (no deadlock).
     *
     * @param int[] $experimentids The experiments.
     * @return \core\lock\lock[]
     * @throws \moodle_exception classicref:busy, nothing held.
     */
    public static function lock(array $experimentids): array {
        $factory = self::$lockfactory ?? \core\lock\lock_config::get_lock_factory('local_catquizlab_classicref');
        $ids = array_unique(array_map('intval', $experimentids));
        sort($ids);
        $locks = [];
        foreach ($ids as $id) {
            $lock = $factory->get_lock('experiment-' . $id, self::$lockseconds);
            if ($lock === false) {
                self::unlock($locks);
                throw new \moodle_exception('classicref:busy', 'local_catquizlab');
            }
            $locks[] = $lock;
        }

        return $locks;
    }

    /**
     * Release locks taken with lock(), the last one first.
     *
     * @param \core\lock\lock[] $locks The locks.
     * @return void
     */
    public static function unlock(array $locks): void {
        foreach (array_reverse($locks) as $lock) {
            $lock->release();
        }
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
        // One outcome per assignment (#198 DoD02): the state is read and changed under the lock the deletion and a new
        // assignment take too. A second revocation, by whomever, finds it not active and changes nothing — who, when
        // and why stay those of the first.
        $target = (int) $DB->get_field('local_catquizlab_classicref', 'targetexperimentid', ['id' => $id]);
        $locks = self::lock([$target]);
        try {
            $row = $DB->get_record('local_catquizlab_classicref', ['id' => $id], 'id, status');
            if (!$row || (int) $row->status !== self::ACTIVE) {
                throw new \moodle_exception('classicref:notactive', 'local_catquizlab');
            }
            $DB->update_record('local_catquizlab_classicref', (object) ['id' => $id, 'status' => self::REVOKED,
                'userrevoked' => $userid, 'timerevoked' => time(), 'revokereason' => trim($reason),
                'activetarget' => null]);
        } finally {
            self::unlock($locks);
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
     * The revision of what an experiment's reference rests on, '' without one (#199 AK05): the assignment, the source
     * and the target as the comparison reads them. The runs' counters say that a sitting or a run changed; a definition,
     * a manifest, a setting of the engine's test, a person's profile or the evidence of the engine played under changes
     * without one, and a snapshot made before it would go on showing the pairs of before.
     *
     * @param int $targetid The target experiment.
     * @return string
     */
    public static function revision(int $targetid): string {
        global $DB;

        $row = self::active($targetid);
        if ($row === null) {
            return '';
        }

        return hash('sha256', (string) json_encode([(int) $row->id, (string) $row->compathash,
            self::side_revision((int) $row->sourceexperimentid), self::side_revision($targetid),
            engine_use::fingerprint()]));
    }

    /**
     * What the comparison reads of one side.
     *
     * @param int $experimentid The experiment.
     * @return mixed[]
     */
    protected static function side_revision(int $experimentid): array {
        global $DB;

        $experiment = $DB->get_record(
            'local_catquizlab_experiment',
            ['id' => $experimentid],
            'id, tier, configjson, status, timedeleting'
        );
        $runs = [];
        $records = $DB->get_recordset(
            'local_catquizlab_run',
            ['experimentid' => $experimentid],
            'id ASC',
            'id, cellkey, masterseed, seed, replication, status, manifestjson, timecreated'
        );
        foreach ($records as $run) {
            $runs[(int) $run->id] = hash('sha256', (string) json_encode((array) $run));
        }
        $records->close();
        $ids = array_keys($runs);
        // The pool, the scales, the people: rows a setup writes once and nothing here changes. Their number, their newest
        // and figures of their content, added up in the database: a profile is some kilobytes, and a view asks at each call.
        $content = [
            'local_catquizlab_item' => 'MIN(contentfp) AS a, MAX(contentfp) AS b, MIN(fingerprint) AS c, MAX(fingerprint) AS d',
            'local_catquizlab_scalemap' => 'SUM(catscaleid) AS a, MIN(nodekey) AS b, MAX(nodekey) AS c',
            'local_catquizlab_person' => 'SUM(abilityglobal) AS a, SUM(' . $DB->sql_length('profilejson') . ') AS b,'
                . ' MIN(stratum) AS c, MAX(stratum) AS d',
        ];
        $made = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            foreach ($content as $table => $figures) {
                $made[] = $DB->get_record_sql(
                    "SELECT COUNT(1) AS n, MAX(id) AS last, $figures FROM {{$table}} WHERE runid $insql",
                    $params
                );
            }
        }

        return [$experiment, $runs, run_revision::of($ids), provisioning_check::engine_settings_of($ids), $made];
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
     *     array<string, float>>, compatible: array<int, array<string, bool>>, why: string[], conditions: string[]}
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
            'excluded' => [], 'cells' => [], 'itemscores' => [], 'compatible' => [], 'why' => [], 'conditions' => []];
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
            $facts = self::run_facts((int) $cell['source']);
            $stored = $facts['twins'];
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
                $reason = self::sitting_problem($observation, $compatible, $seen[$twin] ?? 0)
                    ?? self::engine_problem($facts, (int) $observation['attemptid']);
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
                if (!isset($visible[$twin])) {
                    // Two or more sittings, none with a trace: ambiguous too, not a twin nobody speaks of (AK03).
                    $n = $seen[$twin] ?? 0;
                    $out['excluded'][] = ['sourceexperimentid' => $sourceid, 'sourcerunid' => (int) $cell['source'],
                        'sourceattemptid' => null, 'twinid' => $twin, 'replication' => null,
                        'condition' => $cell['condition'], 'reason' => $n > 1 ? 'twin-sat-' . $n . '-times'
                            : ($n === 1 ? 'sitting-without-trace' : 'no-collected-sitting')];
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

        // Why a target sitting has no reference: per condition and twin, and per condition where the whole cell is out.
        foreach ($out['excluded'] as &$excluded) {
            if ($excluded['replication'] === null && preg_match('/\breplication=(\d+)/', $excluded['condition'], $m)) {
                $excluded['replication'] = (int) $m[1];
            }
            $slot = $excluded['condition'] . '|' . (string) ($excluded['twinid'] ?? '');
            $out['why'][$slot] ??= (string) $excluded['reason'];
        }
        unset($excluded);
        foreach ($compat['cells'] as $cell) {
            foreach ($cell['targets'] as $runid) {
                $out['conditions'][(int) $runid] = $cell['condition'];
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
        $targets = [];
        $observed = [];
        $tally = self::tally();
        foreach (mode_detection::sittings($query, $threshold) as $sitting) {
            if ($sitting === null || isset($sitting['reference'])) {
                continue;
            }
            $observed[(int) $sitting['attemptid']] = true;
            self::count($tally, $sitting);
            if (in_array($sitting['role'], mode_detection::TARGETS, true)) {
                $targets[] = $sitting;
            }
        }
        foreach ($targets as $sitting) {
            $key = (string) $sitting['pairkey'];
            [$status, $reason] = self::decide($reference, $sitting, $tally);
            // An own CLASSIC sitting pairs within the experiment, as without a reference: named, and no reference.
            $ref = $status === self::WITHIN ? null : ($reference['sittings'][$key] ?? null);
            yield $base + ['contrast' => $sitting['role'], 'strategy' => $sitting['strategy'],
                'targetrunid' => (int) $sitting['runid'],
                'targetattemptid' => (int) $sitting['attemptid'], 'twinid' => (string) $sitting['twinid'],
                'replication' => self::replication_of((string) $sitting['twinid']),
                'referenceexperimentid' => $ref === null ? null : (int) $ref['reference']['sourceexperimentid'],
                'referencerunid' => $ref === null ? null : (int) $ref['reference']['sourcerunid'],
                'referenceattemptid' => $ref === null ? null : (int) $ref['reference']['sourceattemptid'],
                'pairstatus' => $status, 'pairreason' => $reason];
        }
        // The target sittings no figure can show (no trace, not collected, kept out for their provenance): said, each
        // with its run and twin, so that the denominator is the design's and not that of what happened to be readable.
        $selected = array_filter(
            $query->runs(),
            static fn(array $r): bool => in_array(mode_detection::role((string) $r['strategy']), mode_detection::TARGETS, true)
        );
        foreach (self::unobserved(array_keys($selected), $observed) as $sitting) {
            $run = $selected[$sitting['runid']];
            yield $base + ['contrast' => (string) mode_detection::role((string) $run['strategy']),
                'strategy' => (string) $run['strategy'], 'targetrunid' => $sitting['runid'],
                'targetattemptid' => $sitting['attemptid'], 'twinid' => $sitting['twinid'],
                'replication' => (int) $run['replication'], 'referenceexperimentid' => null, 'referencerunid' => null,
                'referenceattemptid' => null, 'pairstatus' => self::EXCLUDED, 'pairreason' => $sitting['reason']];
        }
        // The reference's side, of this selection only: conditions its runs have, and twins they hold (AK04).
        $conditions = [];
        foreach ($selected as $runid => $run) {
            $conditions[self::condition_of($run)][] = (int) $runid;
        }
        $twins = [];
        foreach ($reference['excluded'] as $excluded) {
            $runs = $conditions[$excluded['condition']] ?? [];
            if ($runs === []) {
                continue;
            }
            if ($excluded['twinid'] !== null) {
                $twins[$excluded['condition']] ??= self::twins_of($runs);
                if (!isset($twins[$excluded['condition']][(string) $excluded['twinid']])) {
                    continue;
                }
            }
            yield $base + ['contrast' => '', 'strategy' => self::STRATEGY, 'targetrunid' => null,
                'targetattemptid' => null, 'twinid' => $excluded['twinid'], 'replication' => $excluded['replication'],
                'referenceexperimentid' => (int) $excluded['sourceexperimentid'],
                'referencerunid' => $excluded['sourcerunid'], 'referenceattemptid' => $excluded['sourceattemptid'],
                'pairstatus' => 'reference-excluded', 'pairreason' => (string) $excluded['reason']];
        }
    }

    /** @var string A target sitting paired with the assigned reference. */
    public const PAIRED = 'paired';

    /** @var string A target sitting paired with its experiment's own CLASSIC sitting, as without a reference. */
    public const WITHIN = 'paired-within';

    /** @var string A target sitting without a CLASSIC partner, with its reason. */
    public const EXCLUDED = 'excluded';

    /**
     * An empty tally of a selection's own sittings (count(), decide()).
     *
     * @return array{own: int[], times: int[]}
     */
    public static function tally(): array {
        return ['own' => [], 'times' => []];
    }

    /**
     * Count one of the selection's own sittings: its valid CLASSIC sittings by key, its valid mode sittings by mode and
     * key.
     *
     * @param int[][] $tally The tally.
     * @param mixed[] $sitting role, pairkey, valid.
     * @return void
     */
    public static function count(array &$tally, array $sitting): void {
        $key = (string) $sitting['pairkey'];
        if (!$sitting['valid'] || $key === '') {
            return;
        }
        if ($sitting['role'] === mode_detection::CLASSIC) {
            $tally['own'][$key] = ($tally['own'][$key] ?? 0) + 1;
        } else if (in_array($sitting['role'], mode_detection::TARGETS, true)) {
            $slot = $sitting['role'] . '|' . $key;
            $tally['times'][$slot] = ($tally['times'][$slot] ?? 0) + 1;
        }
    }

    /**
     * The one decision whether a target sitting has a CLASSIC partner, and why not (#198 AK04/AK05, re-audit 2026122201).
     *
     * The pair list, the export's baseline and its reason, the research package (and through it the R re-analysis) take
     * it from here; the dashboard's comparison pairs exactly the sittings that are PAIRED or WITHIN.
     *
     * @param mixed[] $reference sittings() of the target, a suspended or missing one included.
     * @param mixed[] $sitting role, pairkey, runid, twinid, valid and noclassic (pair_problem(), where it has one).
     * @param int[][] $tally The selection's own sittings (count()).
     * @return array{0: string, 1: string} PAIRED, WITHIN or EXCLUDED, and the reason ('' where paired).
     */
    public static function decide(array $reference, array $sitting, array $tally): array {
        $key = (string) $sitting['pairkey'];
        $own = $tally['own'][$key] ?? 0;
        $times = $tally['times'][$sitting['role'] . '|' . $key] ?? 0;
        $has = $reference['current'] && isset($reference['sittings'][$key]);
        $reason = '';
        if (!$sitting['valid']) {
            $reason = 'target-invalid';
        } else if ($key === '') {
            $reason = 'target-without-twin';
        } else if ($times > 1) {
            $reason = 'target-twin-sat-' . $times . '-times';
        } else if ($own > 1 || $own === 1 && $has) {
            $reason = 'ambiguous-own-classic-sitting';
        } else if ($own === 1) {
            return [self::WITHIN, ''];
        } else if (!$reference['active']) {
            $reason = 'no-classic-sitting-of-twin';
        } else if (!$reference['current']) {
            $reason = 'reference-suspended:' . implode(',', $reference['problems']);
        } else if (!$has) {
            $condition = (string) ($reference['conditions'][(int) $sitting['runid']] ?? '');
            $why = $reference['why'][$condition . '|' . (string) $sitting['twinid']]
                ?? $reference['why'][$condition . '|'] ?? 'no-collected-sitting';
            $reason = 'no-reference-for-twin:' . $why;
        } else if (!empty($sitting['noclassic'])) {
            $reason = (string) $sitting['noclassic'];
        }

        return [$reason === '' ? self::PAIRED : self::EXCLUDED, $reason];
    }

    /**
     * The replication a twin id names, or null.
     *
     * @param string $twinid The twin id (person_generator::twin_id()).
     * @return int|null
     */
    protected static function replication_of(string $twinid): ?int {
        return preg_match('/^r(\d+)-/', $twinid, $m) ? (int) $m[1] : null;
    }

    /**
     * The twins of runs.
     *
     * @param int[] $runids The runs.
     * @return array<string, bool>
     */
    protected static function twins_of(array $runids): array {
        global $DB;

        $out = [];
        foreach (array_chunk($runids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $select = "runid $insql AND twinid IS NOT NULL";
            foreach ($DB->get_fieldset_select('local_catquizlab_person', 'DISTINCT twinid', $select, $params) as $twin) {
                $out[(string) $twin] = true;
            }
        }

        return $out;
    }

    /**
     * The sittings of runs that no observation shows, each with why.
     *
     * @param int[] $runids The target runs of the selection.
     * @param bool[] $observed The sittings shown (attempt id => true).
     * @return \Generator<array{runid: int, attemptid: int, twinid: string, reason: string}>
     */
    protected static function unobserved(array $runids, array $observed): \Generator {
        global $DB;

        foreach (array_chunk($runids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $rows = $DB->get_recordset_sql(
                "SELECT a.id, a.runid, a.status, p.twinid, CASE WHEN a.tracejson IS NULL THEN 0 ELSE 1 END AS hastrace
                   FROM {local_catquizlab_attempt} a
              LEFT JOIN {local_catquizlab_person} p ON p.id = a.personid
                  WHERE a.runid $insql
               ORDER BY a.runid, a.id",
                $params
            );
            foreach ($rows as $row) {
                if (isset($observed[(int) $row->id])) {
                    continue;
                }
                $collected = in_array((int) $row->status, [attempt_scheduler::STATUS_COLLECTED,
                    attempt_scheduler::STATUS_VALIDATED], true);
                yield ['runid' => (int) $row->runid, 'attemptid' => (int) $row->id, 'twinid' => (string) $row->twinid,
                    'reason' => !$collected ? 'target-not-collected:' . attempt_scheduler::status_label((int) $row->status)
                        : ((int) $row->hastrace === 0 ? 'target-without-trace' : 'target-not-observable')];
            }
            $rows->close();
        }
    }

    /** @var array<int, array{twins: int[], engine: int[], shared: bool[]}> Per run and request (run_facts()). */
    protected static array $facts = [];

    /**
     * What the database says of a run's sittings apart from their traces: how many each twin has, the engine attempt of
     * each, and which engine attempts more than one lab sitting names.
     *
     * @param int $runid The run.
     * @return array{twins: int[], engine: int[], shared: bool[]}
     */
    protected static function run_facts(int $runid): array {
        global $DB;

        if (!isset(self::$facts[$runid])) {
            $shared = [];
            $rows = $DB->get_fieldset_sql(
                "SELECT a.engineattemptid
                   FROM {local_catquizlab_attempt} a
                   JOIN {local_catquizlab_attempt} o ON o.engineattemptid = a.engineattemptid AND o.id <> a.id
                  WHERE a.runid = :run AND a.engineattemptid > 0",
                ['run' => $runid]
            );
            foreach ($rows as $id) {
                $shared[(int) $id] = true;
            }
            self::$facts[$runid] = ['twins' => self::sittings_per_twin($runid), 'engine' => array_map(
                'intval',
                $DB->get_records_menu('local_catquizlab_attempt', ['runid' => $runid], '', 'id, engineattemptid')
            ),
                'shared' => $shared];
        }

        return self::$facts[$runid];
    }

    /**
     * Why a sitting's engine attempt is no identity: none, or one another lab sitting names too.
     *
     * @param mixed[][] $facts run_facts() of its run.
     * @param int $attemptid The sitting.
     * @return string|null
     */
    protected static function engine_problem(array $facts, int $attemptid): ?string {
        $engine = $facts['engine'][$attemptid] ?? 0;
        if ($engine <= 0) {
            return 'no-engine-attempt';
        }

        return isset($facts['shared'][$engine]) ? 'engine-attempt-shared:' . $engine : null;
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
    public const PAIR_REASONS = ['twin-not-compatible-in-run', 'target-twin-sat-again-in-run', 'target-engine-attempt',
        'target-answer-without-item-key', 'target-item-key-twice', 'target-score-differs-from-oracle', 'no-common-item',
        'common-item-score-differs'];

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
        // The twin's other sittings in this run count although no trace shows them: which one is the target sitting
        // would be a guess, on this side as on the reference's (re-audit 2026122201 AK03).
        $facts = self::run_facts((int) $sitting['runid']);
        $n = $facts['twins'][(string) $sitting['twinid']] ?? 0;
        if ($n > 1) {
            return 'target-twin-sat-again-in-run:' . $n;
        }
        $engine = self::engine_problem($facts, (int) $observation['attemptid']);
        if ($engine !== null) {
            return 'target-engine-attempt:' . $engine;
        }
        [$problem, $scores] = self::target_scores_checked($observation);
        $common = $scores === null ? null : self::common_items_problem($scores, $reference['itemscores'][$key] ?? []);

        // A common item with two scores is said as that: it names the pair, not only one side of it.
        return $common ?? $problem;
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
        $person = (object) ['id' => (int) ($detail['personid'] ?? 0), 'twinid' => (string) ($detail['twinid'] ?? '')];
        $scores = [];
        $wrong = null;
        foreach (test_flow::steps($detail)['steps'] as $step) {
            $itemkey = (string) ($pairing['items'][(int) $step['questionid']]['itemkey'] ?? '');
            if ($itemkey === '' || $step['fraction'] === null) {
                return ['target-answer-without-item-key', null];
            }
            if (array_key_exists($itemkey, $scores)) {
                return ['target-item-key-twice:' . $itemkey, null];
            }
            $scores[$itemkey] = (float) $step['fraction'];
            // The target's own answers too are the twin's draws, not only those both answered (AK03): a stored score that
            // is not, or that cannot be checked, is no observation of this twin.
            $drawn = results_export::drawn($pairing, $person, (array) ($detail['profile'] ?? []), (int) $step['questionid']);
            if (
                $wrong === null && ($drawn['oraclefraction'] === ''
                    || abs((float) $step['fraction'] - (float) $drawn['oraclefraction']) > 1e-9)
            ) {
                $wrong = $itemkey;
            }
        }

        return [$wrong === null ? null : 'target-score-differs-from-oracle:' . $wrong, $scores];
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
