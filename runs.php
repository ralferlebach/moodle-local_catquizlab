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
 * Run overview, run detail and run actions.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_catquizlab\local\page_guard;
use local_catquizlab\local\reason_catalog;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_registry;

$runid = optional_param('runid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

$page = optional_param('page', 0, PARAM_INT);

$filters = [];
foreach (['experimentid', 'replication'] as $key) {
    $value = optional_param($key, 0, PARAM_INT);
    if ($value > 0) {
        $filters[$key] = $value;
    }
}
$status = optional_param('status', '', PARAM_RAW_TRIMMED);
if ($status !== '') {
    $filters['status'] = (int) $status;
}
foreach (['strategy', 'model', 'variant', 'stratum', 'severity'] as $key) {
    $value = optional_param($key, '', PARAM_ALPHANUMEXT);
    if ($value !== '') {
        $filters[$key] = $value;
    }
}

admin_externalpage_setup('local_catquizlab_manage');
page_guard::trace($action, $runid);

$context = context_system::instance();
$component = 'local_catquizlab';
$baseurl = new moodle_url('/local/catquizlab/runs.php', $filters);
$PAGE->set_url($baseurl);

require_capability('local/catquizlab:view', $context);

// State-changing actions. Each is a POST guarded by sesskey and the execute
// capability, so a link in a mail cannot cancel somebody's sweep. Only the
// first look at an action with a preview — nothing done yet — may be a link.
$previewed = ['stopexperiment', 'resumeexperiment', 'continueexperiment', 'restartstopped', 'restartattempt', 'delete',
    'deletedeep', 'resumerun', 'resetrerun'];
if ($action !== '' && (optional_param('confirm', 0, PARAM_BOOL) || !in_array($action, $previewed, true))) {
    page_guard::require_post();
}
// Experiment-level actions, before the run-scoped block below. They carry an
// experiment id and no run id, so inside that block they were unreachable:
// the button rendered, the form posted, the page came back without a word,
// and the experiment stayed a draft with no runs.
if ($action === 'prepareexperiment') {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $target = required_param('experimentid', PARAM_INT);
    $result = \local_catquizlab\local\experiment_runner::prepare($target);

    $back = new moodle_url('/local/catquizlab/runs.php', ['experimentid' => $target]);
    $message = get_string(
        $result['ok'] ? 'runner:prepared' : 'runner:blocked',
        $component,
        (object) ['prepared' => $result['prepared'], 'total' => $result['total']]
    );

    foreach (array_slice($result['blockers'], 0, 3) as $blocker) {
        $message .= html_writer::empty_tag('br') . get_string('runner:blockerline', $component, (object) [
            'runid'   => $blocker['runid'] ?? 0,
            'cellkey' => $blocker['cellkey'] ?? '',
            'stage'   => $blocker['stage'] ?? '',
            'reason'  => $blocker['reason'] ?? '',
        ]);
    }

    redirect($back, $message, null, $result['ok']
        ? \core\output\notification::NOTIFY_SUCCESS
        : \core\output\notification::NOTIFY_WARNING);
}

// Stop an experiment, completely and now (0.7.49). Before this there was no such thing: deleting refused
// while workers played, and every tick started new ones. Confirmed first, with what it will do in numbers.
if ($action === 'stopexperiment') {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $target = required_param('experimentid', PARAM_INT);
    $back = new moodle_url('/local/catquizlab/runs.php', ['experimentid' => $target]);
    $preview = \local_catquizlab\local\experiment_stop::preview($target);
    if (!$preview['any']) {
        redirect($back, get_string('stop:nothing', $component), null, \core\output\notification::NOTIFY_INFO);
    }

    if (!optional_param('confirm', 0, PARAM_BOOL) || !data_submitted()) {
        $message = get_string('stop:confirm', $component, (object) $preview);
        if ($preview['aggregating'] > 0) {
            $message .= ' ' . get_string('stop:keepsaggregating', $component, $preview['aggregating']);
        }
        echo $OUTPUT->header();
        echo $OUTPUT->confirm(
            $message,
            new moodle_url('/local/catquizlab/runs.php', [
                'action' => 'stopexperiment', 'experimentid' => $target, 'sesskey' => sesskey(), 'confirm' => 1,
            ]),
            $back
        );
        echo $OUTPUT->footer();
        exit;
    }

    $stopped = \local_catquizlab\local\experiment_stop::stop($target);
    \local_catquizlab\local\debug_trace::record('ui', 'stopexperiment', ['experimentid' => $target] + $stopped);
    if (!empty($stopped['busy'])) {
        // Not stopped without the claim lock (#194): said, asked for again.
        redirect($back, get_string('stop:busy', $component), null, \core\output\notification::NOTIFY_WARNING);
    }
    redirect($back, get_string('stop:done', $component, (object) $stopped), null, \core\output\notification::NOTIFY_SUCCESS);
}

// The global execution control (#194): pause, controlled stop and resume of all execution. POST with the session key only,
// and only with the global capability; a stop and a resume show what they would do first and are done on a second POST.
// Repeated submissions change nothing (global_control is idempotent; an open operation is carried on, not begun again).
if (in_array($action, ['globalpause', 'globalstop', 'globalresume'], true)) {
    require_sesskey();
    $syscontext = context_system::instance();
    require_capability('local/catquizlab:operateglobal', $syscontext);
    $back = new moodle_url('/local/catquizlab/runs.php');
    if (!data_submitted()) {
        redirect($back);
    }
    $reason = optional_param('reason', '', PARAM_TEXT);
    $confirmed = optional_param('confirm', 0, PARAM_BOOL);
    $said = static function (array $result, string $done) use ($component): array {
        if ($result['changed'] || $result['reason'] === 'continued') {
            return [get_string($done, $component), \core\output\notification::NOTIFY_WARNING];
        }
        $key = 'global:refused_' . $result['reason'];

        return [get_string_manager()->string_exists($key, $component) ? get_string($key, $component)
            : get_string('global:unchanged', $component), \core\output\notification::NOTIFY_INFO];
    };
    if ($action === 'globalpause') {
        $result = \local_catquizlab\local\global_control::pause((int) $USER->id, $reason);
        \local_catquizlab\local\debug_trace::record('ui', 'globalpause', $result);
        [$text, $type] = $said($result, 'global:paused');
        redirect($back, $text, null, $type);
    }
    if ($action === 'globalstop' && !$confirmed) {
        echo $OUTPUT->header();
        echo \local_catquizlab\output\global_control_view::stop_confirmation();
        echo $OUTPUT->footer();
        exit;
    }
    if ($action === 'globalstop') {
        $result = \local_catquizlab\local\global_control::stop((int) $USER->id, $reason);
        \local_catquizlab\local\debug_trace::record('ui', 'globalstop', ['opid' => $result['opid'],
            'result' => $result['result'] ?? []]);
        [$text, $type] = $said($result, (($result['result']['state'] ?? '') === 'open') ? 'global:stopopen' : 'global:stopped');
        redirect($back, $text, null, $type);
    }
    if (!$confirmed) {
        echo $OUTPUT->header();
        echo \local_catquizlab\output\global_control_view::resume_confirmation();
        echo $OUTPUT->footer();
        exit;
    }
    $result = \local_catquizlab\local\global_control::resume((int) $USER->id, $reason);
    \local_catquizlab\local\debug_trace::record('ui', 'globalresume', ['opid' => $result['opid'],
        'result' => $result['result'] ?? [], 'reason' => $result['reason']]);
    [$text, $type] = $said($result, 'global:resumed');
    redirect($back, $text, null, $result['changed'] ? \core\output\notification::NOTIFY_SUCCESS : $type);
}

// Resume a stopped experiment, keeping what it collected (#165). Shown first, run by run: what is kept, what is
// played, what is collected from the engine, what cannot go on and why. Then, on a second POST, done.
if ($action === 'resumeexperiment') {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    // From the library's menu the experiment comes as "id".
    $target = optional_param('experimentid', 0, PARAM_INT) ?: required_param('id', PARAM_INT);
    $back = new moodle_url('/local/catquizlab/runs.php', ['experimentid' => $target]);
    $preview = \local_catquizlab\local\experiment_resume::preview($target);
    if (!$preview['resumable']) {
        redirect(
            $back,
            get_string('resume:not_' . $preview['reason'], $component),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
    if (!optional_param('confirm', 0, PARAM_BOOL) || !data_submitted()) {
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('resume:heading', $component), 3);
        echo \local_catquizlab\output\resume_view::preview_table($preview);
        // The database's readiness for what is left (#182): read-only, a hint before the decision, read again on request.
        $facts = \local_catquizlab\local\db_readiness::facts(optional_param('dbrefresh', 0, PARAM_BOOL));
        $plan = \local_catquizlab\local\db_readiness::plan($target);
        echo \local_catquizlab\output\db_readiness_view::render($facts, \local_catquizlab\local\db_readiness::evaluate(
            $facts,
            $plan,
            \local_catquizlab\local\db_readiness::need($plan, 0, $facts)
        ));
        echo html_writer::link(new moodle_url('/local/catquizlab/runs.php', ['action' => 'resumeexperiment',
            'experimentid' => $target, 'sesskey' => sesskey(), 'dbrefresh' => 1]), get_string('dbready:refresh', $component));
        echo $OUTPUT->confirm(
            get_string('resume:confirm', $component, (object) $preview['totals']),
            new moodle_url('/local/catquizlab/runs.php', [
                'action' => 'resumeexperiment', 'experimentid' => $target, 'sesskey' => sesskey(), 'confirm' => 1,
            ]),
            $back
        );
        echo $OUTPUT->footer();
        exit;
    }

    $result = \local_catquizlab\local\experiment_resume::resume($target);
    \local_catquizlab\local\debug_trace::record('ui', 'resumeexperiment', ['experimentid' => $target] + $result);
    redirect(
        $back,
        $result['ok'] ? get_string('resume:done', $component, (object) $result)
            . (($result['held'] ?? 0) > 0 ? ' ' . get_string('resume:doneheld', $component, $result['held']) : '')
            : get_string('resume:not_' . $result['reason'], $component),
        null,
        $result['ok'] ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

// Continue the whole experiment (#186 AK01): every run that is not done goes on — set up again where its setup failed
// or never happened, started, released, unpaused or resumed. Shown first, run by run with its status and blocker and
// what a reset of a setup removes; then, on a second POST, done.
if ($action === 'continueexperiment') {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $target = optional_param('experimentid', 0, PARAM_INT) ?: required_param('id', PARAM_INT);
    $back = new moodle_url('/local/catquizlab/runs.php', ['experimentid' => $target]);
    $preview = \local_catquizlab\local\experiment_continue::preview($target);
    if (!$preview['ok']) {
        redirect(
            $back,
            get_string('continue:not_' . $preview['reason'], $component),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
    if (!optional_param('confirm', 0, PARAM_BOOL) || !data_submitted()) {
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('continue:heading', $component), 3);
        echo \local_catquizlab\output\resume_view::continue_table($preview);
        // The database's readiness for what the Continue starts (#182 AK06, re-audit 03.12.2026 §3.12): as before a
        // resume, read-only, a hint before the decision, read again on request.
        $facts = \local_catquizlab\local\db_readiness::facts(optional_param('dbrefresh', 0, PARAM_BOOL));
        $plan = \local_catquizlab\local\db_readiness::plan($target);
        echo \local_catquizlab\output\db_readiness_view::render($facts, \local_catquizlab\local\db_readiness::evaluate(
            $facts,
            $plan,
            \local_catquizlab\local\db_readiness::need($plan, 0, $facts)
        ));
        echo html_writer::link(new moodle_url('/local/catquizlab/runs.php', ['action' => 'continueexperiment',
            'experimentid' => $target, 'sesskey' => sesskey(), 'dbrefresh' => 1]), get_string('dbready:refresh', $component));
        echo $OUTPUT->confirm(
            get_string('continue:confirm', $component, (object) $preview['totals']),
            new moodle_url('/local/catquizlab/runs.php', [
                'action' => 'continueexperiment', 'experimentid' => $target, 'sesskey' => sesskey(), 'confirm' => 1,
            ]),
            $back
        );
        echo $OUTPUT->footer();
        exit;
    }

    $result = \local_catquizlab\local\experiment_continue::continue($target);
    \local_catquizlab\local\debug_trace::record('ui', 'continueexperiment', ['experimentid' => $target] + $result);
    $message = $result['ok'] ? get_string('continue:done', $component, (object) $result)
        : get_string('continue:not_' . $result['reason'], $component);
    if ($result['ok'] && $result['failed'] !== []) {
        $message .= ' ' . get_string('continue:failedruns', $component, implode('; ', array_map(
            static fn(array $f): string => ($f['runid'] > 0 ? '#' . $f['runid'] . ': ' : '') . $f['reason'],
            $result['failed']
        )));
    }
    redirect($back, $message, null, $result['ok'] && $result['failed'] === []
        ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING);
}

// The other way, and destructive (#165 AK6): every run the stop cancelled reset and run again from the start. Its
// sittings, people, items and results are deleted for good; the inventory is shown first and the deletion has to be
// confirmed in its own words.
if ($action === 'restartstopped') {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $target = required_param('experimentid', PARAM_INT);
    $back = new moodle_url('/local/catquizlab/runs.php', ['experimentid' => $target]);
    $inventory = \local_catquizlab\local\experiment_resume::restart_inventory($target);
    if ($inventory['runs'] === []) {
        redirect($back, get_string('resume:not_nothing', $component), null, \core\output\notification::NOTIFY_INFO);
    }
    if (!optional_param('confirm', 0, PARAM_BOOL) || !data_submitted() || !optional_param('understood', 0, PARAM_BOOL)) {
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('restart:heading', $component), 3);
        echo html_writer::div(
            get_string('restart:warning', $component, (object) $inventory['totals']),
            'alert alert-danger',
            ['role' => 'alert']
        );
        echo \local_catquizlab\output\resume_view::restart_table($inventory);
        echo html_writer::start_tag('form', ['method' => 'post', 'action' => (new moodle_url('/local/catquizlab/runs.php'))
            ->out(false), 'data-region' => 'catquizlab-restartstopped']);
        foreach (['action' => 'restartstopped', 'experimentid' => $target, 'sesskey' => sesskey(), 'confirm' => 1] as $k => $v) {
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $k, 'value' => $v]);
        }
        echo html_writer::div(
            html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'understood', 'value' => 1,
                'id' => 'catquizlab-restart-understood', 'class' => 'form-check-input', 'required' => 'required'])
            . html_writer::label(
                get_string('restart:understood', $component),
                'catquizlab-restart-understood',
                false,
                ['class' => 'form-check-label']
            ),
            'form-check mb-3'
        );
        echo html_writer::tag(
            'button',
            get_string('restart:confirmbutton', $component),
            ['type' => 'submit', 'class' => 'btn btn-danger me-2']
        );
        echo html_writer::link($back, get_string('cancel'), ['class' => 'btn btn-secondary']);
        echo html_writer::end_tag('form');
        echo $OUTPUT->footer();
        exit;
    }

    $results = [];
    foreach ($inventory['runs'] as $run) {
        $results[(int) $run['runid']] = \local_catquizlab\local\run_lifecycle::reset_and_rerun((int) $run['runid']);
    }
    $ok = count(array_filter($results, static fn(array $r): bool => !empty($r['ok'])));
    \local_catquizlab\local\debug_trace::record('ui', 'restartstopped', ['experimentid' => $target, 'runs' => count($results),
        'restarted' => $ok]);
    $failures = array_filter($results, static fn(array $r): bool => empty($r['ok']));
    redirect(
        $back,
        get_string('restart:done', $component, (object) ['restarted' => $ok, 'runs' => count($results)])
            . ($failures === [] ? '' : ' ' . get_string('restart:failedruns', $component, implode(', ', array_map(
                static fn(int $runid, array $r): string => '#' . $runid . ' (' . ($r['reason'] ?: '?') . ')',
                array_keys($failures),
                $failures
            )))),
        null,
        $failures === [] ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

// Runs created and never started (incident 2026-11-09): started in the background, each by its own setup
// task, exactly as "Start runs" on the experiment page does.
if ($action === 'startruns') {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $target = required_param('experimentid', PARAM_INT);
    $started = \local_catquizlab\local\run_lifecycle::start_drafts($target, [], $context);
    \local_catquizlab\local\debug_trace::record('ui', 'startruns', ['experimentid' => $target] + $started);

    $back = new moodle_url('/local/catquizlab/runs.php', ['experimentid' => $target]);
    if ($started['started'] === 0) {
        redirect(
            $back,
            get_string(
                'run:startblocked',
                $component,
                \local_catquizlab\local\reason_catalog::text((string) $started['reason'])
            ),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
    redirect(
        $back,
        trim(get_string('runner:runsstarted', $component, $started['started']) . ' '
            . \local_catquizlab\local\execution_queue::started_outside_note($target)),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'startexperiment') {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $target = required_param('experimentid', PARAM_INT);
    // The one start (#151): accepted and put in the line, nothing more in this request. Preparing, workers,
    // sittings, traces and results follow by themselves; this page says how far they are.
    $started = \local_catquizlab\local\experiment_runner::start($target);

    $back = new moodle_url('/local/catquizlab/runs.php', ['experimentid' => $target]);
    if ($started['ok']) {
        $message = get_string('runner:accepted', $component, $started['position']);
        if (\local_catquizlab\local\global_control::mode() === \local_catquizlab\local\global_control::PAUSED) {
            // Accepted into the line; nothing begins before the operator resumes all execution (#194).
            $message .= ' ' . get_string('global:acceptedpaused', $component);
        }
        if ($started['warning'] !== '') {
            $message .= ' ' . get_string('runner:acceptedwaiting', $component, s($started['warning']));
        }
    } else if ($started['reason'] === 'being-deleted') {
        $message = get_string('runner:beingdeleted', $component);
    } else if (strpos($started['reason'], 'global-') === 0) {
        // Stopped or blocked by the global control (#194).
        $message = get_string('global:refused_' . $started['reason'], $component);
    } else if ($started['reason'] === 'invalid-definition') {
        $message = get_string('runner:invaliddefinition', $component, s($started['detail']));
    } else {
        $message = get_string('runner:notstartable', $component, get_string(
            'runner:state' . (strpos($started['reason'], 'not-startable-') === 0
                ? substr($started['reason'], strlen('not-startable-')) : 'blocked'),
            $component
        ));
    }

    redirect(
        $back,
        $message,
        null,
        $started['ok'] && $started['warning'] === ''
            ? \core\output\notification::NOTIFY_SUCCESS
            : \core\output\notification::NOTIFY_WARNING
    );
}

// Every held run at once. The cause behind the reported installation's held
// runs — starting abilities seeded at 0.0 — is removed by the reset itself, so
// eight runs held for the same reason need one press, not eight.
if ($action === 'resetallheld') {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $released = 0;
    $runs = 0;
    [$heldsql, $heldparams] = \local_catquizlab\local\circuit_breaker::held_sql();
    foreach ($DB->get_fieldset_select('local_catquizlab_run', 'id', $heldsql, $heldparams) as $heldid) {
        $reset = \local_catquizlab\local\circuit_breaker::reset_and_continue((int) $heldid);
        $released += (int) $reset['released'];
        $runs++;
    }

    redirect(
        new moodle_url('/local/catquizlab/runs.php'),
        get_string('circuit:resetall', $component, (object) ['runs' => $runs, 'released' => $released]),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// An ad-hoc task that is waiting out a failure delay, tried again now. Moodle
// backs a failed task off for up to a day; on an installation somebody is
// watching, waiting a day to find out whether the fix worked is the wrong unit
// of time. Core's own field, cleared the way core clears it.
if ($action === 'requeuetask' && optional_param('taskid', 0, PARAM_INT) > 0) {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $taskid = required_param('taskid', PARAM_INT);
    $record = $DB->get_record('task_adhoc', ['id' => $taskid]);

    if ($record !== false && strpos((string) $record->classname, 'local_catquizlab') !== false) {
        $DB->update_record('task_adhoc', (object) [
            'id'          => $taskid,
            'faildelay'   => 0,
            'nextruntime' => time(),
        ]);
        $message = get_string('task:requeued', $component);
        $level = \core\output\notification::NOTIFY_SUCCESS;
    } else {
        $message = get_string('task:notours', $component);
        $level = \core\output\notification::NOTIFY_WARNING;
    }

    redirect(new moodle_url('/local/catquizlab/runs.php'), $message, null, $level);
}

// Debug artefacts as a ZIP (#107): one sitting, a whole run, or a run's failed
// sittings. Only for those allowed to see debug material: screenshots and page
// snapshots show what a simulated person saw, and a run's design.
if ($action === 'artefactzip' && $runid > 0) {
    // By the download button's POST only (#149): its session key never in a URL.
    if (!data_submitted()) {
        throw new moodle_exception('invalidrequest', 'error');
    }
    require_sesskey();

    $scope = optional_param('scope', \local_catquizlab\local\artefact_store::SCOPE_RUN, PARAM_ALPHA);
    $zip = \local_catquizlab\local\artefact_store::zip_for_download(
        $scope,
        $runid,
        optional_param('attemptid', 0, PARAM_INT),
        $context
    );
    if ($zip === null) {
        redirect(
            new moodle_url('/local/catquizlab/runs.php', ['runid' => $runid]),
            get_string('artefacts:none', $component),
            null,
            \core\output\notification::NOTIFY_INFO
        );
    }
    send_file($zip, basename($zip), 0, 0, false, true, 'application/zip');
    die();
}

// The run's stored export files (#121): prepared in the background, listed below with their links.
if ($action === 'queueexport' && $runid > 0) {
    require_sesskey();
    require_capability('local/catquizlab:export', $context);
    \local_catquizlab\task\export_run::queue($runid, ['csv', 'json']);
    redirect(
        new moodle_url('/local/catquizlab/runs.php', ['runid' => $runid]),
        get_string('runexport:queued', $component),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// One sitting, not the whole run. The recovery a person actually wants when
// they are looking at the row that failed.
if ($action === 'requeueattempt' && optional_param('attemptid', 0, PARAM_INT) > 0) {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $attemptid = required_param('attemptid', PARAM_INT);
    $attempt = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid]);

    if ($attempt !== false) {
        \local_catquizlab\local\attempt_history::record(
            $attemptid,
            \local_catquizlab\local\attempt_history::REQUEUED,
            ['detail' => (string) $attempt->lasterror]
        );
        $DB->update_record('local_catquizlab_attempt', (object) [
            'id' => $attemptid,
            'status' => \local_catquizlab\local\attempt_scheduler::STATUS_QUEUED,
            'tries' => 0, 'nextruntime' => 0, 'lasterror' => null,
            'leaseowner' => null, 'leaseexpires' => 0, 'timemodified' => time(),
        ]);
        \local_catquizlab\local\run_lifecycle::reopen_for_work((int) $attempt->runid);
    }

    redirect(
        new moodle_url('/local/catquizlab/runs.php', ['runid' => $attempt !== false ? (int) $attempt->runid : 0]),
        get_string('attempt:requeued', $component, $attemptid),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// One sitting on hold or failed for good, discarded and started again (#181 AK06, decision of 30.11.2026): its engine
// attempts are retired, not deleted, and the next execution starts a new one. What goes is shown first and confirmed.
if ($action === 'restartattempt' && optional_param('attemptid', 0, PARAM_INT) > 0) {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $attemptid = required_param('attemptid', PARAM_INT);
    $state = \local_catquizlab\local\sitting_recovery::state($attemptid);
    $back = new moodle_url('/local/catquizlab/runs.php', ['runid' => $state === null ? 0 : $state['sitting']['runid']]);
    if (!optional_param('confirm', 0, PARAM_BOOL) || !data_submitted()) {
        $open = array_filter($state === null ? [] : $state['candidates'], static fn(array $c): bool => !$c['retired']);
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('restartsitting:heading', $component, $attemptid), 3);
        $list = array_map(static fn(array $c): string => get_string('restartsitting:candidate', $component, (object) [
            'engine' => $c['engineattemptid'], 'state' => $c['state'], 'answered' => $c['answered'],
        ]), $open);
        echo html_writer::tag('p', get_string('restartsitting:inventory', $component, count($open)));
        if ($list !== []) {
            echo html_writer::alist($list, ['data-region' => 'catquizlab-restart-inventory']);
        }
        echo $OUTPUT->confirm(
            get_string('restartsitting:confirm', $component, $attemptid),
            new moodle_url('/local/catquizlab/runs.php', [
                'action' => 'restartattempt', 'attemptid' => $attemptid, 'sesskey' => sesskey(), 'confirm' => 1,
                // What was shown: confirmed again under the lock (order of 01.12.2026 §3.1).
                'shown' => implode(',', array_column($open, 'engineattemptid')),
            ]),
            $back
        );
        echo $OUTPUT->footer();
        exit;
    }

    $shown = optional_param('shown', '', PARAM_SEQUENCE);
    $done = \local_catquizlab\local\sitting_recovery::discard_and_restart(
        $attemptid,
        get_string('restartsitting:note', $component, fullname($USER)),
        (int) $USER->id,
        $shown === '' ? [] : array_map('intval', explode(',', $shown))
    );
    \local_catquizlab\local\debug_trace::record('ui', 'restartattempt', ['attemptid' => $attemptid] + $done);
    redirect(
        $back,
        $done['changed'] ? get_string('restartsitting:done', $component, $attemptid)
            : ($done['reason'] === 'changed-since-shown' ? get_string('restartsitting:changed', $component, $attemptid)
                : get_string('restartsitting:not', $component, (object) ['id' => $attemptid, 'reason' => $done['reason']])),
        null,
        $done['changed'] ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

// Every incomplete sitting of the run (#98): failed, stuck on an expired lease,
// or waiting out a delay. Collected sittings are never touched, and a sitting
// that keeps failing the same way is left for a deliberate single retry.
if ($action === 'requeueincomplete' && $runid > 0) {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $done = \local_catquizlab\local\run_lifecycle::requeue_incomplete($runid);

    redirect(
        new moodle_url('/local/catquizlab/runs.php', ['runid' => $runid]),
        get_string('attempt:requeuedincomplete', $component, (object) $done),
        null,
        $done['skipped'] > 0
            ? \core\output\notification::NOTIFY_WARNING
            : \core\output\notification::NOTIFY_SUCCESS
    );
}

// The sittings that gave up, once more. Not the same as continuing a held run:
// this run was never held, it simply has sittings that failed three times and
// will otherwise never reach its planned number.
if ($action === 'requeuefailed' && $runid > 0) {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $requeued = \local_catquizlab\local\run_lifecycle::requeue_failed($runid);

    redirect(
        new moodle_url('/local/catquizlab/runs.php', ['runid' => $runid]),
        $requeued > 0
            ? get_string('run:requeued', $component, $requeued)
            : get_string('run:nothingtorequeue', $component),
        null,
        $requeued > 0
            ? \core\output\notification::NOTIFY_SUCCESS
            : \core\output\notification::NOTIFY_INFO
    );
}

// Letting a held run try again, after somebody has dealt with the cause. Not
// offered automatically and not retried in a loop: the whole point of holding a
// run is that repeating it without a change repeats the failure.
if ($action === 'resetcircuit' && $runid > 0) {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $reset = \local_catquizlab\local\circuit_breaker::reset_and_continue($runid);

    redirect(
        new moodle_url('/local/catquizlab/runs.php', ['runid' => $runid]),
        $reset['ok']
            ? get_string('circuit:reset', $component, $reset['released'])
            : (strpos((string) ($reset['reason'] ?? ''), 'global-') === 0
                ? get_string('global:refused_' . ($reset['reason'] ?? ''), $component)
                : get_string('circuit:resumerefused', $component, $reset['reason'] ?? '')),
        null,
        $reset['ok'] ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

if ($action !== '' && $runid > 0) {
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);

    $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], '*', MUST_EXIST);
    $returnurl = new moodle_url('/local/catquizlab/runs.php', ['runid' => $runid]);

    if ($action === 'delete' || $action === 'deletedeep') {
        // Its own capability, as for an experiment: who may start and stop runs may not therefore destroy one.
        page_guard::require_purge();

        $deep = $action === 'deletedeep';
        $force = optional_param('force', 0, PARAM_BOOL);

        if (!optional_param('confirm', 0, PARAM_BOOL)) {
            // Irreversible, so it is confirmed against the run it names rather
            // than with a general "are you sure".
            echo $OUTPUT->header();
            echo $OUTPUT->confirm(
                get_string($deep ? 'purge:confirmrundeep' : 'purge:confirmrun', $component, $runid),
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => $action, 'sesskey' => sesskey(),
                    'confirm' => 1, 'force' => $force,
                ]),
                $returnurl
            );
            echo $OUTPUT->footer();
            exit;
        }

        $result = \local_catquizlab\local\purger::delete_run($runid, $deep, (bool) $force);
        if (!$result['ok']) {
            redirect(
                $returnurl,
                get_string('purge:refused', $component, reason_catalog::text((string) $result['reason'])),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }

        // The counts' line (purger::counts_line()) says "-" when nothing was removed, so the message is always the one
        // of a purge done.
        redirect(
            new moodle_url('/local/catquizlab/runs.php'),
            get_string('purge:done', $component, \local_catquizlab\local\purger::counts_line($result['removed']))
        );
    }


    if ($action === 'repairaccess') {
        require_sesskey();
        require_capability('local/catquizlab:execute', $context);

        $result = \local_catquizlab\local\access_readiness::repair($runid);

        redirect(
            $returnurl,
            $result['fixed'] === []
                ? get_string('access:repairnothing', $component)
                : get_string('access:repaired', $component, implode(', ', $result['fixed'])),
            null,
            $result['ok']
                ? \core\output\notification::NOTIFY_SUCCESS
                : \core\output\notification::NOTIFY_WARNING
        );
    }

    if ($action === 'cleanscales') {
        page_guard::require_purge();

        $result = \local_catquizlab\local\scale_inventory::cleanup($runid);
        if (!$result['ok']) {
            redirect(
                $returnurl,
                $result['reason'] === 'nothing-to-clean'
                    ? get_string('scales:cleanupnothing', $component)
                    : get_string('scales:cleanuprefused', $component, reason_catalog::text((string) $result['reason'])),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }

        $parts = [];
        $parts[] = \local_catquizlab\local\purger::counts_line($result['removed']);

        redirect($returnurl, get_string('scales:cleanupdone', $component, implode(', ', $parts)));
    }

    // One cancelled run goes on, keeping what it collected (#165 AK1), the way a stopped experiment does: shown first,
    // then confirmed. A run that cannot go on as it is says why, and resetting stays the other way.
    if ($action === 'resumerun') {
        $preview = \local_catquizlab\local\experiment_resume::preview((int) $run->experimentid, $runid);
        $entry = $preview['runs'][0] ?? null;
        if ($entry === null) {
            redirect($returnurl, get_string('resume:not_nothing', $component), null, \core\output\notification::NOTIFY_INFO);
        }
        if ($entry['action'] === \local_catquizlab\local\experiment_resume::BLOCKED) {
            redirect($returnurl, get_string(
                'resume:runblocked',
                $component,
                get_string('resume:blocker' . $entry['blocker'], $component)
            ), null, \core\output\notification::NOTIFY_WARNING);
        }
        if (!optional_param('confirm', 0, PARAM_BOOL)) {
            echo $OUTPUT->header();
            echo $OUTPUT->heading(get_string('resume:runheading', $component), 3);
            echo \local_catquizlab\output\resume_view::preview_table($preview);
            echo $OUTPUT->confirm(
                get_string('resume:runconfirm', $component, (object) $preview['totals']),
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'resumerun', 'sesskey' => sesskey(), 'confirm' => 1,
                ]),
                $returnurl
            );
            echo $OUTPUT->footer();
            exit;
        }
        $result = \local_catquizlab\local\experiment_resume::resume((int) $run->experimentid, $runid);
        \local_catquizlab\local\debug_trace::record('ui', 'resumerun', ['runid' => $runid] + $result);
        redirect(
            $returnurl,
            $result['ok'] ? get_string('resume:done', $component, (object) $result)
                . (($result['held'] ?? 0) > 0 ? ' ' . get_string('resume:doneheld', $component, $result['held']) : '')
                : get_string('resume:not_' . $result['reason'], $component),
            null,
            $result['ok'] ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
        );
    }

    if ($action === 'resetrerun') {
        require_sesskey();
        require_capability('local/catquizlab:execute', $context);

        if (!optional_param('confirm', 0, PARAM_BOOL)) {
            echo $OUTPUT->header();
            echo \local_catquizlab\output\shell::render('progress', 0);
            echo $OUTPUT->confirm(
                \local_catquizlab\local\run_lifecycle::reset_preview_message($runid, $component),
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'resetrerun', 'sesskey' => sesskey(), 'confirm' => 1,
                ]),
                $returnurl
            );
            echo $OUTPUT->footer();
            exit;
        }

        $result = \local_catquizlab\local\run_lifecycle::reset_and_rerun($runid);

        $parts = [];
        $parts[] = \local_catquizlab\local\purger::counts_line($result['removed']);

        redirect(
            $returnurl,
            $result['ok']
                ? get_string('run:resetrerun', $component, implode(', ', $parts) ?: '-')
                : get_string('run:resetrefused', $component, $result['reason'] ?: '-'),
            null,
            $result['ok']
                ? \core\output\notification::NOTIFY_SUCCESS
                : \core\output\notification::NOTIFY_WARNING
        );
    }

    if ($action === 'reset') {
        require_sesskey();
        require_capability('local/catquizlab:execute', $context);

        $result = \local_catquizlab\local\run_lifecycle::reset($runid);
        if (!$result['ok']) {
            redirect(
                $returnurl,
                get_string('run:resetrefused', $component, reason_catalog::text((string) $result['reason'])),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }

        $parts = [];
        $parts[] = \local_catquizlab\local\purger::counts_line($result['removed']);

        redirect($returnurl, get_string('run:reset', $component, implode(', ', $parts) ?: '-'));
    }

    if ($action === 'provision') {
        require_sesskey();
        require_capability('local/catquizlab:execute', $context);

        // Runs the orchestrator in this request rather than queueing it again:
        // the run is already waiting for a task, and queueing a second is how
        // somebody ends up with two.
        \core\session\manager::write_close();
        $result = \local_catquizlab\local\run_lifecycle::provision_now($runid);

        redirect(
            $returnurl,
            $result['ok']
                ? get_string('run:provisioned', $component)
                : get_string('run:provisionfailed', $component, $result['reason'] ?: '-'),
            null,
            $result['ok']
                ? \core\output\notification::NOTIFY_SUCCESS
                : \core\output\notification::NOTIFY_WARNING
        );
    }

    if ($action === 'recheck') {
        require_sesskey();
        require_capability('local/catquizlab:execute', $context);

        $result = \local_catquizlab\local\run_lifecycle::recheck($runid);
        redirect(
            $returnurl,
            $result['ok']
                ? get_string('run:rechecked', $component, $result['requeued'])
                : get_string('run:recheckfailed', $component, reason_catalog::text((string) $result['reason'])),
            null,
            $result['ok']
                ? \core\output\notification::NOTIFY_SUCCESS
                : \core\output\notification::NOTIFY_WARNING
        );
    }

    if ($action === 'start') {
        require_sesskey();
        require_capability('local/catquizlab:execute', $context);

        // The interface asks the lifecycle to start the run; it does not
        // orchestrate anything itself. A second copy of that decision here is a
        // second thing to keep in step with the tasks.
        $result = \local_catquizlab\local\run_lifecycle::start($runid, [], $context);
        // The database's readiness for this run (#182): said with the start, never a reason not to start.
        $readiness = '';
        if ($result['started']) {
            $facts = \local_catquizlab\local\db_readiness::facts();
            $plan = \local_catquizlab\local\db_readiness::plan(0, $runid);
            $findings = \local_catquizlab\local\db_readiness::evaluate($facts, $plan);
            $warns = array_column(array_filter($findings, static fn(array $f): bool => $f['status'] === 'warn'), 'text');
            $readiness = $warns === [] ? '' : ' ' . get_string('dbready:startwarn', $component, implode(' ', $warns));
        }
        if (!$result['started']) {
            redirect(
                $returnurl,
                get_string('run:startblocked', $component, reason_catalog::text((string) $result['reason'])),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }

        redirect($returnurl, trim(get_string('run:started', $component, 1) . ' '
            . \local_catquizlab\local\execution_queue::started_outside_note(
                (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid])
            )) . $readiness, null, $readiness === '' ? \core\output\notification::NOTIFY_INFO
                : \core\output\notification::NOTIFY_WARNING);
    }

    if ($action === 'cancel') {
        if (!registry::allowed_actions((int) $run->status)['cancel']) {
            redirect(
                $returnurl,
                get_string('run:cannotcancel', $component),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }
        // Cancelled, not failed: one records a decision, the other a defect,
        // and a list where both look alike hides the defects among the
        // decisions.
        \local_catquizlab\local\run_lifecycle::set_status($runid, registry::STATUS_CANCELLED, 'cancelled_by_user');
        $DB->set_field('local_catquizlab_run', 'timemodified', time(), ['id' => $runid]);
        // Its open sittings closed as the stop closes them (#166): cancelled by an operator, not failed — they used to
        // stay queued in a run that hands out nothing, counted as waiting for ever. A resume plays them (#165).
        \local_catquizlab\local\experiment_stop::close_sittings([$runid]);
        \local_catquizlab\event\run_aborted::create([
            'objectid' => $runid,
            'context'  => $context,
        ])->trigger();
        redirect(
            $returnurl,
            get_string('notice:runcancelled', $component),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    if ($action === 'reproduce') {
        // A reproduction is a new run with the original configuration: a new
        // id, the same seeds. Rewriting the original would destroy the record
        // of what it did.
        if (!registry::allowed_actions((int) $run->status)['reproduce']) {
            redirect(
                $returnurl,
                get_string('run:cannotreproduce', $component),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }

        $newid = \local_catquizlab\local\run_lifecycle::reproduce((int) $run->id);
        redirect(
            new moodle_url('/local/catquizlab/runs.php', ['runid' => $newid]),
            get_string('notice:runreproduced', $component),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    redirect($returnurl);
}

echo $OUTPUT->header();

// The same frame as every other CatQuizLab page: opening a run used to drop
// the reader out of the process they were in the middle of.
echo \local_catquizlab\output\shell::render('progress', optional_param('experimentid', 0, PARAM_INT));

// Without a run named, this is step 3 itself: what is happening, why, or why it
// is not. The answer used to need four pages — runs here, tasks and workers on
// the operations page, the queue on a third, recovery on a fourth — and holding
// the pieces together was left to the reader.
if ($runid === 0) {
    // The global execution control first (#194 AK01), on its own: an experiment whose status cannot be read does not
    // hide it.
    echo \local_catquizlab\output\global_control_view::render(
        has_capability('local/catquizlab:operateglobal', context_system::instance())
    );
    // The engine's prior population minimum, beside the execution's state (#193): read only, nothing changed.
    echo \local_catquizlab\local\population_notice::render();
    // This is the page somebody watches while a run is playing, so it is the
    // page that has to keep itself current. It was the one page without the
    // updater.
    // The interrupted-updating message, so the module can show it without a
    // second round trip at the moment the round trips are failing.
    $PAGE->requires->strings_for_js(['live:interrupted', 'live:reconnect', 'eta:asof', 'eta:stale'], $component);
    $PAGE->requires->js_call_amd('local_catquizlab/section', 'init');
    $live = \local_catquizlab\local\live_revision::of(optional_param('experimentid', 0, PARAM_INT));
    $PAGE->requires->js_call_amd('local_catquizlab/livestatus', 'init', [
        \local_catquizlab\external\live_status::current_shape(optional_param('experimentid', 0, PARAM_INT)),
        optional_param('experimentid', 0, PARAM_INT),
        optional_param('xpage', 0, PARAM_INT),
        // Read before the view below is made: a change in between is another revision, and the first poll shows it.
        $live['settled'] ? $live['revision'] : '',
    ]);

    echo $OUTPUT->render_from_template(
        'local_catquizlab/progress',
        \local_catquizlab\local\progress_view::context(optional_param('experimentid', 0, PARAM_INT))
    );

    // And then the full, filterable list below it. The view above answers "what
    // is happening"; the list answers "show me the ones matching this", and
    // replacing the second with the first would have taken the filters away.
}

// A single run: its coordinates, manifest and metrics.
if ($runid > 0) {
    $detail = run_registry::detail($runid);
    $run = $detail['run'];

    echo $OUTPUT->heading(get_string('heading:rundetail', $component, $runid));

    // A twin more than once in this run (#116): said where it cannot be missed,
    // with what it affects. The plugin deletes nothing — which rows go is the
    // operator's decision, and their sittings may hold results already.
    $integrity = \local_catquizlab\local\person_integrity::check_run($runid);
    if ($integrity['duplicates'] !== []) {
        $extra = array_sum(array_column($integrity['duplicates'], 'rows')) - count($integrity['duplicates']);
        echo $OUTPUT->notification(get_string('integrity:duplicatetwins', $component, (object) [
            'twins' => count($integrity['duplicates']), 'extra' => $extra, 'rows' => $integrity['rows'],
            'distinct' => $integrity['distinct'],
            'examples' => implode(', ', array_slice(array_column($integrity['duplicates'], 'twinid'), 0, 5)),
        ]), \core\output\notification::NOTIFY_ERROR);
    }

    if ($detail['failure'] !== null) {
        echo $OUTPUT->notification($detail['failure'], \core\output\notification::NOTIFY_ERROR);
    }

    $table = new html_table();
    $table->attributes['class'] = 'generaltable table-sm w-auto';
    $table->head = [get_string('preview:quantity', $component), get_string('preview:value', $component)];
    $table->data = [
        [get_string('run:experiment', $component), s($run['experiment'])],
        [get_string('run:cellkey', $component), s($run['cellkey'])],
        [get_string('run:status', $component), s($run['statuslabel'])],
        [get_string('form:strategy', $component), s($run['strategylabel']) . ' (' . s($run['strategy']) . ')'],
        [get_string('form:model', $component), s($run['modellabel'])],
        [get_string('form:variant', $component), s(run_registry::group_label('variant', $run['variant']))],
        [get_string('form:stratum', $component), s(run_registry::group_label('stratum', $run['stratum']))],
        [get_string('form:severity', $component), s(run_registry::group_label('severity', $run['severity']))],
        [get_string('form:replications', $component), $run['replication']],
        [get_string('form:seed', $component), $run['masterseed']],
        [get_string('run:runseed', $component), $run['seed']],
        [get_string('run:progress', $component), $run['progress'] . '%'],
    ];
    echo \local_catquizlab\output\accessible_table::render($table);

    // The parameters this run was given, and what the engine holds for its
    // test (#104): read back from the engine, not repeated from the
    // definition. Where a strategy does not use a parameter, it says so.
    $engine = \local_catquizlab\local\provisioning_check::compare($runid);
    $fmt = static function (mixed $value): string {
        if ($value === -1) {
            return get_string('budget:unlimited', 'local_catquizlab');
        }
        // The engine's sentinel values, in words: the values stay what the engine holds, the reader reads them.
        if ($value === \local_catquizlab\local\strategy_parameters::ALL_ITEMS) {
            return get_string('contract:allitemsvalue', 'local_catquizlab');
        }
        if ($value === \local_catquizlab\local\strategy_parameters::NEUTRALISED) {
            return get_string('contract:neutralisedvalue', 'local_catquizlab');
        }
        return is_scalar($value) ? (string) $value : (string) json_encode($value);
    };
    $defined = static function (mixed $value) use ($fmt): string {
        return \local_catquizlab\local\experiment_definition::is_unlimited($value)
            ? get_string('budget:unlimited', 'local_catquizlab')
            : $fmt($value);
    };
    // The chain of every parameter (#123): what the cell asked for, what the
    // provisioning made of it, what the engine holds, what the sittings did —
    // each with its status, and every sitting that broke a limit named.
    $contract = \local_catquizlab\local\run_contract::chain($runid);
    $labels = [
        'strategy' => get_string('form:strategy', $component),
        'maxquestions' => get_string('form:globalmax', $component),
        'minquestions' => get_string('form:globalmin', $component),
        'maxquestionspersubscale' => get_string('form:subscalemax', $component),
        'minquestionspersubscale' => get_string('form:subscalemin', $component),
        'se_min' => get_string('form:semin', $component),
        'se_max' => get_string('form:semax', $component),
        'includepilot' => get_string('contract:pilot', $component),
        'scale_min' => get_string('contract:scalemin', $component),
        'scale_max' => get_string('contract:scalemax', $component),
        'allitems' => get_string('form:allitems_short', $component),
    ];
    $statusclass = [
        'ok' => 'bg-success text-white', 'neutralised' => 'bg-secondary text-dark', 'defaulted' => 'bg-info text-white',
        'replaced' => 'bg-warning text-dark', 'drift' => 'bg-danger text-white', 'violated' => 'bg-danger text-white',
        'unknown' => 'bg-light text-dark',
    ];
    $paramtable = new html_table();
    $paramtable->attributes['class'] = 'generaltable table-sm w-auto';
    $paramtable->attributes['data-region'] = 'catquizlab-effective-parameters';
    $paramtable->head = [
        get_string('effective:parameter', $component),
        get_string('contract:requested', $component),
        get_string('contract:effective', $component),
        get_string('effective:engine', $component),
        get_string('contract:observed', $component),
        get_string('contract:status', $component),
    ];
    foreach ($contract['rows'] as $row) {
        $paramtable->data[] = [
            $labels[$row['param']] ?? s($row['param']),
            $row['requested'] === null ? get_string('contract:notrequested', $component) : s($defined($row['requested'])),
            s($fmt($row['effective'])),
            $row['provisioned'] === null ? '—' : s($fmt($row['provisioned'])),
            $row['observed'] === null ? '—' : s($fmt($row['observed'])),
            html_writer::span(
                get_string('contract:' . $row['status'], $component),
                'badge ' . $statusclass[$row['status']],
                ['data-status' => $row['status']]
            ),
        ];
    }
    echo $OUTPUT->heading(get_string('effective:heading', $component), 4);
    echo html_writer::tag('p', get_string('contract:explain', $component), ['class' => 'small text-muted']);
    echo \local_catquizlab\output\accessible_table::render($paramtable);
    if ($engine['checked'] !== []) {
        echo $OUTPUT->notification(
            $engine['ok'] ? get_string('effective:match', $component) : implode(' ', $engine['differences']),
            $engine['ok'] ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_ERROR
        );
    }
    if (!empty($contract['violations'])) {
        $violationlines = [];
        foreach ($contract['violations'] as $rule => $count) {
            $sittings = array_keys(array_filter(
                (array) $contract['violatingsittings'],
                static fn(array $rules): bool => in_array($rule, $rules, true)
            ));
            // One sentence per rule, its parts placed by the language (#123).
            $violationlines[] = html_writer::tag(
                'li',
                get_string('contract:violationline', $component, (object) [
                    'rule' => get_string('contractrule:' . $rule, $component),
                    'kind' => get_string('contract:kind_' . \local_catquizlab\local\run_contract::RULES[$rule], $component),
                    'count' => $count,
                    'sittings' => implode(', ', array_map(
                        static fn(int $id): string => html_writer::link(
                            new moodle_url('/local/catquizlab/runs.php', ['runid' => $runid, 'attemptid' => $id]),
                            '#' . $id
                        ),
                        array_slice($sittings, 0, 20)
                    )) . (count($sittings) > 20 ? ', …' : ''),
                ]),
                ['data-rule' => $rule]
            );
        }
        echo $OUTPUT->notification(
            get_string('contract:violations', $component, (int) $contract['sittings'])
                . html_writer::tag('ul', implode('', $violationlines)),
            \core\output\notification::NOTIFY_ERROR
        );
    } else if (($contract['sittings'] ?? 0) > 0) {
        echo $OUTPUT->notification(
            get_string('contract:noviolations', $component, (int) $contract['sittings']),
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    // One row per sitting that did not simply work: what was tried, by which
    // worker, how it ended, and what to do about it. Only the interesting
    // ones — a run of a thousand collected sittings has nothing to say here.
    // Which sittings, by what is wrong with them (#98). "problems" is the
    // default: failed, retried, or with an error on record.
    $show = optional_param('show', 'problems', PARAM_ALPHA);
    $reason = optional_param('reason', '', PARAM_ALPHANUMEXT);
    $scheduler = \local_catquizlab\local\attempt_scheduler::class;
    $filters = [
        // Ever failed or put back, read from the history: the sitting's own
        // row is cleared by the retry, and a filter on that row alone hid the
        // very sittings whose history the page exists to show.
        // A sitting closed by an operator (#166) is no problem by that alone: its reason is the stop.
        'problems'   => ['runid = :runid AND (status = :failed OR tries > 1 OR (lasterror IS NOT NULL AND status <> :cancelled)'
            . ' OR id IN (SELECT attemptid FROM {local_catquizlab_attemptlog}'
            . ' WHERE runid = :logrunid AND outcome IN (:logfailed, :logrequeued)))', []],
        'failed'     => ['runid = :runid AND status = :failed', []],
        'cancelled'  => ['runid = :runid AND status = :cancelled', []],
        'retrydelay' => ['runid = :runid AND status = :queued AND nextruntime > :now', []],
        'running'    => ['runid = :runid AND status = :running', []],
        'stale'      => ['runid = :runid AND status = :running AND leaseexpires < :now', []],
        'queued'     => ['runid = :runid AND status = :queued', []],
        'noengine'   => ['runid = :runid AND status IN (:collected, :failed)'
            . ' AND (engineattemptid IS NULL OR engineattemptid = 0)', []],
        // Finished without a trace (#138): waiting for it now, or stored as collected by an earlier version.
        'notrace'    => ['runid = :runid AND ((status = :collected AND tracejson IS NULL) OR status = :tracepending)', []],
    ];
    if (!isset($filters[$show])) {
        $show = 'problems';
    }
    $filterparams = [
        'runid'     => $runid,
        'failed'    => $scheduler::STATUS_FAILED,
        'cancelled' => $scheduler::STATUS_CANCELLED,
        'queued'    => $scheduler::STATUS_QUEUED,
        'running'   => $scheduler::STATUS_RUNNING,
        'collected' => $scheduler::STATUS_COLLECTED,
        'tracepending' => $scheduler::STATUS_TRACEPENDING,
        'now'       => time(),
        'logrunid'    => $runid,
        'logfailed'   => \local_catquizlab\local\attempt_history::FAILED,
        'logrequeued' => \local_catquizlab\local\attempt_history::REQUEUED,
    ];
    // Only the placeholders each filter uses.
    preg_match_all('/:([a-z]+)/', $filters[$show][0], $used);
    $filterparams = array_intersect_key($filterparams, array_flip($used[1]));

    $choices = [];
    foreach (array_keys($filters) as $key) {
        $choices[] = $key === $show
            ? html_writer::tag('strong', get_string('attemptfilter:' . $key, $component))
            : html_writer::link(
                new moodle_url('/local/catquizlab/runs.php', ['runid' => $runid, 'show' => $key]),
                get_string('attemptfilter:' . $key, $component)
            );
    }

    // Or by the normalised reason an execution ended with (#107).
    $where = $filters[$show][0];
    if ($reason !== '') {
        $where = 'runid = :runid AND id IN (SELECT attemptid FROM {local_catquizlab_attemptlog}'
            . ' WHERE runid = :reasonrunid AND reasoncode = :reason)';
        $filterparams = ['runid' => $runid, 'reasonrunid' => $runid, 'reason' => $reason];
    }
    $codes = $DB->get_records_sql(
        'SELECT MIN(id) AS id, reasoncode, outcome, COUNT(1) AS n FROM {local_catquizlab_attemptlog}
          WHERE runid = :runid AND reasoncode IS NOT NULL GROUP BY reasoncode, outcome ORDER BY reasoncode',
        ['runid' => $runid]
    );
    // Why executions ended, apart from what else the history notes with a code: a cleanup is no end.
    $endedfor = [];
    $recorded = [];
    foreach ($codes as $code) {
        $label = \local_catquizlab\local\reason_catalog::label((string) $code->reasoncode) . ' (' . (int) $code->n . ')';
        $link = $code->reasoncode === $reason
            ? html_writer::tag('strong', s($label))
            : html_writer::link(
                new moodle_url('/local/catquizlab/runs.php', ['runid' => $runid, 'reason' => $code->reasoncode]),
                s($label),
                ['data-reason' => $code->reasoncode]
            );
        if (in_array($code->outcome, \local_catquizlab\local\attempt_history::NOTES, true)) {
            $recorded[] = $link;
        } else {
            $endedfor[] = $link;
        }
    }

    $troubled = $DB->get_records_select(
        'local_catquizlab_attempt',
        $where,
        $filterparams,
        'id ASC',
        'id, personid, status, tries, engineattemptid, leaseowner, lasterror, timemodified, completionjson',
        0,
        200
    );

    // The engine's request timing for this run's sittings (#110, local_catquiz #136).
    echo \local_catquizlab\output\engine_perf_view::render($runid);

    echo $OUTPUT->heading(get_string('attempt:diagnostics', $component), 4);
    echo html_writer::tag('p', get_string('attempt:diagnosticsexplain', $component), ['class' => 'text-muted']);
    echo html_writer::tag('p', implode(' · ', $choices), ['class' => 'small']);
    $filterlines = [['reason:filter', $endedfor, 'reasons'], ['reason:recordedfilter', $recorded, 'recorded']];
    foreach ($filterlines as [$heading, $links, $region]) {
        if ($links !== []) {
            echo html_writer::tag(
                'p',
                get_string($heading, $component) . ': ' . implode(' · ', $links),
                ['class' => 'small', 'data-region' => 'catquizlab-' . $region]
            );
        }
    }
    $candebug = has_capability('local/catquizlab:debug', $context);
    if ($candebug) {
        $zipbutton = static function (string $scope, string $label, int $attemptid = 0) use ($runid, $component): string {
            global $OUTPUT;
            // Offered only where there is something to put in it: a button that
            // answers with "nothing to download" is a broken download (#121).
            if (\local_catquizlab\local\artefact_store::count_in_scope($scope, $runid, $attemptid) === 0) {
                return html_writer::tag('button', s($label), [
                    'type' => 'button', 'class' => 'btn btn-secondary me-1', 'disabled' => 'disabled',
                    'title' => get_string('artefacts:none', $component),
                    'data-region' => 'catquizlab-zip-' . $scope . '-empty',
                ]);
            }
            return $OUTPUT->single_button(new moodle_url('/local/catquizlab/runs.php', [
                'runid' => $runid, 'action' => 'artefactzip', 'scope' => $scope,
                'attemptid' => $attemptid, 'sesskey' => sesskey(),
            ]), $label, 'post');
        };
        echo html_writer::div(
            $zipbutton(\local_catquizlab\local\artefact_store::SCOPE_RUN, get_string('artefacts:ziprun', $component))
            . $zipbutton(\local_catquizlab\local\artefact_store::SCOPE_FAILED, get_string('artefacts:zipfailed', $component)),
            'd-flex flex-wrap mb-2'
        );
    }

    // Stored export files of this run (#121): the files a background export wrote, each a link, and the button that
    // writes them. Only with the right to export, the same as the results page's downloads.
    if (has_capability('local/catquizlab:export', $context)) {
        echo html_writer::tag('h4', get_string('runexport:heading', $component), ['class' => 'h6 mt-3']);
        $files = \local_catquizlab\local\run_exporter::stored_files($runid);
        if ($files === []) {
            echo html_writer::tag('p', get_string('runexport:none', $component), ['class' => 'small text-muted mb-1',
                'data-region' => 'catquizlab-runexport-none']);
        } else {
            $items = [];
            foreach ($files as $file) {
                $items[] = html_writer::link($file['url'], s($file['filename']))
                    . html_writer::span(' · ' . display_size($file['size']) . ' · ' . userdate($file['modified']), 'text-muted');
            }
            echo html_writer::alist($items, ['class' => 'small mb-1', 'data-region' => 'catquizlab-runexport-files']);
        }
        echo $OUTPUT->single_button(new moodle_url('/local/catquizlab/runs.php', [
            'runid' => $runid, 'action' => 'queueexport', 'sesskey' => sesskey(),
        ]), get_string('runexport:queue', $component), 'post', ['class' => 'mb-2']);
    }

    echo html_writer::tag(
        'form',
        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'requeueincomplete'])
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'runid', 'value' => $runid])
        . html_writer::tag('button', get_string('attempt:requeueincomplete', $component), [
            'type' => 'submit', 'class' => 'btn btn-sm btn-outline-primary mb-2',
        ]),
        ['method' => 'post', 'action' => (new moodle_url('/local/catquizlab/runs.php'))->out(false)]
    );

    if ($troubled === []) {
        echo html_writer::tag('p', get_string('attemptfilter:none', $component), ['class' => 'text-muted small']);
    } else {
        // Whether its failed sittings can be started again (#181 AK06): its activity is there, it was not cancelled.
        $restartable = has_capability('local/catquizlab:execute', $context)
            && \local_catquizlab\local\sitting_recovery::restartable($runid);
        $attempttable = new html_table();
        $attempttable->attributes['class'] = 'generaltable table-sm';
        $attempttable->head = [
            get_string('attempt:id', $component),
            get_string('attempt:person', $component),
            get_string('attempt:status', $component),
            get_string('attempt:tries', $component),
            get_string('attempt:engineattempt', $component),
            get_string('attempt:worker', $component),
            get_string('attempt:when', $component),
            get_string('attempt:error', $component),
            '',
        ];

        foreach ($troubled as $row) {
            $history = \local_catquizlab\local\attempt_history::of_attempt((int) $row->id);
            $state = \local_catquizlab\local\attempt_scheduler::state_in_words($row, $history);
            $error = \local_catquizlab\local\attempt_history::redact((string) ($row->lasterror ?? ''));
            if ((int) $row->status === \local_catquizlab\local\attempt_scheduler::STATUS_CANCELLED) {
                // The stop's own reason, in the reader's language (#166): stored as a code, not as text.
                $error = \local_catquizlab\local\attempt_scheduler::status_label((int) $row->status);
            } else if ($error === '') {
                // Cleared by a retry; the history still has it.
                $error = \local_catquizlab\local\attempt_history::last_failure((int) $row->id);
            }

            $lines = '';
            foreach ($history as $entry) {
                // The diagnosis in its fields where it could be taken apart
                // (#98); the reported text only where it could not.
                $facts = [];
                foreach (['phase', 'slot', 'page', 'errorcode', 'exception', 'error'] as $field) {
                    if (isset($entry['diagnosis'][$field]) && $entry['diagnosis'][$field] !== '') {
                        $facts[] = get_string('diagnosis:' . $field, $component) . ': '
                            . s((string) $entry['diagnosis'][$field]);
                    }
                }
                if (isset($entry['diagnosis']['file'])) {
                    $facts[] = s($entry['diagnosis']['file'] . ':' . ($entry['diagnosis']['line'] ?? '?'));
                }
                // The transport failure in its fields, and the browser's last
                // events before the failure (#100).
                if (!empty($entry['diagnosis']['transport']['wsfunction'])) {
                    $t = $entry['diagnosis']['transport'];
                    $facts[] = get_string('diagnosis:transport', $component) . ': ' . s(trim(
                        $t['wsfunction'] . ' ' . ($t['status'] ? 'HTTP ' . $t['status'] . ' ' : '')
                        . ($t['code'] ?? '') . ' ' . ($t['elapsedms'] ?? '') . ' ms'
                    ));
                }
                $browserevents = array_slice((array) ($entry['diagnosis']['browser']['events'] ?? []), -6);
                foreach ($browserevents as $event) {
                    $facts[] = s(($event['type'] ?? '') . ': ' . \core_text::substr((string) ($event['detail'] ?? ''), 0, 160));
                }
                if (!empty($entry['diagnosis']['artefacts']['path'])) {
                    $facts[] = get_string('diagnosis:artefacts', $component) . ': '
                        . s($entry['diagnosis']['artefacts']['path']) . ' ('
                        . s(implode(', ', (array) ($entry['diagnosis']['artefacts']['files'] ?? []))) . ')';
                }
                $text = $facts !== []
                    ? implode(' · ', $facts)
                    : s(\core_text::substr($entry['text'], 0, 400));
                // A failed execution in its parts (#187 AK05): primary and follow-up error, engine attempt and question
                // usage with the answers stored, the execution, and what to do next.
                if ($entry['failed']) {
                    $parts = \local_catquizlab\local\attempt_history::failure_parts($entry);
                    $said = [];
                    foreach (['primary', 'followup', 'unbound', 'earlier', 'server', 'next'] as $part) {
                        $partvalue = $parts[$part] ?? '';
                        if ($partvalue !== '') {
                            $said[] = html_writer::tag(
                                'span',
                                get_string('failure:' . $part, $component) . ': ' . s($partvalue),
                                ['data-failure' => $part]
                            );
                        }
                    }
                    $said[] = html_writer::tag('span', s($parts['execution']), ['data-failure' => 'execution']);
                    $text .= html_writer::div(implode(' · ', $said), 'small', ['data-region' => 'catquizlab-failure',
                        'data-category' => $parts['category']]);
                }

                $link = '';
                if ($entry['correlationid'] !== '') {
                    $link = ' ' . html_writer::link(
                        new moodle_url('/local/catquizlab/logs.php', [
                            'correlationid' => $entry['correlationid'],
                            'hours'         => 0,
                        ]),
                        get_string('attempt:logofthis', $component)
                    );
                }

                $lines .= html_writer::tag(
                    'li',
                    get_string('attempt:historyline', $component, (object) [
                        'try'     => $entry['tryno'],
                        'outcome' => $entry['outcomelabel'],
                        'when'    => $entry['when'],
                    ]) . ($entry['reasonlabel'] !== ''
                        ? ' ' . html_writer::tag('span', s($entry['reasonlabel']), [
                            'class' => 'badge bg-secondary text-dark', 'data-reason' => $entry['reasoncode'],
                        ])
                        : '') . $link
                    . ($text !== '' ? html_writer::tag('div', $text, ['class' => 'text-muted']) : ''),
                    ['class' => $entry['failed'] ? 'text-danger' : '']
                );
            }

            // Which artefacts exist for this sitting, and when they were written.
            $artefacts = '';
            foreach (\local_catquizlab\local\artefact_store::list_for_attempt((int) $row->id) as $execution) {
                $names = array_map(static fn(array $f): string => $f['name'], $execution['files']);
                $written = max(array_map(static fn(array $f): int => (int) $f['time'], $execution['files']) ?: [0]);
                $artefacts .= html_writer::div(get_string('artefacts:line', $component, (object) [
                    'execution' => $execution['execution'],
                    'files'     => implode(', ', $names),
                    'written'   => $written > 0 ? userdate($written) : '—',
                ]), 'small text-muted', ['data-region' => 'catquizlab-artefacts']);
            }
            if ($artefacts !== '') {
                $lines .= html_writer::tag('li', $artefacts);
            }

            $action = '';
            if ($artefacts !== '' && has_capability('local/catquizlab:debug', $context)) {
                $action .= $OUTPUT->single_button(new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'artefactzip',
                    'scope' => \local_catquizlab\local\artefact_store::SCOPE_ATTEMPT,
                    'attemptid' => (int) $row->id, 'sesskey' => sesskey(),
                ]), get_string('artefacts:zipattempt', $component), 'post');
            }
            if ((int) $row->status === \local_catquizlab\local\attempt_scheduler::STATUS_FAILED) {
                $action .= html_writer::tag(
                    'form',
                    html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
                    . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'requeueattempt'])
                    . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'attemptid', 'value' => $row->id])
                    . html_writer::tag('button', get_string('attempt:requeueone', $component), [
                        'type' => 'submit', 'class' => 'btn btn-sm btn-outline-secondary',
                    ]),
                    ['method' => 'post', 'action' => (new moodle_url('/local/catquizlab/runs.php'))->out(false)]
                );
                // The other way (#181 AK06): discard what it played and start it again, after a confirmation.
                if ($restartable) {
                    $action .= html_writer::tag(
                        'form',
                        html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
                        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'restartattempt'])
                        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'attemptid', 'value' => $row->id])
                        . html_writer::tag('button', get_string('attempt:restartone', $component), [
                            'type' => 'submit', 'class' => 'btn btn-sm btn-outline-danger',
                            'data-action' => 'catquizlab-restart',
                        ]),
                        ['method' => 'post', 'action' => (new moodle_url('/local/catquizlab/runs.php'))->out(false)]
                    );
                }
            }

            // Straight into the log, filtered to this sitting (#98): one click
            // from "this failed" to everything that was recorded about it.
            $logurl = new moodle_url('/local/catquizlab/logs.php', [
                'runid'     => $runid,
                // The sitting, under its own name since 0.7.13: "attemptno" is
                // the lifecycle attempt of a run, and would find nothing here.
                'attemptid' => (int) $row->id,
                'hours'     => 0,
            ]);

            $attempttable->data[] = [
                html_writer::link($logurl, $row->id, ['title' => get_string('attempt:openlog', $component)]),
                $row->personid,
                html_writer::span(s($state['label']), '', ['data-state' => $state['code']]),
                $row->tries,
                $row->engineattemptid ?: '-',
                $row->leaseowner ?: '-',
                userdate((int) $row->timemodified),
                ($error !== '' ? html_writer::tag('div', s(\core_text::substr($error, 0, 300))) : '')
                    . ($lines !== '' ? html_writer::tag('ul', $lines, ['class' => 'small mb-0 ps-3']) : ''),
                $action,
            ];
        }

        echo \local_catquizlab\output\accessible_table::render($attempttable);
    }

    // Whether the simulated person can reach the test at all. An access failure
    // must never surface as a missing question: the two need completely
    // different responses, and only one of them is about the test.
    $access = \local_catquizlab\local\access_readiness::check($runid);
    if ($access['checks'] !== []) {
        echo $OUTPUT->heading(get_string('access:heading', $component), 4);
        echo $OUTPUT->notification(
            $access['summary'],
            $access['ok']
                ? \core\output\notification::NOTIFY_SUCCESS
                : \core\output\notification::NOTIFY_ERROR
        );

        if (!$access['ok']) {
            $accesstable = new html_table();
            foreach ($access['checks'] as $check) {
                $accesstable->data[] = [
                    $check['ok'] ? '&check;' : '&times;',
                    s($check['label']),
                    s($check['detail']),
                ];
            }
            echo \local_catquizlab\output\accessible_table::render($accesstable);

            echo $OUTPUT->single_button(
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'repairaccess', 'sesskey' => sesskey(),
                ]),
                get_string('access:repair', $component),
                'post'
            );
        }
    }

    // Whether the tree is sound, in the plugin's own terms. The old failure
    // was a database warning about a call; this is a statement about the run.
    $scalehealth = \local_catquizlab\local\scale_health::check($runid);
    if (!$scalehealth['ok'] || count($scalehealth['checks']) > 1) {
        echo $OUTPUT->heading(get_string('scalehealth:heading', $component), 4);
        echo $OUTPUT->notification(
            $scalehealth['summary'],
            $scalehealth['ok']
                ? \core\output\notification::NOTIFY_SUCCESS
                : \core\output\notification::NOTIFY_ERROR
        );

        $healthtable = new html_table();
        foreach ($scalehealth['checks'] as $check) {
            $healthtable->data[] = [
                $check['ok'] ? '&check;' : '&times;',
                s($check['label']),
                s($check['detail']),
            ];
        }
        echo \local_catquizlab\output\accessible_table::render($healthtable);
    }

    // The scale generations this run owns. One is the normal case and says
    // nothing; several is a data defect worth naming here, where somebody is
    // looking at the run it affects.
    $generations = \local_catquizlab\local\scale_inventory::generations($runid);
    if (count($generations) > 1) {
        echo $OUTPUT->heading(get_string('scales:heading', $component), 4);

        $scaletable = new html_table();
        $scaletable->head = [get_string('scales:root', $component), get_string('scales:context', $component),
            get_string('scales:generations', $component), ''];
        foreach ($generations as $generation) {
            $scaletable->data[] = [
                $generation['rootscaleid'],
                $generation['contextid'],
                $generation['nodes'] . ' / ' . $generation['items'],
                $generation['current']
                    ? html_writer::tag('strong', get_string('scales:keep', $component))
                    : html_writer::tag(
                        'span',
                        get_string('scales:stale', $component),
                        ['class' => 'text-muted']
                    ),
            ];
        }
        echo \local_catquizlab\output\accessible_table::render($scaletable);

        if (has_capability('local/catquizlab:purge', $context)) {
            echo $OUTPUT->single_button(
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'cleanscales', 'sesskey' => sesskey(),
                ]),
                get_string('scales:cleanup', $component),
                'post'
            );
        }
    }

    // What actually happened, kept across resets. A failed run's story used to
    // be spread over five places and a reset destroyed most of it.
    $log = \local_catquizlab\local\run_log::entries($runid);
    if ($log !== []) {
        echo $OUTPUT->heading(get_string('runlog:heading', $component), 4);

        $logtable = new html_table();
        $logtable->head = [
            get_string('runlog:attempt', $component),
            get_string('runlog:time', $component),
            get_string('runlog:event', $component),
            get_string('runlog:detail', $component),
            get_string('runlog:cost', $component),
        ];

        foreach (array_reverse($log) as $entry) {
            $cost = $entry['dbqueries'] > 0
                ? get_string('runlog:costvalue', $component, (object) [
                    'queries'  => $entry['dbqueries'],
                    'duration' => $entry['durationtext'],
                ])
                : '';
            if ($entry['expensive']) {
                $cost = html_writer::tag('strong', $cost) . ' ' . html_writer::tag(
                    'span',
                    get_string('runlog:overbudget', $component),
                    ['class' => 'text-danger small']
                );
            }

            $logtable->data[] = [
                '#' . $entry['attemptno'],
                $entry['time'],
                // The event in words, its code beside it for searching the log (data-event).
                html_writer::span(
                    s(\local_catquizlab\local\run_log::event_label((string) $entry['event'])),
                    '',
                    ['data-event' => (string) $entry['event']]
                )
                . ($entry['stage'] !== ''
                    ? ' (' . s(\local_catquizlab\local\run_log::stage_label((string) $entry['stage'])) . ')' : ''),
                s($entry['summary']),
                $cost,
            ];
        }

        echo \local_catquizlab\output\accessible_table::render($logtable);
    }

    // A run that says FAILED and nothing else sends the reader to the database.
    // The reason was already recorded; it was simply never shown.
    $failure = \local_catquizlab\local\run_lifecycle::failure_details($runid);
    if ($failure['reason'] !== '') {
        // Its own variable: $detail is the run's data from run_registry::detail()
        // and is read further down for the manifest. Reusing the name replaced
        // an array with a string, and every later access to it — the
        // reproducibility manifest among them — then read a character out of
        // that string instead.
        $failurehtml = html_writer::tag('p', s(reason_catalog::text((string) $failure['reason'])), ['class' => 'mb-1']);

        if ($failure['facts'] !== []) {
            $facts = $failure['facts'];
            $failurehtml .= html_writer::tag('p', get_string('run:readinessfacts', $component, (object) [
                'leaves' => (int) ($facts['leaves'] ?? 0),
                'items'  => (int) ($facts['items'] ?? 0),
                'usable' => (int) ($facts['usable'] ?? 0),
            ]), ['class' => 'mb-1 small']);
        }

        if ($failure['time'] > 0) {
            $failurehtml .= html_writer::tag(
                'p',
                userdate($failure['time'], get_string('strftimedatetimeshort')),
                ['class' => 'mb-0 small text-muted']
            );
        }

        echo $OUTPUT->notification(
            html_writer::tag('strong', get_string('run:failedreason', $component)) . $failurehtml,
            'notifyproblem',
            false
        );
    }

    // Reproducibility is not hidden behind convenience: the manifest that
    // pins this run down is on the page, not somewhere in the database.
    echo $OUTPUT->heading(get_string('heading:manifest', $component), 3);
    echo html_writer::tag(
        'pre',
        s((string) json_encode($detail['manifest'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        ['class' => 'bg-light p-3 small', 'style' => 'max-height:24em;overflow:auto', 'tabindex' => '0', 'role' => 'region',
            'aria-label' => get_string('heading:manifest', $component)]
    );

    // Only the actions this status allows: a button that cannot work reads as
    // a defect in the suite rather than a property of the run.
    $allowed = $run['actions'];
    if (has_capability('local/catquizlab:execute', $context)) {
        $buttons = '';
        if (has_capability('local/catquizlab:purge', $context)) {
            $buttons .= $OUTPUT->single_button(
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'delete', 'sesskey' => sesskey(),
                ]),
                get_string('purge:deleterun', $component),
                'post'
            );
            $buttons .= $OUTPUT->single_button(
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'deletedeep', 'sesskey' => sesskey(), 'force' => 1,
                ]),
                get_string('purge:deleterundeep', $component),
                'post'
            );
        }
        // A cancelled run goes on keeping what it collected (#165): offered before the destructive reset.
        if ((int) $run['status'] === registry::STATUS_CANCELLED) {
            $buttons .= $OUTPUT->single_button(
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'resumerun', 'sesskey' => sesskey(),
                ]),
                get_string('action:resumerun', $component),
                'post',
                ['type' => 'primary']
            );
        }
        if (!empty($allowed['reset'])) {
            $buttons .= $OUTPUT->single_button(
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'resetrerun', 'sesskey' => sesskey(),
                ]),
                get_string('action:resetrerun', $component),
                'post'
            );
        }
        if (!empty($allowed['reset'])) {
            $buttons .= $OUTPUT->single_button(
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'reset', 'sesskey' => sesskey(),
                ]),
                get_string('action:reset', $component),
                'post'
            );
        }
        if (!empty($allowed['provision'])) {
            $buttons .= $OUTPUT->single_button(
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'provision', 'sesskey' => sesskey(),
                ]),
                get_string('action:provision', $component),
                'post'
            );
        }
        if (!empty($allowed['recheck'])) {
            $buttons .= $OUTPUT->single_button(
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'recheck', 'sesskey' => sesskey(),
                ]),
                get_string('action:recheck', $component),
                'post'
            );
        }
        if (!empty($allowed['start'])) {
            $buttons .= $OUTPUT->single_button(
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'start', 'sesskey' => sesskey(),
                ]),
                get_string('action:startrun', $component),
                'post'
            );
        }
        if ($allowed['reproduce']) {
            $buttons .= $OUTPUT->single_button(
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'reproduce', 'sesskey' => sesskey(),
                ]),
                get_string('action:reproduce', $component),
                'post'
            );
        }
        if ($allowed['cancel']) {
            $buttons .= $OUTPUT->single_button(
                new moodle_url('/local/catquizlab/runs.php', [
                    'runid' => $runid, 'action' => 'cancel', 'sesskey' => sesskey(),
                ]),
                get_string('action:cancel', $component),
                'post'
            );
        }
        if ($buttons !== '') {
            echo html_writer::div($buttons, 'd-flex flex-wrap');
        }
    }

    if ($allowed['results']) {
        echo html_writer::link(
            new moodle_url('/local/catquizlab/results.php', ['experimentid' => $run['experimentid']]),
            get_string('action:openresults', $component),
            ['class' => 'btn btn-secondary mt-2']
        );
    }

    $origin = $detail['manifest']['config']['reproducedfrom'] ?? null;
    if ($origin !== null) {
        echo html_writer::div(
            get_string('run:reproducedfrom', $component, (int) $origin) . ' '
            . html_writer::link(
                new moodle_url('/local/catquizlab/runs.php', ['runid' => (int) $origin]),
                get_string('run:openorigin', $component)
            ),
            'mt-2 text-muted'
        );
    }

    echo $OUTPUT->footer();
    die();
}

// The filtered listing.
echo $OUTPUT->heading(get_string('heading:runs', $component));

$experimentid = $filters['experimentid'] ?? null;
$filterform = html_writer::start_tag('form', ['method' => 'get', 'class' => 'd-flex flex-wrap align-items-center mb-3']);
$filterform .= html_writer::select(
    [0 => get_string('filter:anystatus', $component)] + run_registry::status_menu(),
    'status',
    (string) ($filters['status'] ?? 0),
    false,
    ['class' => \local_catquizlab\output\bs::select() . ' me-2', 'aria-label' => get_string('run:status', $component)]
);
foreach (['strategy', 'variant', 'stratum', 'severity'] as $factor) {
    $values = run_registry::factor_values($experimentid, $factor);
    if ($values === []) {
        continue;
    }
    $filterform .= html_writer::select(
        ['' => get_string('filter:any' . $factor, $component)] + $values,
        $factor,
        $filters[$factor] ?? '',
        false,
        ['class' => \local_catquizlab\output\bs::select() . ' me-2', 'aria-label' => get_string('form:' . $factor, $component)]
    );
}
if ($experimentid !== null) {
    $filterform .= html_writer::empty_tag('input', [
        'type' => 'hidden', 'name' => 'experimentid', 'value' => $experimentid,
    ]);
}
$filterform .= html_writer::empty_tag('input', [
    'type'  => 'submit',
    'class' => 'btn btn-secondary',
    'value' => get_string('filter:apply', $component),
]);
$filterform .= html_writer::end_tag('form');
echo $filterform;

$listing = run_registry::listing($filters, $page);

if ($listing['rows'] === []) {
    echo $OUTPUT->notification(get_string('manage:noruns', $component), \core\output\notification::NOTIFY_INFO);
} else {
    $table = new html_table();
    $table->attributes['class'] = 'generaltable table-sm';
    $table->head = [
        get_string('run:id', $component),
        get_string('run:experiment', $component),
        get_string('run:cellkey', $component),
        get_string('form:strategy', $component),
        get_string('form:model', $component),
        get_string('form:variant', $component),
        get_string('form:stratum', $component),
        get_string('run:status', $component),
        get_string('run:progress', $component),
    ];
    foreach ($listing['rows'] as $row) {
        $table->data[] = [
            html_writer::link(
                new moodle_url('/local/catquizlab/runs.php', ['runid' => $row['id']]),
                (string) $row['id']
            ),
            s($row['experiment']),
            s($row['cellkey']),
            s($row['strategylabel']),
            s($row['modellabel']),
            s(run_registry::group_label('variant', $row['variant'])),
            s(run_registry::group_label('stratum', $row['stratum'])),
            s($row['statuslabel']),
            $row['progress'] . '%',
        ];
    }
    echo \local_catquizlab\output\accessible_table::render($table);
    echo $OUTPUT->paging_bar($listing['total'], $page, run_registry::PER_PAGE, $baseurl);
}

echo $OUTPUT->footer();
