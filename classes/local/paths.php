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
 * Files on disk by pattern.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class paths {
    /**
     * The paths a glob pattern matches; none where glob() fails (an unreadable directory) as where nothing matches,
     * which is how every caller treats both (#190 AK01: one typed place instead of "glob() ?: []").
     *
     * @param string $pattern The pattern.
     * @param bool $onlydirs Directories only (GLOB_ONLYDIR).
     * @return string[]
     */
    public static function glob(string $pattern, bool $onlydirs = false): array {
        $found = glob($pattern, $onlydirs ? GLOB_ONLYDIR : 0);

        return $found === false ? [] : $found;
    }
}
