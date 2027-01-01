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

/**
/**
 * "Measure again" as a person uses it (#215): from the progress page to the preview, a reason, the confirmation, and what is
/**
 * Every action the plugin knows, asked for the wrong way and the right way (Entwurf 01, order of 30.12.2026, section 5).
 *
 * The list is object_actions::INVENTORY itself: an action without a line here fails the run. The wrong way: without the
 * session key, with a wrong one, by a link, by somebody who may only look, by somebody who may run but not decide for the
 * whole installation, and — where the action is shown first — without that confirmation. After all of them the plugin
 * holds what it held before. The right way: the form a page offers, sent as it stands, changes what it says, or the file
 * comes; what needs an engine, a browser or an archive is played by the test named in its line.
 *
 * Cron stands still meanwhile, or its work would be counted as the refused request's.
 */

const {test, expect} = require('@playwright/test');
const {execFileSync} = require('child_process');
const fs = require('fs');
const path = require('path');
const {follows} = require('./support/page');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';
const PLUGIN = path.resolve(__dirname, '../..');
const cli = (name, ...args) => execFileSync('php', [path.resolve(PLUGIN, name), ...args], {encoding: 'utf8'});
const digest = () => JSON.parse(cli('tests/playwright/support/state_digest.php').trim().split('\n').pop());
const differs = (a, b) => Object.keys(a).filter((name) => a[name] !== b[name]);
/** Core's command line, beside local/ before Moodle 5.1 and beside public/ since. */
const cron = ['../../admin/cli/cron.php', '../../../admin/cli/cron.php'].map((name) => path.resolve(PLUGIN, name)).find(fs.existsSync);

const INVENTORY = [...fs.readFileSync(path.resolve(PLUGIN, 'classes/local/object_actions.php'), 'utf8')
    .matchAll(/^ {8}'(\w+):(\w+)' => \['(\w+)', self::(\w+), self::(\w+), '(\w+)'\]/gm)]
    .map(([, script, action, object, place, how, right]) => ({key: `${script}:${action}`, script, action, object, place, how, right}));

const seed = (state) => /EXPERIMENTID=(\d+)/.exec(cli('cli/seed_progress.php', '--state=' + state))[1];
const attempts = (html) => [...html.matchAll(/data-sitting="(\d+)"/g)].map((m) => m[1]);

/** What the lines below act on, made once. */
const world = {};

/**
 * A line each. params: what the request names. right: how it is done the right way —
 *   form: the form of that action on the page given, sent as it stands (its confirmation, where one follows, too);
 *   plan: the same from the read-only diagnosis, for the object named;
 *   post: the request itself (a page elsewhere shows it only in a state that cannot be seeded);
 *   file: a download, nothing changed;
 *   by: played by the test named, file::title;
 *   never: refused to everybody.
 * says: what the page answers with. changes: what must differ afterwards, by table. set: what the form is given.
 */
const LINES = {
    'runs:globalpause': {params: () => ({reason: 'matrix'}), form: () => 'runs.php', changes: ['globalop']},
    'runs:globalresume': {params: () => ({}), form: () => 'runs.php', changes: ['globalop']},
    'runs:globalstop': {params: () => ({}), form: () => 'runs.php', changes: ['globalop']},
    'operations:killtasks': {params: () => ({}), waits: true, form: () => 'runs.php', says: /nothing to delete|task\(s\)/, changes: []},
    'operations:killworkers': {params: () => ({}), post: true, says: /worker/i, changes: []},
    'operations:killpipeline': {params: () => ({}), form: () => 'runs.php', confirmed: 'globalstop', changes: ['globalop']},
    'runs:resetallheld': {params: () => ({}), plan: () => '', changes: ['runlog']},
    'runs:goonchain': {params: () => ({chainid: 1}), by: 'tests/live_overview_test.php::goonchain'},
    'operations:wizard': {params: () => ({}), by: 'tests/playwright/experiment.spec.js::wizard'},
    'operations:wizardstart': {params: () => ({}), by: 'tests/playwright/experiment.spec.js::wizardstart'},
    'operations:setupruntime': {params: () => ({}), by: 'tests/runtime_installer_test.php::test_the_request_is_idempotent_and_serialised'},
    'operations:setupaccess': {params: () => ({}), post: true, says: /./, changes: []},
    'operations:installbrowser': {params: () => ({}), by: 'tests/runtime_installer_test.php::test_the_request_is_idempotent_and_serialised'},
    'operations:setphpcli': {params: () => ({phpclipath: world.php}), post: true, says: /PHP/, changes: []},
    'operations:selftest': {params: () => ({}), by: 'tests/selftest_probe_test.php::test_the_answer_takes_nothing_and_moves_nothing'},
    'operations:dbrefresh': {params: () => ({}), post: true, says: /./, changes: []},
    'operations:startworkers': {params: () => ({}), by: 'tests/worker_start_feedback_test.php::startworkers'},
    'operations:reap': {params: () => ({}), by: 'tests/repair_plan_test.php::reap'},
    'operations:releaseorphans': {params: () => ({}), by: 'tests/repair_plan_test.php::releaseorphans'},
    'operations:releaseguard': {params: () => ({checked: 1, reason: 'matrix'}), by: 'tests/loadguard_release_test.php::function test_'},
    'operations:purgeempty': {params: () => ({}), never: true},
    'operations:exportdebug': {params: () => ({}), file: true},
    'operations:cleardebug': {params: () => ({}), post: true, says: /./, changes: []},
    'runs:requeuetask': {params: () => ({taskid: world.task}), post: true, says: /./, changes: []},
    'experiment:createsweep': {params: () => ({id: world.planned[0]}), form: () => 'experiment.php?id=' + world.planned[0], changes: ['run']},
    'experiment:createsweepandstart': {params: () => ({id: world.planned[1]}), form: () => 'experiment.php?id=' + world.planned[1],
        changes: ['run', 'task_adhoc']},
    'experiment:startdrafts': {params: () => ({id: world.planned[0]}), post: true, says: /./, changes: ['task_adhoc']},
    'runs:prepareexperiment': {params: () => ({experimentid: world.planned[2]}), by: 'tests/playwright/experiment.spec.js::prepareexperiment'},
    'runs:startruns': {params: () => ({experimentid: world.drafts}), form: () => 'runs.php?experimentid=' + world.drafts, changes: ['task_adhoc']},
    'runs:startexperiment': {params: () => ({experimentid: world.planned[2]}), form: () => 'runs.php?experimentid=' + world.planned[2],
        changes: ['execqueue']},
    'runs:stopexperiment': {params: () => ({experimentid: world.running}), form: () => 'runs.php?experimentid=' + world.running,
        changes: ['run', 'attempt']},
    'runs:resumeexperiment': {params: () => ({experimentid: world.running}),
        by: 'tests/playwright/experiments_resume.spec.js::a stopped experiment is resumed from its progress page'},
    'runs:continueexperiment': {params: () => ({experimentid: world.blocked}),
        by: 'tests/playwright/experiments_continue.spec.js::continueexperiment'},
    'runs:restartstopped': {params: () => ({experimentid: world.running}), by: 'tests/playwright/experiments_resume.spec.js::Delete and run again'},
    'experiment:duplicate': {params: () => ({id: world.planned[3]}), form: () => 'index.php?tab=experiments&q=', changes: ['experiment']},
    'experiment:export': {params: () => ({id: world.planned[3]}), file: true},
    'experiment:archive': {params: () => ({id: world.planned[3]}), form: () => 'index.php?tab=experiments&q=', changes: ['experiment']},
    'experiment:delete': {params: () => ({id: world.planned[4]}), by: 'tests/behat/experiment_workflow.feature::I press "Delete experiment"'},
    'import:storearchive': {params: () => ({draftitemid: 1, token: 'x'}),
        by: 'tests/behat/import_batch.feature::I press "Import the chosen definitions"'},
    'presets:extract': {params: () => ({fromexperiment: world.finished, kind: 'pool', name: 'Matrix ' + Date.now()}), post: true, says: /./,
        changes: ['preset']},
    'presets:delete': {params: () => ({id: world.preset || 1}), by: 'tests/preset_library_test.php::test_unused_block_can_be_deleted'},
    'runs:start': {params: () => ({runid: world.draftrun}), form: () => 'runs.php?runid=' + world.draftrun, changes: ['run']},
    'runs:provision': {params: () => ({runid: world.draftrun}), by: 'tests/experiment_continue_test.php::test_provision_now_names_the_failed_stage'},
    'runs:recheck': {params: () => ({runid: world.heldrun}), by: 'tests/experiment_continue_test.php::run_lifecycle::recheck'},
    'operations:pauserun': {params: () => ({runid: world.run}), form: () => 'runs.php?runid=' + world.run, changes: ['run']},
    'operations:resumerun': {params: () => ({runid: world.run}), form: () => 'runs.php?runid=' + world.run, changes: ['run']},
    'runs:stopattempt': {params: () => ({attemptid: world.queued}), plan: () => 'attemptid=' + world.queued, changes: ['attempt']},
    'runs:requeueattempt': {params: () => ({attemptid: world.queued}), plan: () => 'attemptid=' + world.queued, changes: ['attempt']},
    'runs:restartattempt': {params: () => ({attemptid: world.failed}), by: 'tests/playwright/restart_changed.spec.js::catquizlab-restart'},
    'runs:cancel': {params: () => ({runid: world.run}), plan: () => 'runid=' + world.run, changes: ['run']},
    'runs:resumerun': {params: () => ({runid: world.run}),
        by: 'tests/experiment_resume_test.php::test_a_run_cancelled_on_its_own_goes_on_on_its_own'},
    'runs:reset': {params: () => ({runid: world.finishedrun2}), plan: () => 'runid=' + world.finishedrun2, changes: ['run', 'attempt']},
    'runs:reproduce': {params: () => ({runid: world.finishedrun}), form: () => 'runs.php?runid=' + world.finishedrun, changes: ['run']},
    'runs:resetrerun': {params: () => ({runid: world.finishedrun}), form: () => 'runs.php?runid=' + world.finishedrun, changes: ['run']},
    'runs:resetcircuit': {params: () => ({runid: world.heldrun}),
        by: 'tests/run_recovery_test.php::test_run_51_is_paused_not_failed_and_resumes_without_losing_history'},
    'runs:repairaccess': {params: () => ({runid: world.run}), by: 'tests/access_readiness_test.php::test_repair_undoes_what_the_plugin_did'},
    'runs:cleanscales': {params: () => ({runid: world.run}), by: 'tests/scale_inventory_test.php::test_cleanup_leaves_one_tree'},
    'runs:requeuefailed': {params: () => ({runid: world.failedrun}), plan: () => 'runid=' + world.failedrun, changes: ['attempt']},
    'runs:requeueincomplete': {params: () => ({runid: world.failedrun2}), plan: () => 'runid=' + world.failedrun2, changes: ['attempt']},
    'runs:queueexport': {params: () => ({runid: world.failedrun}), form: () => 'runs.php?runid=' + world.failedrun, changes: ['task_adhoc']},
    'runs:artefactzip': {params: () => ({runid: world.failedrun, scope: 'run'}), by: 'tests/playwright/downloads.spec.js::artefactzip'},
    'runs:delete': {params: () => ({runid: world.failedrun}), form: () => 'runs.php?runid=' + world.failedrun, changes: ['run']},
    'runs:deletedeep': {params: () => ({runid: world.failedrun2, force: 1}), form: () => 'runs.php?runid=' + world.failedrun2, changes: ['run']},
    'results:package': {params: () => ({experimentid: world.finished}), file: true},
    'results:researchpackage': {params: () => ({experimentid: world.finished}), file: true},
    'results:researchpackagelater': {params: () => ({experimentid: world.finished}), post: true, says: /./, changes: ['task_adhoc']},
    'results:csv': {params: () => ({experimentid: world.finished}), file: true},
    'results:json': {params: () => ({experimentid: world.finished}), file: true},
    'results:meta': {params: () => ({experimentid: world.finished}), file: true},
    'compare:export': {params: () => ({experimentid: world.finished}), file: true},
    'classicref:assign': {params: () => ({experimentid: world.finished, sourceid: world.finished}),
        by: 'tests/classic_reference_test.php::test_rights_uniqueness_and_a_changed_source'},
    'classicref:revoke': {params: () => ({experimentid: world.finished, id: 1}),
        by: 'tests/classic_reference_test.php::test_rights_uniqueness_and_a_changed_source'},
    'classicref:export': {params: () => ({experimentid: world.finished}), file: true},
    // A real tick: it holds the seeded runs, which have no engine behind them. So it comes last.
    'tasks:runscheduled': {params: () => ({classname: '\\local_catquizlab\\task\\pipeline_tick'}), form: () => 'runs.php', says: /The task ran\./,
        changes: []},
};

/**
 * Somebody signed in, and their session key.
 *
 * @param {import('@playwright/test').Browser} browser The browser.
 * @param {string} user The account.
 * @param {string} password Its password.
 * @returns {Promise<{request: object, key: string}>}
 */
const signedIn = async(browser, user, password) => {
    const context = await browser.newContext({baseURL: test.info().project.use.baseURL});
    const page = await context.newPage();
    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', user);
    await page.fill('#password', password);
    await follows(page, () => page.click('#loginbtn'));
    const key = await page.evaluate(() => window.M.cfg.sesskey);
    await page.goto('about:blank');
    return {request: context.request, key, page};
};

/** Whether a role holds a right: as cli/seed_plain_user.php makes them. */
const has = {admin: () => true, none: () => false, view: (right) => right === 'view',
    operate: (right) => ['view', 'execute'].includes(right)};

/**
 * Everybody, signed in: the administrator, nobody in particular, who may look, who may run.
 *
 * @param {import('@playwright/test').Browser} browser The browser.
 * @returns {Promise<object>} By role.
 */
const everybody = async(browser) => {
    const roles = {admin: await signedIn(browser, ADMIN, PASSWORD)};
    for (const role of ['none', 'view', 'operate']) {
        const who = Object.fromEntries(cli('cli/seed_plain_user.php', '--role=' + role).trim().split('\n').map((l) => l.split(/=(.*)/s)));
        roles[role] = await signedIn(browser, who.PLAIN_USER, who.PLAIN_PASSWORD);
    }
    return roles;
};

const url = (line) => `/local/catquizlab/${line.script}.php`;

/**
 * The fields of the form for an action, as a browser would send them.
 *
 * @param {import('@playwright/test').Page} page Any page: it parses, nothing of the document runs.
 * @param {string} html The document.
 * @param {string} action The action.
 * @param {boolean} confirmed Only the form that carries it out, not the one that asks for its preview.
 * @returns {Promise<{to: string, method: string, fields: object}|null>}
 */
const formOf = (page, html, action, confirmed = false) => page.evaluate(([text, name, last]) => {
    const doc = new DOMParser().parseFromString(text, 'text/html');
    const form = [...doc.querySelectorAll('form')].filter((one) => !last || one.querySelector('input[name="confirm"][value="1"]')).find((one) =>
        [...one.querySelectorAll('input[name="action"]')].some((input) => input.value === name)
        || new URL(one.getAttribute('action') || '', 'http://x/').searchParams.get('action') === name);
    if (!form) {
        return null;
    }
    return {to: form.getAttribute('action'), method: (form.getAttribute('method') || 'get').toLowerCase(),
        fields: Object.fromEntries([...new FormData(form)].filter(([, value]) => typeof value === 'string'))};
}, [html, action, confirmed]);

test.describe.configure({mode: 'serial'});

test.beforeAll(() => {
    test.skip(!PASSWORD, 'MOODLE_ADMIN_PASSWORD needed.');
    execFileSync('php', [cron, '--disable']);
    world.php = execFileSync('php', ['-r', 'echo PHP_BINARY;'], {encoding: 'utf8'});
    world.planned = [0, 1, 2, 3, 4].map(() => seed('empty'));
    world.drafts = seed('empty');
    world.single = seed('empty');
    world.running = seed('running');
    world.other = seed('running');
    world.blocked = seed('blocked');
    world.finished = seed('finished');
    [world.failedrun, world.failedrun2] = [0, 1].map(() => /RECOVERY_RUNID=(\d+)/.exec(cli('cli/seed_failed_attempt.php'))[1]);
});

test.afterAll(() => {
    if (!cron || !PASSWORD) {
        return;
    }
    test.setTimeout(300000);
    // Nothing of it may stand in the execution line of the specs that follow.
    const mine = [...(world.planned || []), world.drafts, world.single, world.running, world.other, world.blocked, world.finished];
    try {
        for (const id of new Set(mine.filter(Boolean))) {
            cli('cli/delete_experiment.php', '--id=' + id);
        }
    } finally {
        execFileSync('php', [cron, '--enable']);
    }
});

/** What a refusal says, with and without the debugging page of a developer's site. */
const REFUSED = /Access denied|not currently have permission|nopermissions|accessdenied/i;

const report = {};

/**
 * What the lines act on, as far as the interface makes it: once, for whichever test runs first.
 *
 * @param {object} admin The administrator, signed in.
 */
const prepare = async(admin) => {
    if (world.task) {
        return;
    }
    const get = async(address) => (await admin.request.get('/local/catquizlab/' + address)).text();
    const runsOf = async(id) => [...new Set([...(await get('runs.php?experimentid=' + id)).matchAll(/data-runid="(\d+)"/g)].map((m) => m[1]))];
    // Drafts: planned runs, made by the page itself; those of one experiment are started together, one of the other alone.
    for (const id of [world.drafts, world.single]) {
        const made = await formOf(admin.page, await get('experiment.php?id=' + id), 'createsweep');
        await admin.request.post(made.to, {form: {...made.fields, sesskey: admin.key}});
    }
    [world.draftrun] = await runsOf(world.single);
    [, world.run] = await runsOf(world.other);
    [world.lastrun] = await runsOf(world.other);
    [world.finishedrun, world.finishedrun2] = await runsOf(world.finished);
    for (const run of await runsOf(world.blocked)) {
        world.heldrun = world.heldrun || ((await get('runs.php?runid=' + run)).includes('catquizlab-resetcircuit') ? run : undefined);
    }
    [world.queued] = attempts(await get(`runs.php?runid=${world.run}&show=queued`));
    [world.failed] = attempts(await get(`runs.php?runid=${world.failedrun}&show=failed`));
    world.task = 1;
    for (const [name, value] of Object.entries(world)) {
        expect(value, name).toBeTruthy();
    }
};

test('the wrong way: refused or only shown, for every action and role, and nothing is changed', async({browser}) => {
    expect(INVENTORY.length).toBeGreaterThan(70);
    expect(Object.keys(LINES).sort(), 'a line for every action').toEqual(INVENTORY.map((line) => line.key).sort());
    const roles = await everybody(browser);
    const {admin} = roles;
    await prepare(admin);

    const wrong = [];
    let before = digest();
    for (const line of INVENTORY) {
        const params = {...LINES[line.key].params(), action: line.action};
        const tried = {};
        const ask = async(name, who, form) => {
            const answer = await who.request.post(url(line), {form, maxRedirects: 5});
            tried[name] = {status: answer.status(), text: await answer.text(), at: new URL(answer.url()).pathname,
                file: /attachment/.test(answer.headers()['content-disposition'] || '')};
        };
        if (line.how !== 'READS') {
            await ask('admin, no key', admin, params);
            await ask('admin, wrong key', admin, {...params, sesskey: 'wrongkey00'});
            const link = await admin.request.get(`${url(line)}?${new URLSearchParams({...params, sesskey: admin.key, confirm: 1})}`);
            tried['admin, by link'] = {status: link.status(), text: await link.text(), at: new URL(link.url()).pathname, file: false};
        }
        for (const role of ['none', 'view', 'operate']) {
            if (!has[role](line.right)) {
                await ask(role, roles[role], {...params, sesskey: roles[role].key, confirm: 1});
                const answer = tried[role];
                // An address of before, by somebody who may look: the same as a preview that is only read, without its button.
                const preview = answer.at.endsWith('/diagnosis.php') && !await formOf(admin.page, answer.text, line.action);
                if (answer.file || (!preview && !REFUSED.test(answer.text))) {
                    wrong.push(`${line.key}: ${role} is not refused (${answer.status} ${answer.at})`);
                }
            }
        }
        if (line.how === 'PREVIEW') {
            await ask('admin, unconfirmed', admin, {...params, sesskey: admin.key});
        }
        if (LINES[line.key].never) {
            await ask('admin', admin, {...params, sesskey: admin.key, confirm: 1});
        }
        const after = digest();
        const changed = differs(before, after);
        if (changed.length) {
            wrong.push(`${line.key}: ${Object.keys(tried).join('; ')} — changed ${changed.join(', ')}`);
        }
        before = after;
        report[line.key] = {...line, refused: Object.entries(tried).map(([name, t]) => `${name}: ${t.status} ${t.at.split('/').pop()}`),
            unchanged: changed.length === 0};
    }
    expect(wrong).toEqual([]);
    for (const who of Object.values(roles)) {
        await who.page.context().close();
    }
});

test('the right way: the form as the page offers it does what it says', async({browser}) => {
    const roles = await everybody(browser);
    const {admin} = roles;
    await prepare(admin);
    const how = Object.fromEntries(INVENTORY.map((line) => [line.key, line]));
    const wrong = [];
    const send = async(form, who = admin) => {
        const fields = {...form.fields, sesskey: who.key};
        const to = new URL(form.to, test.info().project.use.baseURL).pathname + new URL(form.to, 'http://x/').search;
        return form.method === 'post' ? who.request.post(to, {form: fields})
            : who.request.get(`${to.split('?')[0]}?${new URLSearchParams(fields)}`);
    };
    // The very form that would be carried out, confirmation and plan included, from somebody without the right.
    const others = async(key, form) => {
        const before = digest();
        for (const role of ['none', 'view', 'operate'].filter((name) => !has[name](how[key].right))) {
            const answer = await send(form, roles[role]);
            if (!REFUSED.test(await answer.text())) {
                wrong.push(`${key}: the confirmed form of ${role} is not refused (${answer.status()})`);
            }
        }
        const changed = differs(before, digest());
        if (changed.length) {
            wrong.push(`${key}: the confirmed form of somebody without the right changed ${changed.join(', ')}`);
        }
    };
    // The order is that of LINES: what one line leaves is what the next one needs.
    const order = Object.keys(LINES);
    order.splice(order.indexOf('operations:killpipeline'), 1, 'runs:globalresume', 'operations:killpipeline', 'runs:globalresume');
    for (const key of order) {
        const line = LINES[key];
        const {action} = how[key];
        report[key] = report[key] || {...how[key]};
        if (line.by) {
            const [file, title] = line.by.split('::');
            if (!fs.readFileSync(path.resolve(PLUGIN, file), 'utf8').includes(title)) {
                wrong.push(`${key}: ${line.by} is not there`);
            }
            report[key].done = line.by;
            continue;
        }
        if (line.never) {
            report[key].done = 'refused to everybody';
            continue;
        }
        const before = digest();
        let answer;
        if (line.form || line.plan) {
            const address = line.form ? line.form() : `diagnosis.php?${line.plan()}&about=${action}`;
            const params = Object.entries(line.params());
            let form = null;
            // Some are offered only when what they need has ended: the maintenance after a stop.
            for (let tries = 0; !form && tries < (line.waits ? 20 : 1); tries++) {
                if (tries) {
                    await new Promise((resolve) => setTimeout(resolve, 1000));
                }
                form = await formOf(admin.page, await (await admin.request.get('/local/catquizlab/' + address)).text(), action);
            }
            if (!form) {
                wrong.push(`${key}: no form on ${address}`);
                continue;
            }
            for (const [name, value] of params) {
                if (name in form.fields) {
                    form.fields[name] = String(value);
                }
            }
            if (line.plan) {
                await others(key, form);
            }
            answer = await send(form);
            // The confirmation, where the script shows one.
            const next = line.form && how[key].how === 'PREVIEW'
                ? await formOf(admin.page, await answer.text(), line.confirmed || action, true) : null;
            if (next) {
                await others(key, next);
                answer = await send(next);
            }
        } else {
            answer = await admin.request.post(url(how[key]), {form: {...line.params(), action, sesskey: admin.key}});
        }
        const changed = differs(before, digest());
        if (key === 'runs:globalstop' || key === 'operations:killpipeline') {
            // The seeded workers have no process: their late reports, which a resume waits for.
            cli('tests/playwright/support/end_executions.php');
        }
        const text = await answer.text();
        const file = /attachment/.test(answer.headers()['content-disposition'] || '');
        if (answer.status() !== 200) {
            wrong.push(`${key}: ${answer.status()}`);
        }
        if (line.file ? !file || changed.some((name) => name !== 'exportlog') : /class="errormessage|class="exc-title/.test(text)) {
            wrong.push(`${key}: ${line.file ? 'no file or something changed: ' + changed : 'an error page'}`);
        }
        if (line.says) {
            const told = await admin.page.evaluate((html) => [...new DOMParser().parseFromString(html, 'text/html')
                .querySelectorAll('[role="main"] .alert, #user-notifications .alert')].map((one) => one.textContent.trim()).join(' | '), text);
            if (!line.says.test(told)) {
                wrong.push(`${key}: it says "${told.slice(0, 200)}", not ${line.says}`);
            }
        }
        for (const table of line.changes || []) {
            if (!changed.includes(table)) {
                wrong.push(`${key}: ${table} is as before (changed: ${changed.join(', ') || 'nothing'})`);
            }
        }
        report[key].done = line.file ? 'a file, nothing changed' : `${line.form ? line.form() : line.plan ? 'diagnosis.php' : 'POST'}: `
            + (changed.join(', ') || 'answer only');
    }
    const out = path.resolve(__dirname, 'artifacts-actions');
    fs.mkdirSync(out, {recursive: true});
    fs.writeFileSync(path.join(out, 'actions-matrix.json'), JSON.stringify(report, null, 1));
    expect(wrong).toEqual([]);
    for (const who of Object.values(roles)) {
        await who.page.context().close();
    }
});
