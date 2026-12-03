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
 * The planned start is the server's, whatever the worker's clock says (R2, #184 AK01/AK02, DoD01 "Node"): the real
 * worker process, its wall clock two hours ahead of or behind the server's, against the stand-in (testlib/fake_moodle.js)
 * holding a planned start on its own clock. The worker gets its sitting only once the server's clock has reached the
 * start; it asks again at the pace the server gives (no burst), reports as waiting meanwhile, and a stop asked while it
 * waits for a start more than an hour away ends it without a claim. The PHP side of the same rule (the server refusing a
 * claim before startsat, >3600 s, staggers, waves, outages): tests/admission_testclock_test.php.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const test = require('node:test');
const assert = require('node:assert');
const path = require('path');
const {spawn} = require('child_process');
const fake = require('../testlib/fake_moodle.js');

const SCRIPT = process.env.CATQUIZLAB_WORKER_SCRIPT || path.join(__dirname, '..', 'run_attempt.js');
const SKEW = path.join(__dirname, '..', 'testlib', 'skew_clock.js');

/**
 * Run the worker once against the stand-in, with its wall clock shifted.
 *
 * @param {object} moodle The stand-in.
 * @param {number} skewms The worker's clock against the machine's.
 * @param {number} timeoutms How long it may take.
 * @returns {Promise<{code: number, out: string}>}
 */
function runWorker(moodle, skewms, timeoutms) {
    return new Promise((resolve, reject) => {
        const child = spawn(process.execPath, ['--require', SKEW, SCRIPT, `--base-url=${moodle.url}`,
            '--worker-id=fakeworker', '--max-jobs=1', '--token=t'], {env: {...process.env, CATQUIZLAB_MAX_IDLE: '0',
            CATQUIZLAB_TEST_SKEW_MS: String(skewms)}, cwd: path.dirname(SCRIPT)});
        let out = '';
        child.stdout.on('data', (d) => {
            out += d;
        });
        child.stderr.on('data', (d) => {
            out += d;
        });
        const timer = setTimeout(() => {
            child.kill('SIGKILL');
            reject(new Error(`worker did not end within ${timeoutms} ms:\n${out.slice(-3000)}`));
        }, timeoutms);
        child.on('exit', (code) => {
            clearTimeout(timer);
            resolve({code, out});
        });
    });
}

for (const [label, skewms] of [['two hours ahead', 7200000], ['two hours behind', -7200000]]) {
    test(`a worker whose clock is ${label} begins at the server's planned start, not by its own clock`, {timeout: 180000},
        async() => {
            // The server's clock 90 s off the machine's as well: neither clock is the other's. The start 4 s after the
            // worker's first claim, not after the stand-in started: how long the worker takes to come up is not the test.
            const moodle = await fake.start({length: 3, budget: 3, strictcontract: true, startsafterfirstclaim: 4,
                serverskew: 90});
            try {
                const {out} = await runWorker(moodle, skewms, 170000);
                const state = moodle.state;
                assert.strictEqual(state.reports.length, 1, `one report:\n${out.slice(-3000)}`);
                assert.strictEqual(state.reports[0].status, 'finished', state.reports[0].message);
                assert.ok(state.notyet.length >= 1, 'asked before the start and told "not yet"');
                assert.ok(state.admittedat >= state.plannedstart, 'the sitting only once the server\'s clock reached the start');
                // At the server's pace (nextdue 1 s): one claim a second at most, no burst.
                for (let i = 1; i < state.notyet.length; i++) {
                    assert.ok(state.notyet[i] - state.notyet[i - 1] >= 0.9, `claims ${i - 1}/${i} ${
                        (state.notyet[i] - state.notyet[i - 1]).toFixed(2)} s apart`);
                }
                assert.ok(state.notyet.length <= 6, `${state.notyet.length} claims for a start 4 s away`);
                assert.ok(state.waitingbeats >= 1, 'reported in as waiting');
                assert.match(out, /planned start in \d+ s \(server\)/);
            } finally {
                await moodle.close();
            }
        });
}

test('a stop while the worker waits for a start more than an hour away ends it without a claim', {timeout: 120000},
    async() => {
        const moodle = await fake.start({length: 3, budget: 3, strictcontract: true, startsat: 5000, stopwaiting: 2});
        try {
            const {code, out} = await runWorker(moodle, 3600000, 110000);
            const state = moodle.state;
            assert.strictEqual(state.admittedat, null, `no sitting:\n${out.slice(-2000)}`);
            assert.strictEqual(state.reports.length, 0, 'nothing reported: nothing was played');
            assert.strictEqual(state.claims, 0, 'never handed a sitting');
            assert.ok(state.notyet.length >= 1 && state.notyet.length <= 3, `${state.notyet.length} claims`);
            assert.strictEqual(state.waitingbeats, 2, 'stopped at the heartbeat that asked it to');
            assert.strictEqual(code, 0, out.slice(-2000));
        } finally {
            await moodle.close();
        }
    });
