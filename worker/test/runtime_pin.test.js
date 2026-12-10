'use strict';

// #196: Node is checked semantically, Puppeteer is the pinned version, the sandbox decision is explicit.
const test = require('node:test');
const assert = require('node:assert');
const {NODE_MIN, nodeOk, chromeArgs, puppeteerVersions} = require('../run_attempt.js');
const manifest = require('../package.json');
const lock = require('../package-lock.json');

test('Node 22.11 is refused, 22.12.0 and newer are accepted', () => {
    assert.strictEqual(NODE_MIN, '22.12.0');
    for (const version of ['v22.11.0', '22.11.99', 'v20.18.1', 'v18.20.0', '', 'garbage', undefined]) {
        assert.strictEqual(nodeOk(version), false, String(version));
    }
    for (const version of ['v22.12.0', '22.12.1', 'v22.23.5', 'v23.0.0', 'v24.1.0']) {
        assert.strictEqual(nodeOk(version), true, version);
    }
    assert.strictEqual(nodeOk(process.versions.node), true, 'the Node these tests run on');
});

test('the manifest pins Puppeteer exactly and the lockfile agrees', () => {
    assert.strictEqual(manifest.dependencies.puppeteer, '26.1.0', 'an exact version, not a range');
    assert.strictEqual(manifest.engines.node, '>=22.12.0');
    assert.ok(lock.lockfileVersion >= 3);
    assert.strictEqual(lock.packages[''].dependencies.puppeteer, '26.1.0');
    assert.strictEqual(lock.packages['node_modules/puppeteer'].version, '26.1.0');
    for (const [name, entry] of Object.entries(lock.packages)) {
        if (name !== '') {
            assert.ok(entry.resolved && entry.integrity, `${name} is resolved with an integrity hash`);
        }
    }
    const versions = puppeteerVersions();
    assert.strictEqual(versions.pinned, '26.1.0');
    assert.strictEqual(versions.installed, '26.1.0', 'npm ci installed what is pinned');
});

test('the sandbox is off unless the installation turns it on', () => {
    assert.deepStrictEqual(chromeArgs({}), ['--no-sandbox']);
    assert.deepStrictEqual(chromeArgs({CATQUIZLAB_CHROME_SANDBOX: '1'}), []);
});

test('Puppeteer 26 loads through require() on this Node', () => {
    const puppeteer = require('puppeteer');
    assert.strictEqual(typeof puppeteer.launch, 'function');
});
