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
 * Folded parts load when they are opened (#199 AK03, DoD02): what the browser asks the server for, counted.
 *
 * The experiment of cli/seed_results.php (PLOTS_EXPERIMENTID).
 */

const {test, expect} = require('@playwright/test');
const {needs} = require('./support/needs');
const {execFileSync} = require('child_process');
const fs = require('fs');
const path = require('path');
const {follows} = require('./support/page');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';
const EXPERIMENT = process.env.PLOTS_EXPERIMENTID || '';
const BASIS = '[data-region="catquizlab-analysis-basis"]';
const PART = '[data-section="resultsbasis"]';

/**
 * Run a command of the site.
 *
 * @param {string} name The script, from the plugin's folder.
 * @param {string[]} args Its arguments.
 * @returns {string} What it printed.
 */
const cli = (name, ...args) => execFileSync('php', [path.resolve(__dirname, '../..', name), ...args], {encoding: 'utf8'});

/**
 * Log in and count the calls of the section service from then on.
 *
 * @param {object} page The page.
 * @returns {Promise<string[]>} The calls, filled as they are made.
 */
const start = async(page) => {
    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', ADMIN);
    await page.fill('#password', PASSWORD);
    await follows(page, () => page.click('#loginbtn'));
    const calls = [];
    page.on('request', (request) => {
        const body = request.postData() || '';
        if (request.url().includes('/lib/ajax/service.php') && body.includes('local_catquizlab_section')) {
            calls.push(body);
        }
    });
    return calls;
};

const results = async(page, query = '') => {
    await page.goto(`/local/catquizlab/results.php?experimentid=${EXPERIMENT}${query}`, {waitUntil: 'networkidle'});
    await expect(page.locator('html[data-catquizlab-sections="ready"]')).toHaveCount(1);
};

test.beforeEach(() => {
    needs(!EXPERIMENT, 'No seeded results: set PLOTS_EXPERIMENTID (cli/seed_results.php).');
});

test('closed: nothing asked for; opened: one request; opened again: none', async({page}) => {
    const calls = await start(page);
    await results(page);
    expect(calls).toHaveLength(0);
    await expect(page.locator(`${PART} [data-region="catquizlab-stoprules"]`)).toHaveCount(0);

    const summary = page.locator(`${BASIS} > summary`);
    await summary.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator(`${PART} [data-region="catquizlab-stoprules"]`)).toBeVisible();
    await expect(page.locator(PART)).not.toHaveAttribute('aria-busy', 'true');
    expect(calls).toHaveLength(1);

    await summary.click();
    await summary.click();
    await expect(page.locator(`${PART} [data-region="catquizlab-stoprules"]`)).toBeVisible();
    expect(calls).toHaveLength(1);
});

test('a failure is said and tried again on request', async({page}) => {
    const calls = await start(page);
    let broken = true;
    await page.route('**/lib/ajax/service.php**', async(route) => {
        if (broken && (route.request().postData() || '').includes('local_catquizlab_section')) {
            await route.fulfill({status: 503, body: 'no'});
        } else {
            await route.continue();
        }
    });
    await results(page);
    await page.locator(`${BASIS} > summary`).click();
    await expect(page.locator(`${PART} [role="alert"]`)).toBeVisible();
    expect(calls).toHaveLength(1);
    broken = false;
    await page.locator(`${PART} button`).click();
    await expect(page.locator(`${PART} [data-region="catquizlab-stoprules"]`)).toBeVisible();
    expect(calls).toHaveLength(2);
});

test('the whole page by link, as without JavaScript: the same content, no request', async({page, browser}) => {
    const calls = await start(page);
    await results(page);
    await page.locator(`${BASIS} > summary`).click();
    const lazy = await page.locator(`${PART} [data-region="catquizlab-stoprules"]`).textContent();
    await results(page, '&full=1');
    await expect(page.locator(`${BASIS} [data-region="catquizlab-stoprules"]`)).toHaveText(lazy);
    expect(calls).toHaveLength(1);

    const context = await browser.newContext({javaScriptEnabled: false, storageState: await page.context().storageState()});
    const plain = await context.newPage();
    await plain.goto(`/local/catquizlab/results.php?experimentid=${EXPERIMENT}`);
    await plain.locator(`${BASIS} > summary`).click();
    await plain.locator(`${PART} a`).click();
    await expect(plain.locator(`${BASIS} [data-region="catquizlab-stoprules"]`)).toHaveText(lazy);
    await context.close();
});

test('the basis: what is wrong stands above it, population and funnel are made when it is opened', async({page}) => {
    const calls = await start(page);
    const answer = await page.goto(`/local/catquizlab/results.php?experimentid=${EXPERIMENT}&tab=subscales`,
        {waitUntil: 'networkidle'});
    const html = await answer.text();
    expect(html).toContain('catquizlab-basis-line');
    expect(html).not.toContain('catquizlab-analysis-population');
    expect(html).not.toContain('data-region="catquizlab-population"');
    await page.locator(`${BASIS} > summary`).click();
    await expect(page.locator(`${PART} [data-region="catquizlab-population"]`)).toBeVisible();
    // The view it stands under is asked for: what is said of the scale results belongs to the views made of them.
    await expect(page.locator(`${PART} [data-region="catquizlab-analysis-population"]`)).toBeVisible();
    await expect(page.locator(`${PART} [data-region="catquizlab-analysis-population"]`))
        .toContainText('Scale results with at least one administered item');
    expect(calls).toHaveLength(1);
});

test('the other views are links: nothing of them is made or asked for', async({page}) => {
    const calls = await start(page);
    const asked = [];
    page.on('request', (request) => {
        if (request.url().includes('/local/catquizlab/')) {
            asked.push(request.url());
        }
    });
    await results(page);
    expect(asked.filter((url) => url.includes('.php'))).toHaveLength(1);
    expect(calls).toHaveLength(0);
});

test('all experiments: the runs of a closed card are asked for once, when it is opened', async({page, browser}) => {
    const finished = /^OVERVIEW_FINISHED_EXPERIMENTID=(\d+)/m.exec(cli('cli/seed_progress.php', '--state=overview'));
    needs(!finished, 'No experiment could be seeded.');
    const calls = await start(page);
    const card = `details[data-experimentid="${finished[1]}"]`;
    let address = '';
    for (let p = 0; p < 50 && address === ''; p++) {
        await page.goto('/local/catquizlab/runs.php?xpage=' + p, {waitUntil: 'networkidle'});
        address = await page.locator(card).count() ? page.url() : '';
    }
    expect(address).not.toBe('');
    // The open cards hold their runs; the closed ones have asked for nothing.
    expect(calls).toHaveLength(0);
    const runs = page.locator(`${card} [data-section="experimentruns"]`);
    await expect(runs.locator('[data-region="catquizlab-run-times"]')).toHaveCount(0);
    await page.locator(`${card} > summary`).focus();
    await page.keyboard.press('Enter');
    await expect(runs.locator('[data-region="catquizlab-run-times"]').first()).toBeAttached();
    await expect(runs).not.toHaveAttribute('aria-busy', 'true');
    expect(calls).toHaveLength(1);
    expect(JSON.parse(calls[0])[0].args).toMatchObject({name: 'experimentruns', id: parseInt(finished[1], 10)});
    await page.locator(`${card} > summary`).click();
    await page.locator(`${card} > summary`).click();
    expect(calls).toHaveLength(1);

    const context = await browser.newContext({javaScriptEnabled: false, storageState: await page.context().storageState()});
    const plain = await context.newPage();
    await plain.goto(address);
    await plain.locator(`${card} > summary`).click();
    await expect(plain.locator(`${card} [data-section="experimentruns"] a`))
        .toHaveAttribute('href', new RegExp('runs\\.php\\?experimentid=' + finished[1]));
    await context.close();
});

test('a worker\'s log is read when it is opened', async({page}) => {
    cli('cli/seed_progress.php', '--state=running');
    const calls = await start(page);
    await page.goto('/local/catquizlab/runs.php', {waitUntil: 'networkidle'});
    const tail = page.locator('[data-region="catquizlab-worker-tail"]').first();
    needs(!await tail.count(), 'No worker is listed.');
    expect(calls).toHaveLength(0);
    await tail.evaluate((element) => {
        for (let up = element.parentElement; up; up = up.parentElement) {
            if (up instanceof HTMLDetailsElement) {
                up.open = true;
            }
        }
    });
    await tail.locator(':scope > summary').click();
    await expect(tail.locator('pre')).toBeVisible();
    expect(calls.filter((body) => body.includes('workerlog'))).toHaveLength(1);
});

test('figures nobody has stored are said to be missing, computed once for two readers, and then shown', async({page, browser}) => {
    const id = /^PENDING_EXPERIMENTID=(\d+)/m.exec(cli('cli/seed_results.php', '--label=PENDING', '--persons=10'));
    needs(!id, 'No experiment could be seeded.');
    // Beside local/ before Moodle 5.1, beside public/ since.
    const config = ['../../admin/cli/cfg.php', '../../../admin/cli/cfg.php']
        .find((name) => fs.existsSync(path.resolve(__dirname, '../..', name)));
    const limit = (...args) => cli(config, '--component=local_catquizlab', '--name=snapshot_direct', ...args);
    const address = `/local/catquizlab/results.php?experimentid=${id[1]}`;
    limit('--set=5');
    try {
        await start(page);
        const context = await browser.newContext({storageState: await page.context().storageState()});
        const second = await context.newPage();
        const html = await (await page.request.get(address)).text();
        expect(html).toContain('data-region="catquizlab-pending"');
        expect(html, 'no figure beside it').not.toContain('catquizlab-basis-line');
        await Promise.all([page.goto(address), second.goto(address)]);
        for (const reader of [page, second]) {
            await expect(reader.locator('[data-region="catquizlab-basis-line"]')).toBeVisible({timeout: 60000});
            await expect(reader.locator('[data-region="catquizlab-pending"]')).toHaveCount(0);
        }
        const shown = await page.locator('[data-region="catquizlab-basis-line"]').textContent();
        const minute = () => Math.floor(Date.now() / 60000);
        const then = minute();
        await context.close();

        // Without JavaScript: the page says it, and computes the figures itself when asked to.
        limit('--set=1');
        const plaincontext = await browser.newContext({javaScriptEnabled: false,
            storageState: await page.context().storageState()});
        const plain = await plaincontext.newPage();
        await plain.goto(address + '&validityrule=engine&validity=all');
        await plain.locator('[data-region="catquizlab-pending"] a').click();
        await expect(plain.locator('[data-region="catquizlab-basis-line"]')).toBeVisible();
        // Never within the same minute: the time it names is that of the figures, not that of this view (#199).
        while (minute() === then) {
            await plain.waitForTimeout(500);
        }
        await plain.goto(address);
        await expect(plain.locator('[data-region="catquizlab-basis-line"]')).toHaveText(shown);
        await plaincontext.close();
    } finally {
        limit('--unset');
    }
});
