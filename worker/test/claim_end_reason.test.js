'use strict';

// A worker the server does not admit ends saying so, not "queue-empty" (#184 AK06, E2E of 16.12.2026: three workers
// refused as unregistered logged "played 0 attempt(s); reason=queue-empty").

const test = require('node:test');
const assert = require('node:assert');
const {claimEndReason} = require('../run_attempt.js');

test('a refusal of the process itself is named', () => {
    for (const refusal of ['contract', 'unknown', 'stale', 'draining', 'runtime']) {
        assert.strictEqual(claimEndReason({hasjob: false, refusal: refusal}), `refused-${refusal}`);
    }
});

test('waiting states and an empty queue stay an empty queue', () => {
    for (const refusal of ['busy', 'notyet', 'guard', 'empty', 'unsettled', 'reconciled', 'activity', 'paused', 'stopped',
        '', undefined]) {
        assert.strictEqual(claimEndReason({hasjob: false, refusal: refusal}), 'queue-empty');
    }
    assert.strictEqual(claimEndReason(null), 'queue-empty');
});
