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
 * How far an experiment has got, and what it is doing right now.
 *
 * One source for all of it. The shell, the progress step, the run list and the
 * live poll each used to work the numbers out themselves, which is why a header
 * could say an experiment was running while the table below it showed nothing
 * in flight — both were right about the question they had asked, and they had
 * asked different questions seconds apart.
 *
 * The operational state is deliberately narrower than "running": a worker that
 * has not reported yet is STARTING, an experiment with nothing in flight is
 * WAITING with a reason, and a held run is BLOCKED. Saying RUNNING when nothing
 * is being played is the claim that made every other number suspect.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class live_progress {
    /** @var string[] The admission's words of this request and second (admission_text()). */
    protected static array $admissionmemo = [];

    /** @var string Nothing built yet. */
    public const DRAFT = 'draft';

    /** @var string Workers asked for, none reporting yet. */
    public const STARTING = 'starting';

    /** @var string Sittings are being played right now. */
    public const RUNNING = 'running';

    /** @var string Ready, with nothing in flight. */
    public const WAITING = 'waiting';

    /** @var string Held by a person. */
    public const PAUSED = 'paused';

    /** @var string Held because something needs fixing. */
    public const BLOCKED = 'blocked';

    /** @var string Sittings done, results being computed. */
    public const AGGREGATING = 'aggregating';

    /** @var string Everything done. */
    public const FINISHED = 'finished';

    /**
     * @var string Nothing left to play because an operator closed what was open: stopped, not finished (#141, #158).
     *      "All experiments" called the CLARA case — 1018 of 6000 collected, 4982 closed by the stop — "Finished".
     */
    public const STOPPED = 'stopped';

    /**
     * @var string Nothing left to play, but sittings on hold or failed for good that can still be continued, or discarded
     *     and started again (#181 AK06, decision of 30.11.2026): not finished. Until 0.7.91 "Finished".
     */
    public const INCOMPLETE = 'incomplete';

    /**
     * @var string Nothing left to play, sittings on hold or failed for good, and none of them can be continued or
     *     started again (its activity is gone, its run was cancelled): finished, but not complete (#181 AK06).
     */
    public const FINISHED_INCOMPLETE = 'finishedincomplete';

    /**
     * Everything a page needs to show progress, in one call.
     *
     * @param int $experimentid The experiment.
     * @return array<mixed>
     */
    public static function snapshot(int $experimentid): array {
        global $DB;

        $runs = $experimentid > 0
            ? $DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC')
            : [];

        if ($runs === []) {
            return self::empty_snapshot($experimentid);
        }

        // One that has ended from what was stored of it (#199 AK04): the same figures, none of its sittings read.
        $now = time();
        $stored = progress_overview::stored($experimentid, array_map('intval', array_keys($runs)), $now);
        if ($stored !== null) {
            return $stored;
        }

        // Every count from one reading, the same the forecast reads (#160 AK09): no query per run (#160 AK12).
        $runids = array_map('intval', array_keys($runs));
        $figures = run_figures::read($runids, $now);
        $forecast = eta::forecast($runids, $now, $figures);

        return self::build($experimentid, $runs, $figures, $forecast, $now);
    }

    /**
     * The site's workers as every experiment's card says them: of this moment, whatever the experiment's own state.
     *
     * @param mixed[] $workers worker_registry::summary().
     * @return array{workers: int, starting: int, workerstates: string}
     */
    public static function workers_now(array $workers): array {
        return [
            'workers'   => (int) $workers['live'],
            'starting'  => (int) $workers['starting'],
            // The workers' states apart (order of 01.12.2026 §2.2): playing, ready, waiting for their planned start
            // (and when the next may claim), draining, stale.
            'workerstates' => get_string('progress:workerstates', 'local_catquizlab', (object) [
                'playing' => (int) ($workers['playing'] ?? 0), 'ready' => (int) ($workers['ready'] ?? 0),
                'waiting' => (int) ($workers['waiting'] ?? 0), 'draining' => (int) ($workers['draining'] ?? 0),
                'stale' => (int) ($workers['stale'] ?? 0), 'next' => (int) ($workers['nextadmission'] ?? 0),
                'guardwaiting' => (int) ($workers['guardwaiting'] ?? 0)])
                . ' ' . get_string('capacity:overlaps', 'local_catquizlab', (object) [
                'playingdraining' => (int) ($workers['playingdraining'] ?? 0), 'early' => (int) ($workers['early'] ?? 0),
                'stale' => (int) ($workers['stale'] ?? 0), 'orphanleases' => (int) ($workers['orphanleases'] ?? 0)])
                . ' ' . self::admission_text($workers),
        ];
    }

    /**
     * An experiment's snapshot from a reading taken for many: the overview of all experiments builds each of them
     * from one run_figures::read() and one forecast, so that no figure costs a query per run or per experiment
     * (#158 AK6) and every experiment says what its own page says (#158 AK8).
     *
     * @param int $experimentid The experiment.
     * @param \stdClass[] $runs Its run records, by id.
     * @param mixed[] $figures run_figures::read() covering them.
     * @param mixed[] $forecast eta::forecast() from that reading.
     * @param int $now The clock of the reading.
     * @return array<mixed>
     */
    public static function build(int $experimentid, array $runs, array $figures, array $forecast, int $now): array {
        $component = 'local_catquizlab';
        if ($runs === []) {
            return self::empty_snapshot($experimentid);
        }
        $rows = [];
        $totals = ['done' => 0, 'total' => 0, 'running' => 0, 'queued' => 0, 'failed' => 0, 'held' => 0, 'cancelled' => 0,
            'regular' => 0, 'technical' => 0, 'incompleteends' => 0, 'unclassified' => 0,
            // Planned sittings no setup has created (#186 AK05), by why: to come (draft, being set up), the setup
            // failed, said to be set up without them (the CLARA case), or a stop cancelled the run before its setup.
            'unbuilt' => 0, 'setuppending' => 0, 'setupfailed' => 0, 'setupmissing' => 0, 'setupcancelled' => 0];
        $setupruns = ['failed' => [], 'missing' => [], 'pending' => []];

        foreach ($runs as $run) {
            $f = $figures['runs'][(int) $run->id];
            $inflight = (int) $f['inflight'];
            $done = (int) $f['collected'];
            $total = (int) $f['total'];
            // Failed for good and on hold apart, by the persisted disposition (#180 AK05): the table, the header, the
            // poll and the export say the same.
            $held = (int) $f['heldsittings'];
            $failed = max(0, (int) $f['failed'] - $held);
            $cancelled = (int) $f['cancelled'];

            $totals['done'] += $done;
            $totals['total'] += $total;
            // Of the collected: results (regular ends) and diagnoses (order of 01.12.2026 §4.1).
            foreach (['regular', 'technical', 'incompleteends', 'unclassified'] as $kind) {
                $totals[$kind] += (int) ($f[$kind] ?? 0);
            }
            $nonregular = $done - (int) ($f['regular'] ?? 0);
            $totals['failed'] += $failed;
            $totals['held'] += $held;
            $totals['cancelled'] += $cancelled;
            $totals['running'] += $inflight;
            $totals['queued'] += max(0, (int) $f['open'] - $inflight);
            $unbuilt = (int) ($f['unbuilt'] ?? 0);
            $setup = $unbuilt > 0 ? setup_evidence::classify((int) $f['status'], ['sittings']) : setup_evidence::COMPLETE;
            $totals['unbuilt'] += $unbuilt;
            if ($unbuilt > 0) {
                $key = 'setup' . $setup;
                $totals[$key] = ($totals[$key] ?? 0) + $unbuilt;
                if (isset($setupruns[$setup])) {
                    $setupruns[$setup][] = (int) $run->id;
                }
            }

            $rows[] = [
                'runid'    => (int) $run->id,
                'cellkey'  => (string) $run->cellkey,
                'strategy' => (string) $f['strategy'],
                'strategylabel' => $f['strategy'] !== '' ? strategy_catalog::display_label((string) $f['strategy']) : '',
                'status'   => (int) $f['status'],
                'statuslabel' => run_registry::status_label((int) $f['status'])
                    . ($f['paused'] && !$f['held'] ? ' · ' . get_string('progress:statepaused', $component) : ''),
                'url'      => (new \moodle_url('/local/catquizlab/runs.php', ['runid' => (int) $run->id]))->out(false),
                'done'     => $done,
                'total'    => $total,
                'percent'  => self::percent($done, $total),
                'inflight' => $inflight,
                'tracepending' => (int) $f['tracepending'],
                'failed'   => $failed,
                'heldsittings' => $held,
                // Waiting in the queue, and executions that ended without a whole sitting (failed, given up, the part of
                // a sitting that was retried): sittings, executions and questions said apart (#180 AK05).
                'queued'   => (int) $f['queued'],
                'partialexecutions' => (int) $f['partial'],
                // Closed by an operator (#166): apart from failed, in every figure.
                'cancelled' => $cancelled,
                // Complete is every sitting collected with a regular end: a technical or incomplete end collected is
                // a diagnosis, not a result (order of 01.12.2026 §4.1).
                'complete' => $total > 0 && $done >= $total && $nonregular === 0,
                'regular'  => (int) ($f['regular'] ?? 0),
                'nonregular' => $nonregular,
                // What a screen reader says for the bar: the unit, not a bare percentage (#141 AK8).
                'sittingstext' => get_string('progress:sittingsvalue', $component, (object) ['done' => $done, 'total' => $total]),
                'held'     => (bool) $f['held'],
                'paused'   => (bool) $f['paused'],
                // Its sittings on hold or failed for good can be continued, or discarded and started again (#181 AK06).
                'restartable' => (bool) ($f['restartable'] ?? false),
                // Planned sittings its setup has not created, and why (#186 AK05): said in the row, counted in the total.
                'unbuilt'  => $unbuilt,
                'setup'    => $setup,
                'setuptext' => $unbuilt > 0 ? get_string('progress:setup' . $setup, $component, $unbuilt) : '',
            ];
        }
        // The planned runs whose rows are missing (#186 AK01): no row to show, their sittings planned and blocked until
        // Continue creates them — in the total and in what the setup is missing, as the experiment's state counts them.
        $absent = (int) (experiment_service::missing_sittings([$experimentid])[$experimentid] ?? 0);
        $totals['total'] += $absent;
        $totals['unbuilt'] += $absent;
        $totals['setupmissing'] += $absent;
        // Their runs, named in the reason by their cells: only read where there are any.
        $absentcells = $absent > 0 ? array_column(experiment_service::missing_runs($experimentid, $runs), 'cellkey') : [];

        // Questions, not only sittings: a sitting of 625 questions moves the bar while it is played (#141). From the
        // forecast's own reading, so the counter and the times rest on the same figures (#160 AK09).
        $questions = array_intersect_key($forecast['questions'], array_flip(array_column($rows, 'runid')));
        foreach ($rows as $i => $row) {
            $q = self::question_text($questions[$row['runid']]);
            $rows[$i]['questions'] = $q;
            // The run's bar is its questions where their total is known or estimated (#181 AK04): a classical run
            // half way through its 2500 items with no sitting collected yet is at half, not at 0. Labelled with what
            // the total is (exact, estimate, upper bound); the sittings are said beside it, apart.
            $byquestions = $q['hasexpected'];
            $rows[$i]['barpercent'] = $byquestions ? (int) $q['percent'] : $row['percent'];
            $rows[$i]['barkind'] = $byquestions ? $q['kind'] : 'sittings';
            $rows[$i]['bartext'] = $byquestions
                ? get_string('progress:runbarquestions', $component, (object) ['text' => $q['text'], 'kind' => $q['kindlabel']])
                : $row['sittingstext'];
            // The sittings, and beside them what is neither done nor ahead: on hold, failed for good, executions that
            // ended without a whole sitting — sittings and executions said apart, as the header says them (#180 AK05).
            $apart = [];
            // The logged execution ends the forecast does not use as a sample are no failures, retries or people (#180
            // AK05, #181, re-audit 05.12.2026): they are said only in the technical line, not beside the sittings.
            $said = ['nonregular' => 'progress:runnonregular', 'heldsittings' => 'progress:runheld',
                'failed' => 'progress:runfailed'];
            foreach ($said as $key => $string) {
                $value = $row[$key] ?? 0;
                if ($value > 0) {
                    $apart[] = get_string($string, $component, (string) $value);
                }
            }
            // Planned sittings no setup has created, and why (#186 AK05): in the row the poll updates, too.
            if ($row['setuptext'] !== '') {
                $apart[] = $row['setuptext'];
            }
            $rows[$i]['sittingsapart'] = implode(' · ', $apart);
            $rows[$i]['sittingsshort'] = get_string(
                'progress:sittingsshort',
                $component,
                (object) ['done' => $row['done'], 'total' => $row['total']]
            ) . ($apart === [] ? '' : ' · ' . $rows[$i]['sittingsapart']);
        }
        $qtotal = question_progress::total($questions);
        if ($absent > 0) {
            // The questions of planned runs whose rows are missing are not known before their setup (#186 AK05): the
            // experiment's total is unknown, never a percentage over the runs that happen to exist; their sittings are
            // said as not built yet.
            $qtotal['sittings']['unbuilt'] = (int) ($qtotal['sittings']['unbuilt'] ?? 0) + $absent;
            $qtotal['expected'] = null;
            $qtotal['remaining'] = null;
            $qtotal['percent'] = null;
            $qtotal['kind'] = question_progress::UNKNOWN;
        }
        $questiontotal = self::question_text($qtotal);
        $onhold = $totals['held'];

        $workers = $figures['workers'];
        $state = self::derive(
            $runs,
            $totals + ['setupruns' => $setupruns, 'absentcells' => $absentcells],
            $workers,
            $experimentid,
            $rows
        );

        $snapshot = [
            'experimentid' => $experimentid,
            'state'        => $state['state'],
            'label'        => get_string('progress:state' . $state['state'], $component),
            'reason'       => $state['reason'],
            'done'         => $totals['done'],
            'total'        => $totals['total'],
            'percent'      => self::percent($totals['done'], $totals['total']),
            'sittingstext' => get_string(
                'progress:sittingsvalue',
                $component,
                (object) ['done' => $totals['done'], 'total' => $totals['total']]
            ),
            // Results apart from what was collected (order of 01.12.2026 §4.1): the bar is the sittings processed; how
            // many of them are results is said beside it, and the state is never "Finished" with fewer.
            'regular'      => $totals['regular'],
            'nonregular'   => $totals['done'] - $totals['regular'],
            'resultstext'  => get_string('progress:resultsvalue', $component, (object) ['regular' => $totals['regular'],
                'total' => $totals['total'], 'technical' => $totals['technical'],
                'incomplete' => $totals['incompleteends'], 'unclassified' => $totals['unclassified']]),
            // The ends apart, and the last of them, for the live overview (#220).
            'ends'         => array_intersect_key($totals, array_flip(['regular', 'technical', 'incompleteends', 'unclassified'])),
            'lastend'      => max([0, ...array_map(static fn(array $f): int => max(
                (int) $f['lastend'],
                (int) $f['flyinglast']
            ), array_intersect_key($figures['runs'], array_flip(array_column($rows, 'runid'))))]),
            'questions'    => $questiontotal,
            'runs'         => $rows,
            // What is happening this second, which is the part somebody watches
            // rather than reads.
            'now'          => self::workers_now($workers) + [
                'inflight'  => $totals['running'],
                'queued'    => $totals['queued'],
                'collected' => $totals['done'],
                // Failed for good; those on hold (by their persisted disposition, resumable after a decision; 0.7.90)
                // apart (#181 AK06).
                'failed'    => $totals['failed'],
                // Logged execution ends the forecast does not use as samples (technical diagnosis only, #180 AK05).
                'notsampled' => array_sum(array_map(static fn(array $r): int => (int) $r['partialexecutions'], $rows)),
                'heldsittings' => $onhold,
                'cancelled' => $totals['cancelled'],
                // Planned and not created, by why (#186 AK05).
                'unbuilt'   => $totals['unbuilt'],
                'setuppending' => $totals['setuppending'],
                'setupfailed' => $totals['setupfailed'] + $totals['setupmissing'],
                'setupruns' => count($setupruns['failed']) + count($setupruns['missing']),
                // Of them, the sittings of planned runs whose rows are missing (#186 AK05), for the times.
                'absent' => $absent,
                'absentruns' => count($absentcells),
            ],
        ];
        // The times rest on the same counts the bar shows (#125).
        $snapshot['time'] = eta::estimate($experimentid, ['forecast' => $forecast] + $snapshot, $now);
        $snapshot = self::with_run_times($snapshot);
        // Mustache in PHP has no ".length": the per-run table never rendered. A run has a row each, and an experiment
        // without runs is empty_snapshot()'s.
        $snapshot['hasruns'] = true;

        return $snapshot;
    }

    /**
     * The runs' times as text, in the runs' rows.
     *
     * @param mixed[] $snapshot A snapshot with its times.
     * @return array<mixed>
     */
    public static function with_run_times(array $snapshot): array {
        $times = array_column($snapshot['time']['runs'], 'text', 'runid');
        foreach ($snapshot['runs'] as $i => $row) {
            $snapshot['runs'][$i]['time'] = $times[$row['runid']] ?? null;
        }

        return $snapshot;
    }

    /**
     * Which of the operational states this experiment is in, and why.
     *
     * @param mixed[] $runs The runs.
     * @param mixed[] $totals Attempt totals across them.
     * @param mixed[] $workers The worker summary.
     * @param int $experimentid The experiment.
     * @param mixed[] $rows The progress rows, with held and paused from the run records.
     * @return array{state: string, reason: string}
     */
    protected static function derive(array $runs, array $totals, array $workers, int $experimentid, array $rows): array {
        $component = 'local_catquizlab';

        $statuses = array_map(static function (\stdClass $run): int {
            return (int) $run->status;
        }, $runs);

        $held = 0;
        foreach ($rows as $row) {
            // Failed, or paused by the circuit breaker (#133). A run whose setup failed or never happened is failed too,
            // but its reason is the setup, said below with every such run named (#186 AK05; found by the interface
            // end-to-end run of 03.12.2026: "Run #9 was stopped after repeated failures" for five failed setups).
            $setup = $row['setup'] ?? setup_evidence::COMPLETE;
            $nosetup = in_array($setup, [setup_evidence::FAILED, setup_evidence::MISSING], true);
            if ($row['held'] && !$nosetup) {
                $held = (int) $row['runid'];
                break;
            }
        }
        if ($held > 0) {
            return [
                'state'  => self::BLOCKED,
                'reason' => get_string('progress:reasonblocked', $component, $held),
            ];
        }
        // A run whose setup failed, or one said to be set up without its sittings (#186 AK02/AK05, CLARA runs 133–137):
        // its planned sittings are neither done nor coming by themselves. Blocked, with the runs named — never
        // "Complete" over the sittings that happen to exist.
        $setupruns = (array) ($totals['setupruns'] ?? []);
        $notsetup = array_merge((array) ($setupruns['failed'] ?? []), (array) ($setupruns['missing'] ?? []));
        $absentcells = (array) ($totals['absentcells'] ?? []);
        if ($notsetup === [] && $absentcells !== []) {
            // Only planned runs whose rows are missing (#186 AK01/AK05): blocked until a Continue creates them.
            return ['state' => self::BLOCKED, 'reason' => get_string('progress:reasonnotcreated', $component, (object) [
                'count' => count($absentcells), 'cells' => implode(', ', $absentcells),
                'sittings' => (int) ($totals['setupmissing'] ?? 0)])];
        }
        if ($notsetup !== []) {
            sort($notsetup);

            return ['state' => self::BLOCKED, 'reason' => get_string('progress:reasonsetup', $component, (object) [
                'runs' => '#' . implode(', #', $notsetup), 'count' => count($notsetup),
                'sittings' => (int) ($totals['setupfailed'] ?? 0) + (int) ($totals['setupmissing'] ?? 0)])];
        }

        // Nothing left to play: collected, failed for good, on hold or closed by an operator. A run that ended
        // with a failed sitting used to stay "Waiting" for ever (#128). Planned sittings of a run a stop cancelled before
        // its setup are closed with it; those of a run still to be set up are not ended (#186 AK05).
        $cancelled = $totals['cancelled'] + (int) ($totals['setupcancelled'] ?? 0);
        $ended = $totals['done'] + $totals['failed'] + $totals['held'] + $cancelled;
        if ($totals['total'] > 0 && $ended >= $totals['total']) {
            if (in_array(registry::STATUS_AGGREGATING, $statuses, true)) {
                return ['state' => self::AGGREGATING, 'reason' => ''];
            }
            // Closed by a stop is not done: resuming plays it (#141, #158, #166).
            if ($cancelled > 0) {
                return ['state' => self::STOPPED, 'reason' => get_string(
                    'eta:stoppedleft',
                    $component,
                    $cancelled
                )];
            }

            // On hold or failed for good (#181 AK06, decision of 30.11.2026): not "Finished" — "Incomplete" while they
            // can be continued, or discarded and started again; "Finished, incomplete" where none of them can.
            $open = $totals['failed'] + $totals['held'];
            if ($open > 0) {
                $restartable = 0;
                foreach ($rows as $row) {
                    $restartable += !empty($row['restartable']) ? (int) $row['failed'] + (int) $row['heldsittings'] : 0;
                }
                $a = (object) ['held' => $totals['held'], 'failed' => $totals['failed'], 'restartable' => $restartable];

                return $restartable > 0
                    ? ['state' => self::INCOMPLETE, 'reason' => get_string('progress:reasonincomplete', $component, $a)]
                    : ['state' => self::FINISHED_INCOMPLETE, 'reason' => get_string(
                        'progress:reasonfinishedincomplete',
                        $component,
                        $a
                    )];
            }

            // Collected, but not every one with a regular end (order of 01.12.2026 §4.1): a technical end (the host's
            // time limit, an error), an incomplete one or one without a verdict is a diagnosis, not a result. Nothing
            // of it can be continued: finished, incomplete — CLARA run 128 after its reconciliation, 1 regular and 9
            // technical, is not "10 of 10 finished".
            $nonregular = $totals['done'] - $totals['regular'];
            if ($nonregular > 0) {
                return ['state' => self::FINISHED_INCOMPLETE, 'reason' => get_string(
                    'progress:reasonfinishednonregular',
                    $component,
                    (object) ['regular' => $totals['regular'], 'technical' => $totals['technical'],
                        'incomplete' => $totals['incompleteends'], 'unclassified' => $totals['unclassified']]
                )];
            }

            return ['state' => self::FINISHED, 'reason' => ''];
        }

        // Actual work, not the existence of a worker somewhere. "Simulation
        // running" beside "0 in flight" is the contradiction this rule exists
        // to prevent.
        if ($totals['running'] > 0) {
            return ['state' => self::RUNNING, 'reason' => ''];
        }

        if ((int) $workers['starting'] > 0) {
            return ['state' => self::STARTING, 'reason' => get_string('progress:reasonstarting', $component)];
        }

        // Paused by a person: per run, which is where the pause lives.
        foreach ($rows as $row) {
            if ($row['paused']) {
                return [
                    'state'  => self::PAUSED,
                    'reason' => get_string('progress:reasonpaused', $component),
                ];
            }
        }

        // Runs still to be set up, nothing of the others queued (#186 AK05): waiting for their setup, said as such.
        if ((int) ($totals['setuppending'] ?? 0) > 0 && $totals['queued'] === 0) {
            return ['state' => self::WAITING, 'reason' => get_string(
                'progress:reasonsetuppending',
                $component,
                count((array) ($setupruns['pending'] ?? []))
            )];
        }

        if ($totals['queued'] > 0) {
            // Ready, queued, and nobody playing them. Naming why is the
            // difference between a stall somebody can act on and a page that
            // simply sits there.
            $reason = (int) $workers['live'] === 0
                ? get_string('progress:reasonnoworker', $component)
                : get_string('progress:reasonbusy', $component);

            return ['state' => self::WAITING, 'reason' => $reason];
        }

        return ['state' => self::WAITING, 'reason' => get_string('progress:reasonidle', $component)];
    }

    /**
     * Question figures with the words a page shows for them.
     *
     * @param mixed[] $q From question_progress.
     * @return array<mixed> The figures, plus text (done of expected, and what the denominator is) and hasexpected.
     */
    protected static function question_text(array $q): array {
        $component = 'local_catquizlab';
        $a = (object) ['done' => $q['done'], 'expected' => $q['expected'] ?? '–', 'percent' => $q['percent'] ?? '–'];
        $q['text'] = $q['expected'] === null
            ? get_string('questions:doneunknown', $component, $a)
            : get_string('questions:done' . $q['kind'], $component, $a);
        $q['kindlabel'] = get_string('questions:kind' . $q['kind'], $component);
        // Said apart, never part of done or of the bar (#141 AK5, #180): answers of engine attempts a decision retired,
        // answers of engine attempts no sitting owns; and, counted but not ahead, the kept answers of sittings on hold
        // and what ended sittings will not answer without a decision. What does not add up is said too.
        $apart = [];
        foreach (['discarded', 'unknown', 'held', 'unclassified', 'tracepending', 'notahead'] as $key) {
            $q[$key] = $key === 'notahead' && ($q[$key] ?? null) === null ? null : (int) ($q[$key] ?? 0);
            $q[$key . 'text'] = (int) ($q[$key] ?? 0) > 0 ? get_string('questions:' . $key, $component, $q[$key]) : '';
            if ($q[$key . 'text'] !== '') {
                $apart[] = $q[$key . 'text'];
            }
        }
        if (!empty($q['ambiguous'])) {
            $apart[] = get_string('questions:ambiguous', $component, (int) $q['ambiguous']);
        }
        // Sittings, not questions, said apart where they bear on the questions (re-audit 03.12.2026 §3.10, #180 AK05):
        // those whose question usage is gone (no regular result, their answers unreadable) and the planned sittings not
        // built yet, whose questions are in the total (#186).
        foreach (['qubamissing', 'unbuilt'] as $key) {
            $n = (int) ($q['sittings'][$key] ?? 0);
            $q[$key . 'text'] = $n > 0 ? get_string('questions:' . $key, $component, $n) : '';
            if ($q[$key . 'text'] !== '') {
                $apart[] = $q[$key . 'text'];
            }
        }
        // What does not add up, in words, not as the keys of the computation.
        $q['diagnostics'] = $q['diagnostics'] ?? [];
        $words = array_map(static function (string $name) use ($component): string {
            $key = 'questions:diag_' . $name;

            return get_string_manager()->string_exists($key, $component) ? get_string($key, $component) : $name;
        }, $q['diagnostics']);
        $q['diagnosticstext'] = $q['diagnostics'] === [] ? ''
            : get_string('questions:diagnostics', $component, implode(', ', $words));
        if ($q['diagnosticstext'] !== '') {
            $apart[] = $q['diagnosticstext'];
        }
        $q['aparttext'] = implode(' · ', $apart);
        // An upper bound is no total to measure against (#180 AK05, re-audit 05.12.2026): no percentage and no bar from
        // it — the sittings carry the bar, the bound is said in words ("of at most").
        $bound = ($q['kind'] ?? '') === question_progress::BOUND;
        $q['hasexpected'] = $q['expected'] !== null && !$bound;
        $q['percent'] = $bound ? 0 : ($q['percent'] ?? 0);

        return $q;
    }

    /**
     * A whole-number percentage that never reads as finished before it is.
     *
     * @param int $done How many.
     * @param int $total Out of how many.
     * @return int
     */
    protected static function percent(int $done, int $total): int {
        if ($total <= 0) {
            return 0;
        }

        $percent = (int) floor(($done / $total) * 100);

        // 99 until it really is 100: rounding 249 of 250 up to 100% tells
        // somebody the run is over while a sitting is still playing.
        return $done < $total ? min(99, $percent) : 100;
    }

    /**
     * The snapshot of an experiment without any run row yet: its plan, nothing played (#186 AK05, re-audit 08.12.2026).
     * Every planned cell is planned and not created — the line creates them at the experiment's turn —, so the
     * denominator is the plan's sittings, as reproducibility and the experiment's state count them; 0/0 only without
     * a valid plan, and never a success.
     *
     * @param int $experimentid The experiment.
     * @return array<mixed>
     */
    protected static function empty_snapshot(int $experimentid): array {
        $absent = $experimentid > 0 ? (experiment_service::absent([$experimentid])[$experimentid] ?? null) : null;
        $planned = (int) ($absent['sittings'] ?? 0);
        $plannedruns = (int) ($absent['runs'] ?? 0);
        $cells = $plannedruns > 0
            ? array_values(array_unique(array_column(experiment_service::planned_without_rows($experimentid, []), 'cellkey')))
            : [];

        return [
            'experimentid' => $experimentid,
            'state'        => self::DRAFT,
            'label'        => get_string('progress:statedraft', 'local_catquizlab'),
            'reason'       => $plannedruns > 0 ? get_string('progress:reasonplanned', 'local_catquizlab', (object) [
                'count' => $plannedruns, 'cells' => implode(', ', $cells), 'sittings' => $planned]) : '',
            'done'         => 0,
            'total'        => $planned,
            'percent'      => 0,
            'sittingstext' => get_string('progress:sittingsvalue', 'local_catquizlab', (object) ['done' => 0,
                'total' => $planned]),
            'questions'    => self::question_text(question_progress::total([])),
            'runs'         => [],
            'plannedruns'  => $plannedruns,
            'hasruns'      => false,
            'now'          => [
                'workers'   => 0,
                'starting'  => 0,
                'inflight'  => 0,
                'queued'    => 0,
                'collected' => 0,
                'failed'    => 0,
                'heldsittings' => 0,
                'cancelled' => 0,
                'notsampled' => 0,
                'absent'    => $planned,
                'absentruns' => $plannedruns,
            ],
            'time'         => eta::estimate(0, []),
        ];
    }

    /**
     * Forget what this request has read (tests, and long-running processes between their rounds).
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$admissionmemo = [];
        experiment_service::reset_caches();
    }

    /**
     * The server's admission as the page shows it (re-audit 03.12.2026 §3.6, #184 AK05): the limit in force and what
     * set it, the last planned start, the oldest heartbeat's age and the last claim the server handed out — the same
     * states the claim decides by (worker_capacity::admission()), read once, no query per worker.
     *
     * @param mixed[] $workers worker_registry::summary().
     * @return string
     */
    public static function admission_text(array $workers): string {
        global $DB;

        // One reading per request: the overview builds a snapshot per experiment, and the admission is the
        // installation's, not an experiment's — the same text, not the same queries again (#181 AK08). A request is
        // short; reset_caches() starts again.
        $memo = json_encode([$workers['lastplanned'] ?? 0, $workers['live'] ?? 0, $workers['heartbeatage'] ?? 0,
            current_language()]);
        if (isset(self::$admissionmemo[$memo])) {
            return self::$admissionmemo[$memo];
        }
        $component = 'local_catquizlab';
        $effective = worker_capacity::effective();
        $by = $effective['by'] === 'cap' ? get_string('capacity:bysafetycap', $component)
            : ($effective['by'] === 'loadguard' ? get_string('capacity:byloadguard', $component)
            : get_string('capacity:byconfigured', $component));
        // The last claim of the last day, by the index of the load guard's window (timecreated, outcome).
        $since = time() - DAYSECS;
        $lastclaim = (int) $DB->get_field_sql(
            'SELECT MAX(timecreated) FROM {local_catquizlab_attemptlog} WHERE timecreated >= :since AND outcome = :started',
            ['since' => $since, 'started' => attempt_history::STARTED]
        );
        $time = static fn(int $t): string => userdate($t, get_string('strftimedatetimeshort', 'langconfig'));

        self::$admissionmemo = [];

        return self::$admissionmemo[$memo] = get_string('progress:workeradmission', $component, (object) [
            'limit' => (int) $effective['limit'], 'by' => $by,
            'lastplanned' => (int) ($workers['lastplanned'] ?? 0) > 0 ? $time((int) $workers['lastplanned'])
                : get_string('progress:none', $component),
            'heartbeat' => (int) ($workers['live'] ?? 0) > 0 ? (int) ($workers['heartbeatage'] ?? 0) : '–',
            'lastclaim' => $lastclaim > 0 ? $time($lastclaim) : get_string('progress:noclaimday', $component),
        ]);
    }
}
