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
 * One sentence about what is going on, and what to do about it.
 *
 * The overview shows worker counts, queue counts, experiment status and run
 * status, and every one of them is correct. Read together they were not a
 * picture:
 *
 *     Live workers: 0, crashed: 1
 *     Attempts queued/running/collected/failed: 150 / 0 / 0 / 0
 *     Experiment "Smoke Test 2": Running
 *     Run 4: Scheduled — progress 0%
 *
 * An operator reading that has to work out for themselves that the experiment
 * is not progressing, that the crashed worker is why, and that starting one is
 * the thing to do. Each number answers a question nobody asked; none of them
 * answers "is this working, and if not, what now".
 *
 * The states are ordered by how much they need doing about them, and the first
 * that applies wins — because an overview that reports three problems at once
 * makes the reader rank them, which is the work this class exists to do.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class situation {
    /** @var string Work is moving. */
    public const WORKING = 'working';

    /** @var string Nothing to do, and nothing wrong. */
    public const IDLE = 'idle';

    /** @var string Work is waiting with nobody to do it. */
    public const STALLED = 'stalled';

    /** @var string The installation cannot run anything yet. */
    public const NOTREADY = 'notready';

    /** @var string Runs failed and their reason is worth reading. */
    public const FAILING = 'failing';

    /**
     * Assess the installation as a whole.
     *
     * @param int $experimentid Restrict to one experiment, or 0 for the installation.
     * @param array<mixed>|null $breakdown The queue counts, when the caller has them.
     * @return array{state: string, headline: string, detail: string, ok: bool, warn: bool, problem: bool,
     *     action: array{label: string, post: bool, url: string, params: list<array{name: string, value: string}>}|null}
     */
    public static function assess(int $experimentid = 0, ?array $breakdown = null): array {
        global $DB;

        // Counted by the caller where there is one. A live poll used to take
        // this count three times over, and on fifty thousand queued sittings
        // each one costs half a second.
        $breakdown = $breakdown ?? attempt_scheduler::queue_breakdown($experimentid);

        // The first run that holds queued work back, with its cause. Queued
        // sittings of a held run are not waiting for a worker; they are waiting
        // for a person, and saying "stalled — start workers" about them sent
        // somebody pressing a button that correctly did nothing.
        // Held: failed, or paused by the circuit breaker (#133).
        [$heldsql, $heldparams] = circuit_breaker::held_sql('r.');
        $heldparams['queued'] = attempt_scheduler::STATUS_QUEUED;
        $heldscope = '';
        if ($experimentid > 0) {
            $heldscope = ' AND r.experimentid = :experimentid';
            $heldparams['experimentid'] = $experimentid;
        }
        $held = $DB->get_records_sql(
            'SELECT r.id, r.lasterror, COUNT(a.id) AS waiting
               FROM {local_catquizlab_run} r
               JOIN {local_catquizlab_attempt} a ON a.runid = r.id AND a.status = :queued
              WHERE ' . $heldsql . $heldscope . '
           GROUP BY r.id, r.lasterror
           ORDER BY r.id ASC',
            $heldparams,
            0,
            1
        );
        $heldrun = $held === [] ? null : reset($held);

        return self::rank([
            'workers'    => worker_registry::summary(),
            // Only work a worker may take. Everything else is counted below
            // under what is actually holding it.
            'queued'     => (int) $breakdown['claimable'],
            'blocked'    => (int) $breakdown['blocked'],
            'heldrun'    => $heldrun instanceof \stdClass ? [
                'id'      => (int) $heldrun->id,
                'waiting' => (int) $heldrun->waiting,
                'cause'   => (string) $heldrun->lasterror,
            ] : null,
            // Both scoped like everything else here. Left site-wide, experiment
            // A's headline could be about experiment B's five sittings in
            // flight and two held runs — which is the whole point of the
            // experiment selector above it.
            'running'    => (int) $breakdown['running'],
            // Sittings behind the holder of the execution line (#163): waiting for their turn, not for a worker.
            'waitingturn' => (int) ($breakdown['waitingturn'] ?? 0),
            'holder'     => (int) ($breakdown['holder'] ?? 0),
            'failedruns' => $experimentid > 0
                ? $DB->count_records('local_catquizlab_run', [
                    'experimentid' => $experimentid,
                    'status'       => registry::STATUS_FAILED,
                ])
                : $DB->count_records('local_catquizlab_run', ['status' => registry::STATUS_FAILED]),
            'wizard'     => setup_wizard::state(),
        ]);
    }

    /**
     * Turn a set of facts into the one thing worth saying about them.
     *
     * Separate from gathering them so the ranking can be exercised on its own.
     * The order is the point of this class, and an order that can only be tested
     * by building a whole installation into each state is an order nobody tests.
     *
     * @param array<mixed> $facts workers, queued, running, failedruns, wizard.
     * @return array{state: string, headline: string, detail: string, ok: bool, warn: bool, problem: bool,
     *     action: array{label: string, post: bool, url: string, params: list<array{name: string, value: string}>}|null}
     */
    public static function rank(array $facts): array {
        $component = 'local_catquizlab';
        $workers = (array) $facts['workers'];
        $queue = ['queued' => (int) $facts['queued'], 'running' => (int) $facts['running']];
        $failedruns = (int) $facts['failedruns'];
        $wizard = (array) $facts['wizard'];

        $setupurl = new \moodle_url('/local/catquizlab/index.php', ['tab' => 'setup']);
        $runsurl = new \moodle_url('/local/catquizlab/runs.php', ['status' => registry::STATUS_FAILED]);

        // Queued work that belongs to a held run: nothing will start until a
        // person looks at why the run was stopped. This is what the reported
        // installation sat in, all runs held after "Division by zero", while
        // the page said "stalled" and offered a button that could not help.
        $heldrun = $facts['heldrun'] ?? null;
        if ($queue['queued'] === 0 && is_array($heldrun)) {
            $cause = trim((string) $heldrun['cause']);

            return self::verdict(
                self::FAILING,
                get_string('situation:held', $component, (object) [
                    'runid'   => $heldrun['id'],
                    'waiting' => $heldrun['waiting'],
                ]),
                $cause !== ''
                    ? get_string('situation:heldcause', $component, \core_text::substr($cause, 0, 240))
                    : get_string('situation:heldnocause', $component),
                get_string('situation:heldaction', $component),
                // Step 3, where the recovery section offers the reset — for
                // every held run at once when there is more than one.
                new \moodle_url('/local/catquizlab/runs.php')
            );
        }

        // Not ready comes first: nothing else can be acted on until it is. The
        // exception is work already in the queue — attempts mean the
        // installation ran at some point, so the setup warning is stale and the
        // stalled queue is the live problem.
        if (!$wizard['ready'] && $queue['queued'] === 0 && $queue['running'] === 0) {
            return self::verdict(
                self::NOTREADY,
                get_string('situation:notready', $component),
                implode(', ', array_slice($wizard['blockers'], 0, 3)),
                get_string('setup:open', $component),
                $setupurl
            );
        }

        // Work waiting with nobody to do it: the one combination that never
        // resolves itself.
        if ($queue['queued'] > 0 && $workers['live'] === 0) {
            // Why nobody is doing it. "Stalled" with a start button, on an
            // installation whose worker switch was off, sent people pressing a
            // button that could not work and never said so.
            $missing = worker_launcher::missing(worker_launcher::config_from_settings());

            if ($missing !== []) {
                return self::verdict(
                    self::STALLED,
                    get_string('situation:stalled', $component, $queue['queued']),
                    get_string('situation:stallednotconfigured', $component, implode(', ', $missing)),
                    get_string('wizard:runandenable', $component),
                    $setupurl
                );
            }

            return self::verdict(
                self::STALLED,
                get_string('situation:stalled', $component, $queue['queued']),
                $workers['crashed'] > 0
                    ? get_string('situation:stalledcrashed', $component, $workers['crashed'])
                    : get_string('situation:stallednoworker', $component),
                get_string('ops:startworkers', $component),
                // The action itself, not the setup tab (where nothing started).
                worker_launcher::start_url()
            );
        }

        if ($queue['running'] > 0 || ($queue['queued'] > 0 && $workers['live'] > 0)) {
            return self::verdict(
                self::WORKING,
                get_string('situation:working', $component, (object) [
                    'workers' => $workers['live'],
                    'queued'  => $queue['queued'],
                    'running' => $queue['running'],
                ]),
                '',
                '',
                null
            );
        }

        // Nothing to hand out now, but sittings waiting for their experiment's turn (#163): not idle, and not
        // stalled either — the line hands them out when their experiment holds it.
        if ($queue['queued'] === 0 && $queue['running'] === 0 && (int) ($facts['waitingturn'] ?? 0) > 0) {
            return self::verdict(
                self::IDLE,
                get_string('situation:waitingturn', $component, (int) $facts['waitingturn']),
                (int) ($facts['holder'] ?? 0) > 0
                    ? get_string('situation:waitingturnholder', $component, (int) $facts['holder'])
                    : get_string('situation:waitingturnnext', $component),
                '',
                null
            );
        }

        // Only once the queue is empty: a failed run matters less than work
        // that is stuck, because nobody is waiting on it.
        if ($failedruns > 0) {
            return self::verdict(
                self::FAILING,
                get_string('situation:failing', $component, $failedruns),
                get_string('situation:failinghint', $component),
                get_string('situation:openfailed', $component),
                $runsurl
            );
        }

        return self::verdict(self::IDLE, get_string('situation:idle', $component), '', '', null);
    }

    /**
     * Build one verdict.
     *
     * @param string $state One of the class constants.
     * @param string $headline What is going on.
     * @param string $detail Why, when that helps.
     * @param string $actionlabel What to do, when there is something.
     * @param \moodle_url|null $actionurl Where to do it.
     * @return array{state: string, headline: string, detail: string, ok: bool, warn: bool, problem: bool,
     *     action: array{label: string, post: bool, url: string, params: list<array{name: string, value: string}>}|null}
     */
    protected static function verdict(
        string $state,
        string $headline,
        string $detail,
        string $actionlabel,
        ?\moodle_url $actionurl
    ): array {
        return [
            'state'    => $state,
            'headline' => $headline,
            'detail'   => $detail,
            'ok'       => in_array($state, [self::WORKING, self::IDLE], true),
            'warn'     => $state === self::FAILING,
            'problem'  => in_array($state, [self::STALLED, self::NOTREADY], true),
            // An action with a session key is posted (#149): the key in the form's body, never in a URL — not in the
            // browser's history, the access log or the next page's referrer. Other actions stay links.
            'action'   => $actionurl === null ? null : [
                'label' => $actionlabel,
                'post'  => $actionurl->get_param('sesskey') !== null,
                'url'   => $actionurl->get_param('sesskey') !== null ? $actionurl->out_omit_querystring() : $actionurl->out(false),
                'params' => array_map(
                    static fn($name, $value): array => ['name' => $name, 'value' => (string) $value],
                    array_keys($actionurl->params()),
                    array_values($actionurl->params())
                ),
            ],
        ];
    }
}
