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

/**
 * A signed-in user without any CatQuizLab capability, for the refusal tests (#121).
 *
 * A download that refuses only the anonymous visitor has not been tested
 * against the case that matters: a colleague with an account and no rights.
 * Prints PLAIN_USER=<username> and PLAIN_PASSWORD=<password>; the password is
 * random for every call, and the user is created on a test site only.
 *
 * With --role=view somebody who may look, with --role=operate somebody who may run experiments as well, neither with a
 * right for the whole installation or for deleting (the matrix of actions, tests/playwright/actions_matrix.spec.js).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

global $DB;

[$options] = cli_get_params(['role' => 'none']);
$rights = ['none' => [], 'view' => ['manage', 'view'], 'operate' => ['manage', 'view', 'execute']][(string) $options['role']]
    ?? cli_error('--role must be none, view or operate');
$username = 'catlab' . ($rights === [] ? 'plain' : $options['role']);
$password = 'Plain#' . random_string(10);

$user = $DB->get_record('user', ['username' => $username, 'mnethostid' => $CFG->mnet_localhost_id]);
if (!$user) {
    $user = (object) [
        'username' => $username, 'auth' => 'manual', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
        'firstname' => 'Plain', 'lastname' => 'User', 'email' => 'plain@example.com',
    ];
    $user->id = \local_catquizlab\local\core_compat::create_user($user, false, false);
}
update_internal_user_password($DB->get_record('user', ['id' => $user->id], '*', MUST_EXIST), $password);
if ($rights !== []) {
    $context = \context_system::instance();
    $roleid = (int) $DB->get_field('role', 'id', ['shortname' => $username])
        ?: create_role('CatQuizLab test: ' . $options['role'], $username, '');
    foreach ($rights as $right) {
        assign_capability('local/catquizlab:' . $right, CAP_ALLOW, $roleid, $context->id, true);
    }
    role_assign($roleid, $user->id, $context->id);
}

cli_writeln('PLAIN_USER=' . $username);
cli_writeln('PLAIN_PASSWORD=' . $password);
