#!/usr/bin/env node
// What a worker costs while it waits for its planned start (#184 AK06): CPU, memory, processes and web service calls.
//
// Runs the real worker (worker/run_attempt.js) against a local stand-in of Moodle's REST server that answers every claim
// with "not yet, in an hour" and every heartbeat with "go on" — the state of a worker the server holds back. Samples
// the worker's process from /proc (this measurement only; nothing in the plugin reads the operating system) and counts
// the calls by function. No Moodle, no database, no browser: a waiting worker starts none.
//
// Usage: node waiting_worker_cost.js <path to worker/run_attempt.js> [seconds=180] [workers=1]
'use strict';

const http = require('http');
const fs = require('fs');
const {spawn} = require('child_process');

const script = process.argv[2];
const seconds = parseInt(process.argv[3] || '180', 10);
const count = parseInt(process.argv[4] || '1', 10);
const calls = {};
const tick = 100; // USER_HZ (clock ticks per second) on Linux.

const server = http.createServer((req, res) => {
    let body = '';
    req.on('data', (c) => {
        body += c;
    });
    req.on('end', () => {
        const fn = new URLSearchParams(body).get('wsfunction') || '?';
        calls[fn] = (calls[fn] || 0) + 1;
        let reply = {};
        if (fn === 'local_catquizlab_job_claim') {
            reply = {hasjob: false, attemptid: 0, admission: 3600, nextdue: 60, refusal: 'notyet', retry: false};
        } else if (fn === 'local_catquizlab_worker_heartbeat') {
            reply = {stop: false, acknowledged: true};
        }
        res.writeHead(200, {'Content-Type': 'application/json'});
        res.end(JSON.stringify(reply));
    });
});

/**
 * CPU seconds (user, system) and resident memory of a process, from /proc.
 *
 * @param {number} pid The process.
 * @returns {{user: number, system: number, rss: number}|null}
 */
function sample(pid) {
    try {
        const stat = fs.readFileSync(`/proc/${pid}/stat`, 'utf8');
        const fields = stat.slice(stat.lastIndexOf(')') + 2).split(' ');
        const status = fs.readFileSync(`/proc/${pid}/status`, 'utf8');
        const rss = Number((status.match(/VmRSS:\s+(\d+)/) || [0, 0])[1]) * 1024;
        return {user: Number(fields[11]) / tick, system: Number(fields[12]) / tick, rss};
    } catch (e) {
        return null;
    }
}

/**
 * The processes below a process (a browser would show here).
 *
 * @param {number} pid The process.
 * @returns {number}
 */
function children(pid) {
    let n = 0;
    for (const entry of fs.readdirSync('/proc')) {
        if (!/^\d+$/.test(entry)) {
            continue;
        }
        try {
            const stat = fs.readFileSync(`/proc/${entry}/stat`, 'utf8');
            const ppid = Number(stat.slice(stat.lastIndexOf(')') + 2).split(' ')[1]);
            if (ppid === pid) {
                n++;
            }
        } catch (e) {
            // Gone meanwhile.
        }
    }
    return n;
}

server.listen(0, '127.0.0.1', () => {
    const port = server.address().port;
    const workers = [];
    for (let i = 1; i <= count; i++) {
        workers.push(spawn(process.execPath, [script, `--base-url=http://127.0.0.1:${port}`, `--worker-id=w-wait-${i}`,
            '--max-idle=3600'], {env: {...process.env, CATQUIZLAB_WORKER_TOKEN: 'local-stand-in'}, stdio: 'ignore'}));
    }
    const first = [];
    const peak = workers.map(() => 0);
    let browsers = 0;
    // Skip the start-up (Node and Puppeteer loading): measured from second 10.
    setTimeout(() => {
        workers.forEach((w, i) => {
            first[i] = sample(w.pid);
        });
        for (const k of Object.keys(calls)) {
            calls[k] = 0;
        }
    }, 10000);
    const every = setInterval(() => {
        workers.forEach((w, i) => {
            const s = sample(w.pid);
            if (s) {
                peak[i] = Math.max(peak[i], s.rss);
            }
            browsers += children(w.pid);
        });
    }, 5000);
    setTimeout(() => {
        clearInterval(every);
        const span = seconds - 10;
        const rows = workers.map((w, i) => {
            const last = sample(w.pid);
            return {
                worker: `w-wait-${i + 1}`,
                alive: last !== null,
                cpuseconds: last && first[i] ? +((last.user + last.system) - (first[i].user + first[i].system)).toFixed(3) : null,
                cpushare: last && first[i] ? +(((last.user + last.system) - (first[i].user + first[i].system)) / span).toFixed(5)
                    : null,
                rssmb: last ? +(last.rss / 1048576).toFixed(1) : null,
                peakrssmb: +(peak[i] / 1048576).toFixed(1),
            };
        });
        const perminute = {};
        for (const [k, v] of Object.entries(calls)) {
            perminute[k] = +(v / count / (span / 60)).toFixed(2);
        }
        console.log(JSON.stringify({measured: new Date().toISOString(), node: process.version, seconds: span, workers: count,
            calls, callsperworkerperminute: perminute, childprocessesseen: browsers, rows}, null, 2));
        workers.forEach((w) => w.kill('SIGTERM'));
        server.close();
    }, seconds * 1000);
});
