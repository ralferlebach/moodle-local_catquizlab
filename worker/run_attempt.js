/**
 * Puppeteer worker for local_catquizlab (backlog E3.2 / E3.3).
 *
 * Polls the plugin's job queue and plays each claimed attempt through the real
 * mod_adaptivequiz UI so the CAT engine performs its own adaptive item
 * selection. For every presented question it asks the plugin's response oracle
 * for a model-consistent, seed-deterministic decision, sets and submits it, and
 * loops until the engine ends the attempt. It then reports the outcome (and the
 * engine attempt id, so the plugin can collect the trace) back to the queue.
 *
 * The web service token must belong to an account with local/catquizlab:worker.
 * The simulated user is logged in per attempt; how (password or a login token)
 * depends on the deployment and is provided via --login-* options.
 *
 * Invocation (as the ad-hoc task calls it):
 *   CATQUIZLAB_WORKER_TOKEN=<wstoken> node run_attempt.js --base-url=<wwwroot> [--worker-id=<id>]
 *
 * The token comes from the environment. `--token=<wstoken>` still works, but a
 * command line is visible to every user of the machine in a process listing.
 *                       [--max-jobs=<n>]
 *
 * This is a reference implementation. The DOM interaction is written defensively
 * against theme variation (each interaction tries a list of selectors), but the
 * selector lists and the login convention are the parts most likely to need
 * tuning to a given deployment. The pure helpers at the bottom are exported for
 * unit testing (see worker/test/).
 */

'use strict';

// puppeteer is required lazily inside launch so the pure helpers below can be
// imported (e.g. for tests) in an environment without the dependency installed.

// Selector lists, tried in order until one matches, for theme robustness.
const QUESTION_SELECTORS = ['.que', 'div[id^="question-"]', '.qtext'];
/**
 * How many uncertain submissions in a row, none of them confirmed stored by the server, one execution reconciles before
 * it gives up (#134). One the server confirms stored starts the count again (#172/#175, re-audit 07.12.2026).
 */
const MAX_RECOVERIES = 3;
const RADIO_SELECTORS = [
    '.que .answer input[type="radio"]',
    '.que input[type="radio"]',
    'input[type="radio"]',
];
const SUBMIT_SELECTORS = [
    'input[name="submitanswer"]',
    'button[name="submitanswer"]',
    '#responseform input[type="submit"]',
    '.submitbtns input[type="submit"]',
    'form[action*="attempt.php"] input[type="submit"]',
];
// The start and continue controls are the host's own, read and checked by activityOffer() (#187): no generic list.
/**
 * An attempt in progress: continue it, never start it again (#136).
 *
 * From mod_adaptivequiz 2026101701/2026101702 the activity page offers two
 * forms for an attempt in progress: "Start a new attempt" (primary, POST with
 * resume=restart) and "Continue attempt". The first submit button on the page
 * is the restart; clicking it after a lost response (#134) abandoned the
 * answers given and left the worker without a navigation. A sitting is
 * continued, so the restart form is excluded by its own field.
 */
const RESTART_FORM = 'form[action*="attempt.php"] input[name="resume"][value="restart"]';

const NAV_TIMEOUT = 30000;

const args = parseArgs(process.argv.slice(2));
const BASE_URL = normaliseBaseUrl(args['base-url']);
// The token comes from the environment, not from argv: command-line arguments
// are visible in process listings, and this one opens every web service
// function the worker may call. The argument is still accepted for a manual
// run, where the person typing it already has the token in their shell history.
const TOKEN = process.env.CATQUIZLAB_WORKER_TOKEN || args.token || '';
const WORKER_ID = args['worker-id'] || 'catquizlab-worker';
const MAX_JOBS = parseInt(args['max-jobs'] || '0', 10); // 0 = until the queue is empty.
// How long the worker waits, in all, for queued sittings that are not yet due (a retry's backoff, a person busy in
// another sitting) before it calls the queue empty. 0 = leave at once, as before 0.7.59 (audit 11.11.2026: one of
// twenty sittings sat out a load test's whole time limit in its backoff after every worker had left).
const MAX_IDLE_S = Math.max(0, parseInt(args['max-idle'] || process.env.CATQUIZLAB_MAX_IDLE || '300', 10) || 0);
// How long one DevTools call on the page may take before the page counts as hung, in seconds; Puppeteer's own default.
// A shorter limit was tried: with 90 s, 11 executions had failed and 12 sittings were collected after 37 minutes of the
// CLASSIC load test with 10 workers on two cores (a starved renderer is slow, not dead). What makes a hung page cheap is that a timed-out call ends the sitting
// at once (navigation.js isUnresponsive), not a shorter timeout.
const PROTOCOL_TIMEOUT_S = Math.max(30, parseInt(args['protocol-timeout'] || process.env.CATQUIZLAB_PROTOCOL_TIMEOUT
    || '180', 10) || 180);
// How long to wait after reporting in before claiming work (#120): the launcher
// gives every worker its own, so that they do not all begin in the same second.
const START_DELAY_MS = startDelayMs(args['start-delay']);
const LOGIN_MODE = args['login-mode'] || 'password';
const LOGIN_URL_TEMPLATE = args['login-url-template'] || '';

const SELF_TEST = args['self-test'] === true;
// Where a failed execution leaves its screenshots, DOM and events (#107), and
// whether successful ones do too ('all', for explicit debugging only).
const ARTEFACT_DIR = args['artefact-dir'] || '';
const CAPTURE = args.capture === 'all' ? 'all' : 'failure';
// For tests only (#134, #110): faults injected into answer submissions, as
// "lostresponse@3,lostrequest@5,slowresponse@7" — the third answer is processed
// by the server but its response never reaches the browser; the fifth never
// reaches the server; the seventh is processed and its response held back until
// after the worker has stopped waiting for it — past the wait for the navigation
// and the wait for the next page, 2 × 30 s: the 56–65 s POSTs of CLARA (#110).
// Empty in every real run.
const FAULTS = parseFaults(process.env.CATQUIZLAB_FAULTS || '');
// Set by the "endexecution" fault: the answer loop ends the execution at its next turn (tests only).
let faultEndExecution = false;
const fs = require('fs');
const path = require('path');
const nav = require('./navigation.js');
const watchModule = require('./sitting_watch.js');

/**
 * The worker contract this worker speaks (#173): sent with every claim; a server of another contract hands out
 * nothing, and a worker given a sitting by a server that does not speak it plays nothing. Contract 2 (re-audit
 * 27.11.2026): every call that changes a sitting — bind, heartbeat, report — carries the execution's identity the
 * claim handed out (executionid: unique, never reused); the server applies it only for the execution that holds the
 * lease. Contract 3 (order of 01.12.2026, 0.7.93): the server holds this worker's planned start and answers a claim
 * before it with "admission" (seconds); every answer without a sitting carries its reason as a code ("refusal").
 * Contract 6 (#217): told to hold when it asks for an answer, it stays on its question with no request under way until
 * the server answers: the course is changed meanwhile.
 *
 * Contract 7 (#222): every call about a sitting names this worker, the execution and the generation, the ones that only
 * ask included; the server answers only the process that holds the sitting's lease.
 *
 * Contract 4 (#184, re-audit 05.12.2026, 0.7.98): every claim, heartbeat and report names this process's generation
 * (processGeneration); the server applies them only for the process registered under the worker id now.
 */
const WORKER_CONTRACT = 7;

/** The web service functions that name this process's generation (#184). */
const GENERATION_FUNCTIONS = ['local_catquizlab_job_claim', 'local_catquizlab_worker_heartbeat',
    'local_catquizlab_job_complete', 'local_catquizlab_sitting_state', 'local_catquizlab_sitting_bind',
    'local_catquizlab_oracle_answer', 'local_catquizlab_diagnose_attempt'];

/** The functions that ask about the sitting being played: callWs() adds who is asking (#222). */
const LEASE_FUNCTIONS = ['local_catquizlab_sitting_state', 'local_catquizlab_diagnose_attempt'];

/**
 * This process's generation (#184): given by the launcher that registered it (--generation), or — for a worker started
 * by hand — by the server's answer to its first report. Never taken over from another answer once it has one: a
 * process of the same worker id registered after this one makes this one stale, and the server says so.
 */
let processGeneration = String(args.generation || process.env.CATQUIZLAB_WORKER_GENERATION || '');

/** startAttempt(): the page offers no attempt to continue, and a new one may not be started (#173). */
const NO_CONTINUE = 'nocontinue';

/** The fence reasons of a bind (lease_fence): the lease is not this execution's, whatever the identity. */
const FENCE_REASONS = ['no-identity', 'not-running', 'other-owner', 'other-execution', 'lease-expired', 'other-process'];

/** How often the server is asked about a sitting before the execution ends without an answer (#173). */
const STATE_TRIES = 3;

// The self test never talks to Moodle, so it must not demand credentials.
if (require.main === module && !SELF_TEST && (!BASE_URL || !TOKEN)) {
    console.error('Missing required --base-url and/or --token.');
    process.exit(2);
}

/**
 * The web service functions that only read (type 'read' in db/services.php, nothing written): sending one again
 * changes nothing on the server, and the oracle's answer is drawn from the seed, the same each time.
 *
 * @type {Set<string>}
 */
const WS_RESENDABLE = new Set(['local_catquizlab_oracle_answer', 'local_catquizlab_sitting_state']);

/** @type {string} How a resend begins in the worker's log; cli/smoke.php reads it there. */
const RESEND_MARK = '[catquizlab:resend]';

/** @type {Set<string>} A connection the server closed before any response came back on it. */
const CLOSED_CONNECTION = new Set(['UND_ERR_SOCKET', 'ECONNRESET', 'EPIPE']);

/**
 * Whether fetch failed because the server closed the connection before any response.
 *
 * Not a timeout, not a refused connection: those say the server is slow or not there, and stay failures.
 *
 * @param {Error} error What fetch threw.
 * @returns {string} The error code, or '' when it was something else.
 */
function closedConnection(error) {
    const cause = (error && error.cause) || {};
    const code = cause.code || (error && error.code) || '';
    return CLOSED_CONNECTION.has(code) ? code : '';
}

/**
 * POST to the web service; a read sent once more if the server closed the connection before answering.
 *
 * Node's fetch keeps connections open and reuses them, as a browser does. A server closes such a connection when it
 * likes — Apache, for one, when it ends a process (event MPM, too many idle threads) — and a request sent on it at
 * that moment gets "other side closed" without a response (CI 26.11.2026, c6ec43c2, load classic, 50 workers:
 * oracle_answer failed after 178 ms, 4 s after an Apache process of 25 threads had gone; its execution failed). A
 * browser sends a request again on a new connection in that case; so does this, once, for the functions that only
 * read (WS_RESENDABLE) — safe whether or not the first one reached PHP. A write (claim, heartbeat, completion) is
 * never sent twice, and a second failure is the failure. The resend is said in the worker's log.
 *
 * @param {string} url The endpoint.
 * @param {object} init The fetch options.
 * @param {string} wsfunction The function called.
 * @param {Function} fetchImpl fetch (tests pass their own).
 * @param {Function} say Where the resend is said.
 * @returns {Promise<Response>}
 */
async function postWs(url, init, wsfunction, fetchImpl = fetch, say = console.log) {
    try {
        return await fetchImpl(url, init);
    } catch (error) {
        const code = closedConnection(error);
        if (!code || !WS_RESENDABLE.has(wsfunction)) {
            throw error;
        }
        const cause = (error.cause && error.cause.message) || error.message;
        // One line, its time first: smoke.php counts these lines of a step in the worker logs (RESEND_MARK).
        say(`${RESEND_MARK} ${new Date().toISOString()} ${wsfunction}: the server closed the connection before any `
            + `response (${code}: ${cause}); sent once more on a new connection, as a browser does - it only reads.`);
        return fetchImpl(url, init);
    }
}

/**
 * Call a plugin web service function via the REST endpoint (JSON).
 *
 * @param {string} wsfunction The external function name.
 * @param {object} params The function parameters.
 * @returns {Promise<object>} The decoded response.
 */
async function callWs(wsfunction, params) {
    if (GENERATION_FUNCTIONS.includes(wsfunction)) {
        params = {...params, generation: processGeneration};
    }
    if (LEASE_FUNCTIONS.includes(wsfunction)) {
        params = {...params, workerid: WORKER_ID, executionid: currentExecutionId};
    }
    const {url, body, headers} = buildWsRequest(BASE_URL, TOKEN, wsfunction, params, currentTrace);
    const started = Date.now();
    let response = null;
    let data = null;
    try {
        // The key is for this address: a redirect is an error, never followed with it.
        response = await postWs(url, {method: 'POST', headers, body, redirect: 'error'}, wsfunction, fetch,
            (line) => console.log(`${line} Worker ${WORKER_ID}, sitting ${currentAttemptId}.`));
        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }
        data = await response.json();
    } catch (error) {
        // "fetch failed" on its own said that something went wrong between
        // here and Moodle, and nothing else. What was called, where, with
        // which status or network error, after how long, and for whom — the
        // difference between a server under load and a worker misconfigured.
        const transport = describeTransportError(wsfunction, url, error, Date.now() - started,
            response ? response.status : 0, {workerid: WORKER_ID, attemptid: currentAttemptId});
        const wrapped = new Error(transport.message);
        wrapped.transport = transport.detail;
        throw wrapped;
    }
    if (data && data.exception) {
        throw new Error(`${wsfunction}: ${data.message}`);
    }
    // A process without a generation takes the one the server registered it with, once (#184).
    if (processGeneration === '' && data && typeof data.generation === 'string' && data.generation !== ''
            && GENERATION_FUNCTIONS.includes(wsfunction)) {
        processGeneration = data.generation;
        console.log(`Worker ${WORKER_ID}: registered by the server as process generation ${processGeneration.slice(0, 8)}….`);
    }
    return data;
}

/** @type {number} The attempt being played, for transport diagnoses. */
let currentAttemptId = 0;
/** @type {number} The execution it was handed out as (the claim's executionid). */
let currentExecutionId = 0;
// The sitting whose lease the server says this worker has lost (#133), or 0.
let leaseLost = 0;

// What became of a sitting whose lease was lost, as the heartbeat says (0.7.50). The log line said "went back to
// the queue" for all of them; a sitting closed by a stop did not.
let leaseFate = '';
const LEASE_FATES = {
    requeued: 'its lease expired and it went back to the queue',
    taken: 'its lease expired and another execution holds it now',
    expired: 'its lease ran out before this execution renewed it; the server hands it back',
    closed: 'it was closed on the server (the experiment or run was stopped, or the sitting failed)',
    gone: 'it was deleted on the server',
};

/**
 * Claim the next queued attempt, or null when the queue is empty.
 *
 * @returns {Promise<object|null>}
 */
async function claimJob() {
    // A new job: the previous sitting's headers end here — its report went out with them.
    currentTrace = {};
    // "retry": another claim held the queue (the server serialises claims, #135).
    // That is not an empty queue, so the worker asks again rather than stopping.
    let idle = 0;
    for (let round = 1; ; round++) {
        const job = await callWs('local_catquizlab_job_claim', {workerid: WORKER_ID, contract: WORKER_CONTRACT});
        if (job && job.hasjob) {
            lastRefusal = '';
            return job;
        }
        if (claimEndReason(job) !== 'queue-empty') {
            // Not admitted by the server: no waiting for due sittings, and not reported as an empty queue.
            lastRefusal = claimEndReason(job);
            console.log(`Worker ${WORKER_ID}: the server refuses it (${job.refusal}): ${job.message || ''}`);
            return null;
        }
        if (job && job.retry && round < 6) {
            await new Promise((resolve) => setTimeout(resolve, 500 * round));
            continue;
        }
        // Not yet this worker's planned start, which the server holds (#184): wait, reporting in, and ask again. Not
        // an empty queue, and not idle time: the start is the server's plan, not a lack of work.
        if (job && Number(job.admission || 0) > 0) {
            const step = Math.max(1, Math.min(Number(job.nextdue || 0) || 30, 60));
            console.log(`Worker ${WORKER_ID}: planned start in ${job.admission} s (server), asking again in ${step} s.`);
            const go = await waitForStart(step * 1000, () => callWs('local_catquizlab_worker_heartbeat',
                {workerid: WORKER_ID, attemptid: 0, state: 'waiting'}), (ms) => new Promise((resolve) => setTimeout(resolve, ms)));
            if (!go) {
                return null;
            }
            continue;
        }
        // Not due yet is not empty: wait for it, within MAX_IDLE_S in all, polling at most every 30 s.
        const due = job ? Number(job.nextdue || 0) : 0;
        const wait = nextIdleWait(due, idle, MAX_IDLE_S);
        const hold = globalHold(job);
        if (wait > 0 && hold) {
            // The operator paused or stopped all execution (#194): nothing is handed out; waited for like any not-due
            // sitting, and the worker leaves after MAX_IDLE_S in all. A resume starts workers again.
            console.log(`Worker ${WORKER_ID}: execution is ${hold} by an operator; asking again in ${wait} s.`);
            await new Promise((resolve) => setTimeout(resolve, wait * 1000));
            idle += wait;
            continue;
        }
        if (wait > 0) {
            console.log(`Worker ${WORKER_ID}: nothing due yet; the next sitting is due in ${due} s, asking again in ${wait} s.`);
            await new Promise((resolve) => setTimeout(resolve, wait * 1000));
            idle += wait;
            continue;
        }
        return null;
    }
}

/**
 * Whether a claim was refused because an operator paused or stopped all execution (#194), and which: '' if not.
 *
 * @param {object|null} job The claim's answer.
 * @returns {string} 'paused', 'stopped', 'resuming', 'blocked' or ''.
 */
function globalHold(job) {
    const refusal = job && typeof job.refusal === 'string' ? job.refusal : '';
    const match = /^global-(paused|stopped|resuming|blocked)$/.exec(refusal);
    return match ? match[1] : '';
}

/**
 * How long to wait before asking again for a sitting that is not due yet; 0 = stop asking.
 *
 * @param {number} due Seconds until the next queued sitting is due (0 = nothing queued).
 * @param {number} idle Seconds already waited for this claim.
 * @param {number} maxIdle Seconds the worker may wait in all.
 * @returns {number}
 */
function nextIdleWait(due, idle, maxIdle) {
    if (!(due > 0) || idle >= maxIdle || due > maxIdle - idle) {
        return 0;
    }
    return Math.max(1, Math.min(due, 30, maxIdle - idle));
}

/**
 * Ask the server about the current sitting, a bounded number of times (#173).
 *
 * A server that does not answer, or is busy with the sitting, is asked again after a pause; after STATE_TRIES the
 * execution ends with "[state:unavailable]" and nothing answered — never with a guessed state.
 *
 * @param {string} wsfunction local_catquizlab_sitting_state or local_catquizlab_sitting_bind.
 * @param {object} params Its parameters.
 * @param {function(string, object): Promise<object>} ws The call (callWs).
 * @param {function(number): Promise<void>} sleep Waits.
 * @param {number} tries How often to ask.
 * @returns {Promise<object>} The server's answer.
 */
async function askServerWith(wsfunction, params, ws, sleep, tries = STATE_TRIES) {
    let last = '';
    for (let round = 1; round <= tries; round++) {
        try {
            const answer = await ws(wsfunction, params);
            if (answer && answer.reason !== 'busy') {
                return answer;
            }
            last = 'the sitting was busy';
        } catch (error) {
            last = error.message;
        }
        if (round < tries) {
            await sleep(1000 * round * round);
        }
    }
    throw new Error(`[state:unavailable] ${wsfunction} gave no answer after ${tries} tries (${last}): nothing answered `
        + 'without the server\'s word.');
}

/**
 * Ask the server about the current sitting (#173).
 *
 * @param {string} wsfunction The function.
 * @param {object} params Its parameters.
 * @returns {Promise<object>}
 */
async function askServer(wsfunction, params) {
    const answer = await askServerWith(wsfunction, params, callWs, (ms) => new Promise((resolve) => setTimeout(resolve, ms)));
    if (LEASE_FUNCTIONS.includes(wsfunction) && answer.reason === 'not-lease-holder') {
        // Not the sitting's state but the caller's: this execution does not hold it any more (#222).
        throw new Error(`[lease:lost] The server does not say where sitting ${params.attemptid} stands: execution `
            + `#${currentExecutionId} does not hold its lease any more. Nothing more answered.`);
    }
    return answer;
}

/**
 * The server's view of a sitting as the report keeps it (#176): what sitting_state said, when, and on which path.
 *
 * Kept apart from the worker's own counts (progress.answered): these are the server's numbers, never the worker's.
 *
 * @param {object} server sitting_state or sitting_bind.
 * @param {string} source Which call and moment it is from, e.g. "sitting_state:finish-page".
 * @returns {object}
 */
function serverEnd(server, source = '') {
    const s = server || {};
    return {at: new Date().toISOString(), source, found: Boolean(s.found), reason: s.reason || '', state: s.state || '',
        questionsattempted: Number(s.questionsattempted) || 0, slots: Number(s.slots) || 0,
        engineattemptid: Number(s.engineattemptid) || 0, qubaid: Number(s.qubaid) || 0};
}

/**
 * The tag a failure about the sitting's engine attempt carries (#173 AK09).
 *
 * A server that could not look the attempt up ("lookup-failed") has decided nothing about it: that is a transient
 * state, retried like one, not an identity problem held for a person.
 *
 * @param {string} reason The server's reason.
 * @returns {string} "[state:unavailable]" or "[identity:<reason>]".
 */
function identityTag(reason) {
    return ['lookup-failed', 'bind-write-unknown'].includes(reason) ? '[state:unavailable]' : `[identity:${reason}]`;
}

/**
 * Back into the sitting's engine attempt after an uncertain submission, without ever starting a new one (#173).
 *
 * The server is asked first: a sitting whose attempt is complete now is finished, one the server does not know is the
 * end of the execution — neither is "not stored". In progress: through the activity page, continuing that attempt.
 * A page that offers nothing to continue means it was completed in between; the server is asked once more.
 *
 * @param {object} page The page.
 * @param {object} job The claim.
 * @param {object} watch The sitting's watch (qubaid).
 * @param {object} recorder The recorder.
 * @param {object} deps askServer, gotoSettle, startAttempt (tests pass their own).
 * @returns {Promise<{finished: boolean, server: ?object, state: ?string, source: string}>}
 */
async function reenter(page, job, watch, recorder, deps = {}) {
    const ask = deps.askServer || askServer;
    const go = deps.gotoActivity || gotoActivity;
    const activity = `${BASE_URL}/mod/adaptivequiz/view.php?id=${job.quizcmid}`;
    const start = deps.startAttempt || ((...args) => startSitting(...args, async() => {
        await go(page, activity, Number(job.quizcmid));
        return false;
    }));
    const params = {attemptid: job.attemptid, qubaid: watch.qubaid};
    const first = await ask('local_catquizlab_sitting_state', params);
    if (!first.found) {
        throw new Error(`${identityTag(first.reason || 'unknown')} Before going back in, the server does not know this `
            + `sitting's attempt (${first.reason || 'no answer'}): nothing started, nothing answered.`);
    }
    if (first.state === 'complete') {
        return {finished: true, server: first, state: null, source: 'sitting_state:complete-before-reentry'};
    }
    if (first.state !== 'inprogress') {
        throw new Error(`[identity:state-${first.state}] Before going back in, engine attempt ${first.engineattemptid} is `
            + `${first.state}: nothing started, nothing answered.`);
    }
    await go(page, activity, Number(job.quizcmid));
    const state = await start(page, recorder, false);
    if (state !== NO_CONTINUE && state !== nav.STATE.FINISH) {
        return {finished: false, server: first, state, source: ''};
    }
    const now = await ask('local_catquizlab_sitting_state', params);
    if (now.found && now.state === 'complete') {
        return {finished: true, server: now, state: null, source: 'sitting_state:complete-at-reentry'};
    }
    // Same attempt, same usage, still in progress on the server — and a page without its Continue (#187, CLARA run
    // 135): that is the page's state, not another attempt's. A navigation failure, retried; an identity in doubt is
    // only what the server says it is.
    if (!now.found) {
        throw new Error(`${identityTag(now.reason || 'unknown')} Back at the activity, the server no longer knows this `
            + `sitting's attempt (${now.reason || 'no answer'}): nothing started, nothing answered.`);
    }
    throw new Error(`[nav:no-continue] Back at the activity, engine attempt ${first.engineattemptid} was in progress and `
        + `the page ${state === NO_CONTINUE ? 'offers none to continue' : 'shows a finish page'}; the server now: `
        + `${now.state} (usage ${now.qubaid || first.qubaid}, ${now.questionsattempted || 0} answered). Nothing started, `
        + 'nothing answered.');
}

/**
 * The reason code of a failure the worker itself recognised (#175); '' leaves it to the server.
 *
 * @param {string} message The failure.
 * @returns {string}
 */
function reasonOf(message) {
    const text = String(message || '');
    const tags = [['[guard:budget]', 'budget_violation'], ['[guard:noprogress]', 'no_progress'],
        ['[identity:', 'identity_mismatch'], ['[state:unavailable]', 'state_unavailable'], ['[lease:lost]', 'lease_lost']];
    for (const [tag, code] of tags) {
        if (text.includes(tag)) {
            return code;
        }
    }
    return '';
}

/**
 * Play one claimed attempt end to end and report the outcome.
 *
 * @param {object} browser The Puppeteer browser.
 * @param {object} job The claimed job (runid, attemptid, quizcmid, userid).
 * @returns {Promise<void>}
 */
async function playAttempt(browser, job) {
    const started = Date.now();

    // A context of its own per attempt. Sharing the browser's default context
    // carries the previous person's session into the next attempt, so the
    // second simulated person would have sat the test as the first — and the
    // only reason that did not happen is that the login page, already
    // authenticated, no longer offered a username field and the worker fell
    // over. An isolated context makes each attempt genuinely its own person.
    const context = typeof browser.createBrowserContext === 'function'
        ? await browser.createBrowserContext()
        : await browser.createIncognitoBrowserContext();
    const page = await context.newPage();
    page.setDefaultNavigationTimeout(NAV_TIMEOUT);
    let engineAttemptId = 0;
    let status = 'failed';
    let failure = '';
    let reason = '';
    // What this execution knows of its sitting's progress, and when it has to stop (#172, #173).
    const watch = new watchModule.SittingWatch({budget: Number(job.budget) || 0, budgetkind: job.budgetkind,
        expected: Number(job.expectedlength) || 0});

    // What the browser sees, kept for the attempt history and — on failure —
    // written out as screenshots, DOM and events (#107).
    const recorder = new nav.Recorder(page, {capture: CAPTURE});
    nav.acceptDialogs(page, recorder);
    // Every request of this sitting carries the execution's correlation id, so
    // that a server-side error can be found by it (#107, #110).
    // And which sitting and execution it is: the server's line for each
    // request names it, and the logs page filters by it (#110).
    currentTrace = traceHeaders(job);
    if (Object.keys(currentTrace).length > 0) {
        await page.setExtraHTTPHeaders(currentTrace);
    }
    if (FAULTS.length > 0) {
        // "endexecution" only in a sitting's first execution: the retry is what it is there to test.
        // "servererror" only there too; "resumeerror" only in the second: its first view of the activity fails on the
        // server, and the third execution goes on with the same engine attempt (#187 DoD02).
        await injectFaults(page, FAULTS.filter((fault) => (!['endexecution', 'servererror'].includes(fault.kind)
            || Number(job.execution) <= 1) && (fault.kind !== 'resumeerror' || Number(job.execution) === 2)));
    }
    let transport = null;
    let artefacts = null;
    // Every uncertain submission and what the server said about it (#134).
    const reconciliations = [];
    reopenings = [];
    currentAttemptId = job.attemptid;
    currentExecutionId = Number(job.executionid) || 0;
    leaseLost = 0;
    leaseFate = '';

    try {
        // A server that does not speak this worker's contract gets nothing played (#173): this worker would bind and
        // count by calls it does not have.
        if (Number(job.contract || 0) !== WORKER_CONTRACT) {
            throw new Error(`[state:unavailable] The server speaks worker contract ${Number(job.contract || 0)}, this `
                + `worker ${WORKER_CONTRACT}: nothing played. Update the plugin or start its own worker.`);
        }
        await login(page, job, recorder);
        await gotoActivity(page, `${BASE_URL}/mod/adaptivequiz/view.php?id=${job.quizcmid}`, Number(job.quizcmid));
        // Where the sitting stands before anything is clicked (#173): an engine attempt already complete is collected,
        // not started again — the activity would offer a new attempt, and a second attempt of the same person is a
        // second sitting. A server that cannot be asked, or an attempt that is not the sitting's, ends the execution
        // here, before any answer.
        const before = await askServer('local_catquizlab_sitting_state', {attemptid: job.attemptid});
        let state;
        let finishedOnServer = null;
        if (before.found && before.state === 'complete') {
            finishedOnServer = before;
            watch.begin({count: before.questionsattempted, qubaid: before.qubaid, engineattemptid: before.engineattemptid,
                slot: before.slots + 1, source: 'complete-before-start'});
            watch.serverend = serverEnd(before, 'sitting_state:complete-before-start');
            recorder.event('resume', `the engine attempt ${before.engineattemptid} is already complete `
                + `(${before.questionsattempted} answered): collected, not started again`);
            state = nav.STATE.FINISH;
        } else if (!before.found && before.reason !== 'no-engine-attempt') {
            throw new Error(`${identityTag(before.reason)} Before the start, the server does not know this sitting's `
                + `engine attempt (${before.reason}): nothing answered.`);
        } else {
            // A new attempt only where the sitting has none; one in progress is continued, never replaced (#173).
            state = await startSitting(page, recorder, !before.found, async() => {
                await gotoActivity(page, `${BASE_URL}/mod/adaptivequiz/view.php?id=${job.quizcmid}`, Number(job.quizcmid));
                return !(await askServer('local_catquizlab_sitting_state', {attemptid: job.attemptid})).found;
            });
            if (state === NO_CONTINUE) {
                const now = await askServer('local_catquizlab_sitting_state', {attemptid: job.attemptid});
                if (now.found && now.state === 'complete') {
                    finishedOnServer = now;
                    watch.begin({count: now.questionsattempted, qubaid: now.qubaid, engineattemptid: now.engineattemptid,
                        slot: now.slots + 1, source: 'complete-at-start'});
                    watch.serverend = serverEnd(now, 'sitting_state:complete-at-start');
                    state = nav.STATE.FINISH;
                } else if (!now.found) {
                    throw new Error(`${identityTag(now.reason || 'unknown')} The server had engine attempt `
                        + `${before.engineattemptid} in progress and now does not know it (${now.reason}): nothing `
                        + 'started, nothing answered.');
                } else {
                    // The attempt is the sitting's and in progress; the page did not offer it (#187): a navigation
                    // failure, retried — not an identity verdict that holds the sitting and pauses the run.
                    throw new Error(`[nav:no-continue] The server has engine attempt ${before.engineattemptid} in `
                        + `progress, the activity page offers none to continue (server now: ${now.state}): nothing `
                        + 'started, nothing answered.');
                }
            }
        }

        // The first question binds the attempt the browser is in to the sitting, or checks the binding, and gives
        // the count this execution goes on from (#173, CI e605b2e: a retry continues its engine attempt). The
        // question shown has to be the newest of that usage.
        let answeredCount = 0;
        if (state === nav.STATE.QUESTION) {
            const ref = await nav.withContextRetry(page, () => currentQuestionRef(page), 'read question', recorder);
            const bound = await askServer('local_catquizlab_sitting_bind', {attemptid: job.attemptid, qubaid: ref.qubaid,
                workerid: WORKER_ID, executionid: Number(job.executionid) || 0});
            if (FENCE_REASONS.includes(bound.fence)) {
                throw new Error(`[lease:lost] The server did not let execution ${Number(job.execution) || 0} `
                    + `(#${Number(job.executionid) || 0}) of sitting ${job.attemptid} bind usage ${ref.qubaid}: `
                    + `${bound.fence}. Nothing answered.`);
            }
            const start = watchModule.baselineFrom(bound);
            if (!start.ok || start.state !== 'inprogress') {
                throw new Error(`${identityTag(start.ok ? 'state-' + start.state : start.reason)} The question usage `
                    + `${ref.qubaid} slot ${ref.slot} is not this sitting's attempt in progress: `
                    + `${bound.reason || bound.state}; nothing answered.`);
            }
            if (ref.slot !== bound.slots) {
                throw new Error(`[identity:sequence] The page shows slot ${ref.slot} of usage ${ref.qubaid}; the server's `
                    + `newest is slot ${bound.slots} (${bound.questionsattempted} answered): nothing answered.`);
            }
            watch.begin({count: start.count, qubaid: bound.qubaid, engineattemptid: bound.engineattemptid, slot: ref.slot,
                source: bound.newly ? 'bound' : 'confirmed'});
            engineAttemptId = Number(bound.engineattemptid) || 0;
            if (start.count > 0) {
                recorder.event('resume', `the engine has ${start.count} answer(s) of an earlier execution: counted from there`);
            }
        }
        answeredCount = watch.answered;

        // Answer loop, driven by the state each click leads to: a question, the
        // finish page, or an error page — nothing in between (#100). It ends where
        // the sitting ends, or on evidence (#172): no fixed number of turns.
        let recoveries = 0;
        while (state === nav.STATE.QUESTION) {
            if (faultEndExecution) {
                faultEndExecution = false;
                throw new Error('Execution context was destroyed (injected fault: endexecution, after '
                    + `${watch.answered} answer(s)): the sitting goes back to the queue and its retry continues.`);
            }
            if (leaseLost === job.attemptid) {
                throw new Error(`[lease:lost] The server reports that sitting ${job.attemptid} is no longer this `
                    + `worker's: ${LEASE_FATES[leaseFate] || LEASE_FATES.requeued}; stopped after ${watch.answered} `
                    + 'answer(s) rather than answer into an attempt that is not this execution\'s any more.');
            }
            const {qubaid, slot} = await nav.withContextRetry(page, () => currentQuestionRef(page), 'read question', recorder);
            const seen = watch.see(qubaid, slot);
            answeredCount = watch.answered;
            if (seen === watchModule.SEEN.OTHER_USAGE || seen === watchModule.SEEN.BACKWARDS) {
                throw new Error(`[identity:${seen === watchModule.SEEN.OTHER_USAGE ? 'usage-changed' : 'sequence'}] `
                    + `The page shows usage ${qubaid} slot ${slot}; this execution is in usage ${watch.qubaid}, last slot `
                    + `${watch.lastslot}, ${watch.answered} answer(s): nothing more answered.`);
            }
            const why = watch.check();
            if (why !== '') {
                // Evidence before a verdict: the server's own word on the sitting.
                const server = await askServer('local_catquizlab_sitting_state', {attemptid: job.attemptid,
                    qubaid: watch.qubaid});
                watch.serverend = serverEnd(server, `sitting_state:guard-${why}`);
                if (server.found && server.state === 'complete') {
                    finishedOnServer = server;
                    state = nav.STATE.FINISH;
                    break;
                }
                if (why === 'budget') {
                    throw new Error(`[guard:budget] ${watch.answered} answer(s) confirmed and usage ${qubaid} presents `
                        + `slot ${slot}: one more answer than the run's pool of ${watch.budget} item(s) can hold. Server: `
                        + `${server.state || server.reason}, ${server.questionsattempted} answered, ${server.slots} `
                        + 'presented. Not answered.');
                }
                throw new Error(`[guard:noprogress] Usage ${qubaid} slot ${slot}: no progress after ${watch.laststalls} `
                    + `answer(s) that did not count, last progress at ${new Date(watch.lastprogressat).toISOString()}. `
                    + `Server: ${server.state || server.reason}, ${server.questionsattempted} answered, `
                    + `${server.slots} presented; the worker has ${watch.answered}.`);
            }
            const decision = await askOracle(() => callWs('local_catquizlab_oracle_answer', {
                runid: job.runid,
                // The page identifies a question by usage and slot; the browser
                // never sees a question id, so the server resolves it.
                questionid: 0,
                qubaid,
                slot,
                // The worker calls with its own token, so the server cannot
                // infer the simulated person from the logged-in user.
                attemptid: job.attemptid,
                // Only the lease holder is answered (#183): this worker, this execution.
                workerid: WORKER_ID,
                executionid: Number(job.executionid) || 0,
            }), (ms) => new Promise((resolve) => setTimeout(resolve, ms)), 4,
            // The lease lost while it holds: the refusal is taken as it is, and the loop ends as for any lost lease.
            () => leaseLost === job.attemptid);
            if (!decision.ready) {
                throw new Error(oracleRefusal(decision, qubaid, slot));
            }
            const answered = await nav.withContextRetry(page, () => answerQuestion(page, decision), 'answer', recorder);
            if (!answered) {
                throw new Error(`No answer option found for usage ${qubaid} slot ${slot}.`);
            }
            await recorder.snapshot();
            let result;
            try {
                result = await nav.clickAndSettle(page, SUBMIT_SELECTORS, QUESTION_SELECTORS, {
                    label: `submit answer ${answeredCount + 1}`,
                    timeout: NAV_TIMEOUT,
                    recorder,
                    context: {qubaid, slot, answered: answeredCount},
                });
            } catch (error) {
                if (!error.submit) {
                    throw error;
                }
                result = {clicked: true, state: null, submit: error.submit, error};
            }
            if (!result.clicked) {
                throw new Error(`No way to submit the answer to usage ${qubaid} slot ${slot} was found.`);
            }
            const kind = result.submit.class;
            if (kind === nav.SUBMIT.OK || kind === nav.SUBMIT.REDIRECT) {
                state = result.state;
                // Counted once the next page shows the engine moved on.
                watch.sent();
                if (state === nav.STATE.FINISH) {
                    watch.finished();
                }
                answeredCount = watch.answered;
                continue;
            }
            if (kind === nav.SUBMIT.MOODLE_ERROR_PAGE) {
                state = nav.STATE.ERROR;
                break;
            }
            if (!nav.UNCERTAIN.includes(kind) || recoveries >= MAX_RECOVERIES) {
                throw new Error(`${nav.describeSubmit(result.submit)}`
                    + (recoveries >= MAX_RECOVERIES ? ` (after ${recoveries} reconciliation(s))` : '')
                    + (result.error ? ` | ${result.error.message}` : ''));
            }

            // Uncertain: the answer may have been stored with only the response
            // lost, or not at all. The server knows; ask before going on (#134) —
            // about this sitting's own attempt and usage (#173), and a server that cannot be asked is not taken
            // for "missing".
            recoveries++;
            const server = await askServer('local_catquizlab_sitting_state', {attemptid: job.attemptid,
                qubaid: watch.qubaid});
            const verdict = nav.reconcile(answeredCount, server);
            // The session as well: a 404 or a redirect may be the login page.
            const sessionlost = /\/login\//.test(page.url());
            // Its life to the millisecond (#110 AK-CLARA-01): when the POST began, how long the browser waited for it,
            // when the server was asked — to be laid beside the server's request line and the engine's trace.
            const timing = submitTiming(result.submit);
            reconciliations.push({class: kind, verdict, answered: answeredCount, usage: qubaid, slot,
                ...timing,
                session: sessionlost ? 'lost' : 'kept',
                server: {state: server.state || '', questionsattempted: server.questionsattempted || 0,
                    slots: server.slots || 0, reason: server.reason || '', engineattemptid: server.engineattemptid || 0,
                    qubaid: server.qubaid || 0}});
            recorder.event('reconcile', `${nav.describeSubmit(result.submit)} → server ${server.state || server.reason}`
                + ` ${server.questionsattempted || 0}/${server.slots || 0} → ${verdict}`);
            if (verdict === 'finished') {
                finishedOnServer = server;
                watch.reconciled('stored');
                watch.serverend = serverEnd(server, 'sitting_state:reconciliation');
                answeredCount = watch.answered;
                state = nav.STATE.FINISH;
                break;
            }
            if (verdict === 'missing' || verdict === 'mismatch') {
                const tag = !server.found && server.reason && server.reason !== 'no-engine-attempt'
                    ? `[identity:${server.reason}]` : `[reconcile:${verdict}]`;
                throw new Error(`${nav.describeSubmit(result.submit)} ${tag} server: `
                    + `${server.state || server.reason}, ${server.questionsattempted || 0} answered, `
                    + `${server.slots || 0} presented; the worker had ${answeredCount}.`);
            }
            watch.reconciled(verdict);
            answeredCount = watch.answered;
            if (verdict === 'stored') {
                // The server took the answer: progress, verified (#172/#175, re-audit 07.12.2026). The bound is on
                // uncertain submissions in a row that the server did not confirm, not on all of an execution's: in the
                // 0.7.97 twenty-sitting campaign every one of three slow submits was stored (slots 723, 724, 725) and the
                // execution still ended "after 3 reconciliation(s)" — four times, and the sitting failed for good while
                // the server went on taking each answer. A server too slow is the load guard's to answer, not a lost
                // sitting's.
                recoveries = 0;
            }
            if (sessionlost) {
                await login(page, job, recorder);
            }
            // Back in through the activity page, to whatever the engine presents now: the next question when the
            // answer was stored, the same one again when it was not. Never the same answer twice — and never a new
            // attempt (#173, re-audit 27.11.2026): the uncertain answer can be stored after the check above, and if it
            // was the last one the engine has completed the attempt by now. The activity page then offers a new
            // attempt, and 0.7.84 clicked it. reenter() asks the server before it goes in and again when the page
            // has nothing to continue; complete is collected, not started again.
            const back = await reenter(page, job, watch, recorder);
            if (back.finished) {
                const stored = Number(back.server.questionsattempted) || 0;
                if (stored < answeredCount) {
                    throw new Error(`${nav.describeSubmit(result.submit)} [reconcile:mismatch] back in, the engine attempt `
                        + `is complete with ${stored} answer(s); the worker had ${answeredCount}.`);
                }
                if (verdict === 'notstored' && stored === answeredCount + 1) {
                    watch.reconciled('storedlate');
                    reconciliations.push({class: kind, verdict: 'storedlate', answered: answeredCount, usage: qubaid, slot,
                        ...timing, askedagainat: new Date().toISOString(), session: sessionlost ? 'lost' : 'kept',
                        server: {state: back.server.state || '', questionsattempted: stored,
                            slots: back.server.slots || 0, reason: back.server.reason || ''}});
                }
                recorder.event('reconcile', `back in: the engine completed the attempt with ${stored} answer(s) `
                    + 'meanwhile: collected, not started again');
                finishedOnServer = back.server;
                watch.serverend = serverEnd(back.server, back.source);
                answeredCount = watch.answered;
                state = nav.STATE.FINISH;
                break;
            }
            state = back.state;
            // Asked again once back in (CI d23b39c0, 50 workers on four cores: 9 and 1 executions failed on
            // [reconcile:mismatch]). A submission the browser gave up on can still be running on the server — queued
            // or holding the session — when the first question is asked: "not stored" then, stored a moment later.
            // Back in through the activity page means behind it (the session's lock), so the server's count now is
            // the one to go on: one more than the worker's is that late answer, counted once; anything else is a real
            // mismatch, and ends the execution as before. A server that does not know the sitting's attempt now
            // (missing, ambiguous, another usage) is not "not stored" (#173): the execution ends, nothing answered.
            if (state === nav.STATE.QUESTION && verdict === 'notstored') {
                const again = await askServer('local_catquizlab_sitting_state', {attemptid: job.attemptid,
                    qubaid: watch.qubaid});
                const late = nav.reconcileLate(answeredCount, again);
                if (late === 'storedlate') {
                    watch.reconciled(late);
                    answeredCount = watch.answered;
                    // Stored after all: verified progress, as above.
                    recoveries = 0;
                    reconciliations.push({class: kind, verdict: late, answered: answeredCount - 1, usage: qubaid, slot,
                        ...timing, askedagainat: new Date().toISOString(),
                        session: sessionlost ? 'lost' : 'kept',
                        server: {state: again.state || '', questionsattempted: again.questionsattempted || 0,
                            slots: again.slots || 0, reason: again.reason || ''}});
                    recorder.event('reconcile', `back in: server ${again.questionsattempted}/${again.slots} → ${late}`);
                } else if (late === 'unknown') {
                    throw new Error(`${nav.describeSubmit(result.submit)} [identity:${again.reason || 'unknown'}] back `
                        + `in, the server does not know this sitting's attempt (${again.reason || 'no answer'}); the `
                        + `worker had ${answeredCount}: nothing more answered.`);
                } else if (late === 'mismatch') {
                    throw new Error(`${nav.describeSubmit(result.submit)} [reconcile:mismatch] back in, server: `
                        + `${again.state || again.reason}, ${again.questionsattempted || 0} answered, `
                        + `${again.slots || 0} presented; the worker had ${answeredCount}.`);
                }
            }
        }

        if (state === nav.STATE.ERROR) {
            const detail = await describePage(page);
            throw new Error(`[submit:${nav.SUBMIT.MOODLE_ERROR_PAGE}] Moodle showed an error page after `
                + `${watch.answered} answer(s). ${detail}`);
        }

        // The engine attempt the report names is the one bound (#173). A finish page of another attempt is not
        // this sitting's end.
        if (finishedOnServer) {
            engineAttemptId = Number(finishedOnServer.engineattemptid) || engineAttemptId;
        } else {
            const shown = await readEngineAttemptId(page);
            if (shown > 0 && engineAttemptId > 0 && shown !== engineAttemptId) {
                throw new Error(`[identity:finish-page] The finish page is that of engine attempt ${shown}; this sitting's `
                    + `is ${engineAttemptId}.`);
            }
            engineAttemptId = engineAttemptId || shown;
        }
        answeredCount = watch.answered;

        // An attempt that answered nothing is not a finished attempt. Reporting
        // one as finished is how a run of empty attempts would look like a
        // completed experiment: the queue drains, every job reports success and
        // no trace is ever collected.
        if (answeredCount === 0) {
            const diagnosis = await collectZeroQuestionDiagnosis(page, engineAttemptId);
            throw new Error(
                'No question was presented; the attempt never started. ' + diagnosis
            );
        }

        // Only the activity's own finish page counts as finished — or the
        // server's word, where the response that would have shown it was lost.
        if (!finishedOnServer && !(await onFinishPage(page))) {
            const detail = await describePage(page);
            throw new Error(`Attempt did not reach the finish page after ${answeredCount} answer(s). ${detail}`);
        }
        // The finish page is the browser's word; the server's state decides (#173, #176 AK02, re-audit 27.11.2026).
        // Until 0.7.84 the regular end kept no server state at all — only the paths that asked the server did. Now
        // every end is confirmed: this sitting's attempt, complete, and its numbers are the server's in the report.
        if (!finishedOnServer) {
            const final = await askServer('local_catquizlab_sitting_state', {attemptid: job.attemptid,
                qubaid: watch.qubaid});
            watch.serverend = serverEnd(final, 'sitting_state:finish-page');
            const why = !final.found ? (final.reason || 'unknown')
                : (final.state !== 'complete' ? 'engine-not-complete'
                    : (engineAttemptId > 0 && Number(final.engineattemptid) !== engineAttemptId ? 'finish-page' : ''));
            if (why !== '') {
                throw new Error(`[identity:${why}] The finish page is shown; the server: ${final.state || final.reason}, `
                    + `engine attempt ${final.engineattemptid}, ${final.questionsattempted} answered, ${final.slots} `
                    + `presented. Not reported as finished.`);
            }
            engineAttemptId = Number(final.engineattemptid) || engineAttemptId;
        }
        status = 'finished';

        if (CAPTURE === 'all' && ARTEFACT_DIR) {
            artefacts = await saveArtefacts(recorder, job, null);
        }
    } catch (error) {
        failure = error.message;
        reason = reasonOf(failure);
        transport = error.transport || null;
        console.error(`Attempt ${job.attemptid} failed: ${error.message}`);

        // Screenshots, DOM and events of the moment it failed, in moodledata
        // (#107): structured log lines rarely say what the page showed.
        if (ARTEFACT_DIR) {
            artefacts = await saveArtefacts(recorder, job, error);
        }

        // The page said what went wrong and not where: a production site shows
        // no debug information, so "Division by zero" arrived without a file
        // or a line for two days. The server can replay the selection this
        // sitting was making and catch the exception itself.
        if (/Fehler|Error|error=/.test(String(error.message))) {
            try {
                const where = await callWs('local_catquizlab_diagnose_attempt', {attemptid: job.attemptid});
                // Where it failed stays on the server, which adds it to the failure when this is reported (#222).
                if (where && where.class) {
                    console.error(`Attempt ${job.attemptid}: the server's replay met ${where.class}; where is in its history.`);
                } else if (where && where.reason) {
                    console.error(`Attempt ${job.attemptid}: server replay: ${where.reason}.`);
                }
            } catch (diagnoseError) {
                failure += ` | (diagnosis unavailable: ${diagnoseError.message})`;
            }
        }
    } finally {
        await page.close();
        await context.close();
        const diagnosis = {browser: recorder.summary(), transport, artefacts, reconciliations, progress: watch.summary(),
            reopenings: reopenings.slice(-10)};
        const fullpath = writeFullDiagnosis(diagnosis, job);
        // A report that fails must not hide what it was reporting (#111): an
        // exception thrown here replaced the attempt's own failure, and only
        // the transport error was left. Both are said, and kept beside the
        // artefacts; the lease then expires and the retry is recorded.
        try {
            const reply = await callWs('local_catquizlab_job_complete', {
                // The reason travels with the report. Without it the server sees a
                // failed attempt and no explanation, and the retry count is all
                // anyone has to go on. Cut visibly if it is long (#111).
                message: failure ? fitMessage(failure) : '',
                attemptid: job.attemptid,
                status,
                runtimems: Date.now() - started,
                engineattemptid: engineAttemptId,
                // The browser's record for the attempt history (#100, #107).
                diagnostics: fitDiagnostics(diagnosis, DIAGNOSTICS_LIMIT, fullpath),
                // Who reports: a report from an execution that no longer holds
                // the sitting is kept, not applied (#133).
                workerid: WORKER_ID,
                // Why, as a code (#175): the server decides by it whether a retry can help.
                reason,
                // Which execution reports (#173): applied only while it holds the lease.
                executionid: Number(job.executionid) || 0,
            });
            // Fenced (#173): the server kept the report without applying it, and says what it did from its own state.
            if (reply && reply.fence) {
                console.error(`Sitting ${job.attemptid}: the report of execution #${Number(job.executionid) || 0} was not `
                    + `applied (${reply.fence}); the server ${reply.recovered ? 'did: ' + reply.recovered : 'left it as it is'}.`);
            }
        } catch (reportError) {
            const both = reportFailureMessage(job.attemptid, status, failure, reportError);
            console.error(both);
            keepUnreported(job, {status, failure, diagnosis: fitDiagnostics(diagnosis), report: reportError.message});
            throw new Error(both);
        }
        currentAttemptId = 0;
    }
}

/**
 * The faults to inject, from "lostresponse@3,lostrequest@5,slowresponse@7" (#134, #110, tests only).
 *
 * @param {string} spec The specification.
 * @returns {Array<{kind: string, at: number}>}
 */
function parseFaults(spec) {
    return String(spec || '').split(',').map((part) => part.trim()).filter((part) => part !== '')
        .map((part) => {
            const [kind, at] = part.split('@');
            return {kind, at: parseInt(at, 10)};
        })
        .filter((fault) => ['lostresponse', 'lostrequest', 'slowresponse', 'endexecution', 'notstored', 'servererror',
            'resumeerror'].includes(fault.kind) && fault.at > 0);
}

/**
 * Fail chosen answer submissions in the browser, at the request or at the response (#134, tests only).
 *
 * Through the DevTools Fetch domain: a request failed at its request stage
 * never reaches the server; one failed at its response stage has been
 * processed there, and only the browser does not learn of it. A slow response
 * has been processed too and is handed to the browser only after the worker
 * has given up waiting (navigation, then page state): the worker sees a
 * timeout, not a failure (#110).
 *
 * @param {object} page The Puppeteer page.
 * @param {Array<{kind: string, at: number}>} faults What to fail, by the number of the answer POST.
 * @returns {Promise<void>}
 */
async function injectFaults(page, faults) {
    const client = await page.createCDPSession();
    let posts = 0;
    let views = 0;
    await client.send('Fetch.enable', {patterns: [
        {urlPattern: '*/mod/adaptivequiz/attempt.php*', requestStage: 'Request'},
        {urlPattern: '*/mod/adaptivequiz/attempt.php*', requestStage: 'Response'},
        {urlPattern: '*/mod/adaptivequiz/view.php*', requestStage: 'Request'},
    ]});
    // A request the server itself fails, before it does anything (#187 DoD01/DoD02, tests only): the header asks the
    // lab's request hook of a test site for an HTTP 500 with an exception — a real server error with its primary line.
    const serverFault = (event) => client.send('Fetch.continueRequest', {requestId: event.requestId,
        headers: Object.entries(Object.assign({}, event.request.headers, {'X-CatQuizLab-Fault': 'servererror'}))
            .map(([name, value]) => ({name, value: String(value)}))}).catch(() => null);
    client.on('Fetch.requestPaused', async(event) => {
        const atresponse = event.responseStatusCode !== undefined || event.responseErrorReason !== undefined;
        let fail = false;
        let slow = false;
        if (/\/mod\/adaptivequiz\/view\.php/.test(event.request.url)) {
            views++;
            if (faults.some((fault) => fault.kind === 'resumeerror' && fault.at === views)) {
                console.error(`Injected fault: resumeerror at activity view ${views}`);
                await serverFault(event);
                return;
            }
            await client.send('Fetch.continueRequest', {requestId: event.requestId}).catch(() => null);
            return;
        }
        if (event.request.method === 'POST' && !atresponse
                && faults.some((fault) => fault.kind === 'servererror' && fault.at === posts + 1)) {
            posts++;
            console.error(`Injected fault: servererror at answer POST ${posts}`);
            await serverFault(event);
            return;
        }
        if (event.request.method === 'POST') {
            if (!atresponse) {
                posts++;
                // From answer N on, the answer never reaches the server and the browser is sent back to the question
                // (#175, tests only): the same question comes back after every answer, as if the server silently kept
                // none — a failure that a retry repeats.
                if (faults.some((fault) => fault.kind === 'notstored' && posts >= fault.at)) {
                    const cmid = (/(?:^|&)cmid=(\d+)/.exec(String(event.request.postData || ''))
                        || /[?&]cmid=(\d+)/.exec(page.url()) || [])[1] || '';
                    console.error(`Injected fault: notstored at answer POST ${posts}`);
                    await client.send('Fetch.fulfillRequest', {requestId: event.requestId, responseCode: 303,
                        responseHeaders: [{name: 'Location', value: `${BASE_URL}/mod/adaptivequiz/attempt.php?cmid=${cmid}`}],
                        body: ''}).catch(() => null);
                    return;
                }
                fail = faults.some((fault) => fault.kind === 'lostrequest' && fault.at === posts);
                if (faults.some((fault) => fault.kind === 'endexecution' && fault.at === posts)) {
                    // The POST never reaches the server, and the execution ends at the next question: the sitting
                    // is requeued and its retry continues the engine attempt (CI e605b2e).
                    fail = true;
                    faultEndExecution = true;
                }
            } else {
                fail = faults.some((fault) => fault.kind === 'lostresponse' && fault.at === posts);
                slow = faults.some((fault) => fault.kind === 'slowresponse' && fault.at === posts);
            }
        }
        if (slow) {
            // A response within the two waits is simply taken, late: only beyond both is it lost to the worker.
            const hold = 2 * NAV_TIMEOUT + 5000;
            console.error(`Injected fault: slowresponse at answer POST ${posts}, held ${hold} ms`);
            setTimeout(() => {
                // By now the worker has given up on it and moved on: there may be nothing left to continue.
                client.send('Fetch.continueResponse', {requestId: event.requestId}).catch(() => null);
            }, hold);
            return;
        }
        try {
            if (fail) {
                const kind = atresponse ? 'lostresponse' : (faultEndExecution ? 'endexecution' : 'lostrequest');
                console.error(`Injected fault: ${kind} at answer POST ${posts}`);
                await client.send('Fetch.failRequest', {requestId: event.requestId, errorReason: 'ConnectionReset'});
            } else if (atresponse) {
                await client.send('Fetch.continueResponse', {requestId: event.requestId});
            } else {
                await client.send('Fetch.continueRequest', {requestId: event.requestId});
            }
        } catch (error) {
            // The page may have moved on: nothing to continue.
        }
    });
}

/**
 * That a page is of the site the worker was started for: its password goes nowhere else.
 *
 * @param {string} url Where the browser is.
 * @param {string} base The site.
 * @returns {void}
 */
function requireOrigin(url, base) {
    const [here, site] = [new URL(url), new URL(base)];
    if (here.origin !== site.origin) {
        throw new Error(`[nav:foreign] The login led to ${here.origin}, not to ${site.origin}: nothing was entered.`);
    }
}

/**
 * Log in as the simulated user.
 *
 * Two modes are supported. In 'urltemplate' mode the worker navigates to a
 * pre-authenticated URL (the deployment's own key/SSO endpoint) with {userid}
 * substituted — nothing else is needed. Otherwise it uses the username/password
 * convention (a fixed rule maps a user id to a password in test setups).
 *
 * @param {object} page The Puppeteer page.
 * @param {number} userid The Moodle user id to log in as.
 * @param {string} username The username the server supplied for this job.
 * @returns {Promise<void>}
 */
async function login(page, job, recorder = null, base = BASE_URL) {
    const {userid, username, password} = job;
    if (LOGIN_MODE === 'urltemplate' && LOGIN_URL_TEMPLATE) {
        await gotoSettle(page, loginUrlFor(LOGIN_URL_TEMPLATE, userid));
        requireOrigin(page.url(), base);
        return;
    }

    const name = username || usernameFor(userid);
    if (!password) {
        throw new Error('The claim carried no password: the account of this sitting is not one of a simulated person.');
    }

    // Twice at most. Moodle answers "Invalid login" for a wrong password and
    // for a login token its session no longer holds. A second refusal is real
    // and reported.
    //
    // The transient refusals seen so far had another cause (CI 521b961,
    // 23.11.2026: the trace kept the POST, the password in it was empty):
    // Moodle's password toggle replaces the password field by a copy of its
    // HTML once its template has loaded, after the page's load event. A value
    // set before that is gone. So the form is waited for before it is filled.
    for (let round = 1; round <= 2; round++) {
        await gotoSettle(page, `${base}/login/index.php`);
        // Before anything is entered: the form is this site's, wherever a redirect may have led.
        requireOrigin(page.url(), base);
        const form = await loginFormReady(page);
        if (form === 'toggle missing' && recorder) {
            recorder.event('login-form', 'the password toggle did not appear within 20 s; filling anyway');
        }

        // No username field means a session is already open. With an isolated
        // context that should not happen, so it is reported rather than worked
        // around: silently continuing would run the test as whoever is logged in.
        if (!(await page.$('#username'))) {
            throw new Error('The login page offered no username field; a session is already open.');
        }

        // Set, not typed: typing appends to whatever the field holds — Moodle
        // refills the username after a failed login — and keystrokes follow
        // the focus, which the page's own script may move while they arrive.
        await page.$eval('#username', (el, value) => {
            el.value = value;
        }, name);
        await page.$eval('#password', (el, value) => {
            el.value = value;
        }, password);
        // Click and navigation together, and a navigation that does not come
        // is said, not swallowed (#100): it is recorded, and named in the
        // error should the login fail.
        const [navigation] = await Promise.allSettled([
            page.waitForNavigation({waitUntil: 'networkidle2', timeout: 30000}),
            clickFirst(page, ['#loginbtn', 'button[type="submit"]', 'input[type="submit"]']),
        ]);
        const stalled = navigation.status === 'rejected'
            ? (navigation.reason && navigation.reason.message) || 'no navigation'
            : '';
        if (stalled && recorder) {
            recorder.event('navigation-failed', `login: ${stalled}`);
        }

        // A failed login left the worker on the login page, where its start-attempt
        // selectors then matched the login button itself: it clicked away, found no
        // question and reported that the attempt never started. The real cause —
        // wrong credentials — never appeared anywhere.
        if (!page.url().includes('/login/')) {
            return;
        }
        const notice = await page.evaluate(() => {
            const el = document.querySelector('.loginerrors, .alert-danger, #loginerrormessage');
            return el ? el.innerText.trim() : '';
        });
        if (round === 1) {
            if (recorder) {
                recorder.event('login-retried', `${name}: ${notice || 'still on the login page'}`);
            }
            continue;
        }
        throw new Error(`Login as ${name} failed${notice ? ': ' + notice : '.'}`
            + (stalled ? ` (navigation after submit: ${stalled})` : ''));
    }
}

/**
 * Wait until Moodle's login form is in its final shape. Where the page sets up
 * the password toggle (core/togglesensitive, on by default since Moodle 4.3),
 * the toggle replaces the password field by a copy of its HTML once its
 * template has arrived — after the load event, and after "networkidle2" too
 * when the server is slow. A value set before that is lost and the login
 * refused with the right password.
 *
 * @param {object} page The Puppeteer page, on the login page.
 * @param {number} timeout Milliseconds to wait for the toggle.
 * @returns {Promise<string>} "toggle", "no toggle" or "toggle missing".
 */
async function loginFormReady(page, timeout = 20000) {
    const html = await page.content();
    if (!html.includes('core/togglesensitive')) {
        return 'no toggle';
    }
    return page.waitForSelector('.toggle-sensitive-wrapper #password', {timeout})
        .then(() => 'toggle', () => 'toggle missing');
}

/**
 * Click through to start / continue the adaptivequiz attempt.
 *
 * @param {object} page The Puppeteer page.
 * @param {object} recorder The recorder.
 * @param {boolean} mayStart Whether a new attempt may be started (only when the sitting has none, #173).
 * @returns {Promise<string>} The state reached, or NO_CONTINUE.
 */
async function startAttempt(page, recorder, mayStart = true) {
    // Already on a question (a resumed attempt): nothing to start.
    if (await hasQuestion(page)) {
        return nav.STATE.QUESTION;
    }
    const offer = await activityOffer(page);
    if (offer.error) {
        throw new Error(`${errorPageTag(offer.errorcode)} The activity page is Moodle's error page`
            + `${offer.errorcode ? ` (${offer.errorcode})` : ''}: ${offer.error}. Nothing clicked.`);
    }
    if (!offer.activity) {
        throw new Error(`[nav:not-activity-page] ${offer.url} is not the activity page: nothing clicked.`);
    }
    // An attempt in progress is the host's resume block (mod_adaptivequiz renderer resume_attempt(): Continue always,
    // the restart only where one more attempt is allowed, #187); a host without the block marks it by its restart
    // form. It is continued; a block that offers only the restart is said, never clicked: restarting would discard the
    // sitting's answers.
    if (offer.resume) {
        if (!offer.continue) {
            throw new Error('The activity page offers only to start the attempt again, not to continue it.');
        }
        if (recorder) {
            recorder.event('resume', `attempt in progress (${offer.resumestate || 'resumable'}): continued, not restarted`);
        }
        const result = await nav.clickAndSettle(page, [offer.continue], QUESTION_SELECTORS, {
            label: 'continue attempt', timeout: NAV_TIMEOUT, recorder,
        });
        if (!result.clicked) {
            throw new Error('[nav:no-continue] The Continue control of the resume block could not be clicked.');
        }
        return result.state;
    }
    // Where the sitting has an engine attempt, only that one is continued (#173, re-audit 27.11.2026): a page that
    // offers a new attempt instead, or none, means the attempt is no longer in progress — completed by an answer
    // stored late — and starting one would give the person a second attempt. The caller asks the server what became
    // of it.
    if (!mayStart) {
        return NO_CONTINUE;
    }
    if (!offer.start) {
        throw new Error('No way to start the attempt was found on the activity page.');
    }
    const result = await nav.clickAndSettle(page, [offer.start], QUESTION_SELECTORS, {
        label: 'start attempt', timeout: NAV_TIMEOUT, recorder,
    });
    if (!result.clicked) {
        throw new Error('No way to start the attempt was found on the activity page.');
    }
    return result.state;
}

/**
 * The tag of Moodle's error page on the activity page, by its error code (#187 AK01/AK04): a course module that is not
 * there, a permission that is missing — each repeats the same way whatever the load — told apart from any other.
 *
 * @param {string} errorcode Moodle's error code, '' when the page did not say it.
 * @returns {string}
 */
function errorPageTag(errorcode) {
    if (['invalidcoursemodule', 'invalidrecord', 'invalidrecordunknown', 'invalidcourseid', 'coursemodulenotfound']
        .includes(errorcode)) {
        return '[nav:invalid-cm]';
    }
    if (['nopermissions', 'requireloginerror', 'accessdenied', 'notenrolled', 'activityiscurrentlyhidden',
        'sitepolicynotagreed'].includes(errorcode)) {
        return '[nav:no-permission]';
    }
    return '[nav:error-page]';
}

/**
 * What the host's activity page offers, read from its markup (#187): never a generic submit button or primary link.
 *
 * @param {object} page The Puppeteer page.
 * @returns {Promise<object>} activity, error, resume, resumestate, continue, start (selectors), url.
 */
async function activityOffer(page) {
    return page.evaluate((restartform) => {
        const body = document.body;
        const title = document.title || '';
        const errorbox = document.querySelector('.errorbox, [data-rel="fatalerror"], #page-error, body.path-error');
        const error = errorbox || /^(Fehler|Error)\b/.test(title)
            ? ((errorbox && errorbox.textContent) || title).replace(/\s+/g, ' ').trim().slice(0, 200) || 'error page'
            : '';
        // Moodle's error code, from the page's "More information about this error" link or its debug line (#187): a
        // course module that is not there and a permission that is missing are told apart from any other error page.
        let errorcode = '';
        if (error) {
            const more = document.querySelector('a[href*="/error/"]');
            const fromlink = more ? (more.getAttribute('href') || '').split(/[?#]/)[0].split('/').pop() : '';
            const fromtext = ((body && body.textContent) || '').match(/Error code: ([a-z0-9_]+)/i);
            errorcode = /^[a-z0-9_]+$/i.test(fromlink) ? fromlink : (fromtext ? fromtext[1] : '');
        }
        const activity = Boolean(body && (body.id === 'page-mod-adaptivequiz-view'
            || location.pathname.endsWith('/mod/adaptivequiz/view.php')));
        const mark = (element, name) => {
            element.setAttribute('data-catquizlab-control', name);
            return `[data-catquizlab-control="${name}"]`;
        };
        // A matching page URL does not prove that a form or link targets this activity (#187): both pinned hosts render
        // attempt.php?cmid=…, in single_button with the query as hidden fields; the course module and the resume value
        // have to be this activity's and an allowed one, and a button with its own formaction is not taken.
        const cmid = new URL(location.href).searchParams.get('id');
        const attemptpath = location.pathname.replace(/view\.php$/, 'attempt.php');
        const formdata = (element, target) => {
            const form = element.tagName === 'FORM' ? element : null;
            const values = form ? new FormData(form) : new FormData();
            // Conflicting query and form values are not a trustworthy target.
            const param = (name) => {
                const all = [...target.searchParams.getAll(name), ...values.getAll(name)].map(String);
                return all.length && all.every((value) => value === all[0]) ? all[0] : all.length ? null : '';
            };
            return {cmid: param('cmid'), resume: param('resume')};
        };
        const valid = (element, allowed) => {
            try {
                const target = new URL(element.getAttribute(element.tagName === 'FORM' ? 'action' : 'href') || '', location.href);
                if (!cmid || target.origin !== location.origin || target.pathname !== attemptpath) {
                    return false;
                }
                const params = formdata(element, target);
                return params.cmid === cmid && allowed.includes(params.resume);
            } catch (error) {
                return false;
            }
        };
        const buttonOf = (form) => form.querySelector('button[type="submit"]:not([formaction]):not([formmethod]), '
            + 'input[type="submit"]:not([formaction]):not([formmethod])');
        const region = document.querySelector('[data-region="resume-attempt"]');
        const restart = document.querySelector(restartform);
        const scope = region || (restart ? document : null);
        let cont = null;
        if (scope) {
            for (const form of scope.querySelectorAll('form[action]')) {
                const button = buttonOf(form);
                if (button && !button.disabled && valid(form, ['', 'newquestion'])) {
                    cont = mark(button, 'continue');
                    break;
                }
            }
        }
        let start = null;
        if (!scope) {
            const main = document.querySelector('#region-main');
            if (main) {
                const link = Array.from(main.querySelectorAll('a.btn[href]')).find((candidate) => valid(candidate, ['']));
                const form = Array.from(main.querySelectorAll('form[action]')).find((candidate) =>
                    valid(candidate, ['']) && buttonOf(candidate) && !buttonOf(candidate).disabled);
                // Never use a generic #id_submitbutton, a restart form or an unrelated course module.
                if (link || form) {
                    start = mark(link || buttonOf(form), 'start');
                }
            }
        }
        return {activity, error, errorcode, resume: Boolean(scope), resumestate: region ? region.getAttribute('data-state') : '',
            continue: cont, start, url: location.href};
    }, RESTART_FORM);
}

/**
 * Whether a question is currently presented (any known layout).
 *
 * @param {object} page The Puppeteer page.
 * @returns {Promise<boolean>}
 */
async function hasQuestion(page) {
    return (await firstHandle(page, QUESTION_SELECTORS)) !== null;
}

/**
 * Read the Moodle question id of the presented item from the DOM.
 *
 * @param {object} page The Puppeteer page.
 * @returns {Promise<number>}
 */
/**
 * Whether the browser is on the activity's regular attempt-finished page.
 *
 * @param {object} page The Puppeteer page.
 * @returns {Promise<boolean>}
 */
async function onFinishPage(page) {
    if (page.url().includes('attemptfinished.php')) {
        return true;
    }

    // Some themes and versions land on the activity view with a summary rather
    // than on a separate page, so a completion marker there counts too.
    return page.evaluate(() => {
        const markers = ['.adaptivequiz-finished', '#adaptivequiz-finished', '.attempt-summary'];
        return markers.some((selector) => document.querySelector(selector) !== null);
    });
}

/**
 * A short description of where the browser stands, for a failure message.
 *
 * @param {object} page The Puppeteer page.
 * @returns {Promise<string>}
 */
async function describePage(page) {
    const title = await page.title().catch(() => '');

    const found = await page
        .evaluate(() => {
            const clean = (s) => (s || '').replace(/\s+/g, ' ').trim();

            // Moodle puts its navigation, its site name and its user menu
            // before the error, so the first 200 characters of the body were
            // reliably the parts nobody needed. The error itself lives in one
            // of these, and reporting "Zum Hauptinhalt Client01 Startseite…"
            // instead of it is why a failure said nothing about itself.
            const wheres = [
                '.errormessage',
                '.core-error-message',
                '#region-main .alert-danger',
                '#region-main .alert',
                '.notifyproblem',
                '.alert-danger',
            ];

            let message = '';
            for (const sel of wheres) {
                const el = document.querySelector(sel);
                if (el && clean(el.innerText)) {
                    message = clean(el.innerText);
                    break;
                }
            }

            // Moodle's debug block, where the site shows it: the exception
            // class and the line that threw are the two things that turn "an
            // error" into something anybody can act on.
            let debug = '';
            const debugel = document.querySelector('.notifytiny, [data-region="debug"], pre.notifytiny');
            if (debugel) {
                debug = clean(debugel.innerText).slice(0, 400);
            }

            let code = '';
            const codeel = document.querySelector('[data-errorcode], .errorcode');
            if (codeel) {
                code = clean(codeel.getAttribute('data-errorcode') || codeel.innerText);
            }

            const main = document.querySelector('#region-main') || document.body;

            return {
                message: message,
                debug: debug,
                code: code,
                // The main region rather than the whole body, so the fallback
                // is at least the part of the page that is about this page.
                body: clean(main.innerText).slice(0, 300),
            };
        })
        .catch(() => ({message: '', debug: '', code: '', body: ''}));

    // Anything that looks like a token goes, wherever it came from: an error
    // report is a thing people paste into issues.
    // The same name rule as every server log (#149), then whatever still looks like a token or an address.
    const redact = (s) => nav.sanitiseUrl(s || '')
        .replace(/\b[a-f0-9]{32}\b/gi, '(hidden)')
        .replace(/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi, '(hidden)');

    const parts = [`url=${redact(page.url())}`, `title="${title}"`];

    if (found.message) {
        parts.push(`error="${redact(found.message)}"`);
    }
    if (found.code) {
        parts.push(`errorcode="${redact(found.code)}"`);
    }
    if (found.debug) {
        parts.push(`debug="${redact(found.debug)}"`);
    }
    if (!found.message) {
        parts.push(`page="${redact(found.body)}"`);
    }

    return parts.join(' ');
}

async function currentQuestionRef(page) {
    const id = await page.evaluate((selectors) => {
        for (const sel of selectors) {
            const el = document.querySelector(sel);
            if (el && el.id) {
                return el.id;
            }
        }
        return '';
    }, QUESTION_SELECTORS);

    // Moodle renders question-{qubaid}-{slot}. Taking the first number out of
    // that and calling it a question id is what made every oracle call fail.
    const parts = String(id).match(/(\d+)\D+(\d+)/);

    return parts
        ? {qubaid: parseInt(parts[1], 10), slot: parseInt(parts[2], 10)}
        : {qubaid: 0, slot: 0};
}

async function currentQuestionId(page) {
    const id = await page.evaluate((selectors) => {
        for (const sel of selectors) {
            const el = document.querySelector(sel);
            if (el && el.id) {
                return el.id;
            }
        }
        return '';
    }, QUESTION_SELECTORS);
    return parseQuestionId(id);
}

/**
 * Click the option matching the oracle's decision.
 *
 * @param {object} page The Puppeteer page.
 * @param {object} decision The oracle response ({ready, choice, fraction}).
 * @returns {Promise<boolean>} Whether an option was clicked.
 */
async function answerQuestion(page, decision) {
    const options = await allHandles(page, RADIO_SELECTORS);
    if (options.length === 0) {
        return false;
    }
    const index = chooseOptionIndex(decision, options.length);
    await nav.safeClick(options[index]);
    // The click must have chosen the option. On Moodle 5.3 a click now and then
    // landed on the fixed footer instead (the page was still scrolling), the
    // option stayed unchosen, and "Submit answer" then sent an empty response:
    // the question was recorded as "gave up" and the sitting had one answer
    // less than it showed. Checked, and set directly if the click missed; a
    // question is never submitted without an answer.
    if (!(await options[index].evaluate((el) => el.checked))) {
        await options[index].evaluate((el) => {
            el.checked = true;
            el.dispatchEvent(new Event('input', {bubbles: true}));
            el.dispatchEvent(new Event('change', {bubbles: true}));
        });
    }
    if (!(await options[index].evaluate((el) => el.checked))) {
        throw new Error('The chosen answer could not be selected; nothing was submitted.');
    }
    return true;
}

/**
 * Read the adaptivequiz_attempt id from the finished attempt page/URL.
 *
 * @param {object} page The Puppeteer page.
 * @returns {Promise<number>}
 */
async function readEngineAttemptId(page) {
    return parseEngineAttemptId(page.url());
}

// How long to wait before a page that ended with a server error is opened again, in milliseconds. Opening a page changes
// nothing, and what makes Moodle fail on one is often over a moment later — an activity being added to the course does
// it (CLARA, 29.12.2026). Without this a passing error cost the sitting a try, and the run its streak.
const REOPEN_WAITS = (process.env.CATQUIZLAB_REOPEN_WAITS || '2,5,10,20').split(',')
    .map((seconds) => 1000 * Number(seconds)).filter((wait) => wait >= 0);
// The pages of this execution that failed on the server and were opened again (#216): one entry a page, reported with the
// diagnosis. An error the worker got over is still one the server sent; it was only a line on standard error before.
let reopenings = [];

// Moodle's own errors that say nothing about the page, only that it could not be built just now (#217): the lock for
// building the structure of a course was not given — to two pages at once while the cache directory is new or was purged,
// although nobody holds it. Moodle answers them with HTTP 404 like an error that stays, so the code on the page decides.
const PASSING_CODES = ['ex_unabletolock'];

/**
 * Moodle's error code of the page shown, or '' where it is no error page or does not say.
 *
 * @param {object} page The Puppeteer page.
 * @returns {Promise<string>}
 */
async function moodleErrorCode(page) {
    return page.evaluate(() => {
        if (!document.querySelector('.errorbox, [data-rel="fatalerror"], #page-error, body.path-error, .errorcode')) {
            return '';
        }
        const more = document.querySelector('.errorcode a[href*="/error/"], a[href*="/error/"]');
        const code = more ? (more.getAttribute('href') || '').split(/[?#]/)[0].split('/').pop() : '';
        return /^[a-z0-9_]+$/i.test(code) ? code : '';
    }).catch(() => '');
}

/**
 * Note that a page failed on the server and is opened again (#216), or that it is open now.
 *
 * @param {?object} entry What was noted about this page before, or null.
 * @param {string} url The page.
 * @param {number} status Its HTTP status.
 * @param {string} code Moodle's error code, or ''.
 * @returns {object} The entry.
 */
function noteFailedPage(entry, url, status, code) {
    if (!entry) {
        entry = {verdict: 'failed', path: new URL(url).pathname, statuses: [], code: '', waitedms: 0, opened: 0,
            firstat: new Date().toISOString()};
        reopenings.push(entry);
    }
    entry.statuses.push(status);
    entry.code = code || entry.code;
    entry.opened = entry.statuses.length;
    return entry;
}

/**
 * Start or continue the sitting, again where the attempt's page could not be built just now (#217).
 *
 * The page is not loaded again: what was clicked may have started an attempt or not. The activity page is opened anew,
 * the server is asked whether the sitting has an attempt, and only then is anything clicked.
 *
 * @param {object} page The Puppeteer page.
 * @param {object} recorder The recorder.
 * @param {boolean} mayStart Whether a new attempt may be started.
 * @param {Function} again Opens the activity page and says whether a new attempt may be started now.
 * @param {number[]} waits The waits before each further try.
 * @returns {Promise<string>} The state reached, or NO_CONTINUE.
 */
async function startSitting(page, recorder, mayStart, again, waits = REOPEN_WAITS) {
    let entry = null;
    for (let round = 0; ; round++) {
        const state = await startAttempt(page, recorder, mayStart);
        const code = state === nav.STATE.ERROR ? await moodleErrorCode(page) : '';
        if (!PASSING_CODES.includes(code)) {
            if (entry && state !== nav.STATE.ERROR) {
                Object.assign(entry, {verdict: 'reopened', opened: round + 1});
            }
            return state;
        }
        const status = await page.evaluate(() => (performance.getEntriesByType('navigation')[0] || {}).responseStatus || 0);
        entry = noteFailedPage(entry, page.url(), status, code);
        if (round >= waits.length) {
            return state;
        }
        entry.waitedms += waits[round];
        await new Promise((resolve) => setTimeout(resolve, waits[round]));
        mayStart = await again();
    }
}

/**
 * Navigate to a URL, again after an error that passes (HTTP 5xx, PASSING_CODES), and wait for the network to settle.
 *
 * @param {object} page The Puppeteer page.
 * @param {string} url The destination URL.
 * @param {number[]} waits The waits before each further try.
 * @returns {Promise<{status: number, url: string}>}
 */
async function gotoSettle(page, url, waits = REOPEN_WAITS) {
    let entry = null;
    for (let round = 0; ; round++) {
        try {
            const opened = await openOnce(page, url);
            if (entry) {
                Object.assign(entry, {verdict: 'reopened', opened: round + 1});
            }
            return opened;
        } catch (error) {
            const answered = Number((/^\[nav:http-(\d\d\d)\]/.exec(String(error.message)) || [])[1] || 0);
            const passes = answered >= 500 || PASSING_CODES.includes(error.moodlecode || '');
            if (passes) {
                entry = noteFailedPage(entry, url, answered, error.moodlecode || '');
            }
            if (round >= waits.length || !passes) {
                throw round === 0 ? error : new Error(`${error.message} Opened ${round + 1} times.`);
            }
            entry.waitedms += waits[round];
            console.error(`${error.message} Opened again in ${waits[round] / 1000} s.`);
            await new Promise((resolve) => setTimeout(resolve, waits[round]));
        }
    }
}

/**
 * Navigate to a URL and wait for the network to settle, tolerating slow idles.
 *
 * @param {object} page The Puppeteer page.
 * @param {string} url The destination URL.
 * @returns {Promise<{status: number, url: string}>}
 */
async function openOnce(page, url) {
    let firstError = null;
    let response = null;

    try {
        response = await page.goto(url, {waitUntil: 'networkidle2'});
    } catch (error) {
        firstError = error;
        try {
            response = await page.goto(url, {waitUntil: 'domcontentloaded'});
        } catch (second) {
            // Both swallowed, the page stayed wherever it was, and the next
            // step reported whatever it failed to find there. The symptom was
            // "no question was presented" on the dashboard — true, and three
            // steps away from the cause.
            throw new Error(`[nav:unreachable] Could not open ${url}: ${second.message}`
                + ` (first attempt: ${firstError.message})`);
        }
    }
    // The answer counts, not only where it landed (#187): an HTTP error with the right URL was taken as the page, and
    // the missing controls on Moodle's error page then as an attempt that was not there.
    const status = response ? response.status() : 0;
    const moodlecode = await moodleErrorCode(page);
    if (status >= 400 || PASSING_CODES.includes(moodlecode)) {
        throw Object.assign(new Error(`[nav:http-${status}] Opening ${url.split('?')[0]} answered HTTP ${status}`
            + (moodlecode ? ` (${moodlecode})` : '')
            + (firstError ? ` (first attempt: ${firstError.message})` : '') + '. Nothing clicked.'), {moodlecode});
    }

    // Arriving somewhere else is its own failure: a redirect to the login page
    // or the dashboard means the session or the permission is wrong, and
    // neither is visible from the page that comes next.
    const landed = page.url();
    const wanted = url.split('?')[0];
    // The login page is the session, not a page elsewhere (#187): said as such.
    if (!landed.startsWith(wanted) && /\/login\/(index\.php)?/.test(new URL(landed).pathname)
            && !/\/login\//.test(new URL(wanted).pathname)) {
        throw new Error(`[nav:login] Opening ${wanted} led to the login page: the session is gone or the user may not `
            + 'log in. Nothing clicked.');
    }
    if (!landed.startsWith(wanted)) {
        throw new Error(
            `[nav:elsewhere] Expected ${url} but landed on ${landed}`
            + (firstError ? ` (first attempt: ${firstError.message})` : '')
        );
    }
    return {status, url: landed};
}

/**
 * Open a sitting's activity page and make sure it is that page (#187): HTTP status, the course module, Moodle's error
 * page told apart — each its own navigation failure, none of them an attempt that is not there.
 *
 * @param {object} page The Puppeteer page.
 * @param {string} url The activity page (view.php?id=<cmid>).
 * @param {number} cmid The sitting's course module.
 * @returns {Promise<{status: number, url: string}>}
 */
async function gotoActivity(page, url, cmid) {
    const result = await gotoSettle(page, url);
    const landed = new URL(page.url());
    if (!landed.pathname.endsWith('/mod/adaptivequiz/view.php') || landed.searchParams.get('id') !== String(cmid)) {
        throw new Error(`[nav:elsewhere] Expected the activity page of course module ${cmid}, landed on `
            + `${landed.pathname}?id=${landed.searchParams.get('id') || ''}. Nothing clicked.`);
    }
    return result;
}

/**
 * Return the first element handle matching any of the selectors, or null.
 *
 * @param {object} page The Puppeteer page.
 * @param {string[]} selectors The selectors to try in order.
 * @returns {Promise<object|null>}
 */
async function firstHandle(page, selectors) {
    for (const selector of selectors) {
        const handle = await page.$(selector);
        if (handle) {
            return handle;
        }
    }
    return null;
}

/**
 * Return the handles of the first selector that matches any elements.
 *
 * @param {object} page The Puppeteer page.
 * @param {string[]} selectors The selectors to try in order.
 * @returns {Promise<object[]>}
 */
async function allHandles(page, selectors) {
    for (const selector of selectors) {
        const handles = await page.$$(selector);
        if (handles.length > 0) {
            return handles;
        }
    }
    return [];
}

/**
 * Click the first present element among the selectors.
 *
 * @param {object} page The Puppeteer page.
 * @param {string[]} selectors The selectors to try in order.
 * @returns {Promise<boolean>} Whether something was clicked.
 */
async function clickFirst(page, selectors) {
    const handle = await firstHandle(page, selectors);
    if (!handle) {
        return false;
    }
    await nav.safeClick(handle);
    return true;
}

/**
 * Write an execution's artefacts to moodledata (#107).
 *
 * @param {object} recorder The attempt's recorder.
 * @param {object} job The claimed job.
 * @param {?Error} error What went wrong, or null for a debug capture.
 * @returns {Promise<?object>} Where they went and what was written.
 */
async function saveArtefacts(recorder, job, error) {
    const relative = artefactPath(job);
    try {
        const files = await recorder.save(path.join(ARTEFACT_DIR, relative), {
            experimentid: job.experimentid || 0,
            runid: job.runid,
            attemptid: job.attemptid,
            execution: job.execution || 0,
            workerid: WORKER_ID,
            correlationid: job.correlationid || '',
        }, error);
        return {path: relative, files};
    } catch (saveError) {
        console.error(`Artefacts of attempt ${job.attemptid} could not be written: ${saveError.message}`);
        return {path: relative, files: [], error: saveError.message};
    }
}

// ---------------------------------------------------------------------------
// Pure helpers (no Puppeteer / no network) — exported for unit testing.
// ---------------------------------------------------------------------------

/**
 * Parse --key=value CLI arguments into a plain object.
 *
 * @param {string[]} argv The argument list (without node/script).
 * @returns {object}
 */
function parseArgs(argv) {
    return Object.fromEntries(
        (argv || [])
            .filter((a) => a.startsWith('--'))
            .map((a) => {
                const [k, ...v] = a.replace(/^--/, '').split('=');
                return [k, v.join('=') || true];
            })
    );
}

/**
 * Normalise a base URL by stripping trailing slashes.
 *
 * @param {string} value The raw base URL.
 * @returns {string}
 */
function normaliseBaseUrl(value) {
    return (value || '').replace(/\/+$/, '');
}

/**
 * Build the REST web-service URL for a function call.
 *
 * @param {string} baseUrl The Moodle wwwroot.
 * @param {string} token The web-service token.
 * @param {string} wsfunction The function name.
 * @param {object} params The function parameters.
 * @returns {string}
 */
/** @type {object} The trace headers of the sitting being played, sent with every web service call too. */
let currentTrace = {};

// Why the last claim handed nothing out, when the server refused this worker (not registered, stale, draining, another
// runtime: job_claim's "refusal"). A refused worker is not one that found the queue empty, and its log says so.
let lastRefusal = '';

// The claim refusals that end a worker at once: the server does not admit this process (job_claim). The others —
// busy, not yet, guard, held, empty, unsettled — are waited for as before.
const FINAL_REFUSALS = ['contract', 'unknown', 'stale', 'draining', 'runtime'];

/**
 * The reason a worker gives for ending after a claim that handed nothing out (#184 AK06, 16.12.2026).
 *
 * @param {Object|null} job The last answer of local_catquizlab_job_claim.
 * @returns {string} 'queue-empty', or 'refused-<refusal>' (a reason the heartbeat takes) when the server does not
 *     admit this worker.
 */
function claimEndReason(job) {
    const refusal = job && typeof job.refusal === 'string' ? job.refusal : '';
    return FINAL_REFUSALS.includes(refusal) ? `refused-${refusal}` : 'queue-empty';
}

/**
 * The headers that tie a request to its sitting on the server (#107, #110).
 *
 * @param {object} job The claimed job.
 * @returns {object} Header name to value; empty without a correlation id.
 */
function traceHeaders(job) {
    if (!job || !job.correlationid) {
        return {};
    }
    return {
        'X-CatQuizLab-Correlation': String(job.correlationid),
        // Sitting, try number and the execution's identity (#173, #176): a reset repeats try numbers, not identities.
        'X-CatQuizLab-Attempt': `${Number(job.attemptid) || 0}.${Number(job.execution) || 0}.${Number(job.executionid) || 0}`,
    };
}

function buildWsRequest(baseUrl, token, wsfunction, params, trace = {}) {
    // Everything in the body (#111): the parameters — a diagnosis can be tens
    // of kilobytes, which as a query string made the server answer 414 and the
    // report of a failure fail in turn — and the token, which in a URL ends up
    // in every access log. Moodle's REST server reads all of them from POST.
    const body = new URLSearchParams();
    body.set('wstoken', token);
    body.set('wsfunction', wsfunction);
    body.set('moodlewsrestformat', 'json');
    for (const [k, v] of Object.entries(params || {})) {
        body.set(k, String(v));
    }
    return {
        url: `${normaliseBaseUrl(baseUrl)}/webservice/rest/server.php`,
        body: body.toString(),
        headers: {'Content-Type': 'application/x-www-form-urlencoded', ...(trace || {})},
    };
}

/** @type {number} The largest diagnosis sent with a report, in bytes; larger ones are cut by structure. */
const DIAGNOSTICS_LIMIT = 60000;

/** @type {number} The longest failure message sent with a report, in characters. */
const MESSAGE_LIMIT = 4000;

/**
 * A failure message within the limit — cut visibly, never silently (#111).
 *
 * @param {string} message The message.
 * @param {number} limit The limit in characters.
 * @returns {string}
 */
function fitMessage(message, limit = MESSAGE_LIMIT) {
    const text = String(message || '');
    if (text.length <= limit) {
        return text;
    }
    const note = ` … [truncated: ${text.length - limit + 80} of ${text.length} characters cut; full text in the artefacts]`;
    return text.slice(0, limit - note.length) + note;
}

/**
 * A diagnosis within the limit, cut by its structure and saying so (#111).
 *
 * Cutting a JSON text at a byte count leaves a text that is not JSON, and the
 * server dropped the whole diagnosis: that is what the old slice did. Here the
 * long strings are shortened and the oldest browser events dropped until it
 * fits; what was cut is said in the diagnosis itself, and the full one is
 * written beside the artefacts, its path sent instead.
 *
 * @param {object} diagnosis The diagnosis.
 * @param {number} limit The limit in bytes.
 * @param {?string} fullpath Where the full diagnosis was written, if it was.
 * @returns {string} JSON, at most the limit long.
 */
function fitDiagnostics(diagnosis, limit = DIAGNOSTICS_LIMIT, fullpath = null) {
    const full = JSON.stringify(diagnosis);
    if (Buffer.byteLength(full) <= limit) {
        return full;
    }
    const copy = JSON.parse(full);
    const shorten = (value, max) => {
        if (typeof value === 'string') {
            return value.length > max ? value.slice(0, max) + ` … [${value.length - max} characters cut]` : value;
        }
        if (Array.isArray(value)) {
            return value.map((v) => shorten(v, max));
        }
        if (value && typeof value === 'object') {
            const out = {};
            for (const [k, v] of Object.entries(value)) {
                out[k] = shorten(v, max);
            }
            return out;
        }
        return value;
    };
    let fitted = copy;
    for (const max of [4000, 1000, 300, 100]) {
        fitted = shorten(copy, max);
        fitted.truncated = {originalbytes: Buffer.byteLength(full), limit, full: fullpath};
        // The oldest browser events go first: the last ones are nearest the failure.
        const events = fitted.browser && Array.isArray(fitted.browser.events) ? fitted.browser.events : null;
        while (Buffer.byteLength(JSON.stringify(fitted)) > limit && events && events.length > 20) {
            events.splice(0, Math.ceil(events.length / 4));
            fitted.truncated.eventsdropped = true;
        }
        if (Buffer.byteLength(JSON.stringify(fitted)) <= limit) {
            return JSON.stringify(fitted);
        }
    }
    // Still too large: the marker and the path, which always fit — and the
    // reconciled submissions, which the server records as rows of their own (#134).
    const kept = {truncated: {originalbytes: Buffer.byteLength(full), limit, full: fullpath, structure: 'dropped'}};
    const reconciliations = Array.isArray(diagnosis.reconciliations) ? diagnosis.reconciliations.slice(-10) : [];
    if (reconciliations.length > 0 && Buffer.byteLength(JSON.stringify({...kept, reconciliations})) <= limit) {
        kept.reconciliations = reconciliations;
    }
    const pages = Array.isArray(diagnosis.reopenings) ? diagnosis.reopenings.slice(-10) : [];
    if (pages.length > 0 && Buffer.byteLength(JSON.stringify({...kept, reopenings: pages})) <= limit) {
        kept.reopenings = pages;
    }
    return JSON.stringify(kept);
}

/**
 * When an uncertain submission began, how long the browser waited for it, and when the server was asked about it
 * (#110 AK-CLARA-01). Times as ISO 8601 with milliseconds, UTC.
 *
 * @param {object} submit The submission record of clickAndSettle (startedat, ms).
 * @param {number} [now] Epoch ms of the question to the server (default: now).
 * @returns {{postedat: string, waitedms: number, reconciledat: string}}
 */
function submitTiming(submit, now = Date.now()) {
    const record = submit || {};
    const started = Date.parse(record.startedat || '');
    const waited = record.ms === undefined || record.ms === null ? NaN : Number(record.ms);
    return {
        postedat: Number.isFinite(started) ? new Date(started).toISOString() : '',
        waitedms: Number.isFinite(waited) ? Math.round(waited) : -1,
        reconciledat: new Date(now).toISOString(),
    };
}

/**
 * Parse a numeric question id from a `.que` element id (e.g. "question-12-34").
 *
 * @param {string} elementId The element id.
 * @returns {number}
 */
function parseQuestionId(elementId) {
    if (!elementId) {
        return 0;
    }
    const match = String(elementId).match(/(\d+)/);
    return match ? parseInt(match[1], 10) : 0;
}

/**
 * Parse the engine attempt id from an attempt URL (attempt=N).
 *
 * @param {string} url The page URL.
 * @returns {number}
 */
function parseEngineAttemptId(url) {
    const match = String(url || '').match(/[?&]attempt=(\d+)/);
    return match ? parseInt(match[1], 10) : 0;
}

/**
 * The simulated user's username for a Moodle user id (naming convention).
 *
 * @param {number} userid The Moodle user id.
 * @returns {string}
 */
function usernameFor(userid) {
    return `catlab_user_${userid}`;
}

/**
 * Substitute the user id into a pre-authenticated login URL template.
 *
 * @param {string} template A URL with a {userid} placeholder.
 * @param {number} userid The Moodle user id.
 * @returns {string}
 */
function loginUrlFor(template, userid) {
    return String(template || '').replace(/\{userid\}/g, String(userid));
}

/**
 * Select the on-screen option index matching the oracle's decision.
 *
 * Questions are created single-select with answer shuffling disabled, so the
 * on-screen option order equals the definition order. For a polytomous item the
 * oracle returns an ordered category (choice >= 0), which is the index of the
 * graded option to select; for a dichotomous item (choice === -1) it returns the
 * score fraction, and the correct option is defined first.
 *
 * @param {object} decision The oracle response ({choice, fraction}).
 * @param {number} count The number of on-screen options.
 * @returns {number} The option index to click.
 */
function chooseOptionIndex(decision, count) {
    const choice = decision && typeof decision.choice === 'number' ? decision.choice : -1;
    const fraction = decision && typeof decision.fraction === 'number' ? decision.fraction : 0;

    if (choice >= 0) {
        // Polytomous: category k is the k-th option (definition order, no shuffle).
        return Math.max(0, Math.min(choice, count - 1));
    }
    // Dichotomous 1-of-N: the correct option is first (fraction 1.0 at index 0).
    return fraction >= 0.5 ? 0 : Math.min(1, count - 1);
}

/**
 * Offline self test: proves the toolchain works without touching Moodle.
 *
 * A smoke test that pointed the real worker at an unreachable host was not a
 * smoke test — it exercised the polling loop, hit DNS, and failed by design,
 * which told nobody anything about the toolchain. This checks what a toolchain
 * job can actually check: that the arguments parse, that the URL builder
 * produces a well-formed endpoint, and that Puppeteer loads and can start and
 * stop a browser. It claims no job and calls no web service.
 *
 * @returns {Promise<void>} Resolves when every check passed; rejects on the first failure.
 */
/**
 * What the page shows when no question appeared.
 *
 * Kept short on purpose: this ends up in a database column and in a list in the
 * interface, where a stack trace would push out the part that matters.
 *
 * @param {object} page The Puppeteer page.
 * @param {number} engineAttemptId The engine attempt, when one was read.
 * @returns {Promise<string>} A one-line diagnosis.
 */
async function collectZeroQuestionDiagnosis(page, engineAttemptId) {
    const parts = [];

    try {
        parts.push(`url=${page.url()}`);
        parts.push(`title=${(await page.title()).slice(0, 80)}`);

        // Moodle renders its own errors and notifications in known containers;
        // the generic body text is the fallback when neither is present.
        const message = await page.evaluate(() => {
            const selectors = [
                '.errormessage', '.alert-danger', '#region-main .alert',
                '.notifyproblem', '.core-error-message',
            ];
            for (const selector of selectors) {
                const node = document.querySelector(selector);
                if (node && node.innerText.trim()) {
                    return node.innerText.trim();
                }
            }
            const main = document.querySelector('#region-main') || document.body;
            return main.innerText.trim().slice(0, 400);
        });
        if (message) {
            parts.push(`page=${message.replace(/\s+/g, ' ').slice(0, 240)}`);
        }
    } catch (error) {
        parts.push(`diagnosis unavailable: ${error.message}`);
    }

    if (engineAttemptId) {
        parts.push(`engineattempt=${engineAttemptId}`);
    }

    return parts.join(' | ');
}

/**
 * Report in every few seconds while an attempt is being played.
 *
 * A claim and a completion are minutes apart, so without this a working worker
 * is silent for exactly as long as the timeout that declares it dead — and the
 * registry has to guess which it is. The returned stop flag is how a worker is
 * asked to finish and exit: ending the process instead would leave the claim it
 * holds with nobody to complete it.
 *
 * @param {number} attemptId The attempt being played, or 0 between jobs.
 * @param {string} state What the worker is doing.
 * @param {number} execution The execution's identity the claim handed out (#173); 0 between jobs.
 * @returns {object} A handle with stop() and shouldStop().
 */
function startHeartbeat(attemptId, state, execution = 0) {
    let asked = false;

    const beat = async() => {
        try {
            const reply = await callWs('local_catquizlab_worker_heartbeat', {
                workerid: WORKER_ID,
                attemptid: attemptId,
                state: state,
                // The lease renewed is only this execution's (#173).
                executionid: attemptId > 0 ? execution : 0,
            });
            if (reply && reply.stop) {
                asked = true;
            }
            // The sitting is no longer this worker's (#133): its lease ran out
            // and it went back to the queue. Playing on would put two browsers
            // into one attempt; the answer loop stops before its next answer.
            if (reply && reply.leaselost && attemptId > 0 && attemptId === currentAttemptId) {
                leaseLost = attemptId;
                leaseFate = reply.leasefate || '';
            }
        } catch (error) {
            // A missed heartbeat is not worth abandoning an attempt that is
            // halfway through: the next one is seconds away, and the lease is
            // generous enough to survive a few.
        }
    };

    beat();
    const timer = setInterval(beat, 20000);

    return {
        stop: () => clearInterval(timer),
        shouldStop: () => asked,
    };
}

/** @type {number} Milliseconds between two questions whether a held sitting may go on. */
const HOLD_STEP = 1000;

/** @type {number} Milliseconds a sitting is held at most: far beyond any change; the server opens a course by itself. */
const HOLD_LIMIT = 1800000;

/**
 * Ask the oracle, again after a pause while it refuses for a passing reason (contract 3, order of 01.12.2026 §2.3):
 * its lock held by another call, the server not reachable. At most ORACLE_TRIES times.
 *
 * @param {Function} ask Calls the oracle; resolves to its answer.
 * @param {Function} sleep Waits the given milliseconds.
 * @param {number} tries How often in all.
 * @param {Function} ended Whether to stop holding: the sitting is no longer this worker's.
 * @returns {Promise<object>} The last answer.
 */
async function askOracle(ask, sleep, tries = 4, ended = () => false) {
    let decision = await ask();
    let held = 0;
    for (let round = 1; decision && !decision.ready; round++) {
        if (decision.kind === 'hold') {
            // The course is being changed (contract 6, #217): this worker stays on its question, with nothing under way,
            // until the server answers. Its heartbeat goes on, and with it the lease. Not counted as a try.
            if (ended() || held >= HOLD_LIMIT) {
                return decision;
            }
            held += HOLD_STEP;
            await sleep(HOLD_STEP);
            round--;
        } else if (round < tries && decision.retryable) {
            await sleep(250 * round);
        } else {
            return decision;
        }
        decision = await ask();
    }
    return decision;
}

/**
 * The failure an oracle refusal ends the execution with, tagged by its kind so the server records its code (#173,
 * #175): a lost lease is no fault of the sitting, an identity in doubt is held, a server that kept refusing is
 * "state unavailable" — nothing answered on a guess.
 *
 * @param {object} decision The oracle's answer (refusal, kind).
 * @param {number} qubaid The usage.
 * @param {number} slot The slot.
 * @returns {string}
 */
function oracleRefusal(decision, qubaid, slot) {
    const what = `Oracle refused usage ${qubaid} slot ${slot}: ${decision.refusal || ''} (${decision.message || ''})`;
    switch (decision.kind) {
        case 'lease':
            return `[lease:lost] ${what}`;
        case 'transient':
        case 'hold':
            return `[state:unavailable] ${what}`;
        case 'identity':
            return `[identity:${decision.refusal}] ${what}`;
        default:
            return `Oracle not ready for usage ${qubaid} slot ${slot}: ${decision.message}`;
    }
}

/**
 * The staggered start's delay as given on the command line, in milliseconds.
 *
 * @param {*} value The argument's value.
 * @returns {number} Zero for none, or anything that is not a positive number; at most a day.
 */
function startDelayMs(value) {
    const ms = parseInt(value, 10);
    // The server holds the planned start and refuses a claim before it (#184): this delay only spares the first
    // requests. Capped at a day as a guard against a nonsense value, not at an hour any more.
    return Number.isFinite(ms) && ms > 0 ? Math.min(ms, 86400000) : 0;
}

/**
 * Wait for this worker's turn to begin, reporting in while it waits (#120).
 *
 * Workers started together took the server from no load to thousands of
 * requests a minute within seconds; each now begins a set interval after the
 * one before. A waiting worker reports as "waiting", so that it is neither
 * taken for dead nor for one that has nothing to do — and a stop asked of it
 * while it waits is granted at once: it holds no claim.
 *
 * @param {number} delayMs How long to wait.
 * @param {Function} beat Reports in; resolves to the web service's reply.
 * @param {Function} sleep Waits the given milliseconds.
 * @param {number} every How often to report, in milliseconds.
 * @returns {Promise<boolean>} False where the worker was asked to stop while waiting.
 */
async function waitForStart(delayMs, beat, sleep, every = 20000) {
    let left = delayMs;
    while (left > 0) {
        try {
            const reply = await beat();
            if (reply && reply.stop) {
                return false;
            }
        } catch (error) {
            // A missed report while waiting changes nothing: the next follows.
        }
        const step = Math.min(left, every);
        await sleep(step);
        left -= step;
    }
    return true;
}

/** The minimum Node version, semantically (#196): Puppeteer 26 is an ES module loaded through require(). */
const NODE_MIN = '22.12.0';

/**
 * Whether a Node version satisfies NODE_MIN, compared part by part — 22.11 has the major of 22.12 and fails.
 *
 * @param {string} version "v22.12.0" or "22.12.0".
 * @returns {boolean}
 */
function nodeOk(version) {
    const m = /^v?(\d+)\.(\d+)\.(\d+)/.exec(String(version || '').trim());
    if (!m) {
        return false;
    }
    const want = NODE_MIN.split('.').map(Number);
    for (let i = 0; i < 3; i++) {
        const have = Number(m[i + 1]);
        if (have !== want[i]) {
            return have > want[i];
        }
    }
    return true;
}

/**
 * Chrome's arguments. Without the sandbox by default: the worker runs as the web server's unprivileged account,
 * where Chrome's own sandbox usually cannot start (no user namespaces, no setuid helper) — a documented residual risk
 * (#196, docs/dev/worker-runtime.md). An installation whose account can run it sets CATQUIZLAB_CHROME_SANDBOX=1.
 *
 * @param {object} env The environment.
 * @returns {string[]}
 */
function chromeArgs(env = process.env) {
    return env.CATQUIZLAB_CHROME_SANDBOX === '1' ? [] : ['--no-sandbox'];
}

/**
 * The Puppeteer version this worker's manifest pins, and the one installed.
 *
 * @returns {{pinned: string, installed: string}}
 */
/**
 * Where Puppeteer is loaded from (re-audit rev2 16.12.2026, #196 AK02). With CATQUIZLAB_RUNTIME set — the launcher and
 * the installer's self-test set it to the node_modules of the runtime the server released — only from there: Node itself
 * looks beside the script first, and a node_modules next to run_attempt.js (a checkout, a test install, another version)
 * won over the released runtime while the self-test reported the runtime as intact. Without it (a checkout run by hand,
 * CI's own npm ci) Node's own lookup.
 *
 * @param {Object} env The environment.
 * @returns {{path: string, package: string, root: string, inRuntime: boolean}}
 */
function resolvePuppeteer(env = process.env) {
    const roots = String(env.CATQUIZLAB_RUNTIME || '').split(path.delimiter).filter(Boolean);
    const options = roots.length > 0 ? {paths: roots} : undefined;
    const real = fs.realpathSync(require.resolve('puppeteer', options));
    const pkg = fs.realpathSync(require.resolve('puppeteer/package.json', options));
    const inRuntime = roots.length === 0 || roots.some((root) => {
        try {
            return real.startsWith(fs.realpathSync(root) + path.sep);
        } catch (e) {
            return false;
        }
    });
    return {path: real, package: pkg, root: roots.join(path.delimiter), inRuntime};
}

/**
 * Puppeteer from the released runtime, or an error that says where it was found instead — never another copy.
 *
 * @param {Object} env The environment.
 * @returns {Object} The module.
 */
function loadPuppeteer(env = process.env) {
    const resolved = resolvePuppeteer(env);
    if (!resolved.inRuntime) {
        throw new Error(`puppeteer resolved outside the runtime: ${resolved.path} (CATQUIZLAB_RUNTIME ${resolved.root})`);
    }
    return require(resolved.path);
}

function puppeteerVersions(env = process.env) {
    let pinned = '';
    let installed = '';
    try {
        pinned = String(require('./package.json').dependencies.puppeteer || '');
    } catch (e) {
        pinned = '';
    }
    try {
        installed = String(JSON.parse(fs.readFileSync(resolvePuppeteer(env).package, 'utf8')).version || '');
    } catch (e) {
        installed = '';
    }
    return {pinned, installed};
}

async function selfTest() {
    const failures = [];
    const check = (label, condition) => {
        if (condition) {
            console.log(`ok   ${label}`);
        } else {
            failures.push(label);
            console.error(`FAIL ${label}`);
        }
    };

    // Which user, and with which paths. A self-test run by hand passes as the
    // interactive user and the same worker fails from cron as the web server
    // user, so the context has to be part of the output — otherwise the two
    // runs are indistinguishable in a report.
    console.log(`info user=${process.env.USER || process.env.LOGNAME || '(unset)'} uid=${typeof process.getuid === 'function' ? process.getuid() : '?'}`);
    console.log(`info HOME=${process.env.HOME || '(unset)'}`);
    console.log(`info PUPPETEER_CACHE_DIR=${process.env.PUPPETEER_CACHE_DIR || '(unset)'}`);
    console.log(`info XDG_CONFIG_HOME=${process.env.XDG_CONFIG_HOME || '(unset)'}`);

    check(`node >= ${NODE_MIN} (${process.versions.node})`, nodeOk(process.versions.node));
    const versions = puppeteerVersions();
    check(`puppeteer is the pinned ${versions.pinned} (installed ${versions.installed || 'none'})`,
        versions.pinned !== '' && versions.installed === versions.pinned);
    console.log(`info sandbox=${chromeArgs().includes('--no-sandbox') ? 'off' : 'on'}`);
    check('home is writable', (() => {
        // The failure this catches reads as EACCES on mkdir deep inside
        // Puppeteer, which looks like a plugin problem and is not.
        try {
            const home = process.env.HOME;
            if (!home) { return false; }
            fs.mkdirSync(home, {recursive: true});
            fs.accessSync(home, fs.constants.W_OK);
            return true;
        } catch (e) {
            return false;
        }
    })());
    check('fetch is available', typeof fetch === 'function');

    const parsed = parseArgs(['--base-url=http://example.test/moodle/', '--token=t', '--headless']);
    check('argument parsing', parsed['base-url'] === 'http://example.test/moodle/' && parsed.headless === true);
    check('base url normalisation', normaliseBaseUrl('http://x/moodle///') === 'http://x/moodle');

    const request = buildWsRequest('http://x/', 'tok', 'local_catquizlab_job_claim', {workerid: 'w1'});
    check('web service request', request.url === 'http://x/webservice/rest/server.php'
        && request.body.includes('wsfunction=local_catquizlab_job_claim'));

    check('start delay', startDelayMs('40000') === 40000 && startDelayMs('-5') === 0 && startDelayMs(undefined) === 0);
    check('dichotomous choice', chooseOptionIndex({fraction: 1.0, choice: -1}, 4) === 0);
    check('polytomous choice', chooseOptionIndex({fraction: 0.5, choice: 2}, 4) === 2);

    // The browser is what the old smoke test was really meant to prove: that
    // Puppeteer resolved and its Chromium download works on this runner.
    let puppeteer;
    try {
        const resolved = resolvePuppeteer();
        // What the installer compares with the runtime it prepares (runtime_installer::steps(), #196 AK02).
        console.log(`info puppeteer-resolved=${resolved.path}`);
        check(`puppeteer resolves inside the runtime (${resolved.root || 'CATQUIZLAB_RUNTIME not set'})`, resolved.inRuntime);
        puppeteer = loadPuppeteer();
        check('puppeteer loads', typeof puppeteer.launch === 'function');
    } catch (error) {
        check(`puppeteer loads (${error.message})`, false);
    }

    if (puppeteer && !args['no-browser']) {
        try {
            const browser = await puppeteer.launch({headless: true, args: chromeArgs()});
            const version = await browser.version();
            const executable = browser.process() ? browser.process().spawnfile : puppeteer.executablePath();
            await browser.close();
            console.log(`info browser-executable=${executable}`);
            check(`browser starts (${version})`, true);
        } catch (error) {
            check(`browser starts (${error.message})`, false);
        }
        // Whether Chrome's own sandbox could run here (re-audit 16.12.2026, #196 AK05): a probe, not a failure — the
        // operator decides with CATQUIZLAB_CHROME_SANDBOX=1 (docs/dev/worker-runtime.md, "Sandbox").
        if (chromeArgs().includes('--no-sandbox')) {
            try {
                const probe = await puppeteer.launch({headless: true, args: []});
                await probe.close();
                console.log('info sandbox available=yes (set CATQUIZLAB_CHROME_SANDBOX=1 to use it)');
            } catch (error) {
                console.log(`info sandbox available=no (${String(error.message).split('\n')[0].slice(0, 160)})`);
            }
        }
    }

    if (failures.length > 0) {
        throw new Error(`Self test failed: ${failures.join(', ')}`);
    }
    console.log('Worker self test passed; no Moodle instance was contacted.');
}

/**
 * Report a claimed sitting that was not played at all, so that it goes back now (#184).
 *
 * @param {object} job The claim.
 * @param {string} message Why.
 * @returns {Promise<void>}
 */
async function reportUnplayed(job, message) {
    try {
        await callWs('local_catquizlab_job_complete', {
            message: fitMessage(message),
            attemptid: job.attemptid,
            status: 'failed',
            runtimems: 0,
            engineattemptid: 0,
            diagnostics: '{}',
            workerid: WORKER_ID,
            reason: reasonOf(message),
            executionid: Number(job.executionid) || 0,
        });
    } catch (error) {
        // Not reported: the lease runs out and the sitting is handed out again; said here, where it is seen.
        console.error(`Worker ${WORKER_ID}: the unplayed sitting ${job.attemptid} could not be reported: ${error.message}`);
    }
}

/**
 * Main polling loop: claim and play attempts until the queue is empty or the
 * job budget is exhausted.
 *
 * @returns {Promise<void>}
 */
async function main() {
    // From the released runtime only (#196 AK02): a copy beside the script is refused, not used.
    const puppeteer = loadPuppeteer();
    // The browser is started when there is a sitting to play, not before (#184, re-audit 05.12.2026): a worker waiting
    // for its planned start, or finding nothing claimable, holds no browser — 250 workers live and 19 sittings in play
    // were 250 browsers. Started once, kept for the following sittings, closed when the worker ends.
    let browser = null;
    const ownBrowser = async() => {
        if (!browser) {
            browser = await puppeteer.launch({headless: true, args: chromeArgs(),
                protocolTimeout: PROTOCOL_TIMEOUT_S * 1000});
        }
        return browser;
    };

    // Say so, before claiming anything. Everything above this line has now
    // happened: Node ran, Puppeteer loaded, and the web service
    // answered. Moodle's launcher waits for exactly this, because a
    // backgrounded shell command returning tells it none of those things — and
    // reporting "1 worker started" on that basis is what put "workers: 1"
    // beside "250 claimable, 0 in progress".
    //
    // A failure here is fatal on purpose: a worker that cannot reach Moodle has
    // nothing to do, and one that stays up anyway holds a slot for nothing.
    const begin = await beginWork(callWs, WORKER_ID, START_DELAY_MS, (ms) => new Promise((resolve) => setTimeout(resolve, ms)));

    let played = 0;

    // Why this worker stopped. "finished; played 1 attempt(s)" with 250 waiting
    // is alarming or entirely routine depending on the reason, and the log said
    // nothing either way.
    let reason = 'queue-empty';

    try {
        for (;;) {
            if (!begin) {
                console.log(`Worker ${WORKER_ID} was asked to stop while waiting for its start.`);
                reason = 'stop-requested';
                break;
            }
            if (MAX_JOBS > 0 && played >= MAX_JOBS) {
                reason = 'max-jobs';
                break;
            }
            const job = await claimJob();
            if (!job) {
                reason = lastRefusal || 'queue-empty';
                break;
            }

            // Reports every few seconds for as long as this attempt takes, and
            // carries back whether somebody has asked this worker to stop.
            let own;
            try {
                own = await ownBrowser();
            } catch (error) {
                // Claimed, and no browser to play it in: the sitting goes back at once as a technical failure — retried
                // like one, nothing of it played — instead of waiting for its lease to run out.
                await reportUnplayed(job, `[state:unavailable] The worker's browser did not start: ${error.message}. `
                    + 'Nothing played.');
                throw error;
            }
            const heart = startHeartbeat(job.attemptid, 'working', Number(job.executionid) || 0);
            try {
                await playAttempt(own, job);
            } finally {
                heart.stop();
            }
            played++;

            if (heart.shouldStop()) {
                // Asked to stop while playing: the attempt was finished and
                // reported first. Stopping any earlier would leave a claim
                // behind, which is the state the whole lease mechanism exists
                // to prevent.
                console.log(`Worker ${WORKER_ID} was asked to stop; finishing after this attempt.`);
                reason = 'stop-requested';
                break;
            }
        }
    } catch (error) {
        reason = 'fatal-error';
        throw error;
    } finally {
        if (browser) {
            await browser.close();
        }
    }

    // The slot goes back deliberately rather than by timing out: a worker that
    // ended normally should not hold a place for the length of the heartbeat
    // timeout, and a crashed one should not look like this.
    try {
        // The reason travels with the last report. Without it the server saw
        // "stopping" and started a replacement whatever the cause — including
        // for a worker it had itself just asked to stop.
        await callWs('local_catquizlab_worker_heartbeat', {
            workerid: WORKER_ID,
            attemptid: 0,
            state: 'stopping',
            reason: reason,
        });
    } catch (error) {
        // Nothing to do about it here; the reaper will notice in its own time.
    }

    console.log(`Worker ${WORKER_ID} finished; played ${played} attempt(s); reason=${reason}.`);
}

if (require.main === module) {
    if (!SELF_TEST && !nodeOk(process.versions.node)) {
        // Refused before anything is claimed: a worker that dies on loading Puppeteer would look like a served queue.
        console.error(`Worker needs Node ${NODE_MIN} or newer; this is ${process.versions.node}.`);
        process.exit(1);
    }
    const entry = SELF_TEST ? selfTest : main;
    entry().catch(async (error) => {
        console.error(error);

        // Hand the slot back before dying. A worker that crashed — as this one
        // did on a web service error — kept its slot until its heartbeat
        // lapsed five minutes later, during which the page said "1 worker
        // running", the pipeline said "all-slots-busy", and nothing ran.
        if (!SELF_TEST) {
            try {
                await callWs('local_catquizlab_worker_heartbeat', {
                    workerid: WORKER_ID,
                    attemptid: 0,
                    state: 'stopping',
                    reason: 'fatal-error',
                });
                console.error(`Worker ${WORKER_ID} released its slot after a fatal error.`);
            } catch (reportError) {
                // The web service is the thing that just failed, so this may
                // fail too. The registry's own check for a vanished process
                // covers what this cannot.
                console.error(`Worker ${WORKER_ID} could not release its slot: ${reportError.message}`);
            }
        }

        process.exit(1);
    });
}

/**
 * The directory of one execution's artefacts, below the artefact root.
 *
 * @param {object} job The claimed job.
 * @returns {string}
 */
/**
 * Write the full diagnosis beside the artefacts when it is larger than a report carries (#111).
 *
 * @param {object} diagnosis The diagnosis.
 * @param {object} job The job.
 * @returns {?string} The path relative to the artefact root, or null.
 */
function writeFullDiagnosis(diagnosis, job) {
    const text = JSON.stringify(diagnosis, null, 1);
    if (Buffer.byteLength(text) <= DIAGNOSTICS_LIMIT || !ARTEFACT_DIR) {
        return null;
    }
    try {
        const relative = path.join(artefactPath(job), 'diagnosis-full.json');
        fs.mkdirSync(path.dirname(path.join(ARTEFACT_DIR, relative)), {recursive: true});
        fs.writeFileSync(path.join(ARTEFACT_DIR, relative), text);
        return relative;
    } catch (error) {
        console.error(`The full diagnosis of attempt ${job.attemptid} could not be written: ${error.message}`);
        return null;
    }
}

/**
 * What to say when the report of an attempt fails: the attempt's own outcome first.
 *
 * @param {number} attemptid The attempt.
 * @param {string} status Its outcome.
 * @param {string} failure Its failure, if it failed.
 * @param {Error} reportError Why the report failed.
 * @returns {string}
 */
function reportFailureMessage(attemptid, status, failure, reportError) {
    return `Attempt ${attemptid} ${status}${failure ? ': ' + failure : ''} — and its report to Moodle failed: `
        + `${reportError && reportError.message ? reportError.message : String(reportError)}`;
}

/**
 * Keep an outcome that could not be reported, beside the attempt's artefacts.
 *
 * @param {object} job The job.
 * @param {object} record What was to be reported, and why it was not.
 * @returns {void}
 */
function keepUnreported(job, record) {
    if (!ARTEFACT_DIR) {
        return;
    }
    try {
        const file = path.join(ARTEFACT_DIR, artefactPath(job), 'report-failed.json');
        fs.mkdirSync(path.dirname(file), {recursive: true});
        fs.writeFileSync(file, JSON.stringify(record, null, 1));
    } catch (error) {
        console.error(`The unreported outcome of attempt ${job.attemptid} could not be kept: ${error.message}`);
    }
}

function artefactPath(job) {
    // Integers only: the ids come from the server's job, and a path segment must never be more than a number.
    const id = (value) => Math.max(0, Number.parseInt(value, 10) || 0);
    return [
        `experiment-${id(job.experimentid)}`,
        `run-${id(job.runid)}`,
        `attempt-${id(job.attemptid)}`,
        `execution-${id(job.execution)}`,
    ].join('/');
}

/**
 * What a failed web service call can say about itself, without its token.
 *
 * @param {string} wsfunction The function called.
 * @param {string} url The URL called.
 * @param {Error} error What fetch threw.
 * @param {number} elapsedms How long it took.
 * @param {number} status The HTTP status, 0 when there was no response.
 * @param {object} who workerid and attemptid.
 * @returns {{message: string, detail: object}}
 */
function describeTransportError(wsfunction, url, error, elapsedms, status, who) {
    const cause = (error && error.cause) || {};
    const code = cause.code || (error && error.code) || '';
    let where = '';
    try {
        const parsed = new URL(url);
        where = `${parsed.origin}${parsed.pathname}`;
    } catch (parseError) {
        where = '(unparseable URL)';
    }
    const detail = {
        wsfunction,
        url: where,
        status,
        error: error ? error.message : '',
        code,
        cause: cause.message || '',
        elapsedms,
        workerid: who.workerid || '',
        attemptid: who.attemptid || 0,
    };
    const parts = [`${wsfunction} failed after ${elapsedms} ms`, `at ${where}`];
    if (status) {
        parts.push(`HTTP ${status}`);
    }
    if (code) {
        parts.push(code);
    }
    parts.push(`: ${detail.error}${detail.cause ? ` (${detail.cause})` : ''}`);
    return {message: parts.join(' '), detail};
}

/**
 * The handshake, then the staggered start (#120): "starting" at once, then "waiting" until this worker's turn.
 *
 * The handshake comes first, before any wait: Moodle's launcher waits for it to count a worker as started, and a
 * worker that slept first would be counted as failed to start for as long as its delay. A failing handshake is
 * thrown — a worker that cannot reach Moodle has nothing to do.
 *
 * @param {Function} ws The web service call (name, params) => Promise.
 * @param {string} workerid This worker.
 * @param {number} delayms Its start delay.
 * @param {Function} sleep (ms) => Promise.
 * @returns {Promise<boolean>} Whether to begin; false when asked to stop while waiting.
 */
async function beginWork(ws, workerid, delayms, sleep) {
    await ws('local_catquizlab_worker_heartbeat', {workerid: workerid, attemptid: 0, state: 'starting'});
    if (delayms <= 0) {
        return true;
    }
    console.log(`Worker ${workerid} waits ${Math.round(delayms / 1000)} s for its staggered start.`);
    return waitForStart(
        delayms,
        () => ws('local_catquizlab_worker_heartbeat', {workerid: workerid, attemptid: 0, state: 'waiting'}),
        sleep
    );
}

module.exports = {
    NODE_MIN,
    nodeOk,
    chromeArgs,
    requireOrigin,
    puppeteerVersions,
    resolvePuppeteer,
    loadPuppeteer,
    beginWork,
    claimEndReason,
    globalHold,
    login,
    loginFormReady,
    startAttempt,
    describeTransportError,
    closedConnection,
    postWs,
    RESEND_MARK,
    WS_RESENDABLE,
    artefactPath,
    selfTest,
    parseArgs,
    parseFaults,
    startDelayMs,
    waitForStart,
    askOracle,
    oracleRefusal,
    normaliseBaseUrl,
    buildWsRequest,
    traceHeaders,
    reportFailureMessage,
    identityTag,
    fitDiagnostics,
    fitMessage,
    DIAGNOSTICS_LIMIT,
    parseQuestionId,
    parseEngineAttemptId,
    usernameFor,
    loginUrlFor,
    errorPageTag,
    chooseOptionIndex,
    nextIdleWait,
    submitTiming,
    askServerWith,
    reasonOf,
    serverEnd,
    reenter,
    gotoActivity,
    gotoSettle,
    startSitting,
    pageReopenings: () => reopenings,
    injectFaults,
    activityOffer,
    NO_CONTINUE,
    FENCE_REASONS,
    WORKER_CONTRACT,
};
