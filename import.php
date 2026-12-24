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
 * Import experiment settings from a JSON file.
 *
 * The uploaded file is untrusted input: it is decoded, its schema is checked
 * and it then goes through the same validation as a definition typed into the
 * editor. Nothing in it names a class, a callback or a path, and an import
 * never starts a sweep or a run by itself.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_catquizlab\form\import_form;
use local_catquizlab\local\experiment_io;

admin_externalpage_setup('local_catquizlab_manage');

$context = context_system::instance();
$component = 'local_catquizlab';
$pageurl = new moodle_url('/local/catquizlab/import.php');
$PAGE->set_url($pageurl);

require_capability('local/catquizlab:edit', $context);

$form = new import_form($pageurl->out(false));

if ($form->is_cancelled()) {
    redirect(new moodle_url('/local/catquizlab/index.php'));
}

$inspection = null;
$archive = null;
$archivedraft = 0;
$archivetoken = '';
$archiveresult = null;

// The second step of an archive import (#195 AK02): the entries chosen, each with its conflict mode, stored once each.
// POST with the session key; the archive is read again from the person's own draft area, not from anything sent.
if (optional_param('action', '', PARAM_ALPHA) === 'storearchive') {
    require_sesskey();
    if (!data_submitted()) {
        throw new moodle_exception('invalidrequest', 'error');
    }
    $archivedraft = required_param('draftitemid', PARAM_INT);
    $archivetoken = required_param('token', PARAM_ALPHANUM);
    $path = \local_catquizlab\local\archive_ui::draft_archive($archivedraft);
    $archive = $path === null ? ['ok' => false, 'error' => 'unreadable', 'entries' => [], 'totals' => []]
        : \local_catquizlab\local\archive_import::inspect($path);
    if ($archive['ok']) {
        // Bound to the preview the person confirmed (#195 AK05): the same archive, targets, offered modes, user and
        // session; otherwise nothing is stored and the new preview below is to be confirmed afresh.
        $confirmation = \local_catquizlab\local\archive_import::confirmed_selection(
            $archive,
            optional_param_array('entry', [], PARAM_ALPHA),
            optional_param('preview', '', PARAM_ALPHANUM),
            (int) $USER->id,
            $archivedraft,
            $archivetoken
        );
        $selected = $confirmation['selected'];
        $partial = count($selected) < count(array_filter($archive['entries'], static fn(array $e): bool => !empty($e['ok'])))
            || count($selected) < count($archive['entries']);
        if (!$confirmation['ok']) {
            \core\notification::error(get_string('import:' . $confirmation['error'], $component));
        } else if ($selected === []) {
            \core\notification::error(get_string('import:nothingchosen', $component));
        } else if ($partial && !optional_param('confirmpartial', 0, PARAM_BOOL)) {
            \core\notification::error(get_string('import:confirmpartialneeded', $component));
        } else {
            $archiveresult = \local_catquizlab\local\archive_import::store(
                $archive['entries'],
                $selected,
                $archivetoken,
                (int) $USER->id
            );
            \local_catquizlab\local\debug_trace::record('ui', 'archive_imported', ['token' => $archivetoken,
                'result' => array_map(static fn(array $r): string => $r['status'], $archiveresult)]);
        }
    }
} else if ($data = $form->get_data()) {
    // Every submission of a form is recorded with what was entered (#90),
    // without the session key and anything that is a password or a token.
    \local_catquizlab\local\debug_trace::record(
        \local_catquizlab\local\debug_trace::UI,
        'import_form_submitted',
        \local_catquizlab\local\debug_trace::submitted((array) $data),
        'ok'
    );
    $filename = (string) $form->get_new_filename('definitionfile');
    $json = '';
    if (\core_text::strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'zip') {
        // An archive (#195): inspected from a temporary copy in a request directory Moodle removes with the request.
        // The same copy the second step reads: from the person's draft area into a request directory, removed with the
        // request (nothing to unlink, nothing left behind).
        $archivedraft = (int) $data->definitionfile;
        $path = \local_catquizlab\local\archive_ui::draft_archive($archivedraft);
        $archive = $path !== null ? \local_catquizlab\local\archive_import::inspect($path)
            : ['ok' => false, 'error' => 'unreadable', 'entries' => [], 'totals' => []];
        $archivetoken = random_string(32);
    } else {
        $json = $form->get_file_content('definitionfile');
    }
    if ($archive !== null) {
        // Shown below; nothing stored in this step.
        $inspection = null;
    } else if (!is_string($json) || $json === '') {
        \core\notification::error(get_string('import:nofile', $component));
    } else {
        $inspection = experiment_io::inspect($json);

        // Storing happens only on the second submit, once the author has seen
        // the preview and chosen how to resolve any name conflict.
        $confirmed = !empty($data->confirmimport);
        if ($inspection['ok'] && $confirmed) {
            $mode = (string) ($data->conflictmode ?? experiment_io::CONFLICT_NEW);
            $targetid = $inspection['conflict']['id'] ?? null;
            try {
                $stored = experiment_io::store($inspection['definition'], $mode, $targetid);
                redirect(
                    new moodle_url('/local/catquizlab/experiment.php', ['id' => $stored['id']]),
                    get_string('notice:imported', $component),
                    null,
                    \core\output\notification::NOTIFY_SUCCESS
                );
            } catch (moodle_exception $e) {
                \core\notification::error($e->getMessage());
            }
        }
    }
}

echo $OUTPUT->header();

// The same frame as every other CatQuizLab page: opening a run used to drop
// the reader out of the process they were in the middle of.
echo \local_catquizlab\output\shell::render('plan', optional_param('experimentid', 0, PARAM_INT));

echo $OUTPUT->heading(get_string('heading:import', $component));

if ($inspection !== null) {
    foreach ($inspection['errors'] as $message) {
        echo $OUTPUT->notification($message, \core\output\notification::NOTIFY_ERROR);
    }
    foreach ($inspection['warnings'] as $message) {
        echo $OUTPUT->notification($message, \core\output\notification::NOTIFY_WARNING);
    }
    foreach ($inspection['migrations'] as $message) {
        echo $OUTPUT->notification($message, \core\output\notification::NOTIFY_INFO);
    }

    if ($inspection['ok']) {
        $definition = $inspection['definition'];
        $preview = $inspection['preview'];

        $table = new html_table();
        $table->attributes['class'] = 'generaltable table-sm w-auto';
        $table->head = [get_string('preview:quantity', $component), get_string('preview:value', $component)];
        $table->data = [
            [get_string('form:name', $component), s((string) ($definition['name'] ?? ''))],
            [get_string('form:tier', $component), s((string) ($definition['tier'] ?? ''))],
            [get_string('form:model', $component), s((string) ($definition['model'] ?? ''))],
            [get_string('form:replications', $component), (int) ($definition['replications'] ?? 1)],
            [get_string('preview:cells', $component), (int) ($preview['cells'] ?? 0)],
            [get_string('preview:runs', $component), (int) ($preview['runs'] ?? 0)],
        ];

        echo $OUTPUT->heading(get_string('heading:importpreview', $component), 3);
        echo \local_catquizlab\output\accessible_table::render($table);

        if ($inspection['conflict'] !== null) {
            $conflict = $inspection['conflict'];
            echo $OUTPUT->notification(
                get_string('import:conflict', $component, (object) [
                    'name' => s($conflict['name']),
                    'runs' => $conflict['runs'],
                ]),
                \core\output\notification::NOTIFY_WARNING
            );
        }
    }
}

if ($archive !== null) {
    echo \local_catquizlab\local\archive_ui::render($archive, $archivedraft, $archivetoken, $archiveresult);
}
if ($archiveresult === null) {
    $form->display();
}

echo $OUTPUT->footer();
