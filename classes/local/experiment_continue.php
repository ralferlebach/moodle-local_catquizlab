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

namespace local_catquizlab\local;

/**
 * Continue an experiment: every run that is not done goes on, from one button (#186 AK01).
 *
 * CLARA 02.12.2026, stress test 2: six runs, one finished, five whose setup failed and which the circuit breaker then
 * called "ready" — and the only ways on were one action per run, each of which did the wrong thing. Here every run of
 * the experiment is looked at, shown first, and then taken on in one go:
 *
 * - finished, running, ready with its setup there: left as it is (nothing of a finished run is touched, AK06);
 * - a draft beside started runs: started (its setup is queued);
 * - being set up: left to its setup — and, if its setup task was lost, the task is queued again (AK03);
 * - its setup failed, or it is "ready" without what a setup builds (the CLARA case): the setup's own objects are reset
 *   (what a reset removes, shown first: run_lifecycle::preview_reset()) and the setup runs again — only where nothing
 *   of it was collected; with collected sittings it is blocked, with the reason, for a person to decide (AK02);
 * - held by the circuit breaker, or failed while being played with its setup there: released through the breaker's
 *   own path, which checks readiness and queues the failed sittings again;
 * - paused by a person: the pause is taken back — Continue is that decision;
 * - cancelled by a stop: resumed the way a resume does it (experiment_resume, #165), its blockers included.
 *
 * Then the experiment takes its place in the execution line (#163), unless it has one, and the pipeline is kicked: the
 * line, the capacity and the guards decide when its sittings are played, as for any started experiment.
 *
 * Under a lock, and idempotent: a second Continue finds the runs set up, setting up or blocked and does nothing to
 * them a second time.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class experiment_continue {
    /** @var string Finished: left as it is. */
    public const DONE = 'done';

    /** @var string Running, aggregating or ready with its setup there: nothing to do. */
    public const GOING = 'going';

    /** @var string A draft: started. */
    public const START = 'start';

    /** @var string Being set up: left to it; a lost setup task is queued again. */
    public const SETTINGUP = 'settingup';

    /** @var string Planned by the definition, its row missing: created and started (#186 AK01). */
    public const CREATE = 'create';

    /** @var string Its setup failed or never happened: the setup's objects reset, the setup run again. */
    public const SETUP = 'setup';

    /** @var string Held by the circuit breaker, or failed while played: released. */
    public const RELEASE = 'release';

    /** @var array<mixed> The counts of a Continue that did nothing. */
    /**
     * @var array{started: int, setup: int, settingup: int, requeuedtasks: int, released: int,
     *     unpaused: int, resumed: int, blocked: int, created: int, failed: list<array{runid: int, reason: string}>,
     *     queue: array<mixed>} Nothing done yet.
     */
    protected const NONE = ['started' => 0, 'setup' => 0, 'settingup' => 0, 'requeuedtasks' => 0, 'released' => 0,
        'unpaused' => 0, 'resumed' => 0, 'blocked' => 0, 'created' => 0, 'failed' => [], 'queue' => []];

    /** @var string Paused by a person: the pause taken back. */
    public const UNPAUSE = 'unpause';

    /** @var string Cancelled by a stop: resumed. */
    public const RESUME = 'resume';

    /** @var string Cannot go on as it is; the blocker says why. */
    public const BLOCKED = 'blocked';

    /** @var string Why, in the run's log and history. */
    public const REASON = 'continued_by_operator';

    /**
     * @var array<string, callable> Faults a test injects (#186 AK03/DoD02): 'beforereset' runs with the mark written and
     *     before the reset, 'afterreset' after the reset and before the start — a process that dies there.
     */
    protected static array $faults = [];

    /**
     * Inject a fault, for a test. Refused outside PHPUnit and Behat, and outside a CLI process of a site whose
     * configuration says it is a test site ($CFG->local_catquizlab_testfaults, in config.php or set with
     * admin/cli/cfg.php; the acceptance jobs' sites, for a process that really dies at the fault, #186 DoD02).
     *
     * @param string $fault 'beforereset' or 'afterreset'.
     * @param callable|null $fn What happens there (it may throw); null takes the fault away.
     * @return void
     */
    public static function simulate(string $fault, ?callable $fn): void {
        global $CFG;

        $testsite = defined('CLI_SCRIPT') && CLI_SCRIPT && !empty($CFG->local_catquizlab_testfaults);
        if (!(defined('PHPUNIT_TEST') && PHPUNIT_TEST) && !(defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING) && !$testsite) {
            throw new \coding_exception('simulate() is for tests only.');
        }
        if ($fn === null) {
            unset(self::$faults[$fault]);
        } else {
            self::$faults[$fault] = $fn;
        }
    }

    /** @var string The manifest's mark on a run reset to a draft by a Continue: still to be started (AK03). */
    public const MARK = 'continued';

    /**
     * What a Continue would do, run by run, before it is done.
     *
     * @param int $experimentid The experiment.
     * @return array{ok: bool, reason: string, runs: array<array<mixed>>, totals: array<mixed>} runs: runid, cellkey, status,
     *     statuslabel,
     *      setup (setup_evidence state), planned, sittings, collected, missing (what a setup builds and the run has
     *      not), action, blocker ('' or a string key), removes (what the reset of the setup removes, for SETUP).
     */
    public static function preview(int $experimentid): array {
        global $DB;

        $out = ['ok' => false, 'reason' => '', 'runs' => [], 'totals' => ['runs' => 0, 'act' => 0, 'blocked' => 0,
            'done' => 0, 'planned' => 0, 'collected' => 0, 'setup' => 0, 'start' => 0, 'release' => 0, 'resume' => 0,
            'create' => 0]];
        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid], 'id, timedeleting');
        if (!$experiment) {
            $out['reason'] = 'noexperiment';

            return $out;
        }
        if ((int) $experiment->timedeleting > 0) {
            $out['reason'] = 'being-deleted';

            return $out;
        }
        // Stopped or blocked by the global control (#194 AK05): no continue/resume until an operator resumes all
        // execution; that resume continues what the global stop stopped. A pause accepts it: it waits in the line.
        if (\local_catquizlab\local\global_control::refuses_requests()) {
            $out['reason'] = \local_catquizlab\local\global_control::hold_reason();

            return $out;
        }
        $runs = $DB->get_records(
            'local_catquizlab_run',
            ['experimentid' => $experimentid],
            'id ASC',
            'id, cellkey, replication, status, testcmid, manifestjson'
        );
        if ($runs === []) {
            // Nothing created yet: the line creates and prepares them at the experiment's turn (#151). What it will
            // create is the plan, shown as such (#186 AK05, re-audit 08.12.2026): each planned run, its planned sittings.
            $out['ok'] = true;
            $out['reason'] = 'norunsyet';
            foreach (experiment_service::planned_without_rows($experimentid, []) as $cell) {
                $out['runs'][] = ['runid' => 0, 'cellkey' => $cell['cellkey'], 'status' => -1,
                    'statuslabel' => get_string('continue:missingrun', 'local_catquizlab'), 'setup' => 'norun',
                    'planned' => $cell['sittings'], 'sittings' => 0, 'collected' => 0, 'missing' => [],
                    'action' => self::CREATE, 'blocker' => '', 'removes' => []];
                $out['totals']['runs']++;
                $out['totals']['planned'] += $cell['sittings'];
                $out['totals']['create']++;
            }

            return $out;
        }
        // The plan, not the rows (#186 AK01, re-audit 03.12.2026 §3.5): a planned run whose row is missing is a run to
        // create and start, shown as such; a run nobody planned is still listed, as it is.
        foreach (experiment_service::missing_runs($experimentid, $runs) as $cell) {
            $out['runs'][] = ['runid' => 0, 'cellkey' => $cell['cellkey'], 'status' => -1,
                'statuslabel' => get_string('continue:missingrun', 'local_catquizlab'), 'setup' => 'norun',
                'planned' => $cell['sittings'], 'sittings' => 0, 'collected' => 0, 'missing' => [],
                'action' => self::CREATE, 'blocker' => '', 'removes' => []];
            $out['totals']['runs']++;
            $out['totals']['planned'] += $cell['sittings'];
            $out['totals']['act']++;
            $out['totals']['create']++;
        }
        $evidence = setup_evidence::of_runs($runs);
        $cancelled = array_filter($runs, static fn(\stdClass $r): bool => (int) $r->status === registry::STATUS_CANCELLED);
        $resume = $cancelled === [] ? ['runs' => []] : experiment_resume::preview($experimentid);
        $resumed = array_column($resume['runs'], null, 'runid');

        foreach ($runs as $runid => $run) {
            $runid = (int) $runid;
            $status = (int) $run->status;
            $e = $evidence[$runid];
            [$action, $blocker] = self::classify($run, $e, $resumed[$runid] ?? null);
            $entry = [
                'runid' => $runid, 'cellkey' => (string) $run->cellkey, 'status' => $status,
                'statuslabel' => run_registry::status_label($status), 'setup' => $e['state'],
                'planned' => $e['planned'], 'sittings' => $e['sittings'], 'collected' => $e['collected'],
                'missing' => $e['missing'], 'action' => $action, 'blocker' => $blocker,
                'removes' => $action === self::SETUP ? run_lifecycle::preview_reset($runid)['counts'] : [],
            ];
            $out['runs'][] = $entry;
            $out['totals']['runs']++;
            $out['totals']['planned'] += max($e['planned'], $e['sittings']);
            $out['totals']['collected'] += $e['collected'];
            $out['totals']['done'] += $action === self::DONE ? 1 : 0;
            $out['totals']['blocked'] += $action === self::BLOCKED ? 1 : 0;
            $out['totals']['act'] += in_array($action, [self::START, self::SETUP, self::RELEASE, self::UNPAUSE, self::RESUME,
                self::SETTINGUP], true) ? 1 : 0;
            foreach (['setup', 'start', 'release', 'resume'] as $key) {
                $out['totals'][$key] += $action === $key ? 1 : 0;
            }
        }
        // Something to do, or something to put in the line: the experiment is not done and not wholly blocked.
        $open = $out['totals']['runs'] - $out['totals']['done'] - $out['totals']['blocked'];
        $out['ok'] = $open > 0;
        $out['reason'] = $out['ok'] ? '' : ($out['totals']['blocked'] > 0 ? 'allblocked' : 'nothing');

        return $out;
    }

    /**
     * What a Continue does with one run, and why not where it cannot.
     *
     * @param \stdClass $run The run (id, status, manifestjson).
     * @param mixed[] $e Its setup_evidence.
     * @param mixed[]|null $resume Its experiment_resume preview entry, for a cancelled run.
     * @return array{0: string, 1: string} Action and blocker.
     */
    protected static function classify(\stdClass $run, array $e, ?array $resume): array {
        $status = (int) $run->status;
        $manifest = json_decode((string) $run->manifestjson, true) ?: [];
        $paused = !empty($manifest['lifecycle']['paused']);
        $held = circuit_breaker::is_held($run);
        switch ($status) {
            case registry::STATUS_FINISHED:
                return [self::DONE, ''];
            case registry::STATUS_DRAFT:
                return [self::START, ''];
            case registry::STATUS_SCHEDULED:
                return [self::SETTINGUP, ''];
            case registry::STATUS_CANCELLED:
                if ($resume === null) {
                    return [self::BLOCKED, 'resume'];
                }

                return $resume['action'] === experiment_resume::BLOCKED
                    ? [self::BLOCKED, 'resume' . $resume['blocker']] : [self::RESUME, ''];
        }
        if ($e['missing'] !== []) {
            // Its setup failed, or it is said to be set up without it (AK02). Built again only where nothing of it was
            // collected: a sitting's result is not deleted by a Continue.
            if ($e['collected'] > 0) {
                return [self::BLOCKED, 'hasresults'];
            }
            if ($status === registry::STATUS_RUNNING && $e['sittings'] > 0) {
                return [self::BLOCKED, 'beingplayed'];
            }

            return [self::SETUP, ''];
        }
        if ($status === registry::STATUS_FAILED || $held) {
            return [self::RELEASE, ''];
        }
        if ($paused && in_array($status, [registry::STATUS_READY, registry::STATUS_RUNNING], true)) {
            return [self::UNPAUSE, ''];
        }

        return [self::GOING, ''];
    }

    /**
     * Continue: every run that is not done goes on, as the preview says.
     *
     * @param int $experimentid The experiment.
     * @return array{ok: bool, reason: string, started: int, setup: int, settingup: int,
     *     requeuedtasks: int, released: int, unpaused: int, resumed: int, blocked: int, created: int,
     *     failed: list<array{runid: int, reason: string}>, queue: array<mixed>} failed: runid and reason of each action
     *     that did not succeed.
     */
    public static function continue(int $experimentid): array {
        global $USER;

        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_continue')->get_lock('e' . $experimentid, 10);
        if (!$lock) {
            return ['ok' => false, 'reason' => 'busy'] + self::NONE;
        }
        try {
            $preview = self::preview($experimentid);
            if (!$preview['ok']) {
                return ['ok' => false, 'reason' => $preview['reason']] + self::NONE;
            }
            $done = self::NONE;
            // The whole authorised intent before anything is changed (#186 AK03, re-audit 05.12.2026 P06): the
            // experiment's place in the line and the task that carries out this Continue are written in one commit
            // under the line's lock — the line entry is the intent's generation. The work is then done here, at once;
            // a process dying in its middle leaves the task, and Moodle carries the same Continue on (continue_work()).
            // A stop or a deletion in between ends that entry, and the task does nothing.
            $entryid = 0;
            $userid = (int) ($USER->id ?? 0);
            $done['queue'] = execution_queue::enqueue($experimentid, true, static function (int $id) use (
                $experimentid,
                $userid,
                &$entryid
            ): void {
                $entryid = $id;
                \local_catquizlab\task\prepare_experiment::queue(
                    $experimentid,
                    $userid,
                    $id,
                    \local_catquizlab\task\prepare_experiment::MODE_CONTINUE
                );
            }, execution_queue::INTENT_CONTINUE);
            // Not in the line, nothing changed (#186 AK03, re-audit 05.12.2026 P06): a Continue the line did not take
            // must not reset, release or resume a single run — nobody would come back to them.
            if (empty($done['queue']['ok'])) {
                return ['ok' => false, 'reason' => (string) ($done['queue']['reason'] ?? 'busy')] + $done;
            }
            $heldby = $done['queue']['held'] ?? '';
            if ($heldby !== '') {
                // Paused (#194): the order is taken and kept; no run is reset, released, started or resumed until the
                // global resume — then its task carries it out (continue_work()).
                return ['ok' => true, 'reason' => $heldby] + $done;
            }
            $result = self::continue_runs($experimentid, $preview, $done['queue']);
            // Carried out: the order's intent is done (#186). Its task, when cron runs it, finds nothing pending and ends;
            // no task row is deleted.
            if ($entryid > 0) {
                execution_queue::intent_done($entryid);
            }

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Carry out a Continue whose intent was written and whose request did not finish it — the work of its task.
     *
     * Under the same lock as a Continue from the page; the actions come from the runs' state now, so that what was
     * done before the interruption is not done again.
     *
     * @param int $experimentid The experiment.
     * @return array{ok: bool, reason: string, started: int, setup: int, settingup: int,
     *     requeuedtasks: int, released: int, unpaused: int, resumed: int, blocked: int, created: int,
     *     failed: list<array{runid: int, reason: string}>, queue: array<mixed>} As continue().
     */
    public static function continue_work(int $experimentid): array {
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_continue')->get_lock('e' . $experimentid, 0);
        if (!$lock) {
            // A Continue is at it now: not done, retried by Moodle.
            throw new \moodle_exception('continuebusy', 'local_catquizlab', '', $experimentid);
        }
        try {
            $preview = self::preview($experimentid);
            if (!$preview['ok']) {
                // Nothing left to continue (or nothing allowed): the intent is spent.
                return ['ok' => false, 'reason' => $preview['reason']] + self::NONE;
            }

            return self::continue_runs($experimentid, $preview, []);
        } finally {
            $lock->release();
        }
    }

    /**
     * The runs of a Continue, as its preview says; under the Continue lock, the experiment in the line.
     *
     * @param int $experimentid The experiment.
     * @param mixed[] $preview Its preview.
     * @param mixed[] $queue The line's answer to the Continue (execution_queue::enqueue()); [] when it was not queued.
     * @return array{ok: bool, reason: string, started: int, setup: int, settingup: int,
     *     requeuedtasks: int, released: int, unpaused: int, resumed: int, blocked: int, created: int,
     *     failed: list<array{runid: int, reason: string}>, queue: array<mixed>} And the counts.
     */
    protected static function continue_runs(int $experimentid, array $preview, array $queue): array {
        $done = ['queue' => $queue] + self::NONE;
        if ($preview['totals']['create'] > 0) {
            // The planned runs whose rows are missing, created once (AK01); then they are drafts like any other.
            $created = experiment_service::create_missing_runs($experimentid);
            $done['created'] = count($created['created']);
            if (!$created['ok']) {
                $done['failed'][] = ['runid' => 0, 'reason' => 'create: ' . $created['reason']];
            }
            $preview = self::preview($experimentid);
        }
        $resume = false;
        foreach ($preview['runs'] as $run) {
            $runid = (int) $run['runid'];
            switch ($run['action']) {
                case self::BLOCKED:
                    $done['blocked']++;
                    break;
                case self::RESUME:
                    $resume = true;
                    break;
                case self::SETTINGUP:
                    $done['settingup']++;
                    $done['requeuedtasks'] += self::ensure_setup_task($runid) ? 1 : 0;
                    break;
                case self::START:
                    $start = run_lifecycle::start($runid);
                    if (!empty($start['started'])) {
                        $done['started']++;
                    } else {
                        $done['failed'][] = ['runid' => $runid, 'reason' => (string) $start['reason']];
                    }
                    break;
                case self::SETUP:
                    $result = self::rebuild_setup($runid);
                    if ($result['ok']) {
                        $done['setup']++;
                    } else {
                        $done['failed'][] = ['runid' => $runid, 'reason' => $result['reason']];
                    }
                    break;
                case self::RELEASE:
                    $release = circuit_breaker::reset_and_continue($runid);
                    if (!empty($release['ok'])) {
                        $done['released']++;
                    } else {
                        $done['failed'][] = ['runid' => $runid, 'reason' => (string) ($release['reason'] ?? '')];
                    }
                    break;
                case self::UNPAUSE:
                    run_lifecycle::set_paused($runid, false, '', ['by' => 'operator', 'why' => self::REASON]);
                    $done['unpaused']++;
                    break;
            }
        }
        if ($resume) {
            // The runs a stop cancelled: as a resume does it, under its own lock, in its own transaction (#165).
            $resumed = experiment_resume::resume($experimentid, 0, false);
            $done['resumed'] = (int) ($resumed['runs'] ?? 0);
            if (empty($resumed['ok'])) {
                $done['failed'][] = ['runid' => 0, 'reason' => 'resume: ' . (string) $resumed['reason']];
            }
        }
        run_lifecycle::refresh_experiment_by_id($experimentid);

        // In the line like any started experiment (#163): put there above, before the runs were touched.
        \local_catquizlab\task\kick_pipeline::queue_workers('experiment-continued');
        debug_trace::record(debug_trace::LIFECYCLE, 'experiment_continued', ['experimentid' => $experimentid] + $done);

        return ['ok' => true, 'reason' => ''] + $done;
    }

    /**
     * Reset what a failed or missing setup left and set the run up again (#186 AK02).
     *
     * The reset is the run's own (run_lifecycle::reset()): its activity, engine objects, questions — those a failed
     * materialisation left without an item record included —, people and sittings; its cell, seed and log are kept, so
     * the setup after it builds the same pool and population (the same fingerprints). Marked first, so that a run left
     * a draft by a crash between the two is started by the line (AK03).
     *
     * @param int $runid The run.
     * @return array{ok: bool, reason: string}
     */
    protected static function rebuild_setup(int $runid): array {
        global $DB;

        // The intent first, then the destructive part (re-audit 03.12.2026 §3.5): the mark is written before the reset
        // and the reset keeps it, so a process dying in between leaves a marked draft the line starts — not a draft
        // nobody knows should be set up.
        $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]), true) ?: [];
        $manifest['lifecycle'][self::MARK] = time();
        $DB->set_field('local_catquizlab_run', 'manifestjson', json_encode($manifest, JSON_UNESCAPED_SLASHES), ['id' => $runid]);
        run_revision::bump($runid);
        if (isset(self::$faults['beforereset'])) {
            (self::$faults['beforereset'])($runid);
        }
        $reset = run_lifecycle::reset($runid);
        if (empty($reset['ok'])) {
            return ['ok' => false, 'reason' => 'reset: ' . (string) $reset['reason']];
        }
        if (isset(self::$faults['afterreset'])) {
            (self::$faults['afterreset'])($runid);
        }
        run_log::record($runid, run_log::RUN_RESUMED, ['why' => self::REASON, 'reset' => $reset['removed']]);
        $start = run_lifecycle::start($runid);

        return ['ok' => !empty($start['started']), 'reason' => (string) ($start['reason'] ?? '')];
    }

    /**
     * Queue a run's setup task again where it is being set up and no task and no process is at it (#186 AK03).
     *
     * A scheduled run's setup runs in its orchestrate_run task; a task that is gone — deleted, lost with a crashed
     * database, failed past Moodle's retries — left the run scheduled for ever, and the line waiting for it. Whether a
     * process is at it is its setup lock: free and no task queued means nobody is.
     *
     * @param int $runid The run.
     * @return bool Whether a task was queued.
     */
    public static function ensure_setup_task(int $runid): bool {
        global $DB;

        if ((int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]) !== registry::STATUS_SCHEDULED) {
            return false;
        }
        $queued = self::setup_tasks($runid);
        if ($queued > 0) {
            return false;
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_setup')->get_lock('run_' . $runid, 0);
        if (!$lock) {
            // Being set up right now.
            return false;
        }
        $lock->release();
        // Asked again: a task may have been queued while the lock was taken.
        $queuednow = self::setup_tasks($runid);
        if ($queuednow > 0) {
            return false;
        }
        // The replacement carries the run's current setup generation (P03), so that it is the one task that may set
        // the run up; a run scheduled before 0.7.98 has none yet and gets one here, which also retires any copy of
        // an older task that turns up again.
        $generation = run_lifecycle::setup_generation($runid);
        if ($generation === '') {
            $generation = random_string(20);
            $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]), true)
                ?: [];
            $manifest['lifecycle']['setupgeneration'] = $generation;
            $DB->set_field(
                'local_catquizlab_run',
                'manifestjson',
                json_encode($manifest, JSON_UNESCAPED_SLASHES),
                ['id' => $runid]
            );
        }
        \local_catquizlab\task\orchestrate_run::queue($runid, [], 0, 0, $generation);
        run_log::record($runid, run_log::SETUP_SKIPPED, ['why' => 'setup task lost: queued again']);

        return true;
    }

    /**
     * How many setup tasks of a run are queued or running.
     *
     * @param int $runid The run.
     * @return int
     */
    protected static function setup_tasks(int $runid): int {
        global $DB;

        $count = 0;
        $rows = $DB->get_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run'], '', 'id, customdata');
        foreach ($rows as $row) {
            $data = json_decode((string) $row->customdata, true) ?: [];
            $count += (int) ($data['runid'] ?? 0) === $runid ? 1 : 0;
        }

        return $count;
    }

    /**
     * Runs of an experiment a Continue reset to drafts and that are not started yet (#186 AK03): the line does not
     * close the experiment while there are, and prepares them.
     *
     * @param int $experimentid The experiment.
     * @return int
     */
    public static function marked_drafts(int $experimentid): int {
        global $DB;

        return $DB->count_records_select(
            'local_catquizlab_run',
            'experimentid = :e AND status = :draft AND ' . $DB->sql_like('manifestjson', ':mark'),
            ['e' => $experimentid, 'draft' => registry::STATUS_DRAFT, 'mark' => '%"' . self::MARK . '":%']
        );
    }
}
