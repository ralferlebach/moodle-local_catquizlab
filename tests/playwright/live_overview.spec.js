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
 * What is at work now, directly under the choice of the experiment (#220): kept up to date in place.
 *
 * The page is a real one; what the server says after it is the test's, so that each case comes when it is asked for: a
 * figure that moves, a click while the item changes, a process that ends, a connection that breaks and comes back.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const {test, expect} = require('@playwright/test');
const {AxeBuilder} = require('@axe-core/playwright');
const {execFileSync} = require('child_process');
const path = require('path');
const {follows, resized} = require('./support/page');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';
const cli = (name, ...args) => execFileSync('php', [path.resolve(__dirname, '../../cli', name), ...args], {encoding: 'utf8'});

/**
 * An item as the server renders it.
 *
 * @param {string} key Its key.
 * @param {string} state Its state.
 * @param {string} text What it says.
 * @param {boolean} button Whether it can be gone on with.
 * @returns {object}
 */
const row = (key, state, text, button = false) => ({key, state, html: `<div role="group" aria-label="${key}" class="border-top py-1" data-process="${key}"
    data-state="${state}" data-say="${key}: ${state}"><span>${text}</span>${button
    ? '<form method="post" action="/local/catquizlab/runs.php"><button type="submit" class="btn btn-sm">Go on</button></form>'
    : ''}</div>`});

test.describe('What is at work now (#220)', () => {
    test.skip(!PASSWORD, 'MOODLE_ADMIN_PASSWORD needed.');
    let id = 0;
    // What the server says of the processes: null, what it says by itself.
    let says = null;
    let down = false;
    const asked = [];

    test.beforeAll(() => {
        id = /^PROGRESS_RUNNING_EXPERIMENTID=(\d+)/m.exec(cli('seed_progress.php', '--state=running'))[1];
    });

    test.beforeEach(async({page}) => {
        says = null;
        down = false;
        asked.length = 0;
        await page.goto('/login/index.php', {waitUntil: 'networkidle'});
        await page.fill('#username', ADMIN);
        await page.fill('#password', PASSWORD);
        await follows(page, () => page.click('#loginbtn'));
        await page.route('**/lib/ajax/service.php**', async(route) => {
            const body = route.request().postData() || '';
            if (!body.includes('local_catquizlab_live_status')) {
                await route.continue();
                return;
            }
            asked.push(JSON.parse(body)[0].args);
            if (down) {
                await route.abort();
                return;
            }
            const answer = await route.fetch();
            const data = await answer.json();
            if (says !== null && data[0] && data[0].data) {
                data[0].data.processes = Object.assign({revision: 'r' + asked.length, unchanged: false, keep: false,
                    summary: 'Workers', asof: 'As of now', more: ''}, says);
            }
            await route.fulfill({response: answer, json: data});
        });
    });

    // An answer on its way when the test is over is nobody's any more.
    test.afterEach(({page}) => page.unrouteAll({behavior: 'ignoreErrors'}));

    const overview = (page) => page.locator('[data-region="catquizlab-live"]');

    test('it stands under the selection, open, and says what the experiment is made of', async({page}) => {
        await page.goto('/local/catquizlab/runs.php?experimentid=' + id, {waitUntil: 'load'});
        const box = overview(page);
        await expect(box).toBeVisible();
        const above = await page.locator('[data-region="catquizlab-experiment-selector"]').boundingBox();
        const here = await box.boundingBox();
        expect(here.y - (above.y + above.height)).toBeLessThan(80);
        await expect(box.locator('[data-process="experiment"]')).toContainText(/regular.*technical diagnoses.*failed for good/);
        // The next question names what the page has: an answer without rows is possible.
        await expect.poll(() => asked.length).toBeGreaterThan(1);
        expect(asked[asked.length - 1].processes).toMatch(/^[0-9a-f]{20}$/);

        const axe = await new AxeBuilder({page}).include('[data-region="catquizlab-live"]').analyze();
        expect(axe.violations).toEqual([]);
        await resized(page, 360, 780);
        expect(await box.evaluate((node) => node.scrollWidth - node.clientWidth)).toBeLessThanOrEqual(0);
    });

    test('items change in place, a used one waits, an ended one goes', async({page}) => {
        const first = {rows: [row('a', 'running', '1 of 9'), row('b', 'error', 'stood still', true), row('c', 'waiting', 'waits')]};
        says = first;
        await page.goto('/local/catquizlab/runs.php?experimentid=' + id, {waitUntil: 'load'});
        const item = (key) => overview(page).locator(`[data-process="${key}"]`);
        await expect(item('a')).toContainText('1 of 9');
        await expect(item('experiment')).toHaveCount(0);
        await item('c').evaluate((node) => {
            node.same = true;
        });
        await item('b').getByRole('button').focus();

        says = {rows: [row('a', 'running', '2 of 9'), row('b', 'error', 'still stands', true), row('c', 'waiting', 'waits')]};
        await expect(item('a')).toContainText('2 of 9');
        expect(await item('c').evaluate((node) => node.same)).toBe(true);
        // The one with the focus is as it was, and its button still has it.
        await expect(item('b')).toContainText('stood still');
        await expect(item('b').getByRole('button')).toBeFocused();
        // Asked without a revision, so that what was left out comes again.
        await expect.poll(() => asked[asked.length - 1].processes).toBe('');
        await item('b').getByRole('button').evaluate((node) => node.blur());
        await expect(item('b')).toContainText('still stands');

        says = {rows: [row('b', 'done', 'finished')]};
        await expect(item('a')).toHaveCount(0);
        await expect(overview(page).locator('[data-region="catquizlab-live-say"]')).toHaveText('b: done');
        says = {rows: []};
        await expect(overview(page).locator('[data-region="catquizlab-live-none"]')).toBeVisible();
    });

    test('a broken connection is said, and polling goes on when asked to', async({page}) => {
        await page.goto('/local/catquizlab/runs.php?experimentid=' + id, {waitUntil: 'load'});
        await expect.poll(() => asked.length).toBeGreaterThan(0);
        down = true;
        const said = page.locator('[data-region="catquizlab-liveerror"]');
        await expect(said).toBeVisible({timeout: 60000});
        const before = asked.length;
        down = false;
        says = {rows: [row('z', 'running', 'back again')]};
        await said.getByRole('button').click();
        await expect(overview(page).locator('[data-process="z"]')).toContainText('back again');
        await expect(said).toBeHidden();
        expect(asked.length).toBeGreaterThan(before);
    });
});
