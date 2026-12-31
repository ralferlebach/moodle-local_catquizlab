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
 * Operations: system health, workers, the attempt queue and recovery.
 *
 * Everything here was previously only answerable over SSH and a database
 * client: whether a worker is ready, whether one is running, how many attempts
 * wait, which one is stuck and since when, and whether the pipeline is blocked
 * or merely slow. A plugin whose normal operation requires a shell is not
 * finished, however complete its features are.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');
require_once($CFG->dirroot . '/webservice/lib.php');

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\page_guard;
use local_catquizlab\local\registry;
use local_catquizlab\local\repair_plan;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\system_health;
use local_catquizlab\local\worker_launcher;
use local_catquizlab\local\worker_registry;

$action = optional_param('action', '', PARAM_ALPHA);

$runid = optional_param('runid', 0, PARAM_INT);

admin_externalpage_setup(registry::ADMIN_PAGE);
page_guard::trace($action, $runid);

$component = 'local_catquizlab';
$context = context_system::instance();
$pageurl = new moodle_url('/local/catquizlab/index.php', ['tab' => 'setup']);
$PAGE->set_url($pageurl);

// A repair only after its plan was shown, and for exactly what was shown (Entwurf 01).
if (in_array($action, ['reap', 'releaseorphans'], true)) {
    require_capability('local/catquizlab:view', $context);
    \local_catquizlab\output\diagnosis_page::require_shown($action, 0);
}

if ($action !== '') {
    page_guard::require_post();
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);
    // What sets the site up — accounts, roles, web services, the runtime and its browser — is the administrator's.
    if (in_array($action, ['wizard', 'wizardstart', 'setupruntime', 'setupaccess', 'installbrowser'], true)) {
        page_guard::require_site();
    }

    if ($action === 'dbrefresh') {
        // The database read again for its readiness, and kept (#199): the one way a page's reader renews it.
        \local_catquizlab\local\db_readiness::facts(true);
        $returnurl = optional_param('returnurl', '', PARAM_LOCALURL);
        redirect($returnurl !== '' ? new moodle_url($returnurl) : new moodle_url($pageurl, ['tab' => 'settings']));
    }

    if ($action === 'wizard' || $action === 'wizardstart') {
        // One button for the whole dependency chain, in order. Doing the
        // stages separately is still possible below; this is for the case where
        // somebody just wants the installation to work.
        $result = \local_catquizlab\local\setup_wizard::run($action === 'wizardstart');

        $message = $result['changed'] === []
            ? get_string('wizard:nothingchanged', $component)
            : get_string('wizard:changed', $component, implode(', ', $result['changed']));

        if (!$result['ready']) {
            $blockers = \local_catquizlab\local\setup_wizard::state()['blockers'];
            $message .= ' ' . get_string('wizard:notready', $component, implode(', ', $blockers));
        }

        redirect(
            $pageurl,
            $message,
            null,
            $result['ready']
                ? \core\output\notification::NOTIFY_SUCCESS
                : \core\output\notification::NOTIFY_WARNING
        );
    }

    if ($action === 'setupruntime') {
        require_sesskey();
        // An npm install and a browser download can take minutes.
        core_php_time_limit::raise(900);

        $result = \local_catquizlab\local\worker_runtime::ensure();

        // What is still missing, from the steps themselves. This read a key
        // ensure() never returned, and the page died on implode() — which hid
        // the one thing a person needs here: what npm said when it failed.
        $missing = [];
        foreach ((array) ($result['steps'] ?? []) as $step) {
            if (empty($step['ok'])) {
                $missing[] = (string) $step['label'];
            }
        }
        $changed = (array) ($result['changed'] ?? []);

        $message = $result['ok']
            ? ($changed === []
                ? get_string('runtime:setupnothing', $component)
                : get_string('runtime:setupdone', $component, implode(', ', $changed)))
            : get_string('runtime:setupfailed', $component, implode(', ', $missing));

        $log = array_filter(array_map('strval', (array) ($result['log'] ?? [])));
        if ($log !== []) {
            $message .= html_writer::tag('pre', s(implode("\n\n", $log)), [
                'class' => 'small mt-2 mb-0',
                'style' => 'max-height: 20rem; overflow: auto; white-space: pre-wrap;',
                'tabindex' => '0',
            ]);
        }

        redirect(
            $pageurl,
            $message,
            null,
            $result['ok']
                ? \core\output\notification::NOTIFY_SUCCESS
                : \core\output\notification::NOTIFY_WARNING
        );
    }

    if ($action === 'setupaccess') {
        // The whole access, not just the token: ten steps across four areas of
        // the administration, any one of which missing looks the same from
        // outside.
        $result = \local_catquizlab\local\worker_access::ensure();

        if (!$result['ok']) {
            $missing = [];
            foreach ($result['steps'] as $step) {
                if (!$step['ok']) {
                    $missing[] = $step['label'];
                }
            }
            redirect(
                $pageurl,
                get_string('access:setupfailed', $component, implode(', ', $missing)),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }

        redirect(
            $pageurl,
            $result['changed'] === []
                ? get_string('access:setupnothing', $component)
                : get_string('access:setupdone', $component, implode(', ', array_unique($result['changed']))),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    if ($action === 'installbrowser') {
        $result = worker_launcher::install_browser(worker_launcher::config_from_settings());
        $SESSION->local_catquizlab_browserinstall = $result;
        redirect($pageurl);
    }

    if ($action === 'exportdebug') {
        require_sesskey();
        require_capability('local/catquizlab:debug', $context);

        $package = \local_catquizlab\local\debug_trace::export();

        send_file(
            json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'catquizlab-debug-' . date('Ymd-His') . '.json',
            0,
            0,
            true,
            true,
            'application/json'
        );
        exit;
    }

    if ($action === 'cleardebug') {
        require_capability('local/catquizlab:debug', $context);
        $count = \local_catquizlab\local\debug_trace::clear();
        redirect($pageurl, get_string('debug:cleared', $component, $count));
    }

    if ($action === 'selftest') {
        require_sesskey();

        // Seconds, not milliseconds: it starts a browser and runs a task. The
        // result has to outlive that, so it goes in the session — which means
        // the session stays open. Closing it to keep the rest of the site
        // responsive was the intent, and `manager::restart()` does not exist,
        // so the handler threw on its first real use. It had never had one: an
        // older browser-only handler for the same action sat above it and
        // returned first.
        $result = \local_catquizlab\local\selftest::run();

        $SESSION->local_catquizlab_selftest = $result;

        redirect(
            $pageurl,
            $result['summary'],
            null,
            $result['ok']
                ? \core\output\notification::NOTIFY_SUCCESS
                : \core\output\notification::NOTIFY_WARNING
        );
    }

    if ($action === 'setphpcli') {
        // A path somebody typed, checked before it is stored: an unvalidated
        // path here becomes a scheduled task that quietly does nothing, which
        // is the failure this whole check exists to prevent.
        $typed = trim(optional_param('phpclipath', '', PARAM_RAW_TRIMMED));
        if ($typed !== '') {
            require_capability('moodle/site:config', $context);

            $verdict = \local_catquizlab\local\setup_wizard::validate_php_cli($typed);
            if (!$verdict['ok']) {
                // The notcli case names both the path and what it reported itself
                // as; the others name only the path.
                $reasondata = $verdict['reason'] === 'notcli'
                    ? (object) ['path' => $typed, 'sapi' => $verdict['version']]
                    : $typed;

                redirect(
                    $pageurl,
                    get_string('health:phpcli' . $verdict['reason'], $component, $reasondata),
                    null,
                    \core\output\notification::NOTIFY_WARNING
                );
            }

            set_config('pathtophp', $typed);
            redirect($pageurl, get_string('health:phpcliset', $component, $typed));
        }

        // Moodle's own setting, written the way Moodle writes it — and only by
        // somebody who may change site configuration, because that is whose
        // setting it is.
        require_capability('moodle/site:config', $context);

        $found = \local_catquizlab\local\setup_wizard::find_php_cli();
        if ($found === null) {
            redirect(
                $pageurl,
                get_string('health:phpclimissing', $component),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }

        set_config('pathtophp', $found);
        redirect($pageurl, get_string('health:phpcliset', $component, $found));
    }

    // The button "Stop the pipeline" is the global stop (#194, decision of 09.12.2026): the same preview, confirmation,
    // capability and mechanism — no second global emergency instrument beside it. POST only.
    if ($action === 'killpipeline') {
        if (!data_submitted()) {
            throw new moodle_exception('invalidrequest', 'error');
        }
        require_capability('local/catquizlab:operateglobal', $context);
        echo $OUTPUT->header();
        echo \local_catquizlab\output\global_control_view::stop_confirmation();
        echo $OUTPUT->footer();
        exit;
    }

    // Destructive maintenance, apart from the control (#194): only while all execution is stopped and quiet, with the
    // global capability, POST only. They do not stop anything themselves and cannot bypass the stop or its recovery.
    if ($action === 'killtasks' || $action === 'killworkers') {
        if (!data_submitted()) {
            throw new moodle_exception('invalidrequest', 'error');
        }
        require_capability('local/catquizlab:operateglobal', $context);
        $why = \local_catquizlab\local\global_control::maintenance_allowed();
        if ($why !== '') {
            redirect($pageurl, get_string('purge:maintenancerefused', $component, get_string(
                'global:maint_' . $why,
                $component
            )), null, \core\output\notification::NOTIFY_WARNING);
        }
        if ($action === 'killtasks') {
            $count = \local_catquizlab\local\purger::kill_tasks();
            if ($count < 0) {
                // A resume or a new sitting came between the look above and the action's own check.
                redirect($pageurl, get_string('purge:maintenancerefused', $component, get_string(
                    'global:maint_' . (\local_catquizlab\local\global_control::maintenance_allowed() ?: 'not-stopped'),
                    $component
                )), null, \core\output\notification::NOTIFY_WARNING);
            }
            redirect($pageurl, $count > 0
                ? get_string('purge:done', $component, get_string('purge:killedtasks', $component, $count))
                : get_string('purge:nothing', $component));
        }
        $result = \local_catquizlab\local\purger::kill_workers();
        redirect($pageurl, isset($result['refused'])
            ? get_string('purge:maintenancerefused', $component, get_string('global:maint_' . $result['refused'], $component))
            : get_string('purge:done', $component, get_string('purge:killedworkers', $component, (object) [
                'workers' => $result['workers'], 'attempts' => $result['attempts'], 'alive' => $result['alive'] ?? 0,
                'unconfirmed' => $result['unconfirmed'] ?? 0,
            ])));
    }

    if ($action === 'purgeempty') {
        // Not any more (#178): deleting attempts without a question usage deleted starts in progress too.
        redirect($pageurl, get_string('ops:emptydisabled', $component));
    }

    if ($action === 'reap') {
        $reaped = worker_registry::reap();
        redirect(
            $pageurl,
            $reaped['workers'] > 0
                ? get_string('ops:reaped', $component, (object) $reaped)
                : get_string('ops:nothingtoreap', $component)
        );
    }

    if ($action === 'releaseorphans') {
        // The deliberate counterpart to the scheduled recovery: an operator who
        // knows the workers are gone should not have to wait out a timeout.
        $released = attempt_scheduler::reclaim_stale(null, 0);
        redirect(
            $pageurl,
            $released > 0
                ? get_string('ops:orphansreleased', $component, $released)
                : get_string('ops:noorphans', $component)
        );
    }

    // A person ends the load guard's cooldown on purpose (#162): administrators only, with a reason, recorded in the
    // site log (event loadguard_released) and the installation's lifecycle log. Nothing is switched off or raised
    // above the configured limit or the safety cap; the pipeline fills the freed slots one after another.
    if ($action === 'releaseguard') {
        require_capability('moodle/site:config', $context);
        $return = optional_param('returnurl', '', PARAM_LOCALURL);
        $return = $return !== '' ? new moodle_url($return) : $pageurl;
        if (!optional_param('checked', 0, PARAM_BOOL)) {
            redirect($return, get_string('loadguard:notchecked', $component), null, \core\output\notification::NOTIFY_ERROR);
        }
        $released = \local_catquizlab\local\worker_capacity::release_guard(
            (int) $USER->id,
            optional_param('reason', '', PARAM_TEXT)
        );
        redirect(
            $return,
            $released['ok']
                ? get_string('loadguard:releaseddone', $component, (object) [
                    'before' => $released['before']['limit'], 'after' => $released['after']['limit'],
                ])
                : get_string('loadguard:refused_' . str_replace('-', '', $released['reason']), $component),
            null,
            $released['ok'] ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
        );
    }

    if ($action === 'startworkers') {
        // Back to the page the button was on, with a sentence about what
        // happened — the setup tab and a code said neither.
        $result = worker_launcher::launch_pool(worker_launcher::config_from_settings());
        $said = worker_launcher::explain($result);
        $return = optional_param('returnurl', '', PARAM_LOCALURL);
        if ($return === '') {
            $return = get_local_referer(false) ?: '';
        }
        redirect($return !== '' ? new moodle_url($return) : $pageurl, $said['message'], null, $said['type']);
    }

    if (($action === 'pauserun' || $action === 'resumerun') && $runid > 0) {
        // Refused over GET, so a link that used to work stops working loudly
        // rather than quietly continuing to change state.
        if (!isset($_POST['action'])) {
            throw new moodle_exception('invalidrequest', 'error');
        }

        $paused = $action === 'pauserun';
        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], '*', MUST_EXIST);
        // A run the breaker held resumes only through its readiness check and
        // the release of its failed sittings (#133), whichever button is pressed.
        if (!$paused && \local_catquizlab\local\circuit_breaker::is_held($run)) {
            redirect(\local_catquizlab\output\diagnosis_page::url(repair_plan::RUN, $runid, 'resetcircuit'));
        }
        // A bar drawn anew by a poll does not know its page: then back to the one the browser names.
        $returnurl = optional_param('returnurl', '', PARAM_LOCALURL) ?: (string) get_local_referer(false);
        $back = $returnurl !== '' ? new moodle_url($returnurl)
            : new moodle_url('/local/catquizlab/runs.php', ['runid' => $runid]);
        // Only what plays or waits to be played can be held, and only what is held let go: a late click says so.
        if (
            !in_array((int) $run->status, [registry::STATUS_READY, registry::STATUS_RUNNING], true)
            || $paused === run_lifecycle::is_paused($runid)
        ) {
            redirect(
                $back,
                get_string($paused ? 'ops:runnotpaused' : 'ops:runnotresumed', $component, $runid),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }
        run_lifecycle::set_paused($runid, $paused, '', ['by' => 'operator']);
        redirect($back, get_string($paused ? 'ops:runpaused' : 'ops:runresumed', $component, $runid));
    }
}

// Everything is shown on the plugin's own page now. This file stays for the
// action posts and for anyone who bookmarked it, and sends them there.
redirect(new moodle_url('/local/catquizlab/index.php', ['tab' => 'setup']));
