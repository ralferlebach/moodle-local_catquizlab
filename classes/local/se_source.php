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
 * Where a sitting's standard errors come from, and which of them a result may use (#197).
 *
 * The global standard error of a sitting is the engine's standard error of the test's root scale, of the same CAT
 * attempt. Until build 2026121700 the collector took the newest person parameter of any scale of the attempt, which is
 * as often a subscale's; and it asked for the per-scale errors by the host attempt id in the engine's id space of its
 * own attempts. A trace written since then says where its values come from (finalsesource, scalesesource); an older
 * one does not, and is read here against the evidence it does carry: the engine's own per-scale errors of the same
 * attempt, which the collector kept in enginevalidity.scales. The stored value is never rewritten — a corrected value
 * stands beside it, with its provenance.
 *
 * A standard error that is missing, not finite, zero or negative is no precision: it stays missing, never zero.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class se_source {
    /** @var int The version of the rule this class applies; exports and the corrected view name it. */
    public const VERSION = 3;

    /** @var string The engine's root-scale error of the same attempt, recorded as such at collection. */
    public const ENGINE_ROOT = 'engine-root';

    /** @var string An older trace whose stored value agrees with the engine's root error kept with it. */
    public const VERIFIED_ROOT = 'verified-root';

    /** @var string An older trace whose stored value differs from the engine's root error kept with it: replaced. */
    public const CORRECTED_ROOT = 'corrected-root';

    /** @var string An older trace without the engine's root error: its stored value, provenance unknown. */
    public const UNVERIFIED = 'stored-unverified';

    /** @var string No usable value (none, not finite, zero or negative). */
    public const MISSING = 'missing';

    /** @var string More than one differing value for the root of the same attempt: none is chosen. */
    public const AMBIGUOUS = 'ambiguous';

    /** @var string Per scale: the engine's error of that scale, of the same attempt. */
    public const ENGINE_SCALE = 'engine-scale';

    /** @var float Agreement of a stored value with the engine's (the digest keeps five decimals, the engine four). */
    public const TOLERANCE = 0.00006;

    /**
     * A standard error as a precision: a finite positive number, or null.
     *
     * @param mixed $value The value.
     * @return float|null
     */
    public static function usable($value): ?float {
        if (!is_numeric($value)) {
            return null;
        }
        $value = (float) $value;

        return is_finite($value) && $value > 0.0 ? $value : null;
    }

    /** @var string The engine's record of the same attempt holds another value than the recorded one: none is used. */
    public const CONFLICT = 'engine-conflict';

    /** @var float Agreement of two engine values of the same attempt (four decimals in the table, the JSON unrounded). */
    public const ENGINE_TOLERANCE = 0.0006;

    /** @var array<string, int> Memo of root_of(): sorted scale ids => root (0 unknown). */
    protected static array $roots = [];

    /**
     * The statuses whose value a result may use as a precision (re-audit 2026121700, #197 AK03/AK04): the engine's
     * own value of the same attempt, recorded or verified, or replaced by it. An unverified stored value, a missing,
     * ambiguous or conflicting one is not used — not in results, exports, fallbacks or coverage — and is shown as such.
     *
     * @return string[]
     */
    public static function usable_statuses(): array {
        return [self::ENGINE_ROOT, self::VERIFIED_ROOT, self::CORRECTED_ROOT];
    }

    /** @var array<int, bool> Scales of the maps read ahead => whether one is a root. */
    protected static array $known = [];

    /**
     * Read the scale maps of runs ahead, for root_of() of their sittings (#199 AK02: a query a run).
     *
     * @param int[] $runids The runs.
     * @return void
     */
    public static function preload(array $runids): void {
        global $DB;

        if ($runids === []) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'run');
        self::$known = [];
        $rows = $DB->get_records_select(
            'local_catquizlab_scalemap',
            'runid ' . $insql,
            $params,
            '',
            'id, catscaleid, parentcatscaleid'
        );
        foreach ($rows as $row) {
            $id = (int) $row->catscaleid;
            self::$known[$id] = (self::$known[$id] ?? false) || (int) $row->parentcatscaleid === 0;
        }
    }

    /**
     * The root scale of the test a sitting was played on — of that sitting, not of the run's newest provisioning.
     *
     * Recorded with the trace since build 2026121701 (rootscaleid). For an older trace, the one scale among the scales
     * it names that the lab's scale map of any generation (local_catquizlab_scalemap) has without a parent; the
     * engine's scale table where the map has none. Not exactly one: 0, unknown — never guessed from the run's newest
     * generation (a run provisioned again has other scale ids).
     *
     * @param mixed[]|null $trace The sitting's trace.
     * @return int The root scale id, 0 when unknown.
     */
    public static function root_of(?array $trace): int {
        global $DB;

        $trace ??= [];
        if (!empty($trace['rootscaleid']) && is_numeric($trace['rootscaleid'])) {
            return (int) $trace['rootscaleid'];
        }
        $ids = array_map('intval', array_merge(
            array_keys((array) ($trace['enginevalidity']['scales'] ?? [])),
            array_keys((array) ($trace['scaleabilities'] ?? [])),
            array_keys((array) ($trace['scalestandarderrors'] ?? []))
        ));
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }
        sort($ids);
        $key = implode(',', $ids);
        if (array_key_exists($key, self::$roots)) {
            return self::$roots[$key];
        }
        if (array_diff_key(array_flip($ids), self::$known) === []) {
            // Every scale of it is in the maps read ahead (preload()): no query of its own.
            $roots = array_keys(array_filter(array_intersect_key(self::$known, array_flip($ids))));
            if ($roots !== []) {
                return self::$roots[$key] = count($roots) === 1 ? $roots[0] : 0;
            }
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'sc');
        $roots = array_map('intval', $DB->get_fieldset_select(
            'local_catquizlab_scalemap',
            'catscaleid',
            "parentcatscaleid = 0 AND catscaleid {$insql}",
            $params
        ));
        if ($roots === [] && $DB->get_manager()->table_exists('local_catquiz_catscales')) {
            $roots = array_map('intval', $DB->get_fieldset_select(
                'local_catquiz_catscales',
                'id',
                "parentid = 0 AND id {$insql}",
                $params
            ));
        }
        $roots = array_values(array_unique($roots));

        return self::$roots[$key] = count($roots) === 1 ? $roots[0] : 0;
    }

    /**
     * The final θ of a sitting, where it is one (#197 AK03): null where none was stored or where the engine's own
     * result row contradicted it (finalthetasource engine-conflict). Older traces without that record keep theirs.
     *
     * @param mixed[]|null $trace The trace.
     * @return float|null
     */
    public static function theta(?array $trace): ?float {
        if ($trace === null || ($trace['finalthetasource'] ?? '') === self::CONFLICT) {
            return null;
        }
        $theta = $trace['finaltheta'] ?? null;

        return is_numeric($theta) && is_finite((float) $theta) ? (float) $theta : null;
    }

    /**
     * Forget the memo (tests).
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$roots = [];
    }

    /**
     * The global standard error of a sitting, with its provenance.
     *
     * A recorded status decides (finalsesource): only the engine's root value of the same attempt is used, and only
     * while the engine's record of the attempt kept with the trace (enginevalidity) does not hold another value for
     * that root (engine-conflict). An older trace is read against that record: same value verified, another value
     * corrected (the record's value used, the stored one kept beside it), no record unverified — the stored value is
     * reported (stored), never used (se null). The root is the sitting's own (root_of()).
     *
     * @param mixed[]|null $trace The sitting's trace (trace_digest::decode()); none where nothing was collected.
     * @return array{se: ?float, stored: ?float, status: string, version: int, rootscaleid: int}
     */
    public static function global(?array $trace): array {
        $trace ??= [];
        $stored = is_numeric($trace['finalse'] ?? null) ? (float) $trace['finalse'] : null;
        $rootscaleid = $trace === [] ? 0 : self::root_of($trace);
        $out = ['se' => null, 'stored' => $stored, 'status' => self::MISSING, 'version' => self::VERSION,
            'rootscaleid' => $rootscaleid];
        $record = $rootscaleid > 0 ? self::usable($trace['enginevalidity']['scales'][$rootscaleid]['se'] ?? null) : null;

        // Recorded since build 2026121700: the collector said where it came from.
        $recorded = $trace['finalsesource'] ?? null;
        if (is_string($recorded) && $recorded !== '') {
            $out['status'] = $recorded;
            if ($recorded !== self::ENGINE_ROOT) {
                return $out;
            }
            $out['se'] = self::usable($stored);
            if ($out['se'] === null) {
                $out['status'] = self::MISSING;
            } else if ($record !== null && abs($record - $out['se']) > self::ENGINE_TOLERANCE) {
                $out['se'] = null;
                $out['status'] = self::CONFLICT;
            }

            return $out;
        }

        // An older trace: the engine's own root error of the same attempt, where the collector kept it.
        if ($record !== null) {
            $out['se'] = $record;
            $out['status'] = $stored !== null && abs($stored - $record) <= self::TOLERANCE
                ? self::VERIFIED_ROOT : self::CORRECTED_ROOT;

            return $out;
        }
        $out['status'] = self::usable($stored) === null ? self::MISSING : self::UNVERIFIED;

        return $out;
    }

    /**
     * The per-scale standard errors of a sitting, each with its provenance.
     *
     * A trace written since build 2026121700 says per scale where its value comes from (scalesesource): that decides —
     * an explicit missing or ambiguous scale stays so, whatever else the trace holds; the engine's record of the same
     * attempt (enginevalidity) only checks a recorded value (another value: engine-conflict) and fills scales the
     * collector did not name. An older trace: the engine's record of the scale where kept (engine-scale), else the stored
     * value, reported unverified and not used. The lab's model control (scalestandarderrorsmodel) is never an engine
     * error.
     *
     * @param mixed[]|null $trace The sitting's trace; none where nothing was collected.
     * @return array<int, array{se: ?float, status: string, stored?: ?float}> By engine scale id.
     */
    public static function scales(?array $trace): array {
        $trace ??= [];
        $out = [];
        $recorded = is_array($trace['scalesesource'] ?? null) ? $trace['scalesesource'] : null;
        $stored = (array) ($trace['scalestandarderrors'] ?? []);
        $record = [];
        foreach ((array) ($trace['enginevalidity']['scales'] ?? []) as $scaleid => $scale) {
            $record[(int) $scaleid] = self::usable(is_array($scale) ? ($scale['se'] ?? null) : null);
        }
        if ($recorded !== null) {
            foreach ($recorded as $scaleid => $status) {
                $scaleid = (int) $scaleid;
                $se = $status === self::ENGINE_SCALE ? self::usable($stored[$scaleid] ?? null) : null;
                $status = $status === self::ENGINE_SCALE && $se === null ? self::MISSING : (string) $status;
                if (
                    $se !== null && ($record[$scaleid] ?? null) !== null
                        && abs((float) $record[$scaleid] - $se) > self::ENGINE_TOLERANCE
                ) {
                    [$se, $status] = [null, self::CONFLICT];
                }
                $out[$scaleid] = ['se' => $se, 'status' => $status];
            }
            foreach ($record as $scaleid => $se) {
                if (!isset($out[$scaleid]) && $se !== null) {
                    $out[$scaleid] = ['se' => $se, 'status' => self::ENGINE_SCALE];
                }
            }
        } else {
            foreach ($stored as $scaleid => $value) {
                $out[(int) $scaleid] = ['se' => null, 'status' => self::usable($value) === null ? self::MISSING
                    : self::UNVERIFIED, 'stored' => self::usable($value)];
            }
            foreach ($record as $scaleid => $se) {
                if ($se !== null) {
                    $out[$scaleid] = ['se' => $se, 'status' => self::ENGINE_SCALE] + (isset($out[$scaleid]['stored'])
                        ? ['stored' => $out[$scaleid]['stored']] : []);
                }
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The per-scale standard errors as a plain map, for the measures that only need a number.
     *
     * @param mixed[]|null $trace The sitting's trace; none where nothing was collected.
     * @return array<int, float> Usable errors by engine scale id; a missing, unverified, ambiguous or conflicting one is
     *     absent, not zero.
     */
    public static function scale_map(?array $trace): array {
        $out = [];
        foreach (self::scales($trace) as $scaleid => $entry) {
            if ($entry['se'] !== null) {
                $out[$scaleid] = $entry['se'];
            }
        }

        return $out;
    }
}
