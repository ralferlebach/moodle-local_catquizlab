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
 * What a screen reader says on the planning, confirming and setup paths (#208): Orca with Chromium, see listen.sh.
 *
 * Real keys go to the browser window. After every Tab the page says which control has the focus and Orca's log what was
 * said for it: the control's name and its kind have to be in it. Beyond that, by path: a refused field says why, a
 * confirmation says what it is about to do, a box that scrolls says what it holds, and what is loaded when a part is
 * opened can be read once it is there.
 *
 * Prints one line per path and, with ORCA_REPORT, writes everything heard as JSON. Ends with 1 when something was
 * missing.
 */

const {execFileSync} = require('child_process');
const fs = require('fs');
const path = require('path');
const {chromium} = require('../../playwright/node_modules/@playwright/test');

const BASE = (process.env.MOODLE_URL || 'http://127.0.0.1:8000') + '/local/catquizlab/';
const LOG = process.env.ORCA_LOG;
const MAIN = '#region-main';

/** @type {Object<string, RegExp>} What Orca calls the kinds of control. */
const KINDS = {
    link: /\blink\b/i, button: /\bbutton\b/i, select: /\bcombo box\b|\blist box\b|\bpop.?up\b/i, checkbox: /\bcheck box\b/i,
    radio: /\bradio button\b/i, text: /\bentry\b|\btext\b|\bspin button\b|\bautocomplete\b/i,
    summary: /\bbutton\b|\bexpanded\b|\bcollapsed\b|\bdisclosure\b/i, region: /\bregion\b|\blandmark\b|\bpanel\b|\btable\b/i,
};

const log = {file: null, rest: '', lines: []};

/**
 * Everything said so far. The log grows by megabytes a minute: only what is new is read.
 *
 * @returns {string[]}
 */
const said = () => {
    log.file = log.file || fs.openSync(LOG, 'r');
    const buffer = Buffer.alloc(1 << 20);
    for (let n = fs.readSync(log.file, buffer); n > 0; n = fs.readSync(log.file, buffer)) {
        log.rest += buffer.toString('utf8', 0, n);
    }
    // An utterance may hold line breaks; the next entry begins with a time of day.
    const entries = log.rest.split(/\n(?=\d\d:\d\d:\d\d\.\d+ - )/);
    // The last one may still be being written; it is whole when its voice settings are closed.
    log.rest = /\}\s*$/.test(entries[entries.length - 1]) ? '' : entries.pop();
    entries.forEach((entry) => {
        const at = /^\d\d:\d\d:\d\d\.\d+ - SPEECH OUTPUT: '([\s\S]*?)' ?(?:\{|$)/.exec(entry);
        if (at) {
            log.lines.push(at[1].trim());
        }
    });
    return log.lines;
};

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/** @type {RegExp} The echo of a key: said at once, before what the key brought about. */
const ECHO = /^(tab|shift tab|shift|return|down|left tab|backtab|kp add|plus)$/i;

/**
 * What is said while something is done: from the first thing that is not the echo of the key until it has been quiet for
 * a moment.
 *
 * @param {function(): (void|Promise<void>)} action What to do.
 * @param {number} most Milliseconds to wait at most.
 * @returns {Promise<string>}
 */
const heard = async(action, most = 6000) => {
    const before = said().length;
    await action();
    let count = -1;
    let quiet = 0;
    for (let t = 0; t < most && quiet < 4; t += 150) {
        await wait(150);
        const now = said();
        quiet = now.length === count && now.slice(before).some((l) => !ECHO.test(l.trim())) ? quiet + 1 : 0;
        count = now.length;
    }
    return said().slice(before).filter((l) => !ECHO.test(l.trim())).join(' | ');
};

const key = (name) => execFileSync('xdotool', ['key', '--clearmodifiers', name]);

/** Words as they are compared: spaces, case and punctuation do not matter. */
const plain = (text) => text.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();

/**
 * The control that has the focus: its place, name and kind.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<?{inside: boolean, name: string, kind: string, html: string}>}
 */
const focused = (page) => page.evaluate((main) => {
    const el = document.activeElement;
    if (!el || el === document.body) {
        return null;
    }
    const clean = (node) => {
        const copy = node.cloneNode(true);
        copy.querySelectorAll('[aria-hidden="true"], select, script').forEach((n) => n.remove());
        return copy.textContent;
    };
    const label = el.labels && el.labels[0];
    const by = (el.getAttribute('aria-labelledby') || '').split(' ').map((id) => document.getElementById(id)).filter(Boolean);
    const name = (by.map(clean).join(' ') || el.getAttribute('aria-label') || (label && clean(label))
        || (el.tagName === 'INPUT' ? el.value : clean(el)) || el.title || '').replace(/\s+/g, ' ').trim();
    const tag = el.tagName.toLowerCase();
    const type = (el.type || '').toLowerCase();
    const kind = el.getAttribute('role') === 'region' ? 'region' : tag === 'a' ? (el.getAttribute('role') === 'button' ? 'button' : 'link')
        : tag === 'button' || ['submit', 'button'].includes(type) ? 'button' : tag === 'select' ? 'select'
            : tag === 'summary' ? 'summary' : ['checkbox', 'radio'].includes(type) ? type : 'text';
    return {inside: Boolean(el.closest(main)), name, kind, html: el.outerHTML.slice(0, 140)};
}, MAIN);

const problems = [];
const report = {};

/**
 * Walk a page's main region with Tab and compare what is said with what is there.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} what The path, for the report.
 * @param {number} most Controls to walk at most.
 * @returns {Promise<Array<{name: string, kind: string, said: string}>>}
 */
const walk = async(page, what, most = 40) => {
    await page.bringToFront();
    await page.evaluate((main) => {
        const start = document.createElement('span');
        start.tabIndex = -1;
        document.querySelector(main).prepend(start);
        start.focus();
    }, MAIN);
    // A page is read out when it has loaded; its end is waited for, or the first control would drown in it.
    await heard(() => wait(1500), 15000);
    const lines = [];
    let missing = 0;
    for (let i = 0; i < most; i++) {
        let heardnow = await heard(() => key('Tab'));
        const now = await focused(page);
        if (!now || !now.inside) {
            break;
        }
        const words = plain(now.name).split(' ').slice(0, 12).join(' ');
        const complete = (text) => plain(text).includes(words) && KINDS[now.kind].test(text);
        if (!complete(heardnow)) {
            // Asked again as a user would, back and forth: speech cut off by the next event is not a missing name.
            await heard(() => key('shift+Tab'));
            heardnow += ' | ' + await heard(() => key('Tab'));
        }
        if (now.name === '' || !complete(heardnow)) {
            problems.push(`${what}: ${now.kind} "${now.name}" was heard as "${heardnow}" (${now.html})`);
            missing++;
        }
        lines.push({name: now.name, kind: now.kind, said: heardnow});
    }
    if (lines.length === 0) {
        problems.push(`${what}: no control was reached`);
    }
    report[what] = lines;
    console.log(`${missing === 0 && lines.length > 0 ? 'ok' : 'MISSING'}  ${what}: ${lines.length} controls`);
    return lines;
};

const expectSaid = (what, text, pattern) => {
    const ok = pattern.test(text);
    report[what] = {expected: String(pattern), said: text};
    console.log(`${ok ? 'ok' : 'MISSING'}  ${what}`);
    if (!ok) {
        problems.push(`${what}: ${pattern} is not in "${text}"`);
    }
};

const seed = (state) => Object.fromEntries([...execFileSync('php', [path.resolve(__dirname,
    '../../../cli/seed_progress.php'), '--state=' + state], {encoding: 'utf8'}).matchAll(/^([A-Z_]+)=(.*)$/gm)]
    .map((m) => [m[1], m[2]]));

(async() => {
    const ids = {...seed('finished'), ...seed('batch'), ...seed('stopped')};
    const id = ids.PROGRESS_FINISHED_EXPERIMENTID;
    const browser = await chromium.launch({headless: false, executablePath: process.env.PW_CHROMIUM_PATH || undefined,
        args: ['--force-renderer-accessibility=complete', '--no-sandbox']});
    const page = await browser.newPage({viewport: null});
    const go = async(url) => {
        await page.goto(BASE + url, {waitUntil: 'networkidle'});
    };
    await page.goto(BASE + '../../login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', process.env.MOODLE_ADMIN || 'admin');
    await page.fill('#password', process.env.MOODLE_ADMIN_PASSWORD || '');
    await page.click('#loginbtn');
    await page.waitForLoadState('networkidle');
    const session = await page.evaluate(() => window.M.cfg.sesskey);

    await go('import.php');
    await walk(page, 'import');
    await go('presets.php?fromexperiment=' + id);
    await walk(page, 'building blocks');
    await go('classicref.php?experimentid=' + id);
    await walk(page, 'references');
    await go('batch.php?ids[]=' + ids.BATCH_IDS.split(',').join('&ids[]='));
    const batch = await walk(page, 'batch start');
    expectSaid('batch start: the scrolling table says what it holds', batch.filter((l) => l.kind === 'region')
        .map((l) => l.said).join(' '), /\S/);

    await go(`experiment.php?action=delete&id=${id}&sesskey=${session}`);
    const deletion = await walk(page, 'deleting an experiment');
    expectSaid('deleting an experiment: what the buttons do', deletion.map((l) => l.said).join(' '), /delete/i);
    expectSaid('deleting an experiment: the question', await heard(async() => {
        // From the top of the page on, line by line, as somebody reads who does not jump.
        await page.reload({waitUntil: 'networkidle'});
        await wait(1500);
        key('KP_Add');
    }, 20000), /delet/i);
    await go(`runs.php?action=resumeexperiment&experimentid=${ids.STOPPED_EXPERIMENTID}&sesskey=${session}`);
    await walk(page, 'resuming');

    await go('index.php?tab=settings');
    await page.fill('input[name="worker_concurrency"]', 'abc');
    await page.locator('input[name="submitbutton"], button[name="submitbutton"]').first().click();
    await page.waitForLoadState('networkidle');
    const message = await page.locator('#id_error_worker_concurrency').innerText();
    await page.bringToFront();
    await heard(() => page.locator('input[name="submitbutton"], button[name="submitbutton"]').first().focus(), 15000);
    const field = await heard(() => page.focus('input[name="worker_concurrency"]'));
    expectSaid('settings: the refused field says why', plain(field), new RegExp(plain(message).split(' ').slice(0, 6).join(' ')));

    await go(`results.php?experimentid=${id}&tab=overview&compute=1`);
    await page.locator('html[data-catquizlab-sections="ready"]').waitFor({state: 'attached'});
    const summary = page.locator('[data-region="catquizlab-analysis-basis"] > summary');
    await page.bringToFront();
    await summary.focus();
    await wait(1500);
    const opened = await heard(() => key('Return'), 8000);
    await page.locator('[data-region="catquizlab-analysis-basis"] [data-region="catquizlab-stoprules"]').waitFor();
    expectSaid('results: opening a part says that it is open', opened, /expanded|loaded|loading|pressed/i);
    // What came with it is reached by going on with Tab, and said like everything else.
    const inside = [];
    for (let i = 0; i < 12; i++) {
        const now = await heard(() => key('Tab'));
        const at = await focused(page);
        const still = await page.evaluate(() => Boolean(document.activeElement.closest(
            '[data-region="catquizlab-analysis-basis"]')));
        if (!still) {
            break;
        }
        inside.push({...at, said: now, ok: plain(now).includes(plain(at.name).split(' ').slice(0, 12).join(' '))});
    }
    report['results: what was loaded when it was opened'] = inside;
    const reached = inside.filter((l) => l.ok);
    expectSaid('results: what was loaded when it was opened is reached and said', reached.length === inside.length
        ? reached.map((l) => l.said).join(' | ') : '', /\S/);

    await browser.close();
    if (process.env.ORCA_REPORT) {
        fs.writeFileSync(process.env.ORCA_REPORT, JSON.stringify({problems, report}, null, 2));
    }
    problems.forEach((p) => console.error('  - ' + p));
    process.exit(problems.length ? 1 : 0);
})().catch((e) => {
    console.error(e);
    process.exit(2);
});
