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
 * Which of the worker's code ran inside the pages it opened (#205 AK03). For the coverage run only:
 *
 *     CATQUIZLAB_PAGE_COV=/dir NODE_OPTIONS="--require $PWD/testlib/page_coverage.js" node --test …
 *
 * What the worker hands to page.evaluate() runs in the browser, where Node counts nothing: a hundred lines that decide which
 * button is the right one would look as if nobody had ever tried them. Loaded before anything else, this asks every page the
 * worker or a test opens for what ran in it, finds the function's text in the worker's files, and writes the lines.
 *
 * report(dir) puts them together as LCOV.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const fs = require('fs');
const path = require('path');

const WORKER = path.resolve(__dirname, '..');
// The page scripts' own test counts them itself (amd_page.js), and a page can be asked by one only: each question starts the
// count anew.
const DIR = /amd\.test\.js$/.test(process.argv[1] || '') ? '' : process.env.CATQUIZLAB_PAGE_COV || '';
const FILES = fs.readdirSync(WORKER).filter((f) => f.endsWith('.js'))
    .map((name) => ({name, text: fs.readFileSync(path.join(WORKER, name), 'utf8')}));

/** @type {Map<string, Uint8Array>} By file, which characters ran. */
const ran = new Map();

/**
 * Note what one script of a page executed, if it is a function of the worker.
 *
 * @param {string} source The script's text.
 * @param {object[]} functions V8's functions with their ranges.
 */
const note = (source, functions) => {
    // The function as it was written, wrapped by Puppeteer or by the protocol.
    const outer = functions.filter((f) => f.ranges[0].startOffset > 0 && f.ranges[0].endOffset - f.ranges[0].startOffset > 40)
        .map((f) => source.slice(f.ranges[0].startOffset, f.ranges[0].endOffset));
    for (const text of outer) {
        const file = FILES.find((f) => f.text.includes(text));
        if (!file) {
            continue;
        }
        const shift = file.text.indexOf(text) - source.indexOf(text);
        const seen = new Uint8Array(source.length);
        // From the outside in: a block that did not run is taken out of the function that did.
        functions.flatMap((f) => f.ranges).sort((a, b) => a.startOffset - b.startOffset || b.endOffset - a.endOffset)
            .forEach((r) => seen.fill(r.count > 0 ? 1 : 0, r.startOffset, r.endOffset));
        const own = ran.get(file.name) || new Uint8Array(file.text.length);
        const from = source.indexOf(text);
        for (let i = from; i < from + text.length; i++) {
            own[i + shift] = own[i + shift] || seen[i];
        }
        ran.set(file.name, own);
        return;
    }
};

/**
 * Watch a page from now to its end.
 *
 * @param {object} page Puppeteer's page.
 */
const watch = async(page) => {
    const client = await page.createCDPSession();
    const sources = new Map();
    let taking = Promise.resolve();
    const take = () => {
        taking = taking.then(async() => {
            const {result} = await client.send('Profiler.takePreciseCoverage');
            for (const script of result.filter((s) => s.functions.length && !/^https?:/.test(s.url))) {
                if (!sources.has(script.scriptId)) {
                    const answer = await client.send('Debugger.getScriptSource', {scriptId: script.scriptId}).catch(() => null);
                    sources.set(script.scriptId, answer ? answer.scriptSource : '');
                }
                note(sources.get(script.scriptId), script.functions);
            }
        }).catch(() => undefined);
        return taking;
    };
    await client.send('Profiler.enable');
    await client.send('Profiler.startPreciseCoverage', {callCount: true, detailed: true});
    await client.send('Debugger.enable');
    await client.send('Debugger.setSkipAllPauses', {skip: true});
    const timer = setInterval(take, 200);
    timer.unref();
    const close = page.close.bind(page);
    page.close = async(...args) => {
        clearInterval(timer);
        // A page that no longer answers is closed all the same.
        await Promise.race([take(), new Promise((resolve) => setTimeout(resolve, 2000).unref())]);
        return close(...args);
    };
};

/**
 * Put a newPage() in front of the ordinary one.
 *
 * @param {object} owner A browser or a context.
 */
const wrap = (owner) => {
    const newPage = owner.newPage.bind(owner);
    owner.newPage = async(...args) => {
        const page = await newPage(...args);
        await watch(page).catch(() => undefined);
        return page;
    };
};

/**
 * All that was written, as LCOV: the lines of functions that ran in a page.
 *
 * @param {string} dir Where the processes wrote.
 * @returns {string}
 */
const report = (dir) => {
    const lines = new Map();
    for (const name of fs.readdirSync(dir).filter((f) => f.endsWith('.json'))) {
        for (const [file, own] of Object.entries(JSON.parse(fs.readFileSync(path.join(dir, name), 'utf8')))) {
            lines.set(file, new Set([...(lines.get(file) || []), ...own]));
        }
    }
    return Array.from(lines).map(([file, own]) => ['TN:', 'SF:worker/' + file,
        ...Array.from(own).sort((a, b) => a - b).map((n) => `DA:${n},1`), 'end_of_record'].join('\n')).join('\n') + '\n';
};

if (DIR !== '') {
    const Module = require('module');
    const load = Module._load;
    const copies = new Map();
    Module._load = function(request, ...rest) {
        const loaded = load.call(this, request, ...rest);
        // The worker takes it from the released runtime by its path, a test by its name. The module itself is sealed: a copy
        // of it with a launch() of its own is handed out.
        if (!loaded || typeof loaded.launch !== 'function' || !/puppeteer/.test(request)) {
            return loaded;
        }
        if (!copies.has(loaded)) {
            copies.set(loaded, {...loaded, launch: async(...args) => {
                const browser = await loaded.launch(...args);
                wrap(browser);
                const createBrowserContext = browser.createBrowserContext.bind(browser);
                browser.createBrowserContext = async(...given) => {
                    const context = await createBrowserContext(...given);
                    wrap(context);
                    return context;
                };
                return browser;
            }});
        }
        return copies.get(loaded);
    };
    process.on('exit', () => {
        if (ran.size) {
            const out = {};
            for (const {name, text} of FILES.filter((f) => ran.has(f.name))) {
                const seen = ran.get(name);
                let at = 0;
                out[name] = text.split('\n').flatMap((line, i) => {
                    const from = at + line.length - line.trimStart().length;
                    const to = at + line.trimEnd().length;
                    at += line.length + 1;
                    return seen.subarray(from, Math.max(from, to)).some((v) => v === 1) ? [i + 1] : [];
                });
            }
            fs.mkdirSync(DIR, {recursive: true});
            fs.writeFileSync(path.join(DIR, `page-${process.pid}-${Date.now()}.json`), JSON.stringify(out));
        }
    });
}

if (require.main === module) {
    process.stdout.write(report(process.argv[2]));
}

module.exports = {report};
