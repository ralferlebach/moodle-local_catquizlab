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
 * Progress of all experiments at once: the whole population, each experiment, each run (#158).
 *
 * "All experiments" showed the last 25 unfinished runs and nothing else: no total, no experiment, nothing finished.
 * This builds every experiment's snapshot exactly as its own page does (live_progress::build), from one reading of
 * every run and one forecast, and adds them up with exact denominators — never an average of percentages.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class progress_overview {
    /** @var int Experiments shown per page; the totals cover all of them. */
    public const PERPAGE = 20;

    /**
     * Every experiment's progress, the totals, and when everything open will be done.
     *
     * @param int $page The page of experiment sections, from 0.
     * @param int $perpage Sections per page.
     * @param int|null $now The clock; null for the real one.
     * @return array<mixed> totals, time, experiments (this page's, A–Z), counts by state, pages.
     */
    public static function build(int $page = 0, int $perpage = self::PERPAGE, ?int $now = null): array {
        global $DB;

        $component = 'local_catquizlab';
        $now = $now ?? time();
        // Every experiment not being deleted, A–Z as the library lists them (#153), case and accents folded.
        $experiments = experiment_order::sort($DB->get_records_select(
            'local_catquizlab_experiment',
            'timedeleting IS NULL OR timedeleting = 0'
        ));
        // The page is cut before anything is read for it (#199 AK02): the totals take the few figures they add up of every
        // experiment, the cards everything of the experiments on this page and of no other.
        $shown = array_slice($experiments, $page * $perpage, $perpage, true);
        [$figures, $forecast, $snapshots] = self::read($experiments, $now, array_map('intval', array_keys($shown)));
        $queue = self::queue_positions();
        $paged = [];
        foreach ($shown as $id => $experiment) {
            $snapshot = $snapshots[(int) $id];
            // Unescaped: the template escapes it, once (#152).
            $snapshot['name'] = format_string((string) $experiment->name, true, ['escape' => false]);
            $snapshot['url'] = (new \moodle_url('/local/catquizlab/runs.php', ['experimentid' => (int) $id]))->out(false);
            $snapshot['queueposition'] = $queue[(int) $id] ?? null;
            $snapshot['open'] = !in_array($snapshot['state'], [live_progress::FINISHED, live_progress::DRAFT], true);
            $snapshot['runcount'] = count($snapshot['runs']);
            $paged[] = $snapshot;
        }

        $totals = self::totals($figures);

        return [
            'totals' => $totals,
            'time' => self::time($figures, $forecast, $queue, $now),
            'experiments' => $paged,
            'hasexperiments' => $paged !== [],
            'page' => $page,
            'perpage' => $perpage,
            'pages' => (int) max(1, ceil(count($experiments) / max(1, $perpage))),
            'pager' => self::pager($page, (int) ceil(count($experiments) / max(1, $perpage))),
            'computed' => $now,
            'computedtext' => userdate($now, get_string('strftimetime', 'langconfig')),
            'sittingstext' => get_string(
                'progress:sittingsvalue',
                $component,
                (object) ['done' => $totals['done'], 'total' => $totals['total']]
            ),
        ];
    }

    /**
     * What the totals need of every experiment, the forecast, and the whole snapshot of the experiments shown: of those
     * that have ended from what was stored, of the others from one reading of their runs (#199 AK02/AK04: opening the page
     * used to read and add up every sitting of every experiment there ever was, and then the whole snapshot of each).
     *
     * An experiment still open is read whether it is shown or not: when everything will be done depends on it.
     *
     * @param \stdClass[] $experiments The experiments' records, by id.
     * @param int $now The clock.
     * @param int[] $shown The experiments shown.
     * @return array{0: array<int, array<mixed>>, 1: array<mixed>, 2: array<int, array<mixed>>} Figures by experiment, in the
     *     order given (figures_of()); the forecast; the snapshots shown.
     */
    protected static function read(array $experiments, int $now, array $shown): array {
        global $DB;

        $runids = [];
        if ($experiments !== []) {
            $rows = $DB->get_records_list(
                'local_catquizlab_run',
                'experimentid',
                array_keys($experiments),
                'id ASC',
                'id, experimentid'
            );
            foreach ($rows as $row) {
                $runids[(int) $row->experimentid][] = (int) $row->id;
            }
        }
        $tokens = result_snapshots::experiment_tokens($runids, $experiments);
        $stored = self::usable(result_snapshots::of_experiments('progressfigures', $tokens), $now);
        $onpage = array_intersect_key($stored, array_flip($shown));
        $whole = result_snapshots::of_experiments('progress', array_intersect_key($tokens, $onpage));
        // One whose card is not there is read like an open one, card and figures from the same reading.
        $stored = array_diff_key($stored, array_diff_key($onpage, $whole));
        $read = array_diff_key($experiments, $stored);
        $byexperiment = [];
        $wanted = array_merge([], ...array_values(array_intersect_key($runids, $read)));
        foreach ($wanted === [] ? [] : $DB->get_records_list('local_catquizlab_run', 'id', $wanted, 'id ASC') as $run) {
            $byexperiment[(int) $run->experimentid][(int) $run->id] = $run;
        }
        $runs = run_figures::read($wanted, $now);
        $forecast = eta::forecast($wanted, $now, $runs);
        // The planned runs whose rows are missing, for all at once (each snapshot asks for its own; #186 AK01).
        experiment_service::missing_sittings(array_map('intval', array_keys($read)));

        $figures = [];
        $snapshots = [];
        foreach (array_map('intval', array_keys($experiments)) as $id) {
            if (isset($stored[$id])) {
                $figures[$id] = $stored[$id];
                if (isset($whole[$id])) {
                    // The site's workers and capacity are of now, not of the experiment that ended.
                    $snapshots[$id] = self::said_at($whole[$id], $now, $forecast['capacity'] ?? null);
                }
                continue;
            }
            $snapshot = live_progress::build($id, $byexperiment[$id] ?? [], $runs, $forecast, $now);
            $figures[$id] = self::figures_of($snapshot, $forecast);
            if (in_array($id, $shown, true)) {
                $snapshots[$id] = $snapshot;
            }
        }

        return [$figures, $forecast, $snapshots];
    }

    /**
     * What the totals and the time of everything open take from one experiment: a few figures, none of its runs.
     *
     * @param mixed[] $snapshot live_progress::build().
     * @param mixed[] $forecast The forecast it was built from.
     * @return array<mixed>
     */
    protected static function figures_of(array $snapshot, array $forecast): array {
        $time = $snapshot['time'];
        $runids = array_flip(array_map('intval', array_column($snapshot['runs'], 'runid')));

        return [
            'state' => $snapshot['state'], 'done' => (int) $snapshot['done'], 'total' => (int) $snapshot['total'],
            'failed' => (int) $snapshot['now']['failed'], 'inflight' => (int) $snapshot['now']['inflight'],
            'runs' => count($runids),
            // Summed over its runs, the least certain kind wins; summed again over the experiments, it is the same.
            'questions' => $runids === [] ? null
                : question_progress::total(array_intersect_key($forecast['questions'], $runids)),
            'time' => ['started' => $time['started'] ?? null, 'reliability' => $time['reliability'],
                'finish' => $time['finish'] ?? null, 'margin' => $time['margin'] ?? null, 'reason' => $time['reason'] ?? '',
                'own' => ['workseconds' => $time['own']['workseconds'] ?? null]],
        ];
    }

    /**
     * The stored snapshot of one experiment, with the site's workers of now, or null where there is none to use.
     *
     * @param int $experimentid The experiment.
     * @param int[] $runids Its runs.
     * @param int $now The clock.
     * @return array<mixed>|null
     */
    public static function stored(int $experimentid, array $runids, int $now): ?array {
        global $DB;

        $tokens = result_snapshots::experiment_tokens(
            [$experimentid => $runids],
            $DB->get_records('local_catquizlab_experiment', ['id' => $experimentid])
        );
        $snapshot = self::usable(result_snapshots::of_experiments('progress', $tokens), $now)[$experimentid] ?? null;
        if ($snapshot === null) {
            return null;
        }
        $snapshot['now'] = live_progress::workers_now(worker_registry::summary()) + $snapshot['now'];

        return self::said_at($snapshot, $now);
    }

    /**
     * A stored snapshot as this request says it: its record unchanged, every time as text formed now.
     *
     * @param mixed[] $snapshot The stored snapshot.
     * @param int $now The clock of this request.
     * @param mixed[]|null $capacity The site's capacity now, where the caller has it.
     * @return array<mixed>
     */
    protected static function said_at(array $snapshot, int $now, ?array $capacity = null): array {
        $snapshot['time'] = eta::said_at($snapshot['time'], $now, $capacity);

        return live_progress::with_run_times($snapshot);
    }

    /**
     * Of stored snapshots those that may stand for the experiment: not one that ended just now, which still is part of
     * what the site's capacity is measured on (eta::capacity(), over its window) and is read as the playing ones are until
     * the window has passed over it.
     *
     * @param mixed[] $stored result_snapshots::of_experiments().
     * @param int $now The clock.
     * @return array<int, mixed>
     */
    protected static function usable(array $stored, int $now): array {
        return array_filter($stored, static function (mixed $s) use ($now): bool {
            $finish = (int) ($s['time']['finish'] ?? 0);

            return $finish > 0 && $finish < $now - 2 * run_figures::WINDOW;
        });
    }

    /**
     * Store the progress of an experiment that has ended (background build only).
     *
     * @param int $experimentid The experiment.
     * @return void
     */
    public static function store(int $experimentid): void {
        global $DB;

        $now = static fn(): array => [
            $DB->get_records('local_catquizlab_experiment', ['id' => $experimentid]),
            array_map('intval', $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$experimentid])),
        ];
        $token = static function () use ($now, $experimentid): ?string {
            [$experiments, $runids] = $now();
            result_snapshots::forget_states();

            return result_snapshots::experiment_tokens([$experimentid => $runids], $experiments)[$experimentid] ?? null;
        };
        $figures = [];
        result_snapshots::store_experiment(
            'progress',
            $experimentid,
            $token,
            static function () use ($now, $experimentid, &$figures): array {
                [$all, , $snapshots] = self::read($now()[0], time(), [$experimentid]);
                $figures = $all[$experimentid];
                $snapshot = $snapshots[$experimentid];
                unset($snapshot['now']['workers'], $snapshot['now']['starting'], $snapshot['now']['workerstates']);

                return $snapshot;
            }
        );
        // Apart from the card: the page of all experiments adds these up and opens no card it does not show (#199 AK02).
        result_snapshots::store_experiment(
            'progressfigures',
            $experimentid,
            $token,
            static fn(): array => $figures !== [] ? $figures : self::read($now()[0], time(), [])[0][$experimentid]
        );
    }

    /**
     * The runs of one experiment as its card shows them, for a card opened after the page was drawn (#199 AK03).
     *
     * @param int $experimentid The experiment.
     * @return array<mixed> What progress_runs.mustache takes.
     */
    public static function runs_of(int $experimentid): array {
        global $DB;

        $experiments = $DB->get_records('local_catquizlab_experiment', ['id' => $experimentid]);

        return $experiments === [] ? ['hasruns' => false, 'runs' => []]
            : self::read($experiments, time(), [$experimentid])[2][$experimentid];
    }

    /**
     * The whole population added up: experiments and runs by state, sittings and questions with exact denominators.
     *
     * @param mixed[][] $figures Every experiment's figures (figures_of()).
     * @return array<mixed>
     */
    protected static function totals(array $figures): array {
        $component = 'local_catquizlab';
        $states = [];
        $out = ['experiments' => count($figures), 'runs' => 0, 'done' => 0, 'total' => 0, 'failed' => 0,
            'inflight' => 0, 'notstarted' => 0];
        foreach ($figures as $s) {
            $states[$s['state']] = ($states[$s['state']] ?? 0) + 1;
            $out['runs'] += (int) $s['runs'];
            $out['done'] += (int) $s['done'];
            $out['total'] += (int) $s['total'];
            $out['failed'] += (int) $s['failed'];
            $out['inflight'] += (int) $s['inflight'];
            if ($s['state'] === live_progress::DRAFT || ($s['time']['started'] ?? null) === null) {
                $out['notstarted']++;
            }
        }
        // Questions summed over every run of every experiment, the least certain kind wins (#158 AK2).
        $questions = question_progress::total(array_filter(array_column($figures, 'questions')));
        $a = (object) ['done' => $questions['done'], 'expected' => $questions['expected'] ?? '–',
            'percent' => $questions['percent'] ?? '–'];
        $questions['text'] = $questions['expected'] === null
            ? get_string('questions:doneunknown', $component, $a)
            : get_string('questions:done' . $questions['kind'], $component, $a);
        $questions['kindlabel'] = get_string('questions:kind' . $questions['kind'], $component);
        $questions['percent'] = $questions['percent'] ?? 0;

        $out['percent'] = $out['total'] > 0
            ? ($out['done'] < $out['total'] ? min(99, (int) floor(100 * $out['done'] / $out['total'])) : 100) : 0;
        $out['questions'] = $questions;
        $out['states'] = [];
        foreach (
            [live_progress::RUNNING, live_progress::STARTING, live_progress::WAITING, live_progress::PAUSED,
                live_progress::BLOCKED, live_progress::AGGREGATING, live_progress::STOPPED, live_progress::INCOMPLETE,
                live_progress::FINISHED_INCOMPLETE, live_progress::FINISHED, live_progress::DRAFT] as $state
        ) {
            $out['states'][] = ['state' => $state, 'count' => ($states[$state] ?? 0),
                'label' => get_string('progress:state' . $state, $component)];
        }
        $out['text'] = get_string('overview:population', $component, (object) [
            'experiments' => $out['experiments'], 'runs' => $out['runs'], 'done' => $out['done'], 'total' => $out['total'],
            'notstarted' => $out['notstarted'],
        ]);

        return $out;
    }

    /**
     * When everything open will be done: the open experiments' forecasts, then those waiting in the execution queue
     * one after the other (#158 AK3). Without a basis for any of them, no time, and what is known as a lower bound.
     *
     * @param mixed[][] $figures Every experiment's figures (figures_of()).
     * @param mixed[] $forecast The forecast.
     * @param int[] $queue Experiments waiting in the execution queue, by position.
     * @param int $now The clock.
     * @return array<mixed> reliability, remaining, finish, lowerbound, reason, text.
     */
    protected static function time(array $figures, array $forecast, array $queue, int $now): array {
        $component = 'local_catquizlab';
        $out = ['reliability' => eta::FINAL, 'remaining' => 0, 'finish' => null, 'lowerbound' => null, 'reason' => '',
            'margin' => null];
        $latest = $now;
        $lastend = 0;
        $open = 0;
        $missing = '';
        $provisional = false;
        foreach ($figures as $id => $s) {
            $time = $s['time'];
            if ($time['reliability'] === eta::FINAL) {
                $lastend = max($lastend, (int) $time['finish']);
                continue;
            }
            if ($time['reliability'] === eta::STOPPED) {
                // Stopped (#166): nothing of it is played until it is resumed, and it has no end.
                continue;
            }
            if ($time['reliability'] === eta::NONE || isset($queue[$id])) {
                // Planned and never started, or waiting in line — never started or resumed after it played before
                // (re-audit 03.12.2026 §3.11, #181 AK11: the forecast follows the order of the line): counted below,
                // or not at all.
                continue;
            }
            $open++;
            if (in_array($time['reliability'], [eta::ESTIMATE, eta::PROVISIONAL], true)) {
                $provisional = $provisional || $time['reliability'] === eta::PROVISIONAL;
                if ((int) $time['finish'] > $latest) {
                    $latest = (int) $time['finish'];
                    $out['margin'] = $time['margin'];
                }
            } else if ($missing === '') {
                $missing = $time['reason'] !== '' ? $time['reason'] : 'eta:whysample';
                $out['reliability'] = $time['reliability'];
            }
        }
        // The line of experiments waiting their turn: one after the other, each when the one before it is done.
        $slots = (float) $forecast['capacity']['slots'];
        asort($queue);
        foreach (array_keys($queue) as $id) {
            $ended = [eta::NONE, eta::FINAL, eta::STOPPED];
            if (!isset($figures[$id]) || in_array($figures[$id]['time']['reliability'], $ended, true)) {
                continue;
            }
            $open++;
            $work = $figures[$id]['time']['own']['workseconds'] ?? null;
            if ($work === null || $slots <= 0) {
                $missing = $missing !== '' ? $missing : 'eta:whyqueuedunknown';
                $out['reliability'] = $out['reliability'] === eta::UNRELIABLE ? eta::UNRELIABLE : eta::CALCULATING;
                continue;
            }
            $latest += (int) ceil($work / $slots);
            $provisional = true;
        }

        if ($open === 0) {
            $out['finish'] = $lastend > 0 ? $lastend : null;
            $out['reliability'] = $figures === [] ? eta::NONE : eta::FINAL;
        } else if ($missing !== '') {
            $out['remaining'] = null;
            $out['reason'] = get_string($missing, $component);
            // What is known: at least until the open experiments with a forecast are done.
            $out['lowerbound'] = $latest > $now ? $latest : null;
        } else {
            $out['reliability'] = $provisional ? eta::PROVISIONAL : eta::ESTIMATE;
            $out['remaining'] = $latest - $now;
            $out['finish'] = $latest;
        }

        $na = get_string('eta:na', $component);
        $out['text'] = [
            'status' => get_string('eta:' . $out['reliability'], $component),
            'reason' => $out['reason'],
            'remaining' => $out['remaining'] !== null && $out['reliability'] !== eta::FINAL
                ? get_string('eta:approx', $component, eta::span((int) $out['remaining']))
                : ($out['reliability'] === eta::FINAL ? get_string('eta:nothingleft', $component)
                    : ($out['lowerbound'] !== null
                        ? get_string('overview:atleast', $component, eta::when($out['lowerbound'])) : $na)),
            'finish' => $out['finish'] !== null ? ($out['reliability'] === eta::FINAL
                ? get_string('eta:finishedat', $component, eta::when($out['finish']))
                : get_string('eta:approx', $component, eta::when($out['finish']))) : $na,
        ];

        return $out;
    }

    /**
     * Links to the pages of experiment sections, or null for one page.
     *
     * @param int $page The current page.
     * @param int $pages How many.
     * @return array<mixed>|null
     */
    protected static function pager(int $page, int $pages): ?array {
        if ($pages <= 1) {
            return null;
        }
        $links = [];
        for ($i = 0; $i < $pages; $i++) {
            $links[] = ['label' => $i + 1, 'current' => $i === $page,
                'url' => (new \moodle_url('/local/catquizlab/runs.php', ['xpage' => $i]))->out(false)];
        }

        return ['links' => $links];
    }

    /**
     * Experiments waiting in the execution queue, by their position.
     *
     * @return array<int, int> Experiment id => position.
     */
    protected static function queue_positions(): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_catquizlab_execqueue')) {
            return [];
        }

        return array_map('intval', $DB->get_records_menu(
            'local_catquizlab_execqueue',
            ['state' => execution_queue::WAITING],
            'position ASC',
            'experimentid, position'
        ));
    }
}
