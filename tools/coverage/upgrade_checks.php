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
 * An upgrade from the very first version, step by step to this one (#205 AK01): what was stored before and what became of
 * it. Used by tools/coverage/run.sh; the upgrade from the last releases with data of a real run is cli/upgrade_check.php.
 *
 *   --phase=before  one row in every table of the old version, accounts of simulated people as they used to be, a key
 *   --phase=after   the tables of install.xml, every row still there, and what each repairing step promises
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// A script of the repository, started from the command line with the site it is given.
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
define('CLI_SCRIPT', true);
$given = array_map(static fn(mixed $v): string => is_string($v) ? $v : '', (array) getopt('', ['config:', 'phase:', 'file:']));
require($given['config']);
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/ddllib.php');
require_once($CFG->dirroot . '/user/lib.php');
// The plugin need not be there yet, or be of an age to know both ways.
$create = static function (stdClass $user, bool $password = true, bool $event = true): int {
    return method_exists(\core\user::class, 'create_user') ? \core\user::create_user($user, $password, $event)
        : (int) call_user_func('user_create_user', $user, $password, $event);
};

$tables = array_values(array_filter(
    $DB->get_tables(false),
    static fn(string $t): bool => str_starts_with($t, 'local_catquizlab_')
));
$account = static fn(string $name, string $mail, string $password): int => $create((object) ['username' => $name,
    'password' => $password, 'firstname' => 'S', 'lastname' => $name, 'email' => $mail, 'auth' => 'manual', 'confirmed' => 1,
    'mnethostid' => $CFG->mnet_localhost_id], true, false);

if ($given['phase'] === 'before') {
    $now = 1754000000;
    $experiment = $DB->insert_record('local_catquizlab_experiment', (object) ['name' => 'Of the first version',
        'tier' => 'baseline', 'configjson' => '{"strategy":"fastest"}', 'status' => 30, 'usermodified' => 2,
        'timecreated' => $now, 'timemodified' => $now]);
    $ids = ['experiment' => $experiment, 'attempt' => [], 'user' => [], 'run' => ['finished' => 0]];
    foreach (['finished' => [30, 20], 'playing' => [20, 10], 'waiting' => [20, 0]] as $name => [$status, $sitting]) {
        $run = $DB->insert_record('local_catquizlab_run', (object) ['experimentid' => $experiment, 'cellkey' => $name,
            'seed' => 1, 'replication' => 1, 'status' => $status, 'usermodified' => 2, 'timecreated' => $now,
            'timemodified' => $now]);
        $user = $account('catlab_' . $name, 'catlab_' . $name . '@catlab.invalid', 'Of-before-1!');
        $person = ['runid' => $run, 'stratum' => 'conforming', 'abilityglobal' => 0.5, 'profilejson' => '{"global":0.5}',
            'moodleuserid' => $user, 'timecreated' => $now, 'timemodified' => $now];
        if (isset($DB->get_columns('local_catquizlab_person')['twinid'])) {
            $person['twinid'] = 'r001-t1';
        }
        $person = $DB->insert_record('local_catquizlab_person', (object) $person);
        $ids['attempt'][$name] = $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run,
            'personid' => $person, 'status' => $sitting, 'tracejson' => $sitting === 20 ? '{"finaltheta":0.4,"items":[1,2]}' : null,
            'timecreated' => $now, 'timemodified' => $now]);
        $ids['user'][$name] = $user;
        $ids['run'][$name] = $run;
    }
    $DB->insert_record('local_catquizlab_result', (object) ['runid' => $ids['run']['finished'], 'metric' => 'rmse',
        'scope' => 'run', 'value' => 0.1, 'timecreated' => $now]);
    // The scales of a run set up twice, from before a node had a name of its own.
    $ids['scalemap'] = in_array('local_catquizlab_scalemap', $tables, true)
        && !isset($DB->get_columns('local_catquizlab_scalemap')['nodekey']);
    $nodes = [[71, 0, null, null], [71, 1, 1, null], [71, 2, 1, 2], [72, 0, null, null]];
    foreach ($ids['scalemap'] ? $nodes : [] as $number => $node) {
        $DB->insert_record('local_catquizlab_scalemap', (object) ['runid' => $ids['run']['finished'], 'catscaleid' => $number + 1,
            'contextid' => $node[0], 'level' => $node[1], 'categoryindex' => $node[2], 'subscaleindex' => $node[3], 'name' => 'x']);
    }
    // Switched on by the site, off by an upgrade of that time.
    set_config('enabled', 1, 'local_catquizlab');
    $DB->set_field('task_scheduled', 'disabled', 1, ['classname' => '\\local_catquizlab\\task\\pipeline_tick']);
    $ids['from'] = (int) get_config('local_catquizlab', 'version');
    // Somebody whose name begins like theirs, and whose address says it is a person.
    $ids['user']['person'] = $account('catlab_teacher', 'teacher@example.com', 'Of-before-1!');
    // A service key as the setup stored one.
    $service = $DB->get_field('external_services', 'id', ['shortname' => 'local_catquizlab_worker']);
    $DB->insert_record('external_tokens', (object) ['token' => str_repeat('a', 32), 'tokentype' => 0, 'userid' => 2,
        'externalserviceid' => $service, 'contextid' => 1, 'creatorid' => 2, 'timecreated' => $now, 'name' => 'w']);
    set_config('worker_token', str_repeat('a', 32), 'local_catquizlab');
    set_config('worker_login_suffix', '!x', 'local_catquizlab');
    foreach ($tables as $table) {
        $ids['counts'][$table] = $DB->count_records($table);
    }
    file_put_contents($given['file'], json_encode($ids));
    cli_writeln(count($tables) . ' tables of version ' . get_config('local_catquizlab', 'version'));
    exit(0);
}

$ids = json_decode((string) file_get_contents($given['file']), true);
$failed = 0;
$check = static function (string $what, bool $holds, string $detail = '') use (&$failed): void {
    cli_writeln(($holds ? 'ok   ' : 'FAIL ') . $what . ($holds || $detail === '' ? '' : ' (' . $detail . ')'));
    $failed += $holds ? 0 : 1;
};
$plugin = new stdClass();
require($CFG->dirroot . '/local/catquizlab/version.php');
$check('at version ' . $plugin->version, (string) get_config('local_catquizlab', 'version') === (string) $plugin->version);
$wrong = [];
foreach ($DB->get_manager()->check_database_schema($DB->get_manager()->get_install_xml_schema()) as $table => $errors) {
    if (str_starts_with($table, 'local_catquizlab')) {
        $wrong[] = $table . ': ' . implode('; ', $errors);
    }
}
$check('the tables are those of a new installation', $wrong === [], implode(' ', $wrong));
foreach ($ids['counts'] as $table => $count) {
    $check('every row of ' . $table, $DB->get_manager()->table_exists($table) && $DB->count_records($table) >= $count);
}
$check('the experiment is read', $DB->get_field('local_catquizlab_experiment', 'name', ['id' => $ids['experiment']])
    === 'Of the first version');
$check('the collected trace is the same', $DB->get_field('local_catquizlab_attempt', 'tracejson', [
    'id' => $ids['attempt']['finished']]) === '{"finaltheta":0.4,"items":[1,2]}');
if ($ids['scalemap']) {
    $check('every scale has its place and its generation', array_values(array_map(
        static fn(stdClass $row): string => $row->generation . $row->nodekey,
        $DB->get_records('local_catquizlab_scalemap', null, 'id')
    )) === ['1root', '1c1', '1c1s2', '2root']);
}
$check('every twin is claimed once', !isset($DB->get_columns('local_catquizlab_person')['twinid'])
    || $ids['from'] >= 2026100100 || $DB->count_records('local_catquizlab_twinclaim')
        >= $DB->count_records_select('local_catquizlab_person', 'twinid IS NOT NULL'));
$check('the pipeline runs where the site had switched it on', $ids['from'] >= 2026091902 || (int) $DB->get_field(
    'task_scheduled',
    'disabled',
    ['classname' => '\\local_catquizlab\\task\\pipeline_tick']
) === 0);
$suspended = static fn(string $who): int => (int) $DB->get_field('user', 'suspended', ['id' => $ids['user'][$who]]);
$check('accounts nobody plays with are closed', $suspended('finished') === 1 && $suspended('waiting') === 1);
$check('without a password', $DB->get_field('user', 'password', ['id' => $ids['user']['finished']]) === AUTH_PASSWORD_NOT_CACHED);
$check('the one in play stays open', $suspended('playing') === 0);
$check('a person\'s account is not theirs to close', $suspended('person') === 0
    && $DB->get_field('user', 'password', ['id' => $ids['user']['person']]) !== AUTH_PASSWORD_NOT_CACHED);
$token = (string) get_config('local_catquizlab', 'worker_token');
$check('the service key is a new one', $token !== str_repeat('a', 32) && $DB->record_exists('external_tokens', ['token' => $token])
    && !$DB->record_exists('external_tokens', ['token' => str_repeat('a', 32)]));
$check('no suffix is kept', get_config('local_catquizlab', 'worker_login_suffix') === false);
exit($failed > 0 ? 1 : 0);
