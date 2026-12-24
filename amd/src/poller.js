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
 * One poll at a time (#199 AK06): the schedule of the operations view's live updates, without the page.
 *
 * The view used to poll on a fixed two-second interval. A slow answer did not hold the next request back, so requests
 * overlapped on a server that was slow already, and an older answer arriving after a newer one put the older state on
 * the page. Two visibility listeners asked twice on every return to the tab. Here the next request is planned only
 * when the one before has ended; an answer is used only when it is the answer to the latest request of the scope still
 * shown; failures back off; a hidden tab is not polled; a settled scope (nothing in play) is asked less often, with its
 * last revision, and the server answers "unchanged" without computing the view again.
 *
 * Pure: the clock, the timers, the request and the page are given. livestatus.js is its one user; the worker's tests
 * read this file as it is (worker/test/livestatus_poller.test.js).
 *
 * @module     local_catquizlab/poller
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Make a poller.
 *
 * @param {object} o What the poller is given.
 * @param {function(object): Promise<object>} o.request Ask the server: given {scope, revision}, resolves to its answer.
 * @param {function(object): void} o.apply Put an answer on the page (not called for "unchanged").
 * @param {function(object): void} [o.unchanged] Told of an answer "unchanged": what it says beside the scope.
 * @param {function(number): void} o.failed Say that a poll failed (given the number of failures in a row).
 * @param {function(): boolean} o.hidden Whether the page is hidden.
 * @param {function(): number} o.now The clock, in milliseconds.
 * @param {function(function, number): *} o.setTimer Plan a call.
 * @param {function(*): void} o.clearTimer Cancel a planned call.
 * @param {number} [o.interval=2000] Between polls while something is in play.
 * @param {number} [o.settled=30000] Between polls of a settled scope.
 * @param {number} [o.maxBackoff=60000] The longest wait after failures.
 * @param {number} [o.maxFailures=3] Failures in a row after which polling stops (and is resumed by start()).
 * @param {number} [o.maxIdle=1800000] Polling stops after this long since start().
 * @returns {object} start(), stop(), visible(), setScope(scope, known) and state() (for tests and the page); known: the
 *     revision the page was drawn at, where its scope was settled.
 */
export const createPoller = (o) => {
    const interval = o.interval || 2000;
    const settled = o.settled || 30000;
    const maxBackoff = o.maxBackoff || 60000;
    const maxFailures = o.maxFailures || 3;
    const maxIdle = o.maxIdle || 30 * 60 * 1000;
    let timer = null;
    let running = false;
    let inflight = false;
    // The number of the latest request: an answer to an earlier one is stale.
    let latest = 0;
    let scope = {};
    let scopekey = '';
    let revision = '';
    let failures = 0;
    let startedat = 0;
    let quiet = false;
    const counts = {requests: 0, applied: 0, unchanged: 0, stale: 0, overlapped: 0};

    const plan = (delay) => {
        if (timer !== null) {
            o.clearTimer(timer);
        }
        timer = o.setTimer(tick, delay);
    };

    // An answer that is still asked for: its revision kept, and the page told what it says.
    const take = (answer) => {
        failures = 0;
        revision = String(answer.revision || '');
        quiet = !!answer.settled;
        if (!answer.unchanged) {
            counts.applied++;
            o.apply(answer);
            return;
        }
        counts.unchanged++;
        if (o.unchanged) {
            o.unchanged(answer);
        }
    };

    const tick = async() => {
        timer = null;
        if (!running || o.hidden()) {
            // A hidden page is resumed by visible().
            return;
        }
        if (o.now() - startedat > maxIdle) {
            stop();
            return;
        }
        if (inflight) {
            // The answer still out plans the next poll when it comes.
            counts.overlapped++;
            return;
        }
        inflight = true;
        const mine = ++latest;
        const asked = scopekey;
        counts.requests++;
        let delay = interval;
        let stopping = false;
        try {
            const answer = await o.request({scope, revision: quiet ? revision : ''});
            if (mine !== latest || asked !== scopekey || !running) {
                // Asked for a scope or a moment that is gone: not shown, and the current scope asked at once.
                counts.stale++;
                delay = 0;
            } else {
                take(answer);
                delay = quiet ? settled : interval;
            }
        } catch (error) {
            if (mine !== latest || asked !== scopekey || !running) {
                counts.stale++;
                delay = 0;
            } else {
                failures++;
                o.failed(failures);
                stopping = failures >= maxFailures;
                delay = Math.min(maxBackoff, interval * 2 ** failures);
            }
        } finally {
            inflight = false;
        }
        if (stopping) {
            stop();
        } else if (running && timer === null && !o.hidden()) {
            plan(delay);
        }
    };

    const start = () => {
        running = true;
        failures = 0;
        startedat = o.now();
        plan(0);
    };

    const stop = () => {
        running = false;
        if (timer !== null) {
            o.clearTimer(timer);
            timer = null;
        }
    };

    const visible = () => {
        if (!running) {
            return;
        }
        if (o.hidden()) {
            if (timer !== null) {
                o.clearTimer(timer);
                timer = null;
            }
            return;
        }
        // Back on the tab: the current state now, not one up to a settled interval old — once.
        plan(0);
    };

    const setScope = (next, known = '') => {
        scope = Object.assign({}, next);
        scopekey = JSON.stringify(scope);
        revision = known;
        quiet = known !== '';
        // An answer still out is for the scope before: stale when it comes, and it plans the next poll.
        latest++;
        if (running && !inflight) {
            plan(0);
        }
    };

    const state = () => ({running, inflight, failures, revision, settled: quiet, counts: Object.assign({}, counts)});

    return {start, stop, visible, setScope, state};
};
