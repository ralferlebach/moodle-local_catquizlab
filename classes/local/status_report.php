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
 * One shape for every stateful thing this plugin shows: state, why, what next.
 *
 * The pieces were all there and each said its piece differently. A run showed a
 * status word, the queue a number, a worker a count, a task a class name — and
 * the reader had to hold four vocabularies at once to work out whether anything
 * was wrong. "Scheduled", "1 worker", "150 waiting", "0%": every one accurate
 * and none of them actionable.
 *
 * The contract here is deliberately narrow, because a contract that allows
 * exceptions is a style guide:
 *
 *   state   — what it is, in words that mean something without the schema
 *   reason  — the evidence: which task, which attempt, since when, how many
 *   action  — the one thing to do about it, or nothing
 *
 * A component with nothing to do about it has no action, and that is a positive
 * statement rather than a gap: buttons that appear on healthy things teach
 * people to press buttons.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class status_report {
    /** @var string Working as intended. */
    public const GOOD = 'good';

    /** @var string Usable, but something needs attention. */
    public const WATCH = 'watch';

    /** @var string Stopped, or about to be. */
    public const BAD = 'bad';

    /**
     * How many of this run's attempts a worker is holding right now.
     *
     * @param int $runid The run.
     * @return int
     */
    protected static function attempts_in_flight(int $runid): int {
        global $DB;

        return (int) $DB->count_records_select(
            'local_catquizlab_attempt',
            'runid = :runid AND status = :running AND leaseexpires > :now',
            [
                'runid'   => $runid,
                'running' => attempt_scheduler::STATUS_RUNNING,
                'now'     => time(),
            ]
        );
    }

    /**
     * The card of a run the circuit breaker holds: its cause, the way to its log, and the way on (#133, #131).
     *
     * @param \stdClass $run The run.
     * @return array<mixed>
     */
    protected static function held_card(\stdClass $run): array {
        $component = 'local_catquizlab';
        $causes = circuit_breaker::causes((int) $run->id);
        $top = $causes[0] ?? ['reason' => run_lifecycle::pause_reason((int) $run->id), 'count' => 0];

        return self::card(
            self::BAD,
            get_string('circuit:autopaused', $component),
            get_string('circuit:cause', $component, (object) [
                'reason' => $top['reason'],
                'count'  => $top['count'],
            ]),
            [
                // Read first. "Clear the errors and continue" beside it
                // would be the easier button, and pressing it without
                // looking produces the same ten failures again.
                'label'     => get_string('circuit:showdetail', $component),
                // The run's warnings and errors, over its whole life (#131).
                'url'       => (new \moodle_url('/local/catquizlab/logs.php', [
                    'runid' => (int) $run->id, 'severity' => log_view::WARNING, 'hours' => 0,
                ]))->out(false),
                'secondary' => [
                    'label'   => get_string('circuit:resetcontinue', $component),
                    'url'     => (new \moodle_url('/local/catquizlab/runs.php'))->out(false),
                    'command' => 'resetcircuit',
                    'runid'   => (int) $run->id,
                    'sesskey' => sesskey(),
                ],
            ]
        );
    }

    /**
     * The state of one run, with what it is waiting for.
     *
     * A page with many runs passes each run's figures from one run_figures::read() and the worker summary once:
     * the card then asks the database nothing per run for them (#160 AK12, #158 AK6).
     *
     * @param int|\stdClass $run The run or its id.
     * @param mixed[]|null $figures Its entry of run_figures::read(), or null to count here.
     * @param mixed[]|null $fleet worker_registry::summary(), or null to read it here.
     * @param mixed[]|null $breakdown attempt_scheduler::queue_breakdown() of the site, or null to read it here.
     * @return array<mixed>
     */
    public static function run($run, ?array $figures = null, ?array $fleet = null, ?array $breakdown = null): array {
        global $DB;

        $component = 'local_catquizlab';
        $run = is_object($run) ? $run : $DB->get_record('local_catquizlab_run', ['id' => $run]);
        if (!$run) {
            return self::card(self::BAD, get_string('report:runmissing', $component), '', null);
        }

        $runid = (int) $run->id;
        $status = (int) $run->status;
        $counts = $figures !== null
            ? ['total' => (int) $figures['total'], 'open' => (int) $figures['open'],
                'collected' => (int) $figures['collected'], 'failed' => (int) $figures['failed'],
                'cancelled' => (int) ($figures['cancelled'] ?? 0), 'held' => (int) ($figures['heldsittings'] ?? 0)]
            : run_lifecycle::attempt_counts($runid);

        if ($status === registry::STATUS_SCHEDULED) {
            // The word "scheduled" says nothing about whether anything is happening.
            // useful facts are which task it waits for and whether that task is
            // being run at all.
            $task = self::pending_task_for($runid, '\local_catquizlab\task\orchestrate_run');
            $cron = task_overview::cron_state();

            return self::card(
                $cron['ok'] && $task !== null ? self::WATCH : self::BAD,
                get_string('report:provisionpending', $component),
                $task !== null
                    ? get_string('report:waitingfortask', $component, (object) [
                        'task' => get_string('task:orchestraterun', $component),
                        'due'  => $task['due'],
                    ]) . ($task['failed'] ? ' ' . self::last_setup_failure($runid) : '') . ' ' . $cron['detail']
                    : get_string('report:notaskqueued', $component) . ' ' . $cron['detail'],
                [
                    'label'   => get_string('action:provision', $component),
                    'url'     => (new \moodle_url('/local/catquizlab/runs.php'))->out(false),
                    'command' => 'provision',
                    'runid'   => $runid,
                    'sesskey' => sesskey(),
                ]
            );
        }

        if ($status === registry::STATUS_FAILED) {
            // Held by the breaker rather than simply broken: the difference
            // matters, because one of them has sittings waiting behind it and a
            // specific thing to fix.
            $streak = circuit_breaker::failure_streak((int) $run->id);

            if ($streak['count'] >= circuit_breaker::THRESHOLD) {
                return self::held_card($run);
            }

            $failure = run_lifecycle::failure_details($runid);

            return self::card(
                self::BAD,
                get_string('report:runfailed', $component),
                $failure['reason'] !== '' ? $failure['reason'] : get_string('report:noreason', $component),
                [
                    'label'   => get_string('action:recheck', $component),
                    'url'     => (new \moodle_url('/local/catquizlab/runs.php'))->out(false),
                    'command' => 'recheck',
                    'runid'   => $runid,
                    'sesskey' => sesskey(),
                ]
            );
        }

        // Paused by the breaker since 0.7.38 (#133): the run keeps its status,
        // and its card said "waiting for a worker" — with no way to the cause.
        if (in_array($status, [registry::STATUS_READY, registry::STATUS_RUNNING], true) && circuit_breaker::is_held($run)) {
            return self::held_card($run);
        }

        if ($status === registry::STATUS_READY || $status === registry::STATUS_RUNNING) {
            $breakdown = $breakdown ?? attempt_scheduler::queue_breakdown();
            $workers = $fleet ?? worker_registry::summary();

            // Its experiment does not hold the execution line (#163): nothing new is handed out to this run until it
            // does, whatever its status says. What it still has in play finishes.
            $holder = (int) ($breakdown['holder'] ?? execution_queue::holder());
            if ((int) $run->experimentid !== $holder && $counts['open'] > 0) {
                $inflight = $figures !== null ? (int) $figures['inflight'] : self::attempts_in_flight($runid);

                // From what the page read once for every card: no query per run (#160 AK12). The experiment's own
                // status says its place in the line.
                return self::card(
                    self::WATCH,
                    get_string($inflight > 0 ? 'report:runwindingdown' : 'report:runwaitingturn', $component),
                    get_string($holder > 0 ? 'report:runturnwhy' : 'report:runturnnext', $component, $holder)
                        . ' ' . self::progress_line($counts, $component),
                    null
                );
            }

            // Ready with work and nobody to do it is the state that never
            // resolves itself, and it reads as "running" without this.
            if ($counts['open'] > 0 && $workers['live'] === 0 && $breakdown['claimable'] > 0) {
                return self::card(
                    self::BAD,
                    get_string('report:waitingforworker', $component),
                    get_string('report:openattempts', $component, $counts['open']),
                    [
                        'label' => get_string('ops:startworkers', $component),
                        // The action itself, not a link to the setup tab: clicking it
                        // used to open a page and start nothing. Posted (#149): its session key never in a URL.
                        'url'   => (new \moodle_url('/local/catquizlab/operations.php'))->out(false),
                        'command' => 'startworkers',
                        'sesskey' => sesskey(),
                    ]
                );
            }

            // Simulation running means this run's attempts are being played,
            // not that a worker exists somewhere. The two were read as the same
            // thing, so a run could show "running, 0%" beside "250 claimable, 0
            // in progress" — which cannot both be true, and the one a person
            // acts on is the second.
            $inflight = $figures !== null ? (int) $figures['inflight'] : self::attempts_in_flight((int) $run->id);

            if ($inflight > 0) {
                return self::card(
                    self::GOOD,
                    get_string('report:runrunning', $component),
                    self::progress_line($counts, $component),
                    null
                );
            }

            // A worker that has just rotated out leaves a moment with nothing
            // in flight. That is planned replacement, not a stall, and calling
            // it "waiting for a worker" would have somebody investigating a
            // resource setting working exactly as configured.
            $fleet = $fleet ?? worker_registry::summary();
            $rotating = $fleet['starting'] > 0;

            // Up, and waiting for their turn (#120): nothing is in flight yet,
            // by design. "Waiting" alone would read as a stall.
            if ($fleet['waiting'] > 0) {
                return self::card(
                    self::GOOD,
                    get_string('report:runstaggered', $component),
                    get_string('report:runstaggeredwhy', $component, (object) [
                        'n'    => $fleet['waiting'],
                        'last' => worker_launcher::clock(worker_registry::last_planned_start()),
                    ]) . ' ' . self::progress_line($counts, $component),
                    null
                );
            }

            if ($rotating) {
                return self::card(
                    self::GOOD,
                    get_string('report:runrotating', $component),
                    self::progress_line($counts, $component),
                    null
                );
            }

            // Nothing queued and nothing in play, some on hold or failed for good (R2, #181 DoD03, CLARA rows 120/121):
            // no worker will pick anything up — a decision is what it waits for, or there is nothing left to play.
            if ($counts['open'] === 0 && ($counts['held'] ?? 0) > 0) {
                return self::card(
                    self::WATCH,
                    get_string('report:rundecision', $component),
                    self::progress_line($counts, $component),
                    null
                );
            }
            if ($counts['open'] === 0 && (int) $counts['failed'] > 0) {
                return self::card(
                    self::WATCH,
                    get_string('report:runnothingleft', $component),
                    self::progress_line($counts, $component),
                    null
                );
            }

            // Prepared, nothing being played: true whether the workers are busy
            // elsewhere, still starting, or about to pick this up. Saying so is
            // more use than claiming progress that is not happening.
            return self::card(
                $counts['open'] > 0 ? self::WATCH : self::GOOD,
                get_string('report:runwaiting', $component),
                self::progress_line($counts, $component),
                null
            );
        }

        if ($status === registry::STATUS_FINISHED) {
            // Finished with sittings that gave up is not the same as finished:
            // the run holds fewer observations than it was designed for, and
            // the only way back to the planned number is another try.
            return self::card(
                // Complete by the one rule, not merely finished (#98).
                ($figures !== null ? $counts['total'] > 0 && $counts['collected'] === $counts['total']
                    && $counts['failed'] === 0 && $counts['open'] === 0 : run_lifecycle::is_complete($runid))
                    ? self::GOOD : self::WATCH,
                get_string('report:runfinished', $component),
                self::progress_line($counts, $component),
                (int) ($counts['failed'] ?? 0) > 0 ? [
                    'label'   => get_string('action:requeuefailed', $component, $counts['failed']),
                    'command' => 'requeuefailed',
                ] : null
            );
        }

        return self::card(
            self::WATCH,
            run_registry::status_label($status),
            self::progress_line($counts, $component),
            null
        );
    }

    /**
     * The state of one worker, with what it is playing.
     *
     * @param \stdClass $worker The registry row.
     * @return array<mixed>
     */
    public static function worker(\stdClass $worker): array {
        global $DB;

        $component = 'local_catquizlab';
        $ago = time() - (int) $worker->heartbeat;
        $attemptid = (int) ($worker->currentattempt ?? 0);

        // Stopped or crashed: it plays nothing and waits for nothing, whatever an old row still says it held (#124:
        // six crashed workers on CLARA read as "working" on a sitting nobody played).
        $state = (int) ($worker->status ?? worker_registry::STATUS_RUNNING);
        if (!in_array($state, [worker_registry::STATUS_STARTING, worker_registry::STATUS_RUNNING], true)) {
            return self::card(
                $state === worker_registry::STATUS_CRASHED ? self::WATCH : self::GOOD,
                worker_registry::status_label($state),
                (string) ($worker->lasterror ?? ''),
                null
            );
        }

        if ($attemptid > 0) {
            $runid = (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $attemptid]);

            return self::card(
                self::GOOD,
                get_string('report:workerworking', $component),
                get_string('report:workeron', $component, (object) [
                    'attempt'   => $attemptid,
                    'run'       => $runid,
                    'heartbeat' => duration::human($ago),
                ]),
                null
            );
        }

        // Up, and waiting for its turn (#120): not idle, and not stuck — say
        // when it begins, and why it does not begin now.
        $waits = worker_registry::waits_for($worker);
        if ($waits > 0) {
            return self::card(
                self::GOOD,
                get_string('report:workerwaiting', $component),
                get_string('report:workerwaitingwhy', $component, (object) [
                    'time'    => worker_launcher::clock((int) $worker->startsat),
                    'seconds' => $waits,
                    'stagger' => worker_launcher::start_stagger(),
                ]),
                null
            );
        }

        // Idle is not a problem, but "idle" alone invites the question this
        // answers: there is nothing for it to pick up.
        $claimable = attempt_scheduler::queue_breakdown()['claimable'];

        return self::card(
            self::GOOD,
            get_string('report:workeridle', $component),
            $claimable === 0
                ? get_string('report:noclaimable', $component)
                : get_string('report:claimablewaiting', $component, $claimable),
            null
        );
    }

    /**
     * The state of the attempt queue.
     *
     * @param mixed[]|null $breakdown The queue counts, when the caller has
     *      already taken them. A page that draws this card beside the same
     *      numbers used to count twice, a fraction of a second apart, and on a
     *      moving queue the two disagreed: "7074 claimable" in the headline
     *      and "7134" three lines below it, with two different numbers for the
     *      sittings waiting out a retry delay.
     * @return array<mixed>
     */
    public static function queue(?array $breakdown = null): array {
        $component = 'local_catquizlab';
        $breakdown = $breakdown ?? attempt_scheduler::queue_breakdown();

        if ($breakdown['queued'] === 0 && $breakdown['running'] === 0) {
            return self::card(self::GOOD, get_string('report:queueempty', $component), '', null);
        }

        // The reported case: 150 waiting, none of them claimable. One number
        // said "waiting", which is true and reads as "a worker will get to it".
        if ($breakdown['claimable'] === 0 && $breakdown['blocked'] > 0) {
            return self::card(
                self::BAD,
                get_string('report:queueblocked', $component, $breakdown['blocked']),
                get_string('report:queueblockedwhy', $component),
                [
                    'label' => get_string('situation:openfailed', $component),
                    'url'   => (new \moodle_url('/local/catquizlab/runs.php', [
                        'status' => registry::STATUS_FAILED,
                    ]))->out(false),
                ]
            );
        }

        return self::card(
            $breakdown['claimable'] > 0 && worker_registry::summary()['live'] === 0
                ? self::BAD
                : self::GOOD,
            get_string('report:queuestate', $component, (object) [
                'claimable' => $breakdown['claimable'],
                'running'   => $breakdown['running'],
            ]),
            self::queue_reason($breakdown, $component),
            null
        );
    }

    /**
     * The state of the pipeline itself.
     *
     * @return array<mixed>
     */
    public static function pipeline(): array {
        $component = 'local_catquizlab';
        $cron = task_overview::cron_state();
        $scheduled = task_overview::scheduled_tasks();
        $tick = $scheduled[0] ?? null;

        if (!$cron['ok']) {
            return self::card(
                self::BAD,
                get_string('report:pipelinestopped', $component),
                $cron['detail'],
                // The full posted contract, not just the URL. When the task
                // overview stopped putting the action in the query string, this
                // card kept handing the bare URL to a link — and tasks.php
                // requires the action, so the one button on the card that says
                // "nothing is running" led to an invalid request.
                $tick !== null
                    ? [
                        'label'     => get_string('task:runnow', $component),
                        'url'       => $tick['runurl'],
                        'command'   => 'runscheduled',
                        'classname' => $tick['classname'] ?? '',
                        'sesskey'   => $tick['sesskey'] ?? sesskey(),
                    ]
                    : null
            );
        }

        if ($tick !== null && !empty($tick['disabled'])) {
            return self::card(
                self::BAD,
                get_string('report:pipelinedisabled', $component),
                $tick['lastrun'],
                [
                    'label' => get_string('wizard:runandenable', $component),
                    'url'   => (new \moodle_url('/local/catquizlab/index.php', ['tab' => 'setup']))->out(false),
                ]
            );
        }

        return self::card(
            self::GOOD,
            get_string('report:pipelineactive', $component),
            $tick !== null
                ? $tick['lastrun'] . ', ' . $tick['nextrun']
                : $cron['detail'],
            null
        );
    }

    /**
     * Why the queue looks the way it does.
     *
     * @param mixed[] $breakdown The queue breakdown.
     * @param string $component For the strings.
     * @return string
     */
    protected static function queue_reason(array $breakdown, string $component): string {
        $parts = [];
        foreach (['blocked', 'notdue', 'paused', 'waitingturn'] as $kind) {
            if (($breakdown[$kind] ?? 0) > 0) {
                $parts[] = get_string('queue:countline', $component, (object) [
                    'label' => get_string('queue:' . $kind, $component), 'count' => $breakdown[$kind],
                ]);
            }
        }

        return implode(' · ', $parts);
    }

    /**
     * The queued ad-hoc task of a given class for a run, if there is one.
     *
     * @param int $runid The run.
     * @param string $classname The task class.
     * @return array<mixed>|null
     */
    protected static function pending_task_for(int $runid, string $classname): ?array {
        global $DB;

        $component = 'local_catquizlab';
        foreach ($DB->get_records('task_adhoc', ['classname' => $classname]) as $row) {
            $data = json_decode((string) $row->customdata, true) ?: [];
            if ((int) ($data['runid'] ?? 0) !== $runid) {
                continue;
            }

            $due = (int) $row->nextruntime;

            return [
                'id'  => (int) $row->id,
                'failed' => (int) $row->faildelay > 0,
                'due' => $due <= time()
                    ? get_string('task:duenow', $component)
                    : get_string('task:duein', $component, duration::human($due - time())),
            ];
        }

        return null;
    }

    /**
     * Why the last try to set a run up failed, as its log has it. The page said only that it would be tried again.
     *
     * @param int $runid The run.
     * @return string The sentence, '' when the log has no reason.
     */
    protected static function last_setup_failure(int $runid): string {
        global $DB;

        $failed = ['runid' => $runid, 'event' => run_log::STAGE_FAILED];
        $row = array_values($DB->get_records('local_catquizlab_runlog', $failed, 'id DESC', 'id, detail', 0, 1))[0] ?? null;
        $reason = (string) ((json_decode((string) ($row->detail ?? ''), true) ?: [])['reason'] ?? '');

        return $reason === '' ? '' : get_string('report:lastsetupfailed', 'local_catquizlab', shorten_text($reason, 200));
    }

    /**
     * Assemble one card.
     *
     * @param string $level GOOD, WATCH or BAD.
     * @param string $state What it is.
     * @param string $reason The evidence.
     * @param mixed[]|null $action The one thing to do, or null.
     * @return array<mixed>
     */
    protected static function card(string $level, string $state, string $reason, ?array $action): array {
        return [
            'level'  => $level,
            'good'   => $level === self::GOOD,
            'watch'  => $level === self::WATCH,
            'bad'    => $level === self::BAD,
            'state'  => $state,
            'reason' => $reason,
            'action' => $action,
        ];
    }
    /**
     * Progress, with the sittings that failed for good named.
     *
     * "896 of 1000 collected" on a run that will never reach 1000 reads as
     * work still in hand. The hundred-odd sittings that gave up after their
     * third try are the whole difference, and they were invisible.
     *
     * @param mixed[] $counts The attempt counts of the run.
     * @param string $component For the strings.
     * @return string
     */
    protected static function progress_line(array $counts, string $component): string {
        $line = get_string('report:progress', $component, (object) [
            'done'  => $counts['collected'],
            'total' => $counts['total'],
        ]);

        // On hold (resumable after a decision) and failed for good said apart (R2, #181 DoD03).
        $held = min((int) ($counts['held'] ?? 0), (int) ($counts['failed'] ?? 0));
        if ($held > 0) {
            $line .= ' ' . get_string('report:progressheld', $component, $held);
        }
        if ((int) ($counts['failed'] ?? 0) - $held > 0) {
            $line .= ' ' . get_string('report:progressfailed', $component, (int) $counts['failed'] - $held);
        }
        // Closed by an operator (#166): said, and not as failed.
        if ((int) ($counts['cancelled'] ?? 0) > 0) {
            $line .= ' ' . get_string('report:progresscancelled', $component, $counts['cancelled']);
        }

        return $line;
    }
}
