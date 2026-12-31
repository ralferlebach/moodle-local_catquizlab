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
 * said afterwards — with the keyboard, on a phone's width, and without a finding of the accessibility check. And what the
 * page refuses: a confirmation by link, without the session's key, without a reason, and by an account without the right.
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
const PAGE = '/local/catquizlab/remeasure.php';

const login = async(page, user, password) => {
    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', user);
    await page.fill('#password', password);
    await follows(page, () => page.click('#loginbtn'));
};

let id = '';
let run = '';

test.describe.configure({mode: 'serial'});

test.beforeAll(() => {
    test.skip(!PASSWORD, 'MOODLE_ADMIN_PASSWORD needed.');
    const seeded = cli('seed_remeasure.php', '--persons=4');
    id = /REMEASURE_EXPERIMENTID=(\d+)/.exec(seeded)[1];
    run = /REMEASURE_RUNID=(\d+)/.exec(seeded)[1];
});

test.afterAll(() => {
    if (id) {
        cli('delete_experiment.php', '--id=' + id);
    }
});

test('what the page refuses changes nothing', async({page, browser}) => {
    await login(page, ADMIN, PASSWORD);
    await page.goto(`${PAGE}?experimentid=${id}`, {waitUntil: 'networkidle'});
    const form = await page.locator('[data-region="catquizlab-remeasure-confirm"]').evaluate((node) =>
        Object.fromEntries(new FormData(node)));
    const link = new URLSearchParams({...form, note: 'by link'});
    // By a link, even with the key: only the page is shown or an error, nothing is confirmed.
    await page.goto(`${PAGE}?${link}`, {waitUntil: 'networkidle'});
    // Without the key, and with a wrong one.
    for (const sesskey of [null, 'wrongkey00']) {
        const fields = {...form, note: 'forged'};
        delete fields.sesskey;
        const answer = await page.request.post(PAGE, {form: sesskey ? {...fields, sesskey} : fields});
        expect(await answer.text()).not.toContain('data-region="catquizlab-remeasure-earlier"');
    }
    // Without a reason.
    const bare = await page.request.post(PAGE, {form: {...form, note: ' '}});
    expect(await bare.text()).toMatch(/Say why|Begründung|reason/i);
    // An account that may not.
    const plain = Object.fromEntries(cli('seed_plain_user.php').trim().split('\n').map((line) => line.split(/=(.*)/s)));
    const other = await browser.newContext({baseURL: test.info().project.use.baseURL});
    const theirs = await other.newPage();
    await login(theirs, plain.PLAIN_USER, plain.PLAIN_PASSWORD);
    const seen = await theirs.request.get(`${PAGE}?experimentid=${id}`);
    expect(await seen.text()).not.toContain('catquizlab-remeasure');
    const key = await theirs.evaluate(() => window.M.cfg.sesskey);
    const sent = await theirs.request.post(PAGE, {form: {...form, note: 'not mine', sesskey: key}});
    expect(await sent.text()).not.toContain('catquizlab-remeasure');
    await other.close();

    await page.goto(`${PAGE}?experimentid=${id}`, {waitUntil: 'networkidle'});
    await expect(page.locator('[data-region="catquizlab-remeasure-earlier"]')).toHaveCount(0);
    await expect(page.locator('dd[data-count="exhausted"]')).toHaveText('3');
});

test('chosen, looked at, confirmed with a reason, once', async({page}) => {
    await login(page, ADMIN, PASSWORD);
    await page.goto('/local/catquizlab/runs.php?experimentid=' + id, {waitUntil: 'networkidle'});
    // Rare, so it stands behind the experiment's "More".
    const bar = page.locator('[data-region="catquizlab-experiment-level"]');
    await bar.locator('[data-action="catquizlab-more"]').press('Enter');
    const open = bar.locator('a[href*="remeasure.php"]').first();
    await expect(open).toBeVisible();
    await follows(page, () => open.press('Enter'));

    await expect(page.locator('dd[data-count="regular"]')).toHaveText('5');
    await expect(page.locator('dd[data-count="exhausted"]')).toHaveText('3');
    const row = page.locator(`[data-region="catquizlab-remeasure-runs"] tr[data-run="${run}"]`);
    await expect(row).toHaveAttribute('data-eligible', '3');
    await expect(page.locator('[data-region="catquizlab-remeasure-cases"] tbody tr')).toHaveCount(3);

    // Only those with a technical end: none here, and nothing to confirm.
    await page.locator('#catquizlab-remeasure-exhausted').press('Space');
    await follows(page, () => page.locator('form[method="get"] button[type="submit"]', {hasText: /selection|Auswahl/}).press('Enter'));
    await expect(page.locator('[data-region="catquizlab-remeasure-confirm"]')).toHaveCount(0);
    await expect(row).toHaveCount(1);
    await page.locator('#catquizlab-remeasure-exhausted').press('Space');
    await follows(page, () => page.locator('form[method="get"] button[type="submit"]', {hasText: /selection|Auswahl/}).press('Enter'));

    for (const width of [1280, 360]) {
        await resized(page, width, 800);
        const axe = await new AxeBuilder({page}).include('[role="main"]').analyze();
        expect(axe.violations.map((v) => v.id + ': ' + v.nodes[0].html)).toEqual([]);
        const wide = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(wide, 'no sideways scrolling at ' + width).toBeLessThanOrEqual(0);
    }

    const confirm = page.locator('[data-action="catquizlab-remeasure"]');
    // Without a reason the browser does not send it.
    await confirm.click();
    await expect(page.locator('#catquizlab-remeasure-note')).toBeFocused();
    await page.fill('#catquizlab-remeasure-note', 'cooling repaired <b>');
    await follows(page, () => page.keyboard.press('Enter'));
    await expect(page.locator('.alert-success')).toContainText('3');
    const earlier = page.locator('[data-region="catquizlab-remeasure-earlier"] tbody tr');
    await expect(earlier).toHaveCount(1);
    await expect(earlier).toContainText('cooling repaired');
    // The page read again confirms nothing again.
    await page.reload({waitUntil: 'networkidle'});
    await expect(earlier).toHaveCount(1);
});
