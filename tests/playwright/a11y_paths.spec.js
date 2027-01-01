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
 * Accessibility of the paths a11y.spec.js does not cover (#208): import, building blocks, report, batch start, CLASSIC
 * references, the setup and the settings, every confirmation before something irreversible, a form with errors, and
 * parts that are loaded only when they are opened. On each: axe (WCAG 2.1 A and AA, serious and critical), the keyboard,
 * and the page at 320 CSS pixels — 1280 at 400 %, and a phone — read from the left and from the right.
 *
 * What scrolls sideways within itself is allowed for tables and charts alone (WCAG 1.4.10 excepts parts that need two
 * dimensions); the page itself never does. docs/dev/barrierefreiheit.md
 */

const {test, expect} = require('@playwright/test');
const AxeBuilder = require('@axe-core/playwright').default;
const {execFileSync} = require('child_process');
const path = require('path');
const {needs} = require('./support/needs');
const {follows, resized, settled} = require('./support/page');

const MAIN = '#region-main';
const BASE = '/local/catquizlab/';

/**
 * Ids printed by a seeding command.
 *
 * @param {string} script The command under cli/.
 * @param {string[]} args Its arguments.
 * @returns {Object<string, string>} Name to value.
 */
const seed = (script, args) => {
    const out = execFileSync('php', [path.resolve(__dirname, '../../cli/' + script), ...args], {encoding: 'utf8'});
    return Object.fromEntries([...out.matchAll(/^([A-Z_]+)=(.*)$/gm)].map((m) => [m[1], m[2]]));
};

const login = async(page) => {
    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', process.env.MOODLE_ADMIN || 'admin');
    await page.fill('#password', process.env.MOODLE_ADMIN_PASSWORD || '');
    await follows(page, () => page.click('#loginbtn'));
};

/**
 * Serious and critical findings of axe, as "rule (count): elements", and what axe says of the first (the colours it saw).
 *
 * @param {import('@playwright/test').Page} page The page as it is now.
 * @returns {Promise<string[]>}
 */
const axe = async(page) => {
    const results = await new AxeBuilder({page}).include(MAIN).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    return results.violations.filter((v) => ['serious', 'critical'].includes(v.impact))
        .map((v) => `${v.id} (${v.nodes.length}): ` + v.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(', ')
            + ' — ' + ([...v.nodes[0].any, ...v.nodes[0].all, ...v.nodes[0].none][0] || {message: ''}).message);
};

/**
 * What makes the page wider than the window, apart from what scrolls within itself.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<string[]>} Elements that stick out; empty when the page fits.
 */
const sticksOut = (page) => page.evaluate((main) => {
    const width = document.documentElement.clientWidth;
    const scrolls = (el) => {
        for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
            if (['auto', 'scroll', 'hidden', 'clip'].includes(getComputedStyle(p).overflowX)) {
                return true;
            }
        }
        return false;
    };
    return [...document.querySelectorAll(`${main} *`)].filter((el) => {
        const box = el.getBoundingClientRect();
        // Boxes of a folded part have a place although nobody sees them.
        const seen = box.width > 1 && box.height > 1 && el.checkVisibility({checkVisibilityCSS: true});
        return seen && (box.right > width + 1 || box.left < -1) && !scrolls(el) && !el.closest('.sr-only, .visually-hidden');
    }).slice(0, 5).map((el) => `${el.tagName.toLowerCase()}.${String(el.className).slice(0, 60)} "`
        + (el.textContent || '').trim().slice(0, 40) + '"');
}, MAIN);

/**
 * What scrolls sideways within itself and is neither a table nor a chart.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<string[]>}
 */
const wrongScrollers = (page) => page.evaluate((main) => [...document.querySelectorAll(`${main} *`)].filter((el) =>
    ['auto', 'scroll'].includes(getComputedStyle(el).overflowX) && el.scrollWidth > el.clientWidth + 1
        && !el.querySelector('table, svg, canvas, pre') && !el.matches('pre, textarea, input, select, table, .form-control'))
    .slice(0, 5).map((el) => `${el.tagName.toLowerCase()}.${String(el.className).slice(0, 60)}`), MAIN);

/**
 * Walk the main region with Tab: every control is reached, shows that it has the focus, and has a name.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<{reached: number, all: number, unnamed: string[], unseen: string[]}>}
 */
const walk = async(page) => {
    // A row that changes its state on the way is a new element: then what was counted is no longer the page, again.
    for (let round = 0; ; round++) {
        const {whole, ...result} = await walkOnce(page);
        if (whole || round === 3) {
            return result;
        }
    }
};

/**
 * One walk through the main region.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<{whole: boolean, reached: number, all: number, unnamed: string[], unseen: string[]}>} whole: every
 *     control that was counted is still there.
 */
const walkOnce = async(page) => {
    const all = await page.evaluate((main) => {
        const usable = [...document.querySelectorAll(`${main} a[href], ${main} button, ${main} input:not([type=hidden]), `
            + `${main} select, ${main} textarea, ${main} summary, ${main} [tabindex="0"]`)].filter((el) =>
            !el.disabled && el.tabIndex >= 0 && el.checkVisibility({checkOpacity: false, checkVisibilityCSS: true})
            && (el.type !== 'radio' || el.checked || !document.querySelector(`input[name="${CSS.escape(el.name)}"]:checked`)));
        document.querySelectorAll('[data-walk]').forEach((el) => el.removeAttribute('data-walk'));
        usable.forEach((el, i) => el.setAttribute('data-walk', i));
        const first = document.createElement('span');
        first.tabIndex = -1;
        document.querySelector(main).prepend(first);
        first.focus();
        return usable.length;
    }, MAIN);
    const seen = new Map();
    for (let i = 0; i < all * 2 + 20 && seen.size < all; i++) {
        await page.keyboard.press('Tab');
        const now = await page.evaluate(() => {
            const el = document.activeElement;
            if (!el || el === document.body) {
                return null;
            }
            const style = getComputedStyle(el);
            const label = el.closest('label') || (el.id && document.querySelector(`label[for="${CSS.escape(el.id)}"]`));
            const name = (el.getAttribute('aria-label') || (el.getAttribute('aria-labelledby') || '').split(' ')
                .map((id) => (document.getElementById(id) || {}).textContent || '').join(' ')
                || (label && label.textContent) || el.textContent || el.value || el.title || el.alt || '').trim();
            // Moodle draws the focus as an outline or a shadow; on a hidden native control on the label beside it.
            const marked = style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0 || style.boxShadow !== 'none';
            const text = el.outerHTML.slice(0, 120);
            return {id: el.getAttribute('data-walk'), inside: Boolean(el.closest('#region-main')), name, marked, text};
        });
        if (now && now.id !== null) {
            seen.set(now.id, now);
        } else if (now && !now.inside && seen.size > 0) {
            break;
        }
    }
    const values = [...seen.values()];
    const whole = await page.locator(`${MAIN} [data-walk]`).count() === all;
    return {whole, reached: values.length, all, unnamed: values.filter((v) => v.name === '').map((v) => v.text),
        unseen: values.filter((v) => !v.marked).map((v) => v.text)};
};

/**
 * What fades from one colour into another. In between, text and background can be nearly the same colour (#208).
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<string[]>}
 */
const fades = (page) => page.evaluate((main) => [...document.querySelectorAll(`${main} *`)].filter((el) => {
    const style = getComputedStyle(el);
    const lasts = style.transitionDuration.split(',').map((t) => parseFloat(t) > 0);
    return (el.textContent || el.value || '').trim() !== '' && style.transitionProperty.split(',').some((property, i) =>
        lasts[i % lasts.length] && ['all', 'color', 'background-color', 'background', 'opacity'].includes(property.trim()));
}).slice(0, 5).map((el) => `${el.tagName.toLowerCase()}.${String(el.className).slice(0, 60)}`), MAIN);

/**
 * One page, three ways.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} what What it is, for the report.
 * @param {function(): Promise<void>} open Brings it up.
 */
const covered = async(page, what, open) => {
    await test.step(what, async() => {
        await resized(page, 1280, 900);
        await open();
        await expect(page.locator(MAIN)).toBeVisible();
        expect(await axe(page), `${what}: axe`).toEqual([]);
        expect(await fades(page), `${what}: fades from one colour into another`).toEqual([]);
        const keys = await walk(page);
        expect(keys.unnamed, `${what}: controls without a name`).toEqual([]);
        expect(keys.unseen, `${what}: focus that cannot be seen`).toEqual([]);
        expect(keys.reached, `${what}: controls reached with Tab, of ${keys.all}`).toBe(keys.all);
        await resized(page, 320, 640);
        await page.evaluate(() => window.dispatchEvent(new Event('resize')));
        await settled(page);
        expect(await sticksOut(page), `${what}: at 320 pixels`).toEqual([]);
        expect(await wrongScrollers(page), `${what}: scrolls sideways and is no table or chart`).toEqual([]);
        expect(await axe(page), `${what}: axe at 320 pixels`).toEqual([]);
        // From the right as Moodle does it: a language written that way, with the theme's mirrored style sheet.
        await page.goto('/?lang=en_rtl', {waitUntil: 'networkidle'});
        try {
            await open();
            await expect(page.locator('html[dir="rtl"]')).toHaveCount(1);
            expect(await sticksOut(page), `${what}: from the right, at 320 pixels`).toEqual([]);
            await resized(page, 1280, 900);
            expect(await sticksOut(page), `${what}: from the right`).toEqual([]);
        } finally {
            await page.goto('/?lang=en', {waitUntil: 'networkidle'});
        }
    });
};

/**
 * A refused field names its reason: Moodle ties the message to the field with aria-describedby (WCAG 3.3.1).
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').Locator} field The field.
 */
const explained = async(page, field) => {
    await expect(field).toHaveClass(/is-invalid/);
    const by = ((await field.getAttribute('aria-describedby')) || '').split(' ').filter(Boolean);
    expect(by, 'the field names no message').not.toEqual([]);
    const said = await Promise.all(by.map((id) => page.locator('#' + id).innerText()));
    expect(said.join('').trim(), 'the message is empty').not.toBe('');
};

let ids = {};

test.beforeAll(() => {
    try {
        // A language of its own rather than a changed one: nobody else's pages turn round.
        execFileSync('php', [path.resolve(__dirname, 'support/rtl_language.php')], {encoding: 'utf8'});
        ids = {...seed('seed_progress.php', ['--state=finished']), ...seed('seed_progress.php', ['--state=batch']),
            ...seed('seed_progress.php', ['--state=stopped']), ...seed('seed_progress.php', ['--state=running']),
            ...seed('seed_failed_attempt.php', []), ...seed('seed_remeasure.php', [])};
    } catch (e) {
        ids = {};
    }
});

test('planning: import, building blocks, batch start, references, the editor with errors', async({page}) => {
    test.setTimeout(400000);
    needs(!ids.PROGRESS_FINISHED_EXPERIMENTID, 'No experiment could be seeded.');
    const id = ids.PROGRESS_FINISHED_EXPERIMENTID;
    const go = (url) => () => page.goto(BASE + url, {waitUntil: 'networkidle'});
    await login(page);
    await covered(page, 'import', go('import.php'));
    await covered(page, 'building blocks, taking one', go('presets.php?fromexperiment=' + id));
    await covered(page, 'references', go('classicref.php?experimentid=' + id));
    await covered(page, 'batch start', go('batch.php?ids[]=' + ids.BATCH_IDS.split(',').join('&ids[]=')));
    await covered(page, 'the editor with an error', async() => {
        await page.goto(BASE + 'experiment.php', {waitUntil: 'networkidle'});
        await page.fill('input[name="name"]', '');
        await page.locator('input[name="submitbutton"], button[name="submitbutton"]').first().click();
        await page.waitForLoadState('networkidle');
        const field = page.locator('input[name="name"]');
        await explained(page, field);
    });
});

test('acting: every question before something irreversible', async({page}) => {
    test.setTimeout(400000);
    needs(!ids.STOPPED_EXPERIMENTID, 'No stopped experiment could be seeded.');
    await login(page);
    const key = await page.evaluate(() => window.M.cfg.sesskey);
    const go = (url) => () => page.goto(`${BASE}${url}&sesskey=${key}`, {waitUntil: 'networkidle'});
    const run = ids.STOPPED_RUNS.split(',')[2].split(':')[0];
    await covered(page, 'deleting an experiment', go('experiment.php?action=delete&id=' + ids.PROGRESS_FINISHED_EXPERIMENTID));
    await covered(page, 'deleting a run', go('runs.php?action=deletedeep&runid=' + run));
    await covered(page, 'resuming', go('runs.php?action=resumeexperiment&experimentid=' + ids.STOPPED_EXPERIMENTID));
    await covered(page, 'continuing', go('runs.php?action=continueexperiment&experimentid=' + ids.STOPPED_EXPERIMENTID));
    await covered(page, 'starting again', go('runs.php?action=restartstopped&experimentid=' + ids.STOPPED_EXPERIMENTID));
    await covered(page, 'one run', go('runs.php?runid=' + run));
});

test('repairing: the levels, the diagnosis of each, measuring again, deleting log entries', async({page}) => {
    test.setTimeout(600000);
    needs(!ids.RECOVERY_RUNID, 'No failed sitting could be seeded.');
    const go = (url) => () => page.goto(BASE + url, {waitUntil: 'networkidle'});
    await login(page);
    await covered(page, 'one experiment', go('runs.php?experimentid=' + ids.PROGRESS_RUNNING_EXPERIMENTID));
    await covered(page, 'diagnosis of the site', go('diagnosis.php'));
    await covered(page, 'diagnosis of a run', go('diagnosis.php?runid=' + ids.RECOVERY_RUNID));
    await page.goto(`${BASE}runs.php?runid=${ids.RECOVERY_RUNID}&show=failed`, {waitUntil: 'networkidle'});
    const sitting = await page.locator('[data-sitting]').first().getAttribute('data-sitting');
    await covered(page, 'one sitting, the rare actions of its run unfolded', async() => {
        await go(`runs.php?runid=${ids.RECOVERY_RUNID}&attemptid=${sitting}`)();
        await page.locator('[data-region="catquizlab-run-actions"] [data-action="catquizlab-more"]').press('Enter');
    });
    await covered(page, 'diagnosis of a sitting', go('diagnosis.php?attemptid=' + sitting));
    await covered(page, 'measuring again', go('remeasure.php?experimentid=' + ids.REMEASURE_EXPERIMENTID));
    await covered(page, 'deleting log entries', go('logcleanup.php'));
});

test('reading and setting up: report, setup, settings, a part loaded when it is opened', async({page}) => {
    test.setTimeout(400000);
    needs(!ids.PROGRESS_FINISHED_EXPERIMENTID, 'No experiment could be seeded.');
    const id = ids.PROGRESS_FINISHED_EXPERIMENTID;
    const go = (url) => () => page.goto(BASE + url, {waitUntil: 'networkidle'});
    await login(page);
    await covered(page, 'report', go('report.php?experimentid=' + id));
    await covered(page, 'setup', go('index.php?tab=setup'));
    await covered(page, 'settings with a refused value', async() => {
        await page.goto(BASE + 'index.php?tab=settings', {waitUntil: 'networkidle'});
        await page.fill('input[name="worker_concurrency"]', 'abc');
        await page.locator('input[name="submitbutton"], button[name="submitbutton"]').first().click();
        await page.waitForLoadState('networkidle');
        await explained(page, page.locator('input[name="worker_concurrency"]'));
        await expect(page.locator('input[name="worker_concurrency"]')).toHaveValue('abc');
    });
    await covered(page, 'the analysis basis, loaded when it is opened', async() => {
        await page.goto(`${BASE}results.php?experimentid=${id}&tab=overview&compute=1`, {waitUntil: 'networkidle'});
        const basis = page.locator('[data-region="catquizlab-analysis-basis"]');
        await expect(page.locator('html[data-catquizlab-sections="ready"]')).toHaveCount(1);
        await basis.locator('> summary').focus();
        await page.keyboard.press('Enter');
        await expect(basis.locator('[data-region="catquizlab-stoprules"]')).toBeVisible();
    });
});

test('a control can be read at every moment while its colours change', async({page}) => {
    // Seen in the audit of 2026122901: 1.84, 1.24 and 3.83 at 75, 90 and 120 ms after a click, 4.5 and more at the end.
    needs(ids.EXPERIMENTID, 'cli/seed_progress.php');
    await login(page);
    await page.goto(`${BASE}batch.php`, {waitUntil: 'networkidle'});
    const lowest = await page.evaluate(async(main) => {
        const channel = (v) => (v / 255 <= 0.03928 ? v / 255 / 12.92 : ((v / 255 + 0.055) / 1.055) ** 2.4);
        const light = (rgb) => 0.2126 * channel(rgb[0]) + 0.7152 * channel(rgb[1]) + 0.0722 * channel(rgb[2]);
        const parse = (text) => (text.match(/[\d.]+/g) || []).map(Number);
        const button = document.createElement('button');
        button.className = 'btn btn-outline-primary';
        button.textContent = 'Read me';
        document.querySelector(main).prepend(button);
        const contrast = () => {
            const style = getComputedStyle(button);
            const [ink, paper] = [parse(style.color), parse(style.backgroundColor)];
            // On the white page where the button lets it through.
            const through = paper.length > 3 ? paper[3] : 1;
            const [a, b] = [light(ink), light(paper.slice(0, 3).map((v) => v * through + 255 * (1 - through)))];
            return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        };
        let least = contrast();
        for (const look of ['btn btn-primary', 'btn btn-outline-primary', 'btn btn-secondary', 'btn btn-primary']) {
            button.className = look;
            const from = performance.now();
            while (performance.now() - from < 250) {
                await new Promise((done) => requestAnimationFrame(done));
                least = Math.min(least, contrast());
            }
        }
        button.remove();
        return least;
    }, MAIN);
    expect(lowest).toBeGreaterThanOrEqual(4.5);
});
