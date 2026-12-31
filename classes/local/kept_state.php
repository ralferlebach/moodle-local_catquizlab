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
     * One failure is expected and got over: two processes write a key for the first time, both find no row, both insert,
     * and the second one breaks the unique index. Its row is there now, so the second try updates it. It is told apart by
     * the row: absent before the write, present after the failure. Any other failure of the database is the caller's to
     * see: a key that was there already, or one that is still not there, is no such conflict (#213 AK03).
     *
     * Within a transaction nothing is tried again. PostgreSQL has given the transaction up with the first error; every
     * further statement would fail with another message and hide the first. The caller's rollback decides.
     *
     * @param string $name The key.
     * @param string|int $value The value.
     * @return void
     * @throws \dml_exception Whatever the database refused, but for the conflict above.
     */
    public static function put(string $name, string|int $value): void {
        global $DB;

        if ($DB->is_transaction_started()) {
            self::write($name, $value);

            return;
        }
        $there = self::exists($name);
        try {
            self::write($name, $value);
        } catch (\dml_write_exception $e) {
            if ($there || !self::exists($name)) {
                throw $e;
            }
            // The other one's row is there now, so this is an update.
            self::write($name, $value);
        }
    }

    /** @var \Closure|null Tests: called in place of set_config() with the key and the value. */
    protected static ?\Closure $writer = null;

    /**
     * Write through Moodle's configuration.
     *
     * @param string $name The key.
     * @param string|int $value The value.
     * @return void
     */
    protected static function write(string $name, string|int $value): void {
        if (self::$writer !== null) {
            (self::$writer)($name, $value);

            return;
        }
        set_config($name, $value, 'local_catquizlab');
    }

    /**
     * Whether the key has a row, whatever its value.
     *
     * @param string $name The key.
     * @return bool
     */
    protected static function exists(string $name): bool {
        global $DB;

        return $DB->record_exists('config_plugins', ['plugin' => 'local_catquizlab', 'name' => $name]);
    }

    /**
     * What is kept now, from the table: another process may have written it after this one read its configuration.
     *
     * @param string $name The key.
     * @return string '' for nothing kept.
     */
    public static function read(string $name): string {
        global $DB;

        return (string) $DB->get_field('config_plugins', 'value', ['plugin' => 'local_catquizlab', 'name' => $name]);
    }

    /**
     * Do something while no other process decides about a key.
     *
     * @param string $name The key, or a name for several keys that belong together.
     * @param \Closure $do What to do.
     * @return mixed What it gave.
     * @throws \moodle_exception locktimeout.
     */
    public static function alone(string $name, \Closure $do): mixed {
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_kept')->get_lock($name, 10);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            return $do();
        } finally {
            $lock->release();
        }
    }

    /**
     * Keep a value that is decided once; the first one written stands.
     *
     * A value that is kept but not valid is neither returned nor replaced (#213 AK01): what was decided with it is not
     * known here, and a new one would silently be another decision. The caller is told, and a person decides.
     *
     * @param string $name The key.
     * @param string|int $value The value, if nobody has kept one yet.
     * @param \Closure|null $valid Whether a kept value can be used; without it any value that is not empty.
     * @return string The value that stands.
     * @throws \moodle_exception state:invalid for a kept value that is not valid.
     */
    public static function once(string $name, string|int $value, ?\Closure $valid = null): string {
        $usable = static function (string $kept) use ($name, $valid): bool {
            if ($kept !== '' && $valid !== null && !$valid($kept)) {
                throw new \moodle_exception('state:invalid', 'local_catquizlab', '', $name);
            }

            return $kept !== '';
        };
        $kept = self::read($name);
        if ($usable($kept)) {
            return $kept;
        }
        // Read and written under a lock: set_config() would write over a row that came between the two.
        return self::alone($name, static function () use ($name, $value, $usable): string {
            $kept = self::read($name);
            if ($usable($kept)) {
                return $kept;
            }
            self::put($name, $value);

            return (string) $value;
        });
    }
}
