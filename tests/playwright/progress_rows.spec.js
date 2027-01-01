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
 * The run rows 120–125 of CLARA, signed in, through polls and a reload (R2, #181 DoD03, #180 AK05): a run with one
 * sitting on hold waits for a decision, one with a sitting failed for good has nothing left to play, a CLASSIC run past
 * 1000 answers per sitting counts its questions of the whole form, a complete run is finished, a stopped one says what
 * the stop closed, one being aggregated says so. The same after two polls and after a reload; the bars carry their
 * values for assistive technology; a terminal run's end does not move.
 *
 * Data from cli/seed_progress.php --state=rows (ROWS_EXPERIMENTID, ROWS_RUNS).
 */

const {test, expect} = require('@playwright/test');
const {needs} = require('./support/needs');
const {execFileSync} = require('child_process');
const path = require('path');
const {follows} = require('./support/page');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';

const login = async(page) => {
    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', ADMIN);
    await page.fill('#password', PASSWORD);
    await follows(page, () => page.click('#loginbtn'));
};

/**
 * The seeded experiment and its runs by kind.
 *
 * @returns {{experiment: string, runs: Object<string, string>}}
 */
const seeded = () => {
    let out = '';
    try {
        out = execFileSync('php', [path.resolve(__dirname, '../../cli/seed_progress.php'), '--state=rows'], {encoding: 'utf8'});
    } catch (e) {
        return {experiment: '', runs: {}};
    }
    const experiment = (out.match(/^ROWS_EXPERIMENTID=(\d+)/m) || [])[1] || '';
    const runs = {};
    for (const pair of ((out.match(/^ROWS_RUNS=(.*)$/m) || [])[1] || '').split(',')) {
        const [id, kind] = pair.split(':');
        if (id && kind) {
            runs[kind] = id;
        }
    }
    return {experiment, runs};
};

/**
 * What a row says that must not change between polls and reloads: per run its card and the stable parts of its line in
 * its level.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {Object<string, string>} runs Kind => run id.
 * @returns {Promise<Object<string, Object>>}
 */
const read = async(page, runs) => {
    const out = {};
    const rows = page.locator('[data-region="catquizlab-run-times"] [data-region$="-level"]');
    const count = await rows.count();
    const lines = [];
    for (let i = 0; i < count; i++) {
        lines.push((await rows.nth(i).innerText()).replace(/\s+/g, ' '));
    }
    for (const [kind, id] of Object.entries(runs)) {
        const card = page.locator(`[data-region="catquizlab-run-${id}-card"]`);
        const line = lines.find((l) => l.includes('#' + id + ' ')) || '';
        out[kind] = {
            card: (await card.count()) ? (await card.innerText()).replace(/\s+/g, ' ') : '',
            sittings: (line.match(/(\d+) \/ (\d+) sittings/) || [''])[0],
            questions: (line.match(/Questions: [^—]*/) || [''])[0].trim(),
            finished: (line.match(/Finished \S+ \S+/) || [''])[0],
            line,
        };
    }
    return out;
};

test('the run rows 120–125: held, failed, past 1000, complete, stopped, aggregating — the same after polls and a reload',
    async({page}) => {
        const {experiment, runs} = seeded();
        needs(!experiment, 'No seeded rows: allow php here (cli/seed_progress.php --state=rows).');
        await login(page);
        await page.goto('/local/catquizlab/runs.php?experimentid=' + experiment, {waitUntil: 'networkidle'});

        const first = await read(page, runs);
        // 120: one on hold — a decision is what it waits for; no end, no forecast.
        expect(first.held.card).toContain('Waiting for a decision');
        expect(first.held.card).toContain('1 on hold, resumable after a decision');
        expect(first.held.sittings).toBe('49 / 50 sittings');
        expect(first.held.line).toContain('1 on hold');
        expect(first.held.line).toContain('no end and no forecast until somebody decides');
        // 121: one failed for good — nothing left to play, and that sitting has no result.
        expect(first.failed.card).toContain('Nothing left to play');
        expect(first.failed.card).toContain('1 gave up after repeated failures');
        expect(first.failed.line).toContain('1 failed for good');
        expect(first.failed.line).not.toContain('on hold');
        // 122: CLASSIC, ten sittings past 1000 answers each: the questions of the whole form, counted exactly.
        expect(first.classic.questions).toContain('11550 of 125000');
        expect(first.classic.line).toContain('Total known: every sitting presents the whole pool');
        // 123: complete, finished.
        expect(first.complete.sittings).toBe('50 / 50 sittings');
        expect(first.complete.finished).toMatch(/^Finished /);
        // 124: stopped — what the stop closed, said as cancelled, not failed.
        expect(first.stopped.card).toContain('Cancelled');
        expect(first.stopped.card).toContain('30 were cancelled when the experiment or the run was stopped');
        expect(first.stopped.line).toContain('Stopped');
        // 125: aggregating.
        expect(first.aggregating.card).toContain('Aggregating results');

        // The bars carry their values for assistive technology.
        for (const region of ['catquizlab-progress-bar', 'catquizlab-questions-bar']) {
            const bar = page.locator(`[data-region="${region}"]`);
            if (await bar.count()) {
                await expect(bar).toHaveAttribute('role', 'progressbar');
                await expect(bar).toHaveAttribute('aria-valuenow', /^\d+$/);
                await expect(bar).toHaveAttribute('aria-valuetext', /\S/);
            }
        }

        // The workers' states as the capacity line says them (#184 AK05): each live worker in one state, the overlaps
        // named as overlaps — on the page and after the polls alike.
        const states = page.locator('[data-region="catquizlab-progress-workerstates"]');
        const said = async() => (await states.innerText()).replace(/\s+/g, ' ');
        for (const part of ['playing', 'ready', 'waiting for their start', 'draining', 'without a heartbeat',
            'Of the playing', 'begun before their planned start', 'held by no live worker']) {
            expect(await said(), part).toContain(part);
        }

        // Two polls later (every 2 s) and after a reload: every row says the same; a terminal end does not move.
        await page.waitForTimeout(6000);
        expect(await said(), 'the overlaps after two polls').toContain('Of the playing');
        const polled = await read(page, runs);
        await page.reload({waitUntil: 'networkidle'});
        const reloaded = await read(page, runs);
        for (const kind of Object.keys(runs)) {
            for (const field of ['card', 'sittings', 'questions', 'finished']) {
                if (kind === 'classic' && field === 'card') {
                    // Its card names the experiment holding the line, which other tests on the site may change.
                    continue;
                }
                expect(polled[kind][field], `${kind} ${field} after two polls`).toBe(first[kind][field]);
                expect(reloaded[kind][field], `${kind} ${field} after a reload`).toBe(first[kind][field]);
            }
        }
    });
