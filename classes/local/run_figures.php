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
 * The figures of many runs at once, from one reading of the database (#158, #160).
 *
 * The progress bar, the question counter and the forecast of every run on a page are made from these, so that the
 * three cannot disagree, and with a fixed number of queries however many runs there are: every per-run figure is a
 * GROUP BY, none is a query per run (#160 AK12, #158 AK6).
 *
 * The set read is the runs asked for plus every run a worker can claim right now or in its experiment's turn,
 * because a run's completion depends on what is ahead of it in the claim order, whichever experiment that belongs to
 * (#160 AK04). That order is the execution line's since 0.7.65 (#163): the holder's sittings first, in the order they
 * were queued, a retry at its place once its backoff is over; then each experiment behind it, in the line's order.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_figures {
    /** @var int The capacity window, in seconds: at least this, more for long sittings. */
    public const WINDOW = 600;

    /** @var int The latest finished executions whose durations are compared with the whole sample. */
    public const RECENT = 5;

    /**
     * The figures of these runs, and of every run that can hand out work now.
     *
     * @param int[] $runids The runs a page shows.
     * @param int $now The clock.
     * @return array{now: int, runs: array<int, array<string, mixed>>, claimable: int[], groups: array<array<mixed>>,
     *     workers: array<mixed>, limit: int, line: array<int, int>, guard?: array<string, mixed>}
     *      runs: per run its record fields (experimentid, status, cellkey, strategy, paused, held), sitting counts
     *      (total, collected, failed, cancelled, queued, inflight, stale, tracepending, open; heldsittings: of the failed,
     *      those on hold by their persisted disposition, attempt_scheduler::held_sql()), the duration sample of its
     *      finished executions (n, s, ss in seconds, lastend) and of its last RECENT ones (recent), its first start,
     *      the sittings it has in flight with their summed and latest start times (flying, flyingstarts, flyinglast),
     *      and the busy seconds that fell into the capacity window (busy, from busyfrom,
     *      in a window of window seconds).
     *      groups: the queued sittings of the claimable runs, grouped by run and due time, in claim order: by the
     *      rank of their experiment in the line (0 for the holder), then by when they were queued.
     *      line: experiment id => rank in the execution line (0 the holder; experiments not in it after all of it).
     *      guard: the population guard's scopes of the claimable runs (population_guard::scopes()); absent when there
     *      are no runs at all.
     */
    public static function read(array $runids, int $now): array {
        global $DB;

        $runids = array_values(array_unique(array_map('intval', $runids)));
        [$csql, $cparams] = $DB->get_in_or_equal([registry::STATUS_READY, registry::STATUS_RUNNING], SQL_PARAMS_NAMED, 'cs');
        $claimablecandidates = array_map('intval', $DB->get_fieldset_select(
            'local_catquizlab_run',
            'id',
            "status {$csql}",
            $cparams
        ));
        // With the other runs of the experiments those belong to: a run not yet observed borrows its duration from
        // them, and it must borrow the same whichever page asks.
        $siblings = [];
        if ($claimablecandidates !== []) {
            [$ssql, $sparams] = $DB->get_in_or_equal($claimablecandidates, SQL_PARAMS_NAMED, 'sb');
            $siblings = array_map('intval', $DB->get_fieldset_sql(
                "SELECT id FROM {local_catquizlab_run}
                  WHERE experimentid IN (SELECT experimentid FROM {local_catquizlab_run} WHERE id {$ssql})",
                $sparams
            ));
        }
        $all = array_values(array_unique(array_merge($runids, $claimablecandidates, $siblings)));
        sort($all);

        // The workers as they report now (their heartbeats are of the real clock), and the limit in force (#184 AK05,
        // #181 AK07): the effective capacity is what may take work, not every process that is up.
        $out = ['now' => $now, 'runs' => [], 'claimable' => [], 'groups' => [], 'workers' => worker_registry::summary(),
            'limit' => (int) worker_capacity::effective($now)['limit'], 'line' => self::line()];
        if ($all === []) {
            return $out;
        }

        // The runs themselves: status, design cell, strategy, pause and hold, from the records (no query per run).
        // With whether its test activity is still there: a sitting on hold or failed for good can be continued, or
        // discarded and started again, only where it is (#181 AK06, decision of 30.11.2026).
        [$rsql, $rparams] = $DB->get_in_or_equal($all, SQL_PARAMS_NAMED, 'rr');
        $records = $DB->get_records_sql(
            "SELECT r.id, r.experimentid, r.status, r.cellkey, r.manifestjson,
                    CASE WHEN cm.id IS NULL THEN 0 ELSE 1 END AS hastest
               FROM {local_catquizlab_run} r
                    " . sitting_recovery::activity_join('r', 'cm') . "
              WHERE r.id {$rsql}",
            $rparams
        );
        foreach ($records as $run) {
            $manifest = json_decode((string) $run->manifestjson, true) ?: [];
            $paused = !empty($manifest['lifecycle']['paused']);
            $out['runs'][(int) $run->id] = [
                'runid' => (int) $run->id,
                'experimentid' => (int) $run->experimentid,
                'status' => (int) $run->status,
                'cellkey' => (string) $run->cellkey,
                'strategy' => (string) ($manifest['config']['strategy']['key'] ?? ''),
                'paused' => $paused,
                'held' => circuit_breaker::is_held($run),
                // Whether its sittings on hold or failed for good can be continued or started again: its activity is
                // there and the run was not cancelled (#181 AK06).
                'restartable' => (int) $run->hastest === 1 && (int) $run->status !== registry::STATUS_CANCELLED,
                // What the run's cell plans (#186 AK05): the denominator before, and whatever, its sittings exist. Its
                // sittings not created yet (a setup to come, or one that failed) are "unbuilt" and part of the total.
                'planned' => setup_evidence::planned_sittings($manifest), 'sittings' => 0, 'unbuilt' => 0,
                'total' => 0, 'collected' => 0, 'failed' => 0, 'cancelled' => 0, 'queued' => 0, 'inflight' => 0, 'stale' => 0,
                'tracepending' => 0, 'open' => 0,
                // Of the collected, by the completion contract's verdict (order of 01.12.2026 §4.1, 0.7.93): a regular
                // end is a result; a technical or incomplete end is a diagnosis that was collected, never a success;
                // a collected sitting without a verdict (before 0.7.85) or with an unknown one is said as such.
                'regular' => 0, 'technical' => 0, 'incompleteends' => 0, 'unclassified' => 0,
                // Of the failed: those on hold, resumable after a decision (persisted disposition; #180 AK05, 0.7.90).
                'heldsittings' => 0,
                'sample' => ['n' => 0, 's' => 0.0, 'ss' => 0.0], 'lastend' => null, 'firststart' => null,
                // Ended executions that are no sitting's whole duration (#181): failed, given up, a part of a sitting
                // that was retried, a technical end. Counted, said, never a sample.
                'partial' => 0,
                // Collected sittings without a completion verdict (before 0.7.85): not samples (0.7.90).
                'legacy' => 0,
                // When the run was recorded as finished (run_log run_finished), or null: never "now" (#181 AK05).
                'finishedat' => null,
                'requested' => null,
                'flying' => 0, 'flyingstarts' => 0, 'flyinglast' => null, 'flyingbound' => 0,
                // What the sittings in flight had answered when their execution bound its engine attempt (the
                // server's own count at bind, #173/#176): the pace is of the answers since, not of the whole count.
                // Null where a sitting in flight has no such count yet (#181 AK02).
                'flyingbaseline' => 0,
                // The count now of the same sittings (order of 01.12.2026 §4.3); null where unknown.
                'flyinganswered' => 0,
                // The durations of its last RECENT finished executions: a duration that drifts (a site under more
                // load than an hour ago) shows as a gap between these and the whole sample.
                'recent' => ['n' => 0, 's' => 0.0, 'ss' => 0.0],
                // Busy seconds inside the window, and since when there was any: a site that started five
                // minutes ago has had five minutes to be busy, not the whole window.
                'busy' => 0.0, 'busyfrom' => null, 'window' => 0,
            ];
        }
        $all = array_keys($out['runs']);
        if ($all === []) {
            return $out;
        }
        [$insql, $params] = $DB->get_in_or_equal($all, SQL_PARAMS_NAMED, 'fr');

        // Sittings per run and status, in one GROUP BY; in flight is a running sitting whose lease holds; on hold a failed
        // sitting whose persisted disposition holds it (the rule the progress, the queue and the sittings table read).
        $held = attempt_scheduler::held_of_sql('a', $all);
        $verdict = static fn(string $class): string => "COALESCE(a.completionjson, '') LIKE '%\"class\":\"{$class}\"%'";
        $rows = $DB->get_recordset_sql(
            "SELECT x.runid, x.status, x.live, x.held, x.verdict, COUNT(1) AS n
               FROM (SELECT a.runid, a.status,
                            CASE WHEN a.status = :running AND a.leaseexpires > :now THEN 1 ELSE 0 END AS live,
                            CASE WHEN a.status = :failed AND {$held} THEN 1 ELSE 0 END AS held,
                            CASE WHEN a.status NOT IN (:collected, :validated) THEN ''
                                 WHEN " . $verdict(completion_contract::REGULAR) . " THEN 'regular'
                                 WHEN " . $verdict(completion_contract::TECHNICAL) . " THEN 'technical'
                                 WHEN " . $verdict(completion_contract::INCOMPLETE) . " THEN 'incompleteends'
                                 ELSE 'unclassified' END AS verdict
                       FROM {local_catquizlab_attempt} a
                      WHERE a.runid {$insql}) x
           GROUP BY x.runid, x.status, x.live, x.held, x.verdict",
            $params + ['running' => attempt_scheduler::STATUS_RUNNING, 'now' => $now,
                'failed' => attempt_scheduler::STATUS_FAILED, 'collected' => attempt_scheduler::STATUS_COLLECTED,
                'validated' => attempt_scheduler::STATUS_VALIDATED]
        );
        foreach ($rows as $row) {
            $id = (int) $row->runid;
            /** @var array<string, mixed> $r */
            $r = $out['runs'][$id];
            $n = (int) $row->n;
            $r['total'] += $n;
            switch ((int) $row->status) {
                case attempt_scheduler::STATUS_QUEUED:
                    $r['queued'] += $n;
                    $r['open'] += $n;
                    break;
                case attempt_scheduler::STATUS_RUNNING:
                    // A lease that has run out is a sitting nobody plays: reclaimed and queued again later.
                    $r[(int) $row->live === 1 ? 'inflight' : 'stale'] += $n;
                    $r['open'] += $n;
                    break;
                case attempt_scheduler::STATUS_TRACEPENDING:
                    $r['tracepending'] += $n;
                    $r['open'] += $n;
                    break;
                case attempt_scheduler::STATUS_COLLECTED:
                case attempt_scheduler::STATUS_VALIDATED:
                    $r['collected'] += $n;
                    $r[(string) $row->verdict] += $n;
                    break;
                case attempt_scheduler::STATUS_CANCELLED:
                    // Closed by an operator (#166): ended, and not failed.
                    $r['cancelled'] += $n;
                    break;
                default:
                    $r['failed'] += $n;
                    $r['heldsittings'] += (int) $row->held === 1 ? $n : 0;
            }
            $out['runs'][$id] = $r;
        }
        $rows->close();
        // The plan is the denominator (#186 AK05): a run whose setup has not created its sittings counts with what it
        // planned, so one finished run beside five without sittings is 1000 of 6000, never 1000 of 1000.
        foreach ($out['runs'] as $runid => $run) {
            $out['runs'][$runid]['sittings'] = $run['total'];
            $out['runs'][$runid]['unbuilt'] = max(0, $run['planned'] - $run['total']);
            $out['runs'][$runid]['total'] = max($run['total'], $run['planned']);
        }

        // Durations (#181 AK01): a sample is a whole sitting — collected regularly in one execution, with a running
        // time. A failed or abandoned execution, the last part of a retried sitting, a technical or incomplete end
        // (completion contract, #179) is not; they are counted apart (partial). One execution: at most one start in
        // the sitting's history (rows of releases that wrote none count as one). Until 0.7.84 every collected and
        // failed execution was a "finished sitting": twenty executions broken off by a connection timeout made a
        // sample of twenty sittings that never were (CLARA run 121).
        // Inlined, not bound: the condition stands three times in one statement, and a named parameter may be used once.
        // Since 0.7.90 (order of 30.11.2026 §7): only a sitting the completion contract judged regular is a sample —
        // positively, not "neither technical nor incomplete": an unknown verdict, or none (a sitting collected before
        // the contract, 0.7.85), is no full sample. Those are counted apart (legacy, unknown) and said as such.
        // Since 0.7.96 (re-audit 03.12.2026 §3.11): exactly one start, exactly one collection, and the collection of
        // that very execution (its identity, the start's row). A history without a start (a release that wrote none, a
        // log cut off) or with a second collection is no proof of one whole execution: counted apart, not a sample.
        // Since 0.7.98 (re-audit 05.12.2026, #181): the starts and collections of each sitting counted once, in one
        // grouped pass over the runs' histories joined to every row — not three correlated subqueries per history row,
        // written twice (whole and legacy). The same condition: exactly one start, exactly one collection, and this
        // row the collection of that very execution.
        $one = "h.starts = 1 AND h.collections = 1 AND l.executionid = h.laststart";
        [$hinsql, $hparams] = $DB->get_in_or_equal($all, SQL_PARAMS_NAMED, 'fh');
        $hparams += ['hstarted' => attempt_history::STARTED, 'hcollected' => attempt_history::COLLECTED,
            'hstarted2' => attempt_history::STARTED, 'hcollected2' => attempt_history::COLLECTED,
            'hstarted3' => attempt_history::STARTED];
        $history = "LEFT JOIN (SELECT attemptid,
                                      SUM(CASE WHEN outcome = :hstarted THEN 1 ELSE 0 END) AS starts,
                                      SUM(CASE WHEN outcome = :hcollected THEN 1 ELSE 0 END) AS collections,
                                      MAX(CASE WHEN outcome = :hstarted3 THEN id ELSE NULL END) AS laststart
                                 FROM {local_catquizlab_attemptlog}
                                WHERE runid {$hinsql} AND outcome IN (:hstarted2, :hcollected2)
                             GROUP BY attemptid) h ON h.attemptid = l.attemptid";
        $collected = "l.outcome = '" . attempt_history::COLLECTED . "' AND COALESCE(l.runtimems, 0) > 0";
        $whole = "{$collected} AND COALESCE(a.completionjson, '') LIKE '%\"class\":\""
            . completion_contract::REGULAR . "\"%' AND {$one}";
        $legacy = "{$collected} AND COALESCE(a.completionjson, '') = '' AND {$one}";
        $finished = $DB->get_recordset_sql(
            "SELECT l.runid,
                    SUM(CASE WHEN {$whole} THEN 1 ELSE 0 END) AS n,
                    SUM(CASE WHEN {$whole} THEN l.runtimems ELSE 0 END) AS s,
                    SUM(CASE WHEN {$whole} THEN l.runtimems * l.runtimems ELSE 0 END) AS ss,
                    SUM(CASE WHEN {$legacy} THEN 1 ELSE 0 END) AS legacy,
                    COUNT(1) AS ended, MAX(l.timecreated) AS lastend
               FROM {local_catquizlab_attemptlog} l
          LEFT JOIN {local_catquizlab_attempt} a ON a.id = l.attemptid
                    {$history}
              WHERE l.runid {$insql} AND l.outcome IN (:collected2, :failed)
           GROUP BY l.runid",
            $params + $hparams + ['collected2' => attempt_history::COLLECTED, 'failed' => attempt_history::FAILED]
        );
        foreach ($finished as $row) {
            $out['runs'][(int) $row->runid]['sample'] = ['n' => (int) $row->n, 's' => (float) $row->s / 1000,
                'ss' => (float) $row->ss / 1e6];
            $out['runs'][(int) $row->runid]['partial'] = (int) $row->ended - (int) $row->n;
            // Collected before the completion contract (0.7.85): whole perhaps, but not judged — no sample, said apart.
            $out['runs'][(int) $row->runid]['legacy'] = (int) $row->legacy;
            $out['runs'][(int) $row->runid]['lastend'] = (int) $row->lastend;
        }
        $finished->close();
        $recent = $DB->get_recordset_sql(
            "SELECT x.runid, COUNT(1) AS n, SUM(x.runtimems) AS s, SUM(x.runtimems * x.runtimems) AS ss
               FROM (SELECT l.runid, l.runtimems,
                            ROW_NUMBER() OVER (PARTITION BY l.runid ORDER BY l.timecreated DESC, l.id DESC) AS position
                       FROM {local_catquizlab_attemptlog} l
                  LEFT JOIN {local_catquizlab_attempt} a ON a.id = l.attemptid
                            {$history}
                      WHERE l.runid {$insql} AND {$whole}) x
              WHERE x.position <= :recent
           GROUP BY x.runid",
            $params + $hparams + ['recent' => self::RECENT]
        );
        foreach ($recent as $row) {
            $out['runs'][(int) $row->runid]['recent'] = ['n' => (int) $row->n, 's' => (float) $row->s / 1000,
                'ss' => (float) $row->ss / 1e6];
        }
        $recent->close();
        // The recorded end of a finished run (#181 AK05): its run_finished event.
        $ends = $DB->get_records_sql_menu(
            "SELECT runid, MAX(timecreated) FROM {local_catquizlab_runlog}
              WHERE runid {$insql} AND event = :finishedevent GROUP BY runid",
            $params + ['finishedevent' => run_log::RUN_FINISHED]
        );
        foreach ($ends as $runid => $end) {
            $out['runs'][(int) $runid]['finishedat'] = (int) $end;
        }

        // The first start of each run: persisted, so it never moves with a poll.
        $firsts = $DB->get_records_sql_menu(
            "SELECT runid, MIN(timecreated) FROM {local_catquizlab_attemptlog}
              WHERE runid {$insql} AND outcome = :started GROUP BY runid",
            $params + ['started' => attempt_history::STARTED]
        );
        foreach ($firsts as $runid => $first) {
            $out['runs'][(int) $runid]['firststart'] = (int) $first;
        }
        // When a start was first asked for: "not yet — start requested …" before the first sitting begins.
        $requests = $DB->get_records_sql_menu(
            "SELECT runid, MIN(timecreated) FROM {local_catquizlab_runlog}
              WHERE runid {$insql} AND event = :event GROUP BY runid",
            $params + ['event' => run_log::START_REQUESTED]
        );
        foreach ($requests as $runid => $first) {
            $out['runs'][(int) $runid]['requested'] = (int) $first;
        }

        // Claimable now: ready or running, neither paused nor held. A worker claims from these only.
        foreach ($out['runs'] as $runid => $run) {
            $ready = in_array($run['status'], [registry::STATUS_READY, registry::STATUS_RUNNING], true);
            if ($ready && !$run['paused'] && !$run['held']) {
                $out['claimable'][] = $runid;
            }
        }

        // The window: at least WINDOW, three mean durations where sittings are long, so one fits in it. The
        // durations of the runs being played now: an old experiment's hour-long sittings must not stretch the
        // window of a site now playing one-minute ones, or the window is mostly idle time and the capacity reads low.
        $n = 0;
        $s = 0.0;
        $basis = $out['claimable'] !== [] ? array_intersect_key($out['runs'], array_flip($out['claimable'])) : $out['runs'];
        foreach ($basis as $run) {
            $n += $run['sample']['n'];
            $s += $run['sample']['s'];
        }
        $window = (int) max(self::WINDOW, ceil(3 * ($n > 0 ? $s / $n : 0.0)));
        $since = $now - $window;

        // Busy time inside the window (#160 AK07): of an execution that began before the window, only the part
        // inside it. Counting the whole of a long sitting that merely ended in the window made slots no worker had.
        $busy = $DB->get_recordset_sql(
            "SELECT runid, SUM(CASE WHEN timecreated * 1000 - COALESCE(runtimems, 0) < :sincems
                                    THEN timecreated * 1000 - :sincems2 ELSE COALESCE(runtimems, 0) END) AS busyms,
                    MIN(timecreated * 1000 - COALESCE(runtimems, 0)) AS firstms
               FROM {local_catquizlab_attemptlog}
              WHERE runid {$insql} AND outcome IN (:collected, :failed) AND timecreated > :since AND timecreated <= :now
           GROUP BY runid",
            $params + ['collected' => attempt_history::COLLECTED, 'failed' => attempt_history::FAILED,
                'since' => $since, 'now' => $now, 'sincems' => $since * 1000, 'sincems2' => $since * 1000]
        );
        foreach ($busy as $row) {
            $id = (int) $row->runid;
            /** @var array<string, mixed> $r */
            $r = $out['runs'][$id];
            $r['busy'] += max(0.0, (float) $row->busyms / 1000);
            $r['busyfrom'] = min($r['busyfrom'] ?? PHP_INT_MAX, max($since, (int) floor((float) $row->firstms / 1000)));
            $out['runs'][$id] = $r;
        }
        $busy->close();

        // Sittings in flight: how many, since when, and their part of the window.
        $flying = $DB->get_recordset_sql(
            "SELECT a.runid, COUNT(1) AS n, SUM(s.started) AS sumstart, MIN(s.started) AS firststart,
                    MAX(s.started) AS laststart,
                    SUM(CASE WHEN s.started < :since THEN :window ELSE :now - s.started END) AS busy
               FROM {local_catquizlab_attempt} a
               JOIN (SELECT attemptid, MAX(timecreated) AS started
                       FROM {local_catquizlab_attemptlog}
                      WHERE runid {$insql} AND outcome = :started
                   GROUP BY attemptid) s ON s.attemptid = a.id
              WHERE a.status = :running AND a.leaseexpires > :now2
           GROUP BY a.runid",
            $params + ['started' => attempt_history::STARTED, 'running' => attempt_scheduler::STATUS_RUNNING,
                'since' => $since, 'window' => $window, 'now' => $now, 'now2' => $now]
        );
        foreach ($flying as $row) {
            $id = (int) $row->runid;
            /** @var array<string, mixed> $r */
            $r = $out['runs'][$id];
            $r['flying'] = (int) $row->n;
            $r['flyingstarts'] = (int) $row->sumstart;
            $r['flyinglast'] = (int) $row->laststart;
            $r['busy'] += max(0.0, (float) $row->busy);
            $r['busyfrom'] = min($r['busyfrom'] ?? PHP_INT_MAX, max($since, (int) $row->firststart));
            $out['runs'][$id] = $r;
        }
        $flying->close();
        // Their baselines: the server's count when the current execution bound its engine attempt. One row per
        // sitting in flight (as many as there are workers), read with the bind's own snapshot.
        // With the count now of the same rows (order of 01.12.2026 §4.3): the pace's answers are those of exactly the
        // sittings whose baselines and live leases are counted — until 0.7.92 the count of every running sitting,
        // stale leases too, against the baselines of the live ones only.
        $hasengine = $DB->get_manager()->table_exists('adaptivequiz_attempt');
        $current = $hasengine ? 'aa.questionsattempted AS nowanswered, aa.uniqueid AS nowquba'
            : 'NULL AS nowanswered, NULL AS nowquba';
        $engine = $hasengine ? 'LEFT JOIN {adaptivequiz_attempt} aa ON aa.id = a.engineattemptid' : '';
        $bound = $DB->get_recordset_sql(
            "SELECT l.id, a.runid, l.diagnosis, l.timecreated, l.engineattemptid AS boundengine,
                    a.engineattemptid AS currentengine, {$current}
               FROM {local_catquizlab_attempt} a
               JOIN {local_catquizlab_attemptlog} l ON l.attemptid = a.id AND l.outcome = :bound
                                                   AND l.executionid = a.executionid
                    {$engine}
              WHERE a.runid {$insql} AND a.status = :running AND a.leaseexpires > :now",
            $params + ['bound' => attempt_history::BOUND, 'running' => attempt_scheduler::STATUS_RUNNING, 'now' => $now]
        );
        $baselines = [];
        $boundat = [];
        $answered = [];
        foreach ($bound as $row) {
            // When the execution bound its engine attempt: its active time starts there, not at the claim (#181 AK02).
            $boundat[(int) $row->runid][] = (int) $row->timecreated;
            $server = (json_decode((string) $row->diagnosis, true) ?: [])['server'] ?? [];
            // The count belongs to the engine attempt the execution bound; a sitting bound to another one since (a new
            // generation) has no baseline from it (order of 30.11.2026 §7: per execution and host attempt).
            $same = (int) ($row->boundengine ?? 0) > 0 && (int) $row->boundengine === (int) ($row->currentengine ?? 0);
            // And the same question usage (re-audit 03.12.2026 §3.11, #181 AK02): a usage replaced under the same host
            // attempt is another generation of answers. A usage not known on either side is not the same one
            // (re-audit 05.12.2026): no generation, no delta — the baseline is unknown, never taken as given.
            $same = $same && isset($server['qubaid']) && $row->nowquba !== null && (int) $server['qubaid'] > 0
                && (int) $server['qubaid'] === (int) $row->nowquba;
            $count = $same && isset($server['questionsattempted']) && (bool) ($server['found'] ?? false)
                ? (int) $server['questionsattempted'] : null;
            $countnow = $same && $row->nowanswered !== null ? (int) $row->nowanswered : null;
            // A count below its baseline is no progress of this execution: unknown, never summed away by the others.
            if ($count !== null && $countnow !== null && $countnow < $count) {
                $count = null;
                $countnow = null;
            }
            $baselines[(int) $row->runid][] = $count;
            $answered[(int) $row->runid][] = $countnow;
        }
        $bound->close();
        foreach ($out['runs'] as $runid => $run) {
            $out['runs'][$runid]['window'] = $window;
            $known = $baselines[$runid] ?? [];
            // Every sitting in flight needs its own: one without makes the run's pace unknown, not a guess.
            $whole = count($known) === $run['flying'] && !in_array(null, $known, true);
            $out['runs'][$runid]['flyingbaseline'] = $whole ? array_sum($known) : ($run['flying'] === 0 ? 0 : null);
            // The bind times of the same rows, summed: the pace counts the answers since the bind over the time since
            // it (0.7.90); unknown whenever a baseline is.
            $out['runs'][$runid]['flyingbound'] = $whole ? array_sum($boundat[$runid] ?? [])
                : ($run['flying'] === 0 ? 0 : null);
            // The count now of the same sittings; unknown with any of them unknown.
            $counts = $answered[$runid] ?? [];
            $out['runs'][$runid]['flyinganswered'] = $whole && !in_array(null, $counts, true)
                && count($counts) === $run['flying'] ? array_sum($counts) : ($run['flying'] === 0 ? 0 : null);
        }

        // The queue as job_claim reads it (#163): the experiment's place in the line, then timecreated, then id; the
        // due time only says from when. Grouped by run and due time, so a thousand fresh sittings of a run are one
        // group and each retry with its own time another.
        if ($out['claimable'] !== []) {
            [$qsql, $qparams] = $DB->get_in_or_equal($out['claimable'], SQL_PARAMS_NAMED, 'q');
            // With the answers the group's sittings keep (order of 01.12.2026 §4.3): a requeued sitting that keeps its
            // engine attempt goes on where it was, so the credit belongs to its own group — its retry's due time —, not
            // to the run's first groups as until 0.7.92. Counted as question_progress counts "queued": the engine
            // attempt of the sitting's account on the run's activity, not retired.
            $kept = '0';
            $join = '';
            if ($DB->get_manager()->table_exists('adaptivequiz_attempt')) {
                $kept = "SUM(CASE WHEN aa.id IS NOT NULL AND aa.userid = p.moodleuserid AND aa.instance = cm.instance
                                   AND NOT EXISTS (SELECT 1 FROM {local_catquizlab_retired} x WHERE x.engineattemptid = aa.id)
                                  THEN aa.questionsattempted ELSE 0 END)";
                $join = "JOIN {local_catquizlab_run} r ON r.id = a.runid
                    LEFT JOIN {course_modules} cm ON cm.id = r.testcmid
                    LEFT JOIN {local_catquizlab_person} p ON p.id = a.personid
                    LEFT JOIN {adaptivequiz_attempt} aa ON aa.id = a.engineattemptid";
            }
            $groups = $DB->get_recordset_sql(
                "SELECT a.runid, a.nextruntime, COUNT(1) AS n, MIN(a.timecreated) AS firstcreated, MIN(a.id) AS firstid,
                        {$kept} AS kept
                   FROM {local_catquizlab_attempt} a
                        {$join}
                  WHERE a.runid {$qsql} AND a.status = :queued
               GROUP BY a.runid, a.nextruntime",
                $qparams + ['queued' => attempt_scheduler::STATUS_QUEUED]
            );
            // Not in the line: given a place at its end at the line's next move.
            $last = $out['line'] === [] ? 0 : max($out['line']) + 1;
            $rank = fn(int $runid): int => $out['line'][$out['runs'][$runid]['experimentid']] ?? $last;
            foreach ($groups as $row) {
                $out['groups'][] = ['runid' => (int) $row->runid, 'due' => (int) $row->nextruntime, 'n' => (int) $row->n,
                    'firstcreated' => (int) $row->firstcreated, 'firstid' => (int) $row->firstid,
                    'rank' => $rank((int) $row->runid), 'kept' => (int) $row->kept];
            }
            $groups->close();
            // A sitting whose lease ran out is reclaimed and queued again with a backoff: at the end of its experiment.
            foreach ($out['claimable'] as $runid) {
                if ($out['runs'][$runid]['stale'] > 0) {
                    $out['groups'][] = ['runid' => $runid, 'due' => $now + attempt_scheduler::RETRY_BACKOFF,
                        'n' => $out['runs'][$runid]['stale'], 'firstcreated' => PHP_INT_MAX, 'firstid' => PHP_INT_MAX,
                        'rank' => $rank($runid), 'kept' => 0];
                }
            }
            usort($out['groups'], static fn(array $a, array $b): int =>
                [$a['rank'], $a['firstcreated'], $a['firstid'], $a['due']]
                <=> [$b['rank'], $b['firstcreated'], $b['firstid'], $b['due']]);
        }
        // The population guard as job_claim applies it (#181 AK11, 0.7.90): which claimable runs share a count of sittings
        // in play, and how many it may reach.
        $out['guard'] = population_guard::scopes($out['claimable']);

        return $out;
    }

    /**
     * The execution line as ranks: the holder 0, the experiments waiting behind it 1, 2, … in the line's order (#163).
     *
     * @return array<int, int> Experiment id => rank.
     */
    public static function line(): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_catquizlab_execqueue')) {
            return [];
        }
        $rows = $DB->get_records_select(
            'local_catquizlab_execqueue',
            'state IN (:waiting, :running)',
            ['waiting' => execution_queue::WAITING, 'running' => execution_queue::RUNNING],
            'position ASC, id ASC',
            'id, experimentid, state'
        );
        $line = [];
        $holder = execution_queue::holder();
        if ($holder > 0) {
            $line[$holder] = 0;
        }
        foreach ($rows as $row) {
            if (!isset($line[(int) $row->experimentid])) {
                $line[(int) $row->experimentid] = count($line) + ($holder > 0 ? 0 : 1);
            }
        }

        return $line;
    }
}
