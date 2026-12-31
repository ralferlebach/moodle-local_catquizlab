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
 * What is at work now: the experiment in view and, apart from it, the installation's own work (#220).
 *
 * A row per process, each with the same fields and each saying what it is about. Read with a fixed number of queries,
 * whatever the number of runs, and shown with an upper bound of rows: what does not fit is counted. Nothing is worked out
 * from raw data here; the figures of the experiment are those of its snapshot (experiment_status).
 *
 * Times are clock times, not "3 seconds ago": a row that has not changed is the same text, and is not sent again.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class live_overview {
    /** @var int The most rows shown for the installation's work. */
    public const MOST = 12;

    /** @var int Seconds without a sign after which a process at work is said to be silent. */
    public const SILENT = 300;

    /** @var string[] The states, in the order the rows are shown. */
    public const STATES = [
        'error', 'silent', 'stopping', 'evaluating', 'running', 'setup', 'accepted', 'waiting', 'paused', 'done',
    ];

    /** @var array<string, string> The state of an experiment by its phase (experiment_status::PHASES). */
    protected const PHASE_STATES = ['planned' => 'waiting', 'created' => 'waiting', 'preparing' => 'setup', 'ready' => 'waiting',
        'queued' => 'accepted', 'starting' => 'setup', 'collecting' => 'running', 'waiting' => 'waiting', 'paused' => 'paused',
        'blocked' => 'error', 'stopped' => 'paused', 'aggregating' => 'evaluating', 'incomplete' => 'error',
        'completefailures' => 'done', 'complete' => 'done'];

    /** @var array<string, string> How a state is painted: the word is always there as well. */
    protected const BADGES = ['error' => 'bg-danger text-white', 'silent' => 'bg-warning text-dark',
        'stopping' => 'bg-warning text-dark', 'evaluating' => 'bg-info text-white', 'running' => 'bg-info text-white',
        'setup' => 'bg-info text-white', 'accepted' => 'bg-light text-dark border', 'waiting' => 'bg-light text-dark border',
        'paused' => 'bg-light text-dark border', 'done' => 'bg-success text-white'];

    /** @var string[] Tasks whose work has a row of its own already: a share, a chain or the experiment's phase. */
    protected const SHOWN = ['orchestrate_run', 'work_packet', 'aggregate_results', 'build_research_package', 'schedule_attempts',
        'build_snapshots', 'export_run', 'hub_compute', 'dispatch_worker', 'kick_pipeline'];

    /**
     * The overview, for the page and for the poll.
     *
     * @param int $experimentid The experiment in view, or 0.
     * @param mixed[]|null $status Its snapshot (experiment_status::snapshot()); null: not worked out for this answer, the
     *     page keeps its row.
     * @param string $known The revision the page has: the same one is answered without rows.
     * @return array{revision: string, unchanged: bool, keep: bool, summary: string, asof: string, rows: mixed[][],
     *     more: string}
     */
    public static function build(int $experimentid, ?array $status, string $known = ''): array {
        // Read once for the rows and the line above them.
        $shares = work_budget::view();
        $rows = self::site($experimentid, $shares);
        $more = max(0, count($rows) - self::MOST);
        $rows = array_slice($rows, 0, self::MOST);
        if ($status !== null) {
            array_unshift($rows, self::experiment($status));
        }
        $summary = self::summary($shares);
        $revision = substr(hash('sha256', (string) json_encode([$rows, $more, $summary, current_language()])), 0, 20);
        $base = ['revision' => $revision, 'unchanged' => $known !== '' && hash_equals($revision, $known),
            'keep' => $experimentid > 0 && $status === null, 'summary' => $summary,
            'more' => $more > 0 ? get_string('live:more', 'local_catquizlab', $more) : ''];

        // Outside the revision: when this was read changes with every answer.
        $base['asof'] = get_string('live:asof', 'local_catquizlab', self::clock(time()));

        return $base + ['rows' => $base['unchanged'] ? [] : $rows];
    }

    /**
     * The overview as the page shows it first.
     *
     * @param int $experimentid The experiment in view, or 0.
     * @param mixed[]|null $status Its snapshot.
     * @return string
     */
    public static function render(int $experimentid, ?array $status): string {
        global $OUTPUT;

        $view = self::build($experimentid, $status);
        $view['hasrows'] = $view['rows'] !== [];
        $view['rows'] = array_map(static fn(array $row): array => $row + self::form($experimentid), $view['rows']);

        return (string) $OUTPUT->render_from_template('local_catquizlab/liveoverview', $view);
    }

    /**
     * The overview as the poll sends it: the rendered items, and nothing where the page has them.
     *
     * @param int $experimentid The experiment in view, or 0.
     * @param mixed[]|null $status Its snapshot, or null where it was not worked out.
     * @param string $known The revision the page has.
     * @return array<string, mixed>
     */
    public static function payload(int $experimentid, ?array $status, string $known): array {
        global $OUTPUT;

        $view = self::build($experimentid, $status, $known);
        $form = self::form($experimentid);
        $view['rows'] = array_map(static fn(array $row): array => ['key' => $row['key'], 'state' => $row['state'],
            'html' => $OUTPUT->render_from_template('local_catquizlab/liveprocess', $row + $form)], $view['rows']);

        return $view;
    }

    /**
     * What the button of a row posts.
     *
     * @param int $experimentid The experiment in view, or 0.
     * @return array<string, mixed>
     */
    protected static function form(int $experimentid): array {
        return ['gourl' => (new \moodle_url('/local/catquizlab/runs.php'))->out(false), 'sesskey' => sesskey(),
            'experimentid' => $experimentid];
    }

    /**
     * What is in use of what there is: workers, and shares of the background.
     *
     * @param mixed[] $shares work_budget::view().
     * @return string
     */
    protected static function summary(array $shares): string {
        $workers = worker_registry::summary();

        return get_string('live:summary', 'local_catquizlab', (object) [
            'workers' => (int) $workers['live'], 'workerlimit' => (int) worker_capacity::effective()['limit'],
            'held' => count($shares['held']), 'shares' => (int) $shares['limits']['total'], 'waiting' => $shares['waitingtotal'],
        ]) . ($shares['limits']['by'] === 'loadguard' || $shares['limits']['by'] === 'dbconnections'
            ? ' ' . get_string('live:limited_' . $shares['limits']['by'], 'local_catquizlab') : '');
    }

    /**
     * The experiment in view.
     *
     * @param mixed[] $status Its snapshot.
     * @return array<string, mixed>
     */
    protected static function experiment(array $status): array {
        $progress = $status['progress'];
        $now = $progress['now'];
        $kinds = ['regular' => 0, 'technical' => 0, 'incompleteends' => 0, 'unclassified' => 0];
        foreach (array_keys($kinds) as $kind) {
            $kinds[$kind] = (int) ($progress['ends'][$kind] ?? 0);
        }
        $parts = [];
        foreach (
            ['regular' => $kinds['regular'], 'technical' => $kinds['technical'], 'incomplete' => $kinds['incompleteends'],
            'unclassified' => $kinds['unclassified'], 'held' => (int) ($now['heldsittings'] ?? 0),
            'failed' => (int) $now['failed'], 'cancelled' => (int) ($now['cancelled'] ?? 0)] as $kind => $count
        ) {
            // These three are always said, a zero included: "none failed" is the answer to a question.
            if ($count > 0 || in_array($kind, ['regular', 'technical', 'failed'], true)) {
                $parts[] = get_string('live:sittings_' . $kind, 'local_catquizlab', number_format($count, 0, '', ' '));
            }
        }
        $time = $progress['time'] ?? [];
        $finish = (string) ($time['text']['finish'] ?? '');
        $why = (string) ($time['text']['reason'] ?? '');

        return self::row([
            'key' => 'experiment', 'scope' => 'experiment', 'object' => $status['name'], 'phase' => $status['label'],
            'state' => self::PHASE_STATES[$status['phase']] ?? 'waiting',
            'done' => (int) $status['done'], 'total' => (int) $status['total'] > 0 ? (int) $status['total'] : null,
            'unit' => 'sittings', 'detail' => implode(' · ', $parts),
            'reason' => $status['reason'], 'resources' => (int) $now['workers'] > 0 || (int) $now['inflight'] > 0
                ? get_string('live:playing', 'local_catquizlab', (int) $now['inflight']) : '',
            'last' => (int) ($progress['lastend'] ?? 0),
            'next' => $why === '' && $finish !== '' ? get_string('live:finish', 'local_catquizlab', $finish)
                : ($why !== '' ? get_string('live:nofinish', 'local_catquizlab', $why) : ''),
        ]);
    }

    /**
     * What the installation is doing, whatever is in view: mass work, setups, rebuilt courses, experiments in the line.
     *
     * @param int $experimentid The experiment in view, or 0: what is done for it is marked so.
     * @param mixed[] $shares work_budget::view().
     * @return array<int, array<string, mixed>>
     */
    protected static function site(int $experimentid, array $shares): array {
        $rows = [...self::control(), ...self::chains(), ...self::shares($shares), ...self::courses(), ...self::tasks(),
            ...self::line($experimentid)];
        // Which run and experiment each is about: one query for all of them.
        $runs = self::runs(array_filter([...array_column($rows, 'runid'), ...array_column($rows, 'firstrun')]));
        $names = self::experiments(array_filter(array_column($rows, 'experimentid')));
        foreach ($rows as $i => $row) {
            $run = $runs[(int) ($row['runid'] ?? 0)] ?? null;
            $of = $run !== null ? (int) $run->experimentid : (int) ($row['experimentid'] ?? 0);
            if ($run !== null) {
                $row['object'] = get_string('live:run', 'local_catquizlab', (object) ['run' => $run->id,
                    'experiment' => format_string($run->name, true, ['escape' => false])]);
            }
            // Never by its key: the experiment by its name, several runs by their experiment.
            $first = $runs[(int) ($row['firstrun'] ?? 0)] ?? null;
            if ($run === null && isset($row['runs'])) {
                $of = $first !== null ? (int) $first->experimentid : 0;
                $row['object'] = $first === null ? get_string('live:runsgone', 'local_catquizlab', $row['runs'])
                    : get_string('live:runs', 'local_catquizlab', (object) ['n' => $row['runs'],
                        'experiment' => format_string($first->name, true, ['escape' => false])]);
            } else if ($run === null && $of > 0) {
                $row['object'] = isset($names[$of]) ? format_string($names[$of], true, ['escape' => false])
                    : get_string('live:experimentgone', 'local_catquizlab', $of);
            }
            $row['scope'] = $of === 0 ? 'site' : ($of === $experimentid ? 'experiment' : 'other');
            $rows[$i] = self::row($row);
        }
        $order = array_flip(self::STATES);
        usort($rows, static fn(array $a, array $b): int => [$order[$a['state']], $a['key']] <=> [$order[$b['state']], $b['key']]);

        return $rows;
    }

    /**
     * The global stop or pause, and the minute task when it does not come.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function control(): array {
        $rows = [];
        if (global_control::mode() !== global_control::RUNNING) {
            $o = global_control::overview();
            $moving = in_array($o['phase'], [global_control::STOPPING, global_control::PAUSING, global_control::RESUMING], true);
            $rows[] = ['key' => 'control', 'object' => get_string('live:all', 'local_catquizlab'),
                'phase' => get_string('global:phase_' . $o['phase'], 'local_catquizlab'),
                'state' => $moving ? 'stopping' : 'paused', 'done' => null, 'total' => null,
                'detail' => get_string('live:playing', 'local_catquizlab', (int) $o['playing']),
                'reason' => get_string('global:help_' . $o['phase'], 'local_catquizlab')];
        }
        $cron = task_overview::cron_state();
        if (!$cron['ok']) {
            $rows[] = ['key' => 'cron', 'object' => get_string('live:all', 'local_catquizlab'),
                'phase' => get_string('live:phase_cron', 'local_catquizlab'), 'state' => 'error',
                'reason' => $cron['detail'], 'next' => get_string('live:next_cron', 'local_catquizlab')];
        }

        return $rows;
    }

    /**
     * Mass work in packets (mass_chain).
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function chains(): array {
        $rows = [];
        foreach (mass_chain::view(self::MOST + 1) as $chain) {
            $failed = $chain['state'] === mass_chain::FAILED;
            $silent = !$failed && $chain['last'] < time() - self::SILENT;
            $rows[] = ['key' => 'chain' . $chain['id'], 'runid' => $chain['runid'],
                'experimentid' => str_starts_with($chain['object'], 'experiment:') ? (int) substr($chain['object'], 11) : 0,
                'object' => $chain['object'], 'firstrun' => $chain['runid'] > 0 ? 0 : (int) ($chain['runids'][0] ?? 0),
                'runs' => str_starts_with($chain['object'], 'runs:') ? count($chain['runids']) : null,
                'phase' => get_string('live:phase_' . $chain['phase'], 'local_catquizlab'),
                'state' => $failed ? 'error' : ($silent ? 'silent' : ($chain['tries'] > 0 ? 'waiting' : 'running')),
                'done' => $chain['done'], 'total' => $chain['total'], 'unit' => $chain['unit'], 'packet' => $chain['packet'] + 1,
                'reason' => $chain['error'], 'last' => $chain['last'],
                'next' => $failed ? get_string('live:next_goon', 'local_catquizlab')
                    : get_string($silent ? 'live:next_silent' : 'live:next_packet', 'local_catquizlab'),
                'goon' => $failed && has_capability('local/catquizlab:execute', \context_system::instance()) ? $chain['id'] : 0];
        }

        return $rows;
    }

    /**
     * Setups and mass work with a share of the capacity, and those that wait for one.
     *
     * @param mixed[] $view work_budget::view().
     * @return array<int, array<string, mixed>>
     */
    protected static function shares(array $view): array {
        global $DB;

        $setups = [];
        foreach (array_merge((array) $view['held'], (array) $view['waiting']) as $share) {
            if ($share['kind'] === work_budget::SETUP && $share['runid'] > 0) {
                $setups[] = $share['runid'];
            }
        }
        $people = [];
        $steps = [];
        if ($setups !== []) {
            [$insql, $params] = $DB->get_in_or_equal($setups);
            $people = $DB->get_records_sql("SELECT runid, COUNT(1) AS total,
                           SUM(CASE WHEN moodleuserid > 0 THEN 1 ELSE 0 END) AS done
                FROM {local_catquizlab_person} WHERE runid {$insql} GROUP BY runid", $params);
            $steps = $DB->get_records_sql("SELECT l.runid, l.stage, l.timecreated FROM {local_catquizlab_runlog} l
                  JOIN (SELECT MAX(id) AS id FROM {local_catquizlab_runlog} WHERE runid {$insql} GROUP BY runid) last
                    ON last.id = l.id", $params);
        }
        $rows = [];
        foreach (['held' => $view['held'], 'waiting' => $view['waiting']] as $state => $shares) {
            foreach ($shares as $share) {
                $setup = $share['kind'] === work_budget::SETUP;
                $name = strstr($share['object'] . ':', ':', true);
                $step = $steps[$share['runid']] ?? null;
                $last = max((int) $share['since'], (int) ($step->timecreated ?? 0));
                // The holder of a share is proven by its database connection, so a long silence is no failure here.
                $rows[] = ['key' => $share['kind'] . ':' . $share['object'], 'runid' => $share['runid'],
                    'object' => get_string('live:all', 'local_catquizlab'),
                    'phase' => $setup ? get_string('live:phase_setup', 'local_catquizlab') . ($state === 'held' && $step !== null
                        && (string) $step->stage !== '' ? ': ' . run_log::stage_label((string) $step->stage) : '')
                        : task_overview::short_name('\\' . $name),
                    'state' => $state === 'waiting' ? 'waiting' : ($setup ? 'setup' : 'evaluating'),
                    'done' => $setup && isset($people[$share['runid']]) ? (int) $people[$share['runid']]->done : null,
                    'total' => $setup && isset($people[$share['runid']]) ? (int) $people[$share['runid']]->total : null,
                    'unit' => $setup ? 'people' : '', 'last' => $state === 'held' ? $last : 0,
                    'resources' => $state === 'held' ? get_string('live:oneshare', 'local_catquizlab') : '',
                    'reason' => $state === 'waiting'
                        ? get_string('live:wait_' . ($share['reason'] ?: 'full'), 'local_catquizlab') : '',
                    'next' => $state === 'waiting'
                        ? get_string('live:next_check', 'local_catquizlab', self::clock($share['nextcheck']))
                        : ''];
            }
        }

        return $rows;
    }

    /**
     * Courses closed for a change (course_gate).
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function courses(): array {
        $rows = [];
        foreach (course_gate::closed() as $courseid => $gate) {
            $rows[] = ['key' => 'course' . $courseid, 'runid' => $gate['runid'],
                'object' => get_string('live:course', 'local_catquizlab', $courseid),
                'phase' => get_string('live:phase_course', 'local_catquizlab'),
                'state' => $gate['state'] === course_gate::CLOSING ? 'waiting' : 'setup',
                'done' => $gate['held'], 'total' => null, 'unit' => 'holding', 'last' => $gate['since'],
                'reason' => get_string('live:course_' . $gate['state'], 'local_catquizlab')];
        }

        return $rows;
    }

    /**
     * The plugin's other tasks, a row for each kind.
     *
     * @return array<int, array<string, mixed>>
     */
    protected static function tasks(): array {
        global $DB;

        $prefix = '\\local_catquizlab\\task\\';
        $tasks = $DB->get_records_sql(
            'SELECT classname, COUNT(1) AS n, COUNT(timestarted) AS running, MIN(timestarted) AS since, MAX(faildelay) AS faildelay,
                    MIN(nextruntime) AS nextrun
               FROM {task_adhoc} WHERE component = :component AND nextruntime < :parked GROUP BY classname',
            ['component' => 'local_catquizlab', 'parked' => global_control::PARKED]
        );
        $rows = [];
        foreach ($tasks as $task) {
            $name = str_replace($prefix, '', '\\' . ltrim((string) $task->classname, '\\'));
            if (in_array($name, self::SHOWN, true)) {
                continue;
            }
            $failing = (int) $task->faildelay > 0;
            $rows[] = ['key' => 'task:' . $name, 'object' => get_string('live:all', 'local_catquizlab'),
                'phase' => task_overview::short_name($prefix . $name),
                'state' => $failing ? 'error' : ((int) $task->running > 0 ? 'running' : 'waiting'),
                'detail' => get_string('live:tasks', 'local_catquizlab', (object) ['n' => (int) $task->n,
                    'running' => (int) $task->running]),
                'last' => (int) $task->since, 'reason' => $failing ? get_string('live:taskfailed', 'local_catquizlab') : '',
                'next' => (int) $task->running > 0 ? '' : get_string(
                    'live:next_check',
                    'local_catquizlab',
                    self::clock(max(time() - time() % MINSECS + MINSECS, (int) $task->nextrun))
                )];
        }

        return $rows;
    }

    /**
     * The other experiments in the line.
     *
     * @param int $experimentid The one in view, with its own row.
     * @return array<int, array<string, mixed>>
     */
    protected static function line(int $experimentid): array {
        global $DB;

        $line = $DB->get_records_sql(
            'SELECT q.id, q.experimentid, q.state, q.timecreated, e.name
               FROM {local_catquizlab_execqueue} q JOIN {local_catquizlab_experiment} e ON e.id = q.experimentid
              WHERE q.state IN (:waiting, :running) AND q.experimentid <> :own ORDER BY q.position, q.id',
            ['waiting' => execution_queue::WAITING, 'running' => execution_queue::RUNNING, 'own' => $experimentid],
            0,
            self::MOST + 1
        );
        if ($line === []) {
            return [];
        }
        // The runs done of each: from the runs, not from their sittings.
        [$insql, $params] = $DB->get_in_or_equal(array_column($line, 'experimentid'), SQL_PARAMS_NAMED);
        $done = $DB->get_records_sql("SELECT experimentid, COUNT(1) AS total,
                       SUM(CASE WHEN status = :finished THEN 1 ELSE 0 END) AS done
            FROM {local_catquizlab_run} WHERE experimentid {$insql} GROUP BY experimentid", $params
            + ['finished' => registry::STATUS_FINISHED]);
        $rows = [];
        foreach ($line as $entry) {
            $running = $entry->state === execution_queue::RUNNING;
            $counts = $done[$entry->experimentid] ?? null;
            $rows[] = ['key' => 'line' . $entry->experimentid, 'experimentid' => (int) $entry->experimentid,
                'object' => format_string($entry->name, true, ['escape' => false]),
                'phase' => get_string($running ? 'live:phase_line' : 'live:phase_queued', 'local_catquizlab'),
                'state' => $running ? 'running' : 'accepted', 'done' => $counts === null ? null : (int) $counts->done,
                'total' => $counts === null ? null : (int) $counts->total, 'unit' => 'runs',
                'reason' => $running ? '' : get_string('live:wait_line', 'local_catquizlab')];
        }

        return $rows;
    }

    /**
     * Experiments by name.
     *
     * @param int[] $ids Experiments.
     * @return array<int, string>
     */
    protected static function experiments(array $ids): array {
        global $DB;

        if ($ids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_unique($ids));

        return $DB->get_records_select_menu('local_catquizlab_experiment', "id {$insql}", $params, '', 'id, name');
    }

    /**
     * The runs rows are about, with their experiment's name.
     *
     * @param int[] $runids The runs.
     * @return \stdClass[]
     */
    protected static function runs(array $runids): array {
        global $DB;

        if ($runids === []) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_unique($runids));

        return $DB->get_records_sql("SELECT r.id, r.experimentid, e.name FROM {local_catquizlab_run} r
            JOIN {local_catquizlab_experiment} e ON e.id = r.experimentid WHERE r.id {$insql}", $params);
    }

    /**
     * A row as the page shows it.
     *
     * @param mixed[] $row What is known.
     * @return array<string, mixed>
     */
    protected static function row(array $row): array {
        $total = $row['total'] ?? null;
        $done = $row['done'] ?? null;
        $unit = (string) ($row['unit'] ?? '');
        $amount = '';
        if ($done !== null && $unit !== '') {
            $amount = get_string($total === null ? 'live:amountopen' : 'live:amount', 'local_catquizlab', (object) [
                'done' => number_format($done, 0, '', ' '), 'total' => number_format((int) $total, 0, '', ' '),
                'unit' => get_string('live:unit_' . $unit, 'local_catquizlab')]);
        }
        $last = (int) ($row['last'] ?? 0);

        return ['key' => (string) $row['key'], 'state' => (string) $row['state'], 'badge' => self::BADGES[$row['state']],
            'statelabel' => get_string('live:state_' . $row['state'], 'local_catquizlab'), 'scope' => (string) $row['scope'],
            'scopelabel' => get_string('live:scope_' . $row['scope'], 'local_catquizlab'),
            'object' => (string) ($row['object'] ?? ''), 'phase' => (string) $row['phase'], 'amount' => $amount,
            // Never 100 while something is left, and none where the whole is not known.
            'haspercent' => $total !== null && $total > 0 && $done !== null,
            'percent' => $total > 0 && $done !== null ? min($done < $total ? 99 : 100, (int) floor(100 * $done / $total)) : 0,
            'packet' => isset($row['packet']) ? get_string('live:packet', 'local_catquizlab', (int) $row['packet']) : '',
            'detail' => (string) ($row['detail'] ?? ''), 'resources' => (string) ($row['resources'] ?? ''),
            'reason' => (string) ($row['reason'] ?? ''), 'next' => (string) ($row['next'] ?? ''),
            'last' => $last > 0 ? get_string('live:last', 'local_catquizlab', self::clock($last)) : '',
            'goon' => (int) ($row['goon'] ?? 0)];
    }

    /**
     * A time of day; with the date where it is another day.
     *
     * @param int $time The time.
     * @return string
     */
    protected static function clock(int $time): string {
        $sameday = userdate($time, '%Y%m%d') === userdate(time(), '%Y%m%d');

        return userdate($time, get_string($sameday ? 'live:clock' : 'strftimedatetimeshort', $sameday ? 'local_catquizlab'
            : 'langconfig'));
    }
}
