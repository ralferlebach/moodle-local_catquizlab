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
 * What goes with the plugin beside its own tables and settings, which Moodle removes itself.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Leave no account that can sign in, no role and no file behind.
 *
 * The accounts of simulated people are suspended, not deleted: attempts and questions of the activity refer to them, and
 * deleting tens of thousands of accounts does not fit a request. What stays — the course, activities, questions and
 * engine scales of experiments that were not deleted before — is named in docs/dev/deinstallation.md.
 *
 * @return bool
 */
function xmldb_local_catquizlab_uninstall(): bool {
    global $CFG, $DB;
    require_once($CFG->dirroot . '/webservice/lib.php');

    $signedin = $DB->get_fieldset_sql(
        'SELECT DISTINCT s.userid
           FROM {sessions} s
           JOIN {user} u ON u.id = s.userid
          WHERE ' . $DB->sql_like('u.email', ':address') . ' OR u.username = :worker',
        ['address' => '%@' . \local_catquizlab\local\simulated_account::DOMAIN,
            'worker' => \local_catquizlab\local\worker_access::USERNAME]
    );
    $DB->execute(
        'UPDATE {user} SET suspended = 1, password = :none
          WHERE deleted = 0 AND ' . $DB->sql_like('email', ':address'),
        ['none' => AUTH_PASSWORD_NOT_CACHED, 'address' => '%@' . \local_catquizlab\local\simulated_account::DOMAIN]
    );
    // The worker's technical account and its role: made by the setup, of no use without the plugin.
    $worker = $DB->get_record('user', [
        'username' => \local_catquizlab\local\worker_access::USERNAME, 'auth' => 'webservice', 'deleted' => 0,
    ]);
    if ($worker) {
        \webservice::delete_user_ws_tokens($worker->id);
        delete_user($worker);
    }
    $role = $DB->get_field('role', 'id', ['shortname' => \local_catquizlab\local\worker_access::ROLE]);
    if ($role) {
        delete_role($role);
    }
    foreach ($signedin as $userid) {
        \core\session\manager::destroy_user_sessions((int) $userid);
    }
    // The worker's runtime, home and logs, the artefacts of executions, the request lines and the deletion records.
    foreach (['local_catquizlab', 'catquizlab'] as $directory) {
        if (is_dir($CFG->dataroot . '/' . $directory)) {
            remove_dir($CFG->dataroot . '/' . $directory);
        }
    }

    return true;
}
