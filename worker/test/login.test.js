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
 * Login against a page that behaves like Moodle's: a transient "Invalid login"
 * is retried once with a fresh page; a lasting one is reported; the fields are
 * set exactly, never appended to a value the page put there.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const test = require('node:test');
const assert = require('node:assert');
const http = require('http');
const worker = require('../run_attempt.js');
const nav = require('../navigation.js');

/**
 * A login page: refuses the first `refusals` submissions, then accepts the right credentials.
 *
 * The username field comes pre-filled after a refusal, as Moodle's does.
 *
 * @param {number} refusals How many submissions to refuse regardless.
 * @param {number} toggleAfterMs With a value: the page behaves like Moodle's with its password toggle — this long
 *     after the load event (its template arriving late) the password field is replaced by a copy of its HTML.
 * @returns {Promise<{server: object, base: string, seen: string[]}>}
 */
function loginServer(refusals, toggleAfterMs = 0) {
    const seen = [];
    let refused = 0;
    const page = (prefill, error) => `<html><head><title>Log in</title></head><body>
        ${error ? '<div id="loginerrormessage" class="alert alert-danger">Invalid login, please try again</div>' : ''}
        <form method="post" action="/login/index.php">
        <input id="username" name="username" value="${prefill}"><input id="password" name="password" type="password">
        <button id="loginbtn" type="submit">Log in</button></form>
        ${toggleAfterMs ? `<script>
        // require(['core/togglesensitive'], …): what Moodle's template does, late.
        window.addEventListener('load', () => setTimeout(() => {
            const input = document.getElementById('password');
            input.outerHTML = '<div class="toggle-sensitive-wrapper input-group">' + input.outerHTML
                + '<button class="toggle-sensitive-btn" type="button">o</button></div>';
            fetch('/toggled');
        }, ${toggleAfterMs}));
        </script>` : ''}</body></html>`;
    const server = http.createServer((request, response) => {
        const url = new URL(request.url, 'http://localhost');
        if (request.method === 'POST') {
            let body = '';
            request.on('data', (chunk) => {
                body += chunk;
            });
            request.on('end', () => {
                const form = new URLSearchParams(body);
                seen.push(form.get('username') + '|' + form.get('password'));
                const right = form.get('username') === 'catlab_u' && form.get('password') === JOB.password;
                if (refused < refusals || !right) {
                    refused++;
                    response.writeHead(303, {Location: '/login/index.php?loginredirect=1&u=' + form.get('username')});
                } else {
                    response.writeHead(303, {Location: '/my/'});
                }
                response.end();
            });
            return;
        }
        if (url.pathname === '/toggled') {
            seen.push('toggled');
            response.end('');
            return;
        }
        response.writeHead(200, {'Content-Type': 'text/html'});
        if (url.pathname === '/my/') {
            response.end('<html><body>Dashboard</body></html>');
            return;
        }
        const failed = url.searchParams.has('loginredirect');
        response.end(page(failed ? url.searchParams.get('u') : '', failed));
    });
    return new Promise((resolve) => server.listen(0, '127.0.0.1', () => {
        resolve({server, base: `http://127.0.0.1:${server.address().port}`, seen});
    }));
}

/**
 * A browser, or null where none can be started.
 *
 * @returns {Promise<?object>}
 */
async function browserOrNull() {
    try {
        return await require('puppeteer').launch({
            headless: true,
            executablePath: process.env.PUPPETEER_EXECUTABLE_PATH || undefined,
            args: ['--no-sandbox', '--disable-dev-shm-usage'],
        });
    } catch (error) {
        return null;
    }
}

// What a claim hands out: the account and its password for this execution (never derived from the id).
const JOB = {userid: 86, username: 'catlab_u', password: 'of-this-execution'};

test('a claim without a password signs nobody in', async() => {
    await assert.rejects(worker.login({}, {userid: 86, username: 'catlab_u', password: ''}, null, 'http://127.0.0.1'),
        /no password/);
});

test('a transient "Invalid login" is retried once, with the fields set exactly', async(t) => {
    const browser = await browserOrNull();
    if (!browser) {
        t.skip('No browser available.');
        return;
    }
    const {server, base, seen} = await loginServer(1);
    try {
        const page = await browser.newPage();
        const recorder = new nav.Recorder(page);
        await worker.login(page, JOB, recorder, base);
        assert.ok(page.url().endsWith('/my/'), page.url());
        // Both submissions carried exactly the credentials, the second one not
        // appended to the username the failed page put back into the field.
        assert.deepStrictEqual(seen, ['catlab_u|of-this-execution', 'catlab_u|of-this-execution']);
        assert.ok(recorder.events.some((e) => e.type === 'login-retried'));
    } finally {
        server.close();
        await browser.close();
    }
});

test('a lasting refusal is reported after the second try', async(t) => {
    const browser = await browserOrNull();
    if (!browser) {
        t.skip('No browser available.');
        return;
    }
    const {server, base, seen} = await loginServer(99);
    try {
        const page = await browser.newPage();
        await assert.rejects(worker.login(page, JOB, null, base), /Login as catlab_u failed: Invalid login/);
        assert.strictEqual(seen.length, 2, 'two tries, not more');
    } finally {
        server.close();
        await browser.close();
    }
});

test('the form is filled only after the password toggle has replaced the field (CI 521b961)', async(t) => {
    const browser = await browserOrNull();
    if (!browser) {
        t.skip('No browser available.');
        return;
    }
    // 1.5 s after load: past "networkidle2" (500 ms without traffic), before a slow server's template would be.
    const {server, base, seen} = await loginServer(0, 1500);
    try {
        const page = await browser.newPage();
        const recorder = new nav.Recorder(page);
        await worker.login(page, JOB, recorder, base);
        assert.ok(page.url().endsWith('/my/'), page.url());
        // The form was filled after the toggle had replaced the field, and sent once, with the password. Without
        // the wait the login is sent before the toggle (the window in which the field can be replaced under it).
        assert.deepStrictEqual(seen, ['toggled', 'catlab_u|of-this-execution'], 'filled after the toggle, one try');
        assert.ok(!recorder.events.some((e) => e.type === 'login-form'), 'the toggle was waited for');
    } finally {
        server.close();
        await browser.close();
    }
});

test('a toggle that never appears is noted and the login goes on', async(t) => {
    const browser = await browserOrNull();
    if (!browser) {
        t.skip('No browser available.');
        return;
    }
    const {server, base} = await loginServer(0);
    try {
        const page = await browser.newPage();
        await page.goto(`${base}/login/index.php`);
        // The page names the module but never renders the toggle.
        await page.evaluate(() => document.body.insertAdjacentHTML('beforeend', '<i>core/togglesensitive</i>'));
        assert.strictEqual(await worker.loginFormReady(page, 300), 'toggle missing');
        await page.goto(`${base}/login/index.php`);
        assert.strictEqual(await worker.loginFormReady(page, 300), 'no toggle');
    } finally {
        server.close();
        await browser.close();
    }
});

test('nothing is entered on a page of another site', async(t) => {
    const puppeteer = require('puppeteer');
    const entered = [];
    const foreign = http.createServer((request, response) => {
        let body = '';
        request.on('data', (part) => {
            body += part;
        });
        request.on('end', () => {
            entered.push(body);
            response.end('<form method="post"><input id="username" name="username"><input id="password" name="password">'
                + '<button id="loginbtn" type="submit">Log in</button></form>');
        });
    });
    await new Promise((resolve) => foreign.listen(0, '127.0.0.1', resolve));
    const away = `http://127.0.0.1:${foreign.address().port}/login/index.php`;
    const site = http.createServer((request, response) => {
        response.writeHead(302, {Location: away});
        response.end();
    });
    await new Promise((resolve) => site.listen(0, '127.0.0.1', resolve));
    const base = `http://127.0.0.1:${site.address().port}`;
    const browser = await puppeteer.launch({headless: true, args: worker.chromeArgs()});
    t.after(async() => {
        await browser.close();
        foreign.closeAllConnections();
        foreign.close();
        site.closeAllConnections();
        site.close();
    });
    const page = await browser.newPage();
    await assert.rejects(
        worker.login(page, {userid: 7, username: 'catlab_7', password: 'only-for-this-site'}, null, base),
        /\[nav:(foreign|elsewhere)\]/
    );
    assert.deepStrictEqual(entered.filter((body) => body !== ''), []);
});

test('the origin is compared whole, not by its beginning', () => {
    assert.doesNotThrow(() => worker.requireOrigin('https://moodle.example/login/index.php', 'https://moodle.example/moodle'));
    for (const url of ['http://moodle.example/', 'https://moodle.example:8443/', 'https://moodle.example.evil.example/']) {
        assert.throws(() => worker.requireOrigin(url, 'https://moodle.example/moodle'), /nothing was entered/);
    }
});

