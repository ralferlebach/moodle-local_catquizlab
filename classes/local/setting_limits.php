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

namespace local_catquizlab\local;

/**
 * What the plugin's numeric settings may be: one list for both places they are set in (#207).
 *
 * Moodle's settings page and the form on the suite's own page ask here, so a value one refuses the other refuses too, with
 * the same words. A value out of range is refused, never moved into it: whoever typed it learns that it was not stored.
 * What reads a setting keeps its own bounds as before, for values stored by an older version or another way.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_limits {
    /** @var int Stands for "no highest value". */
    public const UNBOUNDED = 100000000000000000;

    /** @var array<string, array{0: int, 1: int, 2: bool}> Setting => lowest, highest, and whether empty or 0 says "not known". */
    public const LIMITS = [
        'artefact_retention_days' => [0, 3650, false],
        'worker_max_jobs' => [0, 100000, false],
        'worker_concurrency' => [1, 2000, false],
        'worker_safety_cap' => [0, 2000, false],
        'setup_slots' => [0, 100, false],
        'dbreadiness_coverage' => [1, 100, false],
        'dbreadiness_reserve' => [0, 100000, false],
        // From 256 MiB: the number is in bytes, and "64" is a mistake for 64 GiB.
        'dbreadiness_hostmemory' => [268435456, self::UNBOUNDED, true],
        'worker_start_stagger' => [0, 3600, false],
        'retry_spread' => [0, 86400, false],
        'loadguard_window' => [60, 3600, false],
        'loadguard_minfailures' => [0, 100000, false],
        'loadguard_share' => [1, 100, false],
        'loadguard_cooldown' => [60, 7200, false],
        'coverage_warning' => [0, 100, false],
    ];

    /**
     * Why a value cannot be stored.
     *
     * @param string $name The setting.
     * @param mixed $value What was entered.
     * @return string|null In the user's language; null when it can.
     */
    public static function refusal(string $name, $value): ?string {
        [$lowest, $highest, $empty] = self::LIMITS[$name];
        $value = trim((string) $value);
        if ($empty && ($value === '' || $value === '0')) {
            return null;
        }
        if (!preg_match('/^-?(0|[1-9]\d{0,17})$/', $value)) {
            return get_string('limits:nonumber', 'local_catquizlab');
        }
        if ((int) $value < $lowest || (int) $value > $highest) {
            return $highest === self::UNBOUNDED
                ? get_string('limits:atleast', 'local_catquizlab', $lowest)
                : get_string('limits:between', 'local_catquizlab', (object) ['lowest' => $lowest, 'highest' => $highest]);
        }

        return null;
    }
}
