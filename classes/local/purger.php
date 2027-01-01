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
 * Deleting things, properly and on purpose.
 *
 * Resetting a run keeps its identity and clears what provisioning made, which
 * suits a run somebody still wants. This is the other half: a run, a task, a
 * worker or a set of results that is simply in the way, and the only useful
 * thing left to do with it is make it stop existing.
 *
 * Everything here is irreversible, so each method is narrow about what it
 * touches and honest about what it leaves:
 *
 * - Only rows this plugin created. Engine attempts belonging to this lab's
 *   simulated persons count as ours; anybody else's do not, whatever state
 *   they are in.
 * - Engine-side objects — scales, questions, the activity — are removed only
 *   when asked for explicitly, because they are shared and a run may not be
 *   their only user.
 * - A run being played right now is refused rather than deleted from under its
 *   worker, which would strand the claim the worker holds.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class purger {
    /**
     * @var array<string, callable> Faults a test injects (#161 DoD3): 'activity' runs instead of deleting the activity
     *     (and may throw), 'afterengine' runs once the engine objects are gone (a host callback that took more).
     */
    protected static array $faults = [];

    /**
     * Inject a fault into deleting, for a test (#161 DoD3). Refused outside PHPUnit and Behat.
     *
     * @param string $fault 'activity' or 'afterengine'.
     * @param callable|null $fn What happens there; null takes the fault away.
     * @return void
     */
    public static function simulate(string $fault, ?callable $fn): void {
        if (!(defined('PHPUNIT_TEST') && PHPUNIT_TEST) && !(defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING)) {
            throw new \coding_exception('purger::simulate() is for tests only.');
        }
        if ($fn === null) {
            unset(self::$faults[$fault]);
        } else {
            self::$faults[$fault] = $fn;
        }
    }

    /** @var int Accounts deleted per packet: Moodle takes some 125 queries for each. */
    public const PACKET_PEOPLE = 200;

    /** @var int|null Tests: accounts per packet. */
    public static ?int $people = null;

    /**
     * The lab's own tables that hold rows of a run, with the name each count goes by.
     *
     * One list for the preview and the delete (0.7.50): the delete had five tables and left the history of every
     * sitting, the twin claims, the pool variants, the export records and the transfer log of a deleted run behind,
     * rows pointing at a run that no longer existed.
     */
    protected const RUN_TABLES = [
        'local_catquizlab_attempt'    => 'attempts',
        'local_catquizlab_attemptlog' => 'history',
        'local_catquizlab_person'     => 'people',
        'local_catquizlab_remeasure'  => 'remeasured',
        'local_catquizlab_recovery'   => 'confirmed',
        'local_catquizlab_twinclaim'  => 'twinclaims',
        'local_catquizlab_item'       => 'items',
        'local_catquizlab_scalemap'   => 'scales',
        'local_catquizlab_pool'       => 'pools',
        'local_catquizlab_result'     => 'results',
        'local_catquizlab_exportlog'  => 'exports',
        'local_catquizlab_transfer'   => 'transfers',
        'local_catquizlab_revision'   => 'revisions',
        'local_catquizlab_snapshot'   => 'snapshots',
    ];

    /** @var array<string, string> The tables of a run's engine footprint, with the name each count goes by (#161). */
    public const FOOTPRINT_LABELS = [
        'course_modules'             => 'activities',
        'adaptivequiz_attempt'       => 'hostattempts',
        'question_usages'            => 'usages',
        'local_catquiz_attempts'     => 'catattempts',
        'local_catquiz_progress'     => 'progress',
        // The engine's progress events (local_catquiz #177, 2026112700): they go with their head.
        'local_catquiz_progress_steps' => 'progresssteps',
        'local_catquiz_personparams' => 'abilities',
        'local_catquiz_trace'        => 'enginetraces',
        'local_catquiz_tests'        => 'enginetests',
        'local_catquiz_catcontext'   => 'contexts',
        'local_catquiz_catscales'    => 'enginescales',
        'local_catquiz_items'        => 'engineitems',
        'local_catquiz_itemparams'   => 'itemparams',
        'question'                   => 'questions',
    ];

    /**
     * The lab's own tables that hold rows of an experiment as a whole.
     */
    protected const EXPERIMENT_TABLES = [
        'local_catquizlab_pool'      => 'pools',
        'local_catquizlab_exportlog' => 'exports',
        'local_catquizlab_execqueue' => 'queue',
        'local_catquizlab_snapshot'  => 'snapshots',
    ];
    /**
     * What is still left of an experiment and its runs in the lab's tables (#145).
     *
     * @param int $experimentid The experiment.
     * @param int[] $runids Its runs, as they were before deleting began.
     * @return array<string, int> Table => rows left; empty when nothing is.
     */
    public static function left_of(int $experimentid, array $runids): array {
        global $DB;

        $left = [];
        $runs = $DB->count_records('local_catquizlab_run', ['experimentid' => $experimentid]);
        if ($runs > 0) {
            $left['local_catquizlab_run'] = $runs;
        }
        foreach (self::EXPERIMENT_TABLES as $table => $label) {
            if ($DB->get_manager()->table_exists($table)) {
                $count = $DB->count_records($table, ['experimentid' => $experimentid]);
                if ($count > 0) {
                    $left[$table] = $count;
                }
            }
        }
        if ($DB->get_manager()->table_exists('local_catquizlab_classicref')) {
            $count = $DB->count_records('local_catquizlab_classicref', ['targetexperimentid' => $experimentid]);
            if ($count > 0) {
                $left['local_catquizlab_classicref'] = $count;
            }
        }
        foreach (array_chunk($runids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            foreach (self::RUN_TABLES as $table => $label) {
                if (!$DB->get_manager()->table_exists($table)) {
                    continue;
                }
                $count = $DB->count_records_select($table, 'runid ' . $insql, $params);
                if ($count > 0) {
                    $left[$table] = ($left[$table] ?? 0) + $count;
                }
            }
        }

        return $left;
    }

    /**
     * What deleting an experiment would remove, before it is removed.
     *
     * An irreversible action needs to be able to say what it will do, and in
     * terms of the things it will take: not "this cannot be undone" but "this
     * removes 4 runs, 150 attempts, 96 questions and 1 adaptive quiz".
     *
     * @param int $experimentid The experiment.
     * @param bool $deep Whether the engine-side objects are included.
     * @return array{ok: bool, name: string, rawname?: string, counts: array<mixed>, blockers: string[], stopping: string[],
     *     kept?: array<mixed>, atrisk?: int, warnings?: string[]}
     */
    public static function preview_experiment(int $experimentid, bool $deep = true): array {
        global $DB;

        $experiment = $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid]);
        if (!$experiment) {
            return ['ok' => false, 'name' => '', 'counts' => [], 'blockers' => ['experiment-not-found'], 'stopping' => []];
        }

        $runids = $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$experimentid]);
        $runids = array_map('intval', $runids);

        $counts = ['runs' => count($runids)];

        if ($runids === []) {
            return ['ok' => true, 'name' => format_string($experiment->name), 'rawname' => (string) $experiment->name,
                'counts' => $counts, 'blockers' => [], 'stopping' => [], 'kept' => [], 'atrisk' => 0, 'warnings' => []];
        }

        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'r');

        foreach (self::RUN_TABLES as $table => $label) {
            if ($DB->get_manager()->table_exists($table)) {
                $counts[$label] = ($counts[$label] ?? 0) + $DB->count_records_select($table, 'runid ' . $insql, $params);
            }
        }

        // Runs being played are stopped first (0.7.49); saying so before the
        // button is pressed beats saying so after.
        $stopping = [];
        foreach ($runids as $runid) {
            $status = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]);
            $playing = $status === registry::STATUS_RUNNING && run_lifecycle::has_open_attempts($runid);
            if ($playing) {
                $stopping[] = get_string('purge:runbeingplayed', 'local_catquizlab', $runid);
            }
        }

        // What of the engine, its activity and Moodle belongs to these runs alone (#161 AK1), from each run's footprint:
        // deleted with a deep deletion, kept without. Rows of others that share an attempt number are named apart:
        // they are not deleted, and are checked to be all there afterwards.
        $engine = [];
        $atrisk = 0;
        foreach ($runids as $runid) {
            $footprint = engine_footprint::of_run($runid);
            foreach (self::FOOTPRINT_LABELS as $table => $label) {
                $engine[$label] = ($engine[$label] ?? 0) + count($footprint['owned'][$table] ?? []);
            }
            $atrisk += array_sum(array_map('count', $footprint['atrisk']));
        }
        $engine = array_filter($engine);
        if ($deep) {
            $counts += $engine;
        }

        // The log is the one thing deliberately not counted as a loss: it goes
        // with the runs it describes, and by then there is nothing left for it
        // to describe.
        $counts['tasks'] = self::count_tasks_for_runs($runids);

        return [
            // Nothing of an existing experiment blocks its deletion: runs being played are stopped first (0.7.49).
            'ok'       => true,
            'name'     => format_string($experiment->name),
            'rawname'  => (string) $experiment->name,
            'counts'   => array_filter($counts),
            'blockers' => [],
            'stopping' => $stopping,
            // Not a deep deletion: what stays in the engine, said as staying (#161 AK5).
            'kept'     => $deep ? [] : $engine,
            'atrisk'   => $deep ? $atrisk : 0,
            'warnings' => $deep ? self::engine_warnings() : [],
        ];
    }

    /** @var int The first adaptivequizcatmodel_catquiz that deletes CAT progress by the CAT attempt (#161 AK7, its #11). */
    public const CATMODEL_FIXED = 2026101701;

    /**
     * What a deep deletion should know about the installed engine before it starts (#161 AK7).
     *
     * An older adaptivequizcatmodel_catquiz deletes local_catquiz_progress by the activity's attempt numbers
     * (adaptivequizcatmodel_catquiz #11): it leaves the run's own progress and takes others' with the same numbers. The
     * lab does not repair that callback; its check after the deletion stops it and keeps the run.
     *
     * @return string[]
     */
    public static function engine_warnings(): array {
        $installed = (int) (\core_plugin_manager::instance()->get_plugin_info('adaptivequizcatmodel_catquiz')->versiondb ?? 0);
        if ($installed > 0 && $installed < self::CATMODEL_FIXED) {
            return [get_string('purge:catmodelold', 'local_catquizlab', (object) ['installed' => $installed,
                'fixed' => self::CATMODEL_FIXED])];
        }

        return [];
    }

    /**
     * Whether a typed name confirms deleting an experiment (0.7.50).
     *
     * As a person reads a name, not byte for byte: whitespace of any kind and length counts as one space, tags
     * and entities as the text they show, case does not count. Either the stored name or the shown one confirms.
     *
     * @param string $typed What was typed.
     * @param string $stored The name as stored.
     * @param string $shown The name as shown (through format_string()).
     * @return bool
     */
    public static function name_confirms(string $typed, string $stored, string $shown): bool {
        $normal = static function (string $name): string {
            $name = html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (class_exists('\\Normalizer')) {
                $normalised = \Normalizer::normalize($name, \Normalizer::FORM_KC);
                $name = $normalised === false ? $name : $normalised;
            }
            // Invisible characters (zero-width spaces, soft hyphens) go, every kind of space becomes one.
            $name = preg_replace('/[\x{00AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $name) ?? $name;
            $name = preg_replace('/[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]+/u', ' ', $name) ?? $name;

            return \core_text::strtolower(trim($name));
        };

        $typed = $normal($typed);
        if ($typed === '') {
            return false;
        }

        return $typed === $normal($stored) || $typed === $normal($shown);
    }

    /**
     * How many of this plugin's tasks are queued for a set of runs.
     *
     * @param int[] $runids The runs.
     * @return int
     */
    protected static function count_tasks_for_runs(array $runids): int {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal(task_overview::ADHOC, SQL_PARAMS_NAMED, 'cls');

        $count = 0;
        foreach ($DB->get_records_select('task_adhoc', 'classname ' . $insql, $params) as $row) {
            $data = json_decode((string) $row->customdata, true) ?: [];
            if (in_array((int) ($data['runid'] ?? 0), $runids, true)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Delete a run and everything the lab made for it.
     *
     * @param int $runid The run.
     * @param bool $deep Also remove the engine-side objects it created.
     * @param bool $force Delete even while an attempt is being played.
     * @param int $people Accounts deleted in this packet at most; 0 = all of them.
     * @return array{ok: bool, removed: array<mixed>, reason: string, partial?: bool}
     */
    public static function delete_run(int $runid, bool $deep = false, bool $force = false, int $people = 0): array {
        global $DB;

        page_guard::require_purge();

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        if (!$run) {
            return ['ok' => false, 'removed' => [], 'reason' => 'run-not-found'];
        }

        if (
            !$force && run_lifecycle::has_open_attempts($runid)
                && (int) $run->status === registry::STATUS_RUNNING
        ) {
            // Deleting under a worker strands the claim it holds. Forcing is
            // offered because a worker can be gone without having said so, and
            // then this is the only way out.
            return ['ok' => false, 'removed' => [], 'reason' => 'run-is-being-played'];
        }

        $removed = [];

        if ($deep) {
            // What the run has in the engine, its activity and Moodle, and the rows of others that share a number with
            // it (#161): taken before anything goes, checked after. The run, its lab rows and its ids stay until the
            // check passes — they are what a retry and the operator need to find what was left.
            $before = engine_footprint::of_run($runid);
            deletion_log::event((int) $run->experimentid, 'engine-before', ['runid' => $runid,
                'owned' => engine_footprint::counts($before['owned']), 'atrisk' => engine_footprint::counts($before['atrisk'])]);
            $removed += self::delete_engine_objects($runid);
            if (isset(self::$faults['afterengine'])) {
                (self::$faults['afterengine'])($before);
            }
            // The accounts and enrolments this run created. Deep deletion is the
            // one that promises to leave nothing, and leaving a hundred
            // simulated students in the user list is leaving something.
            $removed += self::delete_simulated_people($runid, $people);
            $check = engine_footprint::check($before);
            if (!empty($removed['more'])) {
                // A packet of accounts (#219): the run stays, with all that leads to the rest. What was somebody else's is
                // looked at after every packet, what is left of the run after the last one.
                unset($removed['more']);
                if ($check['lost'] !== []) {
                    throw new purge_incomplete($runid, $check);
                }

                return ['ok' => true, 'removed' => array_filter($removed), 'reason' => '', 'partial' => true];
            }
            deletion_log::event((int) $run->experimentid, 'engine-after', ['runid' => $runid, 'ok' => $check['ok'],
                'left' => engine_footprint::counts($check['left']), 'lost' => engine_footprint::counts($check['lost'])]);
            if (!$check['ok']) {
                throw new purge_incomplete($runid, $check);
            }
        }

        $removed += self::delete_lab_rows($runid);

        // Its own queued tasks: leaving them behind means a task that wakes up
        // to provision a run that is gone.
        $removed['tasks'] = self::delete_tasks_for_run($runid);

        $experimentid = (int) $run->experimentid;

        // The log describes a run that is about to stop existing. Keeping it
        // would leave a history of something nobody can look at.
        if ($DB->get_manager()->table_exists('local_catquizlab_runlog')) {
            $removed['logentries'] = $DB->count_records('local_catquizlab_runlog', ['runid' => $runid]);
            $DB->delete_records('local_catquizlab_runlog', ['runid' => $runid]);
        }

        $DB->delete_records('local_catquizlab_run', ['id' => $runid]);
        $removed['run'] = 1;

        if ($experimentid > 0 && $DB->record_exists('local_catquizlab_experiment', ['id' => $experimentid])) {
            run_lifecycle::refresh_experiment_by_id($experimentid);
        }
        // Here and nowhere before: refused or broken off, there is nothing to tell.
        \local_catquizlab\event\run_deleted::create(['objectid' => $runid, 'context' => \context_system::instance(),
            'other' => ['experimentid' => $experimentid, 'deep' => $deep]])->trigger();

        return ['ok' => true, 'removed' => array_filter($removed), 'reason' => ''];
    }

    /**
     * Delete an experiment with all of its runs, stopping it first.
     *
     * @param int $experimentid The experiment.
     * @param bool $deep Also remove the engine-side objects.
     * @param bool $force Kept for callers; an experiment is always stopped before it is deleted now.
     * @param bool $packet Do one packet (#219): one run, or a part of its accounts; 'partial' where more is left.
     * @return array{ok: bool, removed: array<mixed>, reason: string, stopped?: array<mixed>, partial?: bool, left?: int}
     */
    public static function delete_experiment(
        int $experimentid,
        bool $deep = false,
        bool $force = false,
        bool $packet = false
    ): array {
        global $DB;

        page_guard::require_purge();

        if (!$DB->record_exists('local_catquizlab_experiment', ['id' => $experimentid])) {
            return ['ok' => false, 'removed' => [], 'reason' => 'experiment-not-found'];
        }

        // Stopped first, then deleted (0.7.49). Deleting used to ask the workers playing the experiment to
        // finish and refuse until they had — while every tick started new workers for the sittings still
        // waiting, so the next try found the same situation: an experiment that could be neither stopped nor
        // deleted. The stop takes the work away instead: no run hands out a sitting any more, the ones being
        // played are closed, and their workers stop before their next answer. No claim is left to strand.
        $stopped = experiment_stop::stop($experimentid);
        if (!empty($stopped['busy'])) {
            // Not stopped without the claim lock (#194), so nothing is deleted under work still being handed out: the
            // deletion task tries again (Moodle's own retry).
            return ['ok' => false, 'removed' => [], 'reason' => 'stop-busy'];
        }

        $totals = ['runs' => 0];
        // Its runs, named now: once they are gone, rows still carrying their ids are only found by these (#145).
        $runids = array_map('intval', array_keys($DB->get_records(
            'local_catquizlab_run',
            ['experimentid' => $experimentid],
            '',
            'id'
        )));
        foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC', 'id') as $run) {
            $result = self::delete_run((int) $run->id, $deep, true, $packet ? (self::$people ?? self::PACKET_PEOPLE) : 0);
            if (!$result['ok']) {
                // Stopping rather than leaving half an experiment: a partial
                // delete is harder to reason about than none.
                return ['ok' => false, 'removed' => $totals, 'reason' => $result['reason']];
            }
            // Each run's own "1 run" is counted once, as runs: the line said "1 run(s) … 1 run" before (0.7.50).
            unset($result['removed']['run']);
            foreach ($result['removed'] as $key => $count) {
                $totals[$key] = ($totals[$key] ?? 0) + $count;
            }
            $totals['runs'] += (int) empty($result['partial']);
            $left = $DB->count_records('local_catquizlab_run', ['experimentid' => $experimentid]);
            if ($packet && $left > 0) {
                return ['ok' => true, 'removed' => array_filter($totals), 'reason' => '', 'stopped' => $stopped,
                    'partial' => true, 'left' => $left];
            }
        }

        // What belongs to the experiment as a whole (0.7.50): its pool definitions, its export records and its
        // entries in the execution queue, which outlived it before.
        foreach (self::EXPERIMENT_TABLES as $table => $label) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            $count = $DB->count_records($table, ['experimentid' => $experimentid]);
            if ($count > 0) {
                $DB->delete_records($table, ['experimentid' => $experimentid]);
                $totals[$label] = ($totals[$label] ?? 0) + $count;
            }
        }

        // From here to the end of the experiment under the lock an assignment takes for its target and its source
        // (classic_reference::lock()): an assign that checked this experiment before cannot insert after its references
        // are taken back here, and one that waits finds the experiment gone (re-audit 2026122201 DoD02). Busy: the
        // deletion task tries again.
        $locks = classic_reference::lock([$experimentid]);
        try {
            // Its CLASSIC references (#198): its own assignments go with it; an assignment that names it as the source of
            // another experiment is revoked — said, with when and why, not left pointing at data that is gone (the target
            // pairs nothing with it either way: classic_reference checks the source each time).
            if ($DB->get_manager()->table_exists('local_catquizlab_classicref')) {
                $count = $DB->count_records('local_catquizlab_classicref', ['targetexperimentid' => $experimentid]);
                if ($count > 0) {
                    $DB->delete_records('local_catquizlab_classicref', ['targetexperimentid' => $experimentid]);
                    $totals['classicref'] = ($totals['classicref'] ?? 0) + $count;
                }
                $DB->execute(
                    "UPDATE {local_catquizlab_classicref}
                        SET status = :revoked, timerevoked = :now, revokereason = :reason, activetarget = NULL
                      WHERE sourceexperimentid = :source AND status = :active",
                    ['revoked' => classic_reference::REVOKED, 'now' => time(), 'reason' => 'source experiment deleted',
                        'source' => $experimentid, 'active' => classic_reference::ACTIVE]
                );
                classic_reference::reset_caches();
            }

            // The experiment goes last, and only when nothing of it is left (#145, AK1): "gone" in the list is the end of
            // a complete deletion, never of a partial one. Anything left stops it here; the task is retried, and the list
            // shows the experiment as being deleted, with this message, until a retry finds nothing left.
            $left = self::left_of($experimentid, $runids);
            if ($left !== []) {
                $parts = [];
                foreach ($left as $table => $count) {
                    $parts[] = $table . ' ' . $count;
                }
                throw new \moodle_exception('purge:incomplete', 'local_catquizlab', '', implode(', ', $parts));
            }
            $DB->delete_records('local_catquizlab_experiment', ['id' => $experimentid]);
            $totals['experiment'] = 1;
            deletion_log::event($experimentid, 'finished', ['deep' => $deep, 'runs' => count($runids), 'left' => $left,
                'removed' => array_filter($totals)]);
        } finally {
            classic_reference::unlock($locks);
        }
        \local_catquizlab\event\experiment_deleted::create(['objectid' => $experimentid,
            'context' => \context_system::instance(), 'other' => ['runs' => count($runids), 'deep' => $deep]])->trigger();

        return ['ok' => true, 'removed' => array_filter($totals), 'reason' => '', 'stopped' => $stopped];
    }

    /**
     * Delete the results of a run, keeping the run and its traces.
     *
     * @param int $runid The run.
     * @return int How many result rows went.
     */
    public static function delete_results(int $runid): int {
        global $DB;

        $count = 0;
        foreach (['local_catquizlab_result'] as $table) {
            if ($DB->get_manager()->table_exists($table)) {
                $count += $DB->count_records($table, ['runid' => $runid]);
                $DB->delete_records($table, ['runid' => $runid]);
            }
        }

        return $count;
    }

    /**
     * Remove this plugin's queued ad-hoc tasks — of one run (its reset), or, as an administrative maintenance action,
     * the work-building tasks that are stuck.
     *
     * With a run: that run's tasks, as its reset has always removed them. Without one (#194, consolidated): only while
     * all execution is stopped and quiet (global_control::maintenance_allowed()), and only tasks that build work
     * (setup, planning, dispatch), are not running and keep failing — the ones a person has no other way to get rid of.
     * Never a task that carries an order (preparation, a global operation), never collection, aggregation, export or
     * deletion: their loss would lose work or a handoff. Marked as destructive in the interface.
     *
     * @param int|null $runid Only this run's tasks, or null for the stuck work-building tasks.
     * @return int How many were removed; -1 when the maintenance action is not allowed now.
     */
    public static function kill_tasks(?int $runid = null): int {
        if ($runid !== null) {
            return self::delete_tasks_for_run($runid);
        }

        global $DB;

        // Checked and done in one boundary with the fence row held: a resume cannot commit in between.
        $result = global_control::maintenance(static function () use ($DB): array {
            [$insql, $params] = $DB->get_in_or_equal(experiment_stop::TASKS, SQL_PARAMS_NAMED, 'cls');
            $select = 'classname ' . $insql . ' AND timestarted IS NULL AND faildelay > 0';
            $count = $DB->count_records_select('task_adhoc', $select, $params);
            $DB->delete_records_select('task_adhoc', $select, $params);

            return ['removed' => $count];
        });

        return isset($result['refused']) ? -1 : (int) $result['removed'];
    }

    /**
     * Clear the worker registry of processes that are gone — an administrative maintenance action (#194, consolidated):
     * only while all execution is stopped and quiet, under the claim lock, each registry row removed only while it still
     * holds the generation read (a process registered since keeps its row), and only the executions that generation held,
     * read under the lock, given back — never another's or a newer lease.
     *
     * @return array{workers: int, attempts: int, alive?: int, unconfirmed?: int, refused?: string}
     */
    public static function kill_workers(): array {
        global $DB;

        $why = global_control::maintenance_allowed();
        if ($why !== '') {
            return ['workers' => 0, 'attempts' => 0, 'refused' => $why];
        }
        // Processes found gone are marked first (pid gone on this host, heartbeat past its limit); only those rows go.
        // A registered process that is alive — also an idle one — keeps its row (re-audit 11.12.2026): its being idle
        // is no proof that it has ended.
        worker_registry::reap();
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', 10);
        if (!$lock) {
            return ['workers' => 0, 'attempts' => 0, 'refused' => 'busy'];
        }
        $released = [];
        try {
            $result = global_control::maintenance(static function () use ($DB, &$released): array {
                $workers = 0;
                $alive = 0;
                $unconfirmed = 0;
                $rows = $DB->get_records('local_catquizlab_worker', null, 'id', 'id, workerid, generation, status, workerstate');
                foreach ($rows as $worker) {
                    if (!worker_registry::ended($worker)) {
                        // Alive, or lost without a seen end (re-audit 16.12.2026, #194 AK01: the heartbeat reaper's
                        // crashed rows): asked to end at its next look (its own stop report confirms the end of what it
                        // held); its row — and what it held — stays until then or until a process check on its host
                        // finds it gone. The same truth as global_control::confirmed().
                        worker_registry::request_stop((string) $worker->workerid);
                        if ((int) $worker->status === worker_registry::STATUS_CRASHED) {
                            $unconfirmed++;
                        } else {
                            $alive++;
                        }
                        continue;
                    }
                    $held = attempt_scheduler::held_leases((string) $worker->workerid);
                    // Its confirmed end outlives the row (#194): written before the row goes, in the same commit.
                    global_control::keep_confirmations((string) $worker->workerid);
                    $generation = $worker->generation === null ? 'generation IS NULL' : 'generation = :generation';
                    $DB->delete_records_select(
                        'local_catquizlab_worker',
                        'id = :id AND status = :status AND ' . $generation,
                        ['id' => $worker->id, 'status' => (int) $worker->status]
                            + ($worker->generation === null ? [] : ['generation' => $worker->generation])
                    );
                    if (!$DB->record_exists('local_catquizlab_worker', ['id' => $worker->id])) {
                        $workers++;
                        // A list of pairs, not a map: a numeric worker id would become an integer key.
                        $released[] = [(string) $worker->workerid, $held];
                    }
                }

                return ['workers' => $workers, 'alive' => $alive, 'unconfirmed' => $unconfirmed];
            });
        } finally {
            $lock->release();
        }
        if (isset($result['refused'])) {
            return ['workers' => 0, 'attempts' => 0, 'refused' => $result['refused']];
        }
        $workers = (int) $result['workers'];
        // After the claim lock (no sitting lock under it): each execution read above, only while it still holds it.
        $attempts = 0;
        foreach ($released as [$workerid, $held]) {
            if ($held !== []) {
                $attempts += attempt_scheduler::release_held($workerid, $held);
            }
        }

        return ['workers' => $workers, 'attempts' => $attempts, 'alive' => (int) $result['alive'],
            'unconfirmed' => (int) $result['unconfirmed']];
    }

    /**
     * @var string Why kill_pipeline() closed a sitting before 0.8.0, as stored with it (#166). The method is gone (#194):
     *     "Stop the pipeline" is the global stop. Kept for the sittings it closed then.
     */
    public const PIPELINE_STOPPED = 'pipeline_stopped_by_operator';

    /** @var string[] What 0.7.x before 2026111501 stored instead (`history:pipelinestopped`, English and German). */
    public const LEGACY_PIPELINE_TEXTS = ['pipeline stopped by an operator', 'Pipeline von einer Person angehalten'];

    /**
     * The lab's own rows for a run.
     *
     * @param int $runid The run.
     * @return array<string, int>
     */
    protected static function delete_lab_rows(int $runid): array {
        global $DB;

        $removed = [];
        foreach (self::RUN_TABLES as $table => $label) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            $count = $DB->count_records($table, ['runid' => $runid]);
            if ($count > 0) {
                $DB->delete_records($table, ['runid' => $runid]);
                $removed[$label] = $count;
            }
        }

        // The files a background export wrote for the run (#121) go with their records.
        $fs = get_file_storage();
        $context = \context_system::instance();
        foreach ($fs->get_area_files($context->id, 'local_catquizlab', 'export', 0, 'id', false) as $file) {
            if (strpos($file->get_filename(), 'run-' . $runid . '-') === 0) {
                $file->delete();
                $removed['exportfiles'] = ($removed['exportfiles'] ?? 0) + 1;
            }
        }

        return $removed;
    }

    /**
     * Remove the simulated people a run created, and their enrolments.
     *
     * Only accounts this plugin made: they are recognisable by the run that
     * owns them, and deleting a user somebody else created because it happened
     * to be enrolled in an experiment course would be unforgivable.
     *
     * @param int $runid The run.
     * @param int $limit At most this many accounts of the run, 0 for all; 'more' in the answer where there are more.
     * @return array<mixed> What went.
     */
    public static function delete_simulated_people(int $runid, int $limit = 0): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/user/lib.php');
        require_once($CFG->libdir . '/enrollib.php');

        $userids = array_values(array_unique(array_map('intval', $DB->get_fieldset_select(
            'local_catquizlab_person',
            'moodleuserid',
            'runid = ? AND moodleuserid > 0',
            [$runid]
        ))));
        // With the accounts a new generation of a sitting took the place of (#215).
        $earlier = simulated_account::earlier($runid);
        $userids = array_values(array_unique(array_merge($userids, $earlier)));
        if ($userids === []) {
            return [];
        }
        if ($limit > 0) {
            // The run's own accounts that are still there; those of others are only looked at with the last packet.
            $ours = $DB->get_records_sql(
                'SELECT u.*
                   FROM {user} u
                  WHERE u.deleted = 0 AND ' . $DB->sql_like('u.username', ':ours') . '
                        AND EXISTS (SELECT 1 FROM {local_catquizlab_person} p WHERE p.runid = :runid AND p.moodleuserid = u.id)
               ORDER BY u.id',
                ['ours' => '%' . $DB->sql_like_escape('_r' . $runid . '_') . '%', 'runid' => $runid],
                0,
                $limit + 1
            );
            if (count($ours) <= $limit && $earlier !== [] && count($ours) + count($earlier) > $limit) {
                // Those first: afterwards only the persons' are left, and the last packet takes what remains of them.
                [$insql, $params] = $DB->get_in_or_equal(array_slice($earlier, 0, $limit), SQL_PARAMS_NAMED, 'e');
                $ours = $DB->get_records_select('user', "id {$insql}", $params);
                foreach ($ours as $user) {
                    delete_user($user);
                }

                return ['users' => count($ours), 'more' => 1];
            }
            if (count($ours) > $limit) {
                foreach (array_slice($ours, 0, $limit) as $user) {
                    delete_user($user);
                }

                return ['users' => $limit, 'more' => 1];
            }
        }

        $courseid = (int) $DB->get_field('local_catquizlab_run', 'courseid', ['id' => $runid]);
        $removed = ['enrolments' => 0, 'users' => 0];

        // Read once per chunk, not once per person (0.7.49): the course's enrolment instances, the enrolments and the
        // accounts were each fetched per person, and every person was unenrolled one by one before delete_user(),
        // which unenrols anyway. That saved little — measured, about 3 of some 125 queries a person costs; the rest
        // is delete_user() itself, which is why deleting runs in the background now (task\delete_experiment).
        $instances = $courseid > 0 ? enrol_get_instances($courseid, true) : [];
        foreach (array_chunk($userids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'u');
            $enrolled = $courseid > 0 ? $DB->get_records_sql_menu(
                "SELECT ue.userid, COUNT(1)
                   FROM {user_enrolments} ue
                   JOIN {enrol} e ON e.id = ue.enrolid
                  WHERE e.courseid = :courseid AND ue.userid {$insql}
               GROUP BY ue.userid",
                $params + ['courseid' => $courseid]
            ) : [];
            $users = $DB->get_records_select('user', "id {$insql} AND deleted = 0", $params);

            foreach ($users as $user) {
                // The run number in the username is what this plugin stamps on the
                // accounts it creates, and it names the run being deleted. An
                // account without it belongs to somebody else, and deleting a real
                // user because they happened to be enrolled in an experiment course
                // would be unforgivable.
                $ours = str_contains((string) $user->username, '_r' . $runid . '_');
                $removed['enrolments'] += (int) ($enrolled[$user->id] ?? 0);

                if ($ours) {
                    // Takes the enrolments, role assignments and group memberships with it.
                    delete_user($user);
                    $removed['users']++;
                    continue;
                }

                // Somebody else's account: only out of the experiment course.
                if (!empty($enrolled[$user->id])) {
                    foreach ($instances as $instance) {
                        $plugin = enrol_get_plugin($instance->enrol);
                        if ($plugin) {
                            $plugin->unenrol_user($instance, (int) $user->id);
                        }
                    }
                }
            }
        }

        return array_filter($removed);
    }

    /**
     * A count and what it counts, in the reader's language.
     *
     * Every preview and every result of a reset or a deletion goes through
     * here. The keys come from several places — the run tables, the engine,
     * enrolments, accounts — and they used to be turned into text in six
     * places, each with its own idea of which keys existed: one asked for a
     * string that was not there and failed with a debugging notice, the other
     * five printed the internal key ("3 enginescales") to the person.
     *
     * @param string $label The internal key.
     * @param int $count How many.
     * @return string
     */
    public static function count_label(string $label, int $count): string {
        $manager = get_string_manager();
        $key = 'purge:count' . $label;

        $name = $manager->string_exists($key, 'local_catquizlab')
            ? get_string($key, 'local_catquizlab')
            : $label;

        // Count and name placed by the language, not glued in English order.
        return get_string('purge:countline', 'local_catquizlab', (object) ['count' => $count, 'name' => $name]);
    }

    /**
     * A whole set of counts as one line.
     *
     * @param mixed[] $counts Label => count.
     * @return string
     */
    public static function counts_line(array $counts): string {
        $parts = [];
        foreach ($counts as $label => $count) {
            if ((int) $count !== 0) {
                $parts[] = self::count_label((string) $label, (int) $count);
            }
        }

        return $parts === [] ? '-' : implode(', ', $parts);
    }

    /**
     * The CAT rows of a run whose activity is gone (#161): deleted through the adapter's contract
     * (adaptivequizcatmodel_catquiz attempt_cleanup::delete_for_instance()), never by the lab's own DML on the engine's
     * tables.
     *
     * Only the run's own activity (re-audit 08.12.2026): the adaptive quiz instance persisted when the run was bound to
     * it (local_catquizlab_run.testinstance), never one derived from the CAT attempts of its accounts — a CAT attempt's
     * instance id is the engine's to name, and a crossing id names another activity. Every row the adapter's cleanup of
     * that instance takes is checked before anything goes (orphaned_scope()): the activity's host attempts and their
     * trace, the CAT attempts of the instance and of those host attempts, their person parameters and progress — one
     * row of another account, and nothing is deleted.
     *
     * Blocked, with the reason, not retried (a retry finds the same rows; the operator decides):
     * - instance-not-recorded: CAT rows of the run's accounts name a gone activity, and the run has no persisted
     *   instance, or they name another than its own;
     * - instance-not-exclusive: a row of the cleanup belongs to another account;
     * - adapter-without-instance-cleanup: the adapter has no instance cleanup.
     *
     * The caller holds the instance's lock (delete_engine_objects(), 0.8.0): deep deletion, reset and the cleanup of a run
     * whose activity is gone take the same lock per instance, so that none of them interleaves with another. The engine
     * itself creates no row for an activity that is gone: its attempts start from the activity. The deletion runs in one
     * transaction with the scope read again right before it, and it is undone when a row of another account is in it or
     * a row of the instance is left after it (0.8.0, re-audit 0.7.99: what was checked is what goes).
     *
     * @param int $runid The run.
     * @return array<string, int>
     */
    protected static function delete_orphaned_cat_rows(int $runid): array {
        global $DB;

        $dbman = $DB->get_manager();
        $users = engine_footprint::users($runid);
        if ($users === [] || !$dbman->table_exists('local_catquiz_attempts')) {
            return [];
        }
        $own = (int) $DB->get_field('local_catquizlab_run', 'testinstance', ['id' => $runid]);
        [$usql, $uparams] = $DB->get_in_or_equal($users, SQL_PARAMS_NAMED, 'u');
        [$csql, $cparams] = $DB->get_in_or_equal(engine_footprint::COMPONENTS, SQL_PARAMS_NAMED, 'c');
        // The gone activities the run's accounts have CAT rows of: only its own is its to clean.
        $named = array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT a.instanceid FROM {local_catquiz_attempts} a
              WHERE a.userid {$usql} AND a.component {$csql} AND a.instanceid > 0
                AND NOT EXISTS (SELECT 1 FROM {adaptivequiz} q WHERE q.id = a.instanceid)",
            $uparams + $cparams
        ));
        $others = array_values(array_diff($named, [$own]));
        if ($others !== []) {
            throw new purge_blocked($runid, 'instance-not-recorded', $others);
        }
        if ($own <= 0 || $DB->record_exists('adaptivequiz', ['id' => $own])) {
            return [];
        }
        $scope = self::orphaned_scope($own, $users);
        if ($scope['total'] === 0) {
            return [];
        }
        if ($scope['foreign'] !== []) {
            throw new purge_blocked($runid, 'instance-not-exclusive', [$own]);
        }
        $cleanup = \adaptivequizcatmodel_catquiz\local\attempt_cleanup::class;
        if (!class_exists($cleanup) || !method_exists($cleanup, 'delete_for_instance')) {
            throw new purge_blocked($runid, 'adapter-without-instance-cleanup', [$own]);
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            // Read again inside the transaction, right before the adapter (the instance's lock is held): what was
            // checked is what goes.
            $scope = self::orphaned_scope($own, $users);
            if ($scope['foreign'] !== []) {
                throw new purge_blocked($runid, 'instance-not-exclusive', [$own]);
            }
            if (isset(self::$faults['orphaned'])) {
                (self::$faults['orphaned'])($own);
            }
            $cleanup::delete_for_instance($own);
            // Nothing of the instance left — the adapter's scope is the one orphaned_scope() reads, in every pinned
            // adapter (nachweise 161-adapter-pins) —, or the whole deletion is undone and retried.
            $after = self::orphaned_scope($own, $users);
            if ($after['total'] !== 0) {
                throw new purge_incomplete($runid, ['left' => ['local_catquiz_attempts' => $after['cat']], 'lost' => [],
                    'ok' => false], 'instance ' . $own . ': the cleanup left ' . $after['total'] . ' row(s)');
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        return ['orphanedcat' => count($scope['cat'])];
    }

    /**
     * What attempt_cleanup::delete_for_instance() of an instance takes, as the pinned adapters do it (legacy 4b23376d
     * and v-3.0 bdb34b5b, the same in the previous pins): the activity's host attempts with their trace, the CAT
     * attempts of the instance and of those host attempts, and the person parameters and progress of those CAT
     * attempts. Each row of an account other than the run's is named in foreign, by table.
     *
     * @param int $instanceid The adaptive quiz instance.
     * @param int[] $users The run's accounts.
     * @return array{cat: int[], total: int, foreign: array<string, int>}
     */
    public static function orphaned_scope(int $instanceid, array $users): array {
        global $DB;

        $dbman = $DB->get_manager();
        $mine = array_flip(array_map('intval', $users));
        $foreign = [];
        $count = static function (string $table, array $rows) use ($mine, &$foreign): void {
            foreach ($rows as $userid) {
                if (!isset($mine[(int) $userid])) {
                    $foreign[$table] = ($foreign[$table] ?? 0) + 1;
                }
            }
        };
        $host = $DB->get_records_menu('adaptivequiz_attempt', ['instance' => $instanceid], '', 'id, userid');
        $count('adaptivequiz_attempt', $host);
        [$csql, $cparams] = $DB->get_in_or_equal(engine_footprint::COMPONENTS, SQL_PARAMS_NAMED, 'oc');
        $cat = $DB->get_records_select_menu(
            'local_catquiz_attempts',
            "instanceid = :instanceid AND component {$csql}",
            ['instanceid' => $instanceid] + $cparams,
            '',
            'id, userid'
        );
        foreach (array_chunk(array_keys($host), 500) as $chunk) {
            [$hsql, $hparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'oh');
            $cat += $DB->get_records_select_menu(
                'local_catquiz_attempts',
                "attemptid {$hsql} AND component {$csql}",
                $hparams + $cparams,
                '',
                'id, userid'
            );
            if ($dbman->table_exists('local_catquiz_trace')) {
                $count('local_catquiz_trace', $DB->get_fieldset_select(
                    'local_catquiz_trace',
                    'userid',
                    "adaptiveattemptid {$hsql}",
                    $hparams
                ));
            }
        }
        $count('local_catquiz_attempts', $cat);
        foreach (array_chunk(array_keys($cat), 500) as $chunk) {
            [$asql, $aparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'oa');
            foreach (['local_catquiz_personparams', 'local_catquiz_progress'] as $table) {
                if ($dbman->table_exists($table)) {
                    $count($table, $DB->get_fieldset_select($table, 'userid', "attemptid {$asql}", $aparams));
                }
            }
        }

        return ['cat' => array_map('intval', array_keys($cat)), 'total' => count($host) + count($cat), 'foreign' => $foreign];
    }

    /**
     * The engine-side objects a run created: its activity and its questions.
     *
     * Public because a reset needs exactly this too. A reset that clears the lab
     * rows and leaves the engine objects behind loses the mapping that said
     * which objects belonged to which run — and an engine object nobody owns is
     * not a leftover, it is a scale a later selection can still find.
     *
     * Only what this run made, and only when asked. The scales and their items
     * can be shared with other runs of the same experiment, so they are removed
     * through the lab's own record of what it created rather than by walking
     * the engine's tables.
     *
     * @param int $runid The run.
     * @return array<string, int>
     */
    public static function delete_engine_objects(int $runid): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/course/lib.php');

        $removed = [];
        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);

        // The adaptive quiz. Deleting it takes its attempts and question usages
        // with it, which is what makes this the deep option.
        if ($run && (int) $run->testcmid > 0) {
            $cm = get_coursemodule_from_id('adaptivequiz', (int) $run->testcmid, 0, false, IGNORE_MISSING);
            // One lock per adaptive quiz instance for every deletion of the lab that reaches it — deep deletion, reset,
            // the cleanup of a run whose activity is gone (0.8.0, #161 AK3, re-audit 0.7.99): none of them reads the
            // activity's rows while another deletes them. Taken from the activity, or from the instance the run was bound
            // to (run_registry::bind_activity()) when the activity is gone.
            $instance = $cm ? (int) $cm->instance : (int) ($run->testinstance ?? 0);
            $lock = null;
            if ($instance > 0) {
                $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_purge')->get_lock('instance' . $instance, 30);
                if (!$lock) {
                    throw new purge_incomplete($runid, ['left' => ['course_modules' => $cm ? [(int) $cm->id] : []],
                        'lost' => [], 'ok' => false], 'instance ' . $instance . ' is being cleaned by another deletion');
                }
            }
            try {
                if ($cm) {
                    // The question usages of the activity's attempts: the run's own, read before the activity goes.
                    $usages = array_values(array_filter(array_map('intval', $DB->get_fieldset_select(
                        'adaptivequiz_attempt',
                        'uniqueid',
                        'instance = ?',
                        [(int) $cm->instance]
                    ))));
                    try {
                        if (isset(self::$faults['activity'])) {
                            (self::$faults['activity'])($cm);
                        } else {
                            core_compat::delete_module((int) $cm->id);
                        }
                        $removed['activity'] = 1;
                        // Moodle's question engine deletes a usage on MySQL and MariaDB only together with its question
                        // attempts (question_engine_data_mapper::delete_usage_records_for_mysql(), an inner join): the
                        // usage of an attempt that never got its first question stays. These are the run's own, of its
                        // activity's attempts, and empty; they go here (#161, seen on the MariaDB mirror).
                        $empty = [];
                        foreach (array_chunk($usages, 500) as $chunk) {
                            [$usql, $uparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'qu');
                            $empty = array_merge($empty, $DB->get_fieldset_select(
                                'question_usages',
                                'id',
                                "id {$usql} AND NOT EXISTS (SELECT 1 FROM {question_attempts} qa WHERE qa.questionusageid = "
                                . "{question_usages}.id)",
                                $uparams
                            ));
                        }
                        if ($empty !== []) {
                            $DB->delete_records_list('question_usages', 'id', array_map('intval', $empty));
                            $removed['usages'] = count($empty);
                        }
                    } catch (\Throwable $e) {
                        // Nothing else goes (#161 AK2): the questions, scales and lab rows are what leads to the activity's
                        // attempts and to whatever its deletion left. Deleting them anyway counted an "adaptive quiz that
                        // could not be deleted" and reported the rest deleted. The run stays as it is; a retry starts over.
                        throw new purge_incomplete($runid, ['left' => ['course_modules' => [(int) $cm->id]], 'lost' => [],
                        'ok' => false], $e->getMessage());
                    }
                } else {
                    // The activity is gone already, its CAT rows are not (#161, CLARA 05.12.2026: five experiments "being
                    // deleted" for days). The host's delete callback never ran for them, and every retry ended in the same
                    // check. They go through the adapter's own contract, only where they are this run's beyond doubt.
                    $removed += self::delete_orphaned_cat_rows($runid);
                }
            } finally {
                if ($lock) {
                    $lock->release();
                }
            }
        }

        // Engine items and their parameters, for the scales this run owns.
        $dbman = $DB->get_manager();
        $map = $DB->get_records('local_catquizlab_scalemap', ['runid' => $runid], '', 'id, catscaleid, contextid');
        $scaleids = array_values(array_unique(array_filter(array_map(static fn($m): int => (int) $m->catscaleid, $map))));
        $contextids = array_values(array_unique(array_filter(array_map(static fn($m): int => (int) $m->contextid, $map))));
        if ($scaleids !== [] && $dbman->table_exists('local_catquiz_items')) {
            [$insql, $params] = $DB->get_in_or_equal($scaleids, SQL_PARAMS_NAMED, 'sc');
            // The items' parameters first (#161): deleting only the items left every parameter row behind, pointing at
            // an item that no longer existed.
            $items = engine_footprint::ids_in('local_catquiz_items', 'catscaleid', $scaleids);
            if ($items !== [] && $dbman->table_exists('local_catquiz_itemparams')) {
                foreach (array_chunk($items, 500) as $chunk) {
                    [$itemsql, $itemparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'it');
                    $removed['itemparams'] = ($removed['itemparams'] ?? 0)
                        + $DB->count_records_select('local_catquiz_itemparams', 'itemid ' . $itemsql, $itemparams);
                    $DB->delete_records_select('local_catquiz_itemparams', 'itemid ' . $itemsql, $itemparams);
                }
            }
            $removed['engineitems'] = $DB->count_records_select('local_catquiz_items', 'catscaleid ' . $insql, $params);
            $DB->delete_records_select('local_catquiz_items', 'catscaleid ' . $insql, $params);

            if ($dbman->table_exists('local_catquiz_catscales')) {
                $DB->delete_records_select('local_catquiz_catscales', 'id ' . $insql, $params);
                $removed['enginescales'] = count($scaleids);
            }
        }

        // The questions this run generated, through the lab's own item record — after the engine's items and their
        // parameters (#161): deleting a question makes the engine drop its item and leave the item's parameters.
        if ($DB->get_manager()->table_exists('local_catquizlab_item')) {
            $questionids = $DB->get_fieldset_select('local_catquizlab_item', 'questionid', 'runid = ?', [$runid]);
            // And those a failed materialisation created without recording an item (#186 AK02): left, a setup after the
            // reset found the run's ID numbers taken and the category held the pool's first half twice.
            $questionids = array_merge(array_map('intval', $questionids), materialiser::unrecorded_questions($runid));
            $removed['questions'] = self::delete_questions(array_values(array_unique(array_filter($questionids))));
        }

        // The abilities the engine still holds for the run's own simulated accounts (#161): the activity's deletion
        // takes those of its attempts; any others of these accounts are the lab's alone. Found by account, never by an
        // attempt number.
        $users = engine_footprint::users($runid);
        if ($users !== [] && $dbman->table_exists('local_catquiz_personparams')) {
            $ids = engine_footprint::ids_in('local_catquiz_personparams', 'userid', $users);
            foreach (array_chunk($ids, 500) as $chunk) {
                $DB->delete_records_list('local_catquiz_personparams', 'id', $chunk);
            }
            if ($ids !== []) {
                $removed['abilities'] = count($ids);
            }
        }

        // The run's engine contexts, once no scale is left in them (#161): a reset or a deep deletion left them.
        if ($contextids !== [] && $dbman->table_exists('local_catquiz_catcontext')) {
            foreach ($contextids as $contextid) {
                if (
                    !$DB->record_exists('local_catquiz_catscales', ['contextid' => $contextid])
                        && $DB->record_exists('local_catquiz_catcontext', ['id' => $contextid])
                ) {
                    $DB->delete_records('local_catquiz_catcontext', ['id' => $contextid]);
                    $removed['contexts'] = ($removed['contexts'] ?? 0) + 1;
                }
            }
        }

        return $removed;
    }

    /**
     * Delete generated questions.
     *
     * @param int[] $questionids The questions.
     * @return int How many went.
     */
    protected static function delete_questions(array $questionids): int {
        global $CFG;
        require_once($CFG->libdir . '/questionlib.php');

        $deleted = 0;
        foreach (array_unique($questionids) as $questionid) {
            try {
                question_delete_question($questionid);
                $deleted++;
            } catch (\Throwable $e) {
                // A question still referenced by an attempt refuses to go.
                // Counting only what actually went keeps the tally honest.
                continue;
            }
        }

        return $deleted;
    }

    /**
     * This plugin's queued tasks for one run.
     *
     * @param int $runid The run.
     * @return int How many were removed.
     */
    protected static function delete_tasks_for_run(int $runid): int {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal(task_overview::ADHOC, SQL_PARAMS_NAMED, 'cls');

        $removed = 0;
        foreach ($DB->get_records_select('task_adhoc', 'classname ' . $insql, $params) as $row) {
            $data = json_decode((string) $row->customdata, true) ?: [];
            if ((int) ($data['runid'] ?? 0) === $runid) {
                $DB->delete_records('task_adhoc', ['id' => $row->id]);
                $removed++;
            }
        }
        // Its mass work and its place among those that wait for capacity (#218, #219): not counted, nobody made them.
        $DB->delete_records('local_catquizlab_chain', ['runid' => $runid]);
        $DB->delete_records('local_catquizlab_budget', ['runid' => $runid, 'state' => 'waiting']);

        return $removed;
    }
}
