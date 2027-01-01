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
 * One experiment, from an empty installation to results, through the interface.
 *
 * The CLI smoke test proves the plugin can do this. It cannot prove that a
 * person can: every button in this file is one a person would press, and a
 * change that moves or breaks one of them fails here even though every unit
 * test still passes. That gap is where most of this plugin's defects have
 * lived.
 *
 * Nothing here calls a CLI script or writes to the database.
 */

const {test, expect} = require('@playwright/test');
const {follows} = require('./support/page');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || 'Admin#12345';

// Long enough for five sittings of up to twenty questions each, played by a
// real browser against a real Moodle.
const RUN_TIMEOUT = 20 * 60 * 1000;

// How many simulated people. The workflow offers this as an input and it was
// never read here, so the number on the form was always five whatever the
// person running the job had chosen.
const PERSONS = process.env.PERSONS || '5';

/**
 * Sign in as the administrator.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function login(page) {
    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', ADMIN);
    await page.fill('#password', PASSWORD);
    await follows(page, () => page.click('#loginbtn'));

    // Checked, not assumed. The previous version swallowed the navigation error
    // and carried on, so a failed sign-in surfaced ten steps later as a page
    // that did not contain the words it should have — which reads as the plugin
    // being broken rather than as never having logged in.
    const body = await page.locator('body').innerText();
    if (/You are not logged in|Sie sind nicht angemeldet|Invalid login/i.test(body)) {
        throw new Error('Sign-in failed for ' + ADMIN + ': ' + body.slice(0, 200));
    }
}

/**
 * Reload a page that may be reloading itself.
 *
 * The progress page reloads itself when the experiment's next step changes
 * (livestatus.js). On Moodle 5.3 in CI that happened while the test's own
 * reload was in flight, and Playwright reported "net::ERR_ABORTED; maybe frame
 * was detached?" — the test failed on the page doing what it should. A
 * navigation aborted by another navigation is waited out and the page that
 * results is read; any other error still fails.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function reloadPolled(page) {
    const raced = /ERR_ABORTED|frame was detached|interrupted by another navigation|Navigation .* is interrupted/i;
    for (let attempt = 1; attempt <= 3; attempt++) {
        try {
            await page.reload({waitUntil: 'networkidle'});
            return;
        } catch (error) {
            if (!raced.test(String(error && error.message)) || attempt === 3) {
                throw error;
            }
            await page.waitForLoadState('domcontentloaded').catch(() => undefined);
            await page.waitForTimeout(1000);
        }
    }
}

/**
 * Open one of the plugin's five process steps by its tab.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {RegExp} label Which tab.
 */
async function openStep(page, label) {
    // Within the plugin's own tab bar. The CAT engine contributes its own
    // navigation with similar words, and an unscoped match walked into the
    // CAT-Manager — where none of the fields this test fills in exist, which
    // then looked like the form failing to render.
    // The plugin's own tab bar, by name: the page carries more than one, and
    // matching on the class alone is matching on a coincidence.
    const tabs = page.locator('[data-region="catquizlab-steps"]');
    await tabs.getByRole('link', {name: label}).first().click();
    await page.waitForLoadState('networkidle');

    // Every step of this plugin renders the tab bar. Landing somewhere without
    // one means the click left the plugin, and continuing from there produces
    // failures about the wrong thing.
    await expect(page.locator('[data-region="catquizlab-steps"]')).toBeVisible();
}

test.describe('CatQuizLab, through the interface', () => {
    /** @type {import('@playwright/test').BrowserContext|null} The session that looks again after the start (#151). */
    let later = null;

    test.afterEach(async() => {
        if (later) {
            await later.close().catch(() => undefined);
            later = null;
        }
    });

    test('an experiment runs from definition to results', async ({browser, page}) => {
        test.setTimeout(RUN_TIMEOUT);

        await login(page);
        await page.goto('/local/catquizlab/index.php');
        await expect(page.locator('body')).toContainText('CAT experiment suite');

        // 1. Preparation: one button. "Set up and start the pipeline" does
        //    everything the installation can do for itself — course, worker
        //    account and token, runtime, the switches — and reports what it
        //    could not. This test used to press whatever buttons it found, up
        //    to six times, and never checked whether any of it had worked;
        //    that is how it walked past an installation that could not run
        //    and reported the plugin's fault instead of its own.
        await openStep(page, /1\.\s*(Preparation|Vorbereitung)/);

        const setup = page.locator(
            '#region-main form[action*="/local/catquizlab/"] input[name="action"][value="wizardstart"]'
        ).locator('xpath=..').locator('button[type=submit]').first();
        await expect(setup, 'the setup button is offered').toBeVisible();
        await setup.click();
        await page.waitForLoadState('networkidle');

        // And then it has to be ready. Not "closer": ready. A preparation
        // that leaves a switch off is one that has not prepared anything.
        const readiness = page.locator('#region-main');
        await expect(readiness).toContainText(/can run experiments|kann Experimente ausführen/);
        await expect(readiness).not.toContainText(/still open|noch offen/i);

        // The self-test is the step's own answer to "does this actually work":
        // it starts the browser, calls the service, runs the task. Once.
        const selftest = page.locator(
            '#region-main form[action*="/local/catquizlab/"] button[type=submit]',
            {hasText: /self-test|Selbsttest/}
        ).first();
        await expect(selftest).toBeVisible();
        await selftest.click();
        await page.waitForLoadState('networkidle');
        await expect(readiness).toContainText(/This installation actually runs|Diese Installation läuft tatsächlich/);

        // 2. Experiment plan: define the experiment in the form, with the
        //    parameters this test is about.
        await openStep(page, /2\.\s*(Experiment plan|Experimentenplan)/);
        // Scoped to the plugin's own region: the engine contributes a
        // "CAT-Manager" area with links of its own, and an unscoped match for
        // "new experiment" landed there instead — which then looked like the
        // form failing to render.
        // The editor, at the address the plan step's own link points to.
        //
        // Clicking that link is what a person does, and this test tried for
        // three rounds to do exactly that — but the page also carries the CAT
        // engine's navigation, whose links match the same words and the same
        // region, and every attempt to disambiguate by text or container hit
        // the engine instead. Navigating to the address the link carries is the
        // same action without the ambiguity.
        await page.goto('/local/catquizlab/experiment.php');
        await page.waitForLoadState('networkidle');
        await expect(page.locator('#id_name')).toBeVisible();

        // Moodle collapses most of a long form, so the fields below exist and
        // are not visible. Only the form's own sections: the page also carries
        // collapsed navigation menus, and clicking those navigated away — after
        // which the form was gone and the failure read as the form never having
        // rendered.
        const expandall = page.locator('#region-main a.collapse-buttons, #region-main .collapsible-actions a').first();
        if (await expandall.count()) {
            await expandall.click().catch(() => {});
        }

        // Moodle re-renders the fieldset headers as each one opens, so a list
        // collected once goes stale after the first click. Re-reading it each
        // time is slower and is the only version that opens more than one.
        for (let round = 0; round < 12; round++) {
            const next = page.locator('form [aria-expanded="false"]').first();
            if (!(await next.count())) {
                break;
            }
            await next.click({timeout: 5000}).catch(() => {});
            await page.waitForTimeout(200);
        }

        const name = 'UI smoke ' + Date.now();
        await page.fill('#id_name', name);
        await page.fill('#id_replications', '1');

        // Several people, so the profiles actually differ between sittings.
        await page.fill('#id_personcount', PERSONS);

        // A pool with room: the selection takes the item that suits the current
        // estimate, so a pool sized to the answer count runs out of suitable
        // items long before it runs out of items.
        await page.fill('#id_poolcategories', '1');
        await page.fill('#id_poolsubcategories', '3');
        await page.fill('#id_poolitems', '20');

        // Questions per test: 15 to 20.
        await page.fill('#id_globalmin', '15');
        await page.fill('#id_globalmax', '20');

        // Questions per scale: not for this test's strategy. "fastest" (the
        // default) does not count by subscale, so since #101 the fields are
        // switched off and say why — the test used to fill them, and has failed
        // on a disabled field ever since.
        await expect(page.locator('#id_subscalemin')).toBeDisabled();
        await expect(page.locator('#id_subscalemax')).toBeDisabled();
        await expect(page.locator('[data-catquizlab-na="subscalemax"]')).toBeVisible();

        // Standard error: 0.3 to 2.5 — "fastest" does stop by it.
        await expect(page.locator('#id_semin')).toBeEnabled();
        await page.fill('#id_semin', '0.3');
        await page.fill('#id_semax', '2.5');

        // The form's own submit, by its id. The fallback list this used to have
        // ended in `button[type=submit]`, and `.first()` on a Moodle admin page
        // is a button in the navigation — which is why saving landed in Site
        // administration and the experiment was never created.
        await page.locator('#id_submitbutton').click();
        await page.waitForLoadState('networkidle');

        // A validation error keeps the form open and says what is wrong, and
        // that is far more useful in a video than a timeout somewhere later.
        const invalid = page.locator('.error, .invalid-feedback, [data-fieldtype] .form-control-feedback');
        if (await invalid.count()) {
            const problems = (await invalid.allInnerTexts()).filter((t) => t.trim() !== '');
            expect(problems, 'the experiment form rejected the values').toEqual([]);
        }

        await expect(page.locator('body')).toContainText(name);

        // 3. Progress: one start (#151). Saved, then "Start experiment" once — everything after it runs by itself:
        //    preparing the runs, the workers, the sittings, the traces, the results.
        //
        // The experiment has to be the one in context first. Step 3 shows the
        // status of the selected experiment and nothing at all for "all
        // experiments" — so without this the test pressed a button belonging to
        // whichever experiment happened to be selected.
        await openStep(page, /3\.\s*(Progress|Verlauf)/);

        const selector = page.locator('#catquizlab-experiment');
        await expect(selector).toBeVisible();
        await selector.selectOption({label: name});
        await page.waitForLoadState('networkidle');

        // And the page now says so, before anything is pressed.
        await expect(page.locator('body')).toContainText(name);

        // From here on, every form a person could submit to the plugin is counted, in this browser and the one that
        // looks later: the start must be the only one until the results (#151 DoD1). The page's own polling reads
        // (an AJAX call, not a navigation) and is not a person's input.
        const posts = [];
        const count = (context) => context.on('request', (request) => {
            if (request.method() === 'POST' && request.isNavigationRequest() && /\/local\/catquizlab\//.test(request.url())) {
                posts.push(new URLSearchParams(request.postData() || '').get('action') || request.url());
            }
        });
        count(page.context());

        const start = page.locator('[data-region="catquizlab-status-next"] button[type=submit]', {
            hasText: /Start experiment|Experiment starten/,
        });
        await expect(start, 'one start, nothing to prepare first').toHaveCount(1);
        const experimentid = await page.locator('[data-region="catquizlab-status-next"] input[name="experimentid"]')
            .getAttribute('value');
        await follows(page, () => start.click());

        // Accepted, and said as accepted — not as running (#151 AK9). No second start, no technical single step.
        // From the stored order, not only the message shown once (#212): it is there however the page came about.
        const accepted = page.locator('[data-region="catquizlab-status-accepted"]');
        await expect(accepted).toContainText(/Start accepted|Start angenommen/);
        await page.reload({waitUntil: 'networkidle'});
        await expect(accepted, 'still said after a reload').toContainText(/Start accepted|Start angenommen/);
        expect(posts).toEqual(['startexperiment']);
        await expect(page.locator('[data-region="catquizlab-status-next"] button', {
            hasText: /Start experiment|Experiment starten/,
        })).toHaveCount(0);
        await expect(page.locator('[data-action="catquizlab-startruns"]')).toHaveCount(0);
        await expect(page.locator('[data-action="catquizlab-prepareexperiment"]:visible')).toHaveCount(0);

        // The person goes away (#151 AK3): signed out, the session ended on the server, the browser closed. What
        // follows is cron's, the line's and the workers' alone. Later somebody looks again, in a new session.
        const sesskey = await page.evaluate(() => (window.M && window.M.cfg) ? window.M.cfg.sesskey : '');
        await page.goto('/login/logout.php?sesskey=' + encodeURIComponent(sesskey), {waitUntil: 'networkidle'});
        await page.context().close();
        // A context of its own, with what the configuration gives every test: the address, the size, a recording.
        // Playwright traces it like the test's own (trace: 'on'); the afterEach below closes it, pass or fail.
        later = await browser.newContext({
            baseURL: test.info().project.use.baseURL,
            viewport: test.info().project.use.viewport,
            recordVideo: {dir: test.info().outputPath('later')},
        });
        count(later);
        page = await later.newPage();
        await login(page);
        await page.goto('/local/catquizlab/runs.php?experimentid=' + experimentid, {waitUntil: 'networkidle'});
        await expect(page.locator('body')).toContainText(name);

        // 4. Wait, by reloading the step a person would be watching.
        const deadline = Date.now() + (15 * 60 * 1000);
        let collected = 0;

        while (Date.now() < deadline) {
            await reloadPolled(page);

            // The page may reload itself between the two calls; then this
            // round reads nothing and the next one reads the new page. The
            // experiment's own figure: other "n / m" stand on the page too.
            const text = await page.locator('[data-region="catquizlab-experiment-progress"]').innerText({timeout: 5000})
                .catch(() => '');
            const progress = text.match(/(\d+)\s*\/\s*(\d+)/);
            let total = 0;
            if (progress) {
                collected = parseInt(progress[1], 10);
                total = parseInt(progress[2], 10);
            }

            // Every sitting collected, not the first one. The earlier condition
            // matched the word "Finished" anywhere on the page and moved on
            // after one sitting of six, which passed a test that had not seen
            // the experiment finish.
            if (total > 0 && collected >= total) {
                break;
            }

            await page.waitForTimeout(10 * 1000);
        }

        // 5. Results: the numbers, read from the page.
        await openStep(page, /4\.\s*(Results|Ergebnisse)/);

        const results = await page.locator('body').innerText();
        expect(results).not.toMatch(/No results yet|Noch keine Ergebnisse/);

        // The measures a person came for. Their presence on the page is the
        // claim being tested: that an experiment driven from the interface
        // produces readable numbers.
        expect(results).toMatch(/rmse|bias|correlation|mae/i);

        // 6. Logs: the fifth step, which is where somebody looks when the
        //    above did not happen.
        await openStep(page, /5\.\s*Logs/);
        await expect(page.locator('[data-region="catquizlab-log"]')).toBeVisible();

        // From definition to results, one thing posted to the plugin: the start (#151 DoD1).
        expect(posts, 'nothing but the one start was posted').toEqual(['startexperiment']);
    });
});
