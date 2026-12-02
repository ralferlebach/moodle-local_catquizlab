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

/**
 * Callbacks for local_catquizlab.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Render the CAT experiment suite button into the navbar.
 *
 * Moodle concatenates the output of every plugin's *_render_navbar_output
 * callback into the same navbar region, so implementing this callback places
 * our button directly alongside the engine's CATQUIZ button. It is shown only
 * to users who may manage the suite; everyone else sees nothing.
 *
 * @param \renderer_base $renderer The page renderer (unused, part of the callback signature).
 * @return string HTML for the navbar, or an empty string when the button must not appear.
 */
function local_catquizlab_render_navbar_output(\renderer_base $renderer): string {
    unset($renderer);

    if (!isloggedin() || isguestuser()) {
        return '';
    }
    if (!has_capability('local/catquizlab:manage', \context_system::instance())) {
        return '';
    }

    $url = new moodle_url('/local/catquizlab/index.php');
    $label = get_string('navbarbutton', 'local_catquizlab');

    // Icon-only button: a cat glyph. The label is kept as the accessible name
    // (title + aria-label) so the control stays usable without visible text.
    $icon = \html_writer::tag('i', '', [
        'class'       => 'icon fa fa-cat fa-fw',
        'aria-hidden' => 'true',
    ]);

    return \html_writer::div(
        \html_writer::link($url, $icon, [
            'class'      => 'nav-link',
            'role'       => 'button',
            'id'         => 'local-catquizlab-navbarbutton',
            'title'      => $label,
            'aria-label' => $label,
        ]),
        'popover-region icon-no-margin'
    );
}

/**
 * Serve files from the plugin's export file area.
 *
 * @param stdClass $course The course.
 * @param stdClass $cm The course module.
 * @param context $context The context.
 * @param string $filearea The file area.
 * @param array $args The remaining path arguments.
 * @param bool $forcedownload Whether to force download.
 * @param array $options Serving options.
 * @return bool False when the file is not served.
 */
function local_catquizlab_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []): bool {
    if ($context->contextlevel !== CONTEXT_SYSTEM || $filearea !== 'export') {
        return false;
    }
    require_login();
    require_capability('local/catquizlab:view', $context);
    // These files are exports of results; whoever may not download an export from the results page may not
    // fetch one here either (#121).
    require_capability('local/catquizlab:export', $context);

    $filename = array_pop($args);
    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'local_catquizlab', 'export', 0, '/', $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }
    send_stored_file($file, 0, 0, $forcedownload, $options);
    return true;
}

/**
 * The worker limit or its cap was changed in the admin settings: note it and drain (#124).
 *
 * @return void
 */
function local_catquizlab_capacity_updated(): void {
    \local_catquizlab\local\worker_capacity::note_change();
    // The database's readiness for the new number of worker slots (#182 AK06): a hint after the change, never a block.
    try {
        $findings = \local_catquizlab\local\db_readiness::evaluate(
            \local_catquizlab\local\db_readiness::facts(),
            ['workers' => \local_catquizlab\local\worker_capacity::configured()]
        );
        $warns = array_column(array_filter($findings, static fn(array $f): bool => $f['status'] !== 'ok'
            && $f['status'] !== 'na' && in_array($f['key'], ['connections', 'coverage', 'hostmemory'], true)), 'text');
        if ($warns !== []) {
            \core\notification::warning(get_string('dbready:capacitywarn', 'local_catquizlab', implode(' ', $warns)));
        }
    } catch (\Throwable $e) {
        // A readiness that cannot be read is said on the readiness check, not here: the setting is saved regardless.
        debugging('Database readiness after a capacity change: ' . $e->getMessage(), DEBUG_DEVELOPER);
    }
}

/**
 * Performance checks of this plugin (#182): the database readiness, read-only.
 *
 * @return \core\check\check[]
 */
function local_catquizlab_performance_checks(): array {
    return [new \local_catquizlab\check\db_readiness()];
}
