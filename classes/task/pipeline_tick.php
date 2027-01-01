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
 * Scheduled task that keeps the attempt pipeline moving (E3.1/E3.2).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\task;

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\kept_state;
use local_catquizlab\local\worker_launcher;

/**
 * Periodic maintenance: reclaim crashed attempts, then dispatch the worker pool.
 *
 * Reclaiming is always safe (lab-store bookkeeping). Dispatching only happens when
 * the exec worker is enabled and configured, so on hubs, worker-less nodes and CI
 * the task simply reclaims and returns.
 */
class pipeline_tick extends \core\task\scheduled_task {
    /** @var int Consider a running attempt crashed after this many seconds. */
    public const STALE_SECONDS = 1800;

    /**
     * Human-readable task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:pipelinetick', 'local_catquizlab');
    }

    /**
     * Run one maintenance tick.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        // Announce which task this is, and continue the id of the click that
        // queued it: a failure inside a task otherwise reads as a failure from
        // nowhere.
        // A scheduled task starts its own sequence: nothing queued it, so
        // there is no id to continue.
        \local_catquizlab\local\debug_trace::enter_task('\\local_catquizlab\\task\\pipeline_tick');

        // The switch comes first. A disabled plugin that still advanced its
        // execution queue was starting experiments while saying it was off,
        // which is the one thing a switch must not do.
        if (!get_config('local_catquizlab', 'enabled')) {
            // What a switched-off suite still does: leave no account open.
            self::close_accounts();
            return;
        }

        // The released runtime still intact on disk (#196 AK02): asked here every minute, no longer by every page view.
        \local_catquizlab\local\runtime_installer::verify_released('tick');

        // Execution artefacts past their retention (#107).
        \local_catquizlab\local\artefact_store::cleanup();
        // The worker requests' lines, kept as long as the artefacts (#110).
        $days = (int) get_config('local_catquizlab', 'artefact_retention_days');
        if ($days > 0) {
            \local_catquizlab\local\request_trace::purge_older_than($days);
        }

        // Old lifecycle entries go by the same retention as the debug log. They
        // were kept for ever: a year of runs is a table nobody reads and every
        // log page has to filter through.
        $keep = \local_catquizlab\local\debug_trace::retention();
        if ($keep > 0) {
            $DB->delete_records_select('local_catquizlab_runlog', 'timecreated < ?', [time() - $keep]);
        }

        // The execution queue moves here, because this is the thing that runs
        // by itself. Somebody who queued five experiments before going home
        // should find five results, not five experiments still waiting for a
        // button.
        $advanced = \local_catquizlab\local\execution_queue::advance();
        if ($advanced['started'] > 0) {
            mtrace('local_catquizlab: started queued experiment ' . $advanced['started'] . '.');
        }
        // What the line did and why it stands, said every time it matters (incident 2026-11-09: held 48 days
        // by an experiment without runs, and no line anywhere said so).
        foreach ((array) ($advanced['closed'] ?? []) as $closed) {
            $text = get_string('tick:queueclosed', 'local_catquizlab', (object) $closed);
            mtrace('local_catquizlab: ' . $text . '.');
            \local_catquizlab\local\debug_trace::record('task', 'queue_closed', $closed);
        }
        if (in_array((string) $advanced['reason'], ['busy', 'setup-incomplete', 'skipped-not-ready'], true)) {
            mtrace('local_catquizlab: ' . get_string(
                'tick:queue_' . str_replace('-', '', (string) $advanced['reason']),
                'local_catquizlab',
                (object) [
                    'experimentid' => (int) ($advanced['holder'] ?? 0),
                    'since' => ($advanced['since'] ?? 0) !== 0
                        ? userdate($advanced['since'] ?? 0, get_string('strftimedatetimeshort')) : '–',
                ]
            ) . '.');
        }

        // Dead workers first, then their claims, then the timeout fallback.
        // The order matters: reaping a worker hands its attempts back with a
        // known reason, while the timeout can only guess that something went
        // wrong somewhere.
        $reaped = \local_catquizlab\local\worker_registry::reap();
        if ($reaped['workers'] > 0) {
            mtrace("local_catquizlab: reaped {$reaped['workers']} worker(s), "
                . "released {$reaped['attempts']} attempt(s).");
        }

        // Courses closed for a change whose process is gone (#217): looked at and opened again.
        $opened = \local_catquizlab\local\course_gate::recover();
        if ($opened > 0) {
            mtrace("local_catquizlab: {$opened} course(s) opened again after an interrupted change.");
        }

        // Shares of the site's capacity whose holders have died (#218).
        $back = \local_catquizlab\local\work_budget::reconcile();
        if ($back > 0) {
            mtrace("local_catquizlab: {$back} share(s) of the site's capacity taken back from processes that have ended.");
        }

        // Mass work whose process died between a packet and the next one's task (#219).
        $gaps = \local_catquizlab\local\mass_chain::close_gaps() + delete_experiment::close_gaps();
        if ($gaps > 0) {
            mtrace("local_catquizlab: {$gaps} chain(s) of mass work go on after an interruption.");
        }

        // Traces that were missing when their sitting finished (#138): looked for again, collected when they
        // arrive, given up as a technical non-result when they do not.
        $traces = \local_catquizlab\local\attempt_scheduler::retry_pending_traces();
        if ($traces['collected'] + $traces['givenup'] > 0) {
            mtrace("local_catquizlab: missing traces — {$traces['collected']} collected late, "
                . "{$traces['givenup']} given up, {$traces['waiting']} still waiting.");
        }

        // Sittings failed or queued again while the host had completed their bound engine attempt (order of
        // 01.12.2026 §3): collected by the server, not played again. Only those changed since the sweep was first
        // armed; historical ones are left to cli/reconcile_hosts.php.
        $reconciled = \local_catquizlab\local\host_reconciliation::sweep();
        if ($reconciled['collected'] > 0) {
            mtrace("local_catquizlab: {$reconciled['collected']} sitting(s) with a complete engine attempt collected by the "
                . "server instead of being played again.");
        }

        // Open engine attempts the host's time limit will close soon (P0 "[ENGINE-LIFECYCLE]"): said, not acted on.
        foreach (\local_catquizlab\local\host_time_limit::warn_near() as $runid => $said) {
            mtrace("local_catquizlab: run {$runid}: {$said['near']} open engine attempt(s) near the host's time limit, "
                . "{$said['past']} past it.");
        }

        // Engine attempts without a question usage: counted, never deleted (#178). Until 0.7.84 this deleted every one
        // of them — also a start in progress, between the host's attempt and its question usage (CLARA run 120). One
        // entry point for the scheduled tick, the ad-hoc one (kick_pipeline) and the race test (cli/identity_race.php).
        foreach (\local_catquizlab\local\engine_hygiene::tick()['said'] as $line) {
            mtrace('local_catquizlab: ' . $line);
        }

        $reclaimed = attempt_scheduler::reclaim_stale(null, self::STALE_SECONDS);
        if ($reclaimed > 0) {
            mtrace("local_catquizlab: reclaimed {$reclaimed} stale attempt(s).");
        }
        // After everything that takes a sitting back, and before anything is handed out again.
        self::close_accounts();

        // Old log entries, once an hour's worth of ticks. Cheap, and it keeps
        // the debug store from growing without a ceiling.
        if ((int) date('i') < 5) {
            $pruned = \local_catquizlab\local\log_view::prune();
            if ($pruned > 0) {
                mtrace("local_catquizlab: removed {$pruned} old log entries.");
            }
        }

        self::dispatch_workers($advanced);
    }

    /**
     * Close the accounts of simulated people nobody plays with any more: their worker died, or their sitting was stopped.
     *
     * @return void
     */
    protected static function close_accounts(): void {
        $closed = \local_catquizlab\local\simulated_account::sweep();
        if ($closed > 0) {
            mtrace("local_catquizlab: {$closed} account(s) of simulated people closed.");
        }
    }

    /**
     * Start the workers the line's work needs now, and keep what was decided where the interface reads it.
     *
     * The tick's last step, and on its own the work a run that became ready asks for (kick_pipeline mode "workers",
     * #186/#184, re-audit 05.12.2026 P04): starting workers does not wait for, nor go through, the tick's retention,
     * hygiene and reconciliation sweeps.
     *
     * @param mixed[] $advanced What the line did (execution_queue::advance()).
     * @return void
     */
    public static function dispatch_workers(array $advanced): void {
        try {
            $result = worker_launcher::launch_pool(worker_launcher::config_from_settings());
        } catch (\Throwable $e) {
            // What was decided is kept where the interface reads it in a failure too (#196/#184 incident 09.12.2026): the
            // page does not go on showing the dispatch before. Moodle's own task failure follows (native retry).
            kept_state::put('lastdispatch', (string) json_encode(['time' => time(), 'launched' => 0,
                'reason' => 'failed: ' . \core_text::substr($e->getMessage(), 0, 300), 'claimable' => 0, 'why' => [],
                'queue' => ['reason' => (string) ($advanced['reason'] ?? ''), 'holder' => (int) ($advanced['holder'] ?? 0)],
            ]));
            throw $e;
        }
        $breakdown = \local_catquizlab\local\attempt_scheduler::queue_breakdown();
        $why = $result['launched'] === 0 ? worker_launcher::idle_reasons($breakdown, $advanced) : [];

        // Kept where the interface can read it. The tick's output goes to
        // cron's own log, which the person looking at a page that says nothing
        // is happening cannot see — and "nothing is happening" is exactly when
        // they need to know what the tick decided and why.
        kept_state::put('lastdispatch', (string) json_encode([
            'time'     => time(),
            'launched' => $result['launched'],
            'reason'   => $result['reason'],
            'claimable' => (int) $breakdown['claimable'],
            // Why nothing was started, as codes and counts (incident 2026-11-09).
            'why'      => $why,
            'queue'    => ['reason' => (string) ($advanced['reason'] ?? ''), 'holder' => (int) ($advanced['holder'] ?? 0)],
        ]));

        if ($result['launched'] > 0) {
            mtrace("local_catquizlab: dispatched worker pool ({$result['launched']}).");
        } else if ((string) $result['reason'] !== '') {
            $text = worker_launcher::idle_text($why);
            mtrace("local_catquizlab: no worker started: {$result['reason']}" . ($text !== '' ? " — {$text}" : '') . '.');
        }
    }
}
