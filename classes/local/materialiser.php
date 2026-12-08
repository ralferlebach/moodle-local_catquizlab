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
 * Materialiser: turn the pool blueprint into real questions and CAT items.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Materialises the ideal-pool blueprint into questions and engine items (E2.1).
 *
 * {@see self::plan_items()} walks the blueprint (categories → subscales → items),
 * maps each item's subscale to the run's engine scale via the scale map, and
 * emits a flat list of item specs — pure and testable. {@see self::materialise()}
 * plans the pool, renders each item into a multiple-choice question
 * ({@see question_template}), creates it in a question category, and registers it
 * as a CAT item with its parameters ({@see item_registrar}). Creating questions
 * and engine rows needs the engine, so materialisation is a no-op without it.
 */
class materialiser {
    /** @var string The plan contained no items at all. */
    public const REASON_EMPTY_PLAN = 'empty-materialisation-plan';

    /** @var string A Moodle question could not be created. */
    public const REASON_NO_QUESTION = 'question-creation-failed';

    /** @var string Some items did not complete for mixed reasons. */
    public const REASON_INCOMPLETE = 'materialisation-incomplete';

    /** @var int How many individual item errors are kept for diagnosis. */
    public const MAX_RECORDED_ERRORS = 20;

    /**
     * Plan the item specs from a blueprint and a run's scale map.
     *
     * @param array<mixed> $blueprint The pool blueprint (from {@see pool_planner::plan()}).
     * @param array<mixed> $scalemap The run's scale map rows (from {@see scale_provisioner}).
     * @param array<mixed> $options 'model': the public model key driving the item parameters; 'replication': for the
     *      canonical item key (#154), 1 when not given.
     * @return array<array<mixed>> Item specs ready for the template and the registrar.
     */
    public static function plan_items(array $blueprint, array $scalemap, array $options = []): array {
        $index = self::index_scalemap($scalemap);
        $model = model_catalog::normalise((string) ($options['model'] ?? '2pl')) ?? '2pl';
        $replication = max(1, (int) ($options['replication'] ?? 1));
        $enginemodel = model_catalog::engine_key($model);
        $polytomous = model_catalog::is_polytomous($model);

        $specs = [];
        foreach ($blueprint['categories'] ?? [] as $category) {
            foreach ($category['subscales'] ?? [] as $subscale) {
                foreach ($subscale['items'] ?? [] as $item) {
                    // Two placements, deliberately kept apart. The assigned one
                    // is what the engine is told and is what a tagging error
                    // corrupts; the true one stays with the item so the oracle
                    // can still answer against the ability that really governs
                    // it. Collapsing them would neutralise the tagging-error
                    // condition, because a mistagged item would simply become
                    // an item of the other subscale.
                    $truekey = ($item['truecategory'] ?? $category['index'])
                        . ':' . ($item['truesubscale'] ?? $subscale['index']);
                    $assignedkey = ($item['assignedcategory'] ?? $category['index'])
                        . ':' . ($item['assignedsubscale'] ?? $subscale['index']);
                    if (!isset($index[$assignedkey])) {
                        continue;
                    }
                    $mapping = $index[$assignedkey];
                    $truemapping = $index[$truekey] ?? $mapping;

                    $spec = [
                        'catscaleid'         => $mapping['catscaleid'],
                        'contextid'          => $mapping['contextid'],
                        'scalename'          => $mapping['name'],
                        'scalenumber'        => $item['assignedsubscale'] ?? $subscale['index'],
                        'truecatscaleid'     => $truemapping['catscaleid'],
                        'truecategory'       => $item['truecategory'] ?? $category['index'],
                        'truesubscale'       => $item['truesubscale'] ?? $subscale['index'],
                        'mistagged'          => !empty($item['mistagged']),
                        'itemname'           => $item['name'],
                        'itemnumber'         => $item['index'],
                        // The same logical item in every run of this replication and pool condition (#154): from
                        // the blueprint, never from an id a run's provisioning hands out.
                        'itemkey'            => item_identity::key(
                            $replication,
                            $model,
                            (int) ($item['truecategory'] ?? $category['index']),
                            (int) ($item['truesubscale'] ?? $subscale['index']),
                            (int) $item['index']
                        ),
                        'assignedcategory'   => $item['assignedcategory'] ?? $category['index'],
                        // The scale as the blueprint calls it, the same in every run (the engine scale's own name
                        // carries the run, #154).
                        'scalelabel'         => 'K' . ($item['assignedcategory'] ?? $category['index'])
                            . '.' . ($item['assignedsubscale'] ?? $subscale['index']),
                        'model'              => $enginemodel,
                        'publicmodel'        => $model,
                        // The difficulty is the ground truth; storeddifficulty is
                        // what reaches local_catquiz_itemparams. They differ
                        // exactly when a calibration error was injected.
                        'difficulty'         => $item['storeddifficulty'] ?? $item['difficulty'],
                        'truedifficulty'     => $item['difficulty'],
                        'miscalibrated'      => !empty($item['miscalibrated']),
                        'discrimination'     => (float) ($item['discrimination'] ?? 1.0),
                        'guessing'           => (float) ($item['guessing'] ?? 0.0),
                    ];
                    if ($polytomous) {
                        $spec['steps'] = $item['steps'] ?? self::polytomous_steps((float) $spec['difficulty']);
                        $spec['categories'] = (int) ($item['categories'] ?? (count($spec['steps']) + 1));
                    }
                    $specs[] = $spec;
                }
            }
        }
        return $specs;
    }

    /**
     * Materialise a run's pool into questions and CAT items.
     *
     * @param int $runid The run.
     * @param array<mixed> $definition The experiment definition (drives the blueprint).
     * @param array<mixed> $options 'questioncategoryid' (required), 'seed', 'poolseed', 'mutationseed', 'template'.
     * @return array<mixed>|null planned and created counts, or null when unavailable.
     */
    public static function materialise(int $runid, array $definition, array $options = []): ?array {
        global $DB;

        if (!environment::engine_available()) {
            return null;
        }

        $categoryid = (int) ($options['questioncategoryid'] ?? 0);
        $scalemap = self::run_scalemap($runid);
        if ($categoryid <= 0 || $scalemap === []) {
            return null;
        }

        $model = model_catalog::normalise((string) ($definition['model'] ?? '2pl')) ?? '2pl';
        $polytomous = model_catalog::is_polytomous($model);
        $variant = (string) ($definition['pool']['variant'] ?? 'ideal');
        $recipe = (array) ($definition['pool']['recipe'] ?? []);
        $poolseed = (int) ($options['poolseed'] ?? $options['seed'] ?? 42);
        $mutationseed = (int) ($options['mutationseed'] ?? $poolseed);

        // Plan the ideal pool, then mutate it. Before this, mutate() was never
        // called at runtime, so a robustness cell ran on the ideal pool and
        // still reported success — the condition existed only in the cell key.
        $blueprint = pool_planner::plan($definition, $poolseed);
        $blueprint = pool_mutator::mutate($blueprint, $variant, $recipe, $mutationseed);

        $replication = (int) ($options['replication']
            ?? $DB->get_field('local_catquizlab_run', 'replication', ['id' => $runid]) ?: 1);
        $specs = self::plan_items($blueprint, $scalemap, ['model' => $model, 'replication' => $replication]);

        // An empty plan is a failure whatever the variant. The ideal pool used
        // to be exempt, which meant a run whose blueprint or scale map produced
        // nothing at all was reported as a good run with zero items.
        if ($specs === []) {
            return [
                'planned'              => 0,
                'questionscreated'     => 0,
                'itemsregistered'      => 0,
                'parametersregistered' => 0,
                'enginevisible'        => 0,
                'faileditems'          => 0,
                'created'              => 0,
                'variant'              => $variant,
                'model'                => $model,
                'failed'               => true,
                'reason'               => self::REASON_EMPTY_PLAN,
                'errors'               => [],
            ];
        }

        // A run that is already fully materialised keeps its pool. Without this
        // a second provisioning built the whole pool again: six more questions,
        // six more engine items, and a ground truth describing twice as many
        // items as the run actually used.
        $existing = self::existing_pool($runid, count($specs), $options['verify'] ?? true);
        if ($existing !== null) {
            return $existing;
        }

        $poolid = self::record_pool($runid, $variant, $recipe, $poolseed, $mutationseed);
        if ($poolid > 0) {
            // The category now, not only at the end: a materialisation that does not get there leaves questions whose
            // category the lab must know to find them again (unrecorded_questions(), #186 AK02).
            $DB->set_field('local_catquizlab_pool', 'questioncategoryid', $categoryid, ['id' => $poolid]);
        }
        $template = $options['template'] ?? null;
        $verify = (bool) ($options['verify'] ?? true);

        // Items written per scale, checked against the engine once the scale is
        // complete.
        $pending = [];

        $counts = [
            'planned'              => count($specs),
            'questionscreated'     => 0,
            'itemsregistered'      => 0,
            'parametersregistered' => 0,
            'enginevisible'        => 0,
            'faileditems'          => 0,
        ];
        $errors = [];
        // Key => fingerprint of every item that made it into the pool, for the pool's fingerprint (#154).
        $poolitems = [];

        foreach ($specs as $spec) {
            // The run travels with the spec so the question can carry an ID
            // number that is unique within its shared question category.
            $rendered = question_template::render(
                $spec + ['polytomous' => $polytomous, 'runid' => $runid],
                $template
            );
            $spec += item_identity::fingerprints($spec, $rendered);
            $questionid = self::create_question($categoryid, $rendered);
            if ($questionid <= 0) {
                $counts['faileditems']++;
                $errors = self::record_error($errors, [
                    'itemname' => $spec['itemname'] ?? '',
                    'reason'   => self::REASON_NO_QUESTION,
                ]);
                continue;
            }
            $counts['questionscreated']++;

            // The engine's verdict is binding. Counting an item before it is
            // registered — as this did — turned "a question row exists" into
            // "the CAT engine can play this item", which are different claims.
            $outcome = cat_item_provisioner::provision(
                $questionid,
                (int) $spec['catscaleid'],
                (int) $spec['contextid'],
                $spec,
                // Not per item: asking the engine once per item is where about
                // thirty-nine queries each came from, and a pool of fourteen
                // thousand cost half a million. The same question is asked once
                // per scale below, and its answer names the items that are
                // missing — so nothing about locating a failure is given up.
                ['verify' => false]
            );

            $pending[(int) $spec['catscaleid'] . ':' . (int) $spec['contextid']][$questionid] = $spec;

            if ($outcome['itemid'] !== null) {
                $counts['itemsregistered']++;
            }
            if ($outcome['paramid'] !== null) {
                $counts['parametersregistered']++;
            }

            if (!$outcome['ok']) {
                $counts['faileditems']++;
                $errors = self::record_error($errors, [
                    'itemname'    => $spec['itemname'] ?? '',
                    'questionid'  => $questionid,
                    'catscaleid'  => (int) $spec['catscaleid'],
                    'reason'      => (string) $outcome['reason'],
                    'engineerror' => $outcome['engineerror'],
                ]);
                continue;
            }

            $counts['enginevisible']++;
            // Ground truth is written only for an item the engine can actually
            // retrieve, so an audit row never describes an item that is not
            // part of the realised pool.
            self::record_ground_truth($runid, $poolid, $questionid, $spec);
            $poolitems[$spec['itemkey']] = $spec['fingerprint'];
        }

        // The labels, written together now that every question exists.
        self::flush_idnumbers();

        // The pools' revisions, once, now that every item and its parameters are written (#186 AK04): scoped to this
        // run's context and scales. Until 0.7.95 every item purged every pool revision of the installation, and a
        // parallel materialisation of another run lost the race below to it.
        $bycontext = [];
        foreach (array_keys($pending) as $key) {
            [$catscaleid, $contextid] = array_map('intval', explode(':', $key));
            $bycontext[$contextid][] = $catscaleid;
        }
        foreach (cat_item_provisioner::$legacyinvalidation ? [] : $bycontext as $contextid => $scaleids) {
            cat_item_provisioner::pools_changed($contextid, $scaleids);
        }

        // And the engine's verdict, asked once per scale rather than once per
        // item. The answer names the items it cannot see, so nothing about
        // locating a failure is given up for the saving. An answer the engine
        // could not give is said as such, with its exception — never "not visible".
        $diagnostics = [];
        if ($verify) {
            foreach ($pending as $key => $specs) {
                [$catscaleid, $contextid] = array_map('intval', explode(':', $key));

                cat_item_provisioner::forget_visible_items();
                $answer = cat_item_provisioner::visibility($catscaleid, $contextid);
                $visible = $answer['items'];

                $seen = [];
                foreach ($visible as $item) {
                    $id = is_object($item)
                        ? ($item->questionid ?? $item->id ?? 0)
                        : (int) ($item['questionid'] ?? 0);
                    $seen[(int) $id] = true;
                }

                $missing = [];
                foreach ($specs as $questionid => $spec) {
                    if (isset($seen[$questionid])) {
                        continue;
                    }
                    $missing[] = $questionid;

                    $counts['faileditems']++;
                    $counts['enginevisible'] = max(0, $counts['enginevisible'] - 1);
                    $errors = self::record_error($errors, [
                        'itemname'    => $spec['itemname'] ?? '',
                        'questionid'  => $questionid,
                        'catscaleid'  => $catscaleid,
                        'reason'      => $answer['ok'] ? cat_item_provisioner::REASON_NOT_VISIBLE
                            : cat_item_provisioner::REASON_VISIBILITY_UNAVAILABLE,
                        'engineerror' => $answer['error'],
                    ]);
                }
                if ($missing !== [] || !$answer['ok'] || $answer['tries'] > 1) {
                    // Reproducible: which pool, as the engine computes it, what was expected, what came back, and the
                    // engine's own exception (#186 AK04).
                    [$root, $revision] = cat_item_provisioner::pool_identity($catscaleid, $contextid);
                    $diagnostics[] = [
                        'catscaleid' => $catscaleid, 'contextid' => $contextid, 'root' => $root, 'revision' => $revision,
                        'expected' => count($specs), 'delivered' => count($visible), 'missing' => count($missing),
                        'missingsample' => array_slice($missing, 0, 10), 'ok' => $answer['ok'],
                        'errorcode' => $answer['errorcode'], 'error' => $answer['error'],
                        'transient' => $answer['transient'], 'tries' => $answer['tries'],
                    ];
                }
            }
        }

        if ($poolid > 0) {
            $DB->set_field('local_catquizlab_pool', 'itemcount', $counts['enginevisible'], ['id' => $poolid]);
            $DB->set_field('local_catquizlab_pool', 'questioncategoryid', $categoryid, ['id' => $poolid]);
            $DB->set_field(
                'local_catquizlab_pool',
                'fingerprint',
                item_identity::pool_fingerprint($poolitems),
                ['id' => $poolid]
            );
        }

        $failed = $counts['faileditems'] > 0 || $counts['enginevisible'] !== $counts['planned'];
        $reason = $failed ? self::failure_reason($counts, $errors) : null;
        if (
            $failed && $reason === cat_item_provisioner::REASON_NOT_VISIBLE
            && array_filter($diagnostics, static fn(array $d): bool => !$d['ok']) !== []
        ) {
            // The engine could not answer for some scale: that is the reason, not "not visible" (#186 AK04).
            $reason = cat_item_provisioner::REASON_VISIBILITY_UNAVAILABLE;
        }

        return $counts + [
            'diagnostics' => $diagnostics,
            // Kept so existing readers of the old key keep working; it now
            // means "items the engine can retrieve", which is what a caller
            // asking "how many were created" actually wants to know.
            'created' => $counts['enginevisible'],
            'variant' => $variant,
            'poolid'  => $poolid,
            'model'   => $model,
            'failed'  => $failed,
            'reason'  => $reason,
            'errors'  => $errors,
        ];
    }

    /**
     * Record the lab's item name on the question, as its ID number.
     *
     * Without this the item name lives only in the lab's own table: a question
     * exported to another site, or simply looked at in the question bank, could
     * not be traced back to the item it represents. The ID number is where
     * Moodle keeps exactly that kind of external identifier, and it travels
     * with the question through XML export and import.
     *
     * It has to be unique within the question category, and several runs share
     * one category, so the run id is part of it.
     *
     * @param int $questionid The question.
     * @param string $idnumber The identifier to record.
     * @return void
     */
    protected static function set_idnumber(int $questionid, string $idnumber): void {
        global $DB;

        $entryid = $DB->get_field_sql(
            'SELECT qv.questionbankentryid
               FROM {question_versions} qv
              WHERE qv.questionid = :questionid',
            ['questionid' => $questionid]
        );
        if (!$entryid) {
            return;
        }

        // A collision would fail the insert, and an item without an ID number
        // is better than a materialisation that stops over a label.
        $entry = $DB->get_record('question_bank_entries', ['id' => $entryid]);
        if (!$entry) {
            return;
        }
        $taken = $DB->record_exists_select(
            'question_bank_entries',
            'questioncategoryid = :cat AND idnumber = :idnumber AND id <> :id',
            ['cat' => $entry->questioncategoryid, 'idnumber' => $idnumber, 'id' => $entry->id]
        );
        if ($taken) {
            return;
        }

        $DB->set_field('question_bank_entries', 'idnumber', $idnumber, ['id' => $entry->id]);
    }

    /**
     * The result of a run whose pool exists already, complete or not.
     *
     * Completeness is judged the same way a fresh materialisation is: every
     * recorded item must still be retrievable through the engine's own path.
     * A pool that only half exists fails the stage (#186 AK02): it is neither
     * trusted nor built a second time on top of itself.
     *
     * @param int $runid The run.
     * @param int $planned How many items the plan calls for.
     * @param bool $verify Whether to check engine visibility.
     * @return array<mixed>|null The stage result, or null when nothing of a pool exists yet.
     */
    protected static function existing_pool(int $runid, int $planned, bool $verify): ?array {
        global $DB;

        // The engine's answer is cached per request, and this check runs after
        // items may have been written. Asking from a stale list would report a
        // pool as visible that the engine has not seen yet.
        cat_item_provisioner::forget_visible_items();

        $items = $DB->get_records('local_catquizlab_item', ['runid' => $runid]);
        if ($items === []) {
            // No item recorded — but a materialisation that died after a question and before its item left questions
            // of this run (re-audit 03.12.2026 §3.5): not a pool to build on top of (it would be there twice), a half
            // pool. The Continue's reset removes exactly those (unrecorded_questions(), by the run's ID number prefix in
            // the lab's categories); nothing else is touched.
            $unrecorded = self::unrecorded_questions($runid);
            if ($unrecorded === []) {
                return null;
            }

            return ['planned' => $planned, 'questionscreated' => count($unrecorded), 'itemsregistered' => 0,
                'parametersregistered' => 0, 'enginevisible' => 0, 'faileditems' => $planned, 'created' => 0,
                'variant' => 'ideal', 'poolid' => 0, 'model' => '', 'failed' => true, 'reason' => self::REASON_INCOMPLETE,
                'errors' => [], 'diagnostics' => [], 'reused' => true, 'unrecorded' => count($unrecorded)];
        }
        $pool = $DB->get_records('local_catquizlab_pool', ['runid' => $runid], 'id DESC', '*', 0, 1);
        $pool = $pool !== [] ? reset($pool) : null;
        $pool = $pool instanceof \stdClass ? $pool : null;
        $result = [
            'planned'              => $planned,
            'questionscreated'     => count($items),
            'itemsregistered'      => count($items),
            'parametersregistered' => count($items),
            'enginevisible'        => 0,
            'faileditems'          => 0,
            'created'              => 0,
            'variant'              => $pool !== null ? (string) $pool->variant : 'ideal',
            'poolid'               => $pool !== null ? (int) $pool->id : 0,
            'model'                => (string) reset($items)->model,
            'failed'               => false,
            'reason'               => null,
            'errors'               => [],
            'diagnostics'          => [],
            'reused'               => true,
        ];

        // A pool that only half exists is not built a second time on top of itself (#186 AK02: "no duplicate
        // objects"): until 0.7.95 it was, and the run had its first half twice. It fails the stage, saying so; the
        // experiment's Continue resets what of it exists, and the next setup builds it whole.
        if (count($items) !== $planned || $planned === 0) {
            return ['failed' => true, 'reason' => self::REASON_INCOMPLETE, 'faileditems' => abs($planned - count($items))]
                + $result;
        }

        $visible = 0;
        $unanswered = [];
        if ($verify) {
            // Once per scale, as the materialisation itself asks (#186 DoD03: no question per item).
            $byscale = [];
            foreach ($items as $item) {
                $byscale[(int) $item->assignedcatscaleid . ':' . self::context_of_item($item)][] = (int) $item->questionid;
            }
            foreach ($byscale as $key => $questionids) {
                [$catscaleid, $contextid] = array_map('intval', explode(':', $key));
                $answer = cat_item_provisioner::visibility($catscaleid, $contextid);
                $seen = [];
                foreach ($answer['items'] as $record) {
                    $seen[(int) ($record->componentid ?? $record->id ?? 0)] = true;
                }
                foreach ($questionids as $questionid) {
                    $visible += isset($seen[$questionid]) ? 1 : 0;
                }
                if (!$answer['ok']) {
                    [$root, $revision] = cat_item_provisioner::pool_identity($catscaleid, $contextid);
                    $unanswered[] = ['catscaleid' => $catscaleid, 'contextid' => $contextid, 'ok' => false,
                        'errorcode' => $answer['errorcode'], 'error' => $answer['error'], 'tries' => $answer['tries'],
                        'transient' => $answer['transient'], 'root' => $root, 'revision' => $revision,
                        'expected' => count($questionids), 'delivered' => 0];
                }
            }
        } else {
            $visible = $planned;
        }

        if ($visible !== $planned) {
            return ['failed' => true, 'enginevisible' => $visible, 'faileditems' => $planned - $visible,
                'reason' => $unanswered !== [] ? cat_item_provisioner::REASON_VISIBILITY_UNAVAILABLE
                    : cat_item_provisioner::REASON_NOT_VISIBLE, 'diagnostics' => $unanswered] + $result;
        }

        return ['enginevisible' => $planned, 'created' => $planned] + $result;
    }

    /**
     * Questions of a run that no item of it records (#186 AK02): created by a materialisation that failed after the
     * question and before its item — found by the run's ID number prefix (question_template::idnumber(), "r<run>-"), in
     * the question categories the lab's pools use. Nothing outside those categories is looked at.
     *
     * @param int $runid The run.
     * @return int[] Question ids.
     */
    public static function unrecorded_questions(int $runid): array {
        global $DB;

        $dbman = $DB->get_manager();
        if ($runid <= 0 || !$dbman->table_exists('local_catquizlab_pool') || !$dbman->table_exists('question_bank_entries')) {
            return [];
        }
        $categories = array_values(array_filter(array_map('intval', $DB->get_fieldset_sql(
            'SELECT DISTINCT questioncategoryid FROM {local_catquizlab_pool} WHERE questioncategoryid > 0'
        ))));
        if ($categories === []) {
            return [];
        }
        [$catsql, $params] = $DB->get_in_or_equal($categories, SQL_PARAMS_NAMED, 'uqc');
        $ids = array_map('intval', $DB->get_fieldset_sql(
            "SELECT qv.questionid
               FROM {question_bank_entries} qbe
               JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id
              WHERE qbe.questioncategoryid {$catsql} AND " . $DB->sql_like('qbe.idnumber', ':prefix', false) . "
                AND NOT EXISTS (SELECT 1 FROM {local_catquizlab_item} i WHERE i.questionid = qv.questionid)",
            $params + ['prefix' => $DB->sql_like_escape('r' . $runid . '-') . '%']
        ));

        return array_values(array_unique($ids));
    }

    /**
     * The CAT context an already-materialised item lives in.
     *
     * @param \stdClass $item The ground-truth row.
     * @return int
     */
    protected static function context_of_item(\stdClass $item): int {
        global $DB;

        $row = $DB->get_record('local_catquiz_items', [
            'componentid'   => (int) $item->questionid,
            'componentname' => 'question',
            'catscaleid'    => (int) $item->assignedcatscaleid,
        ]);

        return $row ? (int) $row->contextid : 0;
    }

    /**
     * The reason that best describes a failed materialisation.
     *
     * The first broken link in the chain is the useful one: knowing that the
     * questions were created but nothing was registered points at the engine
     * boundary, while "0 visible" alone does not.
     *
     * @param array<mixed> $counts The stage counters.
     * @param array<mixed> $errors The recorded item errors.
     * @return string
     */
    protected static function failure_reason(array $counts, array $errors): string {
        if ($counts['questionscreated'] < $counts['planned']) {
            return self::REASON_NO_QUESTION;
        }
        if ($counts['itemsregistered'] < $counts['planned']) {
            return cat_item_provisioner::REASON_ASSIGNMENT;
        }
        if ($counts['parametersregistered'] < $counts['planned']) {
            return cat_item_provisioner::REASON_PARAMETERS;
        }
        if ($counts['enginevisible'] < $counts['planned']) {
            return cat_item_provisioner::REASON_NOT_VISIBLE;
        }

        return $errors[0]['reason'] ?? self::REASON_INCOMPLETE;
    }

    /**
     * Append an item error, keeping the list bounded.
     *
     * A run of 2500 items can fail 2500 times for the same reason; the first
     * few plus the total tell a reader everything the full list would.
     *
     * @param array<mixed> $errors The errors so far.
     * @param array<mixed> $error The error to add.
     * @return array<mixed>
     */
    protected static function record_error(array $errors, array $error): array {
        if (count($errors) < self::MAX_RECORDED_ERRORS) {
            $errors[] = $error;
        }

        return $errors;
    }

    /**
     * Record the realised pool of a run.
     *
     * The pool table used to be schema-only. Writing the variant, its recipe
     * and both seeds here is what makes a robustness condition auditable after
     * the fact: without it, "this cell ran on a gappy pool" is a claim about
     * the cell key rather than about the items that were played.
     *
     * @param int $runid The run.
     * @param string $variant The pool variant.
     * @param array<mixed> $recipe The variant recipe, defaults already applied.
     * @param int $poolseed Seed of the ideal blueprint.
     * @param int $mutationseed Seed of the mutation.
     * @return int The pool row id.
     */
    protected static function record_pool(
        int $runid,
        string $variant,
        array $recipe,
        int $poolseed,
        int $mutationseed
    ): int {
        global $DB;

        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]);
        $now = time();

        return (int) $DB->insert_record('local_catquizlab_pool', (object) [
            'experimentid'       => $experimentid,
            'runid'              => $runid,
            'variant'            => $variant,
            'recipejson'         => json_encode(
                pool_mutator::apply_recipe_defaults($variant, $recipe),
                JSON_UNESCAPED_SLASHES
            ),
            'poolseed'           => $poolseed,
            'mutationseed'       => $mutationseed,
            'itemcount'          => 0,
            'scaleid'            => null,
            'questioncategoryid' => null,
            'timecreated'        => $now,
            'timemodified'       => $now,
        ]);
    }

    /**
     * Record one item's ground truth alongside the engine's view of it.
     *
     * @param int $runid The run.
     * @param int $poolid The realised pool.
     * @param int $questionid The generated question.
     * @param array<mixed> $spec The item spec from {@see self::plan_items()}.
     * @return void
     */
    protected static function record_ground_truth(int $runid, int $poolid, int $questionid, array $spec): void {
        global $DB;

        $DB->insert_record('local_catquizlab_item', (object) [
            'runid'              => $runid,
            'poolid'             => $poolid,
            'questionid'         => $questionid,
            'itemname'           => (string) $spec['itemname'],
            'model'              => (string) $spec['model'],
            'truedifficulty'     => (float) $spec['truedifficulty'],
            'storeddifficulty'   => (float) $spec['difficulty'],
            'discrimination'     => (float) $spec['discrimination'],
            'guessing'           => (float) $spec['guessing'],
            'stepsjson'          => isset($spec['steps']) ? json_encode($spec['steps']) : null,
            'truecatscaleid'     => (int) $spec['truecatscaleid'],
            'assignedcatscaleid' => (int) $spec['catscaleid'],
            'truecategory'       => (int) $spec['truecategory'],
            'truesubscale'       => (int) $spec['truesubscale'],
            'miscalibrated'      => !empty($spec['miscalibrated']) ? 1 : 0,
            'mistagged'          => !empty($spec['mistagged']) ? 1 : 0,
            'itemkey'            => $spec['itemkey'] ?? null,
            'contentfp'          => $spec['contentfp'] ?? null,
            'fingerprint'        => $spec['fingerprint'] ?? null,
            'timecreated'        => time(),
        ]);
    }

    /**
     * The recorded ground truth of a question, or null when it is not a lab item.
     *
     * @param int $questionid The question.
     * @param int|null $runid Restrict to one run when known.
     * @return \stdClass|null
     */
    public static function ground_truth_for_question(int $questionid, ?int $runid = null): ?\stdClass {
        global $DB;

        $conditions = ['questionid' => $questionid];
        if ($runid !== null) {
            $conditions['runid'] = $runid;
        }
        $record = $DB->get_records('local_catquizlab_item', $conditions, 'id DESC', '*', 0, 1);

        return $record ? reset($record) : null;
    }

    /**
     * Ordered category thresholds around an item difficulty (a 4-category default).
     *
     * @param float $difficulty The item difficulty b.
     * @return float[] Ascending step thresholds [b-1, b, b+1].
     */
    public static function polytomous_steps(float $difficulty): array {
        return [
            round($difficulty - 1.0, 5),
            round($difficulty, 5),
            round($difficulty + 1.0, 5),
        ];
    }

    /**
     * Index the scale map by "categoryindex:subscaleindex" for subscale rows.
     *
     * @param array<mixed> $scalemap The scale map rows.
     * @return array<string, array<mixed>> The lookup.
     */
    protected static function index_scalemap(array $scalemap): array {
        $index = [];
        foreach ($scalemap as $row) {
            $isubscale = ($row['level'] ?? null) === scale_provisioner::LEVEL_SUBSCALE;
            if ($isubscale && $row['categoryindex'] !== null && $row['subscaleindex'] !== null) {
                $index[$row['categoryindex'] . ':' . $row['subscaleindex']] = $row;
            }
        }
        return $index;
    }

    /**
     * Read a run's scale map rows as arrays.
     *
     * @param int $runid The run.
     * @return array<array<mixed>>
     */
    protected static function run_scalemap(int $runid): array {
        global $DB;

        $rows = $DB->get_records('local_catquizlab_scalemap', ['runid' => $runid]);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'level'         => (int) $row->level,
                'categoryindex' => $row->categoryindex === null ? null : (int) $row->categoryindex,
                'subscaleindex' => $row->subscaleindex === null ? null : (int) $row->subscaleindex,
                'catscaleid'    => (int) $row->catscaleid,
                'contextid'     => (int) $row->contextid,
                'name'          => (string) $row->name,
            ];
        }
        return $out;
    }

    /**
     * Create a multiple-choice question from rendered template output.
     *
     * Uses the qtype_multichoice save path. The category's context is taken from
     * the question category; this is the step most likely to need tuning to a
     * specific instance's question-bank layout.
     *
     * @param int $categoryid The target question category id.
     * @param array $rendered The rendered question (name, questiontext, single, answers).
     * @return int The new question id, or 0 on failure.
     */
    /** @var array<int, \stdClass|null> Question categories already fetched this request. */
    protected static $categorycache = [];

    /** @var array<int, string> ID numbers waiting to be written in one pass. */
    protected static $pendingidnumbers = [];

    /**
     * Write the deferred ID numbers, in as few queries as the shape allows.
     *
     * @return int How many were written.
     */
    protected static function flush_idnumbers(): int {
        global $DB;

        if (self::$pendingidnumbers === []) {
            return 0;
        }

        $questionids = array_keys(self::$pendingidnumbers);
        [$insql, $params] = $DB->get_in_or_equal($questionids, SQL_PARAMS_NAMED, 'q');

        // One join for every question instead of two lookups each.
        $entries = $DB->get_records_sql(
            'SELECT qv.questionid, qbe.id AS entryid, qbe.questioncategoryid
               FROM {question_versions} qv
               JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
              WHERE qv.questionid ' . $insql,
            $params
        );

        // And one read of the labels already taken in those categories, rather
        // than asking per question.
        $categoryids = [];
        foreach ($entries as $entry) {
            $categoryids[(int) $entry->questioncategoryid] = true;
        }

        $taken = [];
        if ($categoryids !== []) {
            [$catsql, $catparams] = $DB->get_in_or_equal(array_keys($categoryids), SQL_PARAMS_NAMED, 'c');
            $existing = $DB->get_records_select(
                'question_bank_entries',
                'questioncategoryid ' . $catsql . ' AND idnumber IS NOT NULL',
                $catparams,
                '',
                'id, questioncategoryid, idnumber'
            );

            foreach ($existing as $row) {
                $taken[$row->questioncategoryid . ':' . $row->idnumber] = (int) $row->id;
            }
        }

        $written = 0;
        foreach (self::$pendingidnumbers as $questionid => $idnumber) {
            $entry = $entries[$questionid] ?? null;
            if (!$entry instanceof \stdClass) {
                continue;
            }

            // A collision would fail the write, and an item without an ID
            // number is better than a materialisation that stops over a label.
            $key = $entry->questioncategoryid . ':' . $idnumber;
            if (isset($taken[$key]) && $taken[$key] !== (int) $entry->entryid) {
                continue;
            }

            $DB->set_field('question_bank_entries', 'idnumber', $idnumber, ['id' => $entry->entryid]);
            $taken[$key] = (int) $entry->entryid;
            $written++;
        }

        self::$pendingidnumbers = [];

        return $written;
    }

    /**
     * Create one multiple-choice question in a category.
     *
     * @param int $categoryid The question category.
     * @param array<mixed> $rendered Name, question text, answers and ID number.
     * @return int The question id, or 0 when it could not be made.
     */
    protected static function create_question(int $categoryid, array $rendered): int {
        global $USER, $DB, $CFG;

        // Moodle autoloads question_bank only where something has already
        // pulled the question library in. A web request usually has; a CLI run,
        // a scheduled task and a web service have not, so materialising from
        // the command line died on a missing class rather than on anything to
        // do with the pool.
        require_once($CFG->libdir . '/questionlib.php');

        // The same category for every item on a scale, fetched once per item
        // before. One query each is not much and twenty thousand of them is.
        if (!array_key_exists($categoryid, self::$categorycache)) {
            self::$categorycache[$categoryid] = $DB->get_record('question_categories', ['id' => $categoryid])
                ?: null;
        }

        $category = self::$categorycache[$categoryid];
        if (!$category) {
            return 0;
        }

        $form = (object) [
            'category'                 => $categoryid,
            'name'                     => $rendered['name'],
            'questiontext'             => ['text' => $rendered['questiontext'], 'format' => FORMAT_HTML],
            'generalfeedback'          => ['text' => '', 'format' => FORMAT_HTML],
            'defaultmark'              => 1.0,
            'penalty'                  => 0.3333333,
            'single'                   => $rendered['single'] ? 1 : 0,
            'shuffleanswers'           => 0,
            'answernumbering'          => 'abc',
            'correctfeedback'          => ['text' => '', 'format' => FORMAT_HTML],
            'partiallycorrectfeedback' => ['text' => '', 'format' => FORMAT_HTML],
            'incorrectfeedback'        => ['text' => '', 'format' => FORMAT_HTML],
            'answer'                   => [],
            'fraction'                 => [],
            'feedback'                 => [],
        ];
        foreach ($rendered['answers'] as $answer) {
            $form->answer[] = ['text' => $answer['text'], 'format' => FORMAT_HTML];
            $form->fraction[] = (string) $answer['fraction'];
            $form->feedback[] = ['text' => '', 'format' => FORMAT_HTML];
        }

        $question = (object) [
            'category'  => $categoryid,
            'qtype'     => 'multichoice',
            'createdby' => $USER->id ?? 0,
            'contextid' => $category->contextid,
        ];

        $saved = \question_bank::get_qtype('multichoice')->save_question($question, $form);
        $questionid = (int) ($saved->id ?? 0);

        if ($questionid > 0 && !empty($rendered['idnumber'])) {
            // Deferred: four queries per item to write a label, when the labels
            // can be written together once the questions exist.
            self::$pendingidnumbers[$questionid] = (string) $rendered['idnumber'];
        }

        return $questionid;
    }
}
