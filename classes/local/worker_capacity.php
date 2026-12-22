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

namespace local_catquizlab\local;

/**
 * How many workers may play at once, how many do, and the way down when that is too many (#124).
 *
 * Three limits, the smallest wins:
 *
 * - **configured**: `worker_concurrency`, what somebody asked for;
 * - **safety cap**: `worker_safety_cap`, optional, set from a measurement of
 *   what the web server carries (0 = none) — a configured 250 on a server whose
 *   Apache reaches MaxRequestWorkers at 60 is not a plan but an outage;
 * - **load guard**: halves the limit for a cooldown when the share of
 *   capacity-type failures (HTTP 5xx, connection timeouts and failures) among
 *   the executions of the last five minutes rises above a threshold.
 *
 * A limit going down is enforced by **draining**: workers in slots above it
 * are asked to finish the sitting they are playing and stop, and get no new
 * claim — never killed, so no claim is stranded. The launcher starts nothing
 * above the limit. A worker's slot is its place in that order.
 *
 * Every change of the limit, every drain and every throttle is written to the
 * lifecycle log with runid 0 (the installation), where the logs page shows it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class worker_capacity {
    /** @var array<string, array<mixed>> A view's own evaluation of a stale load guard, by second and stored verdict. */
    protected static array $viewverdict = [];

    /** @var int The load guard's window, in seconds. */
    public const GUARD_WINDOW = 300;

    /** @var int Capacity failures needed in the window before the guard acts. */
    public const GUARD_MIN_FAILURES = 5;

    /** @var float Share of capacity failures among the window's executions that throttles. */
    public const GUARD_SHARE = 0.2;

    /** @var int How long a throttle holds after its last trigger, in seconds. */
    public const GUARD_COOLDOWN = 600;

    /** @var int How often the guard is evaluated at most, in seconds. */
    public const GUARD_EVERY = 30;

    /**
     * @var int After a release by a person, how long a new trip counts as "the same problem again" (#162): the
     *      throttle then holds for twice the cooldown and cannot be released again before it ends.
     */
    public const RELEASE_PROBATION = 1800;

    /** @var int The longest a throttle holds after a trip in probation, in seconds. */
    public const RETRIP_COOLDOWN_MAX = 7200;

    /**
     * The guard's thresholds as set by the administrator, the constants above where nothing is set (#124).
     *
     * Each is held to a sane range: a window under a minute measures noise, a share of 0 throttles on the first
     * failure, and a share above 100 % never throttles at all — which is what switching the guard off looks like,
     * so it is said by its own setting (minimum failures 0) rather than by an impossible share.
     *
     * @return array{window: int, minfailures: int, share: float, cooldown: int, enabled: bool}
     */
    public static function guard_thresholds(): array {
        $read = static function (string $name, int|float $default): mixed {
            $value = get_config('local_catquizlab', $name);
            return ($value === false || $value === '' || $value === null) ? $default : $value;
        };
        $minfailures = max(0, (int) $read('loadguard_minfailures', self::GUARD_MIN_FAILURES));

        return [
            'window' => min(3600, max(60, (int) $read('loadguard_window', self::GUARD_WINDOW))),
            'minfailures' => $minfailures,
            'share' => min(1.0, max(0.01, (float) $read('loadguard_share', 100 * self::GUARD_SHARE) / 100)),
            'cooldown' => min(7200, max(60, (int) $read('loadguard_cooldown', self::GUARD_COOLDOWN))),
            'enabled' => $minfailures > 0,
        ];
    }

    /**
     * The configured concurrency.
     *
     * @return int At least 1.
     */
    public static function configured(): int {
        return max(1, (int) get_config('local_catquizlab', 'worker_concurrency'));
    }

    /**
     * The safety cap, if one is set.
     *
     * @return int 0 for none.
     */
    public static function safety_cap(): int {
        return max(0, (int) get_config('local_catquizlab', 'worker_safety_cap'));
    }

    /**
     * The limit in force now, and which of the three set it.
     *
     * @param int|null $now The clock.
     * @return array{limit: int, configured: int, cap: int, guard: array<mixed>, by: string}
     */
    public static function effective(?int $now = null): array {
        $configured = self::configured();
        $cap = self::safety_cap();
        $limit = $cap > 0 ? min($configured, $cap) : $configured;
        $by = $cap > 0 && $cap < $configured ? 'cap' : 'configured';

        $guard = self::load_guard($now, $limit);
        if ($guard['throttled'] && $guard['limit'] < $limit) {
            $limit = $guard['limit'];
            $by = 'loadguard';
        }

        return ['limit' => max(1, $limit), 'configured' => $configured, 'cap' => $cap, 'guard' => $guard, 'by' => $by];
    }

    /**
     * The load guard: whether capacity-type failures are piling up, and the reduced limit if so.
     *
     * Evaluated at most every GUARD_EVERY seconds; the verdict is kept in the
     * plugin config, so every claim does not count the history again.
     *
     * @param int|null $now The clock.
     * @param int $limit The limit before the guard.
     * @return array{throttled: bool, limit: int, failures: int, executions: int, share: float, until: int,
     *     causes: array<mixed>, checked: int, since: int, released: array<mixed>, noreleaseuntil: int}
     */
    public static function load_guard(?int $now = null, int $limit = 0): array {
        $now = $now ?? time();
        global $DB;

        $limit = $limit > 0 ? $limit : self::configured();
        $kept = json_decode((string) get_config('local_catquizlab', 'loadguard'), true) ?: [];

        if (
            request_mode::read_only()
                && (($kept['checked'] ?? 0) <= $now - self::GUARD_EVERY || ($kept['checked'] ?? 0) > $now)
        ) {
            // A view (#199, re-audit 2026122200): the verdict as it would be now, for this request only — nothing
            // stored, no throttle entry logged, no lock taken; evaluated once per request and second. The heartbeats
            // and the scheduled task keep it stored.
            $memo = $now . '|' . json_encode($kept);
            if (!isset(self::$viewverdict[$memo])) {
                self::$viewverdict = [$memo => self::evaluate($now, $kept, false)];
            }
            $kept = self::$viewverdict[$memo];
        } else if (($kept['checked'] ?? 0) <= $now - self::GUARD_EVERY || ($kept['checked'] ?? 0) > $now) {
            // One evaluation at a time (CI d23b39c0: two heartbeats in the same second each found the guard untripped,
            // each logged "load_throttled"). Whoever does not get the lock at once uses the verdict as it stands; the
            // one holding it re-reads it first, in case it was renewed meanwhile.
            $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_loadguard')->get_lock('evaluate', 0);
            if ($lock) {
                try {
                    $kept = json_decode((string) $DB->get_field(
                        'config_plugins',
                        'value',
                        ['plugin' => 'local_catquizlab', 'name' => 'loadguard']
                    ), true) ?: [];
                    if (($kept['checked'] ?? 0) <= $now - self::GUARD_EVERY || ($kept['checked'] ?? 0) > $now) {
                        $kept = self::evaluate($now, $kept);
                        set_config('loadguard', json_encode($kept), 'local_catquizlab');
                    }
                } finally {
                    $lock->release();
                }
            }
        }
        $throttled = ($kept['until'] ?? 0) > $now;

        return [
            'throttled'  => $throttled,
            'limit'      => $throttled ? max(1, intdiv($limit, 2)) : $limit,
            'failures'   => (int) ($kept['failures'] ?? 0),
            'executions' => (int) ($kept['executions'] ?? 0),
            'share'      => (float) ($kept['share'] ?? 0.0),
            'until'      => (int) ($kept['until'] ?? 0),
            'causes'     => (array) ($kept['causes'] ?? []),
            // When it was counted, from when (a release starts a fresh count), and the release in force (#162).
            'checked'    => (int) ($kept['checked'] ?? 0),
            'since'      => (int) ($kept['since'] ?? 0),
            'released'   => (array) ($kept['released'] ?? []),
            'noreleaseuntil' => (int) ($kept['noreleaseuntil'] ?? 0),
        ];
    }

    /**
     * Count the window and decide.
     *
     * @param int $now The clock.
     * @param mixed[] $kept The previous verdict.
     * @param bool $record Whether a change of the verdict is logged (false: a view's evaluation, kept by nobody).
     * @return array<mixed> The new verdict.
     */
    protected static function evaluate(int $now, array $kept, bool $record = true): array {
        global $DB;

        $thresholds = self::guard_thresholds();
        // Counted from a release at the earliest (#162): the failures that tripped the throttle a person released are
        // not counted again; new ones are.
        $released = (array) ($kept['released'] ?? []);
        $since = max($now - $thresholds['window'], (int) ($released['at'] ?? 0));
        [$insql, $params] = $DB->get_in_or_equal(circuit_breaker::CAPACITY_CAUSES, SQL_PARAMS_NAMED, 'c');
        // Failed executions and reconciled submissions alike: a 5xx the worker
        // recovered from is still a 5xx the server sent.
        $causes = $DB->get_records_sql_menu(
            "SELECT reasoncode, COUNT(1)
               FROM {local_catquizlab_attemptlog}
              WHERE timecreated > :since AND outcome IN (:failed, :recovered) AND reasoncode {$insql}
           GROUP BY reasoncode",
            $params + ['since' => $since, 'failed' => attempt_history::FAILED, 'recovered' => attempt_history::RECOVERED]
        );
        $failures = (int) array_sum($causes);
        $executions = (int) $DB->count_records_select(
            'local_catquizlab_attemptlog',
            'timecreated > :since AND outcome IN (:collected, :failed)',
            ['since' => $since, 'collected' => attempt_history::COLLECTED, 'failed' => attempt_history::FAILED]
        );
        $share = $failures / max(1, $executions + $failures);
        $trips = $thresholds['enabled'] && $failures >= $thresholds['minfailures'] && $share >= $thresholds['share'];
        $until = (int) ($kept['until'] ?? 0);
        $was = $until > $now;
        $noreleaseuntil = (int) ($kept['noreleaseuntil'] ?? 0);
        $inprobation = (int) ($released['probation'] ?? 0) > $now;

        if ($trips) {
            // The same problem again soon after a person released the throttle (#162 AK7): twice the cooldown, and no
            // second release before it ends — not a release and a trip every few minutes.
            $cooldown = $inprobation ? min(self::RETRIP_COOLDOWN_MAX, 2 * $thresholds['cooldown']) : $thresholds['cooldown'];
            $until = max($until, $now + $cooldown);
            if ($inprobation) {
                $noreleaseuntil = $until;
            }
            if (!$was && $record) {
                run_log::record(0, run_log::LOAD_THROTTLED, ['failures' => $failures, 'executions' => $executions,
                    'share' => round($share, 2), 'causes' => $causes, 'cooldown' => $cooldown,
                    'thresholds' => $thresholds, 'afterrelease' => $inprobation]);
            }
        } else if (!$thresholds['enabled'] && $was) {
            // Switched off (minimum failures 0): off now, not at the end of a cooldown it set before (#162 AK4).
            if ($record) {
                run_log::record(0, run_log::LOAD_RELEASED, ['failures' => $failures, 'executions' => $executions,
                    'by' => 'guard switched off']);
            }
            $until = 0;
        } else if (!$was && $until > 0) {
            // Released by time: said once, then forgotten.
            if ($record) {
                run_log::record(0, run_log::LOAD_RELEASED, ['failures' => $failures, 'executions' => $executions]);
            }
            $until = 0;
        }

        return ['checked' => $now, 'since' => $since, 'until' => $until, 'failures' => $failures,
            'executions' => $executions, 'share' => round($share, 3), 'causes' => $causes,
            'released' => $released, 'noreleaseuntil' => $noreleaseuntil > $now ? $noreleaseuntil : 0];
    }

    /**
     * Whether a person may release the throttle now, and if not, why (#162).
     *
     * @param mixed[] $guard load_guard().
     * @param int $now The clock.
     * @return string '' when a release is possible; else not-throttled, retripped.
     */
    public static function release_refusal(array $guard, int $now): string {
        if (empty($guard['throttled'])) {
            return 'not-throttled';
        }
        if ((int) ($guard['noreleaseuntil'] ?? 0) > $now) {
            return 'retripped';
        }

        return '';
    }

    /**
     * Release the load guard's throttle, by a person, on purpose, recorded (#162).
     *
     * What it does: ends the cooldown in force now; the guard counts again from this moment, so the failures that
     * tripped it are not counted twice, and new ones trip it again. What it does not do: switch the guard off
     * (minimum failures 0 does, as a setting), raise anything above the configured limit or the safety cap, stop or
     * restart a worker, or touch a lease. Workers for the slots it frees are started by the pipeline, one after
     * another (#120), as for any free slot.
     *
     * Within RELEASE_PROBATION after a release, a new trip holds twice the cooldown and cannot be released before it
     * ends. Two people releasing at once release once: the second finds nothing to release.
     *
     * The caller checks the permission (moodle/site:config) and the session key.
     *
     * @param int $userid Who releases it.
     * @param string $reason Why, in their words (required).
     * @param int|null $now The clock.
     * @return array{ok: bool, reason: string, before: array<mixed>, after: array<mixed>}
     */
    public static function release_guard(int $userid, string $reason, ?int $now = null): array {
        $now = $now ?? time();
        $reason = trim(\core_text::substr(clean_param($reason, PARAM_TEXT), 0, 500));
        if ($reason === '') {
            return ['ok' => false, 'reason' => 'no-reason', 'before' => [], 'after' => []];
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_loadguard')->get_lock('release', 10);
        if (!$lock) {
            return ['ok' => false, 'reason' => 'busy', 'before' => [], 'after' => []];
        }
        try {
            $before = self::effective($now);
            $refusal = self::release_refusal($before['guard'], $now);
            if ($refusal !== '') {
                return ['ok' => false, 'reason' => $refusal, 'before' => $before, 'after' => $before];
            }
            $kept = json_decode((string) get_config('local_catquizlab', 'loadguard'), true) ?: [];
            $kept['until'] = 0;
            $kept['checked'] = $now;
            // Who released it is in the site log (the event below), not here: no user id in the plugin's own tables.
            $kept['released'] = ['at' => $now, 'reason' => $reason, 'probation' => $now + self::RELEASE_PROBATION,
                'until' => (int) $before['guard']['until'], 'failures' => (int) $before['guard']['failures'],
                'executions' => (int) $before['guard']['executions'], 'causes' => (array) $before['guard']['causes']];
            set_config('loadguard', json_encode($kept), 'local_catquizlab');
            $after = self::effective($now);

            $detail = ['reason' => $reason, 'limitbefore' => $before['limit'], 'limitafter' => $after['limit'],
                'configured' => $after['configured'], 'cap' => $after['cap'], 'until' => (int) $before['guard']['until'],
                'failures' => (int) $before['guard']['failures'], 'executions' => (int) $before['guard']['executions'],
                'causes' => (array) $before['guard']['causes'], 'probation' => $now + self::RELEASE_PROBATION];
            run_log::record(0, run_log::LOAD_RELEASED, $detail + ['manual' => true]);
            \local_catquizlab\event\loadguard_released::create([
                'context' => \context_system::instance(),
                'userid' => $userid,
                'other' => $detail,
            ])->trigger();
            // The slots it frees are filled by the pipeline, staggered, now rather than at the next five-minute mark.
            \local_catquizlab\task\kick_pipeline::queue_workers('loadguard-released');

            return ['ok' => true, 'reason' => '', 'before' => $before, 'after' => $after];
        } finally {
            $lock->release();
        }
    }

    /**
     * The limit the operator set: the configured concurrency, or the safety cap where it is lower. The load guard is not
     * in it — a throttle is temporary, and the workers above it wait (admission "guard"), they are not drained (#184,
     * re-audit 08.12.2026).
     *
     * @return int At least 1.
     */
    public static function static_limit(): int {
        $configured = self::configured();
        $cap = self::safety_cap();

        return max(1, $cap > 0 ? min($configured, $cap) : $configured);
    }

    /**
     * Whether a worker sits in a slot above the operator's limit (configured or capped), not merely above a temporary
     * throttle: the one case for a drain.
     *
     * @param string $workerid The worker.
     * @return bool false for a worker the registry does not know.
     */
    public static function above_static_limit(string $workerid): bool {
        global $DB;

        $slot = $DB->get_field('local_catquizlab_worker', 'slot', ['workerid' => $workerid]);

        return $slot !== false && (int) $slot > self::static_limit();
    }

    /**
     * Ask the workers above the operator's limit to finish their sitting and stop — an explicit scale-down: the
     * configured concurrency or the safety cap lowered.
     *
     * Not the load guard (#184 AK02/AK04, re-audit 08.12.2026): until 0.7.98 a drain asked every worker above the
     * throttled limit to stop, which turned a temporary throttle into a permanent stop of those processes — while
     * admission() said the guard makes a worker wait, not drain. The workers above a throttle now wait in the admission
     * state "guard" and claim again when it lifts.
     *
     * Each request is written only for the process read (compare-and-set on the row, its generation and its process
     * start, and only where none was asked yet): a process registered under the same worker id since is not asked.
     * Idempotent: a worker already asked is not asked again, and nothing is logged when nothing changed.
     *
     * @param int|null $now The clock.
     * @return int How many were newly asked.
     */
    public static function drain(?int $now = null): int {
        global $DB;

        $now = $now ?? time();
        $limit = self::static_limit();
        // One drain at a time (CI d23b39c0: three heartbeats in the same second asked 15, 6 and 21 workers to stop
        // at a limit of 25 — 42 "asked" for 25 workers, the same ones counted twice). Busy: another drain is asking
        // them now.
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_loadguard')->get_lock('drain', 5);
        if (!$lock) {
            return 0;
        }
        $asked = [];
        try {
            // Read under the lock: a worker another drain asked a moment ago shows it here.
            foreach (worker_registry::live() as $worker) {
                if ((int) $worker->slot <= $limit || (int) $worker->stoprequested !== 0) {
                    continue;
                }
                if (worker_registry::ask_to_stop($worker, $now)) {
                    $asked[] = (string) $worker->workerid;
                }
            }
        } finally {
            $lock->release();
        }
        if ($asked !== []) {
            $effective = self::effective($now);
            run_log::record(0, run_log::WORKERS_DRAINING, [
                'limit' => $limit, 'by' => self::safety_cap() > 0 && self::safety_cap() < self::configured() ? 'cap'
                    : 'configured', 'workers' => count($asked), 'first' => array_slice($asked, 0, 5),
                'inforce' => $effective['limit'],
            ]);
        }

        return count($asked);
    }

    /** @var string Admitted: it may claim now. */
    public const ADMITTED = 'admitted';

    /**
     * The server's admission of a worker to claim now (#184 AK01/AK02, re-audit 03.12.2026 §3.6), in one place for the
     * claim, the progress page and the forecast:
     * - unknown: the registry has no such worker — no slot, no plan; a worker registers with its first heartbeat
     *   (worker_registry::adopt()), a direct call without one gets nothing;
     * - stale: its row is no live generation (crashed, stopped, or no heartbeat within the timeout) — a process the
     *   reaper took, or its successor's slot, cannot claim with it;
     * - draining: asked to stop, or in a slot above the configured limit or the safety cap — it finishes and goes;
     * - notyet: its planned start, as the server holds it, is ahead ("wait" seconds), however far, whatever its clock;
     * - guard: the load guard lowered the limit below its slot for now — it waits ("wait" seconds), it is not drained;
     * - admitted.
     * Waiting is an admission state of its own: no try is spent and the queue is not "empty" for it.
     *
     * @param string $workerid The worker.
     * @param int|null $now The clock.
     * @return array{state: string, wait: int, slot: int, startsat: int, process: int, generation: string,
     *     heartbeatage: ?int}
     */
    public static function admission(string $workerid, ?int $now = null): array {
        global $DB;

        $now = $now ?? time();
        $worker = $DB->get_record(
            'local_catquizlab_worker',
            ['workerid' => $workerid],
            'id, slot, status, stoprequested, heartbeat, startsat, timestarted, generation'
        );
        if (!$worker) {
            return ['state' => 'unknown', 'wait' => 0, 'slot' => 0, 'startsat' => 0, 'process' => 0, 'generation' => '',
                'heartbeatage' => null];
        }
        // The process with every answer (#184 AK05/AK06, re-audit 08.12.2026): its start ("process") and its generation's
        // fingerprint — the start alone does not tell two processes of one second apart —, and its heartbeat's age.
        $out = ['wait' => 0, 'slot' => (int) $worker->slot, 'startsat' => (int) $worker->startsat,
            'process' => (int) ($worker->timestarted ?? 0),
            'generation' => worker_registry::fingerprint((string) ($worker->generation ?? '')),
            'heartbeatage' => max(0, $now - (int) $worker->heartbeat)];
        $live = in_array((int) $worker->status, [worker_registry::STATUS_STARTING, worker_registry::STATUS_RUNNING], true)
            && (int) $worker->heartbeat >= $now - worker_registry::HEARTBEAT_TIMEOUT;
        if (!$live) {
            return ['state' => 'stale'] + $out;
        }
        if ((int) $worker->stoprequested > 0) {
            return ['state' => 'draining'] + $out;
        }
        $effective = self::effective($now);
        $static = self::static_limit();
        if ((int) $worker->slot > $static) {
            return ['state' => 'draining'] + $out;
        }
        if ((int) $worker->startsat > $now) {
            return ['state' => 'notyet', 'wait' => (int) $worker->startsat - $now] + $out;
        }
        if ((int) $worker->slot > $effective['limit']) {
            $until = (int) ($effective['guard']['until'] ?? 0);

            return ['state' => 'guard', 'wait' => max(1, min(300, $until - $now))] + $out;
        }

        return ['state' => self::ADMITTED] + $out;
    }

    /**
     * Whether a worker may claim a sitting now: the server's admission says admitted (#184, re-audit 08.12.2026: one
     * authoritative decision — until 0.7.98 this was a second, looser reading that ignored the planned start and a
     * stale row).
     *
     * @param string $workerid The worker.
     * @return bool A worker the registry does not know: true, as before — job_claim and the heartbeat register it
     *     first; nothing is handed to it before that.
     */
    public static function may_claim(string $workerid): bool {
        $state = self::admission($workerid)['state'];

        return $state === self::ADMITTED || $state === 'unknown';
    }

    /**
     * How long a worker still waits before it may claim: its planned start, as the server holds it (order of
     * 01.12.2026 §2.2, #184). Server-side and authoritative: until 0.7.92 only the worker kept to its start, and its
     * own delay was capped at an hour — a start planned 9490 s ahead (CLARA 30.11.2026) claimed after 3600 s. A worker
     * the registry does not know (one started by hand) has no planned start.
     *
     * @param string $workerid The worker.
     * @param int $now The clock.
     * @return int Seconds; 0 when it may claim now.
     */
    public static function admission_wait(string $workerid, int $now): int {
        global $DB;

        $startsat = (int) $DB->get_field('local_catquizlab_worker', 'startsat', ['workerid' => $workerid]);

        return max(0, $startsat - $now);
    }

    /**
     * Note a change of the configured limit or the cap, and drain what is now above it.
     *
     * Called where settings are saved and by every launcher tick, so a value
     * set from the command line is noted too. Logged once per change.
     *
     * @return int Workers newly asked to stop.
     */
    public static function note_change(): int {
        $seen = (string) get_config('local_catquizlab', 'capacity_seen');
        $now = self::configured() . '|' . self::safety_cap();
        if ($seen !== $now) {
            [$from, $fromcap] = array_map('intval', explode('|', $seen !== '' ? $seen : $now) + [1 => 0]);
            set_config('capacity_seen', $now, 'local_catquizlab');
            if ($seen !== '') {
                run_log::record(0, run_log::CAPACITY_CHANGED, ['from' => $from, 'to' => self::configured(),
                    'capfrom' => $fromcap, 'cap' => self::safety_cap()]);
            }
        }

        return self::drain();
    }

    /**
     * The worker limit or its cap was changed in the admin settings: note it and drain (#124), and hint at the
     * database's readiness for the new number of slots (#182 AK06).
     *
     * The settings' change callback. A class method, not a function in lib.php: Moodle saves the settings before
     * it loads the plugins' lib.php, and with warm caches it does not load it at all on that request (#190 AK01,
     * found by Psalm), so a function there was not called and the change waited for the next launcher tick.
     *
     * @param string $fullname The setting's full name (unused).
     * @return void
     */
    public static function settings_updated(string $fullname = ''): void {
        self::note_change();
        // A hint after the change, never a block.
        try {
            $findings = db_readiness::evaluate(db_readiness::facts(), ['workers' => self::configured()]);
            $warns = array_column(array_filter($findings, static fn(array $f): bool => $f['status'] !== 'ok'
                && $f['status'] !== 'na' && in_array($f['key'], ['connections', 'coverage', 'hostmemory'], true)), 'text');
            if ($warns !== []) {
                \core\notification::warning(get_string('dbready:capacitywarn', 'local_catquizlab', implode(' ', $warns)));
            }
        } catch (\Throwable $e) {
            // A readiness that cannot be read is said on the readiness check, not here: the setting is saved regardless.
            debugging('Database readiness after a capacity change: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Configured, effective, live, starting, waiting, draining, above the limit, free — for one installation.
     *
     * @param int|null $now The clock.
     * @return array<mixed>
     */
    public static function snapshot(?int $now = null): array {
        $now = $now ?? time();
        $effective = self::effective($now);
        // The workers' states as the registry says them (R2, #184 AK03/AK05): the live ones each in one state —
        // playing, draining (asked to stop, not playing), waiting for their planned start, ready — and the overlaps of
        // the playing (asked to stop, begun before their planned start) apart; the same reading the progress page
        // shows. Above the limit: from the live workers' slots.
        $summary = worker_registry::summary($now);
        $counts = ['live' => $summary['live'], 'starting' => $summary['starting'], 'waiting' => $summary['waiting'],
            'draining' => $summary['draining'], 'playing' => $summary['playing'], 'ready' => $summary['ready'],
            'playingdraining' => $summary['playingdraining'], 'early' => $summary['early'], 'stale' => $summary['stale'],
            'orphanleases' => $summary['orphanleases'], 'guardwaiting' => $summary['guardwaiting'], 'above' => 0];
        foreach (worker_registry::live() as $worker) {
            if ((int) $worker->slot > $effective['limit']) {
                $counts['above']++;
            }
        }
        $free = max(0, $effective['limit'] - ($counts['live'] - $counts['above']));

        return $effective + $counts + [
            'free'  => $free,
            'text'  => self::describe($effective, $counts, $free),
            // One reading, one time (#162 AK1): every figure above is of this moment.
            'asof'  => gmdate('Y-m-d H:i:s', $now) . ' UTC',
            'guardview' => self::guard_view($effective, $now),
        ];
    }

    /**
     * The load guard as a person deciding about it needs to see it (#162 AK1, AK2, AK9, AK10).
     *
     * @param mixed[] $effective effective().
     * @param int $now The clock.
     * @return array<mixed>
     */
    public static function guard_view(array $effective, int $now): array {
        $component = 'local_catquizlab';
        $guard = $effective['guard'];
        $thresholds = self::guard_thresholds();
        $utc = static fn(int $t): string => $t > 0 ? gmdate('Y-m-d H:i:s', $t) . ' UTC' : '–';
        $refusal = self::release_refusal($guard, $now);
        $released = (array) ($guard['released'] ?? []);
        $causes = [];
        foreach ((array) $guard['causes'] as $cause => $n) {
            $causes[] = ['cause' => (string) $cause, 'n' => (int) $n];
        }

        return [
            'enabled' => $thresholds['enabled'],
            'throttled' => !empty($guard['throttled']),
            'counted' => get_string('loadguard:counted', $component, (object) [
                'failures' => (int) $guard['failures'], 'executions' => (int) $guard['executions'],
                'share' => (int) round(100 * (float) $guard['share']), 'from' => $utc((int) ($guard['since'] ?? 0)),
                'checked' => $utc((int) ($guard['checked'] ?? 0)),
            ]),
            'causes' => $causes,
            'thresholds' => get_string('loadguard:thresholds', $component, (object) [
                'minfailures' => $thresholds['minfailures'], 'share' => (int) round(100 * $thresholds['share']),
                'window' => (int) round($thresholds['window'] / 60), 'cooldown' => (int) round($thresholds['cooldown'] / 60),
            ]),
            // The share is of the guard's own count, not of sittings or people (#162 AK10).
            'denominator' => get_string('loadguard:denominator', $component),
            'until' => $utc((int) $guard['until']),
            'limits' => get_string('loadguard:limits', $component, (object) ['configured' => $effective['configured'],
                'cap' => $effective['cap'] > 0 ? $effective['cap'] : '–', 'limit' => $effective['limit'],
                'halved' => !empty($guard['throttled']) ? max(1, intdiv($effective['cap'] > 0
                    ? min($effective['configured'], $effective['cap']) : $effective['configured'], 2)) : '–']),
            'released' => $released === [] ? '' : get_string('loadguard:lastrelease', $component, (object) [
                'at' => $utc((int) $released['at']), 'reason' => (string) ($released['reason'] ?? ''),
                'probation' => $utc((int) ($released['probation'] ?? 0)),
            ]),
            'canrelease' => $refusal === '' && has_capability('moodle/site:config', \context_system::instance()),
            'refusal' => $refusal === 'retripped' ? get_string(
                'loadguard:retripped',
                $component,
                $utc((int) $guard['noreleaseuntil'])
            ) : '',
            'sesskey' => sesskey(),
            // The guard's count taken apart and the native load indicators (#189 AK03/AK04): for operators, diagnostic.
            'native' => has_capability('local/catquizlab:execute', \context_system::instance())
                ? self::native_view($guard, $thresholds, $now) : null,
            'url' => (new \moodle_url('/local/catquizlab/operations.php'))->out(false),
            'settingsurl' => (new \moodle_url('/admin/settings.php', ['section' => registry::SETTINGS_SECTION]))->out(false),
        ];
    }

    /**
     * The native load indicators and the guard's count taken apart, in words (#189 AK03/AK04): load, PHP CPU time, the
     * database and the guard's timeouts and failures, each apart, each with its unit, scope and age. Diagnostic: the
     * guard and the claim read none of it.
     *
     * @param mixed[] $guard load_guard().
     * @param mixed[] $thresholds guard_thresholds().
     * @param int $now The clock.
     * @return array{load: string, cost: string, db: string, age: string, events: string, executions: string,
     *     open: string, small: string, answers: string, counted: string}
     */
    public static function native_view(array $guard, array $thresholds, int $now): array {
        $component = 'local_catquizlab';
        $start = native_telemetry::start();
        // Taken centrally, at most every guard_metrics::TTL seconds (0.8.0, #189 AK04): not per view. Kept under the
        // release's own time, not the guard's window start, which moves with every evaluation (2026120900).
        $released = (array) ($guard['released'] ?? []);
        $counted = guard_metrics::cached(
            (int) $thresholds['window'],
            (int) $thresholds['minfailures'],
            (int) ($released['at'] ?? 0),
            $now
        );
        $metrics = $counted['metrics'];
        $snapshot = native_telemetry::snapshot($now);
        $cost = native_telemetry::since($start);
        $state = static fn(string $status): string => get_string('native:status' . $status, $component);
        $number = static fn(?float $value): string => $value === null ? '–' : format_float($value, 2);
        $load = (array) $snapshot['load'];
        $db = (array) $snapshot['db'];
        $time = static fn(int $at): string => $at > 0 ? gmdate('H:i:s', $at) . ' UTC' : '–';
        if ($metrics === null) {
            // Nothing counted for this window: unknown, not zero (2026120900, #189 AK04).
            $events = get_string('loadguard:eventsunknown', $component);
            $executions = get_string('loadguard:executionsunknown', $component);
        } else {
            $e = $metrics['events'];
            $x = $metrics['executions'];
            $events = get_string('loadguard:events', $component, (object) ['capacity' => $e['capacity'],
                'failed' => $e['failedcapacity'], 'recovered' => $e['recoveredcapacity'], 'ended' => $e['ended'],
                'share' => (int) round(100 * $e['share'])]);
            $executions = get_string('loadguard:executions', $component, (object) ['withcapacity' => $x['withcapacity'],
                'ended' => $x['ended'], 'failed' => $x['failedcapacity'], 'recoveredonly' => $x['recoveredonly'],
                'share' => $x['share'] === null ? '–' : (int) round(100 * $x['share']) . ' %']);
        }
        if ($counted['status'] === guard_metrics::CHANGED) {
            $line = get_string('loadguard:countchanged', $component);
        } else if ($metrics === null) {
            $line = $counted['error'] !== ''
                ? get_string('loadguard:notcountedfailed', $component, (object) [
                    'attempted' => $time($counted['attempted']), 'error' => $counted['error']])
                : get_string('loadguard:notcounted', $component, '–');
        } else {
            $line = get_string('loadguard:countcentral', $component, (object) [
                'measured' => $time($counted['measured']), 'age' => $counted['age'],
                'minutes' => (int) round($counted['window'] / 60), 'ms' => $number($counted['ms']),
                'queries' => $counted['queries'] ?? '?',
                'error' => $counted['status'] === guard_metrics::FAILED ? ' ' . get_string(
                    'loadguard:countfailed',
                    $component,
                    (object) ['attempted' => $time($counted['attempted']), 'error' => $counted['error'],
                        'measured' => $time($counted['measured'])]
                ) : '',
            ]);
        }

        return [
            'load' => ($load['status'] ?? '') === native_telemetry::OK ? get_string('native:load', $component, (object) [
                'one' => $number($load['one']), 'five' => $number($load['five']), 'fifteen' => $number($load['fifteen']),
            ]) : get_string('native:loadmissing', $component, $state((string) ($load['status'] ?? 'unknown'))),
            'cost' => get_string('native:cost', $component, (object) [
                'user' => $cost['cpustatus'] === native_telemetry::OK ? $number($cost['userms']) : $state($cost['cpustatus']),
                'system' => $cost['cpustatus'] === native_telemetry::OK ? $number($cost['systemms']) : '–',
                'wall' => $number($cost['wallms']),
                'memory' => $cost['memory'] === null ? '–' : display_size($cost['memory']),
                'peak' => $cost['peak'] === null ? '–' : display_size($cost['peak']),
            ]),
            'db' => ($db['status'] ?? '') === native_telemetry::OK ? get_string('native:db', $component, (object) [
                'scope' => (string) $db['scope'], 'connections' => $db['connections'] ?? '?',
                'max' => $db['maxconnections'] ?? '?',
                'measured' => (int) $db['measured'] > 0 ? gmdate('H:i:s', (int) $db['measured']) . ' UTC' : '–',
            ]) : get_string('native:dbmissing', $component, $state((string) ($db['status'] ?? 'unknown'))),
            'age' => $snapshot['measured'] > 0 ? get_string('native:age', $component, (object) [
                'measured' => gmdate('H:i:s', $snapshot['measured']) . ' UTC', 'age' => $snapshot['age'],
                'source' => $snapshot['source'],
            ]) : get_string('native:agenone', $component),
            'events' => $events,
            'executions' => $executions,
            'open' => $metrics !== null && $metrics['open'] > 0 ? get_string('loadguard:open', $component, $metrics['open'])
                : '',
            'small' => $metrics !== null && $metrics['small'] ? get_string('loadguard:small', $component) : '',
            'answers' => get_string('loadguard:answers', $component),
            'counted' => $line,
        ];
    }

    /**
     * The snapshot in words: one line, and the reason for a limit below the configured one.
     *
     * @param mixed[] $effective The effective limit.
     * @param mixed[] $counts The worker counts.
     * @param int $free Free slots.
     * @return array{line: string, why: string, slots: string}
     */
    protected static function describe(array $effective, array $counts, int $free): array {
        $component = 'local_catquizlab';
        $line = get_string('capacity:line', $component, (object) [
            'configured' => $effective['configured'], 'limit' => $effective['limit'], 'live' => $counts['live'],
            'playing' => $counts['playing'], 'starting' => $counts['starting'], 'waiting' => $counts['waiting'],
            'draining' => $counts['draining'], 'ready' => $counts['ready'] ?? 0, 'free' => $free,
            'guardwaiting' => $counts['guardwaiting'] ?? 0,
        ]) . ' ' . get_string('capacity:overlaps', $component, (object) [
            'playingdraining' => $counts['playingdraining'] ?? 0, 'early' => $counts['early'] ?? 0,
            'stale' => $counts['stale'] ?? 0, 'orphanleases' => $counts['orphanleases'] ?? 0,
        ]);
        $why = '';
        if ($effective['by'] === 'cap') {
            $why = get_string('capacity:bycap', $component, $effective['cap']);
        } else if ($effective['by'] === 'loadguard') {
            $guard = $effective['guard'];
            $why = get_string('capacity:byguard', $component, (object) [
                'failures' => $guard['failures'], 'executions' => $guard['executions'],
                'share' => (int) round($guard['share'] * 100), 'causes' => implode(', ', array_keys($guard['causes'])),
                'until' => userdate($guard['until'], get_string('strftimetime', 'langconfig')),
                'minutes' => (int) round(self::guard_thresholds()['window'] / 60),
            ]);
        }
        if ($counts['above'] > 0) {
            $why = trim($why . ' ' . get_string('capacity:above', $component, $counts['above']));
        }

        // What a slot costs the web server (#124): said beside the figures, every time, not only when it hurts.
        return ['line' => $line, 'why' => $why, 'slots' => get_string('capacity:slotsexplain', $component)];
    }
}
