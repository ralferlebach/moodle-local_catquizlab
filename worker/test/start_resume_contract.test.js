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
 * The start/resume contract with the host's activity page, and what a page that is not one is (#187).
 *
 * CLARA, 05.12.2026, run 135: nine sittings whose answer the server had stored (`submit_http_5xx` reconciled "stored",
 * the server: same engine attempt, same usage, in progress) were held as `identity_mismatch` — "the page offers none
 * to continue" — and three such holds paused the run. Two worker faults lead there, whatever the page was on CLARA
 * (not known): whether an attempt was in progress was read from the RESTART form, which the host renders only when one
 * more attempt is allowed (mod_adaptivequiz renderer.php resume_attempt(), Continue always); and an activity page that
 * came back as an HTTP error, or as anything but the activity page, was taken as the activity page.
 *
 * The pages are the host's markup (pin d4139530 / v-3.0): the resume block `data-region="resume-attempt"` with the
 * Continue form (GET, or POST resume=newquestion for an expired item) and, only where allowed, the restart form; the
 * start link `a.btn.btn-primary` to attempt.php?cmid&sesskey; Moodle's error page.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const test = require('node:test');
const assert = require('node:assert');
const http = require('http');
// Pages that fail are opened again at once here.
process.env.CATQUIZLAB_REOPEN_WAITS = '0,0';
// CATQUIZLAB_WORKER_SCRIPT: another worker (the RED run against 0.7.96).
const worker = require(process.env.CATQUIZLAB_WORKER_SCRIPT || '../run_attempt.js');
const nav = require('../navigation.js');

const RESTART = `<form method="post" action="/mod/adaptivequiz/attempt.php">
    <input type="hidden" name="cmid" value="5"><input type="hidden" name="resume" value="restart">
    <input type="hidden" name="attemptid" value="7"><input type="hidden" name="sesskey" value="abc">
    <button type="submit" class="btn btn-primary">Start a new attempt</button></form>`;
const CONTINUE = `<form method="get" action="/mod/adaptivequiz/attempt.php">
    <input type="hidden" name="cmid" value="5">
    <button type="submit" class="btn btn-primary">Continue attempt</button></form>`;
const NEWQUESTION = `<form method="post" action="/mod/adaptivequiz/attempt.php">
    <input type="hidden" name="cmid" value="5"><input type="hidden" name="resume" value="newquestion">
    <input type="hidden" name="attemptid" value="7"><input type="hidden" name="sesskey" value="abc">
    <button type="submit" class="btn btn-primary">Continue with a new question</button></form>`;
const resume = (inner, state = 'resumable') => `<div class="mod-adaptivequiz-resume-attempt" data-region="resume-attempt"
    data-state="${state}"><div class="alert alert-info">An attempt is in progress.</div><div>${inner}</div></div>`;
const START = '<a href="/mod/adaptivequiz/attempt.php?cmid=5&amp;sesskey=abc" class="btn btn-primary">Start attempt</a>';
const NOMORE = '<div class="alert alert-info text-center">No more attempts allowed</div>';
const ACTIVITY = (main) => `<html><head><title>Adaptive quiz</title></head><body id="page-mod-adaptivequiz-view">
    <form class="search"><input type="submit" value="Search"></form><div id="region-main">${main}</div></body></html>`;
const ERRORPAGE = `<html><head><title>Fehler</title></head><body id="page-mod-adaptivequiz-view" class="path-error">
    <div class="errorbox" data-rel="fatalerror"><p class="errormessage">Ungültige Kursmodul-ID</p></div></body></html>`;
// Moodle's error page as print_error renders it, with its "More information about this error" link (#187).
const ERRORCODEPAGE = (code, text) => `<html><head><title>Error</title></head><body id="page-mod-adaptivequiz-view"
    class="path-error"><div class="errorbox" data-rel="fatalerror"><p class="errormessage">${text}</p>
    <p class="errorcode"><a href="https://docs.moodle.org/405/en/error/moodle/${code}">More information about this error</a>
    </p></div></body></html>`;
const LOCKED = ERRORCODEPAGE('ex_unabletolock', 'Unable to acquire a lock for caching.').replace('moodle/ex_', 'cache/ex_');
const LOGIN = `<html><head><title>Log in</title></head><body id="page-login-index">
    <form id="login" method="post" action="/login/index.php"><input name="username"><button id="loginbtn">Log in</button>
    </form></body></html>`;
const DASHBOARD = `<html><head><title>Dashboard</title></head><body id="page-my-index">
    <a href="/course/view.php?id=2" class="btn btn-primary">Course</a></body></html>`;

/**
 * A stand-in for the host: the activity page as given, attempt.php recorded.
 *
 * @param {object} viewpage {status, html, failures, locked, attemptlocked} of view.php; failures: how often it ends with
 *     HTTP 500 first; locked, attemptlocked: how often view.php and attempt.php end as Moodle does when the lock of the
 *     course cache was not given (HTTP 404 with the code ex_unabletolock, measured on Moodle 4.5).
 * @returns {Promise<{server: object, base: string, seen: string[]}>}
 */
function hostServer(viewpage) {
    const seen = [];
    let opened = 0;
    let attempts = 0;
    const server = http.createServer((request, response) => {
        const url = new URL(request.url, 'http://localhost');
        let body = '';
        request.on('data', (chunk) => {
            body += chunk;
        });
        request.on('end', () => {
            if (url.pathname === '/mod/adaptivequiz/attempt.php') {
                const form = new URLSearchParams(request.method === 'POST' ? body : url.search);
                seen.push(`${request.method} resume=${form.get('resume') || ''}`);
                if (++attempts <= (viewpage.attemptlocked || 0)) {
                    response.writeHead(404, {'Content-Type': 'text/html; charset=utf-8'});
                    response.end(LOCKED);
                    return;
                }
                response.writeHead(200, {'Content-Type': 'text/html'});
                response.end('<html><body><div class="que"><div class="qtext">Question</div></div></body></html>');
                return;
            }
            // Any other form's submission is recorded: it must never happen.
            if (url.pathname === '/course/view.php') {
                seen.push('unexpected course form');
                response.writeHead(200, {'Content-Type': 'text/html'});
                response.end('<html><body>Unrelated action</body></html>');
                return;
            }
            if (url.pathname === '/login/index.php') {
                response.writeHead(200, {'Content-Type': 'text/html'});
                response.end(LOGIN);
                return;
            }
            if (url.pathname === '/my/') {
                response.writeHead(200, {'Content-Type': 'text/html'});
                response.end(DASHBOARD);
                return;
            }
            if (url.searchParams.get('id') !== '5') {
                // Another course module's activity page, with a Continue of its own.
                response.writeHead(200, {'Content-Type': 'text/html; charset=utf-8'});
                response.end(ACTIVITY(resume(CONTINUE)));
                return;
            }
            if (viewpage.redirect && url.searchParams.get('id') === '5') {
                response.writeHead(303, {Location: viewpage.redirect});
                response.end();
                return;
            }
            opened++;
            if (opened <= (viewpage.locked || 0)) {
                response.writeHead(404, {'Content-Type': 'text/html; charset=utf-8'});
                response.end(LOCKED);
                return;
            }
            if (opened <= (viewpage.failures || 0)) {
                response.writeHead(500, {'Content-Type': 'text/html; charset=utf-8'});
                response.end(ERRORCODEPAGE('invalidcoursemodule', 'Invalid course module ID'));
                return;
            }
            response.writeHead(viewpage.status || 200, {'Content-Type': 'text/html; charset=utf-8'});
            response.end(viewpage.html);
        });
    });
    return new Promise((resolve) => server.listen(0, '127.0.0.1', () => {
        resolve({server, base: `http://127.0.0.1:${server.address().port}`, seen});
    }));
}

let browser = null;

/**
 * The one browser of this file, or null where none can be started.
 *
 * @returns {Promise<?object>}
 */
async function browserOrNull() {
    if (browser === null) {
        try {
            browser = await require('puppeteer').launch({
                headless: true,
                executablePath: process.env.PUPPETEER_EXECUTABLE_PATH || undefined,
                args: ['--no-sandbox', '--disable-dev-shm-usage'],
            });
        } catch (error) {
            browser = false;
        }
    }
    return browser || null;
}

test.after(async() => {
    if (browser) {
        await browser.close();
    }
});

/**
 * Open the activity page as the worker does and start or continue there.
 *
 * @param {object} viewpage {status, html, redirect} of view.php.
 * @param {boolean} mayStart Whether the sitting has no engine attempt yet.
 * @returns {Promise<?{seen: string[], state: ?string, error: ?Error}>}
 */
async function play(viewpage, mayStart) {
    const b = await browserOrNull();
    if (!b) {
        return null;
    }
    const {server, base, seen} = await hostServer(viewpage);
    const page = await b.newPage();
    try {
        const recorder = new nav.Recorder(page);
        let state = null;
        let error = null;
        let asked = 0;
        try {
            const url = `${base}/mod/adaptivequiz/view.php?id=5`;
            await (worker.gotoActivity ? worker.gotoActivity(page, url, 5) : page.goto(url));
            state = await (worker.startSitting ? worker.startSitting(page, recorder, mayStart, async() => {
                asked++;
                await worker.gotoActivity(page, url, 5);
                return mayStart;
            }) : worker.startAttempt(page, recorder, mayStart));
        } catch (e) {
            error = e;
        }
        const reopenings = worker.pageReopenings ? worker.pageReopenings().splice(0) : [];
        return {seen, state, error, reopenings, asked};
    } finally {
        await page.close();
        server.close();
    }
}

/**
 * Skip where there is no browser.
 *
 * @param {object} t The test context.
 * @param {?object} result What play() gave.
 * @returns {boolean} Whether the test goes on.
 */
function ran(t, result) {
    if (!result) {
        t.skip('No browser available.');
        return false;
    }
    return true;
}

test('continue-only (no further attempt allowed): the attempt in progress is continued', async(t) => {
    const result = await play({html: ACTIVITY(resume(CONTINUE))}, false);
    if (!ran(t, result)) {
        return;
    }
    assert.strictEqual(result.error, null, String(result.error));
    assert.strictEqual(result.state, nav.STATE.QUESTION);
    assert.deepStrictEqual(result.seen, ['GET resume='], 'continued once, nothing else');
});

test('continue-only with an expired item: continued with a new question, never restarted', async(t) => {
    const result = await play({html: ACTIVITY(resume(NEWQUESTION, 'itemexpired'))}, false);
    if (!ran(t, result)) {
        return;
    }
    assert.strictEqual(result.error, null, String(result.error));
    assert.deepStrictEqual(result.seen, ['POST resume=newquestion']);
});

test('restart and continue: continued, the restart is not touched', async(t) => {
    const result = await play({html: ACTIVITY(resume(RESTART + CONTINUE))}, false);
    if (!ran(t, result)) {
        return;
    }
    assert.strictEqual(result.error, null, String(result.error));
    assert.deepStrictEqual(result.seen, ['GET resume=']);
});

test('a resume block with only a restart is said, not clicked', async(t) => {
    const result = await play({html: ACTIVITY(resume(RESTART))}, false);
    if (!ran(t, result)) {
        return;
    }
    assert.match(String(result.error && result.error.message), /only to start the attempt again/);
    assert.deepStrictEqual(result.seen, []);
});

test('start-only for a sitting that has its engine attempt: nothing started, said as such', async(t) => {
    const result = await play({html: ACTIVITY(START)}, false);
    if (!ran(t, result)) {
        return;
    }
    assert.strictEqual(result.error, null, String(result.error));
    assert.strictEqual(result.state, worker.NO_CONTINUE);
    assert.deepStrictEqual(result.seen, [], 'no second attempt');
});

test('start-only for a sitting without an engine attempt: the host\'s start link, not the search button', async(t) => {
    const result = await play({html: ACTIVITY(START)}, true);
    if (!ran(t, result)) {
        return;
    }
    assert.strictEqual(result.error, null, String(result.error));
    assert.deepStrictEqual(result.seen, ['GET resume=']);
});

test('no attempt allowed any more: nothing to continue, nothing clicked', async(t) => {
    const result = await play({html: ACTIVITY(NOMORE)}, false);
    if (!ran(t, result)) {
        return;
    }
    assert.strictEqual(result.state, worker.NO_CONTINUE);
    assert.deepStrictEqual(result.seen, []);
});

test('an activity page answered with HTTP 500 is a navigation failure, not a page without controls', async(t) => {
    const result = await play({status: 500, html: ACTIVITY(resume(CONTINUE))}, false);
    if (!ran(t, result)) {
        return;
    }
    assert.match(String(result.error && result.error.message), /\[nav:http-500\]/);
    assert.strictEqual(worker.reasonOf(result.error.message), '', 'the server classifies it, never identity');
    assert.deepStrictEqual(result.seen, []);
});

test('an activity page that fails for a moment is opened again and the attempt continued', async(t) => {
    const result = await play({failures: 2, html: ACTIVITY(resume(CONTINUE))}, false);
    if (!ran(t, result)) {
        return;
    }
    assert.strictEqual(result.error, null, String(result.error));
    assert.deepStrictEqual(result.seen, ['GET resume='], 'continued once, nothing clicked before');
    // The error stays on record with its status and how often the page was opened (#216 AK01).
    assert.deepStrictEqual(result.reopenings.map(({verdict, statuses, opened}) => ({verdict, statuses, opened})),
        [{verdict: 'reopened', statuses: [500, 500], opened: 3}]);
});

test('4xx is final: opened once, not counted as a server error that passed', async(t) => {
    for (const status of [403, 404]) {
        const result = await play({status, html: ACTIVITY(resume(CONTINUE))}, false);
        if (!ran(t, result)) {
            return;
        }
        assert.match(String(result.error && result.error.message), new RegExp(`^\\[nav:http-${status}\\]`));
        assert.doesNotMatch(result.error.message, /Opened \d+ times/);
        assert.deepStrictEqual(result.reopenings, []);
        assert.deepStrictEqual(result.seen, []);
    }
});

test('a page that could not be built for the lock of the course cache is opened again (#217)', async(t) => {
    const result = await play({locked: 2, html: ACTIVITY(START)}, true);
    if (!ran(t, result)) {
        return;
    }
    assert.strictEqual(result.error, null, String(result.error));
    assert.deepStrictEqual(result.seen, ['GET resume='], 'started once');
    assert.deepStrictEqual(result.reopenings.map(({verdict, statuses, code, opened}) => ({verdict, statuses, code, opened})),
        [{verdict: 'reopened', statuses: [404, 404], code: 'ex_unabletolock', opened: 3}]);
});

test('that lock missing for good ends in the failure it is, after a bounded number of tries', async(t) => {
    const result = await play({locked: 99, html: ACTIVITY(START)}, true);
    if (!ran(t, result)) {
        return;
    }
    assert.match(String(result.error && result.error.message), /^\[nav:http-404\].*\(ex_unabletolock\).*Opened 3 times\.$/);
    assert.deepStrictEqual(result.seen, []);
    assert.deepStrictEqual(result.reopenings.map(({verdict, code}) => ({verdict, code})),
        [{verdict: 'failed', code: 'ex_unabletolock'}]);
});

test('the page of the attempt without that lock: back to the activity page, which is asked first', async(t) => {
    const result = await play({attemptlocked: 1, html: ACTIVITY(START)}, true);
    if (!ran(t, result)) {
        return;
    }
    assert.strictEqual(result.error, null, String(result.error));
    assert.strictEqual(result.state, nav.STATE.QUESTION);
    assert.strictEqual(result.asked, 1, 'the activity page was opened anew and the server asked before the second click');
    assert.strictEqual(result.seen.length, 2);
    assert.deepStrictEqual(result.reopenings.map(({verdict, statuses, code}) => ({verdict, statuses, code})),
        [{verdict: 'reopened', statuses: [404], code: 'ex_unabletolock'}]);
});

test('an activity page that goes on failing is reported, with how often it was opened', async(t) => {
    const result = await play({failures: 9, html: ACTIVITY(resume(CONTINUE))}, false);
    if (!ran(t, result)) {
        return;
    }
    assert.match(String(result.error && result.error.message), /^\[nav:http-500\].*Opened 3 times\.$/);
    assert.deepStrictEqual(result.reopenings.map(({verdict, statuses}) => ({verdict, statuses})),
        [{verdict: 'failed', statuses: [500, 500, 500]}]);
    assert.deepStrictEqual(result.seen, []);
});

test('Moodle\'s error page with HTTP 200 is said as such, nothing clicked', async(t) => {
    const result = await play({html: ERRORPAGE}, true);
    if (!ran(t, result)) {
        return;
    }
    assert.match(String(result.error && result.error.message), /\[nav:error-page\].*Ungültige Kursmodul-ID/);
    assert.deepStrictEqual(result.seen, []);
});

test('a redirect elsewhere (session, permission) is a navigation failure, not a start', async(t) => {
    const result = await play({redirect: '/my/'}, true);
    if (!ran(t, result)) {
        return;
    }
    assert.match(String(result.error && result.error.message), /\[nav:elsewhere\]/);
    assert.deepStrictEqual(result.seen, [], 'the dashboard\'s primary button is not a start');
});

// A course module that is not there, a permission that is missing, the login page (#187 AK01/AK04): each its own tag,
// the server's code from it permanent, never a page without controls and never an identity verdict.
test('Moodle\'s error page for an invalid course module is tagged as such', async(t) => {
    const result = await play({html: ERRORCODEPAGE('invalidcoursemodule', 'Invalid course module ID')}, true);
    if (!ran(t, result)) {
        return;
    }
    assert.match(String(result.error && result.error.message), /^\[nav:invalid-cm\].*\(invalidcoursemodule\)/);
    assert.deepStrictEqual(result.seen, []);
});

test('Moodle\'s error page for a missing permission is tagged as such', async(t) => {
    const result = await play({html: ERRORCODEPAGE('nopermissions', 'Sorry, but you do not currently have permissions')},
        true);
    if (!ran(t, result)) {
        return;
    }
    assert.match(String(result.error && result.error.message), /^\[nav:no-permission\].*\(nopermissions\)/);
    assert.deepStrictEqual(result.seen, []);
});

test('an activity page answered with HTTP 403 is a permission, not a page without controls', async(t) => {
    const result = await play({status: 403, html: ERRORCODEPAGE('nopermissions', 'No')}, true);
    if (!ran(t, result)) {
        return;
    }
    assert.match(String(result.error && result.error.message), /^\[nav:http-403\]/);
    assert.deepStrictEqual(result.seen, []);
});

test('a redirect to the login page is the session, not a page elsewhere', async(t) => {
    const result = await play({redirect: '/login/index.php'}, true);
    if (!ran(t, result)) {
        return;
    }
    assert.match(String(result.error && result.error.message), /^\[nav:login\]/);
    assert.deepStrictEqual(result.seen, [], 'the login button is not a start');
});

test('the error-page tag by Moodle\'s error code', () => {
    if (!worker.errorPageTag) {
        assert.fail('no errorPageTag(): the worker does not tell error pages apart');
    }
    assert.strictEqual(worker.errorPageTag('invalidcoursemodule'), '[nav:invalid-cm]');
    assert.strictEqual(worker.errorPageTag('nopermissions'), '[nav:no-permission]');
    assert.strictEqual(worker.errorPageTag('requireloginerror'), '[nav:no-permission]');
    assert.strictEqual(worker.errorPageTag('generalexceptionmessage'), '[nav:error-page]');
    assert.strictEqual(worker.errorPageTag(''), '[nav:error-page]');
});

test('the activity page of another course module is not this sitting\'s', async(t) => {
    const result = await play({redirect: '/mod/adaptivequiz/view.php?id=6'}, true);
    if (!ran(t, result)) {
        return;
    }
    assert.match(String(result.error && result.error.message), /\[nav:elsewhere\]/);
});

// Wrong targets and generic submit controls are never clicked (#187).
test('same activity page, Continue form targets another course module: no submission', async(t) => {
    const result = await play({html: ACTIVITY(resume(CONTINUE.replace('value="5"', 'value="6"')))}, false);
    if (!ran(t, result)) {
        return;
    }
    assert.ok(result.error);
    assert.deepStrictEqual(result.seen, []);
});

test('no start form, generic submit id is not a CAT start', async(t) => {
    const result = await play({html: ACTIVITY('<form action="/course/view.php"><button id="id_submitbutton" '
        + 'type="submit">Unrelated action</button></form>')}, true);
    if (!ran(t, result)) {
        return;
    }
    assert.ok(result.error);
    assert.deepStrictEqual(result.seen, []);
});

test('re-entry: server in progress, same attempt, page without Continue — no identity verdict', async() => {
    const job = {attemptid: 11, quizcmid: 5};
    const watch = {qubaid: 34906};
    const inprogress = {found: true, state: 'inprogress', engineattemptid: 36829, qubaid: 34906, questionsattempted: 10,
        slots: 11};
    const deps = {
        askServer: async() => inprogress,
        gotoActivity: async() => ({status: 200}),
        gotoSettle: async() => undefined,
        startAttempt: async() => worker.NO_CONTINUE,
    };
    await assert.rejects(worker.reenter(null, job, watch, null, deps), (error) => {
        assert.doesNotMatch(error.message, /\[identity:/);
        assert.match(error.message, /\[nav:no-continue\]/);
        assert.strictEqual(worker.reasonOf(error.message), '');
        return true;
    });
});

test('re-entry: a usage that is not the sitting\'s stays an identity verdict', async() => {
    const job = {attemptid: 11, quizcmid: 5};
    const watch = {qubaid: 34906};
    const deps = {
        askServer: async() => ({found: false, reason: 'usage-mismatch'}),
        gotoActivity: async() => ({status: 200}),
        gotoSettle: async() => undefined,
        startAttempt: async() => nav.STATE.QUESTION,
    };
    await assert.rejects(worker.reenter(null, job, watch, null, deps), (error) => {
        assert.strictEqual(worker.reasonOf(error.message), 'identity_mismatch');
        return true;
    });
});
