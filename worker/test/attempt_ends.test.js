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
 * How the worker ends a sitting the host ends (#179 DoD02, the worker's part).
 *
 * The host decides when an attempt is over — a regular adaptive stop, the most questions of an activity whose pool is
 * larger, the whole form of a classical test, its time limit —; the server classifies the end (completion_contract,
 * host_timeout_test, completion_contract_test: technical, incomplete, regular). The worker's part: it plays until the
 * host ends the attempt, reports "finished" with the engine attempt it played and its count, and claims nothing about
 * the end it cannot know — no budget violation for an end below the budget, no stall, no identity verdict, no second
 * attempt and no retry. These are the four ends of the DoD, with the real worker and a real browser against the
 * stand-in host.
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

/**
 * One sitting against the stand-in, its one report.
 *
 * @param {object} options For the stand-in.
 * @returns {Promise<{report: object, moodle: object, out: string}>}
 */
async function sit(options) {
    const moodle = await fake.start(options);
    try {
        const out = await new Promise((resolve, reject) => {
            const child = spawn(process.execPath, [SCRIPT, `--base-url=${moodle.url}`, '--worker-id=endsworker',
                '--max-jobs=1', '--token=t'], {env: {...process.env, CATQUIZLAB_MAX_IDLE: '0'}, cwd: path.dirname(SCRIPT)});
            let text = '';
            child.stdout.on('data', (d) => {
                text += d;
            });
            child.stderr.on('data', (d) => {
                text += d;
            });
            const timer = setTimeout(() => {
                child.kill('SIGKILL');
                reject(new Error(`worker did not end:\n${text.slice(-3000)}`));
            }, 120000);
            child.on('exit', () => {
                clearTimeout(timer);
                resolve(text);
            });
        });
        assert.strictEqual(moodle.state.reports.length, 1, `one report:\n${out.slice(-3000)}`);
        return {report: moodle.state.reports[0], moodle, out};
    } finally {
        await moodle.close();
    }
}

/**
 * What every end the host decides has in common: finished, the one engine attempt, no tag of the worker's own.
 *
 * @param {object} result From sit().
 * @param {number} answered The answers the attempt holds at its end.
 */
function endedByTheHost({report, moodle, out}, answered) {
    assert.strictEqual(report.status, 'finished', `${report.message}\n${out.slice(-2000)}`);
    assert.strictEqual(Number(report.engineattemptid), 900, 'the engine attempt played');
    assert.strictEqual(moodle.state.attempts.length, 1, 'one engine attempt, never a second');
    assert.strictEqual(moodle.state.attempts[0].state, 'complete');
    assert.strictEqual(moodle.state.attempts[0].answered, answered);
    assert.strictEqual(String(report.reason || ''), '', 'no failure code of the worker');
    assert.doesNotMatch(String(report.message || ''), /\[(guard|identity|state|nav):/, 'no verdict about the end');
    assert.strictEqual(moodle.state.claims, 1, 'not retried, not claimed again');
    // The server's count at the end is what the report carries as the end (the server classifies it), the
    // complete state from the server's own reading of the finish page.
    const progress = JSON.parse(report.diagnostics || '{}').progress || {};
    assert.strictEqual(progress.serverend.questionsattempted, answered, 'the server\'s count at the end');
    assert.strictEqual(progress.serverend.state, 'complete');
    return progress;
}

test('a regular adaptive stop below the budget: finished, no budget verdict', async() => {
    const result = await sit({length: 30, budget: 30, endsat: 12});
    assert.strictEqual(endedByTheHost(result, 12).answered, 12);
});

test('the most questions of an activity whose pool is larger: finished at the maximum, not a budget violation', async() => {
    const result = await sit({length: 40, budget: 20, budgetkind: 'maxquestions', endsat: 20});
    assert.strictEqual(endedByTheHost(result, 20).answered, 20);
});

test('a classical form the host ends before its last item: finished as it stands, the server classes it incomplete',
    async() => {
        const result = await sit({length: 30, budget: 30, endsat: 25});
        assert.strictEqual(endedByTheHost(result, 25).answered, 25);
    });

test('the host\'s time limit closes the attempt before an answer: the answer not counted, finished, no retry', async() => {
    const result = await sit({length: 30, budget: 30, timeoutat: 9});
    const progress = endedByTheHost(result, 8);
    assert.strictEqual(result.moodle.state.attempts[0].stop, 'timelimit');
    // The worker posted the ninth answer and was sent to the finish page; it counts what it sent, the server what it
    // stored — both in the report, the server's decides.
    assert.ok(progress.answered >= 8 && progress.answered <= 9, `the worker's own count: ${progress.answered}`);
});

test('a classical form to its last item: the positive control', async() => {
    const result = await sit({length: 15, budget: 15});
    assert.strictEqual(endedByTheHost(result, 15).answered, 15);
});
