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
 * Helper for tests whose other processes write to the database (#186, #194, #196).
 *
 * The suite restores after a test only the tables this process wrote to, and not at all after a test that left its
 * transaction; what another process wrote stays and collides with the next test.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Restore the database after a test that left the suite's transaction for other processes: every table marked as
 * written (a statement that changes nothing) and reset now. The suite would otherwise take the transaction it began as
 * still open, roll back nothing and keep the rows this test and the other processes committed.
 *
 * @return void
 */
function local_catquizlab_test_mark_tables_written(): void {
    global $DB;

    if ($DB->is_transaction_started()) {
        $DB->force_transaction_rollback();
    }
    foreach (array_keys($DB->get_tables(false)) as $table) {
        $DB->execute('UPDATE {' . $table . '} SET id = id WHERE 1 = 0');
    }
    \phpunit_util::reset_database();
}
