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

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';
const EXPERIMENT = process.env.PLOTS_EXPERIMENTID || '';
const BASIS = '[data-region="catquizlab-analysis-basis"]';
const PART = '[data-section="resultsbasis"]';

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
    await page.click('#loginbtn');
    await page.waitForLoadState('networkidle');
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
