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
 * What tools/artifact_drill.sh asks of a site before and after it installs, restores and uninstalls the plugin (#204).
 *
 * drill_check.php --config=PATH/config.php --phase=PHASE [--file=FILE]
 *
 *   installed    the version of version.php, the tables of install.xml, everything off, no account made yet
 *   foreign      make what is not the plugin's: an account with a similar name, a service, a role, a token, a file
 *   working      a sitting claimed by a worker, its account open, a second one waiting; a digest of everything into --file
 *   restored     everything as in --file; the worker of before is gone: its sitting is taken back, its account closed, and
 *                played on by another
 *   again        installed a second time and a run set up: people of its own, nobody of the first installation open
 *   uninstalled  no open account, no service, token, role, task, setting or file of the plugin; what is foreign unchanged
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

$phase = $given['phase'] ?? '';
$failed = 0;
$check = static function (string $what, bool $holds, string $detail = '') use (&$failed, $phase): void {
    cli_writeln(($holds ? 'ok   ' : 'FAIL ') . $phase . ': ' . $what . ($holds || $detail === '' ? '' : ' (' . $detail . ')'));
    $failed += $holds ? 0 : 1;
};
$admin = get_admin();
if (!$admin instanceof stdClass) {
    throw new RuntimeException('No administrator');
}
\core\session\manager::set_user($admin);

$foreign = static function () use ($DB): array {
    $out = [];
    foreach (['foreign_operator', 'catlab_teacher', 'catquizlab_fan'] as $name) {
        $user = $DB->get_record('user', ['username' => $name], 'id, auth, suspended, deleted, email, password');
        $out['user ' . $name] = $user ? implode('|', (array) $user) : 'none';
    }
    $out['role'] = (string) $DB->get_field('role', 'archetype', ['shortname' => 'foreignrole']);
    $out['service'] = (string) $DB->get_field('external_services', 'enabled', ['shortname' => 'foreign_service']);
    $out['token'] = (string) $DB->get_field('external_tokens', 'token', ['token' => str_repeat('f0', 16)]);
    $out['setting'] = (string) get_config('local_foreign', 'x');
    $context = context_system::instance();
    $out['file'] = get_file_storage()->file_exists($context->id, 'local_foreign', 'things', 0, '/', 'x.txt') ? 'x' : '';
    return $out;
};
$digest = static function () use ($DB): array {
    $out = [];
    foreach ($DB->get_tables(false) as $table) {
        $ours = str_starts_with($table, 'local_catquizlab_') || str_starts_with($table, 'local_catquiz_')
            || str_starts_with($table, 'adaptivequiz') || str_starts_with($table, 'question_')
            || in_array($table, ['user', 'course', 'course_modules', 'role_assignments', 'external_tokens'], true);
        if (!$ours) {
            continue;
        }
        $hash = hash_init('sha256');
        $rows = $DB->get_recordset($table, null, 'id');
        $count = 0;
        foreach ($rows as $row) {
            if ($table === 'user') {
                unset($row->lastaccess, $row->lastlogin, $row->currentlogin);
            }
            // The clock of the course caches: purged after a restore.
            unset($row->cacherev);
            hash_update($hash, (string) json_encode($row));
            $count++;
        }
        $rows->close();
        $out[$table] = $count . ':' . substr(hash_final($hash), 0, 16);
    }
    $out['settings'] = hash('sha256', (string) json_encode($DB->get_records_select(
        'config_plugins',
        "plugin = 'local_catquizlab'",
        null,
        'name',
        'name, value'
    ) ? array_map(
        static fn(\stdClass $r): array => [$r->name, $r->value],
        array_values($DB->get_records('config_plugins', ['plugin' => 'local_catquizlab'], 'name', 'id, name, value'))
    ) : []));
    $files = [];
    foreach ($DB->get_records('files', ['component' => 'local_catquizlab'], 'id') as $file) {
        if ($file->filename !== '.') {
            // Read, not taken from the table: the backup's file area has to be there as well.
            $stored = get_file_storage()->get_file_by_id($file->id);
            $content = $stored instanceof stored_file ? hash('sha256', $stored->get_content()) : 'missing';
            $files[] = $file->filename . ':' . $content;
        }
    }
    $out['files'] = implode(',', $files);
    return $out;
};
$schema = static function () use ($DB): array {
    $wrong = [];
    foreach ($DB->get_manager()->check_database_schema($DB->get_manager()->get_install_xml_schema()) as $table => $errors) {
        if (str_starts_with($table, 'local_catquizlab')) {
            $wrong[] = $table . ': ' . implode('; ', $errors);
        }
    }
    return $wrong;
};
// A claim as a worker makes it: through the function it calls, as the account it calls with.
$claim = static function (string $workerid): array {
    $account = core_user::get_user_by_username('catquizlab_worker');
    if (!is_object($account)) {
        throw new coding_exception('The worker has no account');
    }
    \core\session\manager::set_user($account);
    $job = \local_catquizlab\external\job_claim::clean_returnvalue(
        \local_catquizlab\external\job_claim::execute_returns(),
        \local_catquizlab\external\job_claim::execute(
            $workerid,
            \local_catquizlab\external\job_claim::WORKER_CONTRACT,
            \local_catquizlab\local\worker_registry::generation_of($workerid)
        )
    );

    return $job + ['generation' => \local_catquizlab\local\worker_registry::generation_of($workerid)];
};
$signsin = static function (int $userid, string $password) use ($DB): bool {
    $_SERVER['HTTP_USER_AGENT'] = 'drill';
    $log = ini_set('error_log', '/dev/null');
    $user = $userid > 0 ? authenticate_user_login($DB->get_field('user', 'username', ['id' => $userid]), $password) : false;
    ini_set('error_log', (string) $log);

    return (bool) $user;
};

if ($phase === 'installed') {
    $plugin = new stdClass();
    require($CFG->dirroot . '/local/catquizlab/version.php');
    $check('version ' . $plugin->version, (string) get_config('local_catquizlab', 'version') === (string) $plugin->version);
    $check('the tables of install.xml', $schema() === [], implode(' ', $schema()));
    $check('experiments are off', !get_config('local_catquizlab', 'enabled'));
    $check('workers are off', !get_config('local_catquizlab', 'worker_exec_enabled'));
    $check('runs are not handed on', !get_config('local_catquizlab', 'hub_offered'));
    $check('not a hub', get_config('local_catquizlab', 'instancerole') !== 'hub');
    foreach (['local_catquizlab_worker', 'local_catquizlab_hub'] as $service) {
        $check($service . ' is off', $DB->get_field('external_services', 'enabled', ['shortname' => $service]) == 0);
    }
    $check('no worker account', !$DB->record_exists('user', ['username' => 'catquizlab_worker', 'deleted' => 0]));
    $check('the engine is found', \local_catquizlab\local\environment::engine_available());
} else if ($phase === 'foreign') {
    foreach (['foreign_operator', 'catlab_teacher', 'catquizlab_fan'] as $name) {
        if (!$DB->record_exists('user', ['username' => $name])) {
            $create((object) ['username' => $name, 'password' => 'Foreign-1!', 'firstname' => $name, 'lastname' => 'F',
                'email' => $name . '@example.com', 'auth' => 'manual', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id]);
        }
    }
    if (!$DB->record_exists('role', ['shortname' => 'foreignrole'])) {
        create_role('Foreign', 'foreignrole', '', 'user');
        $service = $DB->insert_record('external_services', (object) ['name' => 'Foreign', 'shortname' => 'foreign_service',
            'enabled' => 1, 'restrictedusers' => 0, 'downloadfiles' => 0, 'uploadfiles' => 0, 'timecreated' => 1]);
        $DB->insert_record('external_tokens', (object) ['token' => str_repeat('f0', 16), 'tokentype' => 0,
            'userid' => $DB->get_field('user', 'id', ['username' => 'foreign_operator']), 'externalserviceid' => $service,
            'contextid' => context_system::instance()->id, 'creatorid' => 2, 'timecreated' => 1, 'name' => 'f']);
        set_config('x', 'y', 'local_foreign');
        get_file_storage()->create_file_from_string(['contextid' => context_system::instance()->id,
            'component' => 'local_foreign', 'filearea' => 'things', 'itemid' => 0, 'filepath' => '/', 'filename' => 'x.txt'], 'x');
    }
    file_put_contents($given['file'], json_encode($foreign()));
    $check('made', $foreign()['role'] === 'user');
} else if ($phase === 'working') {
    // As the site was when its backup was taken: the worker's access set up, one sitting in play, others waiting.
    $check('the worker\'s access is set up', \local_catquizlab\local\worker_access::ensure()['ok']);
    set_config('enabled', 1, 'local_catquizlab');
    \local_catquizlab\local\worker_registry::acquire_slot(1, 'drill-before');
    $job = $claim('drill-before');
    $check('a sitting is handed out', !empty($job['hasjob']), (string) ($job['message'] ?? ''));
    $opened = $signsin((int) ($job['userid'] ?? 0), (string) ($job['password'] ?? ''));
    $check('its account is open with the password of the claim', $opened);
    $check('and with no other', !$signsin((int) ($job['userid'] ?? 0), (string) ($job['userid'] ?? '')));
    file_put_contents($given['file'], json_encode(['digest' => $digest(), 'job' => $job, 'foreign' => $foreign()]));
} else if ($phase === 'restored') {
    $before = json_decode((string) file_get_contents($given['file']), true);
    $now = $digest();
    $different = array_keys(array_diff_assoc($before['digest'], $now) + array_diff_assoc($now, $before['digest']));
    $check('every row and file as it was backed up', $different === [], implode(' ', $different));
    $check('the tables of install.xml', $schema() === [], implode(' ', $schema()));
    $check('what is foreign, too', $foreign() === $before['foreign']);
    // The worker of before is not here. Its lease ends, as it does after a crash; the maintenance takes the sitting back.
    $sitting = (int) $before['job']['attemptid'];
    $userid = (int) $before['job']['userid'];
    $DB->set_field('local_catquizlab_attempt', 'leaseexpires', 1, ['id' => $sitting]);
    $DB->set_field('local_catquizlab_attempt', 'timemodified', 1, ['id' => $sitting]);
    $DB->set_field('local_catquizlab_worker', 'heartbeat', 1, ['workerid' => 'drill-before']);
    ob_start();
    (new \local_catquizlab\task\pipeline_tick())->execute();
    ob_end_clean();
    $status = (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $sitting]);
    $check('its sitting waits again', $status === \local_catquizlab\local\attempt_scheduler::STATUS_QUEUED, 'status ' . $status);
    $check('its account is closed', !$signsin($userid, (string) $before['job']['password']));
    $late = \local_catquizlab\external\job_complete::execute($sitting, 'finished', 1, 0, '', '', 'drill-before', '', (int)
        $before['job']['executionid'], (string) $before['job']['generation']);
    $check('its late report changes nothing', (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $sitting])
        === \local_catquizlab\local\attempt_scheduler::STATUS_QUEUED, (string) json_encode($late));
    $DB->set_field('local_catquizlab_attempt', 'nextruntime', 0, []);
    \local_catquizlab\local\worker_registry::acquire_slot(1, 'drill-after');
    $job = $claim('drill-after');
    $check('another worker goes on', !empty($job['hasjob']), (string) ($job['message'] ?? ''));
    $check('with a password of its own', ($job['password'] ?? '') !== $before['job']['password']
        && $signsin((int) ($job['userid'] ?? 0), (string) ($job['password'] ?? '')));
} else if ($phase === 'uninstalled') {
    $ours = $DB->sql_like('email', ':address');
    $accounts = ['address' => '%@catlab.invalid'];
    $check('there were simulated people', $DB->record_exists_select('user', $ours, $accounts));
    $check('none of them can sign in', !$DB->record_exists_select('user', "$ours AND deleted = 0 AND suspended = 0", $accounts));
    $check('none of them has a password', !$DB->record_exists_select(
        'user',
        "$ours AND password <> :none",
        $accounts + ['none' => AUTH_PASSWORD_NOT_CACHED]
    ));
    $check('none of them is signed in', !$DB->record_exists_sql(
        "SELECT 1 FROM {sessions} s JOIN {user} u ON u.id = s.userid WHERE $ours",
        $accounts
    ));
    $check('no worker account', !$DB->record_exists('user', ['username' => 'catquizlab_worker', 'deleted' => 0]));
    $check('no role', !$DB->record_exists('role', ['shortname' => 'catquizlabworker']));
    $named = ['external_services', 'external_functions', 'capabilities', 'task_scheduled', 'task_adhoc', 'files',
        'events_handlers'];
    foreach ($named as $table) {
        if ($DB->get_manager()->table_exists($table) && isset($DB->get_columns($table)['component'])) {
            $check('nothing in ' . $table, !$DB->record_exists($table, ['component' => 'local_catquizlab']));
        }
    }
    $check('no token of its services', !$DB->record_exists_sql('SELECT 1 FROM {external_tokens} t
        LEFT JOIN {external_services} s ON s.id = t.externalserviceid WHERE t.externalserviceid > 0 AND s.id IS NULL'));
    $check('no setting', !$DB->record_exists('config_plugins', ['plugin' => 'local_catquizlab']));
    $tables = array_filter($DB->get_tables(false), static fn(string $t): bool => str_starts_with($t, 'local_catquizlab_'));
    $check('no table', $tables === [], implode(' ', $tables));
    foreach (['local_catquizlab', 'catquizlab'] as $directory) {
        $check('no directory ' . $directory, !file_exists($CFG->dataroot . '/' . $directory));
    }
    $check('what is foreign is unchanged', $foreign() === json_decode((string) file_get_contents($given['file']), true));
} else if ($phase === 'again') {
    // Beside the closed accounts of the first installation: people of its own, closed until they are played with.
    $people = $DB->get_records_sql('SELECT u.id, u.suspended, u.timecreated FROM {local_catquizlab_person} p
        JOIN {user} u ON u.id = p.moodleuserid');
    $check('simulated people are made', count($people) > 0);
    $check('all of them closed', array_filter($people, static fn(\stdClass $u): bool => (int) $u->suspended !== 1) === []);
    $check('nobody of the first installation is open', !$DB->record_exists_select(
        'user',
        $DB->sql_like('email', ':address') . ' AND deleted = 0 AND suspended = 0',
        ['address' => '%@catlab.invalid']
    ));
    $check('what is foreign is unchanged', $foreign() === json_decode((string) file_get_contents($given['file']), true));
} else {
    cli_error('Unknown phase', 2);
}
exit($failed > 0 ? 1 : 0);
