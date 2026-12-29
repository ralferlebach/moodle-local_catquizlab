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
 * The binding of a sitting's engine attempt against real concurrent processes and an adversarial caller (R2-P0-1,
 * #173 AK09/DoD03/DoD05, #184 DoD02).
 *
 * PHPUnit runs in one process with one database connection, and the database's advisory locks are re-entrant per
 * connection: what two processes do at once cannot be tested there. This script starts real PHP processes against the
 * real site — each with its own connection, its own lock holder — and calls the worker's web services the way a worker
 * (or anything holding a worker token) can: sitting_bind, job_complete, worker_heartbeat. The question usages are real
 * (question_engine, in the activity's context); the activity attempts are rows of the run's real activity.
 *
 * Cases, each from the same instant in --processes processes:
 *   duplicate   every process binds the same usage as the lease holder: exactly one makes the binding, the others
 *               confirm it; one "bound" history row for the execution.
 *   generations an old execution (reaped, its slot id taken by a new generation) and the new one bind, report and
 *               beat at once: only the new one's calls change anything; the old one's are fenced and recorded.
 *   adversarial a usage of another component, of another activity's context, a deleted usage, an attempt the host
 *               ended, another account's attempt and a second attempt of the account: each refused with its own reason,
 *               nothing bound, a "bindrefused" row with the reason.
 *   claims      direct job_claim calls at once of a worker whose planned start is more than an hour ahead and of one
 *               asked to stop, with heartbeats between: refused (notyet with the seconds left, draining), nothing leased,
 *               start and stop unchanged (#184 AK01/AK02, DoD02).
 *   hygiene     four processes run the tick's hygiene at once while a fifth finishes a start in progress: no activity
 *               attempt deleted, each start recorded "kept" at most once (#178 AK04/AK06, R2-P0-2 T4). The same ticks
 *               hand the failed starts to the host: the lab's own idle one is removed exactly once (one history row),
 *               a failed start of a sitting being played and the account's failed start in an activity of no run stay
 *               unchanged (#178 AK02/03, DoD02).
 *   reap        one process binds while another reaps the worker (its heartbeat run out): bound and released, or fenced —
 *               never a binding of an execution that no longer holds the lease.
 *   barrier     a start step by step as the host makes it — the activity attempt inserted, the CAT model's callback, the
 *               usage saved and linked, the binding — with four ticks of the hygiene at once after each step: nothing
 *               deleted at any step, the binding made, no orphan (every usage with its attempt, the CAT attempt's
 *               activity attempt there) (#178 DoD01/DoD02).
 *   rollback    a start whose transaction (activity attempt and CAT callback) is rolled back while four ticks run: they
 *               see nothing of it, decide nothing about it, and after the rollback nothing of it is left (#178 DoD02).
 *   registry    a live process with its lease and, at once, starts and completions of its worker id without a generation:
 *               none adopted, none applied, generation and lease kept; five rounds each of the drain's compare-and-set
 *               and the dead-process reaper against a new registration of the same id: neither touches a process it did
 *               not read (#184 AK01/AK02/DoD02, re-audit 08.12.2026); five rounds of adoptions at once of a free id: at
 *               most one adopted, with the generation the registry holds (2026120900, #184 AK04).
 *   entrypoints the tick through Moodle's own entry points at once — the scheduled pipeline tick (admin/cli/scheduled_task.php)
 *               and two ad hoc kicks (admin/cli/adhoc_task.php) — while the host finishes one start and rolls another
 *               back: starts in progress kept, the lab's own idle failed start removed once, a foreign activity's
 *               unchanged, the aborted one leaves nothing; exit codes and task log (#178 DoD02, re-audit 16.12.2026).
 *   handshake   the launcher waiting for the process it planned (generation G1) while a second process registers the same
 *               worker id and reports it is up: no handshake for G1, its cleanup leaves the other row as it is; a control
 *               round where the planned process reports (#184 AK04/DoD02, re-audit 16.12.2026).
 * Around all cases a fingerprint of everything outside the cases' own sittings (other sittings, activity attempts,
 * usages, histories): unchanged.
 *
 * Writes a JSON report (--report) with every call's answer and the fingerprints; exit 0 only when every invariant held.
 *
 * Options: --runid=N (a provisioned run with at least 22 queued sittings and person accounts, e.g. from e2e_prepare.php
 * --persons=22), --processes=6, --report=FILE. Internal: --child, --case, --sitting, --qubaid, --workerid, --execution,
 * --action, --start.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/questionlib.php');

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\engine_identity;

[$options] = cli_get_params([
    'runid' => 0, 'processes' => 6, 'report' => '',
    'child' => false, 'case' => '', 'sitting' => 0, 'qubaid' => 0, 'workerid' => '', 'execution' => 0, 'action' => 'bind',
    'start' => 0,
]);

\local_catquizlab\local\cli_admin::login();

if (!empty($options['child'])) {
    // One caller: wait for the common start, make the one call, print the answer as JSON.
    while (microtime(true) < (float) $options['start']) {
        usleep(500);
    }
    $sitting = (int) $options['sitting'];
    $worker = (string) $options['workerid'];
    $execution = (int) $options['execution'];
    $answer = [];
    try {
        switch ((string) $options['action']) {
            case 'bind':
                $answer = \local_catquizlab\external\sitting_bind::execute($sitting, (int) $options['qubaid'], $worker, $execution);
                break;
            case 'report':
                $answer = \local_catquizlab\external\job_complete::execute(
                    $sitting,
                    'failed',
                    1000,
                    0,
                    '[state:unavailable] identity_race: a transient end reported by ' . $worker,
                    '',
                    $worker,
                    '',
                    $execution,
                    // The process's own generation (#184): what is tested here is the execution's fence.
                    \local_catquizlab\local\worker_registry::generation_of($worker)
                );
                break;
            case 'heartbeat':
                $answer = \local_catquizlab\external\worker_heartbeat::execute(
                    $worker,
                    $sitting,
                    'working',
                    '',
                    $execution,
                    \local_catquizlab\local\worker_registry::generation_of($worker)
                );
                break;
            case 'reap':
                $answer = ['reaped' => \local_catquizlab\local\worker_registry::reap()];
                break;
            case 'adopt':
                // A process without a generation reporting its start under the worker id (#184, re-audit 08.12.2026).
                $answer = \local_catquizlab\external\worker_heartbeat::execute($worker, 0, 'starting', '', 0, '');
                break;
            case 'completenogen':
                // A completion naming the lease's execution, without a generation.
                $answer = \local_catquizlab\external\job_complete::execute(
                    $sitting,
                    'failed',
                    10,
                    0,
                    '[state:unavailable] identity_race: no generation',
                    '',
                    $worker,
                    '',
                    $execution,
                    ''
                );
                break;
            case 'askstop':
                // The drain's compare-and-set on the row as this process read it.
                $row = $DB->get_record('local_catquizlab_worker', ['workerid' => $worker]);
                $answer = ['generationread' => '', 'asked' => false];
                if ($row !== false) {
                    $answer = [
                        'generationread' => \local_catquizlab\local\worker_registry::fingerprint((string) ($row->generation ?? '')),
                        'asked' => \local_catquizlab\local\worker_registry::ask_to_stop($row, time()),
                    ];
                }
                break;
            case 'reregister':
                // A new process of the worker id, as the launcher registers it (slot 0: no launcher's slot).
                $id = \local_catquizlab\local\worker_registry::acquire_slot(0, $worker);
                $answer = ['registered' => $id !== null, 'generation' => \local_catquizlab\local\worker_registry::fingerprint(
                    \local_catquizlab\local\worker_registry::generation_of($worker)
                )];
                break;
            case 'reapdead':
                $answer = ['reaped' => \local_catquizlab\local\worker_registry::reap_dead_processes()];
                break;
            case 'claim':
                $answer = \local_catquizlab\external\job_claim::execute(
                    $worker,
                    \local_catquizlab\external\job_claim::WORKER_CONTRACT,
                    \local_catquizlab\local\worker_registry::generation_of($worker)
                );
                break;
            case 'hygiene':
                // The pipeline tick's hygiene through its own entry point, the one the scheduled and the ad-hoc tick call
                // (#178 DoD02, re-audit 08.12.2026): inventory, decisions, failed starts handed to the host.
                $tick = \local_catquizlab\local\engine_hygiene::tick(200);
                $answer = ['count' => $tick['count'], 'initialising' => $tick['initialising'], 'written' => $tick['written'],
                    'verdicts' => $tick['verdicts']];
                break;
            case 'rollbackstart':
                // A host's start that fails (#178 DoD02): the activity attempt and the CAT model's callback in one
                // transaction, held open while the ticks run, then rolled back. --sitting: the account, --qubaid: the
                // activity instance.
                $transaction = $DB->start_delegated_transaction();
                $host = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => (int) $options['qubaid'],
                    'userid' => $sitting, 'uniqueid' => 0, 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '',
                    'questionsattempted' => 0, 'timecreated' => time(), 'timemodified' => time()]);
                if ($DB->get_manager()->table_exists('local_catquiz_attempts') === true) {
                    identity_race_cat($host, $sitting, (int) $options['qubaid']);
                }
                usleep(2500000);
                try {
                    $transaction->rollback(new \moodle_exception('identity_race: the start failed'));
                } catch (\moodle_exception $e) {
                    $answer = ['rolledback' => $host];
                }
                break;
            case 'handshake':
                // The launcher's wait for the process it started (#184 AK04, re-audit 16.12.2026): the generation of its
                // plan (written by the parent before the callers start), its handshake, its cleanup when none came.
                $plan = trim((string) file_get_contents(identity_race_genfile($worker)));
                $wait = new \ReflectionMethod(\local_catquizlab\local\worker_launcher::class, 'await_handshake');
                $handshake = $wait->invoke(null, $worker, $plan, 3.0);
                if (!$handshake['ok']) {
                    \local_catquizlab\local\worker_registry::release($worker, '', $plan);
                }
                $answer = ['ok' => $handshake['ok'], 'reason' => $handshake['reason'],
                    'plan' => \local_catquizlab\local\worker_registry::fingerprint($plan)];
                break;
            case 'takeover':
                // Another process under the same worker id: registered as a new generation, reporting it is up.
                \local_catquizlab\local\worker_registry::acquire_slot(0, $worker);
                $mine = \local_catquizlab\local\worker_registry::generation_of($worker);
                $answer = ['reported' => \local_catquizlab\local\worker_registry::report($worker, 0, 'working', $mine),
                    'generation' => \local_catquizlab\local\worker_registry::fingerprint($mine)];
                break;
            case 'planned':
                // The planned process itself reporting it is up, with the generation of its plan.
                $plan = trim((string) file_get_contents(identity_race_genfile($worker)));
                $answer = ['reported' => \local_catquizlab\local\worker_registry::report($worker, 0, 'working', $plan)];
                break;
            case 'entry':
                // The tick through its real entry points (#178 DoD02, re-audit 16.12.2026): Moodle's own command lines
                // for a scheduled task (--sitting=0: pipeline_tick, with its task lock) and for the ad hoc tasks of a
                // class (--sitting=1: kick_pipeline, which runs the same tick without the scheduled task's lock).
                $cli = is_dir($CFG->dirroot . '/admin/cli') ? $CFG->dirroot . '/admin/cli' : dirname($CFG->dirroot) . '/admin/cli';
                $command = $sitting === 0
                    ? [PHP_BINARY, $cli . '/scheduled_task.php', '--execute=\\local_catquizlab\\task\\pipeline_tick', '--force']
                    : [PHP_BINARY, $cli . '/adhoc_task.php', '--execute', '--force',
                        '--classname=\\local_catquizlab\\task\\kick_pipeline'];
                $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                if ($process === false) {
                    $answer = ['entry' => $sitting === 0 ? 'scheduled' : 'adhoc', 'exit' => -1, 'tail' => ['proc_open failed']];
                    break;
                }
                $out = trim((string) stream_get_contents($pipes[1]) . "\n" . (string) stream_get_contents($pipes[2]));
                fclose($pipes[1]);
                fclose($pipes[2]);
                $answer = ['entry' => $sitting === 0 ? 'scheduled' : 'adhoc', 'exit' => proc_close($process),
                    'tail' => array_slice(preg_split('/\R/', $out) ?: [], -12)];
                break;
            case 'initdone':
                // The host finishing a start: its usage saved and linked (cat_session), sitting = the host attempt.
                $DB->set_field('adaptivequiz_attempt', 'uniqueid', (int) $options['qubaid'], ['id' => $sitting]);
                $answer = ['linked' => $sitting];
                break;
            default:
                throw new coding_exception('unknown action');
        }
    } catch (\Throwable $e) {
        $answer = ['error' => get_class($e) . ': ' . $e->getMessage()];
    }
    // To the parent process through the pipe (a CLI stream, not a page).
    fwrite(STDOUT, json_encode(['action' => (string) $options['action'], 'workerid' => $worker, 'execution' => $execution,
        'answer' => $answer], JSON_THROW_ON_ERROR) . "\n");
    exit(0);
}

$runid = (int) $options['runid'];
if ($runid <= 0) {
    cli_error('--runid=N is required: a provisioned run with queued sittings (e2e_prepare.php --persons=22).');
}
$processes = max(2, (int) $options['processes']);
$run = $DB->get_record('local_catquizlab_run', ['id' => $runid], '*', MUST_EXIST);
$cm = get_coursemodule_from_id('adaptivequiz', (int) $run->testcmid, 0, false, MUST_EXIST);
$context = context_module::instance((int) $cm->id);
$sittings = array_values($DB->get_records_select(
    'local_catquizlab_attempt',
    'runid = :runid AND status = :queued',
    ['runid' => $runid, 'queued' => attempt_scheduler::STATUS_QUEUED],
    'id ASC',
    'id, personid',
    0,
    22
));
if (count($sittings) < 22) {
    cli_error('The run needs at least 22 queued sittings (e2e_prepare.php --persons=22).');
}
$own = array_map(static fn(\stdClass $s): int => (int) $s->id, $sittings);
// A sitting of the run by its place: the run has at least 22, checked above.
$pick = static fn(int $i): int => $own[$i] ?? throw new coding_exception('No sitting ' . $i);

/**
 * A real question usage of the activity module in a context, as the host starts one (saved, no question yet).
 *
 * @param context $context Its context.
 * @param string $component Its component.
 * @return int Its id.
 */
function identity_race_usage(context $context, string $component = 'mod_adaptivequiz'): int {
    $quba = question_engine::make_questions_usage_by_activity($component, $context);
    $quba->set_preferred_behaviour('deferredfeedback');
    question_engine::save_questions_usage_by_activity($quba);

    return (int) $quba->get_id();
}

/**
 * An activity attempt of an account on the run's activity, with its usage.
 *
 * @param int $instance The activity instance.
 * @param int $userid The account.
 * @param int $usage The usage.
 * @param string $state attemptstate.
 * @return int Its id.
 */
function identity_race_host(int $instance, int $userid, int $usage, string $state = 'inprogress'): int {
    global $DB;

    return (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => $instance, 'userid' => $userid,
        'uniqueid' => $usage, 'attemptstate' => $state, 'attemptstopcriteria' => '', 'questionsattempted' => 0,
        'timecreated' => time(), 'timemodified' => time()]);
}

/**
 * The CAT model's record of an activity attempt, as its callback writes it when the host starts one (#178 DoD01).
 *
 * @param int $host The activity attempt.
 * @param int $userid Its account.
 * @param int $instance The activity instance.
 * @return int Its id.
 */
function identity_race_cat(int $host, int $userid, int $instance): int {
    global $DB;

    $cm = get_coursemodule_from_instance('adaptivequiz', $instance, 0, false, MUST_EXIST);
    $row = ['userid' => $userid, 'scaleid' => 0, 'contextid' => (int) context_module::instance((int) $cm->id)->id,
        'courseid' => (int) $cm->course, 'attemptid' => $host, 'component' => 'mod_adaptivequiz', 'instanceid' => $instance,
        'teststrategy' => 1, 'status' => 0, 'total_number_of_testitems' => 0, 'number_of_testitems_used' => 0,
        'starttime' => time(), 'endtime' => 0, 'json' => '{}', 'debug_info' => '', 'timecreated' => time(),
        'timemodified' => time()];

    return (int) $DB->insert_record('local_catquiz_attempts', (object) array_intersect_key(
        $row,
        $DB->get_columns('local_catquiz_attempts')
    ));
}

/**
 * Hand a sitting to a worker as a claim does: a new execution (its "started" history row, whose id is the execution's
 * identity), running, leased.
 *
 * @param int $sitting The sitting.
 * @param string $worker The worker.
 * @param int $started When the execution started (a time in the past for a process that died since).
 * @return int The execution's identity.
 */
function identity_race_lease(int $sitting, string $worker, int $started = 0): int {
    global $DB;

    $started = $started ?: time();
    $tries = (int) $DB->get_field('local_catquizlab_attempt', 'tries', ['id' => $sitting]) + 1;
    $execution = attempt_history::record($sitting, attempt_history::STARTED, ['workerid' => $worker, 'tryno' => $tries,
        'executionid' => 0]);
    $DB->set_field('local_catquizlab_attemptlog', 'executionid', $execution, ['id' => $execution]);
    $DB->set_field('local_catquizlab_attemptlog', 'timecreated', $started, ['id' => $execution]);
    $DB->update_record('local_catquizlab_attempt', (object) ['id' => $sitting, 'status' => attempt_scheduler::STATUS_RUNNING,
        'leaseowner' => $worker, 'executionid' => $execution, 'leaseexpires' => time() + 600, 'tries' => $tries,
        'timemodified' => time()]);

    return $execution;
}

/**
 * The file the parent writes a planned generation to, for the callers of the handshake case.
 *
 * @param string $worker The worker id.
 * @return string
 */
function identity_race_genfile(string $worker): string {
    global $CFG;

    return $CFG->tempdir . '/identity_race_plan_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $worker) . '.txt';
}

/**
 * Start each call in its own PHP process at the same instant and collect the answers.
 *
 * @param mixed[] $calls Each: [action, sitting, qubaid, workerid, execution, delay in seconds after the common start].
 * @return mixed[] The answers, in the order of the calls.
 */
function identity_race_at_once(array $calls): array {
    $start = microtime(true) + 1.5;
    $children = [];
    foreach ($calls as $call) {
        [$action, $sitting, $qubaid, $worker, $execution] = $call;
        $command = [PHP_BINARY, __FILE__, '--child', '--action=' . $action, '--sitting=' . $sitting, '--qubaid=' . $qubaid,
            '--workerid=' . $worker, '--execution=' . $execution, '--start=' . ($start + (float) ($call[5] ?? 0))];
        $handle = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($handle)) {
            cli_error('Could not start a caller.');
        }
        $children[] = [$handle, $pipes];
    }
    $answers = [];
    foreach ($children as [$handle, $pipes]) {
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($handle);
        $answers[] = json_decode($out, true) ?? ['error' => 'no answer: ' . substr($out . ' ' . $err, 0, 400)];
    }

    return $answers;
}

/**
 * A fingerprint of the site outside the given sittings: other sittings, activity attempts, usages, histories.
 *
 * @param int[] $own The cases' own sittings.
 * @param int[] $ownhosts The cases' own activity attempts.
 * @param int[] $ownusages The cases' own usages.
 * @return array<mixed> Table => sha1.
 */
function identity_race_outside(array $own, array $ownhosts, array $ownusages): array {
    global $DB;

    $prints = [];
    $not = static function (array $ids, string $column) use ($DB): array {
        if ($ids === []) {
            return ['1 = 1', []];
        }
        [$sql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'x', false);

        return [$column . ' ' . $sql, $params];
    };
    // Streamed, row by row: a site's question tables are far too large to hold at once.
    $print = static function (string $table, string $where, array $params, string $fields) use ($DB): string {
        $hash = hash_init('sha1');
        $rows = $DB->get_recordset_select($table, $where, $params, 'id', $fields);
        foreach ($rows as $row) {
            hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR));
        }
        $rows->close();

        return hash_final($hash);
    };
    [$w, $p] = $not($own, 'id');
    $prints['local_catquizlab_attempt'] = $print('local_catquizlab_attempt', $w, $p, '*');
    [$w, $p] = $not($own, 'attemptid');
    // The tick's hygiene decides about every run's engine attempts without a usage and keeps each decision in that
    // sitting's history (#178 AK06): those rows are its job, not a change by the cases. What they decided about is
    // checked by the activity attempts below.
    $prints['local_catquizlab_attemptlog'] = $print(
        'local_catquizlab_attemptlog',
        $w . " AND outcome NOT IN ('" . attempt_history::HYGIENE_KEPT . "', '" . attempt_history::HYGIENE_HANDED . "')",
        $p,
        'id, attemptid, outcome, executionid, engineattemptid'
    );
    // Activity attempts row by row: one the host removed as the lab's own idle failed start (verdict "aborted", the
    // hand-over of #178) is left out of the comparison, each other one must stay as it was.
    [$w, $p] = $not($ownhosts, 'id');
    $prints['adaptivequiz_attempt_rows'] = [];
    $rows = $DB->get_recordset_select('adaptivequiz_attempt', $w, $p, 'id');
    foreach ($rows as $row) {
        $prints['adaptivequiz_attempt_rows'][(int) $row->id] = sha1(json_encode($row, JSON_THROW_ON_ERROR));
    }
    $rows->close();
    [$w, $p] = $not($ownusages, 'id');
    $prints['question_usages'] = $print('question_usages', $w, $p, '*');
    [$w, $p] = $not($ownusages, 'questionusageid');
    $prints['question_attempts'] = $print('question_attempts', $w, $p, 'id, questionusageid, slot, questionid');

    return $prints;
}

$report = ['runid' => $runid, 'processes' => $processes, 'cases' => [], 'fails' => []];
$fail = static function (string $case, string $what) use (&$report): void {
    $report['fails'][] = $case . ': ' . $what;
    cli_writeln('  FAIL ' . $case . ': ' . $what);
};
$userof = static function (int $sitting) use ($DB): int {
    return (int) $DB->get_field_sql(
        'SELECT p.moodleuserid FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_person} p ON p.id = a.personid
          WHERE a.id = :id',
        ['id' => $sitting]
    );
};
$instance = (int) $cm->instance;
$ownhosts = [];
$ownusages = [];
// Workers of the site whose heartbeat ran out already are reaped now, before the fingerprint: the reap case must
// release only its own.
\local_catquizlab\local\worker_registry::reap();
$outsidebefore = identity_race_outside($own, [], []);

// 1. duplicate: every process binds the same usage as the lease holder.
$s = $pick(0);
$e = identity_race_lease($s, 'race-a');
$u = identity_race_usage($context);
$h = identity_race_host($instance, $userof($s), $u);
[$ownhosts[], $ownusages[]] = [$h, $u];
$answers = identity_race_at_once(array_fill(0, $processes, ['bind', $s, $u, 'race-a', $e]));
$newly = count(array_filter($answers, static fn($a) => !empty($a['answer']['newly'])));
$found = count(array_filter($answers, static fn($a) => !empty($a['answer']['found'])));
$busy = count(array_filter($answers, static fn($a) => ($a['answer']['reason'] ?? '') === 'busy'));
$boundrows = $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $s, 'outcome' => attempt_history::BOUND,
    'executionid' => $e]);
$report['cases']['duplicate'] = ['sitting' => $s, 'usage' => $u, 'host' => $h, 'answers' => $answers, 'newly' => $newly,
    'found' => $found, 'busy' => $busy, 'boundrows' => $boundrows,
    'bound' => (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $s])];
cli_writeln(sprintf(
    'duplicate: %d processes bind usage %d of sitting %d at once: %d made it, %d found, %d busy, %d bound row(s).',
    $processes,
    $u,
    $s,
    $newly,
    $found,
    $busy,
    $boundrows
));
if ($newly !== 1 || $found + $busy !== $processes || $boundrows !== 1 || $report['cases']['duplicate']['bound'] !== $h) {
    $fail('duplicate', 'exactly one binding, the rest confirmations or busy, one bound row');
}

// 2. generations: the slot id "race-g" with an old execution (reaped) and the new generation that took the sitting over.
$s = $pick(1);
$old = identity_race_lease($s, 'race-g');
// The slot's next generation took the sitting over (a reap and a new claim): the old execution is not the sitting's.
$new = identity_race_lease($s, 'race-g');
$u = identity_race_usage($context);
$h = identity_race_host($instance, $userof($s), $u);
[$ownhosts[], $ownusages[]] = [$h, $u];
$calls = [];
for ($i = 0; $i < $processes; $i++) {
    $calls[] = $i % 2 === 0 ? ['bind', $s, $u, 'race-g', $old] : ['bind', $s, $u, 'race-g', $new];
}
$calls[] = ['heartbeat', $s, 0, 'race-g', $old];
$calls[] = ['report', $s, 0, 'race-g', $old];
$answers = identity_race_at_once($calls);
$row = $DB->get_record('local_catquizlab_attempt', ['id' => $s]);
$oldbound = count(array_filter($answers, static fn($a) => $a['execution'] === $old && !empty($a['answer']['found'])));
$oldfenced = count(array_filter($answers, static fn($a) => $a['execution'] === $old && $a['action'] === 'bind'
    && ($a['answer']['fence'] ?? '') !== ''));
$staleold = $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $s, 'outcome' => attempt_history::STALE,
    'executionid' => $old]);
$report['cases']['generations'] = ['sitting' => $s, 'answers' => $answers, 'status' => (int) $row->status,
    'executionid' => (int) $row->executionid, 'bound' => (int) $row->engineattemptid, 'oldbound' => $oldbound,
    'oldfenced' => $oldfenced, 'stalerows' => $staleold];
cli_writeln(sprintf(
    'generations: old execution %d and new %d of slot race-g at once: sitting %s, execution %d, bound %d; '
    . 'old: %d found, %d fenced, %d stale row(s).',
    $old,
    $new,
    (int) $row->status === attempt_scheduler::STATUS_RUNNING ? 'running' : $row->status,
    $row->executionid,
    $row->engineattemptid,
    $oldbound,
    $oldfenced,
    $staleold
));
if (
    $oldbound !== 0 || (int) $row->status !== attempt_scheduler::STATUS_RUNNING || (int) $row->executionid !== $new
        || (int) $row->engineattemptid !== $h || $staleold < 1
) {
    $fail('generations', 'the old execution changes nothing, the new one binds and keeps the sitting');
}

// 3. adversarial: each its own sitting, its own wrong usage, all at once.
$adversarial = [];
$s = $pick(2);
identity_race_lease($s, 'race-x');
$u = identity_race_usage($context, 'mod_quiz');
$ownhosts[] = identity_race_host($instance, $userof($s), $u);
$ownusages[] = $u;
$adversarial['component'] = [$s, $u, engine_identity::QUBA_FOREIGN_COMPONENT];
$s = $pick(3);
identity_race_lease($s, 'race-x');
$u = identity_race_usage(context_course::instance((int) $cm->course));
$ownhosts[] = identity_race_host($instance, $userof($s), $u);
$ownusages[] = $u;
$adversarial['context'] = [$s, $u, engine_identity::QUBA_FOREIGN_CONTEXT];
$s = $pick(4);
identity_race_lease($s, 'race-x');
$u = identity_race_usage($context);
$ownhosts[] = identity_race_host($instance, $userof($s), $u);
question_engine::delete_questions_usage_by_activity($u);
$adversarial['quba'] = [$s, $u, engine_identity::QUBA_MISSING];
$s = $pick(5);
identity_race_lease($s, 'race-x');
$u = identity_race_usage($context);
$ownhosts[] = identity_race_host($instance, $userof($s), $u, 'complete');
$ownusages[] = $u;
$adversarial['ended'] = [$s, $u, engine_identity::HOST_NOT_IN_PROGRESS];
$s = $pick(6);
identity_race_lease($s, 'race-x');
$u = identity_race_usage($context);
$ownhosts[] = identity_race_host($instance, $userof($pick(7)), $u);
$ownusages[] = $u;
$adversarial['user'] = [$s, $u, engine_identity::FOREIGN_USER];
$s = $pick(7);
identity_race_lease($s, 'race-x');
$u = identity_race_usage($context);
$ownhosts[] = identity_race_host($instance, $userof($s), $u);
$ownusages[] = $u;
$u2 = identity_race_usage($context);
$ownhosts[] = identity_race_host($instance, $userof($s), $u2);
$ownusages[] = $u2;
$adversarial['second'] = [$s, $u, engine_identity::AMBIGUOUS];
$calls = [];
foreach ($adversarial as $name => [$s, $u]) {
    $calls[] = ['bind', $s, $u, 'race-x', (int) $DB->get_field('local_catquizlab_attempt', 'executionid', ['id' => $s])];
}
$answers = identity_race_at_once($calls);
$i = 0;
foreach ($adversarial as $name => [$s, $u, $expected]) {
    $a = $answers[$i++];
    $bound = (int) $DB->get_field('local_catquizlab_attempt', 'engineattemptid', ['id' => $s]);
    $refusedrows = $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $s,
        'outcome' => attempt_history::BIND_REFUSED]);
    $code = (string) $DB->get_field('local_catquizlab_attemptlog', 'reasoncode', ['attemptid' => $s,
        'outcome' => attempt_history::BIND_REFUSED], IGNORE_MULTIPLE);
    $report['cases']['adversarial'][$name] = ['sitting' => $s, 'usage' => $u, 'expected' => $expected, 'answer' => $a,
        'bound' => $bound, 'refusedrows' => $refusedrows, 'reasoncode' => $code];
    cli_writeln(sprintf(
        'adversarial %-9s sitting %d usage %d: %s (expected %s), bound %d, %d refusal row(s) %s.',
        $name,
        $s,
        $u,
        $a['answer']['reason'] ?? json_encode($a),
        $expected,
        $bound,
        $refusedrows,
        $code
    ));
    if (
        ($a['answer']['reason'] ?? '') !== $expected || !empty($a['answer']['found']) || $bound !== 0
        || $refusedrows !== 1 || $code !== $expected
    ) {
        $fail('adversarial ' . $name, 'refused with its own reason, nothing bound, one refusal row');
    }
}

// 4. reap: a bind while another process reaps the worker whose heartbeat ran out — three times, the bind at once, a
// little after and well after the reap, so that both orders are met. Either is allowed: bound, or fenced. A lease the
// reap could not release because the bind held the sitting's lock runs out and is handed back by reclaim_stale().
foreach ([0.0, 0.05, 0.4] as $k => $delay) {
    $s = $own[8 + $k];
    $worker = 'race-r' . $k;
    // Started before the worker's last heartbeat, which ran out an hour ago: the reap releases it.
    $e = identity_race_lease($s, $worker, time() - 4000);
    $u = identity_race_usage($context);
    $h = identity_race_host($instance, $userof($s), $u);
    [$ownhosts[], $ownusages[]] = [$h, $u];
    $DB->delete_records('local_catquizlab_worker', ['workerid' => $worker]);
    $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => $worker, 'slot' => 0, 'hostname' => 'identity_race',
        'pid' => null, 'status' => \local_catquizlab\local\worker_registry::STATUS_RUNNING, 'heartbeat' => time() - 3600,
        'timestarted' => time() - 4000, 'timecreated' => time() - 4000, 'timemodified' => time() - 3600]);
    $answers = identity_race_at_once([['bind', $s, $u, $worker, $e, $delay], ['reap', $s, 0, 'reaper', 0]]);
    $row = $DB->get_record('local_catquizlab_attempt', ['id' => $s]);
    $boundrow = $DB->record_exists('local_catquizlab_attemptlog', ['attemptid' => $s, 'outcome' => attempt_history::BOUND,
        'executionid' => $e]);
    $released = (int) $row->status !== attempt_scheduler::STATUS_RUNNING || (string) $row->leaseowner !== $worker;
    $case = ['sitting' => $s, 'delay' => $delay, 'answers' => $answers, 'status' => (int) $row->status,
        'leaseowner' => (string) $row->leaseowner, 'bound' => (int) $row->engineattemptid, 'boundrow' => $boundrow,
        'releasedbyreap' => $released];
    // Either order is allowed; a binding without its row, or a binding by an execution that was fenced, is not.
    if (((int) $row->engineattemptid !== 0) !== $boundrow) {
        $fail('reap ' . $k, 'a binding and its history row go together');
    }
    if (!empty($answers[0]['answer']['newly']) && !empty($answers[0]['answer']['fence'])) {
        $fail('reap ' . $k, 'a binding made by an execution that was fenced');
    }
    if (!$released) {
        // Left to the lease's end: let it run out and hand it back as the recovery does.
        $DB->set_field('local_catquizlab_attempt', 'leaseexpires', time() - 1, ['id' => $s]);
        attempt_scheduler::reclaim_stale($runid, 3600);
        $row = $DB->get_record('local_catquizlab_attempt', ['id' => $s]);
        $case['afterexpiry'] = ['status' => (int) $row->status, 'leaseowner' => (string) $row->leaseowner];
        if ((int) $row->status === attempt_scheduler::STATUS_RUNNING && (string) $row->leaseowner === $worker) {
            $fail('reap ' . $k, 'a lease of a reaped worker is handed back at the latest when it runs out');
        }
    }
    $report['cases']['reap'][$k] = $case;
    cli_writeln(sprintf(
        'reap %d (bind %.2f s after): %s; status %d, lease %s, bound %d, bound row %s%s.',
        $k,
        $delay,
        !empty($answers[0]['answer']['newly']) ? 'bound first' : 'fenced (' . ($answers[0]['answer']['fence'] ?? '') . ')',
        $row->status,
        $row->leaseowner ?: '-',
        $row->engineattemptid,
        $boundrow ? 'yes' : 'no',
        $released ? ', released by the reap' : ', handed back after its lease ran out'
    ));
}

// 5. claims (R2, #184 AK01/AK02, DoD02): direct job_claim calls, all at once, of a worker whose planned start is more
// than an hour ahead and of one asked to stop, with that one's heartbeats in between. Each is refused with its reason
// (notyet with the seconds left, draining); no sitting goes to either; the planned start and the stop stay as they were.
$now = time();
// Two slots no live worker holds (the cases above register their own), both within the limit for the case — the limit
// as it was afterwards: a slot above it would be refused as draining whatever else holds.
$free = [];
for ($slot = 1; count($free) < 2 && $slot < 1000; $slot++) {
    if (!\local_catquizlab\local\worker_registry::slot_is_busy($slot)) {
        $free[] = $slot;
    }
}
if (count($free) < 2) {
    cli_error('Two free worker slots are needed.');
}
$freea = $free[0];
$freeb = $free[1];
$keptlimit = get_config('local_catquizlab', 'worker_concurrency');
set_config('worker_concurrency', max((int) $keptlimit, $freeb), 'local_catquizlab');
// The load guard's verdict as it stood, and for the case an untripped one checked just now: a guard tripped by what
// earlier runs on this site reported would lower the limit below the slots and answer "draining" for a reason that is
// not the case's (#184; seen on the development site 03.12.2026). Put back afterwards.
$keptguard = get_config('local_catquizlab', 'loadguard');
set_config('loadguard', json_encode(['checked' => time(), 'throttled' => false]), 'local_catquizlab');
$claimers = ['race-notyet' => ['slot' => $freea, 'startsat' => $now + 5000, 'stoprequested' => 0],
    'race-stopped' => ['slot' => $freeb, 'startsat' => $now - 60, 'stoprequested' => $now - 30]];
foreach ($claimers as $worker => $set) {
    $DB->delete_records('local_catquizlab_worker', ['workerid' => $worker]);
    if (\local_catquizlab\local\worker_registry::acquire_slot($set['slot'], $worker) === null) {
        $fail('claims', "slot {$set['slot']} could not be taken");
        continue;
    }
    \local_catquizlab\local\worker_registry::heartbeat($worker);
    $DB->set_field('local_catquizlab_worker', 'startsat', $set['startsat'], ['workerid' => $worker]);
    $DB->set_field('local_catquizlab_worker', 'stoprequested', $set['stoprequested'], ['workerid' => $worker]);
}
$calls = [];
for ($i = 0; $i < 4; $i++) {
    $calls[] = ['claim', 0, 0, 'race-notyet', 0, 0.02 * $i];
    $calls[] = ['claim', 0, 0, 'race-stopped', 0, 0.02 * $i];
}
$calls[] = ['heartbeat', 0, 0, 'race-stopped', 0, 0.01];
$calls[] = ['heartbeat', 0, 0, 'race-stopped', 0, 0.05];
$answers = identity_race_at_once($calls);
$report['cases']['claims'] = ['answers' => $answers];
$refusals = ['race-notyet' => [], 'race-stopped' => []];
foreach ($answers as $a) {
    if (($a['action'] ?? '') === 'claim') {
        $refusals[$a['workerid']][] = !empty($a['answer']['hasjob']) ? 'HANDED A SITTING'
            : (($a['answer']['refusal'] ?? '?') . (isset($a['answer']['admission']) ? ':' . $a['answer']['admission'] : ''));
        if (!empty($a['answer']['hasjob'])) {
            $fail('claims', $a['workerid'] . ' was handed a sitting');
        }
    } else if (empty($a['answer']['stop'])) {
        $fail('claims', 'a heartbeat of the stopped worker was not told to stop');
    }
}
foreach ($refusals['race-notyet'] as $r) {
    if (!preg_match('/^notyet:(\d+)$/', $r, $m) || (int) $m[1] <= 3600) {
        $fail('claims', "race-notyet: {$r}, expected notyet with more than 3600 s left");
    }
}
foreach ($refusals['race-stopped'] as $r) {
    if ($r !== 'draining') {
        $fail('claims', "race-stopped: {$r}, expected draining");
    }
}
$leased = $DB->count_records_select('local_catquizlab_attempt', "leaseowner IN ('race-notyet', 'race-stopped')");
$kept = $DB->get_records_list(
    'local_catquizlab_worker',
    'workerid',
    array_keys($claimers),
    '',
    'workerid, startsat, stoprequested'
);
if ($leased !== 0) {
    $fail('claims', "{$leased} sitting(s) leased to a worker that may not claim");
}
if (
    (int) $kept['race-notyet']->startsat !== $claimers['race-notyet']['startsat']
        || (int) $kept['race-stopped']->stoprequested !== $claimers['race-stopped']['stoprequested']
) {
    $fail('claims', 'the planned start or the stop changed under the calls');
}
$report['cases']['claims'] += ['refusals' => $refusals, 'leased' => $leased];
cli_writeln(sprintf(
    'claims: race-notyet [%s], race-stopped [%s], heartbeats told to stop, %d sitting(s) leased to either.',
    implode(' ', $refusals['race-notyet']),
    implode(' ', $refusals['race-stopped']),
    $leased
));
$DB->delete_records_list('local_catquizlab_worker', 'workerid', array_keys($claimers));
set_config('worker_concurrency', $keptlimit, 'local_catquizlab');
if ($keptguard === false) {
    unset_config('loadguard', 'local_catquizlab');
} else {
    set_config('loadguard', $keptguard, 'local_catquizlab');
}
$report['cases']['claims']['slots'] = $free;

// 6. hygiene (R2-P0-2 T4, #178 AK04/AK06): starts in progress — an activity attempt without its usage yet, its sitting
// being played — while four processes run the tick's hygiene at once and a fifth finishes one of the starts. Nothing
// is deleted; each start still without its usage when looked at is recorded "kept" at most once per sitting and attempt.
$hygiene = [];
// 7. failed starts (#178 AK02/03/04, DoD02, re-audit 03.12.2026 §3.1), in the same four ticks: the lab's own idle failed
// start (its sitting queued, the first binding failed two minutes ago) goes to the host and is removed exactly once; a
// failed start of a sitting being played is kept; the same account's failed start in an activity of no run is never
// handed over, its row unchanged.
$failed = [];
$mark = static function (int $host) use ($DB): void {
    $DB->update_record('adaptivequiz_attempt', (object) ['id' => $host, 'initfailed' => time() - 120,
        'timecreated' => time() - 600]);
};
$failed['owned'] = ['sitting' => $pick(8), 'host' => identity_race_host((int) $cm->instance, $userof($pick(8)), 0)];
$mark($failed['owned']['host']);
$DB->set_field('local_catquizlab_attempt', 'tries', 1, ['id' => $pick(8)]);
$failed['playing'] = ['sitting' => $pick(9), 'host' => identity_race_host((int) $cm->instance, $userof($pick(9)), 0)];
$mark($failed['playing']['host']);
identity_race_lease($pick(9), 'failed-start-holder');
$foreigninstance = (int) $DB->get_field_sql('SELECT MAX(id) FROM {adaptivequiz}') + 1000;
$failed['foreign'] = ['sitting' => 0, 'host' => identity_race_host($foreigninstance, $userof($pick(10)), 0)];
$mark($failed['foreign']['host']);
$failedbefore = [];
foreach ($failed as $k => $f) {
    $ownhosts[] = $f['host'];
    $failedbefore[$k] = json_encode($DB->get_record('adaptivequiz_attempt', ['id' => $f['host']]));
}

foreach (['open' => 11, 'finished' => 12] as $k => $index) {
    $s = $pick($index);
    $u = identity_race_usage($context);
    $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_RUNNING, ['id' => $s]);
    $host = identity_race_host((int) $cm->instance, $userof($s), 0);
    $ownhosts[] = $host;
    $ownusages[] = $u;
    $hygiene[$k] = ['sitting' => $s, 'host' => $host, 'usage' => $u];
}
$calls = [];
for ($i = 0; $i < 4; $i++) {
    $calls[] = ['hygiene', 0, 0, 'tick-' . $i, 0, 0.01 * $i];
}
$calls[] = ['initdone', $hygiene['finished']['host'], $hygiene['finished']['usage'], 'host', 0, 0.02];
$answers = identity_race_at_once($calls);
$report['cases']['hygiene'] = ['answers' => $answers];
foreach ($hygiene as $k => $h) {
    $there = $DB->record_exists('adaptivequiz_attempt', ['id' => $h['host']]);
    $kept = $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $h['sitting'],
        'outcome' => attempt_history::HYGIENE_KEPT, 'engineattemptid' => $h['host']]);
    $report['cases']['hygiene'][$k] = $h + ['there' => $there, 'keptrows' => $kept];
    if (!$there) {
        $fail('hygiene ' . $k, 'the activity attempt of a start in progress was deleted');
    }
    if ($kept > 1) {
        $fail('hygiene ' . $k, "{$kept} kept rows for one sitting and attempt");
    }
    if ($k === 'open' && $kept !== 1) {
        $fail('hygiene open', 'the start still open is not recorded kept once');
    }
    cli_writeln(sprintf('hygiene %-8s host %d %s, %d kept row(s).', $k, $h['host'], $there ? 'kept' : 'DELETED', $kept));
}
foreach ($answers as $a) {
    if (isset($a['answer']['error'])) {
        $fail('hygiene', $a['action'] . ': ' . $a['answer']['error']);
    }
}
// The lifecycle export of these sittings, read after the concurrent ticks (#176 DoD04, re-audit 08.12.2026): every
// decision the history holds is in the export once — none lost, none twice — in the history's order.
$exported = [];
\local_catquizlab\local\log_view::stream_lifecycle(['runid' => $runid, 'channel' => 'attempt'], static function (
    array $line
) use (&$exported): void {
    if ($line['action'] === 'attempt_' . attempt_history::HYGIENE_KEPT) {
        $exported[] = $line;
    }
});
foreach ($hygiene as $k => $h) {
    $rows = $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $h['sitting'],
        'outcome' => attempt_history::HYGIENE_KEPT]);
    $lines = count(array_filter($exported, static fn(array $l): bool => $l['attemptid'] === $h['sitting']));
    $report['cases']['hygiene'][$k]['exported'] = $lines;
    if ($lines !== $rows) {
        $fail('hygiene ' . $k, "{$rows} kept row(s) in the history, {$lines} in the lifecycle export");
    }
}
$order = array_map(static fn(array $l): int => (int) $l['seq'], $exported);
if ($order !== array_values(array_unique($order))) {
    $fail('hygiene', 'a line of the lifecycle export twice');
}
cli_writeln(sprintf('hygiene: lifecycle export holds %d kept decision(s), as the history.', count($exported)));
// The next tick, alone (as cron's next minute): a start every concurrent tick found busy is decided now.
$answers = array_merge($answers, identity_race_at_once([['hygiene', 0, 0, 'tick-next', 0, 0]]));
$aborted = 0;
$removedelsewhere = [];
foreach ($answers as $a) {
    foreach ($a['answer']['verdicts'] ?? [] as $host => $verdict) {
        $aborted += ((int) $host === $failed['owned']['host'] && $verdict === 'aborted') ? 1 : 0;
        if (in_array((int) $host, [$failed['playing']['host'], $failed['foreign']['host']], true) && $verdict === 'aborted') {
            $fail('failed starts', "attempt {$host} removed, it is not the lab's own idle failed start");
        }
        if (!in_array((int) $host, array_column($failed, 'host'), true) && $verdict === 'aborted') {
            // Another run's own idle failed start (left by an earlier step): the lab proved it its own and the host
            // removed it; kept in the report and left out of the outside comparison.
            $removedelsewhere[] = (int) $host;
        }
    }
}
$report['cases']['failedstarts'] = ['hosts' => $failed, 'abortedcalls' => $aborted, 'removedelsewhere' => $removedelsewhere];
if ($DB->record_exists('adaptivequiz_attempt', ['id' => $failed['owned']['host']]) || $aborted !== 1) {
    $fail('failed starts', "the lab's own idle failed start: removed {$aborted} time(s), row "
        . ($DB->record_exists('adaptivequiz_attempt', ['id' => $failed['owned']['host']]) ? 'still there' : 'gone'));
}
foreach (['playing', 'foreign'] as $k) {
    $now = json_encode($DB->get_record('adaptivequiz_attempt', ['id' => $failed[$k]['host']]));
    if ($now !== $failedbefore[$k]) {
        $fail('failed starts', "the {$k} failed start changed or was removed");
    }
}
$handed = $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $failed['owned']['sitting'],
    'outcome' => attempt_history::HYGIENE_HANDED, 'engineattemptid' => $failed['owned']['host'],
    'reasoncode' => 'hygiene_aborted']);
if ($handed !== 1) {
    $fail('failed starts', "{$handed} hand-over rows for the removed start, not one");
}
cli_writeln(sprintf(
    'failed starts: own idle %s (%d removal, %d history row), playing %s, foreign %s.',
    $DB->record_exists('adaptivequiz_attempt', ['id' => $failed['owned']['host']]) ? 'KEPT' : 'removed by the host',
    $aborted,
    $handed,
    json_encode($DB->get_record('adaptivequiz_attempt', ['id' => $failed['playing']['host']])) === $failedbefore['playing']
        ? 'unchanged' : 'CHANGED',
    json_encode($DB->get_record('adaptivequiz_attempt', ['id' => $failed['foreign']['host']])) === $failedbefore['foreign']
    ? 'unchanged' : 'CHANGED'
));

// 8. barrier (#178 DoD01/DoD02): a start as the host makes it, step by step, four ticks of the hygiene at once after
// each step; nothing deleted, then the binding, no orphan.
$catavailable = $DB->get_manager()->table_exists('local_catquiz_attempts');
// The barrier case's sitting, its steps and what it found.
/** @var array<string, mixed> $b */
$b = ['sitting' => $pick(13), 'steps' => [], 'cat' => 0];
$b['execution'] = identity_race_lease($pick(13), 'barrier-holder');
$b['host'] = identity_race_host((int) $cm->instance, $userof($pick(13)), 0);
$ownhosts[] = $b['host'];
$ticks = static function (string $step) use (&$b, $DB, $fail): void {
    $calls = [];
    for ($i = 0; $i < 4; $i++) {
        $calls[] = ['hygiene', 0, 0, 'barrier-' . $step . '-' . $i, 0, 0.01 * $i];
    }
    $answers = identity_race_at_once($calls);
    $there = $DB->get_record('adaptivequiz_attempt', ['id' => $b['host']], 'id, uniqueid, attemptstate');
    $cat = (int) $b['cat'];
    $b['steps'][$step] = ['there' => (bool) $there, 'cat' => $cat === 0 || $DB->record_exists(
        'local_catquiz_attempts',
        ['id' => $cat]
    ), 'answers' => $answers];
    if (!$there || !$b['steps'][$step]['cat']) {
        $fail('barrier', "after the step {$step} the start's activity attempt or CAT attempt is gone");
    }
    foreach ($answers as $a) {
        if (isset($a['answer']['error'])) {
            $fail('barrier', $step . ': ' . $a['answer']['error']);
        }
        if (($a['answer']['verdicts'][$b['host']] ?? '') === 'aborted') {
            $fail('barrier', "after the step {$step} a tick handed the start in progress to the host");
        }
    }
};
$ticks('hostinsert');
$b['cat'] = $catavailable ? identity_race_cat($b['host'], $userof($pick(13)), (int) $cm->instance) : 0;
$ticks('catcallback');
$b['usage'] = identity_race_usage($context);
$ownusages[] = $b['usage'];
$DB->set_field('adaptivequiz_attempt', 'uniqueid', $b['usage'], ['id' => $b['host']]);
$ticks('qubasave');
$bound = identity_race_at_once([['bind', $pick(13), $b['usage'], 'barrier-holder', $b['execution'], 0]]);
$b['bind'] = $bound[0]['answer'] ?? [];
$ticks('bind');
$catrow = $b['cat'] > 0 ? $DB->get_record('local_catquiz_attempts', ['id' => $b['cat']], 'id, attemptid') : null;
$b['orphans'] = [
    'usagewithouthost' => !$DB->record_exists('adaptivequiz_attempt', ['uniqueid' => $b['usage']]),
    'catwithouthost' => $catrow !== null && !$DB->record_exists('adaptivequiz_attempt', ['id' => (int) $catrow->attemptid]),
];
if (empty($b['bind']['found']) || (int) ($b['bind']['engineattemptid'] ?? 0) !== $b['host']) {
    $fail('barrier', 'the start was not bound to its sitting after the steps: ' . json_encode($b['bind']));
}
if (array_filter($b['orphans'])) {
    $fail('barrier', 'an orphan after the start: ' . json_encode($b['orphans']));
}
$report['cases']['barrier'] = $b;
cli_writeln(sprintf(
    'barrier: host %d, CAT %d, usage %d; after each step kept; bound %s; orphans %s.',
    $b['host'],
    $b['cat'],
    $b['usage'],
    (($b['bind']['found'] ?? false) == true) ? 'yes' : 'NO',
    json_encode($b['orphans'])
));

// 9. rollback (#178 DoD02): a start whose transaction is rolled back while four ticks run.
$user = $userof($pick(14));
$hostsbefore = $DB->get_fieldset_select('adaptivequiz_attempt', 'id', 'userid = ?', [$user]);
$catbefore = $catavailable ? $DB->count_records('local_catquiz_attempts', ['userid' => $user]) : 0;
$calls = [['rollbackstart', $user, (int) $cm->instance, 'host', 0, 0]];
for ($i = 0; $i < 4; $i++) {
    $calls[] = ['hygiene', 0, 0, 'rollback-' . $i, 0, 0.5 + 0.01 * $i];
}
$answers = identity_race_at_once($calls);
$rolled = (int) ($answers[0]['answer']['rolledback'] ?? 0);
$left = array_diff($DB->get_fieldset_select('adaptivequiz_attempt', 'id', 'userid = ?', [$user]), $hostsbefore);
$catafter = $catavailable ? $DB->count_records('local_catquiz_attempts', ['userid' => $user]) : 0;
$decided = 0;
foreach (array_slice($answers, 1) as $a) {
    $decided += isset($a['answer']['verdicts'][$rolled]) ? 1 : 0;
    if (isset($a['answer']['error'])) {
        $fail('rollback', $a['answer']['error']);
    }
}
$report['cases']['rollback'] = ['host' => $rolled, 'left' => array_values($left), 'catbefore' => $catbefore,
    'catafter' => $catafter, 'decided' => $decided, 'answers' => $answers];
if ($rolled <= 0 || $left !== [] || $catafter !== $catbefore || $decided > 0) {
    $fail('rollback', 'the rolled-back start left something or was decided about: ' . json_encode(
        ['rolledback' => $rolled, 'left' => $left, 'cat' => [$catbefore, $catafter], 'decided' => $decided]
    ));
}
cli_writeln(sprintf(
    'rollback: start %d rolled back, %d activity attempt(s) left, CAT attempts %d → %d, %d decision(s).',
    $rolled,
    count($left),
    $catbefore,
    $catafter,
    $decided
));

// 10. entry points (#178 DoD02, re-audit 16.12.2026): not ticks called directly, but Moodle's own entry points at once
// — the scheduled pipeline tick through admin/cli/scheduled_task.php and two ad hoc kicks through admin/cli/adhoc_task.php
// (the kick runs the same tick without the scheduled task's lock) — while the host finishes one start (a real
// initialisation) and rolls another back (an aborted one). In the same window: a start in progress (kept), the lab's own
// idle failed start (handed to the host, removed once), a foreign activity's failed start (unchanged). The tasks' exit
// codes and Moodle's task log say how each entry ended. Starting workers is switched off for the case (no worker is the
// case's), and put back.
$entry = [];
$settings = ['enabled' => get_config('local_catquizlab', 'enabled'),
    'worker_exec_enabled' => get_config('local_catquizlab', 'worker_exec_enabled')];
set_config('enabled', 1, 'local_catquizlab');
set_config('worker_exec_enabled', 0, 'local_catquizlab');
foreach (['open' => 16, 'finished' => 17] as $k => $index) {
    $s = $pick($index);
    identity_race_lease($s, 'entry-holder-' . $k);
    $u = identity_race_usage($context);
    $host = identity_race_host((int) $cm->instance, $userof($s), 0);
    $ownhosts[] = $host;
    $ownusages[] = $u;
    $entry[$k] = ['sitting' => $s, 'host' => $host, 'usage' => $u];
}
$entry['owned'] = ['sitting' => $pick(18), 'host' => identity_race_host((int) $cm->instance, $userof($pick(18)), 0)];
$mark($entry['owned']['host']);
$DB->set_field('local_catquizlab_attempt', 'tries', 1, ['id' => $pick(18)]);
$entry['foreign'] = ['sitting' => 0, 'host' => identity_race_host($foreigninstance + 1, $userof($pick(19)), 0)];
$mark($entry['foreign']['host']);
$ownhosts[] = $entry['owned']['host'];
$ownhosts[] = $entry['foreign']['host'];
$foreignbefore = json_encode($DB->get_record('adaptivequiz_attempt', ['id' => $entry['foreign']['host']]));
$aborteduser = $userof($pick(20));
$abortedbefore = $DB->get_fieldset_select('adaptivequiz_attempt', 'id', 'userid = ?', [$aborteduser]);
for ($i = 0; $i < 2; $i++) {
    \core\task\manager::queue_adhoc_task(new \local_catquizlab\task\kick_pipeline());
}
$tasklogsince = time() - 1;
$answers = identity_race_at_once([
    ['entry', 0, 0, 'scheduled', 0, 0],
    ['entry', 1, 0, 'adhoc-1', 0, 0.01],
    ['entry', 1, 0, 'adhoc-2', 0, 0.02],
    ['initdone', $entry['finished']['host'], $entry['finished']['usage'], 'host', 0, 0.3],
    ['rollbackstart', $aborteduser, (int) $cm->instance, 'host', 0, 0],
]);
foreach ($settings as $name => $value) {
    set_config($name, $value === false ? null : $value, 'local_catquizlab');
}
$entry['answers'] = $answers;
foreach (array_slice($answers, 0, 3) as $a) {
    if ((int) ($a['answer']['exit'] ?? -1) !== 0) {
        $fail('entry points', ($a['answer']['entry'] ?? $a['workerid']) . ' exited ' . json_encode($a['answer']));
    }
}
// Whether each start in progress is still there, kept apart from $entry (one type per key for the reader).
$stillthere = [];
foreach (['open', 'finished'] as $k) {
    $there = $DB->record_exists('adaptivequiz_attempt', ['id' => $entry[$k]['host']]);
    $kept = $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $entry[$k]['sitting'],
        'outcome' => attempt_history::HYGIENE_KEPT, 'engineattemptid' => $entry[$k]['host']]);
    $stillthere[$k] = $there;
    $entry[$k] += ['keptrows' => $kept];
    if (!$there || $kept > 1) {
        $fail('entry points', "start in progress ({$k}): " . ($there ? "{$kept} kept rows" : 'its activity attempt was deleted'));
    }
}
$finisheduniqueid = (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['id' => $entry['finished']['host']]);
if ($finisheduniqueid !== $entry['finished']['usage']) {
    $fail('entry points', 'the start the host finished meanwhile lost its usage');
}
$entry['owned']['there'] = $DB->record_exists('adaptivequiz_attempt', ['id' => $entry['owned']['host']]);
$entry['owned']['handed'] = $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $entry['owned']['sitting'],
    'outcome' => attempt_history::HYGIENE_HANDED, 'engineattemptid' => $entry['owned']['host'],
    'reasoncode' => 'hygiene_aborted']);
if ($entry['owned']['there'] || $entry['owned']['handed'] !== 1) {
    $fail('entry points', "the lab's own idle failed start: " . ($entry['owned']['there'] ? 'still there' : 'removed')
        . ", {$entry['owned']['handed']} hand-over row(s)");
}
$entry['foreign']['unchanged'] = json_encode($DB->get_record('adaptivequiz_attempt', ['id' => $entry['foreign']['host']]))
    === $foreignbefore;
if (!$entry['foreign']['unchanged']) {
    $fail('entry points', "the foreign activity's failed start changed or was removed");
}
$rolledback = (int) ($answers[4]['answer']['rolledback'] ?? 0);
$entry['aborted'] = ['host' => $rolledback,
    'left' => array_values(array_diff(
        $DB->get_fieldset_select('adaptivequiz_attempt', 'id', 'userid = ?', [$aborteduser]),
        $abortedbefore
    )),
    'decisions' => $rolledback > 0 ? $DB->count_records('local_catquizlab_attemptlog', ['engineattemptid' => $rolledback]) : -1];
if ($rolledback <= 0 || $entry['aborted']['left'] !== [] || $entry['aborted']['decisions'] !== 0) {
    $fail('entry points', 'the aborted start left something or was decided about: ' . json_encode($entry['aborted']));
}
// Moodle's own record of the entries: the task log of the window (result 0: the task returned normally).
$entry['tasklog'] = $DB->get_manager()->table_exists('task_log') ? array_values(array_map(
    static fn(\stdClass $r): array => ['classname' => (string) $r->classname, 'type' => (int) $r->type,
        'result' => (int) $r->result, 'pid' => (int) $r->pid,
        // A failed task in its own words, or nobody knows why from the log alone (CI of 29.12.2026).
        'said' => (int) $r->result === 0 ? '' : trim(\core_text::substr((string) $r->output, -3000))],
    $DB->get_records_select(
        'task_log',
        'timestart >= ? AND classname IN (?, ?)',
        [$tasklogsince, 'local_catquizlab\\task\\pipeline_tick', 'local_catquizlab\\task\\kick_pipeline'],
        'id ASC',
        'id, classname, type, result, pid, output'
    )
)) : [];
foreach ($entry['tasklog'] as $row) {
    if ($row['result'] !== 0) {
        $fail('entry points', 'task log: ' . json_encode($row));
    }
}
$report['cases']['entrypoints'] = $entry + ['stillthere' => $stillthere];
cli_writeln(sprintf(
    'entry points: scheduled exit %s, ad hoc exits %s/%s, %d task log row(s); in progress %s/%s; own idle failed start %s '
        . '(%d row); foreign %s; aborted start %d left.',
    $answers[0]['answer']['exit'] ?? '?',
    $answers[1]['answer']['exit'] ?? '?',
    $answers[2]['answer']['exit'] ?? '?',
    count($entry['tasklog']),
    ($stillthere['open'] ?? false) === true ? 'kept' : 'DELETED',
    ($stillthere['finished'] ?? false) === true ? 'kept' : 'DELETED',
    $entry['owned']['there'] ? 'KEPT' : 'removed',
    $entry['owned']['handed'],
    $entry['foreign']['unchanged'] ? 'unchanged' : 'CHANGED',
    count($entry['aborted']['left'])
));

// Nothing outside the cases' own sittings, attempts and usages changed.
$outsideafter = identity_race_outside($own, $ownhosts, $ownusages);
foreach (['local_catquizlab_attempt', 'local_catquizlab_attemptlog', 'question_usages', 'question_attempts'] as $table) {
    if ($outsidebefore[$table] !== $outsideafter[$table]) {
        $fail('outside', $table . ' changed outside the cases');
    }
}
$hostsbefore = array_diff_key($outsidebefore['adaptivequiz_attempt_rows'], array_flip($removedelsewhere));
if ($hostsbefore !== $outsideafter['adaptivequiz_attempt_rows']) {
    $fail('outside', 'adaptivequiz_attempt changed outside the cases');
}
$outsidebefore['adaptivequiz_attempt_rows'] = $hostsbefore;
$report['outside'] = ['before' => count($hostsbefore), 'after' => count($outsideafter['adaptivequiz_attempt_rows'])];
$same = $outsidebefore === $outsideafter;
cli_writeln('outside: other sittings, histories, activity attempts and usages ' . ($same ? 'unchanged' : 'CHANGED') . '.');

// 10. registry (#184 AK01/AK02/DoD02, re-audit 08.12.2026): the server's own writes against processes of one worker id
// at once — a live process with its lease and a burst of calls without a generation (starts and completions); the
// drain's compare-and-set against a new registration of the id; the reaper of dead processes against the same. Five
// rounds each for the two races.
$registry = ['live' => [], 'drain' => [], 'dead' => []];
$s = $pick(15);
$DB->delete_records_list('local_catquizlab_worker', 'workerid', ['race-l', 'race-d', 'race-p']);
\local_catquizlab\local\worker_registry::acquire_slot(0, 'race-l');
\local_catquizlab\local\worker_registry::heartbeat('race-l');
$e = identity_race_lease($s, 'race-l');
$gen = \local_catquizlab\local\worker_registry::generation_of('race-l');
$calls = [];
for ($i = 0; $i < $processes; $i++) {
    $calls[] = $i % 2 === 0 ? ['adopt', $s, 0, 'race-l', 0] : ['completenogen', $s, 0, 'race-l', $e];
}
$calls[] = ['heartbeat', $s, 0, 'race-l', $e];
$answers = identity_race_at_once($calls);
$row = $DB->get_record('local_catquizlab_attempt', ['id' => $s]);
$adopted = count(array_filter($answers, static fn($a) => $a['action'] === 'adopt' && !empty($a['answer']['known'])));
$applied = count(array_filter($answers, static fn($a) => $a['action'] === 'completenogen'
    && !empty($a['answer']['acknowledged'])));
$registry['live'] = ['sitting' => $s, 'answers' => $answers, 'adopted' => $adopted, 'applied' => $applied,
    'generationkept' => \local_catquizlab\local\worker_registry::generation_of('race-l') === $gen,
    'lease' => ['status' => (int) $row->status, 'owner' => (string) $row->leaseowner, 'execution' => (int) $row->executionid]];
if (
    $adopted !== 0 || $applied !== 0 || !$registry['live']['generationkept']
        || (int) $row->status !== attempt_scheduler::STATUS_RUNNING || (string) $row->leaseowner !== 'race-l'
        || (int) $row->executionid !== $e
) {
    $fail('registry', 'calls without a generation took over the live process, its lease or its sitting');
}
// The identities of the cases checked above give their slots back (16.12.2026): with the site's limit reached by them,
// the registrations below were refused and these rounds ran on nothing (a missing row read as "not asked", "not
// crashed"). A refused registration is now a failure of the case, not a pass.
$DB->delete_records_list('local_catquizlab_worker', 'workerid', array_merge(['race-a', 'race-g', 'race-r0', 'race-r1',
    'race-r2', 'race-l'], array_keys($claimers)));
for ($round = 0; $round < 5; $round++) {
    // The drain against a new registration (the reaper round's identity of the round before gone first).
    $DB->delete_records_list('local_catquizlab_worker', 'workerid', ['race-d', 'race-p']);
    if (\local_catquizlab\local\worker_registry::acquire_slot(0, 'race-d') === null) {
        $fail('registry', 'the drain round\'s registration was refused (round ' . $round . '): not exercised');
        continue;
    }
    $DB->set_field('local_catquizlab_worker', 'timestarted', time() - 30, ['workerid' => 'race-d']);
    $calls = [['reregister', 0, 0, 'race-d', 0]];
    for ($i = 1; $i < $processes; $i++) {
        $calls[] = ['askstop', 0, 0, 'race-d', 0];
    }
    $answers = identity_race_at_once($calls);
    $final = $DB->get_record('local_catquizlab_worker', ['workerid' => 'race-d']);
    if (!$final) {
        $fail('registry', 'no row of race-d after the drain round ' . $round . ': not exercised');
        continue;
    }
    $finalgen = \local_catquizlab\local\worker_registry::fingerprint((string) $final->generation);
    $askedfinal = count(array_filter($answers, static fn($a) => $a['action'] === 'askstop'
        && !empty($a['answer']['asked']) && ($a['answer']['generationread'] ?? '') === $finalgen));
    $registry['drain'][] = ['round' => $round, 'answers' => $answers, 'final' => $finalgen,
        'stoprequested' => (int) $final->stoprequested > 0, 'askedfinal' => $askedfinal];
    if ((int) $final->stoprequested > 0 && $askedfinal === 0) {
        $fail('registry', 'a drain asked a process it had not read (round ' . $round . ')');
    }
    // The reaper of dead processes against a new registration (the drain round's identity gone first: a process asked
    // to stop still holds its slot until it reports, and the registration below would be refused for it).
    $DB->delete_records_list('local_catquizlab_worker', 'workerid', ['race-p', 'race-d']);
    if (\local_catquizlab\local\worker_registry::acquire_slot(0, 'race-p') === null) {
        $fail('registry', 'the reaper round\'s registration was refused (round ' . $round . '): not exercised');
        continue;
    }
    $DB->set_field('local_catquizlab_worker', 'pid', 4194999, ['workerid' => 'race-p']);
    $DB->set_field('local_catquizlab_worker', 'hostname', gethostname() === false ? null : gethostname(), ['workerid' => 'race-p']);
    $DB->set_field('local_catquizlab_worker', 'timestarted', time() - 30, ['workerid' => 'race-p']);
    $original = \local_catquizlab\local\worker_registry::generation_of('race-p');
    $answers = identity_race_at_once([['reregister', 0, 0, 'race-p', 0], ['reapdead', 0, 0, 'race-p', 0],
        ['reapdead', 0, 0, 'race-p', 0]]);
    $final = $DB->get_record('local_catquizlab_worker', ['workerid' => 'race-p']);
    if (!$final) {
        $fail('registry', 'no row of race-p after the reaper round ' . $round . ': not exercised');
        continue;
    }
    $crashed = (int) $final->status === \local_catquizlab\local\worker_registry::STATUS_CRASHED;
    $registry['dead'][] = ['round' => $round, 'answers' => $answers, 'crashed' => $crashed,
        'replaced' => (string) $final->generation !== $original];
    if ($crashed && (string) $final->generation !== $original) {
        $fail('registry', 'the reaper marked a process it had not read (round ' . $round . ')');
    }
}
// Adoptions at once (2026120900, #184 AK01/AK02/AK04, re-audit 0.8.0): processes without a generation start under a free
// worker id at the same instant. At most one is adopted, and the generation it is given is the one the registry holds;
// until 0.8.0 the check for a live holder came before the claim lock, so every one of them could be "adopted" in turn,
// each fencing out the one before.
$registry['adopt'] = [];
for ($round = 0; $round < 5; $round++) {
    $DB->delete_records('local_catquizlab_worker', ['workerid' => 'race-n']);
    $answers = identity_race_at_once(array_fill(0, $processes, ['adopt', 0, 0, 'race-n', 0]));
    $known = array_values(array_filter($answers, static fn($a) => !empty($a['answer']['known'])));
    $held = (string) ($DB->get_field('local_catquizlab_worker', 'generation', ['workerid' => 'race-n']) ?: '');
    $given = count($known) === 1 ? (string) ($known[0]['answer']['generation'] ?? '') : '';
    $registry['adopt'][] = ['round' => $round, 'adopted' => count($known),
        'generationmatches' => count($known) === 1 && $given !== '' && $given === $held,
        'answers' => array_map(
            static fn($a) => ['known' => !empty($a['answer']['known']),
            'generation' => \local_catquizlab\local\worker_registry::fingerprint((string) ($a['answer']['generation'] ?? ''))],
            $answers
        )];
    if (count($known) > 1 || (count($known) === 1 && ($given === '' || $given !== $held))) {
        $fail('registry', count($known) . ' adoption(s) at once, or a generation given that the registry does not hold '
            . '(round ' . $round . ')');
    }
}
$report['cases']['registry'] = $registry;
cli_writeln(sprintf(
    'registry: live process race-l against %d calls without a generation: %d adopted, %d applied, generation %s; '
    . 'drain vs re-registration: %d round(s) asked the new process; dead-process reaper vs re-registration: %d crashed '
    . 'a new process.',
    $processes,
    $adopted,
    $applied,
    $registry['live']['generationkept'] ? 'kept' : 'CHANGED',
    count(array_filter($registry['drain'], static fn($r) => $r['stoprequested'] && $r['askedfinal'] === 0)),
    count(array_filter($registry['dead'], static fn($r) => $r['crashed'] && $r['replaced']))
));
cli_writeln(sprintf(
    'registry: adoptions at once of a free worker id, 5 rounds: adopted %s (at most 1 each).',
    implode('/', array_map(static fn($r) => (string) $r['adopted'], $registry['adopt']))
));

// The launcher's handshake against a second process of the same worker id (#184 AK04/DoD02, re-audit 16.12.2026): the
// slot planned with generation G1 (STARTING), and at once the launcher waiting for G1's report while another process
// registers the same id as G2 and reports it is up. Until 2026121600 the wait asked only whether the row had left
// STARTING — G2's report counted as G1's handshake. Now: no handshake for G1, its cleanup leaves G2 untouched. A
// control round: the planned process itself reports — the handshake holds.
$handshake = [];
// The registry case's identities are done with (checked above): their slots back, so that the planned slot is within
// the limit (otherwise the reservation itself is refused and nothing is exercised).
$DB->delete_records_list('local_catquizlab_worker', 'workerid', ['race-l', 'race-d', 'race-p', 'race-n']);
for ($round = 0; $round < 6; $round++) {
    $control = $round === 5;
    $DB->delete_records('local_catquizlab_worker', ['workerid' => 'race-h']);
    if (\local_catquizlab\local\worker_registry::acquire_slot(0, 'race-h') === null) {
        $fail('handshake', 'the planned slot was refused (round ' . $round . '): case not exercised');
        continue;
    }
    $planned = \local_catquizlab\local\worker_registry::generation_of('race-h');
    file_put_contents(identity_race_genfile('race-h'), $planned);
    $answers = identity_race_at_once([['handshake', 0, 0, 'race-h', 0], [$control ? 'planned' : 'takeover', 0, 0, 'race-h', 0,
        0.4]]);
    $final = $DB->get_record('local_catquizlab_worker', ['workerid' => 'race-h']);
    $wait = $answers[0]['answer'] ?? [];
    $other = $answers[1]['answer'] ?? [];
    $entry = ['round' => $round, 'control' => $control, 'answers' => $answers,
        'final' => ['generation' => \local_catquizlab\local\worker_registry::fingerprint((string) ($final->generation ?? '')),
            'status' => (int) ($final->status ?? 0)]];
    $handshake[] = $entry;
    if ($control) {
        if (
            empty($wait['ok']) || (string) ($final->generation ?? '') !== $planned
                || (int) $final->status !== \local_catquizlab\local\worker_registry::STATUS_RUNNING
        ) {
            $fail('handshake', 'the planned process\'s own report was not its handshake');
        }
        continue;
    }
    $taken = !empty($other['reported']) && (string) ($final->generation ?? '') !== $planned;
    if (!$taken) {
        $fail('handshake', 'the second process did not register (round ' . $round . '): case not exercised');
    } else if (!empty($wait['ok'])) {
        $fail('handshake', 'another process\'s report counted as the planned process\'s handshake (round ' . $round . ')');
    } else if ((int) $final->status !== \local_catquizlab\local\worker_registry::STATUS_RUNNING) {
        $fail('handshake', 'the planned process\'s cleanup changed the other process\'s row (round ' . $round . ')');
    }
}
@unlink(identity_race_genfile('race-h'));
$report['cases']['handshake'] = $handshake;
cli_writeln(sprintf(
    'handshake: 5 rounds of a second process under the planned worker id: handshake taken %d time(s), other row changed '
        . '%d time(s); control (the planned process reports): %s.',
    count(array_filter($handshake, static fn($r) => $r['control'] !== true
        && ($r['answers'][0]['answer']['ok'] ?? false) === true)),
    count(array_filter($handshake, static fn($r) => $r['control'] !== true
        && $r['final']['status'] !== \local_catquizlab\local\worker_registry::STATUS_RUNNING)),
    ((end($handshake) ?: [])['answers'][0]['answer']['ok'] ?? false) === true ? 'handshake' : 'NO handshake'
));

// What the cases took is not for a real worker to play.
attempt_scheduler::abort($runid);
// Nor are the cases' worker identities a real worker's (Worker CI moodle5, 07.12.2026): a heartbeat of "race-g"
// registered it as a live process, which held the site's only slot until its heartbeat ran out, five minutes in which
// no worker was started for the next step's sitting. Removed like the claimers' above, and checked.
$caseworkers = ['race-a', 'race-g', 'race-r0', 'race-r1', 'race-r2', 'race-l', 'race-d', 'race-p', 'race-n', 'race-h'];
$DB->delete_records_list('local_catquizlab_worker', 'workerid', $caseworkers);
[$insql, $inparams] = $DB->get_in_or_equal(array_merge($caseworkers, array_keys($claimers)));
$leftworkers = $DB->get_fieldset_select('local_catquizlab_worker', 'workerid', 'workerid ' . $insql, $inparams);
$report['workersleft'] = $leftworkers;
if ($leftworkers !== []) {
    $fail('workers', 'worker identities of the cases left registered: ' . implode(', ', $leftworkers));
}
cli_writeln('workers: the cases\' worker identities removed from the registry.');
if ((string) $options['report'] !== '') {
    file_put_contents((string) $options['report'], json_encode($report, JSON_PRETTY_PRINT));
}
cli_writeln($report['fails'] === [] ? 'PASS: every invariant held.' : 'FAIL: ' . count($report['fails']) . ' invariant(s) broken.');
exit($report['fails'] === [] ? 0 : 1);
