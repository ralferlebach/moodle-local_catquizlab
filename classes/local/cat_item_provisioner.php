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
 * The boundary between the lab and the CAT engine.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Registers questions as usable CAT items, and proves that they are.
 *
 * The lab used to define "materialised" as "a Moodle question row exists and we
 * wrote something into the engine's tables". That is not the same claim. An
 * insert succeeding says nothing about whether local_catquiz can retrieve the
 * item afterwards, and the engine can refuse an assignment outright — it does
 * so, for instance, when the item already belongs to a related parent or
 * subscale. A run could therefore report success while the CAT manager showed
 * no questions at all for its scales.
 *
 * So this class draws the boundary in one place and holds it to the engine's
 * own contract:
 *
 * - assignment goes through catscale::add_or_update_testitem_to_scale() and its
 *   result is binding; an err() is a failure, not a hint,
 * - the item parameters are written and activated,
 * - and the item is then looked up again through the same retrieval path the
 *   CAT manager and the test strategy use.
 *
 * Only an item that survives all three counts as materialised. Everything else
 * is reported with the step it failed at, so a broken installation can be
 * diagnosed without comparing tables by hand.
 */
class cat_item_provisioner {
    /** @var string The engine is not installed. */
    public const REASON_NO_ENGINE = 'engine-not-available';

    /** @var string The engine refused to assign the question to the scale. */
    public const REASON_ASSIGNMENT = 'engine-item-registration-failed';

    /** @var string The item row could not be located after assignment. */
    public const REASON_NO_ITEM_ROW = 'engine-item-row-missing';

    /** @var string The item parameters could not be stored or activated. */
    public const REASON_PARAMETERS = 'engine-itemparams-failed';

    /** @var string The item is not retrievable through the engine's own path. */
    public const REASON_NOT_VISIBLE = 'engine-item-not-visible';

    /**
     * Register one question as a fully usable CAT item.
     *
     * @param int $questionid The Moodle question id.
     * @param int $catscaleid The engine scale the item belongs to.
     * @param int $contextid The engine CAT context.
     * @param array<mixed> $params The item parameters (see {@see item_registrar::build_itemparam()}).
     * @param array<mixed> $options 'verify' (default true) runs the retrieval check.
     * @return array{ok: bool, itemid: ?int, paramid: ?int, reason: ?string,
     *               questionid: int, catscaleid: int, engineerror: ?string}
     */
    public static function provision(
        int $questionid,
        int $catscaleid,
        int $contextid,
        array $params,
        array $options = []
    ): array {
        global $DB;

        $result = [
            'ok'          => false,
            'itemid'      => null,
            'paramid'     => null,
            'reason'      => null,
            'questionid'  => $questionid,
            'catscaleid'  => $catscaleid,
            'engineerror' => null,
        ];

        if (!environment::engine_available() || !class_exists('\local_catquiz\catscale')) {
            return ['reason' => self::REASON_NO_ENGINE] + $result;
        }

        // Step 1: the assignment, and its verdict.
        $assignment = self::assign($catscaleid, $questionid);
        if (!$assignment['ok']) {
            return [
                'reason'      => self::REASON_ASSIGNMENT,
                'engineerror' => $assignment['error'],
            ] + $result;
        }

        // Step 2: the item row the parameters attach to. The engine's API
        // returns its id, which is preferred over looking it up again.
        $itemid = $assignment['itemid'] ?? self::find_item($questionid, $catscaleid);
        if ($itemid === null) {
            return ['reason' => self::REASON_NO_ITEM_ROW] + $result;
        }
        $result['itemid'] = $itemid;

        // Step 3: the parameters, written once per item and context so a retry
        // cannot leave several competing sets behind with the active one
        // decided by whichever run went last.
        try {
            $paramid = self::write_parameters($itemid, $questionid, $contextid, $params);
        } catch (\Throwable $e) {
            return ['reason' => self::REASON_PARAMETERS, 'engineerror' => $e->getMessage()] + $result;
        }
        if ($paramid === null) {
            return ['reason' => self::REASON_PARAMETERS] + $result;
        }
        $result['paramid'] = $paramid;

        $DB->update_record('local_catquiz_items', (object) [
            'id'            => $itemid,
            'activeparamid' => $paramid,
            'contextid'     => $contextid,
        ]);

        // The revision of this item's pool, now that its parameters are written (#186 AK04): the engine's own
        // assignment bumped it before the parameters existed. Scoped to the item's context and scale — until 0.7.95
        // this purged every pool revision of the installation after every item ('changesintestitems'), and a parallel
        // materialisation of another run saw the revision of its own pool change under every load, until the engine
        // gave up with "poolunstable" (CLARA 02.12.2026, runs 133–137). A materialisation writes many items and asks
        // once per scale afterwards (verify false): it marks the revisions once, after all writes (materialiser).
        if (self::$legacyinvalidation) {
            self::purge_item_caches();
        } else if ((bool) ($options['verify'] ?? true)) {
            self::pools_changed($contextid, [$catscaleid]);
        }

        // And our own list with it. Holding the engine's answer for the request
        // is what makes checking a large pool affordable; holding it across the
        // write that changes the answer is what made "planned 6, visible 2"
        // come back as "planned 120, visible 6".
        self::forget_visible_items();

        // Step 4: the proof. Counting rows in local_catquiz_items would miss
        // exactly the inconsistencies this check exists to catch.
        if ((bool) ($options['verify'] ?? true) && !self::is_visible($questionid, $catscaleid, $contextid)) {
            return ['reason' => self::REASON_NOT_VISIBLE] + $result;
        }

        $result['ok'] = true;

        return $result;
    }

    /**
     * @var bool Test seam (#186 DoD03 A/B): the invalidation of 0.7.93 — a purge by event after every item and the
     * global purge of the people stage — for the causal comparison with the scoped one, with the same diagnosis around
     * it. Never set outside cli/materialise_profile.php --invalidation=legacy and tests.
     */
    public static bool $legacyinvalidation = false;

    /** @var string The engine could not answer which items it sees (an exception), not "it does not see them". */
    public const REASON_VISIBILITY_UNAVAILABLE = 'engine-visibility-unavailable';

    /** @var int How often a visibility question the engine could not answer is asked (#186 AK04): bounded. */
    public const VISIBILITY_TRIES = 3;

    /** @var int Milliseconds before the second try; doubled for each further one. */
    public const VISIBILITY_BACKOFF_MS = 200;

    /** @var string[] Engine error codes that are transient: the pool changed while it was read, a lock was busy. */
    public const TRANSIENT_ERRORS = ['poolunstable', 'locktimeout'];

    /**
     * Mark the pools of these scales in a context as changed: their next read loads them anew (#186 AK04).
     *
     * Scoped through the engine's own revision tokens (local_catquiz\local\pool_revision): only these pools, and
     * nothing is purged that another process is reading. An engine without them is asked by its event, as before.
     *
     * @param int $contextid The CAT context.
     * @param int[] $scaleids The scales.
     * @return string 'scoped' or 'event'.
     */
    public static function pools_changed(int $contextid, array $scaleids): string {
        $scaleids = array_values(array_unique(array_filter(array_map('intval', $scaleids))));
        if (
            class_exists('\local_catquiz\local\pool_revision')
                && method_exists(\local_catquiz\local\pool_revision::class, 'params_changed')
        ) {
            // The pools of these scales' roots in this context ("cr" tokens): what the parameters written past the
            // engine's API change. The assignment itself bumped the scale's own tokens through the engine.
            \local_catquiz\local\pool_revision::params_changed($contextid, $scaleids);

            return 'scoped';
        }
        self::purge_item_caches();

        return 'event';
    }

    /**
     * A run's scale tree was written into the engine's tables (#186 AK04): the engine's list of scales, from which it
     * knows the hierarchy and so the root of every pool, is read anew, and the context's pools are marked as changed.
     *
     * The list is a store of its own ('catscales'): purged directly, not by its event, whose listeners include every
     * pool revision of the installation.
     *
     * @param int $contextid The run's CAT context.
     * @return void
     */
    public static function scales_created(int $contextid): void {
        if (self::$legacyinvalidation) {
            // 0.7.93 announced nothing here (the A/B seam).
            return;
        }
        try {
            if (class_exists('\cache')) {
                \cache::make('local_catquiz', 'catscales')->purge();
            }
            if (
                class_exists('\local_catquiz\local\pool_revision')
                    && method_exists(\local_catquiz\local\pool_revision::class, 'context_changed')
            ) {
                \local_catquiz\local\pool_revision::context_changed($contextid);
            }
        } catch (\Throwable $e) {
            debugging('Could not mark the CAT engine scales as changed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Drop the engine's cached item lists — of one run's pools where the engine has revisions, otherwise all.
     *
     * @param int $runid The run whose pools changed; 0 for every pool (an engine without revisions).
     * @return void
     */
    public static function purge_engine_cache(int $runid = 0): void {
        global $DB;
        if (!class_exists('\cache_helper')) {
            return;
        }

        try {
            // Scoped (#186 AK04): with the engine's revision tokens, only the run's own pools are marked as changed,
            // and the list of scales is read anew. A global purge by event — what this did until 0.7.95 — also
            // purged every pool revision of the installation while other runs materialised and verified, and with
            // every attempt store of experiments being played.
            if ($runid > 0 && !self::$legacyinvalidation && class_exists('\local_catquiz\local\pool_revision')) {
                $map = $DB->get_records('local_catquizlab_scalemap', ['runid' => $runid], '', 'id, catscaleid, contextid');
                $bycontext = [];
                foreach ($map as $row) {
                    $bycontext[(int) $row->contextid][] = (int) $row->catscaleid;
                }
                \cache::make('local_catquiz', 'catscales')->purge();
                foreach ($bycontext as $contextid => $scaleids) {
                    self::pools_changed($contextid, $scaleids);
                }

                return;
            }
            // Every store that describes the pool a test will be played from.
            // Leaving any of them stale is not a slow start but a dead one: a
            // freshly provisioned run whose caches still held the previous
            // state presented no first question at all, and the engine's own
            // message blamed the configuration.
            foreach (['changesintestitems', 'changesincatscales', 'changesincatcontexts'] as $event) {
                \cache_helper::purge_by_event($event);
            }
            foreach (['adaptivequizattempt', 'catscales'] as $store) {
                \cache::make('local_catquiz', $store)->purge();
            }
        } catch (\Throwable $e) {
            // A cache that cannot be purged is not a reason to fail a
            // materialisation; the retrieval check that follows will notice if
            // the item is genuinely absent.
            debugging('Could not purge the CAT engine item cache: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Purge what the engine caches about the items of a pool, not about its scales: by event, for an engine without
     * revision tokens only (pools_changed()).
     *
     * @return void
     */
    public static function purge_item_caches(): void {
        if (!class_exists('\cache_helper')) {
            return;
        }

        try {
            \cache_helper::purge_by_event('changesintestitems');
            \cache::make('local_catquiz', 'adaptivequizattempt')->purge();
        } catch (\Throwable $e) {
            debugging('Could not purge the CAT engine item cache: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Ask the engine to assign a question to a scale.
     *
     * @param int $catscaleid The scale.
     * @param int $questionid The question.
     * @return array{ok: bool, itemid: ?int, error: ?string}
     */
    protected static function assign(int $catscaleid, int $questionid): array {
        try {
            $outcome = \local_catquiz\catscale::add_or_update_testitem_to_scale($catscaleid, $questionid);
        } catch (\Throwable $e) {
            return ['ok' => false, 'itemid' => null, 'error' => $e->getMessage()];
        }

        // The engine returns a result object. Older builds returned nothing at
        // all, which is treated as "no verdict" rather than as a refusal.
        if (is_object($outcome) && method_exists($outcome, 'iserr')) {
            if ($outcome->iserr()) {
                $message = method_exists($outcome, 'geterrormessage')
                    ? (string) $outcome->geterrormessage()
                    : (method_exists($outcome, 'get_status') ? (string) $outcome->get_status() : '');

                return ['ok' => false, 'itemid' => null, 'error' => $message];
            }
            $value = method_exists($outcome, 'unwrap') ? $outcome->unwrap() : null;

            return ['ok' => true, 'itemid' => is_numeric($value) ? (int) $value : null, 'error' => null];
        }

        return ['ok' => true, 'itemid' => is_numeric($outcome) ? (int) $outcome : null, 'error' => null];
    }

    /**
     * Locate the engine item row of a question in a scale.
     *
     * @param int $questionid The question.
     * @param int $catscaleid The scale.
     * @return int|null
     */
    protected static function find_item(int $questionid, int $catscaleid): ?int {
        global $DB;

        $id = $DB->get_field('local_catquiz_items', 'id', [
            'componentid'   => $questionid,
            'componentname' => 'question',
            'catscaleid'    => $catscaleid,
        ]);

        return $id ? (int) $id : null;
    }

    /**
     * Write or refresh the item parameters of an item in a context.
     *
     * @param int $itemid The engine item row.
     * @param int $questionid The question.
     * @param int $contextid The CAT context.
     * @param array<mixed> $params The item parameters.
     * @return int|null The parameter row id.
     */
    protected static function write_parameters(int $itemid, int $questionid, int $contextid, array $params): ?int {
        global $DB;

        $now = time();
        $fields = item_registrar::build_itemparam($questionid, $contextid, $params);

        // One parameter set per item and context: re-running a materialisation
        // updates it rather than adding a competitor.
        $existing = $DB->get_record('local_catquiz_itemparams', [
            'componentid'   => $questionid,
            'componentname' => 'question',
            'contextid'     => $contextid,
            'itemid'        => $itemid,
        ]);

        if ($existing) {
            $DB->update_record('local_catquiz_itemparams', (object) ($fields + [
                'id'           => $existing->id,
                'itemid'       => $itemid,
                'timemodified' => $now,
            ]));

            return (int) $existing->id;
        }

        $id = $DB->insert_record('local_catquiz_itemparams', (object) ($fields + [
            'itemid'       => $itemid,
            'timecreated'  => $now,
            'timemodified' => $now,
        ]));

        return $id ? (int) $id : null;
    }

    /**
     * Whether the engine can retrieve a question as an item of a scale.
     *
     * Uses catscale::get_testitems(), which is what the CAT manager and the
     * test strategy use. An item that is not found here is not usable in a
     * test, whatever the tables say.
     *
     * @param int $questionid The question.
     * @param int $catscaleid The scale.
     * @param int $contextid The CAT context.
     * @return bool
     */
    /** @var array<string, array<mixed>> Engine item lists already fetched in this request. */
    protected static $visiblecache = [];

    /** @var array<mixed>|null The last answer the engine could not give, with its diagnosis (#186 AK04). */
    protected static $lasterror = null;

    /**
     * @var array<string, array{items: array<mixed>, ok: bool, error: string, errorcode: string, transient: bool, tries: int,
     *     root: int, revision: string}> Refusals for good kept for the request, by key: said as errors when asked again.
     */
    protected static $refused = [];

    /**
     * Forget the cached engine item lists.
     *
     * A provisioning that creates items and then checks them must not be shown
     * the list from before it wrote — and tests run several scenarios in one
     * process.
     *
     * @return void
     */
    public static function forget_visible_items(): void {
        self::$visiblecache = [];
        self::$lasterror = null;
        self::$refused = [];
    }

    /**
     * Whether the engine reports this question on this scale.
     *
     * @param int $questionid The question.
     * @param int $catscaleid The scale it should sit on.
     * @param int $contextid The CAT context.
     * @return bool
     */
    public static function is_visible(int $questionid, int $catscaleid, int $contextid): bool {
        foreach (self::visible_items($catscaleid, $contextid) as $item) {
            $componentid = $item->componentid ?? $item->id ?? null;
            if ((int) $componentid === $questionid) {
                return true;
            }
        }

        return false;
    }

    /**
     * The items the engine reports for a scale in a context.
     *
     * Empty when the engine is absent, and when it could not answer — then visibility() says why; the empty answer is
     * not kept for the request (#186 AK04: kept, one "poolunstable" made every item of the scale "not visible").
     *
     * @param int $catscaleid The scale.
     * @param int $contextid The CAT context.
     * @param bool $includesubscales Whether to include items of subscales.
     * @return array<mixed> The engine's item records.
     */
    public static function visible_items(int $catscaleid, int $contextid, bool $includesubscales = false): array {
        return self::visibility($catscaleid, $contextid, $includesubscales)['items'];
    }

    /**
     * The engine's answer to "which items do you see on this scale here", or why it gave none (#186 AK04).
     *
     * An exception of the engine is not an answer: until 0.7.95 it was taken as "no items", and a pool the engine
     * could not load at that moment ("poolunstable": its revision changed under every load) was reported as a pool of
     * items it could not see. Now the exception is kept — class, error code, message (the pool's root and revision as
     * the engine computes them are pool_identity()'s, asked where a diagnosis is written) —, and a transient one
     * (TRANSIENT_ERRORS) is asked again, VISIBILITY_TRIES times at most, with a growing pause. A successful answer is
     * held for the request; an error is not.
     *
     * @param int $catscaleid The scale.
     * @param int $contextid The CAT context.
     * @param bool $includesubscales Whether to include items of subscales.
     * @return array{items: array<mixed>, ok: bool, error: string, errorcode: string, transient: bool, tries: int,
     *      root: int, revision: string}
     */
    public static function visibility(int $catscaleid, int $contextid, bool $includesubscales = false): array {
        $answer = ['items' => [], 'ok' => true, 'error' => '', 'errorcode' => '', 'transient' => false, 'tries' => 0,
            'root' => 0, 'revision' => ''];
        if (!environment::engine_available() || !class_exists('\local_catquiz\catscale')) {
            return $answer;
        }

        // Held for the request. Checking a pool of items asks this once per
        // item, and the items of a run sit on a handful of scales: at about
        // thirty-nine queries per item, a pool of fourteen thousand cost half a
        // million. The answer does not change while a single request runs, and
        // the scales it varies over are counted in tens.
        $key = $catscaleid . ':' . $contextid . ':' . (int) $includesubscales;
        if (array_key_exists($key, self::$visiblecache)) {
            $refused = self::$refused[$key] ?? null;

            return $refused !== null ? ['tries' => 0] + $refused : ['items' => self::$visiblecache[$key], 'tries' => 0] + $answer;
        }

        for ($try = 1; $try <= self::VISIBILITY_TRIES; $try++) {
            $answer['tries'] = $try;
            try {
                $scale = new \local_catquiz\catscale($catscaleid);
                $items = $scale->get_testitems($contextid, $includesubscales);
                self::$lasterror = null;

                return ['items' => self::$visiblecache[$key] = $items, 'ok' => true,
                    'error' => '', 'errorcode' => '', 'transient' => false] + $answer;
            } catch (\Throwable $e) {
                $code = $e instanceof \moodle_exception ? (string) $e->errorcode : '';
                $answer = ['ok' => false, 'error' => get_class($e) . ': ' . \core_text::substr($e->getMessage(), 0, 500),
                    'errorcode' => $code, 'transient' => in_array($code, self::TRANSIENT_ERRORS, true)] + $answer;
                self::$lasterror = $answer;
                if (!$answer['transient']) {
                    // Refused for good (no such scale, say): kept for the request like an answer — asking once per
                    // item turned one refusal into thousands. Said as an error all the same.
                    self::$visiblecache[$key] = [];
                    self::$refused[$key] = $answer;
                    break;
                }
                if ($try >= self::VISIBILITY_TRIES) {
                    break;
                }
                usleep(max(0, (int) (self::VISIBILITY_BACKOFF_MS * 1000 * (2 ** ($try - 1)))));
            }
        }

        return $answer;
    }

    /**
     * The last answer visibility() could not give, in this request, or null.
     *
     * @return array<mixed>|null
     */
    public static function last_error(): ?array {
        return self::$lasterror;
    }

    /**
     * The root of a scale and the revision of its pool, as the engine computes them now: for the diagnosis of an
     * answer the engine could not give (#186 AK04). Never throws.
     *
     * @param int $catscaleid The scale.
     * @param int $contextid The CAT context.
     * @param bool $includesubscales As asked.
     * @return array{0: int, 1: string} Root (0 unknown) and the first 16 characters of the pool key's hash ('' unknown).
     */
    public static function pool_identity(int $catscaleid, int $contextid, bool $includesubscales = false): array {
        $root = 0;
        $revision = '';
        try {
            $parents = \local_catquiz\catscale::hierarchy()['parent'] ?? [];
            $root = $catscaleid;
            for ($guard = 0; !empty($parents[$root]) && $guard < 1000; $guard++) {
                $root = (int) $parents[$root];
            }
            if (method_exists(\local_catquiz\catscale::class, 'pool_key')) {
                $revision = substr(sha1(\local_catquiz\catscale::pool_key($contextid, $includesubscales, $catscaleid, [])), 0, 16);
            }
        } catch (\Throwable $e) {
            // Only the revision's own read throws after nothing else is set: no revision then.
            $revision = 'unknown: ' . get_class($e);
        }

        return [$root, $revision];
    }

    /**
     * How many items the engine reports for a scale.
     *
     * @param int $catscaleid The scale.
     * @param int $contextid The CAT context.
     * @param bool $includesubscales Whether to include items of subscales.
     * @return int
     */
    public static function visible_count(int $catscaleid, int $contextid, bool $includesubscales = false): int {
        return count(self::visible_items($catscaleid, $contextid, $includesubscales));
    }

    /**
     * A readable explanation of a failure reason.
     *
     * @param string $reason One of the REASON_* constants.
     * @return string
     */
    public static function reason_label(string $reason): string {
        $keys = [
            self::REASON_NO_ENGINE   => 'provision:noengine',
            self::REASON_ASSIGNMENT  => 'provision:assignmentfailed',
            self::REASON_NO_ITEM_ROW => 'provision:noitemrow',
            self::REASON_PARAMETERS  => 'provision:parametersfailed',
            self::REASON_NOT_VISIBLE => 'provision:notvisible',
            self::REASON_VISIBILITY_UNAVAILABLE => 'provision:visibilityunavailable',
        ];

        return isset($keys[$reason])
            ? get_string($keys[$reason], 'local_catquizlab')
            : $reason;
    }
}
