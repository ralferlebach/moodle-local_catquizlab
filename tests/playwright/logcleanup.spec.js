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
 * Log entries of the simulation deleted by hand: from the settings, counted first, then confirmed.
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
const PAGE = '/local/catquizlab/logcleanup.php';

const login = async(page, user, password) => {
    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', user);
    await page.fill('#password', password);
    await follows(page, () => page.click('#loginbtn'));
};

test('counted, looked at and deleted only after the confirmation', async({page, browser}) => {
    test.skip(!PASSWORD, 'MOODLE_ADMIN_PASSWORD needed.');
    // An output of one of the plugin's tasks is there on every site; this makes sure of one that is over.
    cli('seed_log_entry.php');
    await login(page, ADMIN, PASSWORD);
    await page.goto('/admin/settings.php?section=local_catquizlab_settings', {waitUntil: 'networkidle'});
    await follows(page, () => page.locator('#region-main a[href$="/logcleanup.php"]').press('Enter'));

    // A moment to come is refused.
    await page.selectOption('[name="before[year]"]', String(new Date().getFullYear() + 1));
    await follows(page, () => page.click('#id_submitbutton'));
    await expect(page.locator('#fgroup_id_error_before, #id_error_before').first()).not.toBeEmpty();
    await expect(page.locator('[data-action="catquizlab-logcleanup"]')).toHaveCount(0);

    // Only the output of tasks, up to the start of 2001: the one entry made for this.
    await page.selectOption('[name="before[year]"]', '2001');
    for (const box of await page.locator('[name^="kinds["][type="checkbox"]').all()) {
        await box.setChecked((await box.getAttribute('name')) === 'kinds[tasks]');
    }
    await follows(page, () => page.click('#id_submitbutton'));
    const found = page.locator('[data-region="catquizlab-logcleanup-found"] tr[data-kind]');
    await expect(found).toHaveCount(1);
    await expect(found).toContainText('1');
    for (const width of [1280, 360]) {
        await resized(page, width, 800);
        const axe = await new AxeBuilder({page}).include('[role="main"]').analyze();
        expect(axe.violations.map((v) => v.id + ': ' + v.nodes[0].html)).toEqual([]);
        const wide = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        expect(wide, 'no sideways scrolling at ' + width).toBeLessThanOrEqual(0);
    }

    // The confirmation by link or without the key, and by an account without the right: nothing begins.
    const form = await page.locator('form:has([data-action="catquizlab-logcleanup"])').evaluate((node) =>
        Object.fromEntries(new FormData(node)));
    const begun = page.locator('[data-region="catquizlab-logcleanup-earlier"] tbody tr');
    const before = await begun.count();
    const other = await browser.newPage();
    await login(other, ADMIN, PASSWORD);
    await other.goto(`${PAGE}?${new URLSearchParams(form)}`);
    await other.request.post(PAGE, {form: {...form, sesskey: 'wrongkey00'}});
    const plain = Object.fromEntries(cli('seed_plain_user.php').trim().split('\n').map((line) => line.split(/=(.*)/s)));
    const context = await browser.newContext({baseURL: test.info().project.use.baseURL});
    const theirs = await context.newPage();
    await login(theirs, plain.PLAIN_USER, plain.PLAIN_PASSWORD);
    expect(await (await theirs.request.get(PAGE)).text()).not.toContain('catquizlab-logcleanup');
    const key = await theirs.evaluate(() => window.M.cfg.sesskey);
    await theirs.request.post(PAGE, {form: {...form, sesskey: key}});
    await context.close();
    await other.goto(PAGE, {waitUntil: 'networkidle'});
    await expect(other.locator('[data-region="catquizlab-logcleanup-earlier"] tbody tr')).toHaveCount(before);
    await other.close();

    await follows(page, () => page.click('[data-action="catquizlab-logcleanup"]'));
    await expect(page.locator('.alert-success')).toContainText('1');
    await expect(begun).toHaveCount(Math.min(10, before + 1));
});
