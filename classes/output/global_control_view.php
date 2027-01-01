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

namespace local_catquizlab\output;

use local_catquizlab\local\global_control;

/**
 * The global execution control on the progress page (#194 AK01): state, the work it concerns, and the actions.
 *
 * Rendered on its own, before the progress view and independent of it, so that an experiment whose status cannot be
 * read does not hide the control. Everybody who sees the page sees the state; the actions only somebody with
 * local/catquizlab:operateglobal (system context) — others are told whom to ask. No polling of its own: the page's
 * existing refresh renders it again.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class global_control_view {
    /**
     * The template context.
     *
     * @param bool $canoperate Whether the viewer may change the mode.
     * @return array<string, mixed>
     */
    public static function context(bool $canoperate): array {
        global $DB;

        $component = 'local_catquizlab';
        $o = global_control::overview();
        $op = $o['op'];
        $by = '';
        if ($op && (int) $op->userid > 0) {
            $user = $DB->get_record('user', ['id' => $op->userid], '*', IGNORE_MISSING);
            $by = $user ? fullname($user) : '';
        }
        $url = new \moodle_url('/local/catquizlab/runs.php');
        $interrupted = $o['interrupted'];
        $capacity = \local_catquizlab\local\worker_capacity::effective(time());
        $canresume = $canoperate && in_array($o['mode'], [global_control::PAUSED, global_control::STOPPED,
            global_control::RESUMING], true);
        $stoppable = in_array($o['mode'], [global_control::RUNNING, global_control::PAUSED, global_control::BLOCKED,
            global_control::RESUMING], true) || $o['phase'] === global_control::STOPPING;

        return [
            'phase' => $o['phase'],
            'phaselabel' => get_string('global:phase_' . $o['phase'], $component),
            'phasehelp' => get_string('global:help_' . $o['phase'], $component),
            'alert' => $o['mode'] !== global_control::RUNNING,
            'since' => $op ? userdate((int) $op->timecreated, get_string('strftimedatetimeshort', 'langconfig')) : '',
            'by' => $by,
            'reason' => $op ? (string) $op->reason : '',
            'operror' => $op && $op->state === 'open' ? (string) ($op->error ?? '') : '',
            'playing' => $o['playing'],
            'queued' => $o['queued'],
            'hasinterrupted' => ($interrupted['interrupted'] ?? 0) > 0,
            'interrupted' => (int) ($interrupted['interrupted'] ?? 0),
            'requested' => (int) ($interrupted['requested'] ?? 0),
            'confirmed' => (int) ($interrupted['confirmed'] ?? 0),
            'unsettled' => (int) ($interrupted['unsettled'] ?? 0),
            'canoperate' => $canoperate,
            'canpause' => $canoperate && $o['mode'] === global_control::RUNNING,
            'canstop' => $canoperate && $stoppable,
            'canresume' => $canresume,
            // Why it is not offered: nothing is held, or the state itself is not to be trusted.
            'resumewhy' => $canresume ? '' : ($o['mode'] === global_control::RUNNING ? get_string('system:resumenone', $component)
                : get_string('global:refused_global-blocked', $component)),
            'workers' => get_string('system:workers', $component, (object) [
                'live' => (int) \local_catquizlab\local\worker_registry::summary()['live'],
                'configured' => $capacity['configured'],
            ]),
            'diagnosisurl' => diagnosis_page::url(\local_catquizlab\local\repair_plan::SITE)->out(false),
            'logurl' => (new \moodle_url('/local/catquizlab/logs.php', ['hours' => 24]))->out(false),
            // Open without script too; with it, the part opens in place.
            'operationurl' => (new \moodle_url(
                '/local/catquizlab/runs.php',
                ['operation' => 1],
                'catquizlab-operations'
            ))->out(false),
            'actionurl' => $url->out(false),
            'sesskey' => sesskey(),
        ];
    }

    /**
     * The panel's HTML.
     *
     * @param bool $canoperate Whether the viewer may change the mode.
     * @return string
     */
    public static function render(bool $canoperate): string {
        global $OUTPUT;

        $html = $OUTPUT->render_from_template('local_catquizlab/global_control', self::context($canoperate));

        return is_string($html) ? $html : '';
    }

    /**
     * The global stop's preview and confirmation (#194 AK03), shared by the progress page and the operations page's
     * former "Stop the pipeline": what the stop concerns, and a POST form with the session key.
     *
     * @return string HTML.
     */
    public static function stop_confirmation(): string {
        global $OUTPUT;

        $component = 'local_catquizlab';
        $back = new \moodle_url('/local/catquizlab/runs.php');
        $preview = global_control::stop_preview();
        $out = $OUTPUT->heading(get_string('global:stopheading', $component), 3);
        $out .= \html_writer::tag('p', get_string('global:stopexplain', $component));
        $out .= self::stop_table($preview);
        $out .= \html_writer::start_tag('form', ['method' => 'post', 'action' => $back->out(false),
            'data-action' => 'catquizlab-globalstop-confirm']);
        $out .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        $out .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'globalstop']);
        $out .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'confirm', 'value' => 1]);
        $out .= \html_writer::label(get_string('global:reasonlabel', $component), 'catquizlab-globalstop-reason');
        $out .= \html_writer::empty_tag('input', ['type' => 'text', 'name' => 'reason', 'maxlength' => 255,
            'id' => 'catquizlab-globalstop-reason', 'class' => 'form-control mb-2']);
        $out .= \html_writer::tag(
            'button',
            get_string('global:stopconfirm', $component),
            ['type' => 'submit', 'class' => 'btn btn-danger me-2']
        );
        $out .= \html_writer::link($back, get_string('cancel'), ['class' => 'btn btn-secondary']);
        $out .= \html_writer::end_tag('form');

        return $out;
    }

    /**
     * The global resume's preview and confirmation: what is held, and whether a stop's interruptions are settled.
     *
     * @return string HTML.
     */
    public static function resume_confirmation(): string {
        global $OUTPUT;

        $component = 'local_catquizlab';
        $back = new \moodle_url('/local/catquizlab/runs.php');
        $o = global_control::overview();
        $out = $OUTPUT->heading(get_string('global:resumeheading', $component), 3);
        $out .= \html_writer::tag('p', get_string('global:resumeexplain', $component));
        if (($o['interrupted']['interrupted'] ?? 0) > 0) {
            $out .= \html_writer::tag(
                'p',
                get_string('global:quiet', $component, (object) $o['interrupted']),
                ['data-region' => 'catquizlab-globalresume-quiet']
            );
        }
        // The database's readiness for what the resume lets run (#182): the whole line, as a start judges its own
        // experiment — read only, a hint before the decision, an unknown said as unknown.
        $out .= \local_catquizlab\output\db_readiness_view::render(
            \local_catquizlab\local\db_readiness::facts(),
            \local_catquizlab\local\db_readiness::site_findings()
        );
        $out .= \html_writer::start_tag('form', ['method' => 'post', 'action' => $back->out(false),
            'data-action' => 'catquizlab-globalresume-confirm']);
        $out .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        $out .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'globalresume']);
        $out .= \html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'confirm', 'value' => 1]);
        $out .= \html_writer::label(get_string('global:reasonlabel', $component), 'catquizlab-globalresume-reason');
        $out .= \html_writer::empty_tag('input', ['type' => 'text', 'name' => 'reason', 'maxlength' => 255,
            'id' => 'catquizlab-globalresume-reason', 'class' => 'form-control mb-2']);
        $out .= \html_writer::tag(
            'button',
            get_string('global:resumeconfirm', $component),
            ['type' => 'submit', 'class' => 'btn btn-primary me-2']
        );
        $out .= \html_writer::link($back, get_string('cancel'), ['class' => 'btn btn-secondary']);
        $out .= \html_writer::end_tag('form');

        return $out;
    }

    /**
     * What a global stop would do, as a table a screen reader reads with its headers (#194 AK03).
     *
     * @param mixed[] $preview global_control::stop_preview().
     * @return string HTML.
     */
    public static function stop_table(array $preview): string {
        $component = 'local_catquizlab';
        $table = new \html_table();
        $table->attributes = ['class' => 'table table-sm', 'data-region' => 'catquizlab-globalstop-preview'];
        $table->caption = get_string('global:stoppreview', $component);
        $table->head = [get_string('global:what', $component), get_string('global:count', $component)];
        foreach (['experiments', 'runs', 'running', 'queued', 'workers', 'tasks'] as $key) {
            $table->data[] = [get_string('global:preview_' . $key, $component), (int) $preview[$key]];
        }

        return accessible_table::render($table);
    }
}
