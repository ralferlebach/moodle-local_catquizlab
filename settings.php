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
 * Admin settings for local_catquizlab.
 *
 * The stub exposes the two switches every later component keys on — whether
 * experiment runs are enabled at all, and whether this instance acts as a
 * data-collecting node or as the central recalculation hub — plus a read-only
 * status line showing whether the CAT engine (local_catquiz +
 * mod_adaptivequiz) is installed on this site.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use local_catquizlab\local\environment;

// Management/registry page under Site administration > Reports. Added outside
// the $hassiteconfig gate so a manager with local/catquizlab:manage sees it in
// the Reports list even without full site-config rights; the capability on the
// page controls access. The same URL backs the navbar button (see lib.php).
$ADMIN->add('reports', new admin_externalpage(
    \local_catquizlab\local\registry::ADMIN_PAGE,
    get_string('manage:pagetitle', 'local_catquizlab'),
    new moodle_url('/local/catquizlab/index.php'),
    'local/catquizlab:manage'
));

if ($hassiteconfig) {
    global $OUTPUT;
    $component = 'local_catquizlab';

    // The operations view sits beside the management page: running and
    // diagnosing an experiment belongs in the plugin, not in a shell.
    $ADMIN->add('reports', new admin_externalpage(
        'local_catquizlab_operations',
        get_string('ops:heading', 'local_catquizlab'),
        new moodle_url('/local/catquizlab/operations.php'),
        'local/catquizlab:view'
    ));

    $settings = new admin_settingpage(
        \local_catquizlab\local\registry::SETTINGS_SECTION,
        get_string('pluginname', $component)
    );
    $ADMIN->add('localplugins', $settings);

    // The settings themselves only where Moodle shows, searches or saves them. Without this every page of the site
    // administration, and each of the plugin's own, built all of them and checked the worker's whole access for a
    // sentence nobody saw there.
    if (!$ADMIN->fulltree) {
        return;
    }

    // Read-only environment status: is the engine here?
    $envlines = [];
    $envlines[] = environment::catquiz_available()
        ? get_string('env:catquizfound', $component)
        : get_string('env:catquizmissing', $component);
    $envlines[] = environment::adaptivequiz_available()
        ? get_string('env:adaptivequizfound', $component)
        : get_string('env:adaptivequizmissing', $component);

    $settings->add(new admin_setting_heading(
        $component . '/environment',
        get_string('setting:environment', $component),
        implode('<br>', $envlines)
    ));

    // Master switch: no experiment component acts while this is off.
    $settings->add(new admin_setting_configcheckbox(
        $component . '/enabled',
        get_string('setting:enabled', $component),
        get_string('setting:enabled_desc', $component),
        '0'
    ));

    // Instance role: node (runs experiments, collects data) or hub (central
    // recalculation instance that receives run packages from nodes).
    $settings->add(new admin_setting_configselect(
        $component . '/instancerole',
        get_string('setting:instancerole', $component),
        get_string('setting:instancerole_desc', $component),
        'node',
        [
            'node' => get_string('instancerole:node', $component),
            'hub'  => get_string('instancerole:hub', $component),
        ]
    ));

    // Local worker (exec variant): the dispatch task launches the Puppeteer
    // worker on this host to drain the attempt queue.
    $settings->add(new admin_setting_heading(
        $component . '/workerheading',
        get_string('setting:worker', $component),
        get_string('setting:worker_desc', $component)
    ));
    // Debug artefacts of executions (#107): how long they are kept, whether a
    // page's HTML is part of a download, and whether successful executions
    // are captured too.
    $settings->add(new \local_catquizlab\admin\checked_setting(
        $component . '/artefact_retention_days',
        get_string('setting:artefactretention', $component),
        get_string('setting:artefactretention_desc', $component),
        '14',
        PARAM_RAW_TRIMMED
    ));
    $settings->add(new admin_setting_configcheckbox(
        $component . '/artefacts_include_html',
        get_string('setting:artefactshtml', $component),
        get_string('setting:artefactshtml_desc', $component),
        '1'
    ));
    $settings->add(new admin_setting_configcheckbox(
        $component . '/artefacts_capture_all',
        get_string('setting:artefactsall', $component),
        get_string('setting:artefactsall_desc', $component),
        '0'
    ));

    $settings->add(new admin_setting_configduration(
        $component . '/logretention',
        get_string('setting:logretention', $component),
        get_string('setting:logretention_desc', $component),
        30 * DAYSECS
    ));
    $settings->add(new admin_setting_configcheckbox(
        $component . '/worker_exec_enabled',
        get_string('setting:worker_exec_enabled', $component),
        get_string('setting:worker_exec_enabled_desc', $component),
        '0'
    ));
    $settings->add(new admin_setting_configexecutable(
        $component . '/worker_node_path',
        get_string('setting:worker_node_path', $component),
        get_string('setting:worker_node_path_desc', $component),
        '/usr/bin/node'
    ));
    $settings->add(new \local_catquizlab\admin\checked_setting(
        $component . '/worker_base_url',
        get_string('setting:worker_base_url', $component),
        get_string('setting:worker_base_url_desc', $component),
        $CFG->wwwroot,
        PARAM_RAW_TRIMMED
    ));
    // The state of the worker access, and the way to fix it, next to the field
    // it fills in. Without this an administrator stands in front of an empty
    // token box with no indication that the plugin can fill it — which is
    // exactly where the manual ten-step sequence used to begin.
    $access = \local_catquizlab\local\worker_access::verify();
    $opsurl = (new moodle_url('/local/catquizlab/operations.php'))->out(false);
    $settings->add(new admin_setting_description(
        $component . '/workeraccessnotice',
        get_string('access:heading', $component),
        $access['ok']
            ? $OUTPUT->notification(get_string('access:settingsok', $component), 'notifysuccess', false)
            : $OUTPUT->notification(
                get_string('access:settingsmissing', $component, $opsurl),
                'notifywarning',
                false
            )
    ));
    $settings->add(new admin_setting_configpasswordunmask(
        $component . '/worker_token',
        get_string('setting:worker_token', $component),
        get_string('setting:worker_token_desc', $component)
            . ' ' . get_string('setting:worker_token_hint', $component, $opsurl),
        ''
    ));
    $settings->add(new \local_catquizlab\admin\checked_setting(
        $component . '/worker_max_jobs',
        get_string('setting:worker_max_jobs', $component),
        get_string('setting:worker_max_jobs_desc', $component),
        '0',
        PARAM_RAW_TRIMMED
    ));
    $concurrency = new \local_catquizlab\admin\checked_setting(
        $component . '/worker_concurrency',
        get_string('setting:worker_concurrency', $component),
        get_string('setting:worker_concurrency_desc', $component),
        '1',
        PARAM_RAW_TRIMMED
    );
    // A lowered limit drains at once, and the change is logged (#124). A class method: lib.php is not loaded when the
    // settings are saved (#190 AK01).
    $concurrency->set_updatedcallback([\local_catquizlab\local\worker_capacity::class, 'settings_updated']);
    $settings->add($concurrency);
    $cap = new \local_catquizlab\admin\checked_setting(
        $component . '/worker_safety_cap',
        get_string('setting:worker_safety_cap', $component),
        get_string('setting:worker_safety_cap_desc', $component),
        '0',
        PARAM_RAW_TRIMMED
    );
    $cap->set_updatedcallback([\local_catquizlab\local\worker_capacity::class, 'settings_updated']);
    $settings->add($cap);
    $settings->add(new \local_catquizlab\admin\checked_setting(
        $component . '/setup_slots',
        get_string('setting:setup_slots', $component),
        get_string('setting:setup_slots_desc', $component),
        '0',
        PARAM_RAW_TRIMMED
    ));
    // Log entries of the simulation, deleted by hand: a page of its own, so that opening the settings counts nothing.
    $settings->add(new admin_setting_description(
        $component . '/logcleanup',
        get_string('setting:logcleanup', $component),
        get_string('setting:logcleanup_desc', $component) . ' ' . html_writer::link(
            new moodle_url('/local/catquizlab/logcleanup.php'),
            get_string('logcleanup:open', $component)
        )
    ));
    // The database readiness check's references (#182): this site's, not universal minimums.
    $settings->add(new \local_catquizlab\admin\checked_setting(
        $component . '/dbreadiness_coverage',
        get_string('setting:dbreadiness_coverage', $component),
        get_string('setting:dbreadiness_coverage_desc', $component),
        '25',
        PARAM_RAW_TRIMMED
    ));
    $settings->add(new \local_catquizlab\admin\checked_setting(
        $component . '/dbreadiness_reserve',
        get_string('setting:dbreadiness_reserve', $component),
        get_string('setting:dbreadiness_reserve_desc', $component),
        '20',
        PARAM_RAW_TRIMMED
    ));
    $settings->add(new \local_catquizlab\admin\checked_setting(
        $component . '/dbreadiness_profile',
        get_string('setting:dbreadiness_profile', $component),
        get_string('setting:dbreadiness_profile_desc', $component),
        '',
        PARAM_RAW_TRIMMED
    ));
    $settings->add(new \local_catquizlab\admin\checked_setting(
        $component . '/dbreadiness_hostmemory',
        get_string('setting:dbreadiness_hostmemory', $component),
        get_string('setting:dbreadiness_hostmemory_desc', $component),
        '',
        PARAM_RAW_TRIMMED
    ));

    // Load spread out (#120): workers one after another, retries scattered.
    // Starting all at once, and retrying a whole cohort in the same minute,
    // drove the server into thermal throttling on 28.09. and 02.10.
    $settings->add(new \local_catquizlab\admin\checked_setting(
        $component . '/worker_start_stagger',
        get_string('setting:worker_start_stagger', $component),
        get_string('setting:worker_start_stagger_desc', $component),
        '20',
        PARAM_RAW_TRIMMED
    ));
    $settings->add(new \local_catquizlab\admin\checked_setting(
        $component . '/retry_spread',
        get_string('setting:retry_spread', $component),
        get_string('setting:retry_spread_desc', $component),
        '300',
        PARAM_RAW_TRIMMED
    ));

    // The load guard (#124): when rising 5xx and connection failures halve the worker limit, and for how long.
    // Running sittings finish either way; only new claims are held back.
    $guard = [['loadguard_window', 300], ['loadguard_minfailures', 5], ['loadguard_share', 20], ['loadguard_cooldown', 600]];
    foreach ($guard as [$name, $default]) {
        $settings->add(new \local_catquizlab\admin\checked_setting(
            $component . '/' . $name,
            get_string('setting:' . $name, $component),
            get_string('setting:' . $name . '_desc', $component),
            (string) $default,
            PARAM_RAW_TRIMMED
        ));
    }

    // Results: below which share of the design a loss is said (#115).
    $settings->add(new \local_catquizlab\admin\checked_setting(
        $component . '/coverage_warning',
        get_string('setting:coverage_warning', $component),
        get_string('setting:coverage_warning_desc', $component),
        '80',
        PARAM_RAW_TRIMMED
    ));

    // Simulated-user login for the worker.
    $settings->add(new admin_setting_configselect(
        $component . '/worker_login_mode',
        get_string('setting:worker_login_mode', $component),
        get_string('setting:worker_login_mode_desc', $component),
        'password',
        [
            'password'    => get_string('setting:worker_login_mode_password', $component),
            'urltemplate' => get_string('setting:worker_login_mode_urltemplate', $component),
        ]
    ));
    $settings->add(new admin_setting_configtext(
        $component . '/worker_login_url_template',
        get_string('setting:worker_login_url_template', $component),
        get_string('setting:worker_login_url_template_desc', $component),
        '',
        PARAM_RAW_TRIMMED
    ));
    // Where the suite puts its activities. This is a deployment decision, not
    // an experimental factor: moving a study to another Moodle must not change
    // its scientific definition, so the target course lives here rather than in
    // the portable experiment JSON.
    $settings->add(new admin_setting_heading(
        $component . '/containerheading',
        get_string('setting:container', $component),
        get_string('setting:container_desc', $component)
    ));
    $settings->add(new \local_catquizlab\admin\course_setting(
        $component . '/experimentcourseid',
        get_string('setting:experimentcourse', $component),
        get_string('setting:experimentcourse_desc', $component),
        0,
        null
    ));

    // Hub connection (node -> hub submission).
    $settings->add(new admin_setting_heading(
        $component . '/hubheading',
        get_string('setting:hub', $component),
        get_string('setting:hub_desc', $component)
    ));
    $settings->add(new admin_setting_configcheckbox(
        $component . '/hub_offered',
        get_string('setting:hub_offered', $component),
        get_string('setting:hub_offered_desc', $component),
        '0'
    ));
    $settings->add(new admin_setting_configtext(
        $component . '/hub_url',
        get_string('setting:hub_url', $component),
        get_string('setting:hub_url_desc', $component),
        '',
        PARAM_URL
    ));
    $settings->add(new admin_setting_configpasswordunmask(
        $component . '/hub_token',
        get_string('setting:hub_token', $component),
        get_string('setting:hub_token_desc', $component),
        ''
    ));
}
