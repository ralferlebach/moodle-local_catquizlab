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
 * A sitting on hold to discard and start again through the interface, and a change behind the page's back (R2, #181
 * DoD03, order of 01.12.2026 §3.1: the confirmation checks what was shown).
 *
 *   php local/catquizlab/cli/seed_restart.php --runid=N            A queued sitting of the provisioned run N (a real
 *       activity, e2e_prepare.php) put on hold: its engine attempt ended by the host's time limit after 3 answers, bound
 *       to it, with a real question usage in the activity's context. Prints RESTART_SITTING=<id>.
 *   php local/catquizlab/cli/seed_restart.php --change=S           A second engine attempt of sitting S's account in the
 *       same activity, as another process might leave one between the page and the confirmation. Prints CHANGED=<id>.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/questionlib.php');

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;

[$options] = cli_get_params(['runid' => 0, 'change' => 0]);
\core\session\manager::set_user(get_admin());

/**
 * An engine attempt of an account in a run's activity, with a real question usage.
 *
 * @param int $runid The run.
 * @param int $userid The account.
 * @param int $answered Its count.
 * @param bool $complete Ended (true) or still in progress (false).
 * @return int The attempt.
 */
function seed_restart_host(int $runid, int $userid, int $answered, bool $complete = true): int {
    global $DB;

    $cm = get_coursemodule_from_id(
        'adaptivequiz',
        (int) $DB->get_field('local_catquizlab_run', 'testcmid', ['id' => $runid]),
        0,
        false,
        MUST_EXIST
    );
    $quba = question_engine::make_questions_usage_by_activity('mod_adaptivequiz', context_module::instance((int) $cm->id));
    $quba->set_preferred_behaviour('deferredfeedback');
    question_engine::save_questions_usage_by_activity($quba);
    $columns = $DB->get_columns('adaptivequiz_attempt');
    $row = ['instance' => (int) $cm->instance, 'userid' => $userid, 'uniqueid' => (int) $quba->get_id(),
        'attemptstate' => $complete ? 'complete' : 'inprogress', 'attemptstopcriteria' => $complete ? 'Time exceeded' : '',
        'questionsattempted' => $answered, 'timecreated' => time() - 3600, 'timemodified' => time() - 60];
    if ($complete && isset($columns['stopcode'])) {
        $row['stopcode'] = 'timelimit';
    }

    return (int) $DB->insert_record('adaptivequiz_attempt', (object) $row);
}

if ((int) $options['change'] > 0) {
    $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => (int) $options['change']], '*', MUST_EXIST);
    $userid = (int) $DB->get_field('local_catquizlab_person', 'moodleuserid', ['id' => $sitting->personid], MUST_EXIST);
    cli_writeln('CHANGED=' . seed_restart_host((int) $sitting->runid, $userid, 1));
    exit(0);
}

$runid = (int) $options['runid'];
$sitting = $DB->get_record_sql(
    "SELECT a.* FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_person} p ON p.id = a.personid
      WHERE a.runid = :runid AND a.status = :queued AND p.moodleuserid IS NOT NULL
   ORDER BY a.id",
    ['runid' => $runid, 'queued' => attempt_scheduler::STATUS_QUEUED],
    IGNORE_MULTIPLE
);
if (!$sitting) {
    cli_error('No queued sitting with an account in run ' . $runid . '.');
}
$userid = (int) $DB->get_field('local_catquizlab_person', 'moodleuserid', ['id' => $sitting->personid]);
// The held sitting's own engine attempt is in progress (CI 0.7.96, Interface legacy, 05.12.2026): a complete one is
// collected by the host reconciliation sweep (host_reconciliation::sweep(): a sitting whose bound attempt the host has
// completed is collected, not played again) — when cron runs between the seed and the test's last step, the sitting
// was no longer on hold and the test saw "not started again (status:25)" instead of the refusal it checks.
$engine = seed_restart_host($runid, $userid, 3, false);
$execution = attempt_history::record((int) $sitting->id, attempt_history::STARTED, ['workerid' => 'seed-worker', 'tryno' => 1,
    'executionid' => 0]);
$DB->set_field('local_catquizlab_attemptlog', 'executionid', $execution, ['id' => $execution]);
$DB->update_record('local_catquizlab_attempt', (object) ['id' => $sitting->id, 'status' => attempt_scheduler::STATUS_FAILED,
    'tries' => 3, 'executionid' => $execution, 'engineattemptid' => $engine, 'leaseowner' => null, 'leaseexpires' => 0,
    'nextruntime' => time() + 30 * DAYSECS, 'lasterror' => '[budget] seeded: on hold for the restart test',
    'timemodified' => time()]);
attempt_history::record((int) $sitting->id, attempt_history::FAILED, ['workerid' => 'seed-worker', 'executionid' => $execution,
    'engineattemptid' => $engine, 'reasoncode' => 'budget_violation', 'detail' => 'seeded failure']);
attempt_history::record((int) $sitting->id, attempt_history::HELD, ['reasoncode' => 'budget_violation',
    'detail' => 'seeded: held for a decision']);
cli_writeln('RESTART_SITTING=' . (int) $sitting->id);
cli_writeln('RESTART_RUNID=' . $runid);
