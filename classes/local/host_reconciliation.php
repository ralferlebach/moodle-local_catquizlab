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
 * - on the pipeline tick, for sittings created after the sweep was first armed (sweep(), by id since 0.7.93, fair
 *   with a cursor); historical ones are never touched by it;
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
     * @var string Config key: the highest sitting id when the sweep was armed. Only sittings above it are swept
     *     (0.7.93): until 0.7.92 a time since which a sitting was modified, so an old sitting changed for any other
     *     reason fell into the sweep. Older ones only through the CLI, named one by one.
     */
    public const SINCE_ID = 'reconcile_since_id';

    /** @var string Config key: the last sitting id the sweep looked at; it goes on above it, round and round. */
    public const CURSOR = 'reconcile_cursor';

    /** @var string before_retry(): collected, or now waiting for its trace — the caller does nothing more. */
    public const DONE = 'done';

    /** @var string before_retry(): nothing to collect — the caller goes on as it would. */
    public const GO_ON = 'go-on';

    /** @var string before_retry(): the host could not be read — not played again on a guess (the caller holds it). */
    public const UNKNOWN = 'unknown';

    /**
     * @var array<string, callable> Faults a test injects (order of 01.12.2026 §3.1): 'assess' runs before the host
     *     is read in before_retry() (a database that cannot be read).
     */
    protected static array $faults = [];

    /**
     * Inject a fault, for a test. Refused outside PHPUnit and Behat.
     *
     * @param string $fault 'assess'.
     * @param callable|null $fn What happens there (it may throw); null takes the fault away.
     * @return void
     */
    public static function simulate(string $fault, ?callable $fn): void {
        if (!(defined('PHPUNIT_TEST') && PHPUNIT_TEST) && !(defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING)) {
            throw new \coding_exception('simulate() is for tests only.');
        }
        if ($fn === null) {
            unset(self::$faults[$fault]);
        } else {
            self::$faults[$fault] = $fn;
        }
    }

    /**
     * What the server would do with a sitting now, writing nothing.
     *
     * @param int $sittingid The sitting.
     * @param int|null $now The clock.
     * @param bool $ending Called by the execution being ended, with the sitting's lock held (before a retry or an
     *     abandon): its status is still "running" and its lease may still run.
     * @return array{sitting: int, action: string, reason: string, engineattemptid: int, status: int, tries: int,
     *     host: ?array<mixed>, outcome: string, verdict: ?string, technical: string, defects: string[]}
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
        // Ended by the host for a new start ("Discard and start again" cut off before the attempt was retired): a
        // decision under way, not an end to collect (order of 01.12.2026 §3.1). Discarding again completes it.
        if ((string) $DB->get_field('adaptivequiz_attempt', 'stopcode', ['id' => $out['engineattemptid']]) === 'restarted') {
            return ['reason' => 'host-restarted'] + $out;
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
     * @return array<array<mixed>> assess() per sitting, by sitting id.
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
     * A host that cannot be read decides nothing in favour of playing again (order of 01.12.2026 §3.1, 0.7.93): until
     * 0.7.92 the retry went on, so a sitting whose engine attempt was complete could be administered again. Now the
     * caller holds it (UNKNOWN), and the sweep or an operator looks again.
     *
     * @param int $sittingid The sitting.
     * @param string $why What was about to happen (retry, abandon, hold:<code>), for the record.
     * @return string DONE (collected or waiting for its trace: the caller does nothing more), GO_ON or UNKNOWN.
     */
    public static function before_retry(int $sittingid, string $why): string {
        try {
            if (isset(self::$faults['assess'])) {
                (self::$faults['assess'])($sittingid);
            }
            $state = self::assess($sittingid, null, true);
            if ($state['action'] !== self::COLLECT) {
                return self::GO_ON;
            }
            self::collect($sittingid, $state, 'reconcile-before-' . explode(':', $why)[0], $why, 0);
        } catch (\dml_exception $e) {
            return self::UNKNOWN;
        }

        return self::DONE;
    }

    /**
     * Whether both anchors of the sweep can be used: a time after 1970 and an id, as plain numbers.
     *
     * @param string $since The time.
     * @param string $sinceid The id.
     * @return bool
     */
    protected static function anchored(string $since, string $sinceid): bool {
        return ctype_digit($since) && (int) $since > 0 && ctype_digit($sinceid);
    }

    /**
     * Arm the sweep: the time and the id belong together and are decided together, under one lock and in one commit (#213).
     *
     * What is valid stays. A missing or unusable one is made from the other, so that the line between historical and new
     * sittings is not moved:
     * - neither: what exists now is historical;
     * - the time only: historical is what was created up to it;
     * - the id only: the id decides alone; the time is that of the first sitting above it, or now.
     *
     * The id is what the sweep goes by. A repair is recorded, with what stood there.
     *
     * @param int $now The clock.
     * @return array{since: int, sinceid: int}
     */
    protected static function arm(int $now): array {
        global $DB;

        return kept_state::alone(self::SINCE, static function () use ($DB, $now): array {
            $since = kept_state::read(self::SINCE);
            $sinceid = kept_state::read(self::SINCE_ID);
            if (self::anchored($since, $sinceid)) {
                // Another tick was first.
                return ['since' => (int) $since, 'sinceid' => (int) $sinceid];
            }
            $time = ctype_digit($since) && (int) $since > 0 ? (int) $since : null;
            $id = ctype_digit($sinceid) ? (int) $sinceid : null;
            if ($id === null) {
                $id = (int) ($time === null
                    ? $DB->get_field_sql('SELECT MAX(id) FROM {local_catquizlab_attempt}')
                    : $DB->get_field_sql(
                        'SELECT MAX(id) FROM {local_catquizlab_attempt} WHERE timecreated <= :time',
                        ['time' => $time]
                    ));
            }
            if ($time === null) {
                $first = $since === '' && $sinceid === '' ? 0 : (int) $DB->get_field_sql(
                    'SELECT MIN(timecreated) FROM {local_catquizlab_attempt} WHERE id > :id',
                    ['id' => $id]
                );
                $time = $first > 0 ? min($first, $now) : $now;
            }
            $transaction = $DB->start_delegated_transaction();
            kept_state::put(self::SINCE, $time);
            kept_state::put(self::SINCE_ID, $id);
            $transaction->allow_commit();
            if ($since !== '' || $sinceid !== '') {
                run_log::record(0, run_log::RECONCILE_ANCHOR, ['found' => \core_text::substr($since, 0, 40),
                    'foundid' => \core_text::substr($sinceid, 0, 40), 'since' => $time, 'sinceid' => $id]);
            }

            return ['since' => $time, 'sinceid' => $id];
        });
    }

    /**
     * The pipeline tick's look: failed or queued sittings bound to a complete engine attempt, created after the sweep
     * was armed; and collected sittings whose engine parameters are still to go (attempt_collector::resume_cleanup()).
     * On its first run it arms itself and looks at nothing older (historical data: CLI only).
     *
     * Fair and bounded (order of 01.12.2026 §3.1, 0.7.93): at most SWEEP_LIMIT sittings per tick, from a cursor that
     * goes on above the last one looked at and starts again from the beginning when it reaches the end. Until 0.7.92
     * every tick took the lowest 25 ids: 25 sittings that could not be collected (retired, another account, a lock
     * held, the trace given up) kept every higher one out for good. What was not collected says why (skipped).
     *
     * @param int|null $now The clock.
     * @return array{since: int, sinceid: int, looked: int, collected: int, skipped: array<int, string>, cursor: int,
     *     cleaned: int}
     */
    public static function sweep(?int $now = null): array {
        global $DB;

        $now = $now ?? time();
        $out = ['since' => 0, 'sinceid' => 0, 'looked' => 0, 'collected' => 0, 'skipped' => [], 'cursor' => 0,
            'cleaned' => 0];
        $since = (string) get_config('local_catquizlab', self::SINCE);
        $sinceid = (string) get_config('local_catquizlab', self::SINCE_ID);
        if (!self::anchored($since, $sinceid)) {
            // Armed, and nothing looked at in the same tick.
            return self::arm($now) + $out;
        }
        $out['since'] = (int) $since;
        $out['sinceid'] = (int) $sinceid;
        if (!$DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            return $out;
        }
        $out['cleaned'] = attempt_collector::resume_cleanup($now, self::SWEEP_LIMIT);
        [$insql, $params] = $DB->get_in_or_equal(
            [attempt_scheduler::STATUS_FAILED, attempt_scheduler::STATUS_QUEUED],
            SQL_PARAMS_NAMED,
            'st'
        );
        $cursor = max((int) get_config('local_catquizlab', self::CURSOR), $out['sinceid']);
        $select = static function (int $after) use ($DB, $insql, $params, $now): array {
            // Read with get_records_sql(), not get_fieldset_sql(): only the former takes a limit.
            return array_map('intval', array_keys($DB->get_records_sql(
                "SELECT a.id
                   FROM {local_catquizlab_attempt} a
                   JOIN {adaptivequiz_attempt} h ON h.id = a.engineattemptid
                  WHERE a.id > :after AND a.status {$insql} AND a.engineattemptid > 0 AND a.leaseexpires <= :now
                    AND h.attemptstate = :complete
               ORDER BY a.id",
                $params + ['after' => $after, 'now' => $now, 'complete' => 'complete'],
                0,
                self::SWEEP_LIMIT
            )));
        };
        $ids = $select($cursor);
        if (count($ids) < self::SWEEP_LIMIT && $cursor > $out['sinceid']) {
            // The end reached: start again from the beginning, without the ones just taken.
            $ids = array_values(array_unique(array_merge($ids, array_slice(
                array_diff($select($out['sinceid']), $ids),
                0,
                self::SWEEP_LIMIT - count($ids)
            ))));
        }
        $last = $out['sinceid'];
        foreach ($ids as $id) {
            [$had, $reason] = sitting_lock::run($id, 0, static function () use ($id, $now): string {
                $state = self::assess($id, $now);
                if ($state['action'] !== self::COLLECT) {
                    return $state['reason'];
                }
                self::collect($id, $state, 'reconcile-sweep', 'sweep', 0);

                return '';
            });
            if ($had && $reason === '') {
                $out['collected']++;
            } else {
                $out['skipped'][$id] = $had ? $reason : 'locked';
            }
            $last = $id;
        }
        // The cursor: the last one looked at when the batch was full, else the beginning again.
        $out['cursor'] = count($ids) >= self::SWEEP_LIMIT ? $last : $out['sinceid'];
        kept_state::put(self::CURSOR, $out['cursor']);
        $out['looked'] = count($ids);
        // What the tick did, as one structured event (#176): ids and reason codes only, no answers, no names.
        if ($out['collected'] > 0 || $out['skipped'] !== [] || $out['cleaned'] > 0) {
            run_log::record(0, run_log::RECONCILE_SWEEP, ['looked' => $out['looked'], 'collected' => $out['collected'],
                'skipped' => $out['skipped'], 'cleaned' => $out['cleaned'], 'cursor' => $out['cursor'],
                'sinceid' => $out['sinceid']]);
        }

        return $out;
    }

    /**
     * Collect, with the lock held and the state just assessed; record what was done.
     *
     * @param int $sittingid The sitting.
     * @param mixed[] $state assess() of it, action COLLECT.
     * @param string $source The path (reconcile-cli, reconcile-sweep, reconcile-before-…), kept with the verdict.
     * @param string $note The operator's note, or what was about to happen.
     * @param int $userid Who applied it (0: the server on its own).
     * @return array{ok: bool, changed: bool, reason: string, status: int, verdict: ?string}
     */
    protected static function collect(int $sittingid, array $state, string $source, string $note, int $userid): array {
        global $DB;

        // Confirmed again just before the write, with the sitting's lock held (order of 01.12.2026 §3.1): still the
        // status assessed, still bound to the same engine attempt, not retired since, the account's attempt on the
        // activity. Anything else: nothing written.
        $now = $DB->get_record('local_catquizlab_attempt', ['id' => $sittingid], 'id, runid, status, engineattemptid');
        if (
            !$now || (int) $now->status !== (int) $state['status']
                || (int) $now->engineattemptid !== (int) $state['engineattemptid']
                || in_array((int) $state['engineattemptid'], engine_identity::retired($sittingid), true)
                || (int) engine_identity::for_collection($sittingid, (int) $state['engineattemptid'])['id'] <= 0
        ) {
            return ['ok' => false, 'changed' => false, 'reason' => 'changed-since-assessed',
                'status' => $now ? (int) $now->status : -1, 'verdict' => null];
        }
        $runid = (int) $now->runid;
        $collected = attempt_scheduler::collect_or_hold($sittingid, '', $state['engineattemptid'], [], $source);
        // Recorded after the collection, with its outcome (0.7.93): until 0.7.92 "reconciled" was written first, so
        // a collection that then failed left a reconciliation in the history that had not happened. The sitting's new
        // status is the guard against a second record: assess() takes only a failed or queued one again.
        $status = (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $sittingid]);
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
                'before' => ['status' => $state['status'], 'tries' => $state['tries']], 'expected' => $state['outcome'],
                'outcome' => $collected ? 'collected' : 'trace-pending', 'status' => $status],
                'server' => engine_identity::snapshot($sittingid, $source)],
        ]);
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
        $why = engine_identity::usage_belongs($qubaid, (int) $sitting->runid);

        // An engine attempt the host completed without a usage: the collector says the trace is missing (#138).
        return $why === 'quba-missing' ? '' : $why;
    }
}
