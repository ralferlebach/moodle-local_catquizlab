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
 * The page scripts (amd/src) as they are, in a real browser, on a page of the test's own (#205 AK03).
 *
 * The files are served and loaded as the modules they are; what they import from Moodle is a stand-in of a few lines that
 * writes down what it was asked. Nothing of the scripts is changed or copied, so the browser can say which of their code
 * ran: lcov() writes it, line by line.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const fs = require('fs');
const http = require('http');
const path = require('path');
const puppeteer = require('puppeteer');
const {chromeArgs} = require('../run_attempt.js');

const SRC = path.resolve(__dirname, '../../amd/src');
const MODULES = fs.readdirSync(SRC).filter((f) => f.endsWith('.js')).map((f) => f.slice(0, -3)).sort();

/** @type {Object<string, string>} Moodle's modules, as far as the scripts use them. */
const CORE = {
    // Every call is kept; the test answers it (answer(), refuse()) or has said beforehand what to answer.
    ajax: `export default {call: (requests) => requests.map((r) => new Promise((resolve, reject) => {
        window.calls.push({...r, resolve, reject, done: false});
        if (window.respond) {
            Promise.resolve(window.respond(r)).then(resolve, reject);
        }
    }))};`,
    str: `export const getStrings = (wanted) => Promise.resolve(wanted.map((w) => '[' + w.key + ']'));`,
    templates: `export default {replaceNodeContents: (node, html) => {
        node.innerHTML = html;
    }};`,
    notification: `export const addNotification = ({message, type}) => {
        window.notices.push({message, type});
        return Promise.resolve();
    };`,
};

const MAP = JSON.stringify({imports: Object.fromEntries([
    ...Object.keys(CORE).map((name) => ['core/' + name, '/core/' + name + '.js']),
    ...MODULES.map((name) => ['local_catquizlab/' + name, '/amd/' + name + '.js']),
])});

/** What Moodle's page has before any script of ours: strings, pending work, and the test's notes. */
const PAGE = `
    window.calls = [];
    window.notices = [];
    window.pending = [];
    window.errors = [];
    window.addEventListener('error', (e) => window.errors.push(e.message));
    window.addEventListener('unhandledrejection', (e) => window.errors.push(String(e.reason)));
    window.M = {util: {
        get_string: (key, component, a) => a === undefined ? key : key + '(' + (typeof a === 'object' ? JSON.stringify(a) : a) + ')',
        js_pending: (key) => window.pending.push(key),
        js_complete: (key) => {
            window.pending = window.pending.filter((k) => k !== key);
        },
    }};`;

/**
 * A browser with a server for the pages of a test file.
 *
 * @returns {Promise<object>} open(), lcov(), close().
 */
const start = async() => {
    let body = '';
    let head = '';
    let served = 0;
    const server = http.createServer((request, response) => {
        const url = new URL(request.url, 'http://localhost');
        const [, kind, file] = url.pathname.split('/');
        const name = (file || '').replace(/\.js$/, '');
        if (kind === 'amd' && MODULES.includes(name)) {
            response.writeHead(200, {'Content-Type': 'text/javascript'});
            response.end(fs.readFileSync(path.join(SRC, name + '.js')));
        } else if (kind === 'core' && CORE[name]) {
            response.writeHead(200, {'Content-Type': 'text/javascript'});
            response.end(CORE[name]);
        } else if (kind === 'slow') {
            // A script from elsewhere that takes its time: the page is not parsed before it is there.
            setTimeout(() => {
                response.writeHead(200, {'Content-Type': 'text/javascript'});
                response.end('window.slow = true;');
            }, 400);
        } else if (kind === 'favicon.ico') {
            response.writeHead(204);
            response.end();
        } else {
            served++;
            response.writeHead(200, {'Content-Type': 'text/html; charset=utf-8'});
            response.end('<!DOCTYPE html><html lang="en"><head><title>Test</title><script type="importmap">' + MAP + '</script><script>'
                + PAGE + '</script>' + head + '</head><body>' + body + '</body></html>');
        }
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const base = 'http://127.0.0.1:' + server.address().port;
    const browser = await puppeteer.launch({headless: true, args: chromeArgs()});
    const ran = new Map();
    const blocks = new Map();

    /**
     * Add what a page executed.
     *
     * @param {import('puppeteer').Page} page The page.
     */
    const collect = async(page) => {
        for (const entry of await page.coverage.stopJSCoverage()) {
            const at = /\/amd\/([a-z_]+)\.js$/.exec(entry.url);
            if (at) {
                const seen = ran.get(at[1]) || new Uint8Array(entry.text.length);
                entry.ranges.forEach((r) => seen.fill(1, r.start, r.end));
                ran.set(at[1], seen);
                // The blocks V8 counts by themselves: a branch taken or not, a function called or not.
                const own = blocks.get(at[1]) || new Set();
                entry.rawScriptCoverage.functions.forEach((f, i) => f.ranges.slice(i === 0 ? 1 : 0)
                    .forEach((r) => own.add(r.startOffset + '-' + r.endOffset)));
                blocks.set(at[1], own);
            }
        }
    };

    const record = (page) => page.coverage.startJSCoverage({resetOnNavigation: false, includeRawScriptCoverage: true});

    return {
        /**
         * Do what brings another page, and note what this one executed: the browser forgets that with the page. So the way
         * there is held up first, this page is asked, and then the way is gone.
         *
         * @param {import('puppeteer').Page} page The page.
         * @param {function(): Promise<*>} act What leaves it.
         */
        leave: async(page, act) => {
            let hold;
            const to = new Promise((resolve) => {
                hold = (request) => {
                    if (request.isNavigationRequest() && request.frame() === page.mainFrame()) {
                        resolve(request.url());
                        request.abort('aborted');
                    } else {
                        request.continue();
                    }
                };
            });
            await page.setRequestInterception(true);
            page.on('request', hold);
            await act();
            const url = await to;
            await collect(page);
            await record(page);
            page.off('request', hold);
            await page.setRequestInterception(false);
            await page.goto(url);
        },

        /** @returns {number} Pages handed out so far: a reload counts. */
        served: () => served,

        /**
         * Show a page, load a script and work with it; what it executed is noted, and an error nobody caught fails.
         *
         * @param {string} html The page's body.
         * @param {function(import('puppeteer').Page): Promise<void>} work The test.
         * @param {string} inhead More for the head.
         */
        open: async(html, work, inhead = '') => {
            body = html;
            head = inhead;
            const page = await browser.newPage();
            await record(page);
            try {
                await page.goto(base + '/page');
                await work(page);
                const errors = await page.evaluate(() => window.errors);
                if (errors.length) {
                    throw new Error('On the page: ' + errors.join('; '));
                }
            } finally {
                await collect(page);
                await page.close();
            }
        },

        /**
         * Which lines of the scripts ran, as LCOV. A script no test loaded has all its lines at zero.
         *
         * @returns {string}
         */
        lcov: () => MODULES.map((name) => {
            const text = fs.readFileSync(path.join(SRC, name + '.js'), 'utf8');
            const seen = ran.get(name) || new Uint8Array(text.length);
            let at = 0;
            const lines = text.split('\n').map((line, i) => {
                // A line ran when any of its code did, as Node counts it for the worker.
                const from = at + line.length - line.trimStart().length;
                const to = at + line.trimEnd().length;
                at += line.length + 1;
                return `DA:${i + 1},${seen.subarray(from, Math.max(to, from)).some((v) => v === 1) ? 1 : 0}`;
            });
            const branches = Array.from(blocks.get(name) || []).map((b) => b.split('-').map(Number)).sort((a, b) => a[0] - b[0])
                .map(([from, to], i) => `BRDA:${text.slice(0, from).split('\n').length},${i},0,${seen[from + 1] || seen[to - 1] ? 1 : 0}`);
            return ['TN:', 'SF:amd/src/' + name + '.js', ...branches, ...lines, 'end_of_record'].join('\n');
        }).join('\n') + '\n',

        close: async() => {
            await browser.close();
            server.closeAllConnections();
            await new Promise((resolve) => server.close(resolve));
        },
    };
};

module.exports = {start, MODULES};
