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
 * A sitting the lab failed or queued again while the host had completed its engine attempt: collected by the server,
 * not played again (order of 01.12.2026 §3; #173, #174, #175, #179).
 *
 * CLARA run 128 (30.11.2026): ten sittings failed with three tries each and no trace, their bound engine attempts
 * complete on the host — nine closed by the host's time limit, one at "no more questions". Nothing looked at them
 * again: the lease recovery collects only a sitting whose lease lapsed, recover_traces lists only traces given up,
 * and a failure report was retried or failed whatever the host held. Their engine person parameters stayed, and
 * counted towards the population guard for good.
 *
 * Here the server reads what the host holds and collects it, the same way the collector does after a finished report:
 * - before a retry or an abandon (attempt_scheduler::apply_retry(), ::hold()), with the sitting's lock held;
 * - on the pipeline tick, for sittings that failed or were queued again after the sweep was first armed (sweep());
 *   historical ones are never touched by it;
 * - for historical ones, only through cli/reconcile_hosts.php: a dry run by default, applied to sittings named one by
 *   one with the engine attempt the operator approved (apply()).
 * Only a sitting bound to its engine attempt is collected: the bound attempt of the sitting's account on the run's
 * activity, not retired by a decision, complete on the host, its question usage the activity's (component and
 * context), no lease held. How it ended the completion contract says, as for every collection: a regular end is a
 * result, a time limit a technical end kept as a diagnosis and never a result (result_validity). The person's
 * engine parameters go only after the trace is stored (attempt_collector::collect()). Nothing is played, requeued or
 * deleted; a sitting whose trace was given up belongs to cli/recover_traces.php.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class host_reconciliation {
    /** @var string Proposed action: collect the bound, complete engine attempt. */
    public const COLLECT = 'collect';

    /** @var string Proposed action: nothing (the reason says why). */
    public const NONE = 'none';

    /** @var string Config key: from when the sweep looks at sittings (set on its first run, never moved back). */
    public const SINCE = 'reconcile_since';

    /** @var int Sittings the sweep looks at per tick. */
    public const SWEEP_LIMIT = 25;

    /**
     * What the server would do with a sitting now, writing nothing.
     *
     * @param int $sittingid The sitting.
     * @param int|null $now The clock.
     * @param bool $ending Called by the execution being ended, with the sitting's lock held (before a retry or an
     *     abandon): its status is still "running" and its lease may still run.
     * @return array{sitting: int, action: string, reason: string, engineattemptid: int, status: int, tries: int,
     *     host: ?array, outcome: string, verdict: ?string, technical: string, defects: string[]}
     */
    public static function assess(int $sittingid, ?int $now = null, bool $ending = false): array {
        global $DB;

        $now = $now ?? time();
        $out = ['sitting' => $sittingid, 'action' => self::NONE, 'reason' => '', 'engineattemptid' => 0, 'status' => -1,
            'tries' => 0, 'host' => null, 'outcome' => '', 'verdict' => null, 'technical' => '', 'defects' => []];
        $sitting = $DB->get_record(
            'local_catquizlab_attempt',
            ['id' => $sittingid],
            'id, runid, status, tries, engineattemptid, leaseexpires'
        );
        if (!$sitting) {
            return ['reason' => engine_identity::SITTING_NOT_FOUND] + $out;
        }
        $out['status'] = (int) $sitting->status;
        $out['tries'] = (int) $sitting->tries;
        $out['engineattemptid'] = (int) ($sitting->engineattemptid ?? 0);
        $open = [attempt_scheduler::STATUS_FAILED, attempt_scheduler::STATUS_QUEUED];
        if ($ending) {
            $open[] = attempt_scheduler::STATUS_RUNNING;
        }
        if (!in_array($out['status'], $open, true)) {
            return ['reason' => 'status:' . $out['status']] + $out;
        }
        if (!$ending && (int) $sitting->leaseexpires > $now) {
            return ['reason' => 'leased'] + $out;
        }
        if ($out['engineattemptid'] <= 0) {
            // An unbound sitting's attempt is the account's only one at best: not identity enough to collect it here.
            return ['reason' => 'not-bound'] + $out;
        }
        if (in_array($out['engineattemptid'], engine_identity::retired($sittingid), true)) {
            return ['reason' => engine_identity::RETIRED] + $out;
        }
        if (attempt_scheduler::gave_up_trace($sittingid)) {
            return ['reason' => 'trace-given-up'] + $out;
        }
        $target = engine_identity::for_collection($sittingid, $out['engineattemptid']);
        if ((int) $target['id'] <= 0) {
            return ['reason' => (string) $target['reason']] + $out;
        }
        $usage = self::usage_of($sitting);
        if ($usage !== '') {
            return ['reason' => $usage] + $out;
        }
        $preview = attempt_collector::preview($sittingid, $out['engineattemptid'], 'reconciliation-dry-run');
        $out['host'] = ['state' => $preview['state'], 'answered' => $preview['answered']];
        $out['defects'] = $preview['defects'];
        $out['verdict'] = $preview['completion']['class'] ?? null;
        $out['technical'] = (string) ($preview['completion']['technical'] ?? '');
        $out['outcome'] = $preview['collectable'] ? 'collected-' . $out['verdict'] : 'trace-pending';

        return ['action' => self::COLLECT] + $out;
    }

    /**
     * The sittings of a run the reconciliation looks at (failed or queued, bound), each assessed.
     *
     * @param int $runid The run.
     * @return array[] assess() per sitting, by sitting id.
     */
    public static function inventory(int $runid): array {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal(
            [attempt_scheduler::STATUS_FAILED, attempt_scheduler::STATUS_QUEUED],
            SQL_PARAMS_NAMED,
            'st'
        );
        $ids = $DB->get_fieldset_select(
            'local_catquizlab_attempt',
            'id',
            "runid = :runid AND status {$insql} AND engineattemptid > 0",
            ['runid' => $runid] + $params
        );
        $out = [];
        foreach ($ids as $id) {
            $out[(int) $id] = self::assess((int) $id);
        }
        ksort($out);

        return $out;
    }

    /**
     * Collect one sitting an operator approved, by its engine attempt (cli/reconcile_hosts.php --apply).
     *
     * @param int $sittingid The sitting.
     * @param int $engineattemptid The engine attempt the operator approved; anything else is refused.
     * @param string $note Why, in a few words (required).
     * @param int $userid Who applies it.
     * @return array{ok: bool, changed: bool, reason: string, status: int, verdict: ?string}
     */
    public static function apply(int $sittingid, int $engineattemptid, string $note, int $userid = 0): array {
        $refuse = static fn(string $why): array => ['ok' => false, 'changed' => false, 'reason' => $why, 'status' => -1,
            'verdict' => null];
        if (trim($note) === '') {
            return $refuse('no-note');
        }
        [$had, $answer] = sitting_lock::run(
            $sittingid,
            sitting_lock::REPORT_WAIT,
            static function () use ($sittingid, $engineattemptid, $note, $userid, $refuse): array {
                $state = self::assess($sittingid);
                if ($state['action'] !== self::COLLECT) {
                    // Collected already (a second call), or no longer what was approved: nothing changes.
                    return ['ok' => $state['status'] >= 0 && str_starts_with($state['reason'], 'status:'),
                        'changed' => false, 'reason' => $state['reason'], 'status' => $state['status'], 'verdict' => null];
                }
                if ($state['engineattemptid'] !== $engineattemptid) {
                    return $refuse('not-the-approved-engine-attempt');
                }

                return self::collect($sittingid, $state, 'reconcile-cli', \core_text::substr(trim($note), 0, 255), $userid);
            }
        );

        return $had ? $answer : $refuse('busy');
    }

    /**
     * Before a retry or an abandon, with the sitting's lock held: a complete, bound engine attempt is collected
     * instead of the sitting being played again.
     *
     * @param int $sittingid The sitting.
     * @param string $why What was about to happen (retry, abandon, hold:<code>), for the record.
     * @return bool Whether it was collected (or now waits for its trace) and the caller is to do nothing more.
     */
    public static function before_retry(int $sittingid, string $why): bool {
        try {
            $state = self::assess($sittingid, null, true);
        } catch (\dml_exception $e) {
            // The server could not be asked: nothing decided here, the retry goes on as before (#173 AK09).
            return false;
        }
        if ($state['action'] !== self::COLLECT) {
            return false;
        }
        self::collect($sittingid, $state, 'reconcile-before-' . explode(':', $why)[0], $why, 0);

        return true;
    }

    /**
     * The pipeline tick's look: failed or queued sittings bound to a complete engine attempt, changed since the sweep
     * was first armed. On its first run it arms itself and looks at nothing older (historical data: CLI only).
     *
     * @param int|null $now The clock.
     * @return array{since: int, looked: int, collected: int}
     */
    public static function sweep(?int $now = null): array {
        global $DB;

        $now = $now ?? time();
        $since = get_config('local_catquizlab', self::SINCE);
        if ($since === false || $since === '' || !is_numeric($since)) {
            set_config(self::SINCE, $now, 'local_catquizlab');

            return ['since' => $now, 'looked' => 0, 'collected' => 0];
        }
        $since = (int) $since;
        if (!$DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            return ['since' => $since, 'looked' => 0, 'collected' => 0];
        }
        [$insql, $params] = $DB->get_in_or_equal(
            [attempt_scheduler::STATUS_FAILED, attempt_scheduler::STATUS_QUEUED],
            SQL_PARAMS_NAMED,
            'st'
        );
        // Read with get_records_sql(), not get_fieldset_sql(): only the former takes a limit (the latter drops it silently).
        $ids = array_keys($DB->get_records_sql(
            "SELECT a.id
               FROM {local_catquizlab_attempt} a
               JOIN {adaptivequiz_attempt} h ON h.id = a.engineattemptid
              WHERE a.status {$insql} AND a.engineattemptid > 0 AND a.timemodified >= :since AND a.leaseexpires <= :now
                AND h.attemptstate = :complete
           ORDER BY a.id",
            $params + ['since' => $since, 'now' => $now, 'complete' => 'complete'],
            0,
            self::SWEEP_LIMIT
        ));
        $collected = 0;
        foreach ($ids as $id) {
            [$had, $done] = sitting_lock::run((int) $id, 0, static function () use ($id, $now): bool {
                $state = self::assess((int) $id, $now);
                if ($state['action'] !== self::COLLECT) {
                    return false;
                }
                self::collect((int) $id, $state, 'reconcile-sweep', 'sweep', 0);

                return true;
            });
            $collected += $had && $done ? 1 : 0;
        }

        return ['since' => $since, 'looked' => count($ids), 'collected' => $collected];
    }

    /**
     * Collect, with the lock held and the state just assessed; record what was done.
     *
     * @param int $sittingid The sitting.
     * @param array $state assess() of it, action COLLECT.
     * @param string $source The path (reconcile-cli, reconcile-sweep, reconcile-before-…), kept with the verdict.
     * @param string $note The operator's note, or what was about to happen.
     * @param int $userid Who applied it (0: the server on its own).
     * @return array{ok: bool, changed: bool, reason: string, status: int, verdict: ?string}
     */
    protected static function collect(int $sittingid, array $state, string $source, string $note, int $userid): array {
        global $DB;

        $runid = (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $sittingid]);
        attempt_history::record($sittingid, attempt_history::HOST_RECONCILED, [
            'tryno' => $state['tries'],
            'engineattemptid' => $state['engineattemptid'],
            'reasoncode' => $source,
            'executionid' => 0,
            'detail' => get_string('history:hostreconciled', 'local_catquizlab', (object) [
                'engine' => $state['engineattemptid'],
                'answered' => (int) ($state['host']['answered'] ?? 0),
                'verdict' => (string) ($state['verdict'] ?? '?'),
                'note' => $note,
            ]),
            'extra' => ['reconciliation' => ['source' => $source, 'note' => $note, 'userid' => $userid,
                'before' => ['status' => $state['status'], 'tries' => $state['tries']], 'expected' => $state['outcome']],
                'server' => engine_identity::snapshot($sittingid, $source)],
        ]);
        $collected = attempt_scheduler::collect_or_hold($sittingid, '', $state['engineattemptid'], [], $source);
        attempt_history::record($sittingid, $collected ? attempt_history::COLLECTED : attempt_history::TRACE_PENDING, [
            'tryno' => $state['tries'],
            'engineattemptid' => $state['engineattemptid'],
            'executionid' => 0,
            'detail' => get_string(
                $collected ? 'history:hostreconcilecollected' : 'history:hostreconciletracepending',
                'local_catquizlab',
                (int) ($state['host']['answered'] ?? 0)
            ),
        ]);
        if ($runid > 0) {
            run_lifecycle::attempt_finished($runid);
        }
        $status = (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $sittingid]);
        $verdict = json_decode(
            (string) $DB->get_field('local_catquizlab_attempt', 'completionjson', ['id' => $sittingid]),
            true
        )['class'] ?? null;

        return ['ok' => true, 'changed' => true, 'reason' => '', 'status' => $status, 'verdict' => $verdict];
    }

    /**
     * Whether the bound attempt's question usage is the run's activity's (component and context), '' when it is.
     *
     * @param \stdClass $sitting The sitting (id, runid, engineattemptid).
     * @return string '' or why not.
     */
    protected static function usage_of(\stdClass $sitting): string {
        global $DB;

        $qubaid = (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['id' => (int) $sitting->engineattemptid]);
        $usage = $qubaid > 0 ? $DB->get_record('question_usages', ['id' => $qubaid], 'id, contextid, component') : false;
        if (!$usage) {
            // An engine attempt the host completed without a usage: the collector says the trace is missing (#138).
            return '';
        }
        if ((string) $usage->component !== 'mod_adaptivequiz') {
            return 'quba-foreign-component';
        }
        $cmid = (int) $DB->get_field('local_catquizlab_run', 'testcmid', ['id' => (int) $sitting->runid]);
        $context = $cmid > 0 ? \context_module::instance($cmid, IGNORE_MISSING) : false;
        if (!$context) {
            return 'quba-context-unknown';
        }

        return (int) $usage->contextid === (int) $context->id ? '' : 'quba-foreign-context';
    }
}
