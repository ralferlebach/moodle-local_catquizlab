'use strict';

// #196: Node is checked semantically, Puppeteer is the pinned version, the sandbox decision is explicit.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('fs');
const path = require('path');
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

// Re-audit rev2 16.12.2026, #196 AK02: with CATQUIZLAB_RUNTIME set (the launcher, the installer's self-test) Puppeteer comes from
// that runtime only. The worker's own node_modules beside the script (here: the real 26.1.0 of this checkout) never wins,
// an empty runtime fails closed, and a link out of the runtime is refused.
test('Puppeteer is taken from the released runtime, never from beside the script', () => {
    const os = require('node:os');
    const fs = require('node:fs');
    const path = require('node:path');
    const {resolvePuppeteer, loadPuppeteer} = require('../run_attempt.js');
    const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'cql-rt-'));
    try {
        // A runtime with its own (fake) Puppeteer of another version.
        const runtime = path.join(tmp, 'gen-a', 'node_modules');
        fs.mkdirSync(path.join(runtime, 'puppeteer'), {recursive: true});
        fs.writeFileSync(path.join(runtime, 'puppeteer', 'package.json'),
            JSON.stringify({name: 'puppeteer', version: '99.0.0', main: 'index.js'}));
        fs.writeFileSync(path.join(runtime, 'puppeteer', 'index.js'), 'module.exports = {fake: "runtime", launch() {}};');
        const env = {CATQUIZLAB_RUNTIME: runtime};
        const resolved = resolvePuppeteer(env);
        assert.strictEqual(resolved.inRuntime, true);
        assert.ok(resolved.path.startsWith(fs.realpathSync(runtime) + path.sep), resolved.path);
        assert.strictEqual(loadPuppeteer(env).fake, 'runtime', 'not the checkout\'s node_modules beside the script');
        assert.strictEqual(puppeteerVersions(env).installed, '99.0.0', 'the runtime\'s version is what is reported');

        // An empty runtime: nothing found there — refused, not the copy beside the script.
        const empty = path.join(tmp, 'gen-b', 'node_modules');
        fs.mkdirSync(empty, {recursive: true});
        assert.throws(() => loadPuppeteer({CATQUIZLAB_RUNTIME: empty}), /Cannot find module|outside the runtime/);
        assert.strictEqual(puppeteerVersions({CATQUIZLAB_RUNTIME: empty}).installed, '');

        // A link from the runtime to the copy beside the script: resolved outside the runtime — refused.
        const linked = path.join(tmp, 'gen-c', 'node_modules');
        fs.mkdirSync(linked, {recursive: true});
        fs.symlinkSync(path.dirname(require.resolve('puppeteer/package.json')), path.join(linked, 'puppeteer'));
        assert.strictEqual(resolvePuppeteer({CATQUIZLAB_RUNTIME: linked}).inRuntime, false);
        assert.throws(() => loadPuppeteer({CATQUIZLAB_RUNTIME: linked}), /outside the runtime/);
    } finally {
        fs.rmSync(tmp, {recursive: true, force: true});
    }
});

test('every browser the worker\'s programs start follows the one decision on the sandbox (#196 DoD03)', () => {
    const programs = fs.readdirSync(path.resolve(__dirname, '..')).filter((f) => f.endsWith('.js'));
    const starts = programs.flatMap((f) => fs.readFileSync(path.resolve(__dirname, '..', f), 'utf8').split('\n')
        .filter((line) => /'--no-sandbox'/.test(line)).map((line) => f + ': ' + line.trim()));
    assert.deepStrictEqual(starts.filter((line) => !line.includes('CATQUIZLAB_CHROME_SANDBOX') && !line.includes('chromeArgs()')), []);
    assert.match(fs.readFileSync(path.resolve(__dirname, '../watch_progress.js'), 'utf8'), /args: require\('.\/run_attempt.js'\)\.chromeArgs\(\)/);
});
