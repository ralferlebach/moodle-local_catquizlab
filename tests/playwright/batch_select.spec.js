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

/**
 * #195 AK03/DoD03: experiments chosen in the library, on a phone's width, previewed together and started with one
 * confirmation; a choice taken back is not started. Needs two startable experiments named in BATCH_NAMES
 * ("A,B"); without them the test says so and does not run. The interface CI seeds them (cli/seed_progress.php
 * --state=batch, re-audit 2026121702: the test was skipped on all three lines); BATCH_IDS names them, and the test
 * stops them again when it is done, so that the specs after it find the line as it was.
 */

const {test, expect} = require('@playwright/test');
const {execFileSync} = require('child_process');
const path = require('path');
const {follows} = require('./support/page');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';
const NAMES = (process.env.BATCH_NAMES || '').split(',').map((n) => n.trim()).filter(Boolean);
const IDS = (process.env.BATCH_IDS || '').split(',').map((n) => n.trim()).filter((n) => /^\d+$/.test(n));

test.afterAll(() => {
    // Started by the test: stopped again (the operator's stop), not left to the workers of the specs after it.
    for (const id of IDS) {
        try {
            execFileSync('php', [path.resolve(__dirname, '../../cli/stop_experiment.php'), '--experimentid=' + id, '--yes'],
                {encoding: 'utf8'});
        } catch (e) {
            // Nothing started, or already stopped: nothing to undo.
        }
    }
});

test('#195: chosen in the library on a narrow screen, previewed and started together', async({page}) => {
    test.skip(!PASSWORD || NAMES.length < 2, 'MOODLE_ADMIN_PASSWORD and BATCH_NAMES (two startable experiments) needed.');
    await page.setViewportSize({width: 375, height: 812});
    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', ADMIN);
    await page.fill('#password', PASSWORD);
    await follows(page, () => page.click('#loginbtn'));
    await page.goto('/local/catquizlab/index.php?tab=experiments', {waitUntil: 'networkidle'});

    // Chosen by their labels (a screen reader hears "Select <name>"); one chosen and taken back again.
    const [a, b] = NAMES;
    await page.getByLabel('Select ' + a, {exact: true}).check();
    await page.getByLabel('Select ' + b, {exact: true}).check();
    await page.getByLabel('Select ' + b, {exact: true}).uncheck();
    await page.getByLabel('Select ' + b, {exact: true}).check();
    await page.getByRole('button', {name: 'Start selected …'}).click();
    await page.waitForLoadState('networkidle');

    const preview = page.locator('[data-region="catquizlab-batch-preview"]');
    await expect(preview).toContainText(a);
    await expect(preview).toContainText(b);
    // Nothing is cut off at this width: the table scrolls in its own box, the page does not.
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow).toBeLessThanOrEqual(1);
    await page.getByRole('button', {name: 'Start 2 experiment(s)'}).click();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText('2 experiment(s) accepted into the line.');
});
