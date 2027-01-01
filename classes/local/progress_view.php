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
 * Step 3: what is happening, why, or why it is not.
 *
 * The parts of an answer existed and were spread across four pages: runs on
 * one, tasks and workers on another, the queue on a third, recovery actions on
 * a fourth. Answering "why is nothing moving" meant visiting all of them and
 * holding the pieces in your head, which is the work this view does instead.
 *
 * Five sections, ordered by what blocks what:
 *
 *   1. Runs and provisioning — what should be happening
 *   2. Tasks and pipeline    — what carries it
 *   3. Workers               — who does it
 *   4. Queue                 — what is waiting
 *   5. Recovery              — what to do when it is stuck
 *
 * Every row uses the state–reason–action contract, so a run, a worker and the
 * queue all say their piece the same way.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class progress_view {
    /**
     * The database readiness for an experiment someone may start or continue now, as HTML, or null (#182 AK06): the facts
     * as kept (db_readiness::facts() without a forced refresh: read again only after their time to live), for its plan;
     * only for a person who may start it.
     *
     * @param int $experimentid The experiment.
     * @param mixed[]|null $status Its status snapshot.
     * @return string|null
     */
    protected static function readiness_before_start(int $experimentid, ?array $status): ?string {
        if ($experimentid <= 0 || $status === null || !has_capability('local/catquizlab:execute', \context_system::instance())) {
            return null;
        }
        $kind = (string) ($status['next']['kind'] ?? '');
        if (!in_array($kind, ['start', 'continue', 'resume'], true)) {
            return null;
        }
        $facts = db_readiness::facts(false);
        $plan = db_readiness::plan($experimentid);

        return \local_catquizlab\output\db_readiness_view::render(
            $facts,
            db_readiness::evaluate($facts, $plan, db_readiness::need($plan, 0, $facts))
        );
    }

    /**
     * Everything step 3 shows.
     *
     * @param int $experimentid Restrict to one experiment, or 0 for all.
     * @return array<mixed>
     */
    public static function context(int $experimentid = 0): array {
        global $DB;

        // One snapshot for the whole page, the same the header shows (#128).
        $status = experiment_status::snapshot($experimentid);

        $component = 'local_catquizlab';

        // Every worker, not only the live ones, with what the operations view
        // needs to answer "what happened to the one that was running this":
        // its slot, what it is playing, when it last reported, how much it has
        // done, how long it has been at it, and why it stopped.
        $workers = [];
        $recent = worker_registry::recent();
        // The runs the workers are playing, in one query each for sittings and labels (#150 AK5).
        // Only a live worker plays: a stopped one may still carry the sitting it last held (#124, before 0.7.69).
        $holds = static fn(\stdClass $w): int => in_array((int) $w->status, [worker_registry::STATUS_STARTING,
            worker_registry::STATUS_RUNNING], true) ? (int) $w->currentattempt : 0;
        $playing = array_filter(array_map($holds, $recent));
        $playingruns = $playing === [] ? [] : $DB->get_records_list('local_catquizlab_attempt', 'id', $playing, '', 'id, runid');
        $workerlabels = run_labels::for_runs(array_map(static fn(\stdClass $a): int => (int) $a->runid, $playingruns));
        foreach ($recent as $worker) {
            $state = (int) $worker->status;
            $stale = $state === worker_registry::STATUS_RUNNING
                && (int) $worker->heartbeat < time() - worker_registry::HEARTBEAT_TIMEOUT;
            // Up, but not yet claiming: its staggered start is still ahead (#120).
            $waiting = worker_registry::waits_for($worker) > 0;

            $workers[] = [
                // The tail of its log is read when it is opened (#199 AK03): a file a worker, for a closed line.
                'id'         => (int) $worker->id,
                'workerid'   => $worker->workerid,
                // Straight into the log, filtered to this worker (#90).
                'logurl'     => (new \moodle_url('/local/catquizlab/logs.php', [
                    'workerid' => $worker->workerid, 'hours' => 24,
                ]))->out(false),
                'status'     => status_report::worker($worker),
                'slot'       => (int) $worker->slot,
                'statename'  => $stale
                    ? get_string('worker:statestale', 'local_catquizlab')
                    : ($waiting
                        ? get_string('worker:statewaiting', 'local_catquizlab')
                        // Asked to finish its sitting and stop: draining (#124).
                        : ((int) $worker->stoprequested > 0 && in_array($state, [worker_registry::STATUS_STARTING,
                            worker_registry::STATUS_RUNNING], true)
                            ? get_string('worker:statedraining', 'local_catquizlab')
                            : worker_registry::status_label($state))),
                'waiting'    => $waiting,
                'stale'      => $stale,
                'attemptid'  => $holds($worker),
                'runid'      => (int) ($playingruns[$holds($worker)]->runid ?? 0),
                'runlabel'   => $workerlabels[(int) ($playingruns[$holds($worker)]->runid ?? 0)] ?? null,
                'jobsdone'   => (int) $worker->jobsdone,
                'heartbeat'  => (int) $worker->heartbeat > 0 ? userdate((int) $worker->heartbeat) : '-',
                'heartbeatago' => (int) $worker->heartbeat > 0
                    ? duration::ago((int) $worker->heartbeat)
                    : '-',
                // Since this process took its slot (#124); the row's age is the
                // identity's, which a restart reuses.
                'uptime'     => duration::human(max(0, (int) $worker->timemodified
                    - ((int) ($worker->timestarted ?? 0) ?: (int) $worker->timecreated))),
                'lasterror'  => (string) ($worker->lasterror ?? ''),
                'haserror'   => trim((string) ($worker->lasterror ?? '')) !== '',
            ];
        }

        // The queue of the experiment in view, not of the installation. The
        // page used to show A's progress over B's blocked sittings.
        $breakdown = attempt_scheduler::queue_breakdown($experimentid);

        // Runs owning more than one scale tree. A data defect rather than a
        // state, so it is shown where somebody is already asking why nothing
        // works, with the count that makes it concrete.
        $ambiguous = [];
        $affectedruns = scale_inventory::affected_runs();
        // Runs of any experiment: each with its experiment and strategy, read for all of them at once (#150 AK2).
        $ambiguouslabels = run_labels::for_runs(array_column($affectedruns, 'runid'));
        foreach ($affectedruns as $affected) {
            $affected['url'] = (new \moodle_url('/local/catquizlab/runs.php', [
                'runid' => $affected['runid'],
            ]))->out(false);
            $affected['runlabel'] = $ambiguouslabels[(int) $affected['runid']] ?? null;
            $ambiguous[] = $affected;
        }

        // Its own capability: the recording holds what every operator did, with
        // parameters, and running experiments is not a reason to read that.
        $candebug = has_capability('local/catquizlab:debug', \context_system::instance());
        $debug = ($candebug && debug_trace::enabled()) ? debug_trace::entries([], 60) : [];
        // The recording holds entries of every experiment: each run with its experiment and strategy, in one query
        // for all of them (#150 AK2). A run deleted since keeps its number.
        $debuglabels = run_labels::for_runs(array_column($debug, 'runid'));
        foreach ($debug as $i => $row) {
            $debug[$i]['runlabel'] = $debuglabels[(int) $row['runid']] ?? null;
        }

        // The population, as the results report it (#117): the same numbers.
        $population = $experimentid > 0 ? population_plan::describe($experimentid) : null;

        // Null when nothing is wrong, which keeps it out of a normal day's way.
        $advice = recovery_advisor::advise($experimentid);
        $canoperateglobal = has_capability('local/catquizlab:operateglobal', \context_system::instance());

        return [
            // All experiments at once (#158): the population, each experiment, each run.
            'overview'    => $experimentid === 0
                ? experiment_levels::add(progress_overview::build(optional_param('xpage', 0, PARAM_INT))) : null,
            'population'  => $population,
            'runner'      => $status !== null
                ? [
                    // The label of the one status (#128).
                    'label'      => $status['label'],
                ] + $status['runner'] + [
                    // The database's readiness before a start or a Continue (#182 AK06, re-audit 03.12.2026 §3.12): the
                    // facts as kept (read again only once their time to live ran out), folded; the Continue's page and the
                    // resume's can read again on request.
                    'dbreadiness' => self::readiness_before_start($experimentid, $status),
                    'experimentid' => $experimentid,
                    // What can be done with it, at it; the next step itself is the status bar's above.
                    'actionshtml' => object_actions::render(object_actions::experiment(
                        $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid], 'id, name', MUST_EXIST),
                        $status['runner'],
                        $status['next'],
                        remeasure::candidates($experimentid),
                        (int) $status['progress']['done'],
                        true
                    )),
                    'hint' => !empty($status['runner']['cancontinue']) ? get_string('runner:continuehint', $component)
                        : (!empty($status['runner']['canresume']) ? get_string('runner:resumehint', $component) : ''),
                    'queued'       => execution_queue::state_of($experimentid) === execution_queue::WAITING,
                ]
                : null,
            // The same snapshot the poll serves, so the first paint and every
            // update after it come from one place.
            // With the experiment's own status label (#128): the header, this
            // card and the run summary say the same word.
            'progress'    => $status !== null
                ? ['label' => $status['label'], 'reason' => $status['reason']] + run_levels::add([$status['progress']])[0]
                : null,
            'recovery'    => $advice === null ? null : $advice + ['diagnosisurl' => \local_catquizlab\output\diagnosis_page::url(
                $experimentid > 0 ? repair_plan::EXPERIMENT : repair_plan::SITE,
                $experimentid
            )->out(false)],
            'operationsopen' => optional_param('operation', 0, PARAM_BOOL),
            'setupurl' => (new \moodle_url('/local/catquizlab/index.php', ['tab' => 'setup']))->out(false),
            'adminurl' => has_capability('moodle/site:config', \context_system::instance())
                ? (new \moodle_url('/admin/settings.php', ['section' => 'local_catquizlab']))->out(false) : '',
            'execqueue'   => ['hasany' => execution_queue::entries() !== [], 'rows' => execution_queue::entries()],
            'debug'       => [
                'enabled' => $candebug && debug_trace::enabled(),
                'retention' => get_string('debug:retention', 'local_catquizlab', (object) [
                    'entries' => debug_trace::KEEP,
                    'days'    => debug_trace::KEEP_SECONDS / DAYSECS,
                ]),
                'hasany'  => $debug !== [],
                'rows'    => $debug,
            ],
            'ambiguous'   => ['hasany' => $ambiguous !== [], 'rows' => $ambiguous],
            'tasks'       => task_overview::state(),
            'workers'     => ['hasany' => $workers !== [], 'rows' => $workers, 'count' => count($workers)],
            // Configured, in force, live, starting, waiting, draining, free (#124).
            'capacity'    => worker_capacity::snapshot(),
            // How starts and retries are spread, and when the waiting retries are due (#120).
            'loadspreading' => worker_launcher::load_spreading(),
            'retrywindow' => worker_launcher::retry_window_message($experimentid),
            // Named so the live updater knows where to write; the other cards
            // on this page are per-row and are refreshed by a reload when the
            // rows change.
            // The same counts the list below the card shows, taken once.
            'queuestatus' => status_report::queue($breakdown) + ['region' => 'catquizlab-queue'],
            'queue'       => $breakdown + [
                // Shown individually because each needs a different response,
                // and one "queued" number conflated all four.
                'hasblocked' => $breakdown['blocked'] > 0,
                'hasnotdue'  => $breakdown['notdue'] > 0,
                'haspaused'  => $breakdown['paused'] > 0,
                // Waiting for their experiment's turn in the execution line, not for a worker (#163).
                'haswaitingturn' => $breakdown['waitingturn'] > 0,
            ],
            'pipelinestatus' => status_report::pipeline() + ['region' => 'catquizlab-pipeline'],
            'formurl'     => (new \moodle_url('/local/catquizlab/operations.php'))->out(false),
            // Where an action's message is shown: here, not on the setup tab.
            'returnurl'   => self::return_url(),
            'sesskey'     => sesskey(),
            'experimentid' => $experimentid,
            'canexecute'  => has_capability('local/catquizlab:execute', \context_system::instance()),
            // The global stop and the maintenance that is allowed only under it (#194): the global capability's.
            'canoperateglobal' => $canoperateglobal,
            'maintenanceallowed' => $canoperateglobal && global_control::maintenance_allowed() === '',
        ];
    }

    /**
     * This page as a local URL, for an action to come back to.
     *
     * @return string
     */
    protected static function return_url(): string {
        global $PAGE;

        try {
            return $PAGE->has_set_url() ? $PAGE->url->out_as_local_url(false) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }
}
