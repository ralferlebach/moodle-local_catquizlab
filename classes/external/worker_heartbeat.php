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

namespace local_catquizlab\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\worker_launcher;
use local_catquizlab\local\worker_registry;

/**
 * A worker saying it is alive, and what it is doing.
 *
 * Until now a worker was only heard from when it claimed a job and when it
 * finished one. An attempt takes minutes, so a working worker went quiet for
 * exactly as long as the timeout that declares it dead — and the registry could
 * not tell "playing an attempt" from "process gone" without guessing.
 *
 * The reply carries a stop flag, which is how a worker gets told to finish the
 * attempt it is on and then exit. Killing the process would leave the claimed
 * attempt with nobody to finish it, which is the state all of this exists to
 * prevent.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class worker_heartbeat extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'workerid'  => new external_value(PARAM_TEXT, 'The worker instance reporting in.'),
            'attemptid' => new external_value(PARAM_INT, 'The attempt it is playing, or 0.', VALUE_DEFAULT, 0),
            'state'     => new external_value(
                PARAM_ALPHA,
                'What it is doing: starting, waiting (for its staggered start), working, idle or stopping.',
                VALUE_DEFAULT,
                'working'
            ),
            'reason'    => new external_value(
                PARAM_ALPHAEXT,
                'Why it is stopping: queue-empty, max-jobs, stop-requested or fatal-error.',
                VALUE_DEFAULT,
                ''
            ),
            'executionid' => new external_value(
                PARAM_INT,
                'The execution\'s identity it was handed the sitting with (the claim\'s "executionid"): the lease '
                    . 'renewed is only that execution\'s (#173, re-audit 27.11.2026). 0 with a sitting: nothing renewed, '
                    . 'the lease is lost.',
                VALUE_DEFAULT,
                0
            ),
            'generation' => new external_value(
                PARAM_ALPHANUMEXT,
                'The process\'s generation (#184), as the launcher started it or a first answer gave it. \'\' for a '
                    . 'process that has none yet: it is registered as a new process of the worker id, and every process '
                    . 'before it under that id is refused from then on.',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Record the heartbeat and answer whether to keep going.
     *
     * @param string $workerid The worker instance.
     * @param int $attemptid The attempt being played, or 0.
     * @param string $state What the worker is doing.
     * @param string $reason Why it is stopping, when it is: queue-empty, max-jobs, stop-requested, fatal-error or refused-<refusal>
     *     (not admitted by the claim: contract, unknown, stale, draining, runtime).
     * @param int $execution The execution's identity it was handed the sitting with.
     * @param string $generation The process's generation (#184); '' for a process that has none yet.
     * @return array<mixed>
     */
    public static function execute(
        string $workerid,
        int $attemptid = 0,
        string $state = 'working',
        string $reason = '',
        int $execution = 0,
        string $generation = ''
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'workerid'  => $workerid,
            'attemptid' => $attemptid,
            'state'     => $state,
            'reason'    => $reason,
            'executionid' => $execution,
            'generation' => $generation,
        ]);

        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/catquizlab:worker', $context);

        $generation = (string) $params['generation'];
        $stopping = in_array((string) $params['state'], ['stopping', 'stopped'], true);
        $adopted = null;
        if ($generation === '' && (string) $params['state'] === 'starting') {
            // A process without a generation reporting its start: started by hand, or by a CI job, rather than by the
            // launcher. Telling it to stop made every such worker play exactly nothing. It is registered as a new
            // process of its worker id instead — a free slot within the limit, and a generation of its own, given
            // back below; only when no slot is free does it stop, since the slot count is the one limit that has to
            // hold. A process before it under the same id is refused from now on (#184).
            $adopted = worker_registry::adopt_generation((string) $params['workerid']);
            $known = $adopted !== null;
        } else if ($generation === '' && !$stopping && !worker_registry::exists((string) $params['workerid'])) {
            // Not registered at all (its row reaped and removed, or never written): as above.
            $adopted = worker_registry::adopt_generation((string) $params['workerid']);
            $known = $adopted !== null;
        } else {
            // Its report, applied only for the process the registry holds now (#184): a process of the same id
            // before it changes nothing and is told to stop.
            $known = worker_registry::report(
                $params['workerid'],
                (int) $params['attemptid'],
                (string) $params['state'],
                $generation
            );
        }
        // An adopted process gets the generation written with its admission (2026120900, #184), not one read again later.
        $current = $adopted ?? ($known ? worker_registry::generation_of((string) $params['workerid']) : '');

        // The lease of the sitting it is playing, renewed while it holds it
        // (#133). A worker told it has lost it stops playing: the sitting has
        // gone back to the queue, and two browsers in one attempt is #134.
        // Only this execution's lease, and only while it has not run out (#173) — and only for the current process
        // of the worker id (#184): an earlier one renews nothing.
        $leaselost = false;
        $leasefate = '';
        if ((int) $params['attemptid'] > 0 && !$known) {
            $leaselost = true;
            $leasefate = self::lease_fate($params);
        } else if ((int) $params['attemptid'] > 0) {
            $leaselost = !attempt_scheduler::renew_lease(
                (string) $params['workerid'],
                (int) $params['attemptid'],
                (int) $params['executionid']
            );
            if ($leaselost) {
                $leasefate = self::lease_fate($params);
            }
        }

        $why = (string) $params['reason'];

        // Above the operator's limit — the configured concurrency lowered or a safety cap — and not yet asked: drain
        // now, which asks every worker above it once (#124). Not above a throttle of the load guard (#184, re-audit
        // 08.12.2026): those wait for it to lift (admission "guard"); a temporary throttle is no stop.
        if (
            $known && !$stopping && !worker_registry::stop_requested((string) $params['workerid'])
                && \local_catquizlab\local\worker_capacity::above_static_limit((string) $params['workerid'])
        ) {
            \local_catquizlab\local\worker_capacity::drain();
        }

        if ($stopping && $known) {
            worker_registry::record_stop((string) $params['workerid'], $why, $generation);

            // Replaced only when it left because of its rotation limit: that is
            // a resource setting ending a process, and the work goes on. A
            // worker that stopped because it was asked to, or because the
            // queue was empty, is not replaced — starting one then would undo
            // the stop somebody requested, which it did for a release.
            if ($why === 'max-jobs' && worker_registry::replacement_needed()['needed']) {
                worker_launcher::launch_pool(worker_launcher::config_from_settings());
            }
        }

        return [
            // A worker the registry does not know has outlived its own record —
            // its slot was reaped and possibly given away. Telling it to stop is
            // better than letting two workers believe they hold one slot.
            'stop'  => !$known || worker_registry::stop_requested($params['workerid']),
            'known' => $known,
            'leaselost' => $leaselost,
            'leasefate' => $leasefate,
            // The generation it is known as (#184): the one a process without one is given, '' for one not known.
            'generation' => $current,
        ];
    }

    /**
     * What became of a sitting whose lease a worker lost (0.7.50).
     *
     * The worker's log said "went back to the queue" for every lost lease; after a stop the sitting is closed,
     * and the line was wrong.
     *
     * Said only about a sitting that was this worker's in the execution it names (#222); of any other it learns nothing.
     *
     * @param mixed[] $params The call: workerid, attemptid, executionid.
     * @return string requeued (waiting again), taken (another execution holds it), expired (its lease ran out, not
     *     handed back yet), closed (stopped, failed or done) or gone (deleted, or never
     *     its own).
     */
    protected static function lease_fate(array $params): string {
        global $DB;

        $attemptid = (int) $params['attemptid'];
        $was = \local_catquizlab\local\attempt_history::was_execution_of(
            $attemptid,
            (string) $params['workerid'],
            (int) $params['executionid']
        );
        if (!$was) {
            return 'gone';
        }

        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid], 'id, status, leaseexpires');
        if (!$sitting) {
            return 'gone';
        }
        // Still running on a lease that has run out (#173): lost, and the recovery has not handed it back yet.
        if (\local_catquizlab\local\lease_fence::lapsed($sitting)) {
            return 'expired';
        }

        return match ((int) $sitting->status) {
            attempt_scheduler::STATUS_QUEUED => 'requeued',
            attempt_scheduler::STATUS_RUNNING => 'taken',
            default => 'closed',
        };
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'stop'  => new external_value(PARAM_BOOL, 'Whether the worker should finish up and exit.'),
            'leaselost' => new external_value(PARAM_BOOL, 'The sitting it named is no longer its own (#133).'),
            'leasefate' => new external_value(PARAM_ALPHA, 'What became of that sitting: requeued, taken, expired, closed or gone; '
                . 'empty while the lease holds (0.7.50).', VALUE_DEFAULT, ''),
            'known' => new external_value(PARAM_BOOL, 'Whether the registry still knows this worker.'),
            'generation' => new external_value(
                PARAM_ALPHANUMEXT,
                'The process generation it is known as (#184); every later call names it. \'\' when not known.',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }
}
