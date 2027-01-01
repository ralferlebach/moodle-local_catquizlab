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
 * The people of a measured site (#205): one for each set of rights the pages tell apart. Prints name, password and id.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// A script of the repository, started from the command line with the site it is given.
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
define('CLI_SCRIPT', true);
$given = getopt('', ['config:']);
require($given['config']);

$known = array_map(
    static fn($c): string => substr($c->name, strlen('local/catquizlab:')),
    $DB->get_records('capabilities', ['component' => 'local_catquizlab'], 'id')
);
$admin = get_admin();
if (!$admin instanceof stdClass) {
    throw new RuntimeException('No administrator');
}
$sets = [
    'nobody' => [],
    'viewer' => ['view', 'manage'],
    'operator' => ['view', 'manage', 'edit', 'execute', 'export'],
    'manager' => array_diff($known, ['worker', 'hubtransfer']),
];
$out = ['admin' => ['name' => 'admin', 'password' => 'Cover-1!', 'id' => (int) $admin->id]];
$context = context_system::instance();
foreach ($sets as $name => $rights) {
    $id = \local_catquizlab\local\core_compat::create_user((object) ['username' => 'cover_' . $name,
        'password' => 'Cover-1!', 'firstname' => $name, 'lastname' => 'Cover',
        'email' => $name . '@example.com', 'auth' => 'manual', 'confirmed' => 1,
        'mnethostid' => $CFG->mnet_localhost_id]);
    if ($rights !== []) {
        $role = create_role('Cover ' . $name, 'cover' . $name, '');
        set_role_contextlevels($role, [CONTEXT_SYSTEM]);
        foreach ($rights as $right) {
            assign_capability('local/catquizlab:' . $right, CAP_ALLOW, $role, $context->id, true);
        }
        role_assign($role, $id, $context->id);
    }
    $out[$name] = ['name' => 'cover_' . $name, 'password' => 'Cover-1!', 'id' => $id];
}
echo json_encode($out);
