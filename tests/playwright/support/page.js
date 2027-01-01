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
 * Waiting for what an action sets going, not for what was there before it.
 *
 * "Click, then wait for networkidle" returns at once while the old page still stands, which is idle: the next step then
 * races the page change (CI of 29.12.2026, Moodle 5.2: a confirmation never reached the server). And a window made
 * narrower changes colours and places over some tenths of a second: what is measured or clicked meanwhile is neither the
 * wide nor the narrow page (the same CI: a contrast of 1.84 in the middle of a change from one readable tab to another).
 */

/**
 * Wait until Moodle's own scripts of the page have started and have nothing under way, as Moodle's Behat steps do.
 *
 * On a busy machine they start after the network was quiet for half a second. A login page left just then still sends its
 * first request with the session the login has ended, and the answer brings a new, empty one: logged in, and out again.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
const ready = (page) => page.waitForFunction(() => typeof M === 'undefined' || !M.util || !M.util.pending_js
    || document.readyState === 'complete' && M.util.pending_js.length === 0);

/**
 * Do something that opens another page, once this one is ready, and wait until that page is there and quiet.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {function(): Promise<*>} act What opens it.
 */
const follows = async(page, act) => {
    await ready(page);
    await Promise.all([page.waitForNavigation({waitUntil: 'networkidle'}), act()]);
};

/**
 * Wait until the page has taken its new shape: laid out, every transition that ends has ended, and the window stands still.
 *
 * From Moodle 5 on the theme scrolls smoothly, for instance to what takes the focus. Such a way is no animation that
 * getAnimations() knows: a place read while the window was still on it was up to 726 pixels from where it came to stand.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
const settled = async(page) => {
    await page.evaluate(async() => {
        const frame = () => new Promise((done) => requestAnimationFrame(done));
        await frame();
        await frame();
        const ending = document.getAnimations().filter((a) => a.effect && a.effect.getComputedTiming().endTime !== Infinity);
        await Promise.all(ending.map((a) => a.finished.catch(() => null)));
        await frame();
        // At rest: in the same place for ten frames in a row that took 150 ms at least; a slow machine draws fewer of them.
        for (let at = window.scrollY, since = performance.now(), frames = 0; frames < 10 || performance.now() - since < 150;) {
            await frame();
            frames++;
            if (window.scrollY !== at) {
                at = window.scrollY;
                since = performance.now();
                frames = 0;
            }
        }
    });
};

/**
 * Give the window another size, and wait until the page has taken it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {number} width In CSS pixels.
 * @param {number} height In CSS pixels.
 */
const resized = async(page, width, height) => {
    await page.setViewportSize({width, height});
    await settled(page);
};

/**
 * Write down what a page's traffic is made of, each part for itself (#212): the page that was asked for and how long the
 * server took over it, who else navigated, and what went on in the background. "Not idle for 120 seconds" said none of it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {{navigations: object[], background: Map<string, object>, asked: function(string): void, sum: function(): object}}
 *     navigations: the main frame's, in order, with who began them; asked(): the next one to this address is the test's.
 */
const traffic = (page) => {
    // Moodle's services by what was asked for, another site by its name, anything else by its path.
    let home = '';
    const part = (url) => url.origin !== home ? `${url.host} (another site)`
        : url.searchParams.get('info') || url.pathname.replace(/\/\d{6,}\//g, '/…/');
    const navigations = [];
    const background = new Map();
    const open = new Map();
    let expected = '';
    const main = (request) => request.isNavigationRequest() && request.frame() === page.mainFrame();
    page.on('request', (request) => {
        const url = new URL(request.url());
        if (!main(request)) {
            open.set(request, Date.now());
            return;
        }
        home = home || url.origin;
        const ours = expected !== '' && new URL(expected, url).href === url.href;
        expected = ours ? '' : expected;
        open.set(request, {by: ours ? 'test' : 'page', method: request.method(), path: url.pathname, status: 0, serverms: null,
            at: Date.now()});
        navigations.push(open.get(request));
    });
    const ended = async(request, failure) => {
        const entry = open.get(request);
        open.delete(request);
        if (entry === undefined) {
            return;
        }
        if (typeof entry === 'object') {
            const timing = request.timing();
            entry.serverms = timing.responseStart >= 0 ? Math.round(timing.responseStart - Math.max(0, timing.requestStart)) : null;
            entry.status = failure ? 0 : ((await request.response()) || {status: () => 0}).status();
            entry.failure = failure || undefined;
            return;
        }
        const url = new URL(request.url());
        const name = part(url);
        const line = background.get(name) || {n: 0, failed: 0, longestms: 0};
        line.n++;
        line.failed += failure ? 1 : 0;
        line.longestms = Math.max(line.longestms, Date.now() - entry);
        background.set(name, line);
    };
    page.on('requestfinished', (request) => ended(request, ''));
    page.on('requestfailed', (request) => ended(request, (request.failure() || {errorText: 'failed'}).errorText));
    return {
        navigations,
        background,
        asked: (address) => {
            expected = address;
        },
        sum: () => {
            const ours = navigations.filter((n) => n.by === 'test' && n.serverms !== null).map((n) => n.serverms);
            const own = navigations.filter((n) => n.by === 'page');
            return {
                looks: navigations.length - own.length,
                serverms: {max: Math.max(0, ...ours), mean: Math.round(ours.reduce((a, b) => a + b, 0) / Math.max(1, ours.length))},
                ownnavigations: own.length,
                replaced: navigations.filter((n) => n.failure).length,
                background: Object.fromEntries([...background].filter(([name]) => /^local_|^core_|another site/.test(name))),
                stillopen: [...open].filter(([, entry]) => typeof entry === 'number').map(([request, since]) => ({
                    path: part(new URL(request.url())), ms: Date.now() - since})),
            };
        },
    };
};

/**
 * Ask the page for something that a function in it reads at one moment; asked again where the page was replaced meanwhile.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {function(*): *} look Runs in the page; what it returns is waited for until it is not null.
 * @param {*} about Its argument.
 * @param {number} timeout In milliseconds.
 * @returns {Promise<*>}
 */
const read = async(page, look, about, timeout = 30000) => {
    const until = Date.now() + timeout;
    for (;;) {
        try {
            const handle = await page.waitForFunction(look, about, {timeout: Math.max(1, until - Date.now())});
            return await handle.jsonValue();
        } catch (error) {
            // The page reloads itself between the reading and its answer: read from the new one. Nothing else is asked again.
            if (!/Execution context was destroyed|JSHandle is disposed|Cannot find context/.test(String(error.message))
                || Date.now() >= until) {
                throw error;
            }
        }
    }
};

/**
 * Open an address, and wait for what the page has to show — not for a quiet network (#212).
 *
 * The progress page asks the server every two seconds and reloads itself when its shape changes. It is quiet when a poll
 * happens to be answered in time, and was not for 120 seconds while the workers played (CI of 31.12.2026, Moodle 5.2; the
 * server answered every request of theirs in under 0.2 seconds). What is waited for instead is the answer to this request
 * and then the state itself, read in one go.
 *
 * Two navigations at once: the page keeps its own reload back once it is being left (page_leaving.php). One that was on its
 * way before goes to the same address and takes the place of ours or the other way round; either way the page that stands
 * then was made after this call. Every other interruption is the failure it is.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} address Where to.
 * @param {function(*): *} look Runs in the page: what it shows, or null while it is not there.
 * @param {*} about Its argument.
 * @param {?object} seen traffic() of the page.
 * @returns {Promise<*>} What look() returned.
 */
const open = async(page, address, look, about, seen = null) => {
    if (seen) {
        seen.asked(address);
    }
    try {
        const response = await page.goto(address, {waitUntil: 'commit'});
        if (response && response.status() >= 400) {
            throw new Error(`${address} answered HTTP ${response.status()}`);
        }
    } catch (error) {
        const other = /interrupted by another navigation to "([^"]+)"/.exec(String(error.message));
        if (!other || new URL(other[1]).href !== new URL(address, other[1]).href) {
            throw error;
        }
    }
    return read(page, look, about);
};

module.exports = {follows, open, read, settled, resized, traffic};
