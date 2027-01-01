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
 * Every download the interface offers, pressed and opened (#121).
 *
 * The reproducibility package failed with "Call to undefined function
 * send_file()" for as long as nothing pressed its button: a link that is shown
 * is not a link that works. Here each one is pressed the way a reader presses
 * it, and the file that arrives is opened and checked for what it claims to be.
 *
 * Data from cli/seed_results.php (PLOTS_EXPERIMENTID) and
 * cli/seed_failed_attempt.php (RECOVERY_RUNID); without them the test is skipped.
 */

const fs = require('fs');
const crypto = require('crypto');
const os = require('os');
const pathlib = require('path');
const {execFileSync} = require('child_process');
const {test, expect} = require('@playwright/test');
const {needs} = require('./support/needs');
const {follows} = require('./support/page');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';
const EXPERIMENT = process.env.PLOTS_EXPERIMENTID || '';
const RUN = process.env.RECOVERY_RUNID || '';

/**
 * A research data package, checked as its reader would: a ZIP that unpacks, a manifest of its schema whose every
 * table is there with its checksum and header, the codebook naming the same tables, the reproducibility file, the R
 * re-analysis and the dashboard reference (#156). Throws when any of it is missing or wrong — an empty or cut ZIP too.
 *
 * @param {Buffer} body The file.
 * @param {string} name Its name.
 * @returns {object} The manifest.
 */
function verifyPackage(body, name) {
    if (!body || body.length === 0) {
        throw new Error(name + ': empty');
    }
    const zip = pathlib.join(fs.mkdtempSync(pathlib.join(os.tmpdir(), 'package-')), name);
    fs.writeFileSync(zip, body);
    const read = (entry) => execFileSync('unzip', ['-p', zip, entry], {maxBuffer: 512 * 1024 * 1024,
        stdio: ['ignore', 'pipe', 'pipe']});
    const manifest = JSON.parse(read('manifest.json').toString('utf8'));
    expect(manifest.schema).toBe('catquizlab-research-package');
    const codebook = JSON.parse(read('codebook.json').toString('utf8'));
    expect(Object.keys(manifest.tables)).toEqual(Object.keys(codebook.tables));
    for (const [table, entry] of Object.entries(manifest.tables)) {
        const content = read(entry.file);
        expect(crypto.createHash('sha256').update(content).digest('hex'), table + ' checksum').toBe(entry.sha256);
        expect(content.toString('utf8').split('\n')[0], table + ' header').toBe(entry.columns.join(','));
    }
    expect(JSON.parse(read('reproducibility.json').toString('utf8'))).toHaveProperty('runs');
    // The R re-analysis travels with the data (#157): its entry script, its README, the dashboard's figures to compare.
    expect(read('reanalysis/run_all.R').toString('utf8')).toContain('Rscript reanalysis/run_all.R');
    expect(read('reanalysis/README.md').toString('utf8')).toContain('Reanalyse in R');
    expect(read('reference/dashboard.csv').toString('utf8').split('\n')[0])
        .toBe('tab,section,groupby,group,metric,stat,value');
    return manifest;
}

/**
 * Sign in.
 *
 * @param {object} page The page.
 */
async function signin(page) {
    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', ADMIN);
    await page.fill('#password', PASSWORD);
    await follows(page, () => page.click('#loginbtn'));
}

/**
 * Press a control and take the file it delivers.
 *
 * @param {object} page The page.
 * @param {object} control The locator to press.
 * @returns {Promise<{name: string, body: Buffer}>}
 */
async function download(page, control) {
    // Which control, said when nothing arrives (CI 09.11.2026, Moodle 5.3: a bare timeout named neither the tab,
    // nor the control, nor what the browser showed instead).
    const what = await control.evaluate((el) => [el.getAttribute('data-download') || el.tagName.toLowerCase(),
        (el.textContent || '').trim(), (el.getAttribute('href') || '').slice(0, 120)].join(' | '));
    const at = page.url();
    let file;
    try {
        [file] = await Promise.all([
            page.waitForEvent('download', {timeout: 60 * 1000}),
            control.click(),
        ]);
    } catch (e) {
        const shown = await page.evaluate(() => {
            const note = document.querySelector('[data-region="catquizlab-png-error"]');
            return (note ? 'PNG: ' + note.textContent + ' ' : '') + (document.body?.innerText || '').slice(0, 800);
        }).catch(() => '(page not readable)');
        throw new Error('No download from [' + what + '] on ' + at + ' (now ' + page.url() + '): ' + e.message
            + '\n--- page ---\n' + shown);
    }
    const path = await file.path();
    expect(path, 'the download completed').toBeTruthy();
    return {name: file.suggestedFilename(), body: fs.readFileSync(path)};
}

/**
 * The file is what its name says it is: parseable JSON, a CSV with a header and a row, a PDF, a PNG, an SVG, a ZIP.
 *
 * @param {{name: string, body: Buffer}} file The file.
 * @param {object} options minrows: CSV data rows at least (default 1).
 */
function check(file, options = {}) {
    const text = file.body.toString('utf8');
    expect(file.body.length, file.name + ' is not empty').toBeGreaterThan(0);
    expect(text, file.name + ' is not an error page').not.toMatch(/<title>\s*Error \|/);
    if (/\.json$/.test(file.name)) {
        expect(() => JSON.parse(text), file.name + ' is JSON').not.toThrow();
    } else if (/\.csv$/.test(file.name)) {
        const lines = text.split(/\r?\n/).filter((l) => l !== '');
        expect(lines.length, file.name + ' has a header and data').toBeGreaterThan(options.minrows ?? 1);
        expect(lines[0], file.name + ' starts with a header').toMatch(/^[a-z_"]/i);
    } else if (/\.pdf$/.test(file.name)) {
        expect(text.slice(0, 5)).toBe('%PDF-');
    } else if (/\.png$/.test(file.name)) {
        expect(file.body.subarray(1, 4).toString('latin1')).toBe('PNG');
    } else if (/\.svg$/.test(file.name)) {
        expect(text).toContain('<svg');
    } else if (/\.zip$/.test(file.name)) {
        expect(file.body.subarray(0, 2).toString('latin1')).toBe('PK');
    } else if (/\.txt$/.test(file.name)) {
        expect(text.trim().length).toBeGreaterThan(0);
    } else {
        throw new Error('Unexpected download: ' + file.name);
    }
}

test('every download on the results pages delivers a usable file', async({page}) => {
    needs(!EXPERIMENT, 'PLOTS_EXPERIMENTID not set; run cli/seed_results.php first.');
    await signin(page);
    const results = '/local/catquizlab/results.php?experimentid=' + EXPERIMENT;

    // The reproducibility package: a POST button in the analysis basis (#130).
    await page.goto(results + '&tab=overview', {waitUntil: 'networkidle'});
    await page.locator('[data-region="catquizlab-analysis-basis"] > summary').click();
    const pkg = await download(page, page.locator('form:has(input[name="action"][value="package"]) button[type="submit"]'));
    check(pkg);
    const content = JSON.parse(pkg.body.toString('utf8'));
    for (const key of ['generated', 'experiment', 'versions', 'runs', 'completeness']) {
        expect(content, 'the package carries ' + key).toHaveProperty(key);
    }
    expect(content.versions).toHaveProperty('local_catquizlab');

    // Every export of the export tab: each level, as CSV, JSON and metadata.
    await page.goto(results + '&tab=export', {waitUntil: 'networkidle'});
    const exports = page.locator('a[href*="action=csv"], a[href*="action=json"], a[href*="action=meta"]');
    const count = await exports.count();
    expect(count, 'the export tab offers its downloads').toBeGreaterThan(6);
    for (let i = 0; i < count; i++) {
        const link = exports.nth(i);
        const href = await link.getAttribute('href');
        // Levels that need data the seed does not have may be legitimately empty: a header is still a file.
        check(await download(page, link), {minrows: /level=(item|detection|detectionsummary|subscale|remeasurement)/.test(href) ? 0 : 1});
    }

    // Every plot's own downloads, on every tab that draws plots (#121). The first three always have plots
    // with the seeded experiment; the others draw them where the selection allows (targeted modes,
    // replications) — whatever they offer is pressed, and nothing they offer may fail.
    const always = ['overview', 'global', 'testflow'];
    for (const tab of [...always, 'subscales', 'deficits', 'robustness']) {
        await page.goto(results + '&tab=' + tab, {waitUntil: 'networkidle'});
        // The plot downloads sit in folded "Download" menus (#130): open them all.
        await page.evaluate(() => document.querySelectorAll('[data-region="catquizlab-download"]')
            .forEach((menu) => menu.setAttribute('open', '')));
        const controls = page.locator('[data-download]');
        const n = await controls.count();
        if (always.includes(tab)) {
            expect(n, tab + ' offers plot downloads').toBeGreaterThan(0);
        }
        if (n === 0) {
            continue;
        }
        // The PNG buttons work through a page script; on Moodle 5 it can run
        // after the network is idle. Clicking before it is there sent nothing.
        await page.waitForSelector('html[data-catquizlab-png="ready"]', {state: 'attached', timeout: 30 * 1000});
        for (let i = 0; i < n; i++) {
            check(await download(page, controls.nth(i)), {minrows: 0});
        }
    }

    // The experiment definition, both variants, and the comparison's metrics.
    await page.goto('/local/catquizlab/experiment.php?id=' + EXPERIMENT, {waitUntil: 'networkidle'});
    const definitions = page.locator('a[href*="action=export"]');
    expect(await definitions.count()).toBeGreaterThan(0);
    for (let i = 0; i < await definitions.count(); i++) {
        check(await download(page, definitions.nth(i)));
    }
    await page.goto('/local/catquizlab/compare.php?experimentid=' + EXPERIMENT, {waitUntil: 'networkidle'});
    // The seed stores no run metrics: the header alone is the honest file.
    check(await download(page, page.locator('a[href*="action=export"]').first()), {minrows: 0});
});

test('the research data package downloads and holds what its manifest says (#156)', async({page}) => {
    needs(!EXPERIMENT, 'PLOTS_EXPERIMENTID not set; run cli/seed_results.php first.');
    await signin(page);
    const results = '/local/catquizlab/results.php?experimentid=' + EXPERIMENT;

    // From the experiment page, one link to its package (AK6).
    await page.goto('/local/catquizlab/experiment.php?id=' + EXPERIMENT, {waitUntil: 'networkidle'});
    const link = page.locator('[data-region="catquizlab-package-link"] a');
    await expect(link).toHaveCount(1);
    await link.click();
    await page.waitForLoadState('networkidle');
    expect(page.url()).toContain('tab=export');
    await expect(page.locator('#catquizlab-research-package')).toBeVisible();
    // The size before the download: a row per table (twenty-two since the sittings measured again, #215) and the total.
    const forecast = page.locator('[data-region="catquizlab-package-forecast"]');
    await expect(forecast.locator('tbody tr')).toHaveCount(23);

    // Downloaded by its button (POST, session key), unpacked with the system's unzip, every table checked against
    // the manifest: header, checksum.
    const file = await download(page, page.locator('form:has(input[name="action"][value="researchpackage"]) '
        + 'button[type="submit"]'));
    check(file);
    expect(file.name).toMatch(/^catquizlab-research-\d+-\d{8}-\d{6}\.zip$/);
    const manifest = verifyPackage(file.body, file.name);
    expect(String(manifest.experimentid)).toBe(String(EXPERIMENT));
    expect(manifest.tables.attempts.rows, 'the seeded sittings are in it').toBeGreaterThan(0);
    expect(manifest.tables.steps.rows).toBeGreaterThan(0);

    // In the background (#169): queued, being built or — cron runs every 20 s — already ready when the page comes
    // back. The page says which in data-state; the test takes whichever it finds, drives it to ready and checks the
    // file like the direct one. Then the other order, forced: built before the page is drawn, ready at once.
    const entries = () => page.locator('[data-region="catquizlab-package-files"] li')
        .evaluateAll((els) => els.map((e) => ({state: e.dataset.state, file: e.dataset.file || ''})));
    const adhoc = [pathlib.resolve(__dirname, '../../../../admin/cli/adhoc_task.php'),
        pathlib.resolve(__dirname, '../../../../../admin/cli/adhoc_task.php')].find((f) => fs.existsSync(f));
    expect(adhoc, 'admin/cli/adhoc_task.php found').toBeTruthy();
    const build = () => execFileSync('php', [adhoc, '--execute',
        '--classname=\\local_catquizlab\\task\\build_research_package'], {encoding: 'utf8'});
    /**
     * The one package new since `before`, as the page shows it after it was queued: its state, and its file once ready.
     *
     * @param {Set<string>} before Files ready before.
     * @returns {Promise<object>} {state, file}.
     */
    const fresh = async(before) => {
        const all = await entries();
        expect(all.filter((e) => e.state === 'failed'), 'no failed build').toEqual([]);
        const added = all.filter((e) => e.state !== 'ready' || !before.has(e.file));
        expect(added.length, 'exactly one new package: ' + JSON.stringify(all)).toBe(1);
        expect(['queued', 'building', 'ready']).toContain(added[0].state);
        return added[0];
    };
    /**
     * Downloads a ready package by its link on the page and checks it like the direct one.
     *
     * @param {string} name Its file name.
     */
    const fetchPackage = async(name) => {
        const href = await page.locator(`[data-region="catquizlab-package-files"] li[data-file="${name}"] a`)
            .getAttribute('href');
        const response = await page.request.get(href);
        expect(response.status()).toBe(200);
        expect(response.headers()['content-disposition'] || '').toContain('attachment');
        const body = await response.body();
        const m = verifyPackage(body, name);
        expect(String(m.experimentid)).toBe(String(EXPERIMENT));
        return body;
    };

    // First: as a person does it — the button, then whatever the page says.
    let before = new Set((await entries()).filter((e) => e.state === 'ready').map((e) => e.file));
    await page.locator('form:has(input[name="action"][value="researchpackagelater"]) button[type="submit"]').click();
    await page.waitForLoadState('networkidle');
    await expect(page.locator('.alert-success')).toContainText(/background|Hintergrund/);
    let seen = await fresh(before);
    const firstseen = seen.state;
    // Driven to ready: the task run now (cron may be running it already; then it is waited for), the page read again.
    for (let i = 0; i < 10 && seen.state !== 'ready'; i++) {
        build();
        await page.reload({waitUntil: 'networkidle'});
        seen = await fresh(before);
    }
    expect(seen.state, 'ready after ' + firstseen).toBe('ready');
    const body = await fetchPackage(seen.file);
    // eslint-disable-next-line no-console
    console.log(`research package in the background: first seen ${firstseen}, then ready (${seen.file})`);

    // Second, forced: queued by the same POST, built, and only then the page — ready at once, nothing pending.
    before = new Set((await entries()).filter((e) => e.state === 'ready').map((e) => e.file));
    const sesskey = await page.evaluate(() => window.M.cfg.sesskey);
    const queued = await page.request.post('/local/catquizlab/results.php', {
        form: {experimentid: EXPERIMENT, tab: 'export', action: 'researchpackagelater', sesskey: sesskey}});
    expect(queued.status()).toBe(200);
    build();
    await page.goto(results + '&tab=export', {waitUntil: 'networkidle'});
    const immediate = await fresh(before);
    expect(immediate.state, 'built before the page: ready at once').toBe('ready');
    await fetchPackage(immediate.file);

    // Not counted as a package (#169 AK3): an empty file, a cut one, a file that is not there.
    expect(() => verifyPackage(Buffer.alloc(0), 'empty.zip')).toThrow();
    expect(() => verifyPackage(body.subarray(0, Math.floor(body.length / 2)), 'cut.zip')).toThrow();
    const href = await page.locator(`[data-region="catquizlab-package-files"] li[data-file="${immediate.file}"] a`)
        .getAttribute('href');
    const missing = await page.request.get(href.replace(immediate.file, 'catquizlab-research-' + EXPERIMENT
        + '-19700101-000000.zip'));
    expect(missing.headers()['content-disposition'] || '', 'no file for a package that is not there')
        .not.toContain('attachment');
});

test('the logs and a run\'s debug artefacts download', async({page}) => {
    needs(!RUN, 'RECOVERY_RUNID not set; run cli/seed_failed_attempt.php first.');
    await signin(page);

    await page.goto('/local/catquizlab/logs.php?hours=0', {waitUntil: 'networkidle'});
    for (const name of ['download', 'downloadjson']) {
        check(await download(page, page.locator('form:has(input[name="' + name + '"]) button[type="submit"]')));
    }

    // The debug export of the progress page: pressed where debug recording shows it, asked for directly otherwise.
    await page.goto('/local/catquizlab/runs.php', {waitUntil: 'networkidle'});
    const debugbutton = page.locator('form:has(input[name="action"][value="exportdebug"]) button[type="submit"]');
    if (await debugbutton.count() > 0) {
        check(await download(page, debugbutton.first()));
    }
    const sesskey = await page.evaluate(() => window.M.cfg.sesskey);
    const debug = await page.request.post('/local/catquizlab/operations.php', {form: {action: 'exportdebug', sesskey: sesskey}});
    expect(debug.status()).toBe(200);
    expect(debug.headers()['content-disposition']).toMatch(/attachment; filename="catquizlab-debug-.*\.json"/);
    expect(JSON.parse((await debug.body()).toString('utf8'))).toHaveProperty('generated');

    // The run's ZIP and, where a sitting failed, the ZIP of the failed ones.
    await page.goto('/local/catquizlab/runs.php?runid=' + RUN, {waitUntil: 'networkidle'});
    // They stand in the run's folded "More" menu.
    const zips = page.locator('form:has(input[name="action"][value="artefactzip"]) button[type="submit"]');
    await page.evaluate(() => document.querySelectorAll('[data-region="catquizlab-actions"] details')
        .forEach((menu) => menu.setAttribute('open', '')));
    await expect(zips.first()).toBeVisible();
    const n = await zips.count();
    expect(n, 'the run offers its debug ZIPs').toBeGreaterThan(1);
    for (let i = 0; i < n; i++) {
        check(await download(page, zips.nth(i)));
    }

    // The run's stored export files (#121): written in the background on request, then listed and downloadable.
    await Promise.all([
        page.waitForNavigation({waitUntil: 'networkidle'}),
        page.locator('form:has(input[name="action"][value="queueexport"]) button[type="submit"]').click(),
    ]);
    // What cron does next, done now: the queued task, run where Moodle keeps its command-line scripts.
    const {execFileSync} = require('child_process');
    const path = require('path');
    const adhoc = [path.resolve(__dirname, '../../../../admin/cli/adhoc_task.php'),
        path.resolve(__dirname, '../../../../../admin/cli/adhoc_task.php')].find((f) => fs.existsSync(f));
    expect(adhoc, 'admin/cli/adhoc_task.php found').toBeTruthy();
    execFileSync('php', [adhoc, '--execute', '--classname=\\local_catquizlab\\task\\export_run'], {encoding: 'utf8'});
    await page.goto('/local/catquizlab/runs.php?runid=' + RUN, {waitUntil: 'networkidle'});
    // The answer matrix and, since 0.7.90, the run's progress beside it (#180 AK05), each as CSV and JSON.
    const stored = page.locator('[data-region="catquizlab-runexport-files"] a');
    await expect(stored).toHaveCount(4);
    const names = [];
    for (let i = 0; i < 4; i++) {
        const file = await download(page, stored.nth(i));
        check(file, {minrows: 0});
        names.push(file.name);
    }
    expect(names.filter((name) => /progress\.(csv|json)$/.test(name)), 'the progress, as CSV and JSON').toHaveLength(2);
});

test('downloads refuse cleanly: no session key, an unknown experiment, a user without rights', async({page, browser}) => {
    needs(!EXPERIMENT, 'PLOTS_EXPERIMENTID not set; run cli/seed_results.php first.');
    await signin(page);
    await page.goto('/local/catquizlab/results.php?experimentid=' + EXPERIMENT + '&tab=export', {waitUntil: 'networkidle'});
    const sesskey = await page.evaluate(() => window.M.cfg.sesskey);

    /**
     * A response that is a page explaining a refusal, not a file and not a blank page.
     *
     * @param {object} response The response.
     * @param {RegExp} message What the page says.
     */
    async function refused(response, message) {
        expect(response.headers()['content-disposition'] || '', 'no file').not.toContain('attachment');
        const body = await response.text();
        expect(body.length, 'not a blank page').toBeGreaterThan(500);
        expect(body).toMatch(message);
    }

    // No session key: the package is not sent.
    await refused(await page.request.post('/local/catquizlab/results.php', {
        form: {experimentid: EXPERIMENT, action: 'package'},
    }), /sesskey|session/i);

    // An experiment that does not exist: said in words.
    await refused(await page.request.post('/local/catquizlab/results.php', {
        form: {experimentid: '987654', action: 'package', sesskey: sesskey},
    }), /no experiment with the id 987654|kein Experiment mit der ID 987654/);

    // The research data package (#156): not by GET, not without the session key.
    await refused(await page.request.get('/local/catquizlab/results.php?experimentid=' + EXPERIMENT
        + '&tab=export&action=researchpackage&sesskey=' + sesskey), /invalid request|Ungültige Anfrage|invalidrequest/i);
    await refused(await page.request.post('/local/catquizlab/results.php', {
        form: {experimentid: EXPERIMENT, action: 'researchpackage'},
    }), /sesskey|session/i);

    // An unknown export level is refused in words, not answered with another level's file (#121).
    await refused(await page.request.get('/local/catquizlab/results.php?experimentid=' + EXPERIMENT
        + '&tab=export&level=nonsense&action=csv'), /Unknown export level|Unbekannte Exportebene/);

    // A colleague with an account and no rights: refused, no file.
    needs(!process.env.PLAIN_USER, 'PLAIN_USER not set; run cli/seed_plain_user.php first.');
    const context = await browser.newContext();
    const plain = await context.newPage();
    await plain.goto('/login/index.php', {waitUntil: 'networkidle'});
    await plain.fill('#username', process.env.PLAIN_USER);
    await plain.fill('#password', process.env.PLAIN_PASSWORD);
    await follows(plain, () => plain.click('#loginbtn'));
    const plainkey = await plain.evaluate(() => window.M.cfg.sesskey);
    for (const url of [
        '/local/catquizlab/results.php?experimentid=' + EXPERIMENT + '&tab=export&level=attempt&action=csv',
        '/local/catquizlab/experiment.php?id=' + EXPERIMENT + '&action=export',
        '/local/catquizlab/compare.php?experimentid=' + EXPERIMENT + '&action=export',
        // The logs (#132): the page, the live tail — refused like every other way in.
        '/local/catquizlab/logs.php?hours=24',
        '/local/catquizlab/logs.php?tail=1&after=0',
    ]) {
        await refused(await plain.request.get(url), /Access denied|Zugriff verweigert|permission|Berechtigung|not allowed/i);
    }
    for (const action of ['package', 'researchpackage', 'researchpackagelater']) {
        await refused(await plain.request.post('/local/catquizlab/results.php', {
            form: {experimentid: EXPERIMENT, action: action, sesskey: plainkey},
        }), /Access denied|Zugriff verweigert|permission|Berechtigung|not allowed/i);
    }
    // The log downloads, text and JSON, with a valid session key of their own.
    for (const kind of ['download', 'downloadjson']) {
        await refused(await plain.request.post('/local/catquizlab/logs.php', {
            form: {hours: '24', [kind]: '1', sesskey: plainkey},
        }), /Access denied|Zugriff verweigert|permission|Berechtigung|not allowed/i);
    }
    await context.close();
});

test('a large export arrives whole', async({page}) => {
    needs(!process.env.LARGE_EXPERIMENTID, 'LARGE_EXPERIMENTID not set; run cli/seed_results.php --persons=2000 --label=LARGE.');
    await signin(page);
    const base = '/local/catquizlab/results.php?experimentid=' + process.env.LARGE_EXPERIMENTID + '&tab=export';

    // 4000 sittings, one row each.
    const attempts = await page.request.get(base + '&level=attempt&action=csv', {timeout: 5 * 60 * 1000});
    expect(attempts.status()).toBe(200);
    const rows = (await attempts.text()).split(/\r?\n/).filter((l) => l !== '');
    expect(rows.length).toBe(4001);

    // Six steps each: 24 000 rows, parseable as JSON, and the metadata count the same.
    const steps = await page.request.get(base + '&level=step&action=json', {timeout: 5 * 60 * 1000});
    expect(steps.status()).toBe(200);
    const content = JSON.parse(await steps.text());
    expect(content.rows.length).toBe(24000);
    const meta = JSON.parse(await (await page.request.get(base + '&level=step&action=meta')).text());
    expect(JSON.stringify(meta)).toContain('24000');
});
