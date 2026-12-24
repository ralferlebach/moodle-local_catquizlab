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
 * The editor reads a typed decimal as the server does (#192): the same fixture as tests/decimal_test.php. The pure
 * functions of amd/src/lognormal.js are read from the source, as levels_parity.test.js does.
 */

'use strict';

const {test} = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(path.resolve(__dirname, '../../amd/src/lognormal.js'), 'utf8')
    .replace(/^export const /gm, 'const ');
// eslint-disable-next-line no-new-func
const load = new Function('M', 'document', source + '\nreturn {parse, localiseTyped, format, solve};');
const lognormal = load({util: {get_string: (key) => key}}, undefined);
const fixture = JSON.parse(fs.readFileSync(path.resolve(__dirname, '../../tests/fixtures/decimal_parity.json'), 'utf8'));

test('every case of the fixture: the editor reads what the server reads', () => {
    assert.ok(fixture.cases.length >= 20);
    for (const c of fixture.cases) {
        const got = lognormal.parse(c.raw);
        if (c.value === null || c.value === false) {
            assert.ok(Number.isNaN(got), `"${c.raw}" is not a number`);
        } else {
            assert.strictEqual(got, c.value, `"${c.raw}"`);
        }
    }
});

test('a committed number is shown with the language\'s mark, not rounded', () => {
    assert.strictEqual(lognormal.localiseTyped('0.1', ','), '0,1');
    assert.strictEqual(lognormal.localiseTyped('0,12345678901', '.'), '0.12345678901');
    assert.strictEqual(lognormal.localiseTyped('-2.5', ','), '-2,5');
    assert.strictEqual(lognormal.localiseTyped('7', ','), '7');
    assert.strictEqual(lognormal.localiseTyped('1.000,5', ','), '1.000,5', 'ambiguous: left as typed');
});

test('the new experiment\'s defaults: E(a) of 0.1 and 0.3 is exp(0.145)', () => {
    const r = lognormal.solve({mu: 0.1, sigma: 0.3});
    assert.ok(r.ok);
    assert.ok(Math.abs(r.mean - Math.exp(0.145)) < 1e-12);
    assert.strictEqual(lognormal.format(r.mean, ','), '1,15604');
});
