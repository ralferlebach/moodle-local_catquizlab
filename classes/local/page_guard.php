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
 * What the plugin's pages ask before they change anything.
 *
 * Three questions in one place, so that no page answers them more weakly than another: is the change posted, may this
 * person change the site's configuration, and may this person destroy measurements.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class page_guard {
    /**
     * A change comes by POST: a link, a prefetch or a history entry changes nothing.
     *
     * @return void
     */
    public static function require_post(): void {
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !data_submitted()) {
            throw new \moodle_exception('invalidrequest', 'error');
        }
    }

    /**
     * May change the site: web services, authentication, accounts and roles, the program the server runs, the address
     * the worker's token goes to.
     *
     * Moodle keeps all of these to moodle/site:config, and a manager does not hold it. Asked by the services
     * themselves, not only by the page that offers them.
     *
     * @return void
     */
    public static function require_site(): void {
        require_capability('moodle/site:config', \context_system::instance());
    }

    /**
     * May delete runs and experiments for good: apart from the right to start and stop them.
     *
     * @return void
     */
    public static function require_purge(): void {
        require_capability('local/catquizlab:purge', \context_system::instance());
    }

    /**
     * Record what somebody asked for in the action trace: after the page's own login and access check, so that a
     * request without an account writes nothing.
     *
     * @param string $action The action, or '' for none.
     * @param int $subject The run or experiment it names, 0 for none.
     * @return void
     */
    public static function trace(string $action, int $subject = 0): void {
        if ($action === '') {
            return;
        }
        debug_trace::record(debug_trace::UI, $action, array_diff_key($_REQUEST, ['sesskey' => 1]), 'ok', [], $subject);
    }
}
