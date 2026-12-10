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
 * Create, edit and expand an experiment.
 *
 * The page resolves its parameters, checks the capability for exactly the
 * action it performs, calls the experiment service and renders the result. All
 * experiment logic lives in the service, which the CLI and the API use too.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_catquizlab\form\experiment_form;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_io;
use local_catquizlab\local\reason_catalog;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\preset_library;

$id = (int) optional_param('id', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

// Recorded where the action is known and before it is carried out, so a
// defect reads as a sequence rather than as fragments in five logs.
if ($action !== '') {
    \local_catquizlab\local\debug_trace::record(
        \local_catquizlab\local\debug_trace::UI,
        $action,
        array_diff_key($_REQUEST, array_flip(['sesskey'])),
        'ok',
        [],
        $id
    );
}

admin_externalpage_setup('local_catquizlab_manage');

$context = context_system::instance();
$component = 'local_catquizlab';
$pageurl = new moodle_url('/local/catquizlab/experiment.php', $id !== 0 ? ['id' => $id] : []);
$manageurl = new moodle_url('/local/catquizlab/index.php');
$PAGE->set_url($pageurl);

// Deleting an experiment outright, with a preview of what goes. Irreversible
// actions should be able to say what they will do in terms of the things they
// take — "4 runs, 150 attempts, 96 questions" rather than "this cannot be
// undone".
if ($action === 'delete' && $id > 0) {
    // Its own capability: someone who may start runs and stop workers can do
    // their whole job without ever being able to destroy a measurement.
    require_capability('local/catquizlab:purge', $context);

    $deep = optional_param('deep', 1, PARAM_BOOL);
    $preview = \local_catquizlab\local\purger::preview_experiment($id, (bool) $deep);
    $typed = optional_param('confirmname', '', PARAM_TEXT);
    // The preview is only read, and the link to it carries no session key (#149). What deletes is the confirmation
    // form's POST, with its session key; a GET carrying the name — a link, a prefetch, a history entry — deletes
    // nothing (#129).
    if ($typed !== '') {
        if (!data_submitted()) {
            redirect($manageurl, get_string('purge:postonly', $component), null, \core\output\notification::NOTIFY_WARNING);
        }
        require_sesskey();
    }

    // Typing the name is the confirmation. A button that only needs a click is
    // a button that gets clicked, and this one destroys measurements. Compared
    // as a person reads it (0.7.50): a double or protected space in the stored
    // name, or a filter changing the shown one, had refused the name typed
    // exactly as shown — and sent the person back to the list.
    $confirmed = $typed !== '' && \local_catquizlab\local\purger::name_confirms(
        $typed,
        $preview['rawname'] ?? '',
        $preview['name']
    );
    $mismatch = $typed !== '' && !$confirmed;

    if (!$confirmed) {
        $lines = [];
        $lines[] = \local_catquizlab\local\purger::counts_line($preview['counts']);

        $message = html_writer::tag('p', get_string('purge:typename', $component, (object) [
            'counts' => implode(', ', $lines) ?: '-',
            'name'   => s($preview['name']),
        ]));

        // A deep deletion names the rows of others it will not touch and checks afterwards (#161 AK1); one that is not
        // deep says what it keeps in the engine (#161 AK5).
        $atrisk = (int) ($preview['atrisk'] ?? 0);
        $kept = $preview['kept'] ?? [];
        if ($atrisk > 0) {
            $message .= html_writer::tag('p', get_string('purge:atrisk', $component, $atrisk), [
                'data-region' => 'catquizlab-purge-atrisk',
            ]);
        }
        if ($kept !== []) {
            $message .= html_writer::tag('p', get_string(
                'purge:keptengine',
                $component,
                \local_catquizlab\local\purger::counts_line($kept)
            ), ['data-region' => 'catquizlab-purge-kept']);
        }
        foreach (array_merge($preview['warnings'] ?? [], $preview['blockers']) as $blocker) {
            $message .= html_writer::tag('p', $blocker, ['class' => 'text-danger']);
        }
        // Being played is no longer a reason to refuse (0.7.49): the experiment is stopped first.
        if ($preview['stopping'] !== []) {
            $message .= html_writer::tag('p', implode(' ', $preview['stopping']) . ' '
                . get_string('purge:stopsfirst', $component));
        }

        echo $OUTPUT->header();
        echo \local_catquizlab\output\shell::render('plan', $id);
        echo $OUTPUT->notification($message, \core\output\notification::NOTIFY_WARNING);
        if ($mismatch) {
            echo $OUTPUT->notification(
                get_string('purge:namemismatchretry', $component),
                \core\output\notification::NOTIFY_ERROR
            );
        }

        echo html_writer::start_tag('form', [
            'method' => 'post',
            'action' => (new moodle_url('/local/catquizlab/experiment.php'))->out(false),
        ]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $id]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'delete']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'deep', 'value' => (int) $deep]);
        echo html_writer::tag('label', get_string('purge:confirmname', $component), [
            'for' => 'catquizlab-confirmname',
        ]);
        echo html_writer::empty_tag('input', [
            'type' => 'text', 'name' => 'confirmname', 'id' => 'catquizlab-confirmname',
            'class' => 'form-control mb-2', 'autocomplete' => 'off',
        ]);
        echo html_writer::empty_tag('input', [
            'type' => 'submit', 'class' => 'btn btn-danger',
            'value' => get_string('purge:deleteexperiment', $component),
        ]);
        echo html_writer::link($manageurl, get_string('cancel'), ['class' => 'btn btn-secondary ml-2']);
        echo html_writer::end_tag('form');
        echo $OUTPUT->footer();
        exit;
    }

    // Executed by the confirmation form's POST only (#129): a GET carrying
    // the name — a link, a prefetch, a history entry — deletes nothing.
    if (!data_submitted()) {
        redirect($manageurl, get_string('purge:postonly', $component), null, \core\output\notification::NOTIFY_WARNING);
    }

    // Stopped now, deleted in the background (0.7.49). Deleting deeply runs every simulated account through
    // delete_user() and every question through question_delete_question(): minutes for a large experiment,
    // which the request did not survive. Nothing runs from the moment of the click.
    $stopped = \local_catquizlab\local\experiment_stop::stop($id);
    if (!empty($stopped['busy'])) {
        // Not stopped without the claim lock (#194), so not deleted either: said, asked for again.
        redirect($manageurl, get_string('stop:busy', $component), null, \core\output\notification::NOTIFY_WARNING);
    }
    $accepted = \local_catquizlab\task\delete_experiment::queue($id, (bool) $deep);
    // A deletion of the other depth is already under way (#161, P08): not a second one beside it.
    if (!$accepted['ok']) {
        redirect($manageurl, get_string('purge:' . ($accepted['reason'] === 'conflicting-depth' ? 'conflictingdepth'
            : 'notfound'), $component), null, \core\output\notification::NOTIFY_ERROR);
    }

    $kept = $preview['kept'] ?? [];
    redirect($manageurl, get_string('purge:queued', $component, (object) [
        'counts' => \local_catquizlab\local\purger::counts_line($preview['counts']) ?: '-',
        'runs' => $stopped['runs'],
    ]) . ($kept !== [] ? ' ' . get_string(
        'purge:keptengine',
        $component,
        \local_catquizlab\local\purger::counts_line($kept)
    ) : ''));
}

// Reading the editor needs only view rights; every state change below asks for
// the capability that belongs to that specific action.
require_capability('local/catquizlab:view', $context);

$existing = null;
$definition = [];
if ($id > 0) {
    $existing = $DB->get_record('local_catquizlab_experiment', ['id' => $id], '*', MUST_EXIST);
    $definition = json_decode((string) $existing->configjson, true) ?: [];
}

// Actions that change state.
// Each is a POST guarded by sesskey plus the capability for that action, so a
// link cannot start a sweep and a viewer cannot delete an experiment.

if ($action === 'export' && $id > 0) {
    require_capability('local/catquizlab:export', $context);
    $variant = optional_param('variant', experiment_io::VARIANT_DECLARATIVE, PARAM_ALPHA);
    if (!in_array($variant, [experiment_io::VARIANT_DECLARATIVE, experiment_io::VARIANT_NORMALISED], true)) {
        $variant = experiment_io::VARIANT_DECLARATIVE;
    }
    $json = experiment_io::export($id, $variant);
    send_file(
        $json,
        experiment_io::filename($id, $variant),
        0,
        0,
        true,
        true,
        'application/json'
    );
    die();
}

if ($action === 'duplicate' && $id > 0) {
    require_sesskey();
    require_capability('local/catquizlab:edit', $context);
    // A copy is made by its button (a POST), not by following a link (#129).
    if (!data_submitted()) {
        redirect($manageurl, get_string('manage:postonly', $component), null, \core\output\notification::NOTIFY_WARNING);
    }
    $copyid = experiment_service::duplicate($id);
    redirect(
        new moodle_url('/local/catquizlab/experiment.php', ['id' => $copyid]),
        get_string('notice:duplicated', $component),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Name and description of an experiment whose design its runs have locked (#152): changed, never the design.
$metadataform = null;
if ($id > 0 && experiment_service::run_count($id) > 0 && has_capability('local/catquizlab:edit', $context)) {
    $metadataform = new \local_catquizlab\form\metadata_form(new moodle_url(
        '/local/catquizlab/experiment.php',
        ['id' => $id]
    ));
    if ($metadataform->is_submitted() && ($metadata = $metadataform->get_data()) !== null) {
        require_sesskey();
        require_capability('local/catquizlab:edit', $context);
        $changed = \local_catquizlab\local\experiment_metadata::update(
            $id,
            (string) $metadata->metadataname,
            (string) ($metadata->metadatadescription ?? ''),
            (int) $metadata->seen
        );
        redirect(
            new moodle_url('/local/catquizlab/experiment.php', ['id' => $id]),
            get_string($changed['ok'] ? 'metadata:saved' : $changed['error'], $component),
            null,
            $changed['ok'] ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_ERROR
        );
    }
    $record = $DB->get_record('local_catquizlab_experiment', ['id' => $id], 'id, name, configjson, timemodified', MUST_EXIST);
    $stored = json_decode((string) $record->configjson, true) ?: [];
    $metadataform->set_data(['id' => $id, 'seen' => (int) $record->timemodified, 'metadataname' => (string) $record->name,
        'metadatadescription' => (string) ($stored['description'] ?? '')]);
}

if ($action === 'startdrafts' && $id > 0) {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $started = \local_catquizlab\local\run_lifecycle::start_drafts($id, [], $context);
    if ($started['started'] === 0) {
        redirect(
            $manageurl,
            get_string('run:startblocked', $component, reason_catalog::text((string) $started['reason'])),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    redirect($manageurl, trim(get_string('run:started', $component, $started['started']) . ' '
        . \local_catquizlab\local\execution_queue::started_outside_note($id)));
}

if ($action === 'archive' && $id > 0) {
    require_sesskey();
    require_capability('local/catquizlab:edit', $context);
    experiment_service::archive($id);
    redirect(
        $manageurl,
        get_string('notice:archived', $component),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'delete' && $id > 0) {
    require_sesskey();
    require_capability('local/catquizlab:edit', $context);
    try {
        experiment_service::delete($id);
        redirect(
            $manageurl,
            get_string('notice:deleted', $component),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } catch (moodle_exception $e) {
        redirect($pageurl, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
}

if (($action === 'createsweep' || $action === 'createsweepandstart') && $id > 0) {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);
    try {
        $result = experiment_service::create_sweep($id);

        // Creating runs and running them are different things, and the
        // interface now lets the user say which one they meant instead of
        // labelling the first as though it were the second.
        if ($action === 'createsweepandstart') {
            $started = \local_catquizlab\local\run_lifecycle::start_drafts($id, [], $context);
            if ($started['started'] === 0) {
                redirect(
                    $manageurl,
                    get_string('run:startblocked', $component, reason_catalog::text((string) $started['reason'])),
                    null,
                    \core\output\notification::NOTIFY_WARNING
                );
            }

            redirect(
                $manageurl,
                get_string('notice:sweepcreated', $component, $result['created'])
                    . ' ' . get_string('run:started', $component, $started['started'])
                    . ' ' . \local_catquizlab\local\execution_queue::started_outside_note($id),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }

        redirect(
            $manageurl,
            get_string('notice:sweepcreated', $component, $result['created']),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } catch (moodle_exception $e) {
        redirect($pageurl, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
}

// The editor.

$customdata = ['existing' => $existing, 'cansweep' => has_capability('local/catquizlab:execute', $context)];
$form = new experiment_form($pageurl->out(false), $customdata);

if ($form->is_cancelled()) {
    redirect($manageurl);
}

$preview = null;
$previewunsaved = false;
$validation = null;
$notes = [];
$frozennotice = '';

if ($data = $form->get_data()) {
    // Every submission of a form is recorded with what was entered (#90),
    // without the session key and anything that is a password or a token.
    \local_catquizlab\local\debug_trace::record(
        \local_catquizlab\local\debug_trace::UI,
        'experiment_form_submitted',
        \local_catquizlab\local\debug_trace::submitted((array) $data),
        'ok'
    );
    require_capability('local/catquizlab:edit', $context);

    $submitted = experiment_form::to_definition((array) $data);
    try {
        $result = experiment_service::save($submitted, $id > 0 ? $id : null);
        // Save and create the sweep's runs in one step (#126): the primary action.
        if (!empty($data->saveandsweep)) {
            require_capability('local/catquizlab:execute', $context);
            try {
                $sweep = experiment_service::create_sweep((int) $result['id']);
            } catch (moodle_exception $e) {
                redirect(
                    new moodle_url('/local/catquizlab/experiment.php', ['id' => $result['id']]),
                    get_string('notice:saved', $component) . ' ' . $e->getMessage(),
                    null,
                    \core\output\notification::NOTIFY_WARNING
                );
            }
            redirect(
                $manageurl,
                get_string('notice:saved', $component) . ' '
                    . get_string('notice:sweepcreated', $component, $sweep['created']),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }
        redirect(
            new moodle_url('/local/catquizlab/experiment.php', ['id' => $result['id']]),
            get_string('notice:saved', $component),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } catch (moodle_exception $e) {
        \core\notification::error($e->getMessage());
    }
} else if ($form->no_submit_button_pressed() && optional_param('previewbutton', '', PARAM_RAW) !== '') {
    // The preview of what is in the form, not of what was saved (#126): the
    // form keeps the entries, nothing is stored, and creating runs waits for a
    // save, since the runs are made from the stored definition.
    // The form's own checks first, as saving would apply them: a level the
    // form refuses must not vanish from the preview without a word (#126 AK 2).
    // validate_defined_fields(true) runs every rule of the form, as saving
    // does, and marks a refused entry at its field.
    $raw = (array) $form->get_submitted_data();
    $previewunsaved = true;
    if (!$form->validate_defined_fields(true)) {
        $validation = [
            'valid' => false,
            'errors' => [get_string('editor:previewformerrors', $component)],
            'warnings' => [],
            'normalised' => [],
        ];
    } else {
        try {
            $unsaved = experiment_form::to_definition($raw);
            $validation = experiment_service::validate($unsaved);
            $preview = $validation['valid'] ? experiment_service::preview($unsaved) : null;
        } catch (\Throwable $e) {
            $validation = ['valid' => false, 'errors' => [$e->getMessage()], 'warnings' => [], 'normalised' => []];
        }
    }
} else if ($id > 0) {
    $form->set_data(experiment_form::to_form_data($definition, $id));
    $validation = experiment_service::validate($definition);
    $preview = experiment_service::preview($definition);

    // Remarks that are neither defects nor doubts: an experiment with runs is
    // read-only, and a cited building block is worth naming.
    // An experiment with runs is read-only, and says so before anything is
    // typed (#104), with the one action that does what the edit was for: a
    // copy with the same definition, open for changes, from which a new sweep
    // is created. The existing runs stay as they are.
    if (($runcount = experiment_service::run_count($id)) > 0) {
        $form->freeze_for_runs();
        // The button beside the notice, not inside it: a notification's text is
        // cleaned, and cleaning removes forms — the button with them.
        $frozennotice = $OUTPUT->notification(
            get_string('editor:frozen', $component, $runcount),
            \core\output\notification::NOTIFY_WARNING
        );
        $duplicatebutton = new \core\output\single_button(
            new moodle_url('/local/catquizlab/experiment.php', [
                'id' => $id, 'action' => 'duplicate', 'sesskey' => sesskey(),
            ]),
            get_string('editor:duplicateandchange', $component),
            'post',
            \core\output\single_button::BUTTON_PRIMARY
        );
        $frozennotice .= \html_writer::div($OUTPUT->render($duplicatebutton), 'mb-3');
        // Its data for a re-analysis, one link away (#156 AK6): the export tab of its results, at the package.
        if (has_capability('local/catquizlab:export', $context)) {
            $frozennotice .= \html_writer::div(\html_writer::link(
                new moodle_url(
                    '/local/catquizlab/results.php',
                    ['experimentid' => $id, 'tab' => 'export'],
                    'catquizlab-research-package'
                ),
                get_string('package:experimentlink', $component)
            ), 'mb-3', ['data-region' => 'catquizlab-package-link']);
        }
    }
    $normalisedfornotes = $validation['normalised'];
    foreach (['poolpreset' => 'preset:kindpool', 'personspreset' => 'preset:kindpersons'] as $field => $label) {
        $presetid = (int) ($normalisedfornotes[$field] ?? 0);
        if ($presetid > 0 && ($preset = preset_library::get($presetid)) !== null) {
            $notes[] = get_string('editor:usesblock', $component, (object) [
                'kind' => get_string($label, $component),
                'name' => $preset['name'],
            ]);
        }
    }
}

echo $OUTPUT->header();

// The same frame as every other CatQuizLab page: opening a run used to drop
// the reader out of the process they were in the middle of.
// The experiment being edited is the context, not whatever the URL carried:
// opening an editor is choosing an experiment.
echo \local_catquizlab\output\shell::render('plan', $id > 0 ? $id : optional_param('experimentid', 0, PARAM_INT));

// Which of the eight decisions have been made, beside the form that asks for
// them. The form asks for everything at once and answers nothing about where
// somebody stands in it.
echo $OUTPUT->render_from_template(
    'local_catquizlab/plansteps',
    \local_catquizlab\local\plan_steps::state($id)
);

echo $OUTPUT->heading($id > 0
    ? get_string('heading:editexperiment', $component)
    : get_string('heading:newexperiment', $component));

// The definition currently on screen: the stored one when editing, the
// defaults when creating. It drives the section summaries so the navigation
// describes the design rather than repeating the section titles.
$current = $id > 0
    ? (new experiment_definition($definition))->get_normalised()
    : experiment_definition::apply_defaults([]);
if ($previewunsaved && $validation !== null && $validation['normalised'] !== []) {
    // The summaries follow what is in the form, as the preview does.
    $current = $validation['normalised'];
}

$sections = experiment_form::sections($current);

$validationcontext = false;
if ($validation !== null) {
    $validationcontext = [
        'valid'        => $validation['valid'],
        'checked'      => true,
        'errorcount'   => count($validation['errors']),
        'warningcount' => count($validation['warnings']),
        // Notes are informational remarks that neither block a run nor
        // question it; the count is shown so an empty panel is not mistaken
        // for an unchecked one.
        'infocount'    => count($notes),
        'errors'       => array_map(
            static fn(string $message): array => ['message' => $message],
            $validation['errors']
        ),
        'warnings'     => array_map(
            static fn(string $message): array => ['message' => $message],
            $validation['warnings']
        ),
        'notes'        => array_map(
            static fn(string $message): array => ['message' => $message],
            $notes
        ),
    ];
} else {
    $validationcontext = ['checked' => false, 'valid' => false];
}

$previewcontext = false;
if ($preview !== null && $preview['runs'] > 0) {
    $previewcontext = [
        'cells'        => $preview['cells'],
        'budgetrows'   => $preview['budgetrows'] ?? [],
        'hasbudgetrows' => ($preview['budgetrows'] ?? []) !== [],
        'replications' => $preview['replications'],
        'runs'         => $preview['runs'],
        'attempts'     => $preview['attempts'],
        // Twins, run-persons and sittings, apart (#117).
        'twins'        => $preview['twins'] ?? null,
        'twinsvary'    => !empty($preview['twinsvary']),
        'runpersons'   => $preview['runpersons'] ?? 0,
        'sittings'     => $preview['sittings'] ?? 0,
        'large'        => $preview['large'],
        'unsaved'      => $previewunsaved,
        'cansweep'     => !$previewunsaved && $id > 0 && has_capability('local/catquizlab:execute', $context),
        // What would stop a start, shown next to the button rather than after
        // pressing it. A run queued without an engine or a course looks started
        // and never moves.
        'preflightblockers' => (static function () use ($context): ?array {
            $check = \local_catquizlab\local\preflight::check($context);
            if ($check['blockers'] === []) {
                return null;
            }

            return ['items' => array_values($check['blockers'])];
        })(),
        'sesskey'      => sesskey(),
        'experimentid' => $id,
        'createurl'    => (new moodle_url('/local/catquizlab/experiment.php'))->out(false),
    ];
}

$exchangecontext = false;
if ($id > 0 && has_capability('local/catquizlab:export', $context)) {
    $exchangecontext = [
        'declarativeurl' => (new moodle_url('/local/catquizlab/experiment.php', [
            'id' => $id, 'action' => 'export', 'variant' => experiment_io::VARIANT_DECLARATIVE,
        ]))->out(false),
        'normalisedurl'  => (new moodle_url('/local/catquizlab/experiment.php', [
            'id' => $id, 'action' => 'export', 'variant' => experiment_io::VARIANT_NORMALISED,
        ]))->out(false),
    ];
}

echo $OUTPUT->render_from_template('local_catquizlab/experiment_editor', [
    'sections'   => $sections,
    'form'       => $frozennotice . ($metadataform !== null ? $metadataform->render() . local_catquizlab_metadata_history($id)
        : '') . $form->render(),
    'validation' => $validationcontext,
    'preview'    => $previewcontext,
    'exchange'   => $exchangecontext,
]);

echo $OUTPUT->footer();

/**
 * The history of an experiment's name and description, as a small table, or nothing.
 *
 * @param int $id The experiment.
 * @return string HTML.
 */
function local_catquizlab_metadata_history(int $id): string {
    $history = \local_catquizlab\local\experiment_metadata::history($id);
    if ($history === []) {
        return '';
    }
    $table = new html_table();
    $table->attributes['class'] = 'generaltable table-sm w-auto small';
    $table->caption = get_string('metadata:history', 'local_catquizlab');
    $table->head = [get_string('metadata:when', 'local_catquizlab'), get_string('metadata:who', 'local_catquizlab'),
        get_string('metadata:from', 'local_catquizlab'), get_string('metadata:to', 'local_catquizlab')];
    foreach ($history as $row) {
        $table->data[] = [s($row['when']), s($row['who']), $row['oldname'], $row['newname']
            . ($row['description'] ? ' ' . get_string('metadata:descriptionchanged', 'local_catquizlab') : '')];
    }

    return html_writer::table($table);
}
