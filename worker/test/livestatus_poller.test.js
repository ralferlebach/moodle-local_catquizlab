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
 * The operations view's live updates, one poll at a time (#199 AK06, DoD02): amd/src/poller.js read as it is.
 *
 * A clock and timers of the test's own, a server that answers when the test says. RED with the schedule of
 * livestatus.js of 2026122100 (a fixed interval, no request held back, no answer discarded, two visibility listeners).
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const {test} = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(path.resolve(__dirname, '../../amd/src/poller.js'), 'utf8')
    .replace(/^export const /gm, 'const ');
// eslint-disable-next-line no-new-func
const {createPoller} = new Function(source + '\nreturn {createPoller};')();

/**
 * A page, a clock and a server, all the test's.
 *
 * @returns {object}
 */
const harness = () => {
    const h = {now: 0, timers: [], hidden: false, applied: [], site: [], failures: [], asked: []};
    let id = 0;
    h.poller = createPoller({
        request: (args) => new Promise((resolve, reject) => {
            h.asked.push({args, resolve, reject, at: h.now});
        }),
        apply: (answer) => h.applied.push(answer),
        unchanged: (answer) => h.site.push(answer),
        failed: (n) => h.failures.push(n),
        hidden: () => h.hidden,
        now: () => h.now,
        setTimer: (fn, delay) => {
            const timer = {id: ++id, fn, at: h.now + delay};
            h.timers.push(timer);
            return timer.id;
        },
        clearTimer: (timerid) => {
            h.timers = h.timers.filter((t) => t.id !== timerid);
        },
    });
    // Let the promise callbacks of an answer run.
    h.settle = async() => {
        for (let i = 0; i < 10; i++) {
            await Promise.resolve();
        }
    };
    // Move the clock, running every timer that falls due, in order.
    h.advance = async(ms) => {
        const until = h.now + ms;
        for (;;) {
            h.timers.sort((a, b) => a.at - b.at);
            const next = h.timers[0];
            if (!next || next.at > until) {
                break;
            }
            h.timers.shift();
            h.now = next.at;
            next.fn();
            await h.settle();
        }
        h.now = until;
    };
    h.answer = async(i, body) => {
        h.asked[i].resolve(body);
        await h.settle();
    };
    h.fail = async(i) => {
        h.asked[i].reject(new Error('down'));
        await h.settle();
    };

    return h;
};

test('one request in flight, also when the answer is slow; the next is planned after it', async() => {
    const h = harness();
    h.poller.setScope({experimentid: 7, page: 0});
    h.poller.start();
    await h.advance(0);
    assert.strictEqual(h.asked.length, 1);
    // Twenty seconds without an answer: ten intervals, no second request.
    await h.advance(20000);
    assert.strictEqual(h.asked.length, 1, 'no request beside the one out');
    await h.answer(0, {revision: 'r1', settled: false, n: 1});
    assert.strictEqual(h.applied.length, 1);
    await h.advance(1999);
    assert.strictEqual(h.asked.length, 1);
    await h.advance(1);
    assert.strictEqual(h.asked.length, 2, 'the next one interval after the answer');
});

test('an answer for a scope no longer shown is not put on the page; the new scope is asked at once', async() => {
    const h = harness();
    h.poller.setScope({experimentid: 7, page: 0});
    h.poller.start();
    await h.advance(0);
    h.poller.setScope({experimentid: 8, page: 0});
    await h.advance(0);
    assert.strictEqual(h.asked.length, 1, 'still one request in flight');
    await h.answer(0, {revision: 'old', n: 'experiment 7'});
    assert.deepStrictEqual(h.applied, [], 'the old answer is stale');
    assert.strictEqual(h.poller.state().counts.stale, 1);
    await h.advance(0);
    assert.strictEqual(h.asked.length, 2);
    assert.deepStrictEqual(h.asked[1].args.scope, {experimentid: 8, page: 0});
    await h.answer(1, {revision: 'new', n: 'experiment 8'});
    assert.deepStrictEqual(h.applied.map((a) => a.n), ['experiment 8']);
});

test('a hidden page is not polled; coming back asks once, also when told twice', async() => {
    const h = harness();
    h.poller.setScope({experimentid: 0, page: 0});
    h.poller.start();
    await h.advance(0);
    await h.answer(0, {revision: 'r1'});
    h.hidden = true;
    h.poller.visible();
    await h.advance(10 * 60 * 1000);
    assert.strictEqual(h.asked.length, 1, 'nothing asked while hidden');
    h.hidden = false;
    h.poller.visible();
    h.poller.visible();
    await h.advance(0);
    assert.strictEqual(h.asked.length, 2, 'one request on return, not one per listener');
});

test('a settled scope is asked less often, with its revision; "unchanged" leaves the page as it is', async() => {
    const h = harness();
    h.poller.setScope({experimentid: 7, page: 0});
    h.poller.start();
    await h.advance(0);
    assert.strictEqual(h.asked[0].args.revision, '', 'the first request asks for everything');
    await h.answer(0, {revision: 'r9', settled: true, n: 'final'});
    await h.advance(29999);
    assert.strictEqual(h.asked.length, 1);
    await h.advance(1);
    assert.strictEqual(h.asked.length, 2);
    assert.strictEqual(h.asked[1].args.revision, 'r9');
    await h.answer(1, {revision: 'r9', settled: true, unchanged: true, liveworkers: 3});
    assert.strictEqual(h.applied.length, 1, 'unchanged: not applied');
    assert.deepStrictEqual(h.site.map((a) => a.liveworkers), [3], 'what it says of the installation is handed on, once');
    assert.strictEqual(h.poller.state().counts.unchanged, 1);
    // Resumed elsewhere: the revision moved, the scope is in play again.
    await h.advance(30000);
    await h.answer(2, {revision: 'r10', settled: false, n: 'resumed'});
    assert.deepStrictEqual(h.applied.map((a) => a.n), ['final', 'resumed']);
    await h.advance(2000);
    assert.strictEqual(h.asked.length, 4, 'in play: the short interval again');
    assert.strictEqual(h.asked[3].args.revision, '', 'in play: everything asked');
});

test('failures back off and stop after three; start() resumes', async() => {
    const h = harness();
    h.poller.setScope({experimentid: 7, page: 0});
    h.poller.start();
    await h.advance(0);
    await h.fail(0);
    await h.advance(3999);
    assert.strictEqual(h.asked.length, 1);
    await h.advance(1);
    assert.strictEqual(h.asked.length, 2, 'after 4 s');
    await h.fail(1);
    await h.advance(8000);
    assert.strictEqual(h.asked.length, 3, 'after 8 s');
    await h.fail(2);
    assert.deepStrictEqual(h.failures, [1, 2, 3]);
    assert.strictEqual(h.poller.state().running, false);
    await h.advance(10 * 60 * 1000);
    assert.strictEqual(h.asked.length, 3, 'stopped');
    h.poller.start();
    await h.advance(0);
    assert.strictEqual(h.asked.length, 4);
});

test('a page drawn from a settled scope: its first poll names the revision it was drawn at; another scope asks in full', async() => {
    const h = harness();
    h.poller.setScope({experimentid: 7}, 'r1');
    h.poller.start();
    await h.advance(0);
    assert.strictEqual(h.asked[0].args.revision, 'r1');
    await h.answer(0, {revision: 'r1', settled: true, unchanged: true});
    assert.strictEqual(h.applied.length, 0);
    assert.strictEqual(h.poller.state().counts.unchanged, 1);
    h.poller.setScope({experimentid: 8});
    await h.advance(0);
    assert.strictEqual(h.asked[1].args.revision, '');
});
