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
 * The states of CLARA run 103 and run 120 on a provisioned run of an older version, for the upgrade job (#173 DoD05).
 *
 * Run before the upgrade, on the older installation (this file copied into its cli folder, like upgrade_check.php: it
 * uses only Moodle's database API). On the newest provisioned run ("Upgrade: provisioned", e2e_prepare.php), on its
 * real activity, in the shapes the operator's SQL found on CLARA — none of CLARA's data:
 *
 * - run 103: two sittings whose person has two activity attempts each, generation A complete (closed by the time
 *   limit) and generation B in progress, each with its question usage in the activity's context; the sittings without
 *   a binding (no engine attempt), one failed and one queued, their histories without an execution id — the record of
 *   0.7.83 and earlier;
 * - run 120: one sitting whose person has a question usage in the activity's context and a CAT attempt of the engine
 *   that names an activity attempt that does not exist; no activity attempt;
 * - foreign data: an account that is not the lab's with an activity attempt of its own on the same activity, its usage,
 *   and a CAT attempt — nothing of the lab may change them.
 *
 * Writes what it made as JSON to --out, for legacy_recovery_check.php after the upgrade. Never on a real installation:
 * it refuses unless the site is named "Upgrade" (the upgrade job's install_database.php --shortname=upgrade).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

global $DB;

[$options] = cli_get_params(['out' => '']);
if ((string) $options['out'] === '') {
    cli_error('--out=FILE is required');
}
if ((string) $DB->get_field('course', 'shortname', ['id' => SITEID]) !== 'upgrade') {
    cli_error('Only on the upgrade job\'s site (short name "upgrade"): this writes made-up engine data.');
}

/**
 * Insert a row with the columns the table has (the older and the newer schemas differ).
 *
 * @param string $table The table.
 * @param array<mixed> $row Column => value.
 * @return int The id.
 */
function local_catquizlab_seed_insert(string $table, array $row): int {
    global $DB;
    $columns = $DB->get_columns($table);

    return (int) $DB->insert_record($table, (object) array_intersect_key($row, $columns));
}

$runs = $DB->get_records_select('local_catquizlab_run', 'testcmid > 0', [], 'id DESC', 'id, experimentid, testcmid', 0, 1);
$run = reset($runs);
if (!$run) {
    cli_error('No provisioned run: run e2e_prepare.php first.');
}
$cm = $DB->get_record('course_modules', ['id' => (int) $run->testcmid], 'id, instance, course', MUST_EXIST);
$contextid = (int) \context_module::instance((int) $cm->id)->id;
$persons = array_values($DB->get_records(
    'local_catquizlab_person',
    ['runid' => (int) $run->id],
    'id ASC',
    'id, moodleuserid'
));
if (count($persons) < 3) {
    cli_error('The provisioned run has ' . count($persons) . ' person(s); three are needed.');
}
$sittings = [];
foreach ($persons as $person) {
    $sitting = $DB->get_record('local_catquizlab_attempt', ['personid' => (int) $person->id], 'id', IGNORE_MULTIPLE);
    if (!$sitting) {
        cli_error('Person ' . $person->id . ' has no sitting.');
    }
    $sittings[] = (int) $sitting->id;
}
$now = time();
$usage = static fn(int $context): int => local_catquizlab_seed_insert('question_usages', ['contextid' => $context,
    'component' => 'mod_adaptivequiz', 'preferredbehaviour' => 'deferredfeedback']);
$out = ['runid' => (int) $run->id, 'experimentid' => (int) $run->experimentid, 'cmid' => (int) $cm->id,
    'instance' => (int) $cm->instance, 'run103' => [], 'run120' => [], 'foreign' => []];

// Run 103: two generations each, no binding, a record without execution ids.
foreach ([0, 1] as $i) {
    $userid = (int) $persons[$i]->moodleuserid;
    $a = local_catquizlab_seed_insert('adaptivequiz_attempt', ['instance' => (int) $cm->instance, 'userid' => $userid,
        'uniqueid' => $usage($contextid), 'attemptstate' => 'complete', 'attemptstopcriteria' => 'time limit',
        'stopcode' => 'timelimit', 'questionsattempted' => 1362 + $i, 'timecreated' => $now - 3 * DAYSECS,
        'timemodified' => $now - 2 * DAYSECS]);
    $b = local_catquizlab_seed_insert('adaptivequiz_attempt', ['instance' => (int) $cm->instance, 'userid' => $userid,
        'uniqueid' => $usage($contextid), 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '',
        'questionsattempted' => 1000, 'timecreated' => $now - DAYSECS, 'timemodified' => $now - DAYSECS + 5400]);
    $DB->update_record('local_catquizlab_attempt', (object) ['id' => $sittings[$i],
        'status' => $i === 0 ? 40 : 0, 'tries' => 2, 'engineattemptid' => null,
        'lasterror' => 'Attempt did not reach the finish page after 1000 answer(s).', 'timemodified' => $now - 3600]);
    $tries = [[1, 'started', -3 * DAYSECS], [1, 'failed', -2 * DAYSECS], [2, 'started', -DAYSECS], [2, 'failed', -3600]];
    foreach ($tries as [$tryno, $outcome, $ago]) {
        local_catquizlab_seed_insert('local_catquizlab_attemptlog', ['attemptid' => $sittings[$i], 'runid' => (int) $run->id,
            'tryno' => $tryno, 'outcome' => $outcome, 'reasoncode' => $outcome === 'failed' ? 'navigation_error' : null,
            'detail' => $outcome === 'failed' ? 'Attempt did not reach the finish page after 1000 answer(s).' : null,
            'timecreated' => $now + $ago]);
    }
    $out['run103'][] = ['sitting' => $sittings[$i], 'userid' => $userid, 'engineattempts' => [$a, $b],
        'status' => $i === 0 ? 40 : 0, 'lasterror' => 'Attempt did not reach the finish page after 1000 answer(s).'];
}

// Run 120: a usage and a CAT attempt that names an activity attempt that is not there.
$userid = (int) $persons[2]->moodleuserid;
$orphanusage = $usage($contextid);
$missinghost = (int) $DB->get_field_sql('SELECT COALESCE(MAX(id), 0) FROM {adaptivequiz_attempt}') + 1000;
$catattempt = $DB->get_manager()->table_exists('local_catquiz_attempts')
    ? local_catquizlab_seed_insert('local_catquiz_attempts', ['userid' => $userid, 'scaleid' => 0, 'contextid' => $contextid,
        'courseid' => (int) $cm->course, 'attemptid' => $missinghost, 'component' => 'mod_adaptivequiz',
        'instanceid' => (int) $cm->instance, 'teststrategy' => 1, 'status' => 0, 'total_number_of_testitems' => 0,
        'number_of_testitems_used' => 0, 'starttime' => $now - 7200, 'endtime' => 0, 'json' => '{}', 'debug_info' => '',
        'timecreated' => $now - 7200, 'timemodified' => $now - 7200]) : 0;
$DB->update_record('local_catquizlab_attempt', (object) ['id' => $sittings[2], 'status' => 40, 'tries' => 1,
    'engineattemptid' => null, 'lasterror' => '[identity:foreign-usage] the usage shown belongs to no attempt',
    'timemodified' => $now - 3600]);
$out['run120'] = ['sitting' => $sittings[2], 'userid' => $userid, 'usage' => $orphanusage, 'missinghost' => $missinghost,
    'catattempt' => $catattempt];

// Foreign data: an account that is not the lab's, on the same activity.
$foreignuser = local_catquizlab_seed_insert('user', ['auth' => 'manual', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
    'username' => 'foreign' . $now, 'firstname' => 'Foreign', 'lastname' => 'Learner', 'email' => 'foreign@example.com',
    'timecreated' => $now, 'timemodified' => $now]);
$foreignusage = $usage($contextid);
$foreignattempt = local_catquizlab_seed_insert('adaptivequiz_attempt', ['instance' => (int) $cm->instance,
    'userid' => $foreignuser, 'uniqueid' => $foreignusage, 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '',
    'questionsattempted' => 7, 'timecreated' => $now - 600, 'timemodified' => $now - 300]);
$foreigncat = $DB->get_manager()->table_exists('local_catquiz_attempts')
    ? local_catquizlab_seed_insert('local_catquiz_attempts', ['userid' => $foreignuser, 'scaleid' => 0,
        'contextid' => $contextid, 'courseid' => (int) $cm->course, 'attemptid' => $foreignattempt,
        'component' => 'mod_adaptivequiz', 'instanceid' => (int) $cm->instance, 'teststrategy' => 1, 'status' => 0,
        'total_number_of_testitems' => 0, 'number_of_testitems_used' => 7, 'starttime' => $now - 600, 'endtime' => 0,
        'json' => '{}', 'debug_info' => '', 'timecreated' => $now - 600, 'timemodified' => $now - 300]) : 0;
$out['foreign'] = ['userid' => $foreignuser, 'usage' => $foreignusage, 'engineattempt' => $foreignattempt,
    'catattempt' => $foreigncat];

file_put_contents((string) $options['out'], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
cli_writeln('Seeded on run ' . $run->id . ': run 103 shape on sittings ' . $sittings[0] . ', ' . $sittings[1]
    . '; run 120 shape on sitting ' . $sittings[2] . ' (usage ' . $orphanusage . ', CAT attempt ' . $catattempt
    . ' naming the missing activity attempt ' . $missinghost . '); foreign account ' . $foreignuser . ' (attempt '
    . $foreignattempt . ', usage ' . $foreignusage . ', CAT attempt ' . $foreigncat . ').');
