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
 * Every action there is, the object it belongs to, and the bars that offer them (Entwurf 01 of 30.12.2026).
 *
 * Four levels: all experiments, one experiment, one run, one sitting. An action stands at the object it changes, and is
 * offered only where the object's state allows it. What is rarely wanted stands behind "More"; a repair leads to its
 * preview, never straight to the change. The scripts check capability, method, key, object and state again.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class object_actions {
    /** @var string Component name for strings. */
    protected const C = 'local_catquizlab';

    /** @var string Shown first, as what the state calls for. */
    public const PRIMARY = 'primary';

    /** @var string Shown beside it. */
    public const DIRECT = 'direct';

    /** @var string Behind "More" of the same object. */
    public const MORE = 'more';

    /** @var string On the page "Diagnosis and repair" of the object. */
    public const REPAIR = 'repair';

    /** @var string In the part "Operation" of the progress page or on the preparation page. */
    public const OPERATION = 'operation';

    /** @var string On the planning page. */
    public const PLAN = 'plan';

    /** @var string On the results pages. */
    public const RESULTS = 'results';

    /** @var string Refused, and offered nowhere. */
    public const NOWHERE = 'nowhere';

    /** @var string Carried out by the one POST. */
    public const POST = 'post';

    /** @var string Shown first, carried out when confirmed. */
    public const PREVIEW = 'preview';

    /** @var string Changes nothing: a download or a file made. */
    public const READS = 'reads';

    /**
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}> Every action a script knows, as script:action:
     *     the object, the place, how it is carried out, the capability it asks for.
     */
    public const INVENTORY = [
        'runs:globalresume' => ['site', self::DIRECT, self::PREVIEW, 'operateglobal'],
        'runs:globalpause' => ['site', self::DIRECT, self::POST, 'operateglobal'],
        'runs:globalstop' => ['site', self::DIRECT, self::PREVIEW, 'operateglobal'],
        'operations:killpipeline' => ['site', self::OPERATION, self::PREVIEW, 'operateglobal'],
        'runs:resetallheld' => ['site', self::REPAIR, self::PREVIEW, 'execute'],
        'runs:goonchain' => ['site', self::OPERATION, self::POST, 'execute'],
        'operations:wizard' => ['site', self::OPERATION, self::POST, 'execute'],
        'operations:wizardstart' => ['site', self::OPERATION, self::POST, 'execute'],
        'operations:setupruntime' => ['site', self::OPERATION, self::POST, 'execute'],
        'operations:setupaccess' => ['site', self::OPERATION, self::POST, 'execute'],
        'operations:installbrowser' => ['site', self::OPERATION, self::POST, 'execute'],
        'operations:setphpcli' => ['site', self::OPERATION, self::POST, 'config'],
        'operations:selftest' => ['site', self::OPERATION, self::POST, 'execute'],
        'operations:dbrefresh' => ['site', self::OPERATION, self::READS, 'execute'],
        'operations:startworkers' => ['site', self::OPERATION, self::POST, 'execute'],
        'operations:reap' => ['site', self::REPAIR, self::PREVIEW, 'execute'],
        'operations:releaseorphans' => ['site', self::REPAIR, self::PREVIEW, 'execute'],
        'operations:releaseguard' => ['site', self::OPERATION, self::POST, 'config'],
        'operations:killtasks' => ['site', self::OPERATION, self::POST, 'operateglobal'],
        'operations:killworkers' => ['site', self::OPERATION, self::POST, 'operateglobal'],
        'operations:purgeempty' => ['site', self::NOWHERE, self::POST, 'execute'],
        'operations:exportdebug' => ['site', self::OPERATION, self::READS, 'debug'],
        'operations:cleardebug' => ['site', self::OPERATION, self::POST, 'debug'],
        'tasks:runscheduled' => ['site', self::OPERATION, self::POST, 'execute'],
        'runs:requeuetask' => ['site', self::OPERATION, self::POST, 'execute'],
        'experiment:createsweep' => ['experiment', self::PLAN, self::POST, 'execute'],
        'experiment:createsweepandstart' => ['experiment', self::PLAN, self::POST, 'execute'],
        'experiment:startdrafts' => ['experiment', self::PLAN, self::POST, 'execute'],
        'runs:prepareexperiment' => ['experiment', self::MORE, self::POST, 'execute'],
        'runs:startruns' => ['experiment', self::MORE, self::POST, 'execute'],
        'runs:startexperiment' => ['experiment', self::PRIMARY, self::POST, 'execute'],
        'runs:stopexperiment' => ['experiment', self::DIRECT, self::PREVIEW, 'execute'],
        'runs:resumeexperiment' => ['experiment', self::PRIMARY, self::PREVIEW, 'execute'],
        'runs:continueexperiment' => ['experiment', self::PRIMARY, self::PREVIEW, 'execute'],
        'runs:restartstopped' => ['experiment', self::MORE, self::PREVIEW, 'execute'],
        'experiment:duplicate' => ['experiment', self::PLAN, self::POST, 'edit'],
        'experiment:export' => ['experiment', self::PLAN, self::READS, 'export'],
        'experiment:archive' => ['experiment', self::PLAN, self::POST, 'edit'],
        'experiment:delete' => ['experiment', self::PLAN, self::PREVIEW, 'purge'],
        'import:storearchive' => ['experiment', self::PLAN, self::PREVIEW, 'edit'],
        'presets:extract' => ['experiment', self::PLAN, self::POST, 'edit'],
        'presets:delete' => ['experiment', self::PLAN, self::POST, 'edit'],
        'runs:provision' => ['run', self::PRIMARY, self::POST, 'execute'],
        'runs:recheck' => ['run', self::PRIMARY, self::POST, 'execute'],
        'runs:start' => ['run', self::PRIMARY, self::POST, 'execute'],
        'operations:pauserun' => ['run', self::DIRECT, self::POST, 'execute'],
        'operations:resumerun' => ['run', self::PRIMARY, self::POST, 'execute'],
        'runs:resumerun' => ['run', self::PRIMARY, self::PREVIEW, 'execute'],
        'runs:cancel' => ['run', self::DIRECT, self::PREVIEW, 'execute'],
        'runs:resetcircuit' => ['run', self::REPAIR, self::PREVIEW, 'execute'],
        'runs:repairaccess' => ['run', self::REPAIR, self::PREVIEW, 'execute'],
        'runs:cleanscales' => ['run', self::REPAIR, self::PREVIEW, 'purge'],
        'runs:requeuefailed' => ['run', self::REPAIR, self::PREVIEW, 'execute'],
        'runs:requeueincomplete' => ['run', self::REPAIR, self::PREVIEW, 'execute'],
        'runs:reset' => ['run', self::MORE, self::PREVIEW, 'execute'],
        'runs:resetrerun' => ['run', self::MORE, self::PREVIEW, 'execute'],
        'runs:reproduce' => ['run', self::MORE, self::POST, 'execute'],
        'runs:delete' => ['run', self::MORE, self::PREVIEW, 'purge'],
        'runs:deletedeep' => ['run', self::MORE, self::PREVIEW, 'purge'],
        'runs:queueexport' => ['run', self::MORE, self::POST, 'export'],
        'runs:artefactzip' => ['run', self::MORE, self::READS, 'debug'],
        'runs:requeueattempt' => ['sitting', self::REPAIR, self::PREVIEW, 'execute'],
        'runs:restartattempt' => ['sitting', self::REPAIR, self::PREVIEW, 'execute'],
        'runs:stopattempt' => ['sitting', self::REPAIR, self::PREVIEW, 'execute'],
        'results:package' => ['results', self::RESULTS, self::READS, 'export'],
        'results:researchpackage' => ['results', self::RESULTS, self::READS, 'export'],
        'results:researchpackagelater' => ['results', self::RESULTS, self::POST, 'export'],
        'results:csv' => ['results', self::RESULTS, self::READS, 'export'],
        'results:json' => ['results', self::RESULTS, self::READS, 'export'],
        'results:meta' => ['results', self::RESULTS, self::READS, 'export'],
        'compare:export' => ['results', self::RESULTS, self::READS, 'export'],
        'classicref:assign' => ['results', self::RESULTS, self::POST, 'edit'],
        'classicref:revoke' => ['results', self::RESULTS, self::POST, 'edit'],
        'classicref:export' => ['results', self::RESULTS, self::READS, 'export'],
    ];

    /**
     * A button that posts an action to its script.
     *
     * @param string $key script:action, one of INVENTORY.
     * @param string $label What it says.
     * @param mixed[] $params What it names.
     * @param string $kind primary, danger, or '' for an ordinary one.
     * @return array<string, mixed>
     */
    protected static function post(string $key, string $label, array $params, string $kind = ''): array {
        [$script, $action] = explode(':', $key);
        $fields = [];
        foreach ($params as $name => $value) {
            $fields[] = ['name' => $name, 'value' => $value];
        }

        return ['key' => $key, 'post' => true, 'label' => $label, 'action' => $action, 'fields' => $fields, 'sesskey' => sesskey(),
            'url' => (new \moodle_url("/local/catquizlab/{$script}.php"))->out(false), 'class' => self::style($kind)];
    }

    /**
     * A link: it opens a page and changes nothing.
     *
     * @param string $name A short name of it.
     * @param string $label What it says.
     * @param \moodle_url $url Where it leads.
     * @param string $kind primary, or '' for an ordinary one.
     * @return array<string, mixed>
     */
    protected static function link(string $name, string $label, \moodle_url $url, string $kind = ''): array {
        return ['key' => '', 'post' => false, 'label' => $label, 'action' => $name, 'url' => $url->out(false),
            'class' => self::style($kind)];
    }

    /**
     * How a button looks.
     *
     * @param string $kind primary, danger, or ''.
     * @return string
     */
    protected static function style(string $kind): string {
        return ['primary' => 'btn-primary', 'danger' => 'btn-outline-danger'][$kind] ?? 'btn-outline-secondary';
    }

    /**
     * Whether the reader may do what a capability of the plugin is for.
     *
     * @param string $capability Its short name; config is Moodle's own for the site.
     * @return bool
     */
    protected static function may(string $capability): bool {
        return has_capability(
            $capability === 'config' ? 'moodle/site:config' : 'local/catquizlab:' . $capability,
            \context_system::instance()
        );
    }

    /**
     * A bar for the template object_actions: what is left out for the reader's rights is gone.
     *
     * @param string $object The object in words, for whoever does not see which bar it is.
     * @param mixed[] $buttons Those shown.
     * @param mixed[] $more Those behind "More".
     * @param string $section The part that brings "More" when it is opened, or ''.
     * @param int $id The object of that part.
     * @return array<string, mixed>
     */
    protected static function bar(string $object, array $buttons, array $more = [], string $section = '', int $id = 0): array {
        $allowed = static fn(array $given): array => array_values(array_filter(
            $given,
            static fn(?array $b): bool => $b !== null && ($b['key'] === '' || self::may(self::INVENTORY[$b['key']][3]))
        ));
        $more = $allowed($more);

        return ['object' => $object, 'label' => get_string('actions:of', self::C, $object), 'buttons' => $allowed($buttons),
            'more' => $more, 'section' => $section, 'sectionid' => $id, 'hasmore' => $more !== [] || $section !== '',
            'keep' => $section . '-' . $id];
    }

    /**
     * The bar of an experiment.
     *
     * @param \stdClass $experiment id and name.
     * @param mixed[]|null $runner experiment_runner::state(), or null for one that is over.
     * @param mixed[]|null $next experiment_status::next(): what its state calls for.
     * @param int $cases Its sittings that ended without a usable result.
     * @param int $done Its sittings collected.
     * @param bool $nextabove Whether the page shows the next step already (the status bar).
     * @return array<string, mixed>
     */
    public static function experiment(
        \stdClass $experiment,
        ?array $runner,
        ?array $next,
        int $cases,
        int $done,
        bool $nextabove = false
    ): array {
        $id = (int) $experiment->id;
        $of = ['experimentid' => $id];
        $can = static fn(string $what): bool => (bool) ($runner[$what] ?? false);
        $goon = $can('cancontinue') || $can('canresume');
        $diagnosis = \local_catquizlab\output\diagnosis_page::url(repair_plan::EXPERIMENT, $id);
        $buttons = [];
        if (!$nextabove && $next !== null && ($next['action'] ?? '') !== '') {
            $buttons[] = self::post('runs:' . $next['action'], $next['label'], $of, 'primary');
        }
        if ($cases > 0) {
            $buttons[] = self::link('cases', get_string('actions:cases', self::C, $cases), $diagnosis, $goon ? '' : 'primary');
        }
        $buttons[] = $can('canstop')
            ? self::post('runs:stopexperiment', get_string('actions:stopexperiment', self::C), $of, 'danger') : null;
        $buttons[] = $done > 0 ? self::link('results', get_string('action:openresults', self::C), new \moodle_url(
            '/local/catquizlab/results.php',
            $of
        )) : null;
        $buttons[] = self::link('diagnosis', get_string('actions:diagnosis', self::C), $diagnosis);
        $buttons[] = self::link('log', get_string('actions:log', self::C), new \moodle_url('/local/catquizlab/logs.php', $of
            + ['hours' => 0]));

        $named = self::named('experiment', format_string((string) $experiment->name, true, ['escape' => false]));

        return self::bar($named, $buttons, [
            $can('canprepare') && !$can('cancontinue')
                ? self::post('runs:prepareexperiment', get_string('runner:prepare', self::C), $of) : null,
            // Not beside the line it already waits in: its turn starts them.
            $can('canstartruns') && ($next['kind'] ?? '') !== 'progress'
                ? self::post('runs:startruns', get_string('runner:startruns', self::C), $of) : null,
            $can('canresume')
                ? self::post('runs:restartstopped', get_string('runner:restartstopped', self::C), $of, 'danger') : null,
            $cases > 0 && self::may('execute') ? self::link('remeasure', get_string('remeasure:open', self::C), new \moodle_url(
                '/local/catquizlab/remeasure.php',
                $of
            )) : null,
            self::may('edit') ? self::link('plan', get_string('actions:plan', self::C), new \moodle_url(
                '/local/catquizlab/index.php',
                ['tab' => 'experiments'] + $of
            )) : null,
            self::may('edit') ? self::link('edit', get_string('actions:definition', self::C), new \moodle_url(
                '/local/catquizlab/experiment.php',
                ['id' => $id]
            )) : null,
        ]);
    }

    /**
     * An object in words.
     *
     * @param string $place experiment, run or sitting.
     * @param string|int $name Its name or number.
     * @return string
     */
    protected static function named(string $place, string|int $name): string {
        return get_string('actions:object_' . $place, self::C, $name);
    }

    /**
     * What stands beside a run's state: the step its state calls for, pause, cancel, where it is looked at.
     *
     * @param \stdClass $run The run's record.
     * @param int $failed Its sittings that gave up or are held.
     * @param bool $here Whether this is the run's own page.
     * @return array<string, mixed>
     */
    public static function run(\stdClass $run, int $failed = 0, bool $here = false): array {
        $id = (int) $run->id;
        $of = ['runid' => $id];
        $status = (int) $run->status;
        $allowed = registry::allowed_actions($status);
        $plays = in_array($status, [registry::STATUS_READY, registry::STATUS_RUNNING], true);
        $held = circuit_breaker::is_held($run);
        $paused = $plays && !$held && !empty(json_decode((string) ($run->manifestjson ?? ''), true)['lifecycle']['paused']);
        $repair = static fn(string $about = ''): \moodle_url => \local_catquizlab\output\diagnosis_page::url(
            repair_plan::RUN,
            $id,
            $about
        );
        $back = ['returnurl' => self::here()];

        return self::bar(self::named('run', $id), [
            $allowed['start'] ? self::post('runs:start', get_string('action:startrun', self::C), $of, 'primary') : null,
            $allowed['provision'] ? self::post('runs:provision', get_string('action:provision', self::C), $of, 'primary') : null,
            $held
                ? self::link('resetcircuit', get_string('actions:releasehold', self::C), $repair('resetcircuit'), 'primary') : null,
            // Read first: the run's warnings and errors, over its whole life (#131).
            $held ? self::link('heldlog', get_string('circuit:showdetail', self::C), new \moodle_url(
                '/local/catquizlab/logs.php',
                $of + ['severity' => log_view::WARNING, 'hours' => 0]
            )) : null,
            $allowed['recheck'] ? self::post('runs:recheck', get_string('action:recheck', self::C), $of) : null,
            $paused ? self::post('operations:resumerun', get_string('actions:unpause', self::C), $of + $back, 'primary') : null,
            $status === registry::STATUS_CANCELLED
                ? self::post('runs:resumerun', get_string('action:resumerun', self::C), $of, 'primary') : null,
            $failed > 0 && !$held && $status !== registry::STATUS_CANCELLED ? self::link('cases', get_string(
                'actions:cases',
                self::C,
                $failed
            ), $repair('requeuefailed'), 'primary') : null,
            $plays && !$paused && !$held
                ? self::post('operations:pauserun', get_string('actions:pause', self::C), $of + $back) : null,
            $allowed['cancel'] ? self::link('cancel', get_string('actions:cancel', self::C), $repair('cancel')) : null,
            $here ? null : self::link('details', get_string('actions:details', self::C), new \moodle_url(
                '/local/catquizlab/runs.php',
                $of
            )),
            self::link('diagnosis', get_string('actions:repair', self::C), $repair()),
            self::link('log', get_string('actions:log', self::C), new \moodle_url(
                '/local/catquizlab/logs.php',
                $of + ['hours' => 0]
            )),
        ], $here ? self::run_more($run) : [], $here ? '' : 'runactions', $id);
    }

    /**
     * What stands behind "More" of a run.
     *
     * @param \stdClass $run The run's record.
     * @return array<int, array<string, mixed>|null>
     */
    protected static function run_more(\stdClass $run): array {
        $id = (int) $run->id;
        $of = ['runid' => $id];
        $allowed = registry::allowed_actions((int) $run->status);
        $files = static fn(string $scope): bool => self::may('debug') && artefact_store::count_in_scope($scope, $id, 0) > 0;

        return [
            $allowed['results'] ? self::link('results', get_string('action:openresults', self::C), new \moodle_url(
                '/local/catquizlab/results.php',
                ['experimentid' => (int) $run->experimentid]
            )) : null,
            self::may('execute') ? self::link('remeasure', get_string('remeasure:open', self::C), new \moodle_url(
                '/local/catquizlab/remeasure.php',
                ['runids[0]' => $id]
            )) : null,
            self::post('runs:queueexport', get_string('runexport:queue', self::C), $of),
            $files(artefact_store::SCOPE_RUN) ? self::post(
                'runs:artefactzip',
                get_string('artefacts:ziprun', self::C),
                $of + ['scope' => artefact_store::SCOPE_RUN]
            ) : null,
            $files(artefact_store::SCOPE_FAILED) ? self::post(
                'runs:artefactzip',
                get_string('artefacts:zipfailed', self::C),
                $of + ['scope' => artefact_store::SCOPE_FAILED]
            ) : null,
            $allowed['reproduce'] ? self::post('runs:reproduce', get_string('action:reproduce', self::C), $of) : null,
            $allowed['reset'] ? self::post('runs:resetrerun', get_string('action:resetrerun', self::C), $of, 'danger') : null,
            $allowed['reset'] ? self::link(
                'reset',
                get_string('actions:reset', self::C),
                \local_catquizlab\output\diagnosis_page::url(repair_plan::RUN, $id, 'reset')
            ) : null,
            self::post('runs:delete', get_string('purge:deleterun', self::C), $of, 'danger'),
            self::post('runs:deletedeep', get_string('purge:deleterundeep', self::C), $of + ['force' => 1], 'danger'),
        ];
    }

    /**
     * "More" of a run on its own, for whoever opens it.
     *
     * @param \stdClass $run The run's record.
     * @return array<string, mixed>
     */
    public static function more_of_run(\stdClass $run): array {
        return self::bar(self::named('run', (int) $run->id), self::run_more($run));
    }

    /**
     * The bar of a sitting.
     *
     * @param \stdClass $sitting id, runid, status.
     * @param string $code Its state's code (attempt_scheduler::state_in_words()).
     * @param bool $restartable Whether its run lets a sitting start again.
     * @param bool $here Whether it is looked at on its own already.
     * @return array<string, mixed>
     */
    public static function sitting(\stdClass $sitting, string $code, bool $restartable, bool $here = false): array {
        $id = (int) $sitting->id;
        $of = ['attemptid' => $id];
        $status = (int) $sitting->status;
        $failed = $status === attempt_scheduler::STATUS_FAILED;
        $files = self::may('debug') && artefact_store::list_for_attempt($id) !== [];

        return self::bar(self::named('sitting', $id), [
            $failed ? self::post('runs:requeueattempt', get_string('actions:requeue', self::C), $of) : null,
            $failed && $restartable
                ? self::post('runs:restartattempt', get_string('actions:restart', self::C), $of, 'danger') : null,
            $code === completion_contract::TECHNICAL && self::may('execute') ? self::link(
                'remeasure',
                get_string('remeasure:openone', self::C),
                new \moodle_url('/local/catquizlab/remeasure.php', $of)
            ) : null,
            in_array($status, [attempt_scheduler::STATUS_QUEUED, attempt_scheduler::STATUS_RUNNING], true)
                ? self::post('runs:stopattempt', get_string('actions:stopsitting', self::C), $of, 'danger') : null,
            $here ? null : self::link('details', get_string('actions:details', self::C), new \moodle_url(
                '/local/catquizlab/runs.php',
                ['runid' => (int) $sitting->runid] + $of,
                'catquizlab-sittings'
            )),
            self::link('diagnosis', get_string('actions:repair', self::C), \local_catquizlab\output\diagnosis_page::url(
                repair_plan::SITTING,
                $id
            )),
            self::link('log', get_string('actions:log', self::C), new \moodle_url('/local/catquizlab/logs.php', [
                'runid' => (int) $sitting->runid] + $of + ['hours' => 0])),
            $files ? self::post('runs:artefactzip', get_string('artefacts:zipattempt', self::C), ['runid' => (int) $sitting->runid,
                'scope' => artefact_store::SCOPE_ATTEMPT] + $of) : null,
        ]);
    }

    /**
     * This page as a local address, for an action to come back to; '' where the request is no page (a poll).
     *
     * @return string
     */
    protected static function here(): string {
        global $PAGE;

        return defined('AJAX_SCRIPT') && AJAX_SCRIPT || !$PAGE->has_set_url() ? '' : $PAGE->url->out_as_local_url(false);
    }

    /**
     * A bar as HTML.
     *
     * @param mixed[] $bar One of the bars above.
     * @return string
     */
    public static function render(array $bar): string {
        global $OUTPUT;

        return (string) $OUTPUT->render_from_template('local_catquizlab/object_actions', $bar);
    }
}
