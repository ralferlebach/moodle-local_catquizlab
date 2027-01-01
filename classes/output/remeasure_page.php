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
use local_catquizlab\local\global_control;
use local_catquizlab\local\mass_chain;
use local_catquizlab\local\reason_catalog;
use local_catquizlab\local\remeasure;
use local_catquizlab\local\run_labels;

/**
 * The page on which sittings without a result are chosen to be measured again (#215): what there is, what is eligible, what
 * stands in the way of the others, the confirmation, and what came of earlier ones.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class remeasure_page {
    /** @var string Component name for strings. */
    protected const C = 'local_catquizlab';

    /** @var int Sittings per page of the list. */
    public const PERPAGE = 50;

    /** @var array<mixed> What the choice comes to (remeasure::assess()). */
    protected array $found;

    /**
     * A page for a choice.
     *
     * @param mixed[] $choice The choice (remeasure::choice()).
     * @param int $page The page of the list.
     */
    public function __construct(
        /** @var mixed[] The choice. */
        protected array $choice,
        /** @var int The page of the list. */
        protected int $page = 0
    ) {
        $this->found = remeasure::assess($choice);
    }

    /**
     * The page's address for a choice.
     *
     * @param mixed[] $choice The choice.
     * @return \moodle_url
     */
    public static function url(array $choice): \moodle_url {
        $params = ['experimentid' => $choice['experimentid']];
        if ($choice['attemptid'] > 0) {
            $params['attemptid'] = $choice['attemptid'];
        }
        foreach (array_values($choice['runids']) as $i => $runid) {
            $params["runids[{$i}]"] = $runid;
        }
        foreach ($choice['kinds'] === remeasure::KINDS ? [] : $choice['kinds'] as $i => $kind) {
            $params["kinds[{$i}]"] = $kind;
        }

        return new \moodle_url('/local/catquizlab/remeasure.php', $params);
    }

    /**
     * What a confirmation came to, for the reader.
     *
     * @param mixed[] $done As remeasure::accept() answers.
     * @return array{0: string, 1: string} The text and the notification's type.
     */
    public static function answer(array $done): array {
        if ($done['changed']) {
            return [get_string('remeasure:accepted', self::C, $done['approved']), \core\output\notification::NOTIFY_SUCCESS];
        }
        $key = 'remeasure:not_' . $done['reason'];
        $text = get_string_manager()->string_exists($key, self::C) ? get_string($key, self::C, $done['approved'])
            : (get_string_manager()->string_exists('global:refused_' . $done['reason'], self::C)
                ? get_string('global:refused_' . $done['reason'], self::C) : $done['reason']);

        return [$text, $done['ok'] ? \core\output\notification::NOTIFY_INFO : \core\output\notification::NOTIFY_WARNING];
    }

    /**
     * A code in words: why a sitting is not eligible, or was refused.
     *
     * @param string $why The code.
     * @return string
     */
    public static function why(string $why): string {
        $key = 'remeasure:why_' . $why;

        return get_string_manager()->string_exists($key, self::C) ? get_string($key, self::C) : $why;
    }

    /**
     * The page.
     *
     * @return string
     */
    public function render(): string {
        global $OUTPUT;

        $html = $OUTPUT->heading(get_string('remeasure:heading', self::C), 2);
        $html .= html_writer::tag('p', get_string('remeasure:explain', self::C));
        if ($this->found['runs'] === []) {
            return $html . $OUTPUT->notification(get_string('remeasure:nothing', self::C), \core\output\notification::NOTIFY_INFO);
        }

        return $html . $this->counts() . $this->choices() . $this->cases() . $this->confirmation() . $this->earlier();
    }

    /**
     * Every sitting of the choice, counted once.
     *
     * @return string
     */
    protected function counts(): string {
        $items = '';
        foreach ($this->found['totals'] as $class => $n) {
            if ($n === 0 && in_array($class, ['open', 'cancelled', 'closed', 'decided'], true)) {
                continue;
            }
            $items .= html_writer::tag('dt', get_string('remeasure:class_' . $class, self::C), ['class' => 'col-sm-6 col-lg-4'])
                . html_writer::tag('dd', (string) $n, ['class' => 'col-sm-6 col-lg-8', 'data-count' => $class]);
        }
        $unclear = (int) array_sum(array_intersect_key($this->found['totals'], array_flip(remeasure::UNCLEAR)));

        return html_writer::tag('dl', $items, ['class' => 'row mx-0 mb-2', 'data-region' => 'catquizlab-remeasure-counts'])
            . ($unclear > 0 ? html_writer::tag('p', get_string('remeasure:unclear', self::C, $unclear), ['class' => 'small']) : '');
    }

    /**
     * The runs with something to choose, and the kinds: a form that only reads.
     *
     * @return string
     */
    protected function choices(): string {
        global $DB;

        // Every run of the experiment stays in reach, also after a choice of some.
        $all = remeasure::choice($this->choice['experimentid']);
        $found = $this->choice['runids'] === $all['runids'] && $this->choice['attemptid'] === 0
            && $this->choice['kinds'] === remeasure::KINDS ? $this->found : remeasure::assess($all);
        $labels = run_labels::for_runs(array_map('intval', array_keys($found['runs'])));
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->attributes['data-region'] = 'catquizlab-remeasure-runs';
        $table->caption = get_string('remeasure:runs', self::C);
        $table->head = [get_string('remeasure:choose', self::C), get_string('remeasure:run', self::C),
            get_string('remeasure:ends', self::C), get_string('remeasure:measured', self::C),
            get_string('remeasure:eligible', self::C), get_string('remeasure:obstacles', self::C)];
        $sum = static fn(array $of, callable $say): string => implode('<br>', array_map(
            static fn($key, int $n): string => $n . ' × ' . $say((string) $key),
            array_keys($of),
            $of
        ));
        foreach ($found['runs'] as $runid => $run) {
            if ($run['reasons'] === []) {
                continue;
            }
            ksort($run['generations']);
            $label = $labels[$runid]['label'] ?? '#' . $runid;
            $row = new \html_table_row([
                html_writer::checkbox('runids[]', (string) $runid, in_array($runid, $this->choice['runids'], true), '', [
                    'aria-label' => get_string('remeasure:chooserun', self::C, $label)]),
                html_writer::link($labels[$runid]['runurl'] ?? '#', s($label)),
                $sum($run['reasons'], static fn(string $code): string => s($code === '' ? get_string('remeasure:noreason', self::C)
                    : reason_catalog::label($code))),
                $sum($run['generations'], static fn(string $n): string => get_string('remeasure:measuredtimes', self::C, $n)),
                (string) $run['eligible'],
                $sum($run['blocked'], static fn(string $why): string => s(self::why($why))),
            ]);
            $row->attributes['data-run'] = (string) $runid;
            $row->attributes['data-eligible'] = (string) $run['eligible'];
            $table->data[] = $row;
        }
        if ($table->data === []) {
            return html_writer::tag('p', get_string('remeasure:nocases', self::C), ['data-region' => 'catquizlab-remeasure-none']);
        }
        $kinds = '';
        foreach (remeasure::KINDS as $kind) {
            $kinds .= html_writer::div(html_writer::checkbox(
                'kinds[]',
                $kind,
                in_array($kind, $this->choice['kinds'], true),
                get_string('remeasure:kind_' . $kind, self::C),
                ['class' => 'form-check-input', 'id' => 'catquizlab-remeasure-' . $kind],
                ['class' => 'form-check-label']
            ), 'form-check');
        }
        $one = $this->choice['attemptid'] > 0 ? html_writer::tag('p', get_string('remeasure:one', self::C, (object) [
            'id' => $this->choice['attemptid'],
            'run' => (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $this->choice['attemptid']]),
        ])) : '';

        return $one . html_writer::tag(
            'form',
            html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'experimentid',
                'value' => $this->choice['experimentid']])
            . html_writer::tag('fieldset', html_writer::tag('legend', get_string('remeasure:kinds', self::C), ['class' => 'h6'])
                . $kinds, ['class' => 'mb-2'])
            . accessible_table::render($table)
            . html_writer::tag('button', get_string('remeasure:show', self::C), ['type' => 'submit',
                'class' => 'btn btn-secondary mb-3']),
            ['method' => 'get', 'action' => (new \moodle_url('/local/catquizlab/remeasure.php'))->out(false)]
        );
    }

    /**
     * The chosen sittings one by one, a page at a time.
     *
     * @return string
     */
    protected function cases(): string {
        global $OUTPUT;

        $rows = $this->found['rows'];
        if ($rows === []) {
            return '';
        }
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->attributes['data-region'] = 'catquizlab-remeasure-cases';
        $table->caption = get_string('remeasure:cases', self::C, count($rows));
        $table->head = [get_string('attempt:id', self::C), get_string('remeasure:run', self::C),
            get_string('remeasure:end', self::C), get_string('remeasure:measuredso', self::C),
            get_string('remeasure:verdict', self::C)];
        foreach (array_slice($rows, $this->page * self::PERPAGE, self::PERPAGE) as $row) {
            $table->data[] = [
                html_writer::link(new \moodle_url('/local/catquizlab/logs.php', ['runid' => $row->runid,
                    'attemptid' => $row->id, 'hours' => 0]), (string) $row->id),
                (string) $row->runid,
                s($row->reasoncode === '' ? get_string('remeasure:noreason', self::C) : reason_catalog::label($row->reasoncode)),
                (string) ((int) $row->done + 1),
                $row->why === '' ? get_string('remeasure:yes', self::C) : s(self::why($row->why)),
            ];
        }

        return accessible_table::render($table)
            . $OUTPUT->paging_bar(count($rows), $this->page, self::PERPAGE, self::url($this->choice));
    }

    /**
     * The confirmation, where there is something to confirm and somebody who may.
     *
     * @return string
     */
    protected function confirmation(): string {
        global $OUTPUT;

        $n = $this->found['eligible'];
        if ($n === 0) {
            return $this->found['rows'] === [] ? ''
                : $OUTPUT->notification(get_string('remeasure:not_none-eligible', self::C), \core\output\notification::NOTIFY_INFO);
        }
        if (!has_capability('local/catquizlab:execute', \context_system::instance())) {
            return html_writer::tag('p', get_string('remeasure:mayonlylook', self::C, $n));
        }
        $hold = global_control::hold_reason();
        if ($hold !== '') {
            return $OUTPUT->notification(get_string('global:refused_' . $hold, self::C), \core\output\notification::NOTIFY_WARNING);
        }
        $hidden = '';
        $params = self::url($this->choice)->params() + ['confirm' => 1, 'sesskey' => sesskey(), 'batch' => random_string(20),
            'fingerprint' => $this->found['fingerprint']];
        foreach ($params as $name => $value) {
            $hidden .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }

        return html_writer::tag(
            'form',
            $hidden
            . html_writer::tag('h3', get_string('remeasure:confirmheading', self::C, $n), ['class' => 'h5'])
            . html_writer::tag('p', get_string('remeasure:confirmexplain', self::C))
            . html_writer::label(get_string('remeasure:note', self::C), 'catquizlab-remeasure-note')
            . html_writer::empty_tag('input', ['type' => 'text', 'name' => 'note', 'id' => 'catquizlab-remeasure-note',
                'class' => 'form-control mb-2', 'maxlength' => 255, 'required' => 'required'])
            . html_writer::tag('button', get_string('remeasure:confirm', self::C, $n), ['type' => 'submit',
                'class' => 'btn btn-danger', 'data-action' => 'catquizlab-remeasure']),
            ['method' => 'post', 'action' => (new \moodle_url('/local/catquizlab/remeasure.php'))->out(false),
                'class' => 'border rounded p-3 mb-4', 'data-region' => 'catquizlab-remeasure-confirm']
        );
    }

    /**
     * What was confirmed before, and what came of it.
     *
     * @return string
     */
    protected function earlier(): string {
        global $DB;

        $regular = "a.completionjson LIKE '%\"class\":\"regular\"%'";
        $rows = $DB->get_records_sql(
            "SELECT m.batch, MIN(m.timecreated) AS made, MAX(m.note) AS note, COUNT(1) AS n,
                    SUM(CASE WHEN m.state = 'approved' THEN 1 ELSE 0 END) AS waiting,
                    SUM(CASE WHEN m.state = 'refused' THEN 1 ELSE 0 END) AS refused,
                    SUM(CASE WHEN m.state = 'requeued' AND {$regular} THEN 1 ELSE 0 END) AS regular,
                    SUM(CASE WHEN m.state = 'requeued' AND a.status IN (0, 10, 25) THEN 1 ELSE 0 END) AS inplay
               FROM {local_catquizlab_remeasure} m
               JOIN {local_catquizlab_attempt} a ON a.id = m.attemptid
              WHERE m.experimentid = :experimentid
           GROUP BY m.batch
           ORDER BY MIN(m.timecreated) DESC, m.batch",
            ['experimentid' => $this->choice['experimentid']],
            0,
            20
        );
        if ($rows === []) {
            return '';
        }
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm';
        $table->attributes['data-region'] = 'catquizlab-remeasure-earlier';
        $table->caption = get_string('remeasure:earlier', self::C);
        $table->head = [get_string('remeasure:when', self::C), get_string('remeasure:note', self::C),
            get_string('remeasure:approved', self::C), get_string('remeasure:waiting', self::C),
            get_string('remeasure:refused', self::C), get_string('remeasure:inplay', self::C),
            get_string('remeasure:nowregular', self::C), get_string('remeasure:nowother', self::C)];
        foreach ($rows as $row) {
            $table->data[] = [
                userdate((int) $row->made, get_string('strftimedatetimeshort', 'langconfig')), s((string) $row->note),
                (string) $row->n, (string) $row->waiting, (string) $row->refused, (string) $row->inplay, (string) $row->regular,
                (string) ($row->n - $row->waiting - $row->refused - $row->inplay - $row->regular),
            ];
        }
        $stands = $DB->get_field('local_catquizlab_chain', 'error', ['object' => 'experiment:' . $this->choice['experimentid'],
            'phase' => remeasure::PHASE, 'state' => mass_chain::FAILED], IGNORE_MULTIPLE);

        return accessible_table::render($table) . ($stands === false ? ''
            : html_writer::tag('p', get_string('remeasure:stands', self::C, s((string) $stands)), ['class' => 'text-danger']));
    }
}
