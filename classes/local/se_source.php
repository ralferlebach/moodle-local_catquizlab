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
    public const VERSION = 2;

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

    /**
     * The global standard error of a sitting, with its provenance.
     *
     * @param mixed[]|null $trace The sitting's trace (trace_digest::decode()); none where nothing was collected.
     * @param int $rootscaleid The root scale of the run's test (engine_validity::thresholds()); 0 where unknown.
     * @return array{se: ?float, stored: ?float, status: string, version: int}
     */
    public static function global(?array $trace, int $rootscaleid): array {
        $trace ??= [];
        $stored = is_numeric($trace['finalse'] ?? null) ? (float) $trace['finalse'] : null;
        $out = ['se' => null, 'stored' => $stored, 'status' => self::MISSING, 'version' => self::VERSION];

        // Recorded since build 2026121700: the collector said where it came from.
        $recorded = $trace['finalsesource'] ?? null;
        if (is_string($recorded) && $recorded !== '') {
            $out['status'] = $recorded;
            $out['se'] = $recorded === self::ENGINE_ROOT ? self::usable($stored) : null;
            if ($recorded === self::ENGINE_ROOT && $out['se'] === null) {
                $out['status'] = self::MISSING;
            }

            return $out;
        }

        // An older trace: the engine's own root error of the same attempt, where the collector kept it.
        $root = $rootscaleid > 0 ? self::usable($trace['enginevalidity']['scales'][$rootscaleid]['se'] ?? null) : null;
        if ($root !== null) {
            $out['se'] = $root;
            $out['status'] = $stored !== null && abs($stored - $root) <= self::TOLERANCE
                ? self::VERIFIED_ROOT : self::CORRECTED_ROOT;

            return $out;
        }
        $out['se'] = self::usable($stored);
        $out['status'] = $out['se'] === null ? self::MISSING : self::UNVERIFIED;

        return $out;
    }

    /**
     * The per-scale standard errors of a sitting, each with its provenance.
     *
     * The engine's error of a scale, of the same attempt (enginevalidity.scales, from the attempt's own record),
     * comes first; a value recorded since build 2026121700 as the engine's of the same attempt next; an older stored
     * value whose source is not known is kept, marked unverified. The lab's model control (scalestandarderrorsmodel)
     * is not an engine error and never stands in for one.
     *
     * @param mixed[]|null $trace The sitting's trace; none where nothing was collected.
     * @return array<int, array{se: ?float, status: string}> By engine scale id.
     */
    public static function scales(?array $trace): array {
        $trace ??= [];
        $out = [];
        $recorded = is_array($trace['scalesesource'] ?? null) ? $trace['scalesesource'] : null;
        foreach ((array) ($trace['scalestandarderrors'] ?? []) as $scaleid => $se) {
            $se = self::usable($se);
            $status = $recorded === null ? self::UNVERIFIED : (string) ($recorded[$scaleid] ?? self::MISSING);
            $out[(int) $scaleid] = ['se' => $status === self::MISSING ? null : $se,
                'status' => $se === null ? self::MISSING : $status];
        }
        foreach ((array) ($trace['enginevalidity']['scales'] ?? []) as $scaleid => $scale) {
            $se = self::usable(is_array($scale) ? ($scale['se'] ?? null) : null);
            if ($se !== null) {
                $out[(int) $scaleid] = ['se' => $se, 'status' => self::ENGINE_SCALE];
            }
        }
        if ($recorded !== null) {
            foreach ($recorded as $scaleid => $status) {
                $out[(int) $scaleid] ??= ['se' => null, 'status' => self::MISSING];
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The per-scale standard errors as a plain map, for the measures that only need a number.
     *
     * @param mixed[]|null $trace The sitting's trace; none where nothing was collected.
     * @return array<int, float> Usable errors by engine scale id; a missing one is absent, not zero.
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
