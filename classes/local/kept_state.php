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
 * What the plugin itself keeps in its configuration, written by several processes at once.
 *
 * set_config() reads whether the row exists and then inserts it. Two processes that write a key for the first time in the
 * same moment both read "missing" and both insert: the second hits the unique key, and its page, start or task ends with a
 * database error. On a new site that ended one of two pipeline ticks (CI of 29.12.2026, every cell: "lastdispatch").
 *
 * Inside a caller's transaction it is written as before: a failed statement there would end that transaction on
 * PostgreSQL, so it cannot be tried again in it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Writes a key of the plugin's configuration that another process may be writing for the first time too.
 */
final class kept_state {
    /**
     * Keep a value; the last one written stands.
     *
     * @param string $name The key.
     * @param string|int $value The value.
     * @return void
     */
    public static function put(string $name, string|int $value): void {
        global $DB;

        if ($DB->is_transaction_started()) {
            set_config($name, $value, 'local_catquizlab');

            return;
        }
        try {
            set_config($name, $value, 'local_catquizlab');
        } catch (\dml_write_exception $e) {
            // The other one's row is there now, so this is an update.
            set_config($name, $value, 'local_catquizlab');
        }
    }

    /**
     * Keep a value that is decided once; the first one written stands.
     *
     * @param string $name The key.
     * @param string|int $value The value, if nobody has kept one yet.
     * @return string The value that stands.
     */
    public static function once(string $name, string|int $value): string {
        global $DB;

        // From the table: another process may have written it after this one read its configuration.
        $read = static fn(): string => (string) $DB->get_field(
            'config_plugins',
            'value',
            ['plugin' => 'local_catquizlab', 'name' => $name]
        );
        $kept = $read();
        if ($kept !== '') {
            return $kept;
        }
        // Read and written under a lock: set_config() would write over a row that came between the two.
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_kept')->get_lock($name, 10);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            $kept = $read();
            if ($kept !== '') {
                return $kept;
            }
            self::put($name, $value);
        } finally {
            $lock->release();
        }

        return (string) $value;
    }
}
