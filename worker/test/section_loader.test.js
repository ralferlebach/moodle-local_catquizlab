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
 * The folded parts of a page (#199 AK03, DoD02): amd/src/section_loader.js read as it is. One request at the first
 * opening, none while closed or under way, none on opening again; asked for again only where it is out of date; a failure
 * is said and tried again on request.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const {test} = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(path.resolve(__dirname, '../../amd/src/section_loader.js'), 'utf8')
    .replace(/^export const /gm, 'const ');
// eslint-disable-next-line no-new-func
const {createLoader} = new Function(source + '\nreturn {createLoader};')();

/**
 * A server answering when the test says, and a page writing down what it was told.
 *
 * @returns {object}
 */
const harness = () => {
    const h = {asked: [], page: []};
    h.loader = createLoader({
        request: () => new Promise((resolve, reject) => h.asked.push({resolve, reject})),
        loading: () => h.page.push('loading'),
        show: (html) => h.page.push(html),
        failed: () => h.page.push('failed'),
    });
    return h;
};

test('closed: no request; the first opening: one, and none more while it is under way or done', async() => {
    const h = harness();
    assert.strictEqual(h.asked.length, 0);
    const opened = h.loader.open();
    await h.loader.open();
    await h.loader.open();
    assert.strictEqual(h.asked.length, 1);
    assert.deepStrictEqual(h.page, ['loading']);
    h.asked[0].resolve('<p>a</p>');
    assert.strictEqual(await opened, 'loaded');
    await h.loader.open();
    assert.strictEqual(h.asked.length, 1);
    assert.deepStrictEqual(h.page, ['loading', '<p>a</p>']);
});

test('out of date: asked for again at the next opening, not before', async() => {
    const h = harness();
    const first = h.loader.open();
    h.asked[0].resolve('old');
    await first;
    assert.strictEqual(h.loader.stale(), 'stale');
    assert.strictEqual(h.asked.length, 1);
    const second = h.loader.open();
    h.asked[1].resolve('new');
    await second;
    assert.deepStrictEqual(h.page, ['loading', 'old', 'loading', 'new']);
});

test('an answer overtaken by a change is not shown', async() => {
    const h = harness();
    const opened = h.loader.open();
    h.loader.stale();
    h.asked[0].resolve('old');
    await new Promise((resolve) => setImmediate(resolve));
    assert.strictEqual(h.asked.length, 2);
    h.asked[1].resolve('new');
    assert.strictEqual(await opened, 'loaded');
    assert.ok(!h.page.includes('old'));
    assert.strictEqual(h.page.at(-1), 'new');
});

test('a failure is said; opening again does not hammer the server, trying again asks once', async() => {
    const h = harness();
    const opened = h.loader.open();
    h.asked[0].reject(new Error('503'));
    assert.strictEqual(await opened, 'failed');
    await h.loader.open();
    assert.strictEqual(h.asked.length, 1);
    const again = h.loader.retry();
    await h.loader.retry();
    assert.strictEqual(h.asked.length, 2);
    h.asked[1].resolve('b');
    assert.strictEqual(await again, 'loaded');
    assert.deepStrictEqual(h.page, ['loading', 'failed', 'loading', 'b']);
});
