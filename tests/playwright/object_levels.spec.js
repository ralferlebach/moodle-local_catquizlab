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
 * What can be done, at the object it is done to: experiment, run, single sitting (Entwurf 01, order of 30.12.2026).
 *
 * A repair is shown before it is done, and only what was shown is done; a sitting is stopped alone; a run is paused and
 * goes on; and whoever leaves a level and comes back finds it as they left it — with the keyboard alone, too. The
 * experiments are seeded, nothing is played.
 */

const {test, expect} = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const {execFileSync} = require('child_process');
const path = require('path');
const {follows, resized, settled} = require('./support/page');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';
const RUNS = '/local/catquizlab/runs.php';
const cli = (name, ...args) => execFileSync('php', [path.resolve(__dirname, '../../cli', name), ...args], {encoding: 'utf8'});

/**
 * An experiment in a state of its own, and its runs as its page lists them.
 *
 * @param {import('@playwright/test').Page} page The page, logged in.
 * @param {string} state A state of cli/seed_progress.php.
 * @returns {Promise<{id: string, runs: string[]}>}
 */
const seeded = async(page, state) => {
    const id = new RegExp(`^PROGRESS_${state.toUpperCase()}_EXPERIMENTID=(\\d+)`, 'm')
        .exec(cli('seed_progress.php', '--state=' + state))[1];
    await page.goto(`${RUNS}?experimentid=${id}`, {waitUntil: 'networkidle'});
    const runs = await page.locator('[data-region="catquizlab-run-times"] [data-region$="-level"]')
        .evaluateAll((levels) => levels.map((level) => level.dataset.runid));
    return {id, runs};
};

/**
 * How many sittings of a run a selection holds, as the run's page counts them.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} runid The run.
 * @param {string} show The selection.
 * @returns {Promise<number>}
 */
const count = async(page, runid, show) => {
    const html = await (await page.request.get(`${RUNS}?runid=${runid}&show=${show}`)).text();
    return Number(/data-region="catquizlab-sittings-view" data-total="(\d+)"/.exec(html)[1]);
};

const axe = async(page, where) => {
    const found = await new AxeBuilder({page}).include('[role="main"]').analyze();
    expect(found.violations.map((v) => v.id + ': ' + v.nodes[0].html), where).toEqual([]);
};

test.beforeEach(async({page}) => {
    test.skip(!PASSWORD, 'MOODLE_ADMIN_PASSWORD needed.');
    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', ADMIN);
    await page.fill('#password', PASSWORD);
    await follows(page, () => page.click('#loginbtn'));
});

test('a repair asked for directly is shown, not done; confirmed it is done; shown before a change it is shown again',
    async({page, context}) => {
        const {runs} = await seeded(page, 'blocked');
        const held = [];
        for (const run of runs) {
            const html = await (await page.request.get(`${RUNS}?runid=${run}`)).text();
            if (html.includes('data-action="catquizlab-resetcircuit"')) {
                held.push(run);
            }
        }
        expect(held.length, 'a held run is seeded').toBeGreaterThan(0);
        const run = held[0];

        // An old form or address: the plan, with nothing done.
        const key = await page.evaluate(() => window.M.cfg.sesskey);
        for (const more of [{}, {confirm: 1}, {confirm: 1, shown: '0123456789abcdef'}]) {
            const answer = await page.request.post(RUNS, {form: {action: 'resetcircuit', runid: run, sesskey: key, ...more}});
            expect(answer.url()).toContain('/diagnosis.php?runid=' + run);
            expect(await answer.text()).toContain('data-finding="resetcircuit"');
        }
        await page.goto(`${RUNS}?runid=${run}`, {waitUntil: 'networkidle'});
        const release = page.locator('[data-region="catquizlab-run-actions"] [data-action="catquizlab-resetcircuit"]');
        await expect(release, 'still held').toBeVisible();

        // The seeded run was never set up: said so, and no button that would be refused.
        await follows(page, () => release.press('Enter'));
        await expect(page.locator('[data-finding="resetcircuit"]')).toContainText('Its setup was never finished');
        await expect(page.locator('[data-finding="resetcircuit"] form')).toHaveCount(0);

        // Two readers see a plan; the first confirms, the second is told that it changed, and does nothing.
        const failed = /RECOVERY_RUNID=(\d+)/.exec(cli('seed_failed_attempt.php'))[1];
        await page.goto(`${RUNS}?runid=${failed}`, {waitUntil: 'networkidle'});
        const again = page.locator('[data-region="catquizlab-run-actions"] [data-action="catquizlab-cases"]');
        const second = await context.newPage();
        await again.focus();
        await follows(page, () => page.keyboard.press('Enter'));
        await second.goto(page.url(), {waitUntil: 'networkidle'});
        const plan = (reader) => reader.locator('[data-finding="requeuefailed"]');
        for (const region of ['affected', 'cause']) {
            await expect(plan(page).locator(`[data-region="${region}"]`)).not.toBeEmpty();
        }
        await axe(page, 'the diagnosis');
        await follows(page, () => plan(page).locator('form button').press('Enter'));
        expect(page.url()).toContain(RUNS);
        await expect(page.locator('.alert-success').first()).toBeVisible();
        await expect(again).toHaveCount(0);
        await follows(second, () => plan(second).locator('form button').click());
        expect(second.url()).toContain('/diagnosis.php');
        await expect(second.locator('.alert-warning').first()).toContainText('It has changed since it was shown');
        await expect(plan(second).locator('form')).toHaveCount(0);
    });

test('one sitting is stopped: the others, the run and its workers go on', async({page}) => {
    const {id, runs} = await seeded(page, 'running');
    let run = '';
    for (const one of runs) {
        run = run || (await count(page, one, 'queued') > 1 ? one : '');
    }
    expect(run).not.toBe('');
    const before = {queued: await count(page, run, 'queued'), running: await count(page, run, 'running'),
        cancelled: await count(page, run, 'cancelled'), failed: await count(page, run, 'failed')};

    // From the experiment, with the keyboard: the run's sittings, those waiting, the first of them.
    await page.goto(`${RUNS}?experimentid=${id}`, {waitUntil: 'networkidle'});
    const part = page.locator(`[data-region="catquizlab-run-${run}-sittings"]`);
    await part.locator('summary').first().press('Enter');
    const view = part.locator('[data-region="catquizlab-sittings-view"]');
    await view.locator('select[name="show"]').selectOption('queued');
    await view.locator('form[role="search"] button').press('Enter');
    await expect(view).toHaveAttribute('data-total', String(before.queued));
    const line = view.locator('tr[data-sitting]').first();
    const sitting = await line.getAttribute('data-sitting');
    await follows(page, () => line.locator('[data-action="catquizlab-stopattempt"]').press('Enter'));

    const plan = page.locator('[data-finding="stopattempt"]');
    await expect(plan).toBeVisible();
    expect(await count(page, run, 'queued'), 'shown, not done').toBe(before.queued);
    await plan.locator('input[name="note"]').fill('only this one & "no" other');
    await follows(page, () => plan.locator('input[name="note"]').press('Enter'));
    expect(page.url()).toContain('attemptid=' + sitting);
    await expect(page.locator('.alert-success')).toContainText(sitting);
    await expect(page.locator(`tr[data-sitting="${sitting}"]`)).toContainText('only this one & "no" other');

    const after = {queued: await count(page, run, 'queued'), running: await count(page, run, 'running'),
        cancelled: await count(page, run, 'cancelled'), failed: await count(page, run, 'failed')};
    expect(after.queued).toBe(before.queued - 1);
    expect(after.running).toBe(before.running);
    expect(after.cancelled + after.failed).toBe(before.cancelled + before.failed + 1);
    // The run is neither held nor over: it can still be paused.
    await page.goto(`${RUNS}?runid=${run}`, {waitUntil: 'networkidle'});
    await expect(page.locator('[data-region="catquizlab-run-actions"] [data-action="catquizlab-pauserun"]')).toBeVisible();
});

test('a run is paused and goes on, from its level and from its page; a late press changes nothing', async({page}) => {
    const {id, runs} = await seeded(page, 'running');
    const actions = (run) => page.locator(`[data-region="catquizlab-run-${run}-card"] [data-region="catquizlab-actions"]`);
    const run = runs[runs.length - 1];
    // After a poll has drawn the bar anew as well.
    await page.waitForTimeout(4500);
    await follows(page, () => actions(run).locator('[data-action="catquizlab-pauserun"]').press('Enter'));
    expect(page.url(), 'back where it was pressed').toContain('experimentid=' + id);
    await expect(actions(run).locator('[data-action="catquizlab-resumerun"]')).toBeVisible();
    await expect(actions(run).locator('[data-action="catquizlab-pauserun"]')).toHaveCount(0);
    for (const other of runs.filter((one) => one !== run)) {
        await expect(actions(other).locator('[data-action="catquizlab-resumerun"]')).toHaveCount(0);
    }
    const key = await page.evaluate(() => window.M.cfg.sesskey);
    const late = await page.request.post('/local/catquizlab/operations.php', {form: {action: 'pauserun', runid: run, sesskey: key}});
    expect(await late.text()).toContain(`Run ${run} is not paused`);
    await page.goto(`${RUNS}?runid=${run}`, {waitUntil: 'networkidle'});
    const bar = page.locator('[data-region="catquizlab-run-actions"]');
    await follows(page, () => bar.locator('[data-action="catquizlab-resumerun"]').press('Enter'));
    expect(page.url()).toContain('runid=' + run);
    await expect(bar.locator('[data-action="catquizlab-pauserun"]')).toBeVisible();
});

test('a run is cancelled only after its plan, and the rare actions come when "More" is opened', async({page}) => {
    const {runs} = await seeded(page, 'running');
    const run = runs[runs.length - 1];
    const card = page.locator(`[data-region="catquizlab-run-${run}-card"]`);
    await expect(card.locator('[data-action="catquizlab-resetrerun"], [data-action="catquizlab-delete"]')).toHaveCount(0);
    await card.locator('[data-action="catquizlab-more"]').press('Enter');
    await expect(card.locator('[data-action="catquizlab-delete"]')).toBeVisible();
    // The polls leave an open menu alone.
    await page.waitForTimeout(4500);
    await expect(card.locator('[data-action="catquizlab-delete"]')).toBeVisible();

    await follows(page, () => card.locator('[data-action="catquizlab-cancel"]').press('Enter'));
    const plan = page.locator('[data-finding="cancel"]');
    await expect(plan.locator('[data-region="affected"]')).not.toBeEmpty();
    // The way back is a link of its own, and nothing was done.
    await follows(page, () => page.locator('[data-region="catquizlab-diagnosis"] a.btn-secondary').press('Enter'));
    expect(page.url()).toContain('runid=' + run);
    const bar = page.locator('[data-region="catquizlab-run-actions"]');
    await follows(page, () => bar.locator('[data-action="catquizlab-cancel"]').press('Enter'));
    await follows(page, () => plan.locator('form button').press('Enter'));
    await expect(page.locator('table.generaltable tr').filter({hasText: /^\s*Status/})).toContainText('Cancelled');
    await expect(bar.locator('[data-action="catquizlab-cancel"]')).toHaveCount(0);
    // The way on stays offered; the seeded run has no activity to go on in, and is told so.
    await follows(page, () => bar.locator('[data-action="catquizlab-resumerun"]').press('Enter'));
    await expect(page.locator('#user-notifications')).toContainText('its activity no longer exists');
});

test('who comes back finds the level open, the selection, the place and the focus', async({page}) => {
    const {id, runs} = await seeded(page, 'running');
    const run = runs[0];
    const part = page.locator(`[data-region="catquizlab-run-${run}-sittings"]`);
    const view = part.locator('[data-region="catquizlab-sittings-view"]');
    await part.locator('summary').first().press('Enter');
    await view.locator('select[name="show"]').selectOption('all');
    await view.locator('form[role="search"] button').press('Enter');
    await expect(view.locator('select[name="show"]')).toHaveValue('all');
    const all = Number(await view.getAttribute('data-total'));
    if (all > 10) {
        await view.locator('a[rel="next"]').press('Enter');
        await expect(view.locator('[data-region="catquizlab-sittings-range"]')).toContainText(/^11–/);
    }
    const line = view.locator('tr[data-sitting]').nth(1);
    const sitting = await line.getAttribute('data-sitting');
    const log = line.locator('[data-action="catquizlab-log"]');
    // Nobody is this quick: the window is still on its way to the link that turned the page.
    await settled(page);
    await log.focus();
    await settled(page);
    const top = () => page.locator(`tr[data-sitting="${sitting}"] [data-action="catquizlab-log"]`)
        .evaluate((link) => link.getBoundingClientRect().top);
    const stood = await top();
    expect(stood, 'the reader sees what they leave by').toBeGreaterThan(0);
    expect(stood).toBeLessThan(page.viewportSize().height);
    const height = () => page.evaluate(() => document.documentElement.scrollHeight);
    const geometry = {left: {top: Math.round(stood), height: await height()}};
    await follows(page, () => page.keyboard.press('Enter'));
    expect(page.url()).toContain('/logs.php');
    expect(page.url(), 'the log of exactly this sitting').toContain('attemptid=' + sitting);

    // Another experiment begins meanwhile: the page is longer above what the reader looked at.
    cli('seed_progress.php', '--state=running');
    await page.goBack({waitUntil: 'networkidle'});
    await expect(part).toHaveJSProperty('open', true);
    await expect(view.locator('select[name="show"]')).toHaveValue('all');
    await expect(view.locator(`tr[data-sitting="${sitting}"]`)).toBeVisible();
    await expect(view.locator(`tr[data-sitting="${sitting}"] [data-action="catquizlab-log"]`)).toBeFocused();
    geometry.back = {top: Math.round(await top()), height: await height()};
    expect(Math.abs(await top() - stood), 'where it stood in the window').toBeLessThan(150);

    // What arrives late above it (#208; 183 pixels in the CI of 31.12.2026): more than the whole allowance, and the place stays.
    await page.evaluate(() => {
        const late = document.createElement('div');
        late.style.height = '300px';
        document.querySelector('#region-main').prepend(late);
    });
    await settled(page);
    geometry.late = {top: Math.round(await top()), height: await height()};
    expect(geometry.late.height - geometry.back.height).toBeGreaterThan(200);
    expect(Math.abs(await top() - stood), 'where it stood, with more above it').toBeLessThan(150);

    // And one more begins while the reader is back (#208): its process is put above by the next poll, and the place stays.
    const processes = page.locator('[data-region="catquizlab-live-list"] > *');
    const there = await processes.evaluateAll((items) => items.map((item) => item.dataset.process));
    cli('seed_progress.php', '--state=running');
    await expect.poll(() => processes.evaluateAll((items, known) => items.filter((item) => !known.includes(item.dataset.process))
        .length, there), {message: 'the new process is shown'}).toBeGreaterThan(0);
    await settled(page);
    geometry.grown = {top: Math.round(await top()), height: await height()};
    process.stdout.write(`\nWay back (#208): ${JSON.stringify(geometry)}\n`);
    expect(Math.abs(await top() - stood), 'where it stood, with more above it').toBeLessThan(150);
    // Whoever scrolls meanwhile stays where they went.
    await page.mouse.wheel(0, -200);
    await settled(page);
    const went = await top();
    cli('seed_progress.php', '--state=running');
    await page.waitForTimeout(5000);
    expect(Math.abs(await top() - went), 'the reader is not pulled back').toBeLessThan(150);
    expect(Math.abs(await top() - stood)).toBeGreaterThan(150);

    // A new visit is not a way back: the page opens as it is made.
    await page.goto('/my/', {waitUntil: 'networkidle'});
    await page.goto(`${RUNS}?experimentid=${id}`, {waitUntil: 'networkidle'});
    await expect(part).toHaveJSProperty('open', false);
});

test('a sitting is found by its number among hundreds, and nothing found is said', async({page}) => {
    const {runs} = await seeded(page, 'running');
    const run = runs[0];
    await page.goto(`${RUNS}?runid=${run}&show=all`, {waitUntil: 'networkidle'});
    const last = await page.locator('[data-region="catquizlab-sittings-view"] tr[data-sitting]').last().getAttribute('data-sitting');
    const search = page.locator('form[role="search"] input[name="q"]');
    await search.fill('#' + last);
    await search.press('Enter');
    await expect(page.locator('[data-region="catquizlab-sittings-view"]')).toHaveAttribute('data-total', '1');
    await expect(page.locator(`tr[data-sitting="${last}"]`)).toBeVisible();
    await page.locator('form[role="search"] input[name="q"]').fill('nobody & "%"');
    await page.locator('form[role="search"] input[name="q"]').press('Enter');
    await expect(page.locator('[data-region="catquizlab-sittings-none"]')).toBeVisible();
    await expect(page.locator('form[role="search"] input[name="q"]')).toHaveValue('nobody & "%"');
});

test('the bar for all experiments: what is off says why, and the operation part opens by its link', async({page}) => {
    await seeded(page, 'running');
    const bar = page.locator('[data-region="catquizlab-globalcontrol"]');
    const off = bar.locator('[data-region="catquizlab-globalresume-off"]');
    await expect(off).toBeDisabled();
    await expect(page.locator('#' + await off.getAttribute('aria-describedby'))).toContainText('It starts no drafts');
    const part = page.locator('#catquizlab-operations');
    await expect(part).toHaveJSProperty('open', false);
    await bar.locator('[data-action="catquizlab-system-operation"]').press('Enter');
    await expect(part).toHaveJSProperty('open', true);
    await expect(part.locator('summary').first()).toBeFocused();
    await expect(part.locator('form input[value="startworkers"]').first()).toBeAttached();
});

test('on a phone and wide: no sideways scrolling, every action in reach, accessible', async({page}) => {
    const {id, runs} = await seeded(page, 'blocked');
    for (const address of [`${RUNS}?experimentid=${id}`, `${RUNS}?runid=${runs[0]}`, `/local/catquizlab/diagnosis.php?runid=${runs[0]}`,
        '/local/catquizlab/diagnosis.php']) {
        await page.goto(address, {waitUntil: 'networkidle'});
        for (const width of [1280, 320]) {
            await resized(page, width, 800);
            const wide = await page.evaluate(() => {
                const main = document.querySelector('[role="main"]');
                return main.scrollWidth - main.clientWidth;
            });
            expect(wide, `${address} at ${width}`).toBeLessThanOrEqual(1);
            const outside = await page.locator('[data-region="catquizlab-actions"] .btn:visible').evaluateAll((buttons) => buttons
                .filter((button) => button.getBoundingClientRect().right > window.innerWidth + 1
                    && !button.closest('.table-responsive, .no-overflow, [role="region"]')).length);
            expect(outside, `${address} at ${width}: actions off the screen`).toBe(0);
            await axe(page, `${address} at ${width}`);
        }
    }
});
