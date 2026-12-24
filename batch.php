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
 * Start several experiments together (#195 AK03/AK04): a common preview, one confirmation, one acceptance.
 *
 * The preview names every experiment chosen in the order it will run: its runs and sittings, and what keeps it from
 * being accepted. The confirmation is a POST with the session key; the experiments are then accepted together, under the
 * line's lock and the global control's fence, each checked exactly as a single start checks it — the admissible ones
 * together, every refused one with its reason (execution_queue::accept_batch()). A batch is a common acceptance, not
 * physical parallelism: the line, capacity, stagger and guards decide what runs when. While all execution is paused the
 * orders are kept in the line and nothing of them is carried out; while it is stopped they are refused.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_catquizlab\local\execution_queue;
use local_catquizlab\local\experiment_runner;
use local_catquizlab\local\global_control;

admin_externalpage_setup('local_catquizlab_manage');

$context = context_system::instance();
$component = 'local_catquizlab';
require_capability('local/catquizlab:execute', $context);

// Always ids[]: the library's form, the import's result and the preview's own confirmation send the list as an array.
$raw = optional_param_array('ids', [], PARAM_INT);
$ids = array_values(array_unique(array_filter(array_map('intval', $raw), static fn(int $id): bool => $id > 0)));
$pageurl = new moodle_url('/local/catquizlab/batch.php', execution_queue::batch_params($ids));
$PAGE->set_url($pageurl);
$back = new moodle_url('/local/catquizlab/index.php', ['tab' => 'experiments']);
$whytext = static function (string $why) use ($component): string {
    if (strpos($why, 'not-startable-') === 0) {
        $state = 'runner:state' . substr($why, strlen('not-startable-'));

        return get_string('runner:notstartable', $component, get_string_manager()->string_exists($state, $component)
            ? get_string($state, $component) : s($why));
    }

    return get_string_manager()->string_exists('batch:why_' . $why, $component) ? get_string('batch:why_' . $why, $component)
        : s($why);
};

if (optional_param('confirm', 0, PARAM_BOOL)) {
    require_sesskey();
    if (!data_submitted()) {
        throw new moodle_exception('invalidrequest', 'error');
    }
    $result = execution_queue::accept_batch($ids);
    if ($result['ok'] && $result['held'] === '') {
        // The line moves once, after the acceptance's commit — no setup or dispatch inside it.
        execution_queue::advance_now('batch-accepted');
    }
    $refused = [];
    foreach ($result['refused'] as $id => $why) {
        $refused[] = get_string('batch:refusedone', $component, (object) ['id' => $id, 'why' => $whytext((string) $why)]);
    }
    $message = get_string(
        $result['ok'] ? ($result['held'] !== '' ? 'batch:acceptedpaused' : 'batch:accepted') : 'batch:none',
        $component,
        count($result['accepted'])
    );
    if ($refused !== []) {
        $message .= html_writer::alist($refused);
    }
    redirect(
        new moodle_url('/local/catquizlab/runs.php'),
        $message,
        null,
        $result['ok'] ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

echo $OUTPUT->header();
echo \local_catquizlab\output\shell::render('plan', 0);
echo $OUTPUT->heading(get_string('batch:heading', $component));

if ($ids === []) {
    echo $OUTPUT->notification(get_string('batch:nothingchosen', $component), \core\output\notification::NOTIFY_INFO);
    echo html_writer::link($back, get_string('back'), ['class' => 'btn btn-secondary']);
    echo $OUTPUT->footer();
    exit;
}

echo \local_catquizlab\local\population_notice::render();
$hold = global_control::hold_reason();
if ($hold === 'global-paused') {
    echo $OUTPUT->notification(get_string('batch:pausednote', $component), \core\output\notification::NOTIFY_WARNING);
} else if ($hold !== '') {
    echo $OUTPUT->notification(get_string('global:refused_' . $hold, $component), \core\output\notification::NOTIFY_ERROR);
}

$table = new html_table();
$table->attributes = ['class' => 'generaltable table-sm', 'data-region' => 'catquizlab-batch-preview'];
$table->caption = get_string('batch:preview', $component);
$table->head = [get_string('batch:col_order', $component), get_string('form:name', $component),
    get_string('preview:runs', $component), get_string('batch:col_sittings', $component),
    get_string('batch:col_blocker', $component)];
$admissible = 0;
$order = 0;
foreach ($ids as $id) {
    $name = (string) ($DB->get_field('local_catquizlab_experiment', 'name', ['id' => $id]) ?: '#' . $id);
    // Stopped, resuming or blocked: none of them would be accepted, whatever its own state.
    $why = in_array($hold, ['', 'global-paused'], true) ? experiment_runner::refusal($id) : $hold;
    $preview = [];
    if ($DB->record_exists('local_catquizlab_experiment', ['id' => $id])) {
        $config = json_decode((string) $DB->get_field('local_catquizlab_experiment', 'configjson', ['id' => $id]), true) ?: [];
        $preview = \local_catquizlab\local\experiment_service::preview($config);
    }
    $admissible += $why === '' ? 1 : 0;
    $table->data[] = [
        $why === '' ? ++$order : '—',
        s($name),
        (int) ($preview['runs'] ?? 0),
        (int) ($preview['sittings'] ?? 0),
        $why === '' ? get_string('batch:ok', $component) : html_writer::span($whytext($why), 'text-danger'),
    ];
}
echo html_writer::div(html_writer::table($table), 'table-responsive');
echo html_writer::tag('p', get_string('batch:explain', $component), ['class' => 'small text-muted']);

// The database's readiness for what will be in the line with these (#182): the same judgement as a single start's —
// the line as it is and the admissible ones of this batch together. Read only, read again on request.
if ($admissible > 0) {
    $inline = array_map('intval', $DB->get_fieldset_select(
        'local_catquizlab_execqueue',
        'DISTINCT experimentid',
        'state IN (:w, :r)',
        ['w' => execution_queue::WAITING, 'r' => execution_queue::RUNNING]
    ));
    $chosen = array_values(array_filter($ids, static fn(int $id): bool => experiment_runner::refusal($id) === ''));
    $facts = \local_catquizlab\local\db_readiness::facts(optional_param('dbrefresh', 0, PARAM_BOOL));
    $plan = \local_catquizlab\local\db_readiness::plan_for(array_merge($inline, $chosen));
    echo \local_catquizlab\output\db_readiness_view::render($facts, \local_catquizlab\local\db_readiness::evaluate(
        $facts,
        $plan,
        \local_catquizlab\local\db_readiness::need($plan, 0, $facts)
    ));
    echo html_writer::link(new moodle_url('/local/catquizlab/batch.php', execution_queue::batch_params($ids)
        + ['dbrefresh' => 1]), get_string('dbready:refresh', $component));
}

echo html_writer::start_tag('form', ['method' => 'post', 'action' => (new moodle_url('/local/catquizlab/batch.php'))->out(false),
    'data-region' => 'catquizlab-batch-confirm']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'confirm', 'value' => 1]);
foreach ($ids as $id) {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'ids[]', 'value' => $id]);
}
// Nothing to accept (all refused, or all execution stopped): no confirmation offered, only the way back.
if ($admissible > 0 && in_array($hold, ['', 'global-paused'], true)) {
    echo html_writer::tag(
        'button',
        get_string('batch:confirm', $component, $admissible),
        ['type' => 'submit', 'class' => 'btn btn-primary me-2']
    );
}
echo html_writer::link($back, get_string('cancel'), ['class' => 'btn btn-secondary']);
echo html_writer::end_tag('form');

echo $OUTPUT->footer();
