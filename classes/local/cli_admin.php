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
 * The site administrator a command-line script acts as.
 *
 * get_admin() is false on a site without an administrator; a script that went on as nobody would fail later and
 * less clearly (#190 AK01, from PHPStan and Psalm).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class cli_admin {
    /**
     * The main administrator, or an exception when the site has none.
     *
     * @return \stdClass
     */
    public static function user(): \stdClass {
        $admin = get_admin();
        if ($admin === false) {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'The site has no administrator.');
        }

        return $admin;
    }

    /**
     * Acts as the main administrator for the rest of the script.
     *
     * @return \stdClass The administrator.
     */
    public static function login(): \stdClass {
        $admin = self::user();
        \core\session\manager::set_user($admin);

        return $admin;
    }
}
