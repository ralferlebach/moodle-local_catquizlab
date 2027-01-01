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
 * What is wrong at one place, what could be done about it and what that would reach: read, never changed (Entwurf 01).
 *
 * Four places: everything, one experiment, one run, one sitting. Each finding names its cause, how many it concerns, what is
 * left out and why, what the action does and what stays. The action itself is the one the pages had before; it is carried out
 * only from here, for exactly what was shown (shown()): when that has changed meanwhile, the plan is shown again.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class repair_plan {
    /** @var string Component name for strings. */
    protected const C = 'local_catquizlab';

    /** @var string Everything the installation runs. */
    public const SITE = 'site';

    /** @var string One experiment. */
    public const EXPERIMENT = 'experiment';

    /** @var string One run. */
    public const RUN = 'run';

    /** @var string One sitting. */
    public const SITTING = 'sitting';

    /**
     * @var array<string, array{0: string, 1: string, 2: string}> The actions that are carried out only after this plan was
     *     shown: the place, the page that carries them out, the parameter that names the object.
     */
    public const GATED = [
        'resetallheld' => [self::SITE, 'runs', ''],
        'reap' => [self::SITE, 'operations', ''],
        'releaseorphans' => [self::SITE, 'operations', ''],
        'resetcircuit' => [self::RUN, 'runs', 'runid'],
        'repairaccess' => [self::RUN, 'runs', 'runid'],
        'cleanscales' => [self::RUN, 'runs', 'runid'],
        'requeuefailed' => [self::RUN, 'runs', 'runid'],
        'requeueincomplete' => [self::RUN, 'runs', 'runid'],
        'requeueattempt' => [self::SITTING, 'runs', 'attemptid'],
        'stopattempt' => [self::SITTING, 'runs', 'attemptid'],
        'cancel' => [self::RUN, 'runs', 'runid'],
        'reset' => [self::RUN, 'runs', 'runid'],
    ];

    /** @var string[] Of these, those that repair nothing: a decision of its own, shown only when somebody came for it. */
    public const APART = ['cancel', 'reset'];

    /**
     * @var array<string, array{0: string, 1: string}> The actions with a preview page of their own, offered here with the
     *     button that opens it: the place and the page.
     */
    public const OWN_PREVIEW = [
        'resumeexperiment' => [self::EXPERIMENT, 'runs'],
        'continueexperiment' => [self::EXPERIMENT, 'runs'],
        'restartstopped' => [self::EXPERIMENT, 'runs'],
        'resumerun' => [self::RUN, 'runs'],
        'restartattempt' => [self::SITTING, 'runs'],
    ];

    /** @var int Objects named one by one in a finding. */
    protected const NAMED = 20;

    /**
     * The findings at a place, those with something to do first.
     *
     * @param string $place SITE, EXPERIMENT, RUN or SITTING.
     * @param int $id The object; 0 for the site.
     * @param string $about The action somebody came for: one of APART stands alone.
     * @return array<int, array<string, mixed>> Each: action, affected (how many), unit, objects (some by name), cause, left
     *     (what is left out: number and why), refused ('' or why it cannot be done now), shown, own (a preview of its own),
     *     url and params.
     */
    public static function of(string $place, int $id, string $about = ''): array {
        if (in_array($about, self::APART, true) && self::GATED[$about][0] === $place) {
            return [self::finding($about, $id)];
        }
        $out = [];
        foreach (self::GATED as $action => [$where]) {
            if ($where === $place && !in_array($action, self::APART, true)) {
                $out[] = self::finding($action, $id);
            }
        }
        foreach (self::OWN_PREVIEW as $action => [$where, $page]) {
            $about = $where === $place ? self::own($action, $id) : null;
            if ($about !== null) {
                $out[] = $about + ['action' => $action, 'left' => [], 'refused' => '', 'shown' => '', 'own' => true,
                    'url' => (new \moodle_url("/local/catquizlab/{$page}.php"))->out(false),
                    'params' => ['action' => $action, 'sesskey' => sesskey(), ['experiment' => 'experimentid', 'run' => 'runid',
                        'sitting' => 'attemptid'][$where] => $id]];
            }
        }
        if (in_array($place, [self::EXPERIMENT, self::RUN, self::SITTING], true)) {
            $out[] = self::remeasure($place, $id);
        }
        $out = array_values(array_filter($out));
        usort($out, static fn(array $a, array $b): int => ($b['affected'] > 0) <=> ($a['affected'] > 0));

        return $out;
    }

    /**
     * One finding.
     *
     * @param string $action One of GATED.
     * @param int $id The object it is for; 0 for the site.
     * @param mixed[]|null $found For requeueincomplete: what was found, where it is known.
     * @return array<string, mixed>
     */
    public static function finding(string $action, int $id, ?array $found = null): array {
        global $USER;

        [$place, $page, $name] = self::GATED[$action];
        $about = $found === null ? self::about($action, $id) : self::incomplete($id, $found);
        // Exactly what was looked at, and by whom: the objects and their state, not when.
        $seen = (string) json_encode([$action, $id, (int) $USER->id, $about['basis'] ?? $about['ids'], $about['left']]);
        $shown = substr(hash('sha256', $seen), 0, 32);
        $objects = $about['objects'] ?? array_map(static fn(int|string $i): string => '#' . $i, $about['ids']);

        return [
            'action' => $action, 'place' => $place, 'affected' => $about['n'] ?? count($about['ids']), 'unit' => $about['unit'],
            'objects' => array_slice($objects, 0, self::NAMED),
            'cause' => $about['cause'], 'left' => $about['left'], 'refused' => $about['refused'] ?? '', 'shown' => $shown,
            'own' => false, 'note' => $action === 'stopattempt', 'last' => $about['last'] ?? '',
            'url' => (new \moodle_url("/local/catquizlab/{$page}.php"))->out(false),
            'params' => ['action' => $action, 'sesskey' => sesskey(), 'confirm' => 1, 'shown' => $shown]
                + ($name === '' ? [] : [$name => $id])
                // One confirmation, however often it is sent.
                + ($action === 'requeueincomplete' ? ['batch' => random_string(20)] : []),
        ];
    }

    /**
     * Whether what is confirmed is what was shown, and still so.
     *
     * @param string $action The action.
     * @param int $id The object.
     * @param string $shown What the confirmation carries.
     * @return bool
     */
    public static function is_shown(string $action, int $id, string $shown): bool {
        return $shown !== '' && hash_equals(self::finding($action, $id)['shown'], $shown);
    }

    /**
     * Why nothing is repaired now: all execution is held.
     *
     * @return string '' or the reason in words.
     */
    protected static function held(): string {
        $hold = global_control::hold_reason();

        return $hold === '' ? '' : get_string('global:refused_' . $hold, self::C);
    }

    /**
     * What an action concerns.
     *
     * @param string $action The action.
     * @param int $id The object.
     * @return array<string, mixed> ids, unit, cause, left; objects, basis and refused where they are not the usual ones.
     */
    protected static function about(string $action, int $id): array {
        return match ($action) {
            'resetallheld' => self::held_runs(),
            'reap' => self::dead_workers(),
            'releaseorphans' => self::stale_leases(),
            'resetcircuit' => self::held_run($id),
            'repairaccess' => self::access($id),
            'cleanscales' => self::scales($id),
            'requeuefailed' => self::failed($id),
            'requeueincomplete' => self::incomplete($id),
            'cancel', 'reset' => self::whole_run($action, $id),
            default => self::sitting($action, $id),
        };
    }

    /**
     * Every held run.
     *
     * @return array<string, mixed>
     */
    protected static function held_runs(): array {
        global $DB;

        [$sql, $params] = circuit_breaker::held_sql();
        $rows = $DB->get_records_select('local_catquizlab_run', $sql, $params, 'id', 'id, lasterror');
        $labels = run_labels::for_runs(array_slice(array_map('intval', array_keys($rows)), 0, self::NAMED));

        return ['ids' => array_map('intval', array_keys($rows)), 'unit' => 'runs', 'left' => [],
            'objects' => array_column($labels, 'label'), 'cause' => self::causes(array_column($rows, 'lasterror')),
            'refused' => self::held()];
    }

    /**
     * Workers whose process is gone or that stopped reporting: read as reap() reads them.
     *
     * @return array<string, mixed>
     */
    protected static function dead_workers(): array {
        global $DB;

        $cutoff = time() - worker_registry::HEARTBEAT_TIMEOUT;
        $dead = [];
        $alive = 0;
        foreach (
            $DB->get_records_list('local_catquizlab_worker', 'status', [worker_registry::STATUS_STARTING,
                worker_registry::STATUS_RUNNING], 'id', 'id, workerid, heartbeat, pid, hostname') as $row
        ) {
            $gone = (int) $row->pid > 0 && $row->hostname === worker_registry::host() && function_exists('posix_kill')
                && !worker_registry::process_alive((int) $row->pid);
            if ($gone || (int) $row->heartbeat < $cutoff) {
                $dead[(int) $row->id] = (string) $row->workerid;
            } else {
                $alive++;
            }
        }

        return ['ids' => array_keys($dead), 'objects' => array_values($dead), 'unit' => 'workers',
            'cause' => get_string('repair:cause_reap', self::C, worker_registry::HEARTBEAT_TIMEOUT),
            'left' => $alive === 0 ? [] : [['n' => $alive, 'why' => get_string('repair:left_reporting', self::C)]]];
    }

    /**
     * Sittings held on a lease that has run out: read as reclaim_stale() reads them.
     *
     * @return array<string, mixed>
     */
    protected static function stale_leases(): array {
        global $DB;

        $now = time();
        $rows = $DB->get_records(
            'local_catquizlab_attempt',
            ['status' => attempt_scheduler::STATUS_RUNNING],
            'id',
            'id, leaseexpires, timemodified'
        );
        $stale = array_filter($rows, static fn(\stdClass $r): bool => (int) $r->leaseexpires > 0 ? (int) $r->leaseexpires < $now
            : (int) $r->timemodified < $now);
        $held = count($rows) - count($stale);

        return ['ids' => array_map('intval', array_keys($stale)), 'unit' => 'sittings',
            'cause' => get_string('repair:cause_releaseorphans', self::C),
            'left' => $held === 0 ? [] : [['n' => $held, 'why' => get_string('repair:left_leased', self::C)]]];
    }

    /**
     * A run the breaker held.
     *
     * @param int $runid The run.
     * @return array<string, mixed>
     */
    protected static function held_run(int $runid): array {
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid]);
        if (!$run || !circuit_breaker::is_held($run)) {
            return ['ids' => [], 'unit' => 'runs', 'cause' => get_string('repair:cause_notheld', self::C), 'left' => []];
        }
        $failed = self::failed($runid);
        $missing = setup_evidence::of_run($runid)['missing'];

        return ['ids' => [$runid], 'unit' => 'runs', 'basis' => $failed['ids'],
            'cause' => trim((string) $run->lasterror) !== '' ? attempt_history::redact((string) $run->lasterror) : $failed['cause'],
            'left' => $failed['ids'] === [] ? [] : [['n' => count($failed['ids']),
                'why' => get_string('repair:left_released', self::C)]],
            'refused' => $missing !== [] ? get_string('repair:refused_setup', self::C) : self::held()];
    }

    /**
     * What keeps the simulated people from the test.
     *
     * @param int $runid The run.
     * @return array<string, mixed>
     */
    protected static function access(int $runid): array {
        $failing = array_values(array_filter(access_readiness::check($runid)['checks'], static fn(array $c): bool => !$c['ok']));

        return ['ids' => array_column($failing, 'id'), 'objects' => array_column($failing, 'label'),
            'unit' => 'checks', 'left' => [],
            'cause' => $failing === [] ? get_string('repair:cause_accessfine', self::C)
                : implode(' · ', array_filter(array_column($failing, 'detail')))];
    }

    /**
     * Scale trees of earlier setups.
     *
     * @param int $runid The run.
     * @return array<string, mixed>
     */
    protected static function scales(int $runid): array {
        global $DB;

        $preview = scale_inventory::preview_cleanup($runid);
        $remove = array_map(
            static fn(array $g): int => (int) $g['contextid'],
            $preview['ok'] ? array_values($preview['remove']) : []
        );
        $played = $DB->count_records_select('local_catquizlab_attempt', 'runid = ? AND status = ? AND leaseexpires > ?', [$runid,
            attempt_scheduler::STATUS_RUNNING, time()]);

        return ['ids' => $remove, 'unit' => 'generations',
            'left' => [['n' => 1, 'why' => get_string('repair:left_current', self::C)]],
            'cause' => get_string($remove === [] ? 'repair:cause_scalesfine' : 'repair:cause_cleanscales', self::C),
            'refused' => $played > 0
                ? get_string('scales:cleanuprefused', self::C, reason_catalog::text('run-is-being-played')) : ''];
    }

    /**
     * Sittings that gave up, were held or stopped on their own.
     *
     * @param int $runid The run.
     * @return array<string, mixed>
     */
    protected static function failed(int $runid): array {
        global $DB;

        $rows = $DB->get_records(
            'local_catquizlab_attempt',
            ['runid' => $runid, 'status' => attempt_scheduler::STATUS_FAILED],
            'id',
            'id, lasterror'
        );
        $over = $DB->count_records_select('local_catquizlab_attempt', 'runid = ? AND status IN (?, ?)', [$runid,
            attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED]);

        return ['ids' => array_map('intval', array_keys($rows)), 'unit' => 'sittings',
            'cause' => self::causes(array_column($rows, 'lasterror')),
            'left' => $over === 0 ? [] : [['n' => $over, 'why' => get_string('repair:left_collected', self::C)]]];
    }

    /**
     * Sittings that failed, are held on a lease that has run out, or wait out a delay (incomplete_recovery).
     *
     * @param int $runid The run.
     * @param mixed[]|null $found What was found, where it is known (incomplete_recovery::assess()).
     * @return array<string, mixed>
     */
    protected static function incomplete(int $runid, ?array $found = null): array {
        $found ??= incomplete_recovery::assess($runid);
        $left = [];
        foreach ($found['left'] as $why => $n) {
            $left[] = ['n' => $n, 'why' => incomplete_recovery::why($why)];
        }
        $last = incomplete_recovery::outcome($runid);

        return ['ids' => $found['first'], 'n' => $found['eligible'], 'basis' => $found['fingerprint'], 'unit' => 'sittings',
            'cause' => self::most_frequent($found['causes']), 'left' => $left, 'refused' => self::held(),
            'last' => $last === null ? '' : get_string('recovery:last', self::C, (object) [
                'when' => userdate($last['when'], get_string('strftimedatetimeshort', 'langconfig')),
                'what' => incomplete_recovery::in_words($last)])];
    }

    /**
     * Put the incomplete sittings of a run back that were shown: the same ones, or none.
     *
     * @param int $runid The run.
     * @param string $shown What the confirmation carries.
     * @param string $batch Its own token.
     * @return array{ok: bool, reason: string, batch: string}
     */
    public static function confirm_incomplete(int $runid, string $shown, string $batch): array {
        global $USER;

        return incomplete_recovery::accept($runid, static fn(array $now): bool => $shown !== ''
            && hash_equals(self::finding('requeueincomplete', $runid, $now)['shown'], $shown), $batch, (int) $USER->id);
    }

    /**
     * A run cancelled, or set back to a draft.
     *
     * @param string $action cancel or reset.
     * @param int $runid The run.
     * @return array<string, mixed>
     */
    protected static function whole_run(string $action, int $runid): array {
        global $DB;

        $status = (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid], MUST_EXIST);
        $n = array_map('intval', $DB->get_records_sql_menu(
            'SELECT status, COUNT(1) FROM {local_catquizlab_attempt} WHERE runid = ? GROUP BY status',
            [$runid]
        ));
        $over = ($n[attempt_scheduler::STATUS_COLLECTED] ?? 0) + ($n[attempt_scheduler::STATUS_VALIDATED] ?? 0);
        $may = !empty(registry::allowed_actions($status)[$action]);
        $played = $n[attempt_scheduler::STATUS_RUNNING] ?? 0;
        ksort($n);

        return ['ids' => $may ? [$runid] : [], 'unit' => 'runs', 'basis' => [$status, $n],
            'objects' => array_map(
                static fn(int $s): string => $n[$s] . ' × ' . attempt_scheduler::status_label($s),
                array_keys($n)
            ),
            'cause' => run_registry::status_label($status),
            'left' => $action === 'cancel' && $over > 0
                ? [['n' => $over, 'why' => get_string('repair:left_collected', self::C)]] : [],
            'refused' => $action === 'cancel' ? '' : ($played > 0 && $status === registry::STATUS_RUNNING
                ? reason_catalog::text('run-is-being-played') : self::held())];
    }

    /**
     * One sitting: put back, or stopped.
     *
     * @param string $action requeueattempt or stopattempt.
     * @param int $attemptid The sitting.
     * @return array<string, mixed>
     */
    protected static function sitting(string $action, int $attemptid): array {
        global $DB;

        $row = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid], 'id, status, lasterror, executionid, tries')
            ?: null;
        $status = (int) ($row->status ?? -1);
        $does = $action === 'requeueattempt' ? $status === attempt_scheduler::STATUS_FAILED
            : in_array($status, [attempt_scheduler::STATUS_QUEUED, attempt_scheduler::STATUS_RUNNING], true);
        $running = $status === attempt_scheduler::STATUS_RUNNING;

        return ['ids' => $does ? [$attemptid] : [], 'unit' => 'sittings', 'left' => [],
            // Another execution is another state: the stop is of the one that was shown.
            'basis' => [$status, $running ? (int) ($row->executionid ?? 0) : 0],
            'cause' => $action === 'requeueattempt' && $does ? self::causes([(string) ($row->lasterror ?? '')])
                : ($row ? attempt_scheduler::status_label($status) : get_string('repair:cause_gone', self::C))];
    }

    /**
     * What an action with a preview of its own concerns; null where it is not offered.
     *
     * @param string $action The action.
     * @param int $id The object.
     * @return array{affected: int, unit: string, objects: string[], cause: string, place: string}|null
     */
    protected static function own(string $action, int $id): ?array {
        global $DB;

        if ($action === 'restartattempt') {
            $row = $DB->get_record('local_catquizlab_attempt', ['id' => $id], 'id, runid, status, lasterror');
            if (
                !$row || (int) $row->status !== attempt_scheduler::STATUS_FAILED
                    || !sitting_recovery::restartable((int) $row->runid)
            ) {
                return null;
            }

            return ['affected' => 1, 'unit' => 'sittings', 'objects' => ['#' . $id], 'place' => self::SITTING,
                'cause' => self::causes([(string) ($row->lasterror ?? '')])];
        }
        if ($action === 'resumerun') {
            $run = $DB->get_record('local_catquizlab_run', ['id' => $id], 'id, status');

            if (!$run || (int) $run->status !== registry::STATUS_CANCELLED) {
                return null;
            }

            return ['affected' => 1, 'unit' => 'runs', 'objects' => ['#' . $id], 'place' => self::RUN,
                'cause' => run_registry::status_label(registry::STATUS_CANCELLED)];
        }
        $status = experiment_status::snapshot($id);
        $can = $action === 'continueexperiment' ? 'cancontinue' : 'canresume';
        if ($status === null || empty($status['runner'][$can])) {
            return null;
        }
        $open = max(0, (int) $status['total'] - (int) $status['done']);

        return ['affected' => max(1, $open), 'unit' => 'sittings', 'objects' => [], 'place' => self::EXPERIMENT,
            'cause' => trim($status['label'] . ' ' . $status['reason'])];
    }

    /**
     * Sittings that ended without a usable result, measured again from the first question (#215).
     *
     * @param string $place Where.
     * @param int $id The object.
     * @return array<string, mixed>|null
     */
    protected static function remeasure(string $place, int $id): ?array {
        global $DB;

        $runid = $place === self::RUN ? $id
            : ($place === self::SITTING ? (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $id]) : 0);
        $experimentid = $place === self::EXPERIMENT ? $id
            : (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]);
        if ($experimentid === 0) {
            return null;
        }
        $found = remeasure::assess(remeasure::choice(
            $experimentid,
            $place === self::RUN ? [$runid] : [],
            $place === self::SITTING ? $id : 0
        ));
        $why = [];
        foreach ($found['rows'] as $row) {
            if ($row->why !== '') {
                $why[$row->why] = ($why[$row->why] ?? 0) + 1;
            }
        }
        $url = new \moodle_url('/local/catquizlab/remeasure.php', $place === self::SITTING ? ['attemptid' => $id]
            : ($place === self::RUN ? ['runids[0]' => $id] : ['experimentid' => $id]));

        return ['action' => 'remeasure', 'place' => $place, 'affected' => (int) $found['eligible'],
            'unit' => 'sittings', 'objects' => [], 'cause' => get_string('repair:cause_remeasure', self::C),
            'refused' => '', 'shown' => '', 'own' => true,
            'left' => array_map(static fn(string $code, int $n): array => ['n' => $n,
                'why' => \local_catquizlab\output\remeasure_page::why($code)], array_keys($why), $why),
            'url' => $url->out(false), 'params' => []];
    }

    /**
     * Errors as causes with their number, the commonest first.
     *
     * @param mixed[] $errors As the sittings or runs keep them.
     * @return string
     */
    protected static function causes(array $errors): string {
        $of = [];
        foreach ($errors as $error) {
            $said = self::cause_of($error);
            $of[$said] = ($of[$said] ?? 0) + 1;
        }

        return self::most_frequent($of);
    }

    /**
     * A recorded cause in words.
     *
     * @param string|null $error As the sitting or the run keeps it.
     * @return string
     */
    public static function cause_of(?string $error): string {
        return sitting_control::is_stopped($error) ? reason_catalog::label(sitting_control::REASON)
            : attempt_history::redact(circuit_breaker::normalise((string) $error));
    }

    /**
     * The three most frequent causes, each with how often.
     *
     * @param int[] $of How often, by cause.
     * @return string
     */
    protected static function most_frequent(array $of): string {
        arsort($of);
        $more = count($of) - 3;
        $said = array_map(static fn(string $cause, int $n): string => $n . ' × ' . $cause, array_keys($of), $of);

        return implode(' · ', array_slice($said, 0, 3))
            . ($more > 0 ? ' · ' . get_string('repair:morecauses', self::C, $more) : '');
    }
}
