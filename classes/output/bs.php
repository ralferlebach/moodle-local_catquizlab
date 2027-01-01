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

namespace local_catquizlab\output;

/**
 * The few Bootstrap classes that differ between Moodle 4.5 (Bootstrap 4) and Moodle 5 (Bootstrap 5) with no class that
 * means the same on both. Everything else the plugin writes in the names both lines know (ms-/me-, text-start/end,
 * bg-* badges; the bridge of Moodle 4.5). Moodle 5 marks a Bootstrap 4 class as deprecated, and on a test site paints
 * it (red outline and background), which the accessibility check then reads as lost contrast.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class bs {
    /**
     * Whether the site runs Bootstrap 5 (Moodle 5.0 and later).
     *
     * @return bool
     */
    public static function five(): bool {
        global $CFG;

        return (int) ($CFG->branch ?? 0) >= 500;
    }

    /**
     * The class of a select box: custom-select on Moodle 4.5, form-select on Moodle 5.
     *
     * @param bool $small Whether the small variant.
     * @return string
     */
    public static function select(bool $small = false): string {
        $base = self::five() ? 'form-select' : 'custom-select';

        return $small ? $base . ' ' . $base . '-sm' : $base;
    }
}
