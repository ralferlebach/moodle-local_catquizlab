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
 * What the worker process does when something goes wrong, and what it says then (#205): the real process and a real browser
 * against the stand-in for Moodle (testlib/fake_moodle.js).
 *
 * Each time: how the process ends, what the server was told, and what is left on the disk for whoever looks later.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const {test} = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const os = require('os');
const path = require('path');
const {spawn} = require('child_process');
const fake = require('../testlib/fake_moodle.js');

const SCRIPT = path.join(__dirname, '..', 'run_attempt.js');

/**
 * Run the worker process to its end.
 *
 * @param {string[]} args Its arguments.
 * @param {object} env More for its environment; undefined takes something out.
 * @returns {Promise<{code: number, out: string}>}
 */
const run = (args, env = {}) => new Promise((resolve, reject) => {
    const whole = {...process.env, CATQUIZLAB_MAX_IDLE: '0', ...env};
    Object.keys(whole).filter((k) => whole[k] === undefined).forEach((k) => delete whole[k]);
    const child = spawn(process.execPath, [SCRIPT, ...args], {env: whole, cwd: path.dirname(SCRIPT)});
    let out = '';
    child.stdout.on('data', (d) => {
        out += d;
    });
    child.stderr.on('data', (d) => {
        out += d;
    });
    const timer = setTimeout(() => {
        child.kill('SIGKILL');
        reject(new Error('the worker did not end:\n' + out.slice(-3000)));
    }, 120000);
    child.on('exit', (code) => {
        clearTimeout(timer);
        resolve({code, out});
    });
});

/**
 * One worker against a stand-in, with a folder for what it leaves behind.
 *
 * @param {object} options For the stand-in.
 * @param {{env: object, args: string[]}} more For the worker.
 * @returns {Promise<object>} code, out, state, report (the last one), kept (path below the folder to content).
 */
const play = async(options, {env = {}, args = []} = {}) => {
    const moodle = await fake.start({length: 3, ...options});
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'cql-trouble-'));
    try {
        const done = await run([`--base-url=${moodle.url}`, '--worker-id=w', '--max-jobs=1', '--token=t', `--artefact-dir=${dir}`,
            ...args], env);
        const kept = Object.fromEntries(fs.readdirSync(dir, {recursive: true}).filter((f) => fs.statSync(path.join(dir, f)).isFile())
            .map((f) => [f, fs.readFileSync(path.join(dir, f), 'utf8')]));
        return {...done, state: moodle.state, report: moodle.state.reports[moodle.state.reports.length - 1] || {}, kept};
    } finally {
        await moodle.close();
        fs.rmSync(dir, {recursive: true, force: true});
    }
};

const PLACE = 'experiment-1/run-1/attempt-77/execution-1/';
const error = (text, code) => fake.PAGE('Error', '<div id="region-main"><div class="errorbox"><p class="errormessage">' + text
    + '</p><p>Error code: ' + code + '</p></div><div class="notifytiny">Debug info: SELECT 1 for jane@example.org key '
    + 'abcdefabcdefabcdefabcdefabcdefab</div></div>');

test('its own test: every line ok with everything there, and without Moodle; a runtime somewhere else is refused', async() => {
    const good = await run(['--self-test'], {CATQUIZLAB_RUNTIME: path.resolve(__dirname, '../node_modules')});
    assert.strictEqual(good.code, 0, good.out);
    assert.match(good.out, /ok {3}puppeteer resolves inside the runtime/);
    assert.match(good.out, /ok {3}browser starts \(Chrome/);
    assert.match(good.out, /sandbox=off[\s\S]*sandbox available=(yes|no)/);
    assert.match(good.out, /no Moodle instance was contacted/);
    assert.doesNotMatch(good.out, /FAIL/);
    const elsewhere = fs.mkdtempSync(path.join(os.tmpdir(), 'cql-empty-'));
    const bad = await run(['--self-test', '--no-browser'], {CATQUIZLAB_RUNTIME: elsewhere, HOME: '/etc/hostname/home'});
    fs.rmSync(elsewhere, {recursive: true});
    assert.strictEqual(bad.code, 1);
    assert.match(bad.out, /FAIL home is writable/);
    assert.match(bad.out, /FAIL puppeteer loads/);
    assert.match(bad.out, /Self test failed: /);
});

test('without an address or a key it does not begin', async() => {
    const done = await run(['--base-url=http://127.0.0.1:9'], {CATQUIZLAB_WORKER_TOKEN: undefined});
    assert.deepStrictEqual([done.code, /Missing required --base-url and\/or --token/.test(done.out)], [2, true]);
});

test('no server: ended as failed, the slot not given back in silence', async() => {
    const done = await run(['--base-url=http://127.0.0.1:9', '--token=t', '--worker-id=w']);
    assert.strictEqual(done.code, 1);
    assert.match(done.out, /could not release its slot/);
    assert.doesNotMatch(done.out, /token=t|wstoken/);
});

test('a refusal of Moodle itself ends the worker, and it gives its slot back', async() => {
    const done = await play({answers: {'local_catquizlab_job_claim': () => ({exception: 'x', message: 'Access control exception'})}});
    assert.strictEqual(done.code, 1);
    assert.match(done.out, /local_catquizlab_job_claim: Access control exception/);
    assert.match(done.out, /released its slot after a fatal error/);
    assert.strictEqual(done.state.reports.length, 0);
});

test('a browser that does not start: the claimed sitting goes back at once, nothing of it played', async() => {
    const done = await play({}, {env: {PUPPETEER_EXECUTABLE_PATH: '/bin/false'}});
    assert.strictEqual(done.code, 1);
    assert.strictEqual(done.report.status, 'failed');
    assert.match(done.report.message, /^\[state:unavailable\] The worker's browser did not start/);
    assert.strictEqual(Number(done.report.executionid), 5001);
    assert.strictEqual(done.state.attempts.length, 0);
    const unsaid = await play({answers: {'local_catquizlab_job_complete': () => new Error('down')}},
        {env: {PUPPETEER_EXECUTABLE_PATH: '/bin/false'}});
    assert.match(unsaid.out, /the unplayed sitting 77 could not be reported/);
});

test('another claim holds the queue, the site is held, nothing is due yet: waited for, then played', async() => {
    const done = await play({answers: {'local_catquizlab_job_claim': (p, state, n) => ({
        1: {hasjob: false, retry: true, message: 'busy', nextdue: 0},
        2: {hasjob: false, refusal: 'global-paused', message: 'paused', nextdue: 1},
        3: {hasjob: false, message: 'later', nextdue: 1},
    })[n]}}, {env: {CATQUIZLAB_MAX_IDLE: '20'}});
    assert.strictEqual(done.code, 0, done.out);
    assert.match(done.out, /execution is paused by an operator; asking again in 1 s/);
    assert.match(done.out, /nothing due yet; the next sitting is due in 1 s/);
    assert.strictEqual(done.report.status, 'finished');
    const left = await play({answers: {'local_catquizlab_job_claim': () => ({hasjob: false, refusal: 'global-stopped', nextdue: 60})}});
    assert.deepStrictEqual([left.code, left.state.reports.length], [0, 0], 'not for longer than it may');
});

test('asked to stop while it plays: finishes this one, reports it, claims no other', async() => {
    const done = await play({length: 12, answers: {'local_catquizlab_worker_heartbeat': (p, state) => Number(p.attemptid) > 0
        ? {acknowledged: true, stop: true, leaselost: false, leasefate: ''} : undefined}}, {args: ['--max-jobs=5']});
    assert.strictEqual(done.code, 0);
    assert.match(done.out, /was asked to stop; finishing after this attempt/);
    assert.deepStrictEqual([done.report.status, done.state.claims, done.state.attempts[0].answered], ['finished', 1, 12]);
});

test('a lost lease ends the sitting before its next answer', async() => {
    const done = await play({length: 400, answers: {'local_catquizlab_worker_heartbeat': (p) => Number(p.attemptid) > 0
        ? {acknowledged: true, stop: false, leaselost: true, leasefate: 'closed'} : undefined}});
    assert.strictEqual(done.report.status, 'failed');
    assert.match(done.report.message, /\[lease:lost\]/);
    // The heartbeat says so every twenty seconds; the next answer after that is not given any more.
    assert.ok(done.state.attempts[0].answered < 400, String(done.state.attempts[0].answered));
});

test('an error page of Moodle: its words, its code, and what the server finds when it looks itself; nothing personal', async() => {
    let shown = 0;
    const asked = [];
    const done = await play({pages: {'/mod/adaptivequiz/attempt.php': (state, method, form) => {
        if (method === 'POST' && form.get('submitanswer') && ++shown >= 2) {
            return {status: 200, html: error('Division by zero', 'generalexceptionmessage')};
        }
        return shown >= 2 ? {status: 200, html: error('Division by zero', 'generalexceptionmessage')} : undefined;
    }}, answers: {'local_catquizlab_diagnose_attempt': (p) => {
        asked.push(p);
        return {ok: false, reason: 'engine-threw', class: 'DivisionByZeroError'};
    }, 'local_catquizlab_sitting_state': (p, state) => shown < 2 ? undefined : {found: true, reason: '',
        engineattemptid: 900, qubaid: 4711, bound: true, state: 'inprogress', questionsattempted: 1, slots: 2, timemodified: 0}}});
    assert.strictEqual(done.report.status, 'failed', done.out);
    // Asked once, as the execution playing it (#222); where it failed is the server's to add.
    assert.strictEqual(asked.length, 1);
    assert.strictEqual(Number(asked[0].executionid), Number(done.report.executionid));
    assert.strictEqual(asked[0].workerid, done.report.workerid);
    assert.strictEqual(asked[0].generation, done.report.generation);
    assert.match(done.out, /server's replay met DivisionByZeroError/);
    assert.doesNotMatch(done.report.message, /server replay/);
    assert.doesNotMatch(done.report.message + JSON.stringify(done.report), /jane@example\.org|abcdefabcdefabcdef/);
    const files = Object.keys(done.kept);
    assert.ok(files.every((f) => f.startsWith(PLACE)), files.join(', '));
    assert.ok(files.some((f) => /\.(png|jpg)$/.test(f)) && files.some((f) => f.endsWith('.html')), files.join(', '));
});

test('no question at all: said as that, with what the page showed; a replay that cannot be had is said too', async() => {
    const finished = fake.PAGE('Finished', '<div id="region-main"><div class="adaptivequiz-finished">No questions left, Error</div></div>');
    for (const replay of [() => new Error('down'), () => ({reason: 'engine-absent'})]) {
        const done = await play({pages: {'/mod/adaptivequiz/attempt.php': () => ({status: 200, html: finished})},
            answers: {'local_catquizlab_diagnose_attempt': replay}});
        assert.strictEqual(done.report.status, 'failed');
        assert.match(done.report.message, /No question was presented; the attempt never started\. .*No questions left/);
        assert.match(done.report.message + done.out, /diagnosis unavailable|server replay: engine-absent/);
    }
});

test('a report the server cannot take: said with the outcome it was about, kept beside the artefacts, ended as failed', async() => {
    const done = await play({answers: {'local_catquizlab_job_complete': () => new Error('down')}}, {args: ['--capture=all']});
    assert.strictEqual(done.code, 1);
    assert.match(done.out, /Attempt 77 finished — and its report to Moodle failed: .*500/);
    const kept = JSON.parse(done.kept[PLACE + 'report-failed.json']);
    assert.strictEqual(kept.status, 'finished');
    assert.match(kept.report, /500/);
    assert.ok(Object.keys(done.kept).length > 1, 'and the pages of a finished one, asked for with --capture=all');
    const fenced = await play({answers: {'local_catquizlab_job_complete': () => ({acknowledged: false, fence: 'other-execution',
        recovered: 'collected'})}});
    assert.match(fenced.out, /was not applied \(other-execution\); the server did: collected/);
});

test('a folder that cannot be written: the sitting is reported all the same', async() => {
    const done = await play({answers: {'local_catquizlab_job_complete': (p, state) => {
        state.reports.push(p);
        return new Error('down');
    }}}, {args: ['--artefact-dir=/etc/hostname/artefacts', '--capture=all']});
    assert.strictEqual(done.report.status, 'finished');
    assert.match(done.out, /Artefacts of attempt 77 could not be written/);
    assert.match(done.out, /could not be kept/);
});

test('the oracle refuses: by its kind, never answered on a guess', async() => {
    for (const [answer, message] of [
        [{ready: false, retryable: true, kind: 'transient', refusal: 'busy', message: 'locked'}, /\[state:unavailable\]/],
        [{ready: false, retryable: false, kind: 'lease', refusal: 'lease-expired', message: 'x'}, /\[lease:lost\]/],
        [{ready: false, retryable: false, kind: 'identity', refusal: 'foreign-usage', message: 'x'}, /\[identity:foreign-usage\]/],
        [{ready: false, message: 'no parameters'}, /Oracle not ready for usage 4711 slot 1: no parameters/],
    ]) {
        const done = await play({answers: {'local_catquizlab_oracle_answer': () => answer}});
        assert.match(done.report.message, message);
        assert.strictEqual(done.state.attempts[0].answered, 0);
        assert.strictEqual(done.state.calls.local_catquizlab_oracle_answer, answer.retryable ? 4 : 1);
    }
});

test('what the server says of the sitting decides: done already, unknown, another one, behind the page', async() => {
    const state = (more) => ({found: true, reason: '', engineattemptid: 900, qubaid: 4711, bound: true, state: 'inprogress',
        questionsattempted: 1, slots: 2, timemodified: 0, ...more});
    // An attempt under way, but the activity's page offers only a new one.
    const start = {'/mod/adaptivequiz/view.php': () => ({html: fake.PAGE('Activity', '<div id="region-main"><a class="btn" '
        + 'href="/mod/adaptivequiz/attempt.php?cmid=5">Start attempt</a></div>')})};
    for (const [second, message, status] of [
        [state({state: 'complete', questionsattempted: 3, slots: 3}), /^$/, 'finished'],
        [state({found: false, reason: 'ambiguous-engine-attempt'}), /ambiguous-engine-attempt.*nothing started, nothing answered/, 'failed'],
        [state({}), /\[nav:no-continue\].*nothing started, nothing answered/, 'failed'],
    ]) {
        const done = await play({baseline: 1, pages: start, answers: {'local_catquizlab_sitting_state': (p, s, n) => n === 1
            ? state({}) : second}});
        assert.strictEqual(done.report.status, status, done.out.slice(-1500));
        assert.match(done.report.message, message);
        assert.strictEqual(done.state.attempts.length, 1, 'no second attempt');
    }
    for (const [bound, message] of [
        [state({state: 'abandoned'}), /is not this sitting's attempt in progress: abandoned; nothing answered/],
        [state({slots: 9}), /\[identity:sequence\].*newest is slot 9/],
    ]) {
        const done = await play({baseline: 1, answers: {'local_catquizlab_sitting_bind': () => bound}});
        assert.match(done.report.message, message);
        assert.strictEqual(done.state.attempts[0].answered, 1, 'nothing answered');
    }
    const old = await play({answers: {'local_catquizlab_job_claim': (p, s, n) => n > 1 ? undefined : {hasjob: true, runid: 1,
        attemptid: 77, quizcmid: 5, userid: 2, username: 'catlab_u2', password: 'of-this-execution', experimentid: 1, execution: 1,
        executionid: 5001, contract: 3, message: 'claimed'}}});
    assert.match(old.report.message, /The server speaks worker contract 3.*nothing played/);
});

test('the finish page is not believed alone: the server has the last word', async() => {
    const done = await play({answers: {'local_catquizlab_sitting_state': (p, s) => s.attempts[0] && s.attempts[0].state === 'complete'
        ? {found: true, reason: '', engineattemptid: 900, qubaid: 4711, bound: true, state: 'inprogress', questionsattempted: 2, slots: 3,
            timemodified: 0} : undefined}});
    assert.strictEqual(done.report.status, 'failed');
    assert.match(done.report.message, /\[identity:engine-not-complete\] The finish page is shown.*Not reported as finished/);
});

test('faults a test asks for: the server\'s own error at an answer and at the way back in', async() => {
    const headers = [];
    const done = await play({pages: {'/mod/adaptivequiz/view.php': () => undefined}}, {env: {
        CATQUIZLAB_FAULTS: 'servererror@2,resumeerror@2,nonsense@1,lostrequest@x'}});
    headers.push(done.out);
    assert.match(done.out, /Injected fault: servererror at answer POST 2/);
    assert.doesNotMatch(done.out, /nonsense/);
    assert.strictEqual(done.report.status, 'finished', 'the stand-in ignores the header: every answer is there');
    assert.strictEqual(done.state.attempts[0].answered, 3);
});
