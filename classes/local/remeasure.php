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
 * Measuring sittings again that gave no result, from the first question (#215).
 *
 * Two kinds can be chosen: exhausted (failed for good) and technical (collected, but closed by the host's time limit or an
 * engine error). The sitting stays what it is — its run, person, twin and seeds —, so an item it meets again is answered as
 * before. What it held is kept in local_catquizlab_remeasure, its engine attempts are retired, and it is queued as new.
 *
 * Nothing is chosen by itself: assess() only reads, accept() writes what a person confirmed, the packets carry it out one
 * sitting at a time. A sitting whose conditions cannot be shown to be the same is not eligible, and the preview says why.
 * Held, decided, incomplete and unclear ends are listed apart: they need a decision of their own.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class remeasure implements chain_work {
    /** @var string The mass work's phase. */
    public const PHASE = 'remeasure';

    /** @var string Failed for good. */
    public const EXHAUSTED = 'exhausted';

    /** @var string Collected with a technical end: host_timeout or engine_error. */
    public const TECHNICAL = 'technical';

    /** @var string[] The kinds that can be chosen. */
    public const KINDS = [self::EXHAUSTED, self::TECHNICAL];

    /** @var string[] Ends a person has to clear up first; never chosen. */
    public const UNCLEAR = ['held', 'decided', 'incomplete', 'closed', 'unknown'];

    /** @var string Confirmed, not yet its turn. */
    public const APPROVED = 'approved';

    /** @var string Back in the queue. */
    public const REQUEUED = 'requeued';

    /** @var string Not put back: something had changed. */
    public const REFUSED = 'refused';

    /** @var int New measurements of one sitting at most: one that always ends the same way is no work for the queue. */
    public const MOST = 3;

    /** @var int Seconds a confirmation waits for another one of the same experiment. */
    protected const WAIT = 10;

    /** @var string What a sitting's history says of it. */
    public const CODE = 'remeasured';

    /**
     * How the phase is worked: a sitting has its own lock and commit; the host may have to end an attempt.
     *
     * @param string $phase The phase.
     * @return array{limit: int, atomic: bool, share: string, held: bool}
     */
    public static function terms(string $phase): array {
        return ['limit' => 25, 'atomic' => false, 'share' => work_budget::BULK, 'held' => true];
    }

    /**
     * What a choice comes to: one sitting, some runs, or a whole experiment.
     *
     * @param int $experimentid The experiment, or 0 where a sitting or a run names it.
     * @param int[] $runids The runs, or none for all of the experiment.
     * @param int $attemptid One sitting, or 0.
     * @param string[] $kinds The kinds; none for both.
     * @return array{experimentid: int, runids: int[], attemptid: int, kinds: string[]} Runs of other experiments are left out.
     */
    public static function choice(int $experimentid, array $runids = [], int $attemptid = 0, array $kinds = []): array {
        global $DB;

        if ($attemptid > 0) {
            $runids = [(int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $attemptid])];
        }
        $runids = array_values(array_unique(array_filter(array_map('intval', $runids))));
        if ($experimentid <= 0 && $runids !== []) {
            $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runids[0]]);
        }
        $of = array_map('intval', $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$experimentid]));
        sort($of);
        $kinds = array_values(array_intersect(self::KINDS, $kinds));

        return [
            'experimentid' => $experimentid,
            'runids' => $runids === [] && $attemptid <= 0 ? $of : array_values(array_intersect($of, $runids)),
            'attemptid' => max(0, $attemptid),
            'kinds' => $kinds === [] ? self::KINDS : $kinds,
        ];
    }

    /**
     * How many sittings of an experiment ended without a result and could be asked for here, eligible or not. Those of
     * cancelled runs are left out: somebody ended them.
     *
     * @param int $experimentid The experiment.
     * @param bool $failed Whether those that failed for good are counted too.
     * @return int
     */
    public static function candidates(int $experimentid, bool $failed = true): int {
        global $DB;

        return $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {local_catquizlab_attempt} a
               JOIN {local_catquizlab_run} r ON r.id = a.runid
              WHERE r.experimentid = :experimentid AND r.status <> :cancelled
                AND (" . ($failed ? 'a.status = ' . attempt_scheduler::STATUS_FAILED . ' OR ' : '') . self::technical_sql() . ')',
            ['experimentid' => $experimentid, 'cancelled' => registry::STATUS_CANCELLED]
        );
    }

    /**
     * The same for several experiments at once.
     *
     * @param int[] $experimentids The experiments.
     * @return array<int, int> By experiment; one without any is not in it.
     */
    public static function candidates_of(array $experimentids): array {
        global $DB;

        if ($experimentids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($experimentids, SQL_PARAMS_NAMED);

        return array_map('intval', $DB->get_records_sql_menu(
            'SELECT r.experimentid, COUNT(1)
               FROM {local_catquizlab_attempt} a
               JOIN {local_catquizlab_run} r ON r.id = a.runid
              WHERE r.experimentid ' . $insql . ' AND r.status <> :cancelled
                AND (a.status = ' . attempt_scheduler::STATUS_FAILED . ' OR ' . self::technical_sql() . ')
           GROUP BY r.experimentid',
            $params + ['cancelled' => registry::STATUS_CANCELLED]
        ));
    }

    /**
     * SQL: whether a sitting was collected with a technical end that a new measurement may follow.
     *
     * @return string A condition on alias a, its values inlined.
     */
    public static function technical_sql(): string {
        $ended = static fn(string $code): string => "a.completionjson LIKE '%\"technical\":\"{$code}\"%'";

        return '(a.status IN (' . attempt_scheduler::STATUS_COLLECTED . ', ' . attempt_scheduler::STATUS_VALIDATED . ')'
            . " AND a.completionjson LIKE '%\"class\":\"" . completion_contract::TECHNICAL . "\"%' AND ("
            . $ended(completion_contract::HOST_TIMEOUT) . ' OR ' . $ended(completion_contract::ENGINE_ERROR) . '))';
    }

    /**
     * What a choice would do. Reads only.
     *
     * @param mixed[] $choice As choice() makes it.
     * @return array{totals: array<string, int>, runs: array<int, array<string, mixed>>, rows: \stdClass[], eligible: int,
     *     blocked: int, fingerprint: string} totals: sittings per class; runs: per run its counts, reasons, generations and
     *     obstacles; rows: the sittings of the chosen kinds, each with why ('' where eligible); the fingerprint of the
     *     eligible ones as they stand.
     */
    public static function assess(array $choice): array {
        global $DB;

        $none = array_fill_keys(array_merge(['regular'], self::KINDS, self::UNCLEAR, ['open', 'cancelled']), 0);
        $out = ['totals' => $none, 'runs' => [], 'rows' => [], 'eligible' => 0, 'blocked' => 0, 'fingerprint' => ''];
        if ($choice['runids'] === []) {
            return $out;
        }
        $class = self::class_sql($choice['runids']);
        [$insql, $params] = $DB->get_in_or_equal($choice['runids'], SQL_PARAMS_NAMED, 'run');
        $where = "a.runid {$insql}";
        if ($choice['attemptid'] > 0) {
            $where .= ' AND a.id = :attemptid';
            $params['attemptid'] = $choice['attemptid'];
        }
        $rows = $DB->get_recordset_sql(
            "SELECT x.runid, x.class, COUNT(1) AS n
               FROM (SELECT a.runid, {$class} AS class FROM {local_catquizlab_attempt} a WHERE {$where}) x
           GROUP BY x.runid, x.class
           ORDER BY x.runid",
            $params
        );
        foreach ($rows as $row) {
            $out['runs'][(int) $row->runid]['counts'] = ($out['runs'][(int) $row->runid]['counts'] ?? $none);
            $out['runs'][(int) $row->runid]['counts'][$row->class] = (int) $row->n;
            $out['totals'][$row->class] += (int) $row->n;
        }
        $rows->close();

        $rows = self::sittings($choice, $class, $where, $params);
        $affected = array_values(array_unique(array_map(static fn(\stdClass $row): int => (int) $row->runid, $rows)));
        $obstacles = self::obstacles($affected);
        $eligible = $blocked = $reasons = $generations = [];
        $hash = hash_init('sha256');
        foreach ($rows as $row) {
            $runid = (int) $row->runid;
            $next = (int) $row->done + 1;
            $row->why = $obstacles[$runid][0] ?? self::obstacle_of($row);
            $reasons[$runid][$row->reasoncode] = ($reasons[$runid][$row->reasoncode] ?? 0) + 1;
            $generations[$runid][$next] = ($generations[$runid][$next] ?? 0) + 1;
            if ($row->why === '') {
                $eligible[$runid] = ($eligible[$runid] ?? 0) + 1;
                $out['eligible']++;
                hash_update($hash, implode(':', [$row->id, $row->status, $row->executionid, $row->engineattemptid, $row->tries,
                    $row->generation]) . "\n");
            } else {
                $blocked[$runid][$row->why] = ($blocked[$runid][$row->why] ?? 0) + 1;
                $out['blocked']++;
            }
        }
        foreach (array_keys($out['runs']) as $runid) {
            $out['runs'][$runid] += ['eligible' => $eligible[$runid] ?? 0, 'why' => $obstacles[$runid] ?? [],
                'blocked' => $blocked[$runid] ?? [], 'reasons' => $reasons[$runid] ?? [],
                'generations' => $generations[$runid] ?? []];
        }
        $out['rows'] = $rows;
        $out['fingerprint'] = hash_final($hash);

        return $out;
    }

    /**
     * Take a confirmed choice on: the sittings that are eligible now, if they are the ones the person was shown.
     *
     * Two confirmations of an experiment come after each other; the second finds the first one's approvals. Sent twice, the
     * same confirmation (batch) changes nothing. The approvals and the work that carries them out are one commit.
     *
     * @param mixed[] $choice As choice() makes it.
     * @param string $fingerprint As assess() showed it.
     * @param string $batch The confirmation's own token.
     * @param string $note Why.
     * @param int $userid Who confirms.
     * @return array{ok: bool, changed: bool, reason: string, approved: int}
     */
    public static function accept(array $choice, string $fingerprint, string $batch, string $note, int $userid): array {
        global $DB;

        $refuse = static fn(string $why): array => ['ok' => false, 'changed' => false, 'reason' => $why, 'approved' => 0];
        $note = trim($note);
        if ($note === '') {
            return $refuse('no-note');
        }
        if (!preg_match('/^[A-Za-z0-9]{20}$/', $batch)) {
            return $refuse('no-batch');
        }
        if (!global_control::allows_new_work()) {
            return $refuse(global_control::hold_reason());
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_remeasure')
            ->get_lock('e' . $choice['experimentid'], self::WAIT);
        if (!$lock) {
            return $refuse('busy');
        }
        $chain = null;
        try {
            $had = $DB->count_records('local_catquizlab_remeasure', ['batch' => $batch]);
            if ($had > 0) {
                return ['ok' => true, 'changed' => false, 'reason' => 'already-approved', 'approved' => $had];
            }
            $now = self::assess($choice);
            if ($now['eligible'] === 0) {
                return $refuse('none-eligible');
            }
            if (!hash_equals($now['fingerprint'], $fingerprint)) {
                return $refuse('changed-since-shown');
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                $records = [];
                $perrun = [];
                foreach ($now['rows'] as $row) {
                    if ($row->why !== '') {
                        continue;
                    }
                    $perrun[(int) $row->runid] = ($perrun[(int) $row->runid] ?? 0) + 1;
                    $records[] = (object) ['attemptid' => $row->id, 'runid' => $row->runid,
                        'experimentid' => $choice['experimentid'], 'generation' => (int) $row->generation + 1, 'batch' => $batch,
                        'kind' => $row->class, 'reasoncode' => \core_text::substr((string) $row->reasoncode, 0, 40),
                        'state' => self::APPROVED, 'note' => \core_text::substr($note, 0, 255), 'userid' => $userid,
                        'oldstatus' => $row->status, 'oldexecutionid' => $row->executionid,
                        'oldengineattemptid' => $row->engineattemptid, 'oldtries' => $row->tries,
                        'timecreated' => time(), 'timedone' => 0];
                }
                foreach (array_chunk($records, 500) as $chunk) {
                    $DB->insert_records('local_catquizlab_remeasure', $chunk);
                }
                foreach ($perrun as $runid => $n) {
                    run_log::record($runid, run_log::REMEASURE_APPROVED, ['sittings' => $n, 'note' => $note, 'batch' => $batch]);
                }
                run_revision::bump(array_keys($perrun));
                // One chain per experiment: it takes over what an earlier confirmation still has open.
                $chain = mass_chain::begin(self::PHASE, 'experiment:' . $choice['experimentid'], $batch, [
                    'experimentid' => $choice['experimentid']], 0, $DB->count_records('local_catquizlab_remeasure', [
                    'experimentid' => $choice['experimentid'], 'state' => self::APPROVED]), 'sittings', false);
                // The fence last, as everywhere: a stop that came in between takes all of it back.
                $hold = global_control::admit();
                if ($hold !== '') {
                    throw new \moodle_exception('remeasure:held', 'local_catquizlab', '', $hold, $hold);
                }
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                try {
                    $transaction->rollback($e);
                } catch (\Throwable $e) {
                    if ($e instanceof \moodle_exception && $e->errorcode === 'remeasure:held') {
                        return $refuse((string) $e->debuginfo);
                    }
                    throw $e;
                }
            }
        } finally {
            $lock->release();
        }
        // The first packet here and now, so that a single sitting is done when the page comes back. Its task finds nothing.
        if ($chain !== null) {
            mass_chain::work((int) $chain->id, (int) $chain->packet);
        }

        return ['ok' => true, 'changed' => true, 'reason' => '', 'approved' => count($records)];
    }

    /**
     * Do the next packet: the approved sittings of the experiment after the cursor.
     *
     * @param \stdClass $chain The chain.
     * @param int $limit The most sittings.
     * @return array{lastid: int, done: int, more: bool}
     */
    public static function packet(\stdClass $chain, int $limit): array {
        global $DB;

        $rows = $DB->get_records_select(
            'local_catquizlab_remeasure',
            'experimentid = :experimentid AND id > :lastid AND state = :approved',
            ['experimentid' => (int) $chain->data['experimentid'], 'lastid' => (int) $chain->lastid,
                'approved' => self::APPROVED],
            'id',
            '*',
            0,
            $limit
        );
        $lastid = (int) $chain->lastid;
        $more = count($rows) === $limit;
        foreach ($rows as $row) {
            if (!global_control::allows_new_work()) {
                // The next packet waits until the pause is over, and begins with this sitting.
                $more = true;
                break;
            }
            self::carry_out($row);
            $lastid = (int) $row->id;
        }
        // By what is left, so that those an earlier try of this packet has done already are counted too.
        $left = $DB->count_records('local_catquizlab_remeasure', ['experimentid' => (int) $chain->data['experimentid'],
            'state' => self::APPROVED]);

        return ['lastid' => $lastid, 'done' => max(0, (int) $chain->total - $left - (int) $chain->done), 'more' => $more];
    }

    /**
     * Whether no approval was left behind the cursor.
     *
     * @param \stdClass $chain The chain.
     * @return string
     */
    public static function verify(\stdClass $chain): string {
        global $DB;

        $left = $DB->count_records_select(
            'local_catquizlab_remeasure',
            'experimentid = ? AND state = ? AND id <= ?',
            [(int) $chain->data['experimentid'], self::APPROVED, (int) $chain->lastid]
        );

        return $left > 0 ? $left . ' approved sittings left' : '';
    }

    /**
     * After the last packet: a run none of whose sittings is open any more is brought to its end.
     *
     * @param \stdClass $chain The chain.
     * @return void
     */
    public static function finished(\stdClass $chain): void {
        global $DB;

        $data = is_array($chain->data) ? $chain->data : (array) json_decode((string) $chain->data, true);
        $runids = $DB->get_fieldset_sql(
            'SELECT DISTINCT runid FROM {local_catquizlab_remeasure} WHERE experimentid = ? AND timedone >= ?',
            [(int) $data['experimentid'], (int) ($chain->timecreated ?? 0)]
        );
        foreach ($runids as $runid) {
            run_lifecycle::attempt_finished((int) $runid);
        }
    }

    /**
     * Whether a run has approved sittings that are not back in the queue yet: it is not over.
     *
     * @param int $runid The run.
     * @return bool
     */
    public static function waiting(int $runid): bool {
        global $DB;

        return $DB->record_exists('local_catquizlab_remeasure', ['runid' => $runid, 'state' => self::APPROVED]);
    }

    /**
     * Put one approved sitting back, or keep why not.
     *
     * Under the sitting's lock. An engine attempt still open is ended on the host first; what follows is one commit: the
     * sitting's old content kept, its attempts retired, its estimates in the engine gone, itself queued, its run reopened.
     * Interrupted before that commit, it is approved still, and the next try does the same.
     *
     * @param \stdClass $row The approval.
     * @return void
     * @throws \moodle_exception When something needed is in use now; the packet is tried again.
     */
    protected static function carry_out(\stdClass $row): void {
        global $DB;

        $sittingid = (int) $row->attemptid;
        [$had] = sitting_lock::run($sittingid, sitting_lock::REPORT_WAIT, static function () use ($DB, $row, $sittingid): void {
            if ($DB->get_field('local_catquizlab_remeasure', 'state', ['id' => $row->id]) !== self::APPROVED) {
                return;
            }
            $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $sittingid]) ?: null;
            $why = self::changed($row, $sitting);
            $userid = 0;
            if ($why === '' && $sitting !== null) {
                $userid = (int) $DB->get_field('local_catquizlab_person', 'moodleuserid', ['id' => (int) $sitting->personid]);
                $contexts = array_merge(...array_values(user_provisioner::run_contexts((int) $row->runid)));
                if (attempt_collector::open_sittings_of_account($userid, $sittingid, $contexts) !== []) {
                    $why = 'account-in-use';
                }
            }
            $why = $why === '' ? sitting_recovery::end_open_attempts($sittingid) : $why;
            if ($why !== '' || $sitting === null) {
                $DB->update_record('local_catquizlab_remeasure', (object) ['id' => $row->id, 'state' => self::REFUSED,
                    'refusal' => \core_text::substr($why, 0, 100), 'timedone' => time()]);
                run_revision::bump((int) $row->runid);

                return;
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                self::put_back($row, $sitting, $userid);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        });
        if (!$had) {
            throw new \moodle_exception('remeasure:busy', 'local_catquizlab', '', $sittingid);
        }
    }

    /**
     * The commit of one sitting.
     *
     * @param \stdClass $row The approval.
     * @param \stdClass $sitting The sitting as it stands.
     * @param int $userid Its account.
     * @return void
     */
    protected static function put_back(\stdClass $row, \stdClass $sitting, int $userid): void {
        global $DB;

        $sittingid = (int) $sitting->id;
        $DB->update_record('local_catquizlab_remeasure', (object) ['id' => $row->id, 'state' => self::REQUEUED,
            'timedone' => time(), 'oldruntimems' => $sitting->runtimems, 'tracejson' => $sitting->tracejson,
            'digestjson' => $sitting->digestjson, 'completionjson' => $sitting->completionjson,
            'lasterror' => $sitting->lasterror]);
        $decided = sitting_recovery::new_generation($sittingid, (string) $row->note, (int) $row->userid);
        if (!$decided['ok']) {
            throw new \moodle_exception('remeasure:busy', 'local_catquizlab', '', $sittingid, $decided['reason']);
        }
        user_provisioner::forget_engine_person_params((int) $row->runid, $userid);
        attempt_history::record($sittingid, attempt_history::REQUEUED, [
            'executionid' => 0,
            'reasoncode' => self::CODE,
            'detail' => get_string('history:remeasured', 'local_catquizlab', (object) [
                'note' => (string) $row->note, 'number' => (int) $row->generation,
                'end' => reason_catalog::label((string) $row->reasoncode),
            ]),
        ]);
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $sittingid,
            'status' => attempt_scheduler::STATUS_QUEUED, 'engineattemptid' => null, 'tries' => 0, 'nextruntime' => 0,
            'tracejson' => null, 'tracebytes' => null, 'digestjson' => null, 'digestbytes' => null, 'completionjson' => null,
            'runtimems' => null, 'lasterror' => null, 'leaseowner' => null, 'leaseexpires' => 0, 'paramcleanup' => 0,
            'timemodified' => time()]);
        run_revision::bump_attempts($sittingid);
        run_lifecycle::reopen_for_work((int) $row->runid);
        $hold = global_control::admit();
        if ($hold !== '') {
            throw new \moodle_exception('remeasure:held', 'local_catquizlab', '', $hold);
        }
    }

    /**
     * Whether a sitting is another one than was approved.
     *
     * @param \stdClass $row The approval.
     * @param \stdClass|null $sitting The sitting as it stands.
     * @return string '' or why.
     */
    protected static function changed(\stdClass $row, ?\stdClass $sitting): string {
        if (
            $sitting === null || (int) $sitting->status !== (int) $row->oldstatus
            || (int) $sitting->executionid !== (int) $row->oldexecutionid
            || (int) ($sitting->engineattemptid ?? 0) !== (int) $row->oldengineattemptid
        ) {
            return 'changed';
        }
        $now = self::assess(['experimentid' => (int) $row->experimentid, 'runids' => [(int) $row->runid],
            'attemptid' => (int) $sitting->id, 'kinds' => [$row->kind]])['rows'];
        if ($now === []) {
            return 'changed';
        }
        $sitting = reset($now);

        return $sitting->why === 'approved' ? self::obstacle_of($sitting, false) : $sitting->why;
    }

    /** @var string[] The columns of the export: a new measurement each, beside the one it took the place of. */
    public const COLUMNS = [
        'attemptid', 'runid', 'personid', 'twinid', 'number', 'kind', 'previousend', 'state', 'refusal', 'note', 'approvedat',
        'doneat', 'previousengineattemptid', 'previousexecutionid', 'previousruntimems', 'previousitems', 'followingstatus',
        'followingend', 'followingitems', 'commonitems', 'sameanswers', 'itemsequence',
    ];

    /**
     * The new measurements of runs, each with what it replaced and what came of it.
     *
     * What followed a measurement is the next one's predecessor, or the sitting as it stands now. The items both met are
     * compared: their answers must be the same (the answer depends on the twin and the item alone), their order need not be
     * where the test adapts.
     *
     * @param int[] $runids The runs.
     * @return array<array<string, mixed>> Rows with the keys of COLUMNS, by sitting and number.
     */
    public static function rows(array $runids): array {
        global $DB;

        $out = [];
        foreach (array_chunk(array_values(array_unique($runids)), 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $rows = array_values($DB->get_records_sql(
                "SELECT m.id, m.attemptid, m.runid, m.generation, m.kind, m.reasoncode, m.state, m.refusal, m.note, m.timecreated,
                        m.timedone, m.oldengineattemptid, m.oldexecutionid, m.oldruntimems, m.digestjson, a.status, a.personid,
                        a.digestjson AS digestnow, a.completionjson AS completionnow, p.twinid
                   FROM {local_catquizlab_remeasure} m
                   JOIN {local_catquizlab_attempt} a ON a.id = m.attemptid
              LEFT JOIN {local_catquizlab_person} p ON p.id = a.personid
                  WHERE m.runid {$insql}
               ORDER BY m.runid, m.attemptid, m.generation",
                $params
            ));
            foreach ($rows as $i => $row) {
                $before = json_decode((string) $row->digestjson, true) ?: null;
                $next = null;
                for ($j = $i + 1; isset($rows[$j]) && $rows[$j]->attemptid === $row->attemptid; $j++) {
                    if ($rows[$j]->state === self::REQUEUED) {
                        $next = $rows[$j];
                        break;
                    }
                }
                $after = json_decode((string) ($next !== null ? $next->digestjson : $row->digestnow), true) ?: null;
                $end = $next !== null ? (string) $next->reasoncode
                    : (string) ((json_decode((string) $row->completionnow, true) ?: [])['end'] ?? '');
                $done = $row->state === self::REQUEUED;
                $out[] = [
                    'attemptid' => (int) $row->attemptid, 'runid' => (int) $row->runid, 'personid' => (int) $row->personid,
                    'twinid' => (string) $row->twinid, 'number' => (int) $row->generation, 'kind' => (string) $row->kind,
                    'previousend' => (string) $row->reasoncode, 'state' => (string) $row->state,
                    'refusal' => (string) $row->refusal, 'note' => attempt_history::redact((string) $row->note),
                    'approvedat' => date('c', (int) $row->timecreated),
                    'doneat' => (int) $row->timedone > 0 ? date('c', (int) $row->timedone) : '',
                    'previousengineattemptid' => (int) $row->oldengineattemptid,
                    'previousexecutionid' => (int) $row->oldexecutionid,
                    'previousruntimems' => $row->oldruntimems === null ? '' : (int) $row->oldruntimems,
                    'previousitems' => $before === null ? '' : count((array) ($before['items'] ?? [])),
                    'followingstatus' => !$done ? '' : ($next !== null ? (int) $next->status : (int) $row->status),
                    'followingend' => $done ? $end : '',
                    'followingitems' => !$done || $after === null ? '' : count((array) ($after['items'] ?? [])),
                ] + ($done ? self::same($before, $after) : self::same(null, null));
            }
        }

        return $out;
    }

    /**
     * How two measurements of a sitting compare, item by item.
     *
     * @param mixed[]|null $before The trace (or its digest) of the first.
     * @param mixed[]|null $after The trace of the second.
     * @return array{commonitems: int|string, sameanswers: int|string, itemsequence: string} itemsequence: same, prefix (one
     *     goes on where the other ended), different, or '' where one has no items.
     */
    public static function same(?array $before, ?array $after): array {
        $one = array_map('intval', array_values((array) ($before['items'] ?? [])));
        $two = array_map('intval', array_values((array) ($after['items'] ?? [])));
        if ($one === [] || $two === []) {
            return ['commonitems' => '', 'sameanswers' => '', 'itemsequence' => ''];
        }
        $answers = [(array) ($before['responses'] ?? []), (array) ($after['responses'] ?? [])];
        [$common, $same] = [0, 0];
        foreach (array_intersect(array_unique($one), $two) as $question) {
            if (isset($answers[0][$question], $answers[1][$question])) {
                $common++;
                $same += abs((float) $answers[0][$question] - (float) $answers[1][$question]) < 1.0E-6 ? 1 : 0;
            }
        }
        $short = min(count($one), count($two));

        return ['commonitems' => $common, 'sameanswers' => $same, 'itemsequence' => $one === $two ? 'same'
            : (array_slice($one, 0, $short) === array_slice($two, 0, $short) ? 'prefix' : 'different')];
    }

    /**
     * Per sitting that was measured again: how often, how it ended the first time, and how the items compare.
     *
     * @param int[] $runids The runs.
     * @return array<int, array{remeasurements: int, originalend: string, itemsequence: string}> By sitting.
     */
    public static function of_sittings(array $runids): array {
        $out = [];
        foreach (self::rows($runids) as $row) {
            if ($row['state'] !== self::REQUEUED) {
                continue;
            }
            $id = $row['attemptid'];
            $out[$id] = ['remeasurements' => ($out[$id]['remeasurements'] ?? 0) + 1,
                'originalend' => $out[$id]['originalend'] ?? $row['previousend'], 'itemsequence' => $row['itemsequence']];
        }

        return $out;
    }

    /**
     * What stands in the way of a run's sittings: its conditions are not shown to be the ones they were played under.
     *
     * In as many queries for many runs as for one, but for the items of each run, which are read run by run.
     *
     * @param int[] $runids The runs.
     * @return array<int, string[]> Run => codes (remeasure:why_*).
     */
    public static function obstacles(array $runids): array {
        global $DB;

        if ($runids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'run');
        $runs = $DB->get_records_sql(
            "SELECT r.*, e.timedeleting
               FROM {local_catquizlab_run} r
               JOIN {local_catquizlab_experiment} e ON e.id = r.experimentid
              WHERE r.id {$insql}",
            $params
        );
        $setup = setup_evidence::of_runs($runs);
        $use = engine_use::of_runs($runs);
        $settings = provisioning_check::compare_runs($runs);
        $pools = self::pools($runids);
        $policies = $DB->get_records_sql_menu(
            "SELECT l.runid, l.detail
               FROM {local_catquizlab_runlog} l
               JOIN (SELECT runid, MAX(id) AS id FROM {local_catquizlab_runlog}
                      WHERE runid {$insql} AND event IN (:recorded, :accepted) GROUP BY runid) x ON x.id = l.id",
            $params + ['recorded' => run_log::ENGINE_POLICY_RECORDED, 'accepted' => run_log::ENGINE_POLICY_ACCEPTED]
        );
        $policy = engine_policy::fingerprint(engine_policy::read());
        $out = [];
        foreach ($runs as $runid => $run) {
            $manifest = json_decode((string) $run->manifestjson, true) ?: [];
            $recorded = isset($policies[$runid]) ? json_decode((string) $policies[$runid], true) : null;
            $problems = implode(' ', $use[$runid]['problems']);
            $out[$runid] = array_keys(array_filter([
                'experiment-deleting' => (int) $run->timedeleting > 0,
                'run-cancelled' => (int) $run->status === registry::STATUS_CANCELLED,
                'run-state' => !in_array((int) $run->status, [registry::STATUS_READY, registry::STATUS_RUNNING,
                    registry::STATUS_AGGREGATING, registry::STATUS_FINISHED, registry::STATUS_FAILED,
                    registry::STATUS_CANCELLED], true),
                'run-held' => str_contains((string) $run->manifestjson, '"pausedreason":"' . circuit_breaker::PAUSE_REASON),
                'no-activity' => !$setup[$runid]['activity'],
                'setup-incomplete' => $setup[$runid]['activity'] && $setup[$runid]['missing'] !== [],
                'no-seeds' => empty($manifest['config']['seeds']),
                'engine-changed' => str_contains($problems, 'engine-changed-while-played'),
                'engine-unproven' => str_contains($problems, 'unproven'),
                'engine-differs' => $problems === '' && engine_use::line($use[$runid]) !== engine_use::now(),
                'policy-unproven' => !is_array($recorded),
                'policy-differs' => is_array($recorded) && engine_policy::fingerprint($recorded) !== $policy,
                'settings-differ' => $setup[$runid]['activity'] && !$settings[$runid]['ok'],
                'pool-broken' => $pools[$runid]['broken'],
                'pool-changed' => !$pools[$runid]['broken'] && $pools[$runid]['changed'],
            ]));
        }

        return $out;
    }

    /**
     * Whether runs' items are linked to the engine's, with the parameters they were given, and are the ones generated.
     *
     * @param int[] $runids The runs.
     * @return array<int, array{broken: bool, changed: bool}>
     */
    protected static function pools(array $runids): array {
        global $DB;

        $out = array_fill_keys($runids, ['broken' => true, 'changed' => false]);
        if (!$DB->get_manager()->table_exists('local_catquiz_itemparams')) {
            return $out;
        }
        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'run');
        $off = static fn(string $engine, string $lab): string => "ABS(COALESCE(ip.{$engine}, 0) - li.{$lab}) > 0.0001";
        $rows = $DB->get_records_sql(
            "SELECT li.runid, COUNT(1) AS items,
                    SUM(CASE WHEN q.id IS NULL OR ip.id IS NULL OR ip.itemid <> ci.id OR ip.contextid <> ci.contextid
                                  OR cs.contextid <> ci.contextid OR cs.id IS NULL OR ip.componentid <> li.questionid
                             THEN 1 ELSE 0 END) AS broken,
                    SUM(CASE WHEN li.stepsjson IS NULL AND (" . $off('difficulty', 'storeddifficulty') . ' OR '
                        . $off('discrimination', 'discrimination') . ' OR ' . $off('guessing', 'guessing') . ")
                             THEN 1 ELSE 0 END) AS changed
               FROM {local_catquizlab_item} li
          LEFT JOIN {question} q ON q.id = li.questionid
          LEFT JOIN {local_catquiz_items} ci ON ci.componentid = li.questionid AND ci.componentname = 'question'
                                            AND ci.catscaleid = li.assignedcatscaleid
          LEFT JOIN {local_catquiz_itemparams} ip ON ip.id = ci.activeparamid
          LEFT JOIN {local_catquiz_catscales} cs ON cs.id = ci.catscaleid
              WHERE li.runid {$insql}
           GROUP BY li.runid",
            $params
        );
        $kept = $DB->get_records_sql_menu(
            "SELECT runid, MAX(fingerprint) FROM {local_catquizlab_pool}
              WHERE runid {$insql} GROUP BY runid HAVING COUNT(1) = 1",
            $params
        );
        foreach ($rows as $row) {
            $runid = (int) $row->runid;
            $changed = (int) $row->changed > 0;
            if (!$changed && !empty($kept[$runid])) {
                $changed = item_identity::pool_fingerprint(array_map('strval', $DB->get_records_menu(
                    'local_catquizlab_item',
                    ['runid' => $runid],
                    'itemkey',
                    'itemkey, fingerprint'
                ))) !== $kept[$runid];
            }
            $out[$runid] = ['broken' => (int) $row->items === 0 || (int) $row->broken > 0, 'changed' => $changed];
        }

        return $out;
    }

    /**
     * What stands in the way of one sitting.
     *
     * @param \stdClass $row The sitting as sittings() reads it.
     * @param bool $approved Whether an approval that waits stands in the way too.
     * @return string '' or a code.
     */
    protected static function obstacle_of(\stdClass $row, bool $approved = true): string {
        $bound = (int) $row->engineattemptid;
        $there = (int) $row->engineattempts;

        return match (true) {
            $approved && (int) $row->pending > 0 => 'approved',
            (int) $row->done >= self::MOST => 'generations',
            (int) $row->paramcleanup !== 0 => 'finalising',
            (int) $row->accountok === 0 => 'account',
            (int) $row->profileok === 0 => 'no-profile',
            // One engine attempt at most, and it is the sitting's; a collected one has exactly that one.
            $there > 1, $there === 1 && $bound > 0 && $bound !== (int) $row->newest, $there === 0 && $bound > 0,
            $there === 0 && $row->class === self::TECHNICAL => 'identity',
            default => '',
        };
    }

    /**
     * The sittings of the chosen kinds, with what decides whether each is eligible.
     *
     * @param mixed[] $choice The choice.
     * @param string $class The class expression.
     * @param string $where The condition on the sittings.
     * @param mixed[] $params Its parameters.
     * @return \stdClass[] By id.
     */
    protected static function sittings(array $choice, string $class, string $where, array $params): array {
        global $DB;

        [$inkinds, $kinds] = $DB->get_in_or_equal($choice['kinds'], SQL_PARAMS_NAMED, 'kind');
        [$inruns, $runs] = $DB->get_in_or_equal($choice['runids'], SQL_PARAMS_NAMED, 'er');
        [$inruns2, $runs2] = $DB->get_in_or_equal($choice['runids'], SQL_PARAMS_NAMED, 'gr');
        // The engine attempts of each person on its run's activity that no decision has retired.
        $engine = $DB->get_manager()->table_exists('adaptivequiz_attempt')
            ? "SELECT ep.id AS personid, COUNT(1) AS n, MAX(q.id) AS newest
                 FROM {local_catquizlab_person} ep
                 JOIN {local_catquizlab_run} er ON er.id = ep.runid
                 JOIN {course_modules} cm ON cm.id = er.testcmid
                 JOIN {adaptivequiz_attempt} q ON q.instance = cm.instance AND q.userid = ep.moodleuserid
            LEFT JOIN {local_catquizlab_retired} gone ON gone.engineattemptid = q.id
                WHERE ep.runid {$inruns} AND gone.id IS NULL
             GROUP BY ep.id"
            : 'SELECT 0 AS personid, 0 AS n, 0 AS newest FROM {local_catquizlab_run} er WHERE er.id ' . $inruns . ' AND 1 = 0';
        $ours = $DB->sql_like('u.email', ':ours', false);

        return $DB->get_records_sql(
            "SELECT x.*, COALESCE(g.done, 0) AS done, COALESCE(g.generation, 0) AS generation, COALESCE(g.pending, 0) AS pending,
                    COALESCE(e.n, 0) AS engineattempts, COALESCE(e.newest, 0) AS newest,
                    CASE WHEN u.id IS NULL OR u.deleted = 1 OR NOT ({$ours}) THEN 0 ELSE 1 END AS accountok,
                    CASE WHEN p.id IS NULL OR p.runid <> x.runid OR p.profilejson IS NULL THEN 0 ELSE 1 END AS profileok,
                    COALESCE(CASE WHEN x.class = 'technical'
                                  THEN CASE WHEN x.timeout = 1 THEN '" . completion_contract::HOST_TIMEOUT . "'
                                            ELSE '" . completion_contract::ENGINE_ERROR . "' END
                                  ELSE (SELECT l.reasoncode FROM {local_catquizlab_attemptlog} l
                                         WHERE l.id = (SELECT MAX(l2.id) FROM {local_catquizlab_attemptlog} l2
                                                        WHERE l2.attemptid = x.id AND l2.outcome = :failed)) END, '') AS reasoncode
               FROM (SELECT a.id, a.runid, a.personid, a.status, a.tries, a.executionid,
                            COALESCE(a.engineattemptid, 0) AS engineattemptid, a.paramcleanup, {$class} AS class,
                            CASE WHEN a.completionjson LIKE '%\"technical\":\"" . completion_contract::HOST_TIMEOUT . "\"%'
                                 THEN 1 ELSE 0 END AS timeout
                       FROM {local_catquizlab_attempt} a WHERE {$where}) x
          LEFT JOIN {local_catquizlab_person} p ON p.id = x.personid
          LEFT JOIN {user} u ON u.id = p.moodleuserid
          LEFT JOIN ({$engine}) e ON e.personid = x.personid
          LEFT JOIN (SELECT attemptid, MAX(generation) AS generation,
                            SUM(CASE WHEN state = 'requeued' THEN 1 ELSE 0 END) AS done,
                            SUM(CASE WHEN state = 'approved' THEN 1 ELSE 0 END) AS pending
                       FROM {local_catquizlab_remeasure} WHERE runid {$inruns2} GROUP BY attemptid) g ON g.attemptid = x.id
              WHERE x.class {$inkinds}
           ORDER BY x.id",
            $params + $kinds + $runs + $runs2 + ['failed' => attempt_history::FAILED,
                'ours' => '%@' . $DB->sql_like_escape(simulated_account::DOMAIN)]
        );
    }

    /**
     * SQL: how a sitting stands, as the preview counts it.
     *
     * @param int[] $runids The runs the statement is about.
     * @return string A CASE expression on alias a, its values inlined.
     */
    protected static function class_sql(array $runids): string {
        global $DB;

        $held = attempt_scheduler::held_of_sql('a', $runids);
        // Those whose last word is a person's decision: their end stands until that person says otherwise.
        $last = "'" . implode("', '", [attempt_history::HELD, attempt_history::REQUEUED, attempt_history::RESUMED,
            attempt_history::FAILED, attempt_history::COLLECTED, attempt_history::DECIDED]) . "'";
        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'run');
        $decided = $DB->get_fieldset_sql(
            "SELECT DISTINCT l.attemptid FROM {local_catquizlab_attemptlog} l
              WHERE l.runid {$insql} AND l.outcome = :decided
                AND l.id = (SELECT MAX(m.id) FROM {local_catquizlab_attemptlog} m
                             WHERE m.attemptid = l.attemptid AND m.outcome IN ({$last}))",
            $params + ['decided' => attempt_history::DECIDED]
        );
        $decided = 'a.id IN (' . implode(', ', array_map('intval', $decided) ?: [0]) . ')';
        $verdict = static fn(string $class): string => "COALESCE(a.completionjson, '') LIKE '%\"class\":\"{$class}\"%'";
        $failed = 'a.status = ' . attempt_scheduler::STATUS_FAILED;
        $collected = 'a.status IN (' . attempt_scheduler::STATUS_COLLECTED . ', ' . attempt_scheduler::STATUS_VALIDATED . ')';

        return "CASE WHEN {$failed} AND {$held} THEN 'held'
                     WHEN {$failed} AND {$decided} THEN 'decided'
                     WHEN {$failed} THEN 'exhausted'
                     WHEN a.status = " . attempt_scheduler::STATUS_CANCELLED . " THEN 'cancelled'
                     WHEN NOT ({$collected}) THEN 'open'
                     WHEN " . $verdict(completion_contract::REGULAR) . " THEN 'regular'
                     WHEN {$decided} THEN 'decided'
                     WHEN " . self::technical_sql() . " THEN 'technical'
                     WHEN " . $verdict(completion_contract::TECHNICAL) . " THEN 'closed'
                     WHEN " . $verdict(completion_contract::INCOMPLETE) . " THEN 'incomplete'
                     ELSE 'unknown' END";
    }
}
