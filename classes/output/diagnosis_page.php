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

namespace local_catquizlab\output;

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\recovery_advisor;
use local_catquizlab\local\repair_plan;
use local_catquizlab\local\run_registry;

/**
 * "Diagnosis and repair" of one place: what is wrong, what could be done, what it reaches. Opening it changes nothing.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class diagnosis_page {
    /** @var string Component name for strings. */
    protected const C = 'local_catquizlab';

    /** @var string[] Actions whose cause names what they look for, not what was found. */
    protected const SOUGHT = ['resetallheld', 'reap', 'releaseorphans', 'requeuefailed', 'requeueincomplete', 'remeasure'];

    /** @var string[] Actions that take something away. */
    protected const DESTRUCTIVE = ['cleanscales', 'restartstopped', 'restartattempt', 'stopattempt', 'cancel', 'reset'];

    /** @var string The place, one of repair_plan's. */
    public string $place;

    /** @var int The object at that place. */
    public int $id;

    /** @var int Its run, or 0. */
    public int $runid;

    /** @var int Its experiment, or 0. */
    public int $experimentid;

    /**
     * The page of the narrowest object that is named and exists.
     *
     * @param int $experimentid The experiment, or 0.
     * @param int $runid The run, or 0.
     * @param int $attemptid The sitting, or 0.
     */
    public function __construct(int $experimentid = 0, int $runid = 0, int $attemptid = 0) {
        global $DB;

        if ($attemptid > 0) {
            $runid = (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $attemptid], MUST_EXIST);
        }
        if ($runid > 0) {
            $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid], MUST_EXIST);
        } else if ($experimentid > 0) {
            $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid], 'id', MUST_EXIST);
        }
        $this->experimentid = $experimentid;
        $this->runid = $runid;
        [$this->place, $this->id] = match (true) {
            $attemptid > 0 => [repair_plan::SITTING, $attemptid],
            $runid > 0 => [repair_plan::RUN, $runid],
            $experimentid > 0 => [repair_plan::EXPERIMENT, $experimentid],
            default => [repair_plan::SITE, 0],
        };
    }

    /**
     * The address of the page for an object.
     *
     * @param string $place The place.
     * @param int $id The object.
     * @param string $action The action in question, shown first.
     * @return \moodle_url
     */
    public static function url(string $place, int $id = 0, string $action = ''): \moodle_url {
        $name = [repair_plan::EXPERIMENT => 'experimentid', repair_plan::RUN => 'runid', repair_plan::SITTING => 'attemptid'];

        return new \moodle_url(
            '/local/catquizlab/diagnosis.php',
            (isset($name[$place]) ? [$name[$place] => $id] : []) + ($action === '' ? [] : ['about' => $action])
        );
    }

    /**
     * Let an action through only when it confirms what this page showed; anything else is shown first.
     *
     * Asked by the pages that carry the actions out, before anything else: an old address, a button elsewhere or a
     * confirmation of what has changed meanwhile ends on the page, with nothing done. Who may not carry it out is refused
     * as such: a confirmation holds for the person it was shown to, and to somebody else nothing has changed.
     *
     * @param string $action The action asked for; one that needs no plan goes through.
     * @param int $id The object it names.
     * @return void
     */
    public static function require_shown(string $action, int $id): void {
        if (!isset(repair_plan::GATED[$action])) {
            return;
        }
        $shown = optional_param('shown', '', PARAM_ALPHANUM);
        $confirmed = optional_param('confirm', 0, PARAM_BOOL);
        if ($confirmed) {
            require_capability('local/catquizlab:execute', \context_system::instance());
        }
        if ($confirmed && data_submitted() && repair_plan::is_shown($action, $id, $shown)) {
            return;
        }
        redirect(
            self::url(repair_plan::GATED[$action][0], $id, $action),
            $shown === '' ? '' : get_string('repair:changed', self::C),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    /**
     * Where the object itself is shown.
     *
     * @return \moodle_url
     */
    public function back(): \moodle_url {
        return new \moodle_url('/local/catquizlab/runs.php', match ($this->place) {
            repair_plan::SITTING => ['runid' => $this->runid, 'attemptid' => $this->id],
            repair_plan::RUN => ['runid' => $this->id],
            repair_plan::EXPERIMENT => ['experimentid' => $this->id],
            default => [],
        });
    }

    /**
     * What the page is about, in words.
     *
     * @return string
     */
    protected function object(): string {
        global $DB;

        if ($this->place === repair_plan::SITE) {
            return get_string('repair:place_site', self::C);
        }
        $name = format_string(
            (string) $DB->get_field('local_catquizlab_experiment', 'name', ['id' => $this->experimentid]),
            true,
            ['escape' => false]
        );

        return get_string('repair:place_' . $this->place, self::C, (object) ['id' => $this->id, 'run' => $this->runid,
            'experiment' => $name]);
    }

    /**
     * How the object stands, in a line.
     *
     * @return string
     */
    protected function state(): string {
        global $DB;

        if ($this->place === repair_plan::SITTING) {
            $row = $DB->get_record('local_catquizlab_attempt', ['id' => $this->id], '*', MUST_EXIST);

            return attempt_scheduler::state_in_words($row, \local_catquizlab\local\attempt_history::of_attempt($this->id))['label'];
        }
        if ($this->place === repair_plan::RUN) {
            $run = $DB->get_record('local_catquizlab_run', ['id' => $this->id], '*', MUST_EXIST);

            return run_registry::describe($run)['statuslabel'];
        }

        return $this->place === repair_plan::EXPERIMENT
            ? trim((\local_catquizlab\local\experiment_status::snapshot($this->id)['label'] ?? '')) : '';
    }

    /**
     * Everything the page says.
     *
     * @param string $about The action somebody came for, or ''.
     * @return array<string, mixed>
     */
    public function context(string $about = ''): array {
        $may = has_capability('local/catquizlab:execute', \context_system::instance());
        $findings = [];
        $quiet = [];
        foreach (repair_plan::of($this->place, $this->id, $about) as $f) {
            $name = get_string('repair:action_' . $f['action'], self::C);
            if ($f['affected'] === 0 && $f['action'] !== $about) {
                // What it looks for, said where there is none of it, would read as a finding.
                $quiet[] = ['name' => $name, 'why' => in_array($f['action'], self::SOUGHT, true) || $f['cause'] === ''
                    ? trim(get_string('repair:cause_none', self::C) . ' ' . ($f['last'] ?? '')) : $f['cause']];
                continue;
            }
            $refused = $f['refused'];
            if ($f['action'] === 'cleanscales' && !has_capability('local/catquizlab:purge', \context_system::instance())) {
                $refused = get_string('repair:refused_purge', self::C);
            }
            $more = $f['affected'] - count($f['objects']);
            $findings[] = [
                'action' => $f['action'], 'name' => $name, 'current' => $f['action'] === $about,
                'none' => $f['affected'] === 0,
                'affected' => get_string('repair:n_' . $f['unit'], self::C, $f['affected']),
                'objects' => implode(', ', $f['objects'])
                    . ($more > 0 && $f['objects'] !== [] ? ' ' . get_string('repair:andmore', self::C, $more) : ''),
                'cause' => $f['cause'] !== '' ? $f['cause'] : get_string($f['affected'] > 0 ? 'repair:cause_unrecorded'
                    : 'repair:cause_none', self::C),
                'effect' => get_string('repair:effect_' . $f['action'], self::C),
                'kept' => get_string('repair:kept_' . $f['action'], self::C),
                'left' => array_map(static fn(array $l): array => ['text' => $l['n'] . ' × ' . $l['why']], $f['left']),
                'hasleft' => $f['left'] !== [],
                'last' => $f['last'] ?? '',
                'refused' => $refused,
                'can' => $may && $refused === '' && $f['affected'] > 0,
                'own' => $f['own'], 'link' => $f['own'] && $f['params'] === [], 'note' => $f['note'] ?? false,
                'button' => $f['own'] ? get_string('repair:openpreview', self::C, $name)
                    : get_string('repair:confirm', self::C, (object) ['name' => $name,
                        'n' => get_string('repair:n_' . $f['unit'], self::C, $f['affected'])]),
                'url' => $f['url'],
                'params' => array_map(
                    static fn(int|string $k, mixed $v): array => ['name' => $k, 'value' => $v],
                    array_keys($f['params']),
                    $f['params']
                ),
                'destructive' => in_array($f['action'], self::DESTRUCTIVE, true),
            ];
        }
        // What somebody came for stands first.
        usort($findings, static fn(array $a, array $b): int => $b['current'] <=> $a['current']);
        $advice = $this->place === repair_plan::SITE || $this->place === repair_plan::EXPERIMENT
            ? recovery_advisor::advise($this->experimentid) : null;

        $apart = in_array($about, repair_plan::APART, true);

        return ['place' => $this->place, 'object' => $this->object(), 'heading' => $apart
            ? get_string('repair:headingapart', self::C, (object) ['name' => get_string('repair:action_' . $about, self::C),
                'object' => $this->object()])
            : get_string('repair:heading', self::C, $this->object()), 'state' => $this->state(), 'findings' => $findings,
            'hasfindings' => $findings !== [], 'quiet' => $quiet, 'hasquiet' => $quiet !== [], 'may' => $may,
            'problem' => (string) ($advice['problem'] ?? ''), 'backurl' => $this->back()->out(false),
            'levels' => $this->levels(), 'logurl' => (new \moodle_url('/local/catquizlab/logs.php', $this->logs()))->out(false),
            'asof' => userdate(time(), get_string('strftimetime24', 'langconfig'))];
    }

    /**
     * The log of exactly this object, with every id it has.
     *
     * @return array<string, int>
     */
    protected function logs(): array {
        return array_filter(['experimentid' => $this->experimentid, 'runid' => $this->runid,
            'attemptid' => $this->place === repair_plan::SITTING ? $this->id : 0]) + ['hours' => 0];
    }

    /**
     * The places above this one, each with its own diagnosis.
     *
     * @return array<int, array{name: string, url: string}>
     */
    protected function levels(): array {
        $out = [];
        $places = [
            repair_plan::SITE => 0,
            repair_plan::EXPERIMENT => $this->experimentid,
            repair_plan::RUN => $this->runid,
        ];
        foreach ($places as $place => $id) {
            if ($place === $this->place) {
                break;
            }
            $above = new self($place === repair_plan::EXPERIMENT ? $id : 0, $place === repair_plan::RUN ? $id : 0);
            $out[] = ['name' => $above->object(), 'url' => self::url($place, $id)->out(false)];
        }

        return $out;
    }

    /**
     * The page.
     *
     * @param string $about The action somebody came for, or ''.
     * @return string
     */
    public function render(string $about = ''): string {
        global $OUTPUT;

        return (string) $OUTPUT->render_from_template('local_catquizlab/diagnosis', $this->context($about));
    }
}
