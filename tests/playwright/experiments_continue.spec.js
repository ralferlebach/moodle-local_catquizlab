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
 * CLARA's stress test 2 continued from its progress page with one click (#186 DoD04).
 *
 * The experiment comes from cli/seed_setup_failure.php: six runs of six strategies set up in the real engine, one
 * finished, five whose materialisation failed and which then got the circuit breaker's reset, as on CLARA. Its id is
 * CONTINUE_EXPERIMENTID, put into the environment by the CI job; without it the test is skipped (strict runs fail).
 *
 * What is checked, as somebody sees it and as the page polls it:
 * - before: "Needs attention", never "Complete"; the sittings over the plan (one run's of six runs'); the problems
 *   named; one next step, "Continue experiment", on the status bar and on the runner card — and no other way on;
 * - the preview, run by run, a table read cell by cell: five set up again (with what the reset removes), the finished
 *   one left alone; nothing changed by looking; the page does not scroll sideways at 320 px; the action needs the
 *   session key (a forged POST without it changes nothing) and the capability (a user without it is refused);
 * - confirmed by keyboard: said so; the five are set up by cron's tasks — polled until no run's setup is missing —, and
 *   with CONTINUE_WAIT_MINUTES > 0 played by the installation's workers until every planned sitting is collected and
 *   the experiment is complete. The finished run's sittings stay what they were throughout.
 * Run in English and German (CATQUIZLAB_LANG or the user's language: both are accepted by every pattern).
 */

const {test, expect} = require('@playwright/test');
const {needs} = require('./support/needs');
const {follows, open, resized} = require('./support/page');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';
const PLAIN = process.env.PLAIN_USER || '';
const PLAINPASSWORD = process.env.PLAIN_PASSWORD || '';
const EXPERIMENT = process.env.CONTINUE_EXPERIMENTID || '';
// How long cron may take to set the five up again.
const SETUP_MINUTES = Number(process.env.CONTINUE_SETUP_MINUTES ?? 8);
// How long the workers may take to play them; 0 where no worker plays (checked up to the setups).
const MINUTES = Number(process.env.CONTINUE_WAIT_MINUTES ?? 0);

const login = async(page, user = ADMIN, password = PASSWORD) => {
    await open(page, '/login/index.php');
    // Somebody signed in is sent on or asked whether to sign out: no form to fill, and none needed (#212).
    if (await page.locator('#username').count() === 0) {
        return;
    }
    await page.fill('#username', user);
    await page.fill('#password', password);
    await follows(page, () => page.click('#loginbtn'));
};

const progress = async(page) => {
    await open(page, '/local/catquizlab/runs.php?experimentid=' + EXPERIMENT);
};

// "3 of 18 sittings (16 %)" / "3 von 18 Testbearbeitungen …": done and total.
const sittings = async(page) => {
    const text = await page.locator('[data-region="catquizlab-status-sittings"]').innerText();
    const numbers = text.match(/\d+/g).map(Number);
    return {done: numbers[0], total: numbers[1]};
};

let going = false;

// Stopped through the interface if still under way: nothing set going here may hold the line for the next spec. In a
// browser context of its own (#212): the test's page may stand in the middle of a navigation or be signed in, and what
// failed there must stay the reported error. Only this experiment's page is opened, so no other one is touched.
test.afterEach(async({browser}, testInfo) => {
    if (!going) {
        return;
    }
    going = false;
    const context = await browser.newContext({baseURL: testInfo.project.use.baseURL});
    try {
        const page = await context.newPage();
        await login(page);
        await progress(page);
        const stop = page.getByRole('button', {name: /^(Stop experiment|Experiment stoppen)/});
        if (await stop.count() > 0) {
            await follows(page, () => stop.first().click());
            await follows(page, () => page.getByRole('button', {name: /^(Continue|Weiter)$/}).click());
        }
        testInfo.annotations.push({type: 'cleanup', description: `experiment ${EXPERIMENT} stopped`});
    } catch (error) {
        if (testInfo.status === testInfo.expectedStatus) {
            throw error;
        }
        testInfo.annotations.push({type: 'cleanup', description: `failed after the test's own error: ${error.message}`});
    } finally {
        await context.close();
    }
});

test('#186 one Continue sets up what failed, from 1 of 6 runs to 6 of 6', async({page}) => {
    needs(!EXPERIMENT, 'CONTINUE_EXPERIMENTID not set; seed it with cli/seed_setup_failure.php.');
    test.setTimeout((SETUP_MINUTES + MINUTES + 5) * 60 * 1000);
    await login(page);
    await progress(page);

    // Before: blocked, never complete; the plan is the denominator.
    const bar = page.locator('section[data-region="catquizlab-status"]');
    await expect(bar).toHaveAttribute('data-phase', 'blocked');
    await expect(bar).toHaveAttribute('data-next', 'continue');
    const before = await sittings(page);
    expect(before.total).toBe(6 * before.done);
    // Runs apart from sittings: 1 of 6.
    await expect(page.locator('[data-region="catquizlab-status-runs"]'))
        .toHaveText(/^(1 of 6 runs finished|1 von 6 Runs abgeschlossen)$/);
    expect(before.done).toBeGreaterThan(0);
    await expect(page.locator('[data-region="catquizlab-status-reason"]'))
        .toContainText(/setup of 5 run\(s\) failed or never happened|Einrichtung von 5 Run\(s\) ist fehlgeschlagen/);
    // One way on, as the status bar's next step; no "Prepare again" beside it.
    const next = page.locator('form[data-region="catquizlab-status-next"] button');
    await expect(page.getByRole('button', {name: /^(Continue experiment|Experiment weiterführen)/})).toHaveCount(1);
    await expect(next).toHaveAccessibleName(/^(Continue experiment|Experiment weiterführen)$/);
    await expect(page.getByRole('button', {name: /^(Prepare again|Erneut vorbereiten)/})).toHaveCount(0);

    // The library says the same.
    const name = (await page.locator('#catquizlab-status-name').innerText()).trim();
    await page.goto('/local/catquizlab/index.php?tab=experiments&q=' + encodeURIComponent(name), {waitUntil: 'networkidle'});
    await expect(page.locator(`tr[data-experiment="${EXPERIMENT}"]`)).toHaveAttribute('data-phase', 'blocked');
    await progress(page);

    // A POST without the session key, in the administrator's own session, changes nothing.
    const forged = await page.request.post('/local/catquizlab/runs.php', {form: {action: 'continueexperiment',
        experimentid: EXPERIMENT, confirm: '1'}});
    expect(forged.status()).toBeLessThan(500);
    await progress(page);
    expect(await sittings(page)).toEqual(before);
    await expect(bar).toHaveAttribute('data-phase', 'blocked');

    // The preview, run by run, by keyboard.
    await next.focus();
    await expect(next).toBeFocused();
    await follows(page, () => page.keyboard.press('Enter'));
    const table = page.locator('[data-region="catquizlab-continue-preview"]');
    await expect(table.locator('caption')).toHaveText(/What continuing does, run by run|Was das Weiterführen tut, Run für Run/);
    await expect(table.locator('tbody tr')).toHaveCount(6);
    await expect(table.locator('tbody tr[data-action="setup"]')).toHaveCount(5);
    await expect(table.locator('tbody tr[data-action="done"]')).toHaveCount(1);
    await expect(table.locator('tbody tr[data-action="setup"]').first().locator('th[scope="row"]')).toBeVisible();
    await expect(table.locator('tbody tr[data-action="setup"]').first()).toContainText(/Removed first|Vorher entfernt/);
    await expect(page.locator('#region-main')).toContainText(/Kept as they are|Unverändert bleiben/);
    await resized(page, 320, 800);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow).toBeLessThanOrEqual(1);
    await resized(page, 1440, 900);

    // Confirmed: said so.
    going = true;
    await follows(page, () => page.getByRole('button', {name: /^(Continue|Weiter)$/}).click());
    await expect(page.locator('body'))
        .toContainText(/Continued: 5 run\(s\) set up again|Weitergeführt: 5 Run\(s\) neu eingerichtet/);
    // A second press (a double click, a second tab): nothing is set up twice.
    const sesskey = await page.evaluate(() => window.M.cfg.sesskey);
    const again = await page.request.post('/local/catquizlab/runs.php', {form: {action: 'continueexperiment',
        experimentid: EXPERIMENT, sesskey: sesskey, confirm: '1'}});
    expect(again.status()).toBeLessThan(500);
    const setupagain = /Continued: [1-9]\d* run\(s\) set up again|Weitergeführt: [1-9]\d* Run\(s\) neu eingerichtet/;
    expect(await again.text()).not.toMatch(setupagain);
    await page.reload({waitUntil: 'networkidle'});

    // Set up by cron's tasks: polled until no run's setup is missing. The denominator never changes.
    await progress(page);
    const deadline = Date.now() + SETUP_MINUTES * 60 * 1000;
    let phase = '';
    while (Date.now() < deadline) {
        await progress(page);
        expect((await sittings(page)).total).toBe(before.total);
        phase = await bar.getAttribute('data-phase');
        const reason = await page.locator('[data-region="catquizlab-status-reason"]').innerText();
        if (phase !== 'blocked' && !/being set up|werden noch eingerichtet/.test(reason)) {
            break;
        }
        await page.waitForTimeout(10 * 1000);
    }
    expect(phase).not.toBe('blocked');
    expect(phase).not.toBe('complete');
    await expect(page.locator('#region-main')).not.toContainText(/planned, not created|geplant, (noch )?nicht angelegt/);
    // No second Continue is offered: nothing is left to continue.
    await expect(page.getByRole('button', {name: /^(Continue experiment|Experiment weiterführen)/})).toHaveCount(0);

    if (MINUTES <= 0) {
        return;
    }
    // Played by the workers, nobody clicking: up to 6 of 6 runs, every planned sitting collected, complete.
    const end = Date.now() + MINUTES * 60 * 1000;
    let now = await sittings(page);
    while (Date.now() < end) {
        await progress(page);
        now = await sittings(page);
        expect(now.total).toBe(before.total);
        if (now.done >= now.total && await bar.getAttribute('data-phase') === 'complete') {
            break;
        }
        await page.waitForTimeout(15 * 1000);
    }
    expect(now.done).toBe(before.total);
    await expect(bar).toHaveAttribute('data-phase', 'complete');
    await expect(page.locator('[data-region="catquizlab-status-runs"]'))
        .toHaveText(/^(6 of 6 runs finished|6 von 6 Runs abgeschlossen)$/);
    going = false;
});

test('#186 Continue needs the capability', async({page}) => {
    needs(!EXPERIMENT || !PLAIN, 'CONTINUE_EXPERIMENTID or PLAIN_USER not set.');
    await login(page, PLAIN, PLAINPASSWORD);
    const response = await page.goto('/local/catquizlab/runs.php?experimentid=' + EXPERIMENT, {waitUntil: 'networkidle'});
    expect(response.status()).toBeLessThan(500);
    await expect(page.getByRole('button', {name: /^(Continue experiment|Experiment weiterführen)/})).toHaveCount(0);
});
