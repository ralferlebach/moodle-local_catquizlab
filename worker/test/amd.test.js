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
 * What the page scripts do on a page (#205 AK03): amd/src unchanged in a real browser (testlib/amd_page.js).
 *
 * With CATQUIZLAB_AMD_LCOV the lines that ran are written there.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const {test, before, after} = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const {start} = require('../testlib/amd_page');

/** @type {object} The browser and its server. */
let lab;

before(async() => {
    lab = await start();
});

after(async() => {
    if (process.env.CATQUIZLAB_AMD_LCOV) {
        fs.writeFileSync(process.env.CATQUIZLAB_AMD_LCOV, lab.lcov());
    }
    await lab.close();
});

/** What a region of the page says. */
const text = (page, region) => page.$eval(`[data-region="${region}"]`, (el) => el.textContent);
const attribute = (page, selector, name) => page.$eval(selector, (el, n) => el.getAttribute(n), name);
const load = (page, name, ...args) => page.evaluate(async(n, a) => {
    window.module = await import('local_catquizlab/' + n);
    await window.module.init(...a);
}, name, args);
const type = async(page, selector, value) => {
    await page.$eval(selector, (el) => {
        el.focus();
        el.select();
    });
    await page.keyboard.press('Backspace');
    await page.keyboard.type(value);
};

// --- Messages kept over a reload of the page's own ---------------------------------------------------------------

test('page_reload: a message still standing comes back after the page reloads itself, once, as text', async() => {
    await lab.open('<div id="user-notifications"><div class="alert alert-success">Start accepted &lt;b&gt;'
        + '<button>x</button><span class="sr-only">hidden</span></div><div class="alert alert-danger">Lost</div>'
        + '<div class="alert">Plain</div><div class="alert alert-info"> </div></div>', async(page) => {
        await Promise.all([page.waitForNavigation(), page.evaluate(async() => {
            (await import('local_catquizlab/page_reload')).reload();
        })]);
        const shown = () => page.evaluate(async() => {
            window.notices.length = 0;
            await (await import('local_catquizlab/page_reload')).restore();
            return window.notices;
        });
        // The same three stand on the reloaded page: nothing is said twice.
        const kept = await page.evaluate(() => window.sessionStorage.getItem('local_catquizlab/notices'));
        assert.deepStrictEqual(JSON.parse(kept).notices.map((n) => [n.kind, n.text]),
            [['success', 'Start accepted <b>'], ['danger', 'Lost'], ['info', 'Plain']]);
        assert.deepStrictEqual(await shown(), []);
        await page.evaluate((k) => {
            document.getElementById('user-notifications').innerHTML = '';
            window.sessionStorage.setItem('local_catquizlab/notices', k);
        }, kept);
        assert.deepStrictEqual(await shown(), [{message: 'Start accepted &lt;b&gt;', type: 'success'},
            {message: 'Lost', type: 'error'}, {message: 'Plain', type: 'info'}]);
        assert.deepStrictEqual(await shown(), [], 'once');
        // Of another page, or an hour old: not shown. Unreadable: left alone.
        for (const change of [{page: '/other'}, {at: 0}]) {
            await page.evaluate((k, c) => window.sessionStorage.setItem('local_catquizlab/notices',
                JSON.stringify({...JSON.parse(k), ...c})), kept, change);
            assert.deepStrictEqual(await shown(), []);
        }
        await page.evaluate(() => window.sessionStorage.setItem('local_catquizlab/notices', '{'));
        assert.deepStrictEqual(await shown(), []);
    });
});

test('page_reload: without storage the page is reloaded all the same', async() => {
    await lab.open('', async(page) => {
        const before = lab.served();
        await Promise.all([page.waitForNavigation(), page.evaluate(async() => {
            window.Storage.prototype.setItem = () => {
                throw new Error('no storage');
            };
            (await import('local_catquizlab/page_reload')).reload();
        })]);
        assert.strictEqual(lab.served(), before + 1);
    });
});

test('page_reload: a page that is being left is not reloaded; if nothing comes of the click, later', async() => {
    await lab.open('', async(page) => {
        const before = lab.served();
        const wait = await page.evaluate(async() => {
            const {reload} = await import('local_catquizlab/page_reload');
            window.dispatchEvent(new Event('beforeunload', {cancelable: true}));
            let asked = 0;
            window.setTimeout = (callback, delay) => {
                window.later = callback;
                asked = delay;
                return 1;
            };
            reload();
            return asked;
        });
        assert.ok(wait > 25000 && wait <= 30000, `put off by ${wait} ms`);
        await new Promise((resolve) => setTimeout(resolve, 300));
        assert.strictEqual(lab.served(), before, 'what was clicked goes first');
        await Promise.all([page.waitForNavigation(), page.evaluate(() => {
            const now = Date.now() + 31000;
            Date.now = () => now;
            window.later();
        })]);
        assert.strictEqual(lab.served(), before + 1, 'a download, for instance: the page is reloaded after all');
    });
});

// --- The markers of a plot from the keyboard -----------------------------------------------------------------------

const PLOT = '<button id="outside">x</button><div data-region="catquizlab-chart-points"><svg width="200" height="60">'
    + [0, 1, 2].map((i) => `<circle data-region="point" tabindex="${i ? -1 : 0}" cx="${20 + 60 * i}" cy="20" r="8" `
        + `aria-label="Point ${i + 1}"></circle>`).join('') + '</svg><p data-region="catquizlab-point-readout" hidden></p></div>'
    + '<svg width="50" height="50"><circle data-region="point" id="lonely" tabindex="0" cx="20" cy="20" r="8"></circle></svg>';

test('plot_points: one stop, the arrows go along, the readout says which', async() => {
    await lab.open(PLOT, async(page) => {
        await load(page, 'plot_points');
        await page.evaluate(() => window.module.init());
        const at = () => page.evaluate(() => [document.activeElement.getAttribute('aria-label'),
            document.querySelector('[data-region="catquizlab-point-readout"]').textContent,
            document.querySelectorAll('[data-region="catquizlab-chart-points"] [tabindex="0"]').length,
            document.querySelectorAll('[data-focused]').length]);
        await page.focus('#outside');
        await page.keyboard.press('Tab');
        assert.deepStrictEqual(await at(), ['Point 1', 'Point 1', 1, 1]);
        for (const [key, name] of [['ArrowRight', 'Point 2'], ['ArrowDown', 'Point 3'], ['ArrowRight', 'Point 3'],
            ['ArrowLeft', 'Point 2'], ['ArrowUp', 'Point 1'], ['ArrowLeft', 'Point 1'], ['End', 'Point 3'], ['Home', 'Point 1'],
            ['x', 'Point 1']]) {
            await page.keyboard.press(key);
            assert.deepStrictEqual(await at(), [name, name, 1, 1], key);
        }
        // With Ctrl it is the browser's key; a name of the prototype is no move.
        await page.keyboard.down('Control');
        await page.keyboard.press('ArrowRight');
        await page.keyboard.up('Control');
        assert.strictEqual((await at())[0], 'Point 1');
        await page.evaluate(() => document.activeElement.dispatchEvent(
            new KeyboardEvent('keydown', {key: 'constructor', bubbles: true})));
        assert.strictEqual((await at())[0], 'Point 1');
        // A marker without a readout does not fail; elsewhere nothing happens.
        await page.evaluate(() => document.getElementById('lonely').focus());
        await page.keyboard.press('ArrowRight');
        await page.focus('#outside');
        await page.keyboard.press('ArrowRight');
        assert.strictEqual(await page.$$eval('[data-focused]', (n) => n.length), 0);
        assert.strictEqual(await attribute(page, 'html', 'data-catquizlab-plotkeys'), 'ready');
    });
});

// --- Folded parts --------------------------------------------------------------------------------------------------

const PARTS = '<details id="d"><summary>A</summary><div data-section="resultsbasis" data-section-id="7" '
    + 'data-section-filter=\'{"strategy":"fastest","n":3}\'></div><details id="inner"><summary>B</summary>'
    + '<div data-section="workerlog"></div></details></details>';
const answer = (page, i, value) => page.evaluate(async(n, v) => {
    window.calls[n].resolve(v);
    await new Promise((r) => setTimeout(r, 30));
}, i, value);
const refuse = (page, i) => page.evaluate(async(n) => {
    window.calls[n].reject(new Error('no'));
    await new Promise((r) => setTimeout(r, 30));
}, i);
const calls = (page) => page.evaluate(() => window.calls.map((c) => [c.methodname, c.args]));

test('section: asked for when it is opened, said while it loads and when it fails, tried again on request', async() => {
    await lab.open(PARTS, async(page) => {
        await load(page, 'section');
        await page.evaluate(() => window.module.init());
        assert.strictEqual(await attribute(page, 'html', 'data-catquizlab-sections'), 'ready');
        assert.deepStrictEqual(await calls(page), [], 'nothing while closed');
        await page.click('#d > summary');
        await page.waitForFunction(() => window.calls.length === 1);
        assert.deepStrictEqual(await calls(page), [['local_catquizlab_section', {name: 'resultsbasis', id: 7,
            filter: [{name: 'strategy', value: 'fastest'}, {name: 'n', value: '3'}]}]], 'the inner one is not open');
        assert.deepStrictEqual(await page.$eval('[data-section="resultsbasis"]', (el) => [el.textContent,
            el.getAttribute('aria-busy')]), ['[section:loading]', 'true']);
        await refuse(page, 0);
        assert.strictEqual(await page.$eval('[data-section="resultsbasis"] [role="alert"]', (el) => el.textContent),
            '[section:failed][section:retry]');
        assert.strictEqual(await attribute(page, '[data-section="resultsbasis"]', 'aria-busy'), null);
        await page.click('[data-section="resultsbasis"] button');
        await answer(page, 1, {html: '<p>There</p>'});
        assert.deepStrictEqual(await page.$eval('[data-section="resultsbasis"]', (el) => [el.innerHTML, el.dataset.sectionState]),
            ['<p>There</p>', 'loaded']);
        // Closed and opened again: there already.
        await page.click('#d > summary');
        await page.click('#d > summary');
        await new Promise((r) => setTimeout(r, 50));
        assert.strictEqual((await calls(page)).length, 2);
        // Out of date while it is open: asked for again; the closed one waits for its opening.
        await page.evaluate(() => window.module.stale(document.body));
        assert.strictEqual((await calls(page)).length, 3);
        await answer(page, 2, {html: '<p>Newer</p>'});
        assert.strictEqual(await page.$eval('[data-section="resultsbasis"]', (el) => el.textContent), 'Newer');
        // Asked for a snapshot of what was computed; a refusal is nobody's business.
        await page.evaluate(() => window.module.prepare(7, {strategy: 'classic'}));
        assert.deepStrictEqual((await calls(page))[3], ['local_catquizlab_prepare_results', {experimentid: 7,
            filter: [{name: 'strategy', value: 'classic'}]}]);
        await refuse(page, 3);
        await page.evaluate(() => window.module.prepare(7, null));
        assert.deepStrictEqual((await calls(page))[4][1].filter, []);
    });
});

const PENDING = '<div data-region="catquizlab-pending" aria-busy="true" data-experimentid="7" data-tab="overview" '
    + 'data-filter="{}" data-here="/page?compute=1"><p data-region="catquizlab-pending-text">wait</p></div>';

test('section: a part open from the start is loaded; figures that are ready bring the page back with them', async() => {
    await lab.open(PENDING + '<details open><summary>A</summary><div data-section="experimentruns" data-section-id="x"></div>'
        + '</details>', async(page) => {
        await load(page, 'section');
        const asked = await calls(page);
        assert.deepStrictEqual(asked.map((c) => c[0]).sort(), ['local_catquizlab_prepare_results', 'local_catquizlab_section']);
        assert.strictEqual(asked.find((c) => c[0] === 'local_catquizlab_section')[1].id, 0);
        const i = asked.findIndex((c) => c[0] === 'local_catquizlab_prepare_results');
        assert.deepStrictEqual(asked[i][1], {experimentid: 7, filter: [], tab: 'overview'});
        await Promise.all([page.waitForNavigation(), page.evaluate((n) => window.calls[n].resolve({ready: true}), i)]);
        assert.strictEqual(new URL(page.url()).search, '');
    });
});

test('section: figures that cannot be kept are computed by the page; a failure is said, with a way to try again', async() => {
    await lab.open(PENDING, async(page) => {
        await load(page, 'section');
        await Promise.all([page.waitForNavigation(), page.evaluate(() => window.calls[0].resolve({direct: true}))]);
        assert.strictEqual(new URL(page.url()).search, '?compute=1');
    });
    await lab.open(PENDING, async(page) => {
        await page.evaluate(() => {
            // The waiting between two questions is not waited for.
            const ordinary = window.setTimeout;
            window.setTimeout = (fn, ms) => ordinary(fn, ms === 3000 ? 0 : ms);
        });
        await load(page, 'section');
        await answer(page, 0, {ready: false, direct: false});
        assert.strictEqual((await calls(page)).length, 2, 'asked again');
        await refuse(page, 1);
        assert.strictEqual(await text(page, 'catquizlab-pending-text'), '[snapshot:pendingfailed][section:retry]');
        assert.strictEqual(await attribute(page, '[data-region="catquizlab-pending"]', 'aria-busy'), null);
        await Promise.all([page.waitForNavigation(), page.click('[data-region="catquizlab-pending"] button')]);
    });
});

test('section_loader: an answer to a question from before the change is not shown', async() => {
    await lab.open('', async(page) => {
        const seen = await page.evaluate(async() => {
            const {createLoader} = await import('local_catquizlab/section_loader');
            const asked = [];
            const shown = [];
            const loader = createLoader({request: () => new Promise((resolve) => asked.push(resolve)), loading: () => undefined,
                show: (html) => shown.push(html), failed: () => undefined});
            const states = [loader.state(), loader.stale(), await loader.retry()];
            const opened = loader.open();
            states.push(await loader.open(), loader.stale());
            asked[0]('old');
            await new Promise((r) => setTimeout(r, 10));
            asked[1]('new');
            states.push(await opened, loader.stale(), loader.state());
            return {states, shown, asked: asked.length};
        });
        assert.deepStrictEqual(seen, {states: ['closed', 'closed', 'closed', 'loading', 'loading', 'loaded', 'stale', 'stale'],
            shown: ['new'], asked: 2});
    });
});

// --- Live figures --------------------------------------------------------------------------------------------------

const region = (name, more = '') => `<span data-region="catquizlab-${name}" ${more}></span>`;
const TIMES = ['started', 'elapsed', 'finish', 'remaining', 'own', 'status', 'reason', 'method', 'asof', 'stale'];
const LIVE = '<div data-region="catquizlab-status" data-next="start"></div>'
    + '<div class="alert" data-region="catquizlab-liveerror"></div><div data-region="catquizlab-eta"></div>'
    + '<div data-region="catquizlab-questions"></div><div data-region="catquizlab-overview-eta"></div>'
    + ['liveworkers', 'queued', 'running', 'collected', 'failed', 'heldsittings', 'cancelled', 'status-label', 'status-runs',
        'status-sittings', 'status-problems', 'status-reason', 'status-asof', 'status-technical', 'questions-text', 'questions-kind',
        'questions-apart', 'questions-bar', 'progress-label', 'progress-count', 'progress-reason', 'progress-results',
        'progress-workerstates', 'progress-bar', 'experiment-state', 'experiment-progress', 'free', 'overview-population',
        'overview-count', 'overview-bar', 'overview-questions', 'overview-questions-bar', 'overview-state-running',
        'overview-finish', 'overview-remaining', 'overview-status', 'overview-reason', 'exp-7-label', 'exp-7-count', 'exp-7-bar',
        'exp-7-questions', 'exp-7-questions-bar', 'exp-7-finish', ...TIMES.map((t) => 'eta-' + t),
        ...['card', 'bar', 'bartext', 'progress', 'questions', 'apart', 'status', 'started', 'elapsed', 'finish', 'remaining', 'own',
            'owntime', 'ahead', 'basis'].map((t) => 'run-3-' + t)].map((r) => region(r)).join('')
    + '<details data-experimentid="7" data-region="catquizlab-exp-7" open><summary>E</summary>'
    + '<div data-section="experimentruns" data-section-id="7"></div></details>';
const words = Object.fromEntries(TIMES.map((t) => [t, t + '!']));
const runtimes = [{runid: 3, text: {...words, owntime: 'ot', ahead: 'a', basis: 'b'}}, {runid: 4, text: words}];
const snapshot = (more = {}) => ({shape: 's1', revision: 'r1', settled: false, liveworkers: 2, queued: 5, running: 1, collected: 9,
    failed: 0, heldsittings: 0, cancelled: 0, regions: [{name: 'catquizlab-free', text: 'x'}],
    runs: [{runid: 3, cardhtml: '<b>card</b>', percent: 20}, {runid: 9}],
    status: {next: 'start', phase: 'running', label: 'Running', runs: '1 of 2', sittings: '3', problemtext: '', reason: 'why',
        computedtext: 'now', technical: 't'},
    experiment: {label: 'Running', done: 9, total: 30}, ...more});
const PROGRESS = {label: 'P', done: 9, total: 30, percent: 30, reason: '', resultstext: 'r', now: {workerstates: '2 playing'},
    sittingstext: '9 of 30', questions: {text: '12 of 40', kindlabel: 'known', kind: 'known', percent: 30, done: 12},
    time: {reliability: 'good', text: {...words, computed: '12:00'}, runs: runtimes},
    runs: [{runid: 3, done: 1, total: 4, percent: 25, held: true, statuslabel: 'Held', questions: {text: 'q', done: 5},
        sittingstext: '1 of 4'}, {runid: 4, sittingsshort: '2 / 4', barpercent: 50, bartext: 'half'}]};
const OVERVIEW = {totals: {text: 'All', done: 3, total: 9, percent: 33, sittingstext: 's', questions: {text: 'oq', percent: 40},
    states: [{state: 'running', count: 1}]}, time: {text: words, reliability: 'poor'},
experiments: [{experimentid: 7, label: 'E', reason: '', done: 3, total: 9, percent: 33, sittingstext: 's', state: 'running',
    questions: {percent: 1, text: 'eq'}, time: {text: words, runs: runtimes}, runs: PROGRESS.runs}]};

/** Answers a poll as the poller's answers look. */
const poll = (page, i, value) => answer(page, i, value);
/** The page's clock: the poller's waits are done at once, on request. */
const CLOCK = '<script>window.waits = []; const later = window.setTimeout; window.setTimeout = (fn, ms) => ms >= 1000'
    + ' ? window.waits.push({fn, ms}) : later(fn, ms); window.tick = async() => { const w = window.waits.pop(); window.waits = [];'
    + ' w.fn(); await new Promise((r) => later(r, 30)); return w.ms; };</script>';

test('livestatus: one snapshot fills every figure of an experiment\'s page', async() => {
    await lab.open(LIVE, async(page) => {
        await load(page, 'livestatus', 's1', '7', 0, '');
        assert.deepStrictEqual(await calls(page), [['local_catquizlab_live_status', {experimentid: 7, page: 0, revision: ''}]]);
        await poll(page, 0, snapshot({progress: PROGRESS}));
        for (const [name, value] of Object.entries({liveworkers: '2', queued: '5', free: 'x', 'status-label': 'Running',
            'progress-count': '9 / 30', 'questions-text': '12 of 40', 'eta-finish': 'finish!', 'eta-asof': 'eta:asof(12:00)',
            'run-3-card': 'card', 'run-3-progress': '1 / 4', 'run-3-questions': 'q', 'run-3-status': 'Held', 'run-3-ahead': 'areason!',
            'run-3-basis': 'b', 'experiment-progress': '9 / 30', 'progress-workerstates': '2 playing'})) {
            assert.strictEqual(await text(page, 'catquizlab-' + name), value, name);
        }
        assert.deepStrictEqual(await page.$eval('[data-region="catquizlab-run-3-bar"]', (b) => [b.style.width,
            b.getAttribute('aria-valuenow'), b.getAttribute('aria-valuetext'), b.classList.contains('bg-danger')]),
        ['25%', '25', '1 of 4', true]);
        assert.deepStrictEqual(await page.$eval('[data-region="catquizlab-questions"]', (b) => [b.dataset.kind, b.dataset.done]),
            ['known', '12']);
        assert.strictEqual(await attribute(page, '[data-region="catquizlab-eta"]', 'data-reliability'), 'good');
        assert.strictEqual(await attribute(page, '[data-region="catquizlab-status"]', 'data-phase'), 'running');
        assert.strictEqual(await page.$eval('[data-region="catquizlab-liveerror"]', (b) => b.style.display), 'none');
    }, CLOCK);
});

test('livestatus: the overview, its opened parts out of date when their figures change', async() => {
    await lab.open(LIVE, async(page) => {
        await load(page, 'section');
        await answer(page, 0, {html: 'runs'});
        await load(page, 'livestatus', '', 0, '2', '');
        assert.deepStrictEqual((await calls(page))[1][1], {experimentid: 0, page: 2, revision: ''});
        await poll(page, 1, snapshot({overview: OVERVIEW}));
        assert.strictEqual(await text(page, 'catquizlab-overview-count'), '3 / 9');
        assert.strictEqual(await text(page, 'catquizlab-overview-state-running'), '1');
        assert.strictEqual(await text(page, 'catquizlab-exp-7-questions'), 'eq');
        assert.strictEqual(await attribute(page, '[data-region="catquizlab-exp-7"]', 'data-state'), 'running');
        assert.strictEqual((await calls(page)).length, 2);
        // The next poll: more is done, so the runs somebody has open are asked for again.
        await page.evaluate(() => window.tick());
        await poll(page, 2, snapshot({overview: {...OVERVIEW, experiments: [{...OVERVIEW.experiments[0], done: 4}]}}));
        const asked = await calls(page);
        assert.strictEqual(asked[3][0], 'local_catquizlab_section');
    }, CLOCK);
});

test('livestatus: another next step or other rows: the page is loaded anew', async() => {
    for (const change of [{status: {...snapshot().status, next: 'resume'}}, {shape: 's2'}]) {
        await lab.open(LIVE, async(page) => {
            await load(page, 'livestatus', 's1', 7, 0, '');
            const before = lab.served();
            await Promise.all([page.waitForNavigation(), page.evaluate((s) => window.calls[0].resolve(s), snapshot(change))]);
            assert.strictEqual(lab.served(), before + 1);
        }, CLOCK);
    }
});

test('livestatus: failures are said; after three the reader starts it again; unchanged moves only the installation', async() => {
    await lab.open(LIVE, async(page) => {
        await load(page, 'livestatus', 's1', 7, 0, 'r0');
        await refuse(page, 0);
        assert.strictEqual(await text(page, 'catquizlab-eta-stale'), 'eta:stale');
        assert.strictEqual(await text(page, 'catquizlab-liveerror'), '');
        await page.evaluate(() => window.tick());
        await refuse(page, 1);
        await page.evaluate(() => window.tick());
        await refuse(page, 2);
        assert.strictEqual(await text(page, 'catquizlab-liveerror'), 'live:interruptedlive:reconnect');
        await page.click('[data-region="catquizlab-liveerror"] button');
        await page.waitForFunction(() => window.calls.length === 4, {timeout: 1000});
        await poll(page, 3, {unchanged: true, settled: true, revision: 'r0', liveworkers: 4, regions: [{name: 'catquizlab-free', text: 'y'}]});
        assert.deepStrictEqual([await text(page, 'catquizlab-liveworkers'), await text(page, 'catquizlab-free'),
            await text(page, 'catquizlab-queued')], ['4', 'y', '']);
        // Started again for another experiment: the old schedule ends, one listener for the page.
        await page.evaluate(() => window.module.init('s1', 8, 0, ''));
        await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
        assert.strictEqual((await calls(page))[4][1].experimentid, 8);
    }, CLOCK);
});

test('livestatus: a part somebody closed stays closed after a reload', async() => {
    await lab.open(LIVE, async(page) => {
        await load(page, 'livestatus', 's1', 7, 0, '');
        await page.click('details > summary');
        await page.waitForFunction(() => window.sessionStorage.getItem('catquizlab-exp-open-7') === '0');
        await page.reload();
        await load(page, 'livestatus', 's1', 7, 0, '');
        assert.strictEqual(await page.$eval('details', (d) => d.open), false);
    }, CLOCK);
});

test('poller: asleep while nobody looks, slower when settled, tired after half an hour, strangers\' answers unread', async() => {
    await lab.open('', async(page) => {
        const seen = await page.evaluate(async() => {
            const {createPoller} = await import('local_catquizlab/poller');
            const log = [];
            const page = {hidden: false, now: 0, timer: null, give: () => Promise.resolve({revision: 'a'})};
            const poller = createPoller({request: (q) => {
                log.push(`ask ${q.scope.id} ${q.revision}`);
                return page.give();
            }, apply: () => log.push('apply'), unchanged: () => log.push('unchanged'), failed: (n) => log.push('failed ' + n),
            hidden: () => page.hidden, now: () => page.now, setTimer: (fn, ms) => {
                page.timer = [fn, ms];
                return page.timer;
            }, clearTimer: () => {
                page.timer = null;
            }, interval: 2, settled: 30, maxIdle: 100});
            // The planned call, done now; its wait is noted.
            const tick = async() => {
                if (page.timer === null) {
                    log.push('nothing planned');
                    return;
                }
                const [fn, ms] = page.timer;
                page.timer = null;
                log.push('after ' + ms);
                fn();
                await new Promise((r) => setTimeout(r, 5));
            };
            poller.visible();
            poller.setScope({id: 1});
            await tick();
            poller.start();
            await tick();
            page.give = () => Promise.resolve({settled: true, revision: 'b'});
            await tick();
            page.give = () => Promise.resolve({settled: true, revision: 'b', unchanged: true});
            await tick();
            page.hidden = true;
            poller.visible();
            await tick();
            page.hidden = false;
            poller.visible();
            log.push('--');
            // Another scope while the answer is out: that answer is of the one before.
            let late;
            page.give = () => new Promise((resolve, reject) => {
                late = {resolve, reject};
            });
            await tick();
            poller.setScope({id: 2}, 'k');
            poller.visible();
            await tick();
            late.resolve({revision: 'old'});
            await new Promise((r) => setTimeout(r, 5));
            await tick();
            poller.setScope({id: 3});
            late.reject(new Error('of the scope before'));
            await new Promise((r) => setTimeout(r, 5));
            page.give = () => Promise.reject(new Error('no'));
            await tick();
            await tick();
            await tick();
            await tick();
            log.push('--');
            page.give = () => Promise.resolve({revision: 'c'});
            poller.start();
            page.hidden = true;
            await tick();
            page.hidden = false;
            poller.visible();
            page.now = 1000;
            await tick();
            await tick();
            return {log, state: poller.state()};
        });
        assert.deepStrictEqual(seen.log, ['nothing planned',
            'after 0', 'ask 1 ', 'apply', 'after 2', 'ask 1 ', 'apply', 'after 30', 'ask 1 b', 'unchanged', 'nothing planned', '--',
            'after 0', 'ask 1 b', 'after 0', 'after 0', 'ask 2 k', 'after 0', 'ask 3 ', 'failed 1', 'after 4', 'ask 3 ', 'failed 2',
            'after 8', 'ask 3 ', 'failed 3', 'nothing planned', '--', 'after 0', 'after 0', 'nothing planned']);
        assert.deepStrictEqual(seen.state, {running: false, inflight: false, failures: 0, revision: '', settled: false,
            counts: {requests: 8, applied: 2, unchanged: 1, stale: 2, overlapped: 1}});
    });
});

// --- Levels of a varied factor -------------------------------------------------------------------------------------

const AREAS = '<span data-catquizlab-levels-state="items">not varied</span><textarea name="items" data-catquizlab-levels="items">'
    + '10/20\r\n\nten</textarea><textarea name="se" data-catquizlab-levels="se">0,3/0.5\n0.3/0,5</textarea>'
    + '<textarea name="strength" data-catquizlab-levels="strength">shift=0.5\n150\nodd=1\n10</textarea>'
    + '<textarea name="locked" data-catquizlab-levels="items" disabled>1/2</textarea>';

test('levels: rows instead of lines, what the server would refuse is said, the lines stay what is sent', async() => {
    await lab.open(AREAS, async(page) => {
        await load(page, 'levels');
        const rows = (field) => page.$$eval(`[data-region="catquizlab-levels-${field}"] li`, (items) => items.map((li) => [
            ...Array.from(li.querySelectorAll('input, select')).map((el) => el.value), li.querySelector('[role="status"]').textContent]));
        const sent = (field) => page.$eval(`textarea[name="${field}"]`, (a) => a.value);
        assert.deepStrictEqual(await rows('items'), [['10', '20', ''], ['ten', '', 'levels:itempairshort']]);
        assert.deepStrictEqual(await rows('se'), [['0,3', '0.5', ''], ['0.3', '0,5', 'levels:duplicateshort']]);
        assert.deepStrictEqual((await rows('strength')).map((r) => r[2]), ['', 'levels:shareshort',
            'levels:unknownkeyshort(shift, factor, sd, fraction)', '']);
        assert.strictEqual(await page.$eval('[data-catquizlab-levels-state="items"]', (s) => s.textContent), 'levels:varied(2)');
        assert.strictEqual(await page.$eval('textarea[name="locked"]', (a) => a.hidden), false, 'left alone');
        // The unreadable one made readable, wrong the other way round, right again.
        const second = '[data-region="catquizlab-levels-items"] li:nth-child(2) ';
        await type(page, second + 'input:nth-of-type(1)', '30');
        await type(page, second + 'input:nth-of-type(2)', '5');
        assert.deepStrictEqual((await rows('items'))[1], ['30', '5', 'levels:minmaxshort']);
        assert.strictEqual(await attribute(page, second + 'input', 'aria-invalid'), 'true');
        await type(page, second + 'input:nth-of-type(2)', '40');
        assert.deepStrictEqual([(await rows('items'))[1][2], await sent('items')], ['', '10/20\n30/40']);
        await type(page, second + 'input:nth-of-type(1)', '0');
        await type(page, second + 'input:nth-of-type(2)', '0');
        assert.strictEqual((await rows('items'))[1][2], 'levels:itemspositiveshort');
        // Another one: the focus goes into it, and the keyboard goes on from there.
        await page.click('[data-region="catquizlab-levels-se"] > button');
        await page.keyboard.type('-1');
        await page.keyboard.press('Tab');
        await page.keyboard.type('1');
        assert.deepStrictEqual((await rows('se'))[2], ['-1', '1', 'levels:sepositiveshort']);
        // Taken away again: the next one is no duplicate any more, the focus stays in the editor.
        await page.click('[data-region="catquizlab-levels-se"] li:nth-child(3) button');
        await page.click('[data-region="catquizlab-levels-se"] li:nth-child(1) button');
        assert.deepStrictEqual([await rows('se'), await sent('se')], [[['0.3', '0,5', '']], '0.3/0,5']);
        assert.strictEqual(await page.evaluate(() => document.activeElement.textContent), 'levels:add');
        // A strength: the key chosen, the value typed.
        await page.click('[data-region="catquizlab-levels-strength"] > button');
        const last = '[data-region="catquizlab-levels-strength"] li:last-child ';
        await page.select(last + 'select', 'sd');
        await type(page, last + 'input', 'x');
        assert.strictEqual((await rows('strength'))[4][2], 'levels:notanumbershort');
        await type(page, last + 'input', '2');
        assert.strictEqual(await sent('strength'), 'shift=0.5\n150\nodd=1\n10\nsd=2');
        assert.match(await attribute(page, last + 'select', 'class'), /custom-select/);
        assert.deepStrictEqual(await page.evaluate(() => window.pending), []);
    });
});

test('levels: the focus handed back to the button by somebody else goes into the new row again; Moodle 5\'s select', async() => {
    await lab.open(AREAS, async(page) => {
        await load(page, 'levels');
        await page.evaluate(() => {
            const add = document.querySelector('[data-region="catquizlab-levels-items"] > button');
            add.addEventListener('click', () => add.focus());
            add.click();
        });
        await page.waitForFunction(() => document.activeElement.tagName === 'INPUT');
        assert.match(await attribute(page, 'select', 'class'), /form-select/);
    }, '<style>:root { --bs-body-bg: #fff; }</style>');
});

test('levels and lognormal wait for a page that is still being read', async() => {
    await lab.open(AREAS + '<script type="module">for (const m of ["levels", "lognormal"]) {'
        + '(await import("local_catquizlab/" + m)).init(".");}</script>', async(page) => {
        await page.waitForSelector('[data-region="catquizlab-levels-items"] li');
        assert.deepStrictEqual(await page.evaluate(() => window.pending), []);
    }, '<script type="module" async>const l = await import("local_catquizlab/levels"); const n = await import('
        + '"local_catquizlab/lognormal"); window.early = document.readyState; if (window.early === "loading") { l.init(); n.init("."); }'
        + '</script>');
});

// --- The distribution of the discrimination -----------------------------------------------------------------------

const DENSITY = ['mu', 'sigma', 'mean'].map((r) => `<label>${r}<input data-lognormal="${r}" value=""></label>`).join('')
    + '<input type="hidden" name="lognormalsource" value="mu,sigma"><svg width="480" height="230" '
    + 'data-region="catquizlab-lognormal-svg"></svg><p data-region="catquizlab-lognormal-text"></p>';
const field = (role) => `input[data-lognormal="${role}"]`;

test('lognormal: the two typed last decide, the third follows, the drawing shows it', async() => {
    await lab.open(DENSITY, async(page) => {
        await page.$eval(field('mu'), (i) => {
            i.value = '0';
        });
        await page.$eval(field('sigma'), (i) => {
            i.value = '0,5';
        });
        await load(page, 'lognormal', ',');
        const value = (role) => page.$eval(field(role), (i) => i.value);
        const drawing = () => page.$eval('svg', (s) => [s.dataset.state, s.dataset.scale]);
        // E(a) = exp(0 + 0.5²/2)
        assert.strictEqual(await value('mean'), '1,133148');
        assert.deepStrictEqual(await drawing(), ['curve', 'linear']);
        assert.strictEqual(await attribute(page, field('mean'), 'data-computed'), '1');
        assert.ok(Math.abs(parseFloat(await attribute(page, '[data-role="mean"]', 'data-value')) - Math.exp(0.125)) < 1e-12);
        const caption = await text(page, 'catquizlab-lognormal-text');
        // The central 90 %: exp(±1.644854 · 0.5)
        assert.match(caption, /"low":"0,439364"/);
        assert.match(caption, /"high":"2,276017"/);
        // E(a) and σ: μ follows. ln 2 − 0.125
        await type(page, field('mean'), '2');
        assert.strictEqual(await value('mu'), '0,568147');
        assert.strictEqual(await page.$eval('[name="lognormalsource"]', (s) => s.value), 'sigma,mean');
        // μ and E(a): σ follows, σ² = 2(ln 2 − 0.5)
        await type(page, field('mu'), '0.5');
        await page.keyboard.press('Tab');
        assert.strictEqual(await value('mu'), '0,5', 'shown as the language writes it');
        assert.strictEqual(await value('sigma'), String(Number(Math.sqrt(2 * (Math.log(2) - 0.5)).toFixed(6))).replace('.', ','));
        // An expectation below the median has no solution: said, the computed one emptied.
        await type(page, field('mean'), '1');
        assert.deepStrictEqual([await value('sigma'), await text(page, 'catquizlab-lognormal-text'), (await drawing())[0],
            await attribute(page, field('sigma'), 'aria-invalid')], ['', 'lognormal:errorbelow', 'invalid', 'true']);
        await type(page, field('mean'), '-1');
        assert.strictEqual(await attribute(page, field('mean'), 'aria-invalid'), 'true');
        await type(page, field('mean'), '2');
        assert.strictEqual((await drawing())[0], 'curve');
        assert.deepStrictEqual(await page.evaluate(() => window.pending), []);
    });
});

test('lognormal: skewed on a logarithmic axis, narrow away from zero, no spread as one value, nonsense as nonsense', async() => {
    await lab.open(DENSITY, async(page) => {
        await load(page, 'lognormal', '.');
        assert.strictEqual(await text(page, 'catquizlab-lognormal-text'), 'lognormal:errorfinite', 'empty is not zero');
        const set = async(mu, sigma) => {
            await type(page, field('mu'), mu);
            await type(page, field('sigma'), sigma);
            return page.$eval('svg', (s) => ({state: s.dataset.state, scale: s.dataset.scale, xmin: parseFloat(s.dataset.xmin),
                ticks: Array.from(s.querySelectorAll('[data-role="tick"]')).map((t) => parseFloat(t.dataset.value))}));
        };
        const skewed = await set('0', '1.5');
        assert.deepStrictEqual([skewed.state, skewed.scale], ['curve', 'log']);
        assert.ok(skewed.ticks.includes(1) && skewed.ticks.includes(10) && skewed.ticks.includes(0.05));
        assert.match(await text(page, 'catquizlab-lognormal-text'), /lognormal:logaxisnote$/);
        const narrow = await set('0', '0.05');
        assert.deepStrictEqual([narrow.scale, narrow.xmin > 0.5], ['linear', true]);
        assert.match(await text(page, 'catquizlab-lognormal-text'), /lognormal:fromnote/);
        assert.ok(narrow.ticks.length >= 3 && narrow.ticks.every((t) => t >= narrow.xmin));
        assert.strictEqual((await set('0', '0')).state, 'constant');
        assert.strictEqual((await set('0', '-1')).state, 'invalid');
        assert.strictEqual(await attribute(page, field('sigma'), 'aria-invalid'), 'true');
        assert.strictEqual((await set('800', '1')).state, 'invalid', 'beyond every number');
        const rest = await page.evaluate(() => {
            const {solve, parse, localiseTyped, format} = window.module;
            return [solve({mu: 1}).error, solve({}).error, parse('1 5'), parse('1.000,5'), parse('1e-999'), parse('1e999'), parse('abc'),
                parse('\u00a0-.5 '), parse('2.'), localiseTyped('1,5'), localiseTyped(' x '), format(0.1234567)].map(String);
        });
        assert.deepStrictEqual(rest, ['lognormal:errortwo', 'lognormal:errortwo', 'NaN', 'NaN', 'NaN', 'NaN', 'NaN', '-0.5', '2',
            '1.5', 'x', '0.123457']);
    });
});

test('lognormal: a page without the fields is left alone; an odd order of typing falls back to μ and σ', async() => {
    await lab.open('<input data-lognormal="mu">', async(page) => {
        await load(page, 'lognormal', '.');
        assert.deepStrictEqual(await page.evaluate(() => window.pending), []);
    });
    await lab.open(DENSITY.replace('value="mu,sigma"', 'value="mean,nothing"'), async(page) => {
        await load(page, 'lognormal', '');
        assert.strictEqual(await page.$eval('[name="lognormalsource"]', (s) => s.value), 'mu,sigma');
    });
});
