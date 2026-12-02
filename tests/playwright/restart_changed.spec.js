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
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Discard a sitting on hold and start it again, signed in (R2, #181 DoD03, order of 01.12.2026 §3.1): the page shows
 * what goes; when something changes between the page and the confirmation — a second engine attempt of the account in
 * the activity — the confirmation does nothing and says why; shown again, and confirmed, it is discarded and queued.
 *
 * Needs a provisioned run with a real activity (RESTART_RUNID, else E2E_RUNID or the run e2e_prepare.php printed) and
 * php here (cli/seed_restart.php).
 */

const {test, expect} = require('@playwright/test');
const {needs} = require('./support/needs');
const {execFileSync} = require('child_process');
const path = require('path');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';
const CLI = path.resolve(__dirname, '../../cli');

const php = (script, args) => {
    try {
        return execFileSync('php', [path.join(CLI, script), ...args], {encoding: 'utf8'});
    } catch (e) {
        return '';
    }
};

test('discard and start again: a change after the page is refused, the confirmed one done', async({page}) => {
    let runid = process.env.RESTART_RUNID || '';
    if (!runid) {
        runid = (php('e2e_prepare.php', ['--persons=2', '--name=Restart changed']).match(/^runid=(\d+)/m) || [])[1] || '';
    }
    needs(!runid, 'No provisioned run: set RESTART_RUNID or allow php here.');
    const sitting = (php('seed_restart.php', ['--runid=' + runid]).match(/^RESTART_SITTING=(\d+)/m) || [])[1] || '';
    needs(!sitting, 'No sitting could be put on hold in run ' + runid + '.');

    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', ADMIN);
    await page.fill('#password', PASSWORD);
    await page.click('#loginbtn');
    await page.waitForLoadState('networkidle');

    // The run page offers the way for this sitting.
    await page.goto('/local/catquizlab/runs.php?runid=' + runid, {waitUntil: 'networkidle'});
    const form = page.locator(`form:has(input[name="attemptid"][value="${sitting}"]):has([data-action="catquizlab-restart"])`);
    await expect(form).toHaveCount(1);
    await form.locator('[data-action="catquizlab-restart"]').click();
    await page.waitForLoadState('networkidle');
    // What goes is shown: one engine attempt.
    const inventory = page.locator('[data-region="catquizlab-restart-inventory"] li');
    await expect(inventory).toHaveCount(1);
    await expect(inventory.first()).toContainText('3 answered');

    // Behind the page's back, a second engine attempt of the same account.
    const changed = (php('seed_restart.php', ['--change=' + sitting]).match(/^CHANGED=(\d+)/m) || [])[1] || '';
    expect(changed).not.toBe('');
    await page.getByRole('button', {name: /^(Continue|Weiter)$/}).click();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText(`Sitting ${sitting} was not started again: its engine attempts changed`);
    // Nothing done: the sitting still offers the way, on hold.
    const again = page.locator(`form:has(input[name="attemptid"][value="${sitting}"]):has([data-action="catquizlab-restart"])`);
    await expect(again).toHaveCount(1);

    // Shown again — now with both — and confirmed: discarded and queued.
    await again.locator('[data-action="catquizlab-restart"]').click();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('[data-region="catquizlab-restart-inventory"] li')).toHaveCount(2);
    await page.getByRole('button', {name: /^(Continue|Weiter)$/}).click();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText(`Sitting ${sitting} was discarded and queued again`);
    await expect(page.locator(`form:has(input[name="attemptid"][value="${sitting}"]):has([data-action="catquizlab-restart"])`))
        .toHaveCount(0);
});
