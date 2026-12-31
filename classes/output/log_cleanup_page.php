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

use html_writer;
use local_catquizlab\form\log_cleanup_form;
use local_catquizlab\local\log_cleanup;
use local_catquizlab\local\mass_chain;

/**
 * The page "Delete log entries of the simulation".
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class log_cleanup_page {
    /** @var string The component. */
    protected const C = 'local_catquizlab';

    /**
     * The page for what was asked.
     *
     * @param log_cleanup_form $form The question.
     * @param int $before Up to when, or 0 where nothing was asked.
     * @param string[] $kinds The kinds asked for.
     */
    public function __construct(
        /** @var log_cleanup_form The question. */
        protected log_cleanup_form $form,
        /** @var int Up to when, or 0. */
        protected int $before,
        /** @var string[] The kinds. */
        protected array $kinds
    ) {
    }

    /**
     * The page.
     *
     * @return string
     */
    public function render(): string {
        global $OUTPUT;

        return $OUTPUT->heading(get_string('logcleanup:heading', self::C), 2)
            . html_writer::tag('p', get_string('logcleanup:explain', self::C))
            . html_writer::tag('p', get_string('logcleanup:kept', self::C))
            . $this->form->render()
            . $this->found()
            . $this->earlier()
            . $this->usage();
    }

    /**
     * How many there are, and the confirmation.
     *
     * @return string
     */
    protected function found(): string {
        global $OUTPUT;

        if ($this->before <= 0) {
            return '';
        }
        $counts = log_cleanup::count($this->before, $this->kinds);
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm w-auto';
        $table->attributes['data-region'] = 'catquizlab-logcleanup-found';
        $table->caption = get_string('logcleanup:found', self::C, userdate($this->before));
        $table->head = [get_string('logcleanup:kinds', self::C), get_string('logcleanup:entries', self::C)];
        foreach ($counts as $kind => $n) {
            $row = new \html_table_row([get_string('logcleanup:kind_' . $kind, self::C), $this->number($n)]);
            $row->attributes['data-kind'] = $kind;
            $table->data[] = $row;
        }
        $total = array_sum($counts);
        $html = accessible_table::render($table);
        if ($total === 0) {
            return $html . $OUTPUT->notification(get_string('logcleanup:nothing', self::C), \core\output\notification::NOTIFY_INFO);
        }
        $hidden = '';
        foreach (['delete' => 1, 'sesskey' => sesskey(), 'before' => $this->before] as $name => $value) {
            $hidden .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }
        foreach (array_keys(array_filter($counts)) as $kind) {
            $hidden .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'kinds[]', 'value' => $kind]);
        }

        return $html . html_writer::tag(
            'form',
            $hidden . html_writer::tag('p', get_string('logcleanup:final', self::C))
                . html_writer::tag('button', get_string('logcleanup:delete', self::C, $this->number($total)), [
                    'type' => 'submit', 'class' => 'btn btn-danger', 'data-action' => 'catquizlab-logcleanup']),
            ['method' => 'post', 'action' => (new \moodle_url('/local/catquizlab/logcleanup.php'))->out(false),
                'class' => 'border rounded p-3 mb-4']
        );
    }

    /**
     * The cleanups there were and how far they are.
     *
     * @return string
     */
    protected function earlier(): string {
        $rows = log_cleanup::earlier();
        if ($rows === []) {
            return '';
        }
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->attributes['data-region'] = 'catquizlab-logcleanup-earlier';
        $table->caption = get_string('logcleanup:earlier', self::C);
        $table->head = [get_string('logcleanup:when', self::C), get_string('logcleanup:who', self::C),
            get_string('logcleanup:before', self::C), get_string('logcleanup:deleted', self::C),
            get_string('logcleanup:state', self::C)];
        $format = get_string('strftimedatetimeshort', 'langconfig');
        foreach ($rows as $row) {
            $user = \core_user::get_user((int) $row->userid);
            $each = [];
            foreach ((array) ($row->carry['deleted'] ?? []) as $kind => $n) {
                $each[] = get_string('logcleanup:kind_' . $kind, self::C) . ': ' . $this->number((int) $n);
            }
            $table->data[] = [
                userdate((int) $row->timecreated, $format),
                $user instanceof \stdClass ? s(fullname($user)) : '–',
                userdate((int) $row->data['before'], $format),
                get_string('logcleanup:progress', self::C, (object) ['done' => $this->number((int) $row->done),
                    'total' => $this->number((int) $row->total)]) . ($each === [] ? ''
                        : html_writer::div(implode('<br>', $each), 'small text-muted')),
                get_string('logcleanup:state_' . $row->state, self::C)
                    . ($row->state === mass_chain::FAILED ? html_writer::div(s((string) $row->error), 'small text-danger') : ''),
            ];
        }

        return accessible_table::render($table);
    }

    /**
     * What the tables take up, and how the space is given back.
     *
     * @return string
     */
    protected function usage(): string {
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->attributes['data-region'] = 'catquizlab-logcleanup-usage';
        $table->caption = get_string('logcleanup:usage', self::C);
        $table->head = [get_string('logcleanup:table', self::C), get_string('logcleanup:rows', self::C),
            get_string('logcleanup:size', self::C), get_string('logcleanup:free', self::C),
            get_string('logcleanup:statement', self::C)];
        foreach (log_cleanup::usage() as $name => $use) {
            $table->data[] = [s($name), $this->number($use['rows']), display_size($use['bytes']),
                $use['free'] > 0 ? display_size($use['free']) : '–', html_writer::tag('code', s($use['statement']))];
        }

        return accessible_table::render($table) . html_writer::tag('p', get_string('logcleanup:statementexplain', self::C));
    }

    /**
     * A whole number as the reader's language writes it.
     *
     * @param int $n The number.
     * @return string
     */
    protected function number(int $n): string {
        return number_format($n, 0, get_string('decsep', 'langconfig'), get_string('thousandssep', 'langconfig'));
    }
}
