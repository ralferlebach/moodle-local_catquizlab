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

use html_writer;

/**
 * The database readiness findings as a table (#182 AK06): status in words and as a badge, the finding in full.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class db_readiness_view {
    /** @var array<string, string> Badge class by status. */
    protected const BADGES = ['ok' => 'bg-success text-white', 'warn' => 'bg-warning text-dark',
        'unknown' => 'bg-secondary text-dark',
        'na' => 'bg-light text-dark'];

    /**
     * The findings as HTML.
     *
     * @param mixed[] $facts As db_readiness::facts().
     * @param mixed[] $findings As db_readiness::evaluate().
     * @return string
     */
    public static function render(array $facts, array $findings): string {
        $component = 'local_catquizlab';
        $rows = '';
        foreach ($findings as $f) {
            $label = get_string('dbready:status_' . $f['status'], $component);
            $cells = html_writer::tag('td', html_writer::span($label, 'badge ' . self::BADGES[$f['status']]))
                . html_writer::tag('td', s($f['text']), ['class' => 'text-break']);
            $rows .= html_writer::tag('tr', $cells, ['data-status' => $f['status'], 'data-key' => $f['key']]);
        }
        $intro = get_string('dbready:intro', $component, (object) ['family' => s($facts['family'] ?? ''),
            'version' => s($facts['version'] ?? ''), 'time' => userdate((int) ($facts['time'] ?? time()))]);

        $stale = !empty($facts['stale']);
        $intro .= ' ' . html_writer::span(
            get_string($stale ? 'dbready:stale' : 'dbready:current', $component),
            'badge ' . self::BADGES[$stale ? 'warn' : 'ok'],
            ['data-region' => 'catquizlab-dbreadiness-age', 'data-stale' => (int) $stale]
        );

        return html_writer::div(
            html_writer::tag('h4', get_string('dbready:heading', $component), ['class' => 'h6'])
                . html_writer::tag('p', $intro, ['class' => 'small text-muted'])
                // In its own scrolling box, its findings wrapping: at 320 px the table was up to 42 px wider than the
                // page on Moodle 5 (Boost of 5.x, CI 0.7.94 and 0.7.95: experiments_resume.spec.js), and the whole
                // page scrolled sideways.
                . html_writer::div(html_writer::tag('table', html_writer::tag('tbody', $rows), ['class' => 'table table-sm',
                    'aria-label' => get_string('dbready:heading', $component)]), 'table-responsive', ['tabindex' => '0',
                    'role' => 'region', 'aria-label' => get_string('dbready:heading', $component)]),
            'catquizlab-dbreadiness',
            ['data-region' => 'catquizlab-dbreadiness', 'data-overall' => \local_catquizlab\local\db_readiness::overall($findings)]
        );
    }

    /**
     * The button that reads the database again: a form of its own, sent by POST, because what it reads is kept (#199).
     *
     * @param \moodle_url $back The page to come back to.
     * @return string
     */
    public static function refresh_button(\moodle_url $back): string {
        $hidden = '';
        $fields = ['action' => 'dbrefresh', 'sesskey' => sesskey(), 'returnurl' => $back->out_as_local_url(false)];
        foreach ($fields as $name => $value) {
            $hidden .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }

        return html_writer::tag(
            'form',
            $hidden . html_writer::tag('button', get_string('dbready:refresh', 'local_catquizlab'), ['type' => 'submit',
                'class' => 'btn btn-link p-0', 'data-action' => 'catquizlab-dbrefresh']),
            ['method' => 'post', 'action' => (new \moodle_url('/local/catquizlab/operations.php'))->out(false), 'class' => 'mb-3']
        );
    }

    /**
     * The findings for the configured workers and the line, folded (#199 AK04): the settings stand there at once, and what
     * the planning costs is paid by whoever opens it. Without JavaScript a link opens it.
     *
     * @param int $workers The configured workers.
     * @param bool $open Whether to make it now.
     * @return string
     */
    public static function folded(int $workers, bool $open): string {
        $settings = new \moodle_url('/local/catquizlab/index.php', ['tab' => 'settings']);
        $summary = get_string('dbready:forconcurrency', 'local_catquizlab', $workers);
        $content = $open ? self::site() : html_writer::div(
            html_writer::tag('noscript', html_writer::link(new \moodle_url($settings, ['show' => 'dbready']), $summary)),
            '',
            ['data-section' => 'dbready', 'data-section-id' => 0, 'aria-live' => 'polite']
        );

        return html_writer::tag(
            'details',
            html_writer::tag('summary', $summary) . html_writer::div($content, 'mt-2')
                . self::refresh_button(new \moodle_url($settings, ['show' => 'dbready'])),
            ['class' => 'mt-4', 'data-region' => 'catquizlab-dbreadiness-fold'] + ($open ? ['open' => 'open'] : [])
        );
    }

    /**
     * The findings for the site's plan.
     *
     * @return string
     */
    public static function site(): string {
        return self::render(
            \local_catquizlab\local\db_readiness::facts(),
            \local_catquizlab\local\db_readiness::site_findings()
        );
    }
}
