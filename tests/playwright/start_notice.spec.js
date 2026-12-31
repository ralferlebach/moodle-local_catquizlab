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
 * "Start accepted" stands although the page reloads itself right after it (#199; Interface CI run 51362250131, 5.2).
 *
 * Moodle shows such a message on one page view. The progress page reloads itself when a run or a worker appears, and in
 * that run it did so before anybody could read the message. Here the first poll after the start says that the page is
 * made of other rows, so that the reload always comes: RED with the page of 2026122301.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const {test, expect} = require('@playwright/test');
const {execFileSync} = require('child_process');
const path = require('path');
const {follows} = require('./support/page');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';
const cli = (name, ...args) => execFileSync('php', [path.resolve(__dirname, '../../cli', name), ...args], {encoding: 'utf8'});

test('the start stays confirmed when the page reloads itself, and only until the reader moves on', async({page}) => {
    test.skip(!PASSWORD, 'MOODLE_ADMIN_PASSWORD needed.');
    const id = /^BATCH_IDS=(\d+)/m.exec(cli('seed_progress.php', '--state=batch'))[1];
    try {
        await page.goto('/login/index.php', {waitUntil: 'networkidle'});
        await page.fill('#username', ADMIN);
        await page.fill('#password', PASSWORD);
        await follows(page, () => page.click('#loginbtn'));

        let started = false;
        let armed = false;
        let reloaded = 0;
        await page.route('**/lib/ajax/service.php**', async(route) => {
            const body = route.request().postData() || '';
            if (!armed || !body.includes('local_catquizlab_live_status')) {
                await route.continue();
                return;
            }
            // Asked without the revision the page has: an experiment that waits behind others has nothing new to tell.
            const answer = await route.fetch({postData: body.replace(/"revision":"[^"]*"/, '"revision":""')});
            const data = await answer.json();
            if (data[0] && data[0].data && !data[0].data.unchanged) {
                armed = false;
                reloaded++;
                data[0].data.shape = 'other';
            }
            await route.fulfill({response: answer, json: data});
        });

        await page.goto('/local/catquizlab/runs.php?experimentid=' + id, {waitUntil: 'networkidle'});
        const views = [];
        page.on('request', (request) => {
            if (!request.isNavigationRequest()) {
                return;
            }
            if (request.method() === 'POST') {
                started = true;
            } else if (started) {
                views.push(request.url());
            }
        });
        page.on('framenavigated', (frame) => {
            // The first poll of the page after the start is the one answered with other rows; the page before still asks
            // while it is being left.
            armed = armed || started && reloaded === 0 && frame === page.mainFrame();
        });
        await page.locator('[data-region="catquizlab-status-next"] button[type=submit]').first().click();
        // The page after the start, and the page it loads again by itself.
        await expect.poll(() => views.length, {timeout: 60000}).toBeGreaterThanOrEqual(2);
        await page.waitForLoadState('networkidle');
        expect(reloaded).toBe(1);
        const notice = page.locator('#user-notifications', {hasText: /Start accepted|Start angenommen/});
        await expect(notice).toHaveCount(1);
        await expect(notice.locator('.alert')).toHaveCount(1);

        // The reader's own reload keeps nothing, as everywhere in Moodle.
        await page.reload({waitUntil: 'networkidle'});
        await expect(notice).toHaveCount(0);
    } finally {
        cli('stop_experiment.php', '--experimentid=' + id, '--yes');
    }
});
