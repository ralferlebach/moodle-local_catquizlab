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
 * A stand-in for Moodle, mod_adaptivequiz and this plugin's web services, for running the real worker process with
 * a real browser against sittings of any length and any fault (#172, #173, #175).
 *
 * Only what the worker touches: the login form, the activity page (start, continue), the attempt page with one
 * question at a time ("question-{usage}-{slot}", radio options, "submitanswer"), the redirect after each answer, the
 * finish page; and the web services job_claim, worker_heartbeat, oracle_answer, sitting_state, sitting_bind,
 * job_complete. The test as it stops: after `length` answers the attempt is complete, like a classical test of that
 * many items.
 *
 * Options (all optional): length (answers until the end, 30), budget (sent with the claim; 0 = unknown), baseline
 * (answers already in the attempt from an earlier execution), complete (the attempt is complete before the start),
 * repeatat (from this slot on, an answer is not stored and the same question comes back), unavailable (sitting_state
 * and sitting_bind answer HTTP 503), foreign (the bound attempt is another), extraslots (the engine presents more
 * questions than `length` without ending: an answer beyond the pool), strictcontract (refuse claims without the
 * worker contract), execution (the claim's try number, 1 by default; 2 with a baseline; its identity "executionid"
 * is 5000 + it), bindfence (sitting_bind answers this fence reason), latecommit (the answer of this
 * number is answered HTTP 502 and stored late: after the first sitting_state that follows, or — latecommitat "view" — when
 * the activity page is asked for; the last answer completes the attempt then: re-audit 27.11.2026, #173),
 * ambiguousafter (from the second sitting_state after the late answer on, the server no longer knows the sitting's
 * attempt: "ambiguous-engine-attempt").
 *
 * The worker's calls are kept with their execution (state.executions): bind, heartbeat (with a sitting) and report.
 * contract: the worker contract the claim names (4; 1 to serve a worker before 0.7.85 for a negative control).
 * generation: the process generation the stand-in has registered for the worker id (#184); a process that reports its
 * start without one is given it, a call naming another is refused as of an earlier process.
 * admission: seconds the first claim is answered with "not yet" (the server's planned start, contract 3, #184).
 * startsat: the planned start on the stand-in's own clock, in seconds after it started (R2, #184 DoD01): every claim
 *   before it is answered "not yet" with the seconds left by that clock (state.notyet), the first after it gets the
 *   sitting (state.admittedat). serverskew: seconds the stand-in's clock is ahead of the machine's (negative: behind).
 * startsafterfirstclaim: the same, with the planned start that many seconds after the worker's first claim instead of
 *   after the stand-in started: the worker's own start-up time (loading its modules, slow on a busy CI runner) does not
 *   decide whether it asks before the start at all (Worker CI 03.12.2026: the first claim came after a start 4 s from
 *   the stand-in's start, and "asked before the start" failed).
 * stopwaiting: the Nth heartbeat of a worker waiting for its start (no sitting) answers "stop".
 * endsat: the host ends the attempt after this many answers, whatever the length — an adaptive stop, the most
 *   questions of an activity whose pool is larger (#179 DoD02). budgetkind: the claim's budget kind ("pool" by default).
 * timeoutat: the host has closed the attempt by its time limit when this answer is posted: the answer is not stored,
 *   the attempt is complete with the time limit's stop, the browser is sent to the finish page (#179 DoD02).
 * answers: by web service, a function (parameters, state, count of this call) that answers in the stand-in's place, or
 *   gives undefined to leave the answer to it; an Error answers HTTP 500 (#205).
 * pages: by path, a function (state, method, form) that gives {status, html, headers} in the stand-in's place, or undefined.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const http = require('http');
const {URLSearchParams} = require('url');

const PAGE = (title, body) => `<!DOCTYPE html><html><head><meta charset="utf-8"><title>${title}</title></head>`
    + `<body>${body}</body></html>`;

/**
 * Start the stand-in.
 *
 * @param {object} options See above.
 * @returns {Promise<object>} url, state (the attempt, the reports, the claims), close().
 */
async function start(options = {}) {
    const length = options.length || 30;
    const quba = 4711;
    const state = {
        attempts: [],
        claims: 0,
        reports: [],
        calls: {},
        binds: 0,
        oracle: 0,
        contracts: [],
        executions: {bind: [], heartbeat: [], report: []},
        late: null,
        statesafterlate: 0,
        notyet: [],
        admittedat: null,
        waitingbeats: 0,
        // The process generation each claim, heartbeat and report named (#184, contract 4).
        generations: {claim: [], heartbeat: [], complete: []},
    };
    // The generation the stand-in has registered for the worker id (#184): given to a process that reports its start
    // without one; options.generation for one the "launcher" started; a call naming another is of an earlier process.
    const serverGeneration = options.generation || 'g-server-1';
    const staleGeneration = (params) => String(params.generation || '') !== serverGeneration;
    // The stand-in's clock (R2, #184 DoD01): the machine's, shifted by serverskew; the planned start on it.
    const serverNow = () => Date.now() / 1000 + Number(options.serverskew || 0);
    let plannedStart = options.startsat === undefined ? null : serverNow() + Number(options.startsat);
    const execution = options.execution || (options.baseline ? 2 : 1);
    const executionid = 5000 + execution;
    // A stand-in of contract 1 fences nothing: it serves a worker before 0.7.85, which names no execution.
    const fences = (options.contract || 2) >= 2;
    // The late answer, stored now: one more answered, and the attempt complete when it was the last.
    const commitLate = () => {
        if (!state.late || state.late.done) {
            return;
        }
        const a = state.late.attempt;
        a.answered++;
        if (a.answered >= length && !options.extraslots) {
            a.state = 'complete';
        } else {
            a.slots++;
        }
        state.late.done = true;
    };
    if (options.baseline !== undefined || options.complete) {
        const answered = options.complete ? length : options.baseline;
        state.attempts.push({id: 900, quba, answered, slots: options.complete ? answered : answered + 1,
            state: options.complete ? 'complete' : 'inprogress'});
    }
    let bound = options.foreign ? 901 : 0;

    const current = () => state.attempts.find((a) => a.state === 'inprogress') || null;
    const newest = () => state.attempts[state.attempts.length - 1] || null;

    const questionPage = (a) => PAGE('Question', `<form id="responseform" method="post"
        action="/mod/adaptivequiz/attempt.php?cmid=5"><input type="hidden" name="slot" value="${a.slots}">
        <div class="que multichoice" id="question-${a.quba}-${a.slots}"><div class="qtext">Item ${a.slots}</div>
        <div class="answer"><input type="radio" name="answer" value="0" id="a0"><label for="a0">A</label>
        <input type="radio" name="answer" value="1" id="a1"><label for="a1">B</label></div></div>
        <input type="submit" name="submitanswer" value="Submit answer"></form>`);

    const describe = (a) => (a ? {found: true, reason: '', engineattemptid: a.id, qubaid: a.quba, bound: bound === a.id,
        state: a.state, questionsattempted: a.answered, slots: a.slots, timemodified: 0}
        : {found: false, reason: 'no-engine-attempt', engineattemptid: 0, qubaid: 0, bound: false, state: '',
            questionsattempted: 0, slots: 0, timemodified: 0});

    const ws = (fn, params) => {
        state.calls[fn] = (state.calls[fn] || 0) + 1;
        switch (fn) {
            case 'local_catquizlab_job_claim': {
                state.contracts.push(params.contract);
                state.generations.claim.push(String(params.generation || ''));
                if (options.strictcontract && Number(params.contract || 0) < 7) {
                    return {hasjob: false, message: 'outdated worker', nextdue: 0, refusal: 'contract'};
                }
                if (Number(options.contract || 7) >= 4 && staleGeneration(params)) {
                    return {hasjob: false, message: 'stale', nextdue: 0, refusal: 'stale', generation: ''};
                }
                if (plannedStart === null && options.startsafterfirstclaim !== undefined) {
                    plannedStart = serverNow() + Number(options.startsafterfirstclaim);
                }
                if (plannedStart !== null && state.admittedat === null) {
                    const now = serverNow();
                    if (now < plannedStart) {
                        state.notyet.push(now);
                        return {hasjob: false, message: 'not yet', admission: Math.ceil(plannedStart - now), nextdue: 1,
                            refusal: 'notyet'};
                    }
                    state.admittedat = now;
                    state.plannedstart = plannedStart;
                }
                if (options.admission && !state.admitted) {
                    state.admitted = true;
                    return {hasjob: false, message: 'not yet', admission: options.admission, nextdue: 1, refusal: 'notyet'};
                }
                state.claims++;
                if (state.claims > 1) {
                    return {hasjob: false, message: 'none', nextdue: 0};
                }
                return {hasjob: true, runid: 1, attemptid: 77, quizcmid: 5, userid: 2, username: 'catlab_u2',
                    password: 'of-this-execution', experimentid: 1, execution, executionid, correlationid: 'c0ffee',
                    budget: options.budget || 0, budgetkind: options.budget ? (options.budgetkind || 'pool') : 'unknown',
                    expectedlength: length, contract: options.contract || 7, generation: serverGeneration,
                    message: 'claimed'};
            }
            case 'local_catquizlab_worker_heartbeat':
                state.generations.heartbeat.push(String(params.generation || ''));
                if (String(params.generation || '') === '' && params.state === 'starting') {
                    return {acknowledged: true, stop: false, known: true, leaselost: false, leasefate: '',
                        generation: serverGeneration};
                }
                if (Number(options.contract || 7) >= 4 && staleGeneration(params)) {
                    return {acknowledged: true, stop: true, known: false, leaselost: Number(params.attemptid || 0) > 0,
                        leasefate: 'taken', generation: ''};
                }
                if (Number(params.attemptid || 0) > 0) {
                    state.executions.heartbeat.push(Number(params.executionid || 0));
                } else if (params.state === 'waiting') {
                    state.waitingbeats++;
                    if (options.stopwaiting && state.waitingbeats >= options.stopwaiting) {
                        return {acknowledged: true, stop: true, leaselost: false, leasefate: ''};
                    }
                }
                return {acknowledged: true, stop: false, leaselost: fences && Number(params.attemptid || 0) > 0
                    && Number(params.executionid || 0) !== executionid, leasefate: ''};
            case 'local_catquizlab_oracle_answer':
                state.oracle++;
                return {ready: true, choice: -1, fraction: 1, message: ''};
            case 'local_catquizlab_sitting_state': {
                state.executions.state = [...(state.executions.state || []), Number(params.executionid || 0)];
                if (options.statefence || (fences && Number(params.executionid || 0) !== executionid)) {
                    return {found: false, reason: 'not-lease-holder', engineattemptid: 0, state: '', questionsattempted: 0,
                        slots: 0};
                }
                if (state.late) {
                    state.statesafterlate++;
                    if (options.ambiguousafter && state.statesafterlate >= 2) {
                        return {found: false, reason: 'ambiguous-engine-attempt', engineattemptid: 0, qubaid: 0,
                            bound: false, state: '', questionsattempted: 0, slots: 0, timemodified: 0};
                    }
                    if (!options.ambiguousafter && options.latecommitat !== 'view' && state.statesafterlate === 2) {
                        // Stored after the first reconciliation had looked, before the worker is back in.
                        commitLate();
                    }
                }
                const a = bound ? state.attempts.find((x) => x.id === bound) : newest();
                if (bound && !a) {
                    return {found: false, reason: 'identity-mismatch', engineattemptid: bound, qubaid: 0, bound: false,
                        state: '', questionsattempted: 0, slots: 0, timemodified: 0};
                }
                const answer = describe(a);
                if (a && Number(params.qubaid || 0) > 0 && Number(params.qubaid) !== a.quba) {
                    return {...answer, found: false, reason: 'quba-mismatch'};
                }
                return answer;
            }
            case 'local_catquizlab_sitting_bind': {
                state.binds++;
                state.executions.bind.push(Number(params.executionid || 0));
                if (options.bindfence || (fences && Number(params.executionid || 0) !== executionid)) {
                    return {...describe(null), reason: 'not-lease-holder', newly: false,
                        fence: options.bindfence || 'other-execution'};
                }
                const shown = state.attempts.find((x) => x.quba === Number(params.qubaid));
                if (!shown) {
                    return {...describe(null), reason: 'foreign-usage', newly: false};
                }
                if (bound && bound !== shown.id) {
                    return {...describe(null), reason: 'identity-mismatch', engineattemptid: bound, newly: false};
                }
                const newly = !bound;
                bound = shown.id;
                return {...describe(shown), bound: true, newly};
            }
            case 'local_catquizlab_job_complete':
                state.reports.push(params);
                state.executions.report.push(Number(params.executionid || 0));
                state.generations.complete.push(String(params.generation || ''));
                if (Number(options.contract || 7) >= 4 && String(params.generation || '') !== ''
                        && staleGeneration(params)) {
                    return {acknowledged: false, message: 'stale worker', fence: '', recovered: ''};
                }
                if (fences && Number(params.executionid || 0) !== executionid) {
                    return {acknowledged: false, message: 'stale', fence: 'other-execution', recovered: ''};
                }
                return {acknowledged: true, message: 'ok'};
            default:
                return {};
        }
    };

    const server = http.createServer((req, res) => {
        const url = new URL(req.url, 'http://x');
        let body = '';
        req.on('data', (chunk) => {
            body += chunk;
        });
        req.on('end', () => {
            const form = new URLSearchParams(body);
            const send = (status, html, headers = {}) => {
                res.writeHead(status, {'Content-Type': 'text/html; charset=utf-8', ...headers});
                res.end(html);
            };
            const redirect = (to) => send(303, '', {Location: to});
            const path = url.pathname;

            if (path === '/webservice/rest/server.php') {
                const fn = form.get('wsfunction') || url.searchParams.get('wsfunction');
                if (options.unavailable && ['local_catquizlab_sitting_state', 'local_catquizlab_sitting_bind'].includes(fn)) {
                    state.calls[fn] = (state.calls[fn] || 0) + 1;
                    res.writeHead(503, {'Content-Type': 'text/plain'});
                    res.end('unavailable');
                    return;
                }
                const params = {};
                for (const [key, value] of form.entries()) {
                    params[key] = value;
                }
                const own = options.answers && options.answers[fn] ? options.answers[fn](params, state, (state.calls[fn] || 0) + 1)
                    : undefined;
                if (own instanceof Error) {
                    state.calls[fn] = (state.calls[fn] || 0) + 1;
                    res.writeHead(500, {'Content-Type': 'text/plain'});
                    res.end(own.message);
                    return;
                }
                if (own !== undefined) {
                    state.calls[fn] = (state.calls[fn] || 0) + 1;
                }
                res.writeHead(200, {'Content-Type': 'application/json'});
                res.end(JSON.stringify(own !== undefined ? own : ws(fn, params)));
                return;
            }
            const page = options.pages && options.pages[path] ? options.pages[path](state, req.method, form) : undefined;
            if (page) {
                return send(page.status || 200, page.html || '', page.headers || {});
            }
            if (path === '/login/index.php') {
                // As Moodle: only with the password the claim handed out for this execution.
                if (req.method === 'POST' && form.get('username') === 'catlab_u2' && form.get('password') === 'of-this-execution') {
                    return redirect('/my/');
                }
                return send(200, PAGE('Log in', `<form method="post" action="/login/index.php" id="login">
                    <input id="username" name="username"><input id="password" name="password" type="password">
                    <button id="loginbtn" type="submit">Log in</button></form>`));
            }
            if (path === '/my/') {
                return send(200, PAGE('Dashboard', '<p>Dashboard</p>'));
            }
            if (path === '/mod/adaptivequiz/view.php') {
                if (state.late && !state.late.done && options.latecommitat === 'view') {
                    // Stored while the worker is on its way back in: the page it gets is the one after.
                    commitLate();
                }
                const a = current();
                if (a) {
                    // The host's resume block (mod_adaptivequiz renderer resume_attempt()): restart, then Continue.
                    return send(200, PAGE('Activity', `<div id="region-main"><div data-region="resume-attempt"
                        data-state="resumable"><form method="post" action="/mod/adaptivequiz/attempt.php">
                        <input type="hidden" name="cmid" value="5"><input type="hidden" name="resume" value="restart">
                        <button type="submit">Start a new attempt</button></form>
                        <form method="get" action="/mod/adaptivequiz/attempt.php"><input type="hidden" name="cmid" value="5">
                        <button type="submit">Continue attempt</button></form></div></div>`));
                }
                // Never an attempt in progress here: a new attempt, which a complete sitting must not get. The host's
                // start link (attempt_controls_or_notification()).
                return send(200, PAGE('Activity', `<div id="region-main">
                    <a href="/mod/adaptivequiz/attempt.php?cmid=5&amp;sesskey=s" class="btn btn-primary">Start attempt</a>
                    </div>`));
            }
            if (path === '/mod/adaptivequiz/attempt.php') {
                let a = current();
                if (form.get('resume') === 'restart' && a) {
                    a.state = 'abandoned';
                    a = null;
                }
                if (!a) {
                    a = {id: 900 + state.attempts.length, quba: quba + state.attempts.length, answered: 0, slots: 1,
                        state: 'inprogress'};
                    state.attempts.push(a);
                    return redirect('/mod/adaptivequiz/attempt.php?cmid=5');
                }
                if (req.method === 'POST' && form.get('submitanswer')) {
                    const slot = Number(form.get('slot'));
                    if (slot !== a.slots) {
                        return send(404, PAGE('Error', '<div class="errorbox">out of sequence</div>'));
                    }
                    if (options.repeatat && slot >= options.repeatat) {
                        // Not stored: the same question again.
                        return redirect('/mod/adaptivequiz/attempt.php?cmid=5');
                    }
                    if (options.latecommit && !state.late && a.answered + 1 === options.latecommit) {
                        // Taken in, not yet stored, and the browser gets a gateway error: an uncertain submission
                        // whose answer the server stores later (re-audit 27.11.2026).
                        state.late = {attempt: a, done: false, slot};
                        return send(502, PAGE('Bad gateway', '<p>Bad gateway</p>'));
                    }
                    if (options.timeoutat && a.answered + 1 >= options.timeoutat) {
                        // Closed by the time limit before this answer arrived: not stored (#179).
                        a.state = 'complete';
                        a.stop = 'timelimit';
                        return redirect(`/mod/adaptivequiz/attemptfinished.php?attempt=${a.id}&instance=1`);
                    }
                    a.answered++;
                    if ((a.answered >= length && !options.extraslots) || (options.endsat && a.answered >= options.endsat)) {
                        a.state = 'complete';
                        a.stop = options.endsat && a.answered >= options.endsat && a.answered < length ? 'adaptive' : 'pool';
                        return redirect(`/mod/adaptivequiz/attemptfinished.php?attempt=${a.id}&instance=1`);
                    }
                    a.slots++;
                    return redirect('/mod/adaptivequiz/attempt.php?cmid=5');
                }
                return send(200, questionPage(a));
            }
            if (path === '/mod/adaptivequiz/attemptfinished.php') {
                return send(200, PAGE('Finished', '<div class="adaptivequiz-finished">Done</div>'));
            }
            send(404, PAGE('Error', '<div class="errorbox">not found</div>'));
        });
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const url = `http://127.0.0.1:${server.address().port}`;

    return {
        url,
        state,
        bound: () => bound,
        close: () => new Promise((resolve) => server.close(() => resolve())),
    };
}

module.exports = {start, PAGE};
