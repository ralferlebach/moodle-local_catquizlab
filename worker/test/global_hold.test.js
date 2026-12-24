'use strict';

// #194: a claim refused by the global execution control is told apart from an empty queue.
const test = require('node:test');
const assert = require('node:assert');
const {globalHold} = require('../run_attempt.js');

test('global pause, stop and blocked state are recognised', () => {
    assert.strictEqual(globalHold({refusal: 'global-paused', nextdue: 60}), 'paused');
    assert.strictEqual(globalHold({refusal: 'global-stopped'}), 'stopped');
    assert.strictEqual(globalHold({refusal: 'global-blocked'}), 'blocked');
    // Resuming admits nothing yet (#194, correction 5): still a hold, not an empty line.
    assert.strictEqual(globalHold({refusal: 'global-resuming'}), 'resuming');
});

test('other refusals and malformed answers are not a global hold', () => {
    for (const job of [null, undefined, {}, {refusal: 'empty'}, {refusal: 'draining'}, {refusal: 'global-'},
        {refusal: 'global-pausedx'}, {refusal: 42}, {hasjob: true}]) {
        assert.strictEqual(globalHold(job), '');
    }
});
