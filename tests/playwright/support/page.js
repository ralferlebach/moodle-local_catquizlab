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
 * Do something that opens another page, and wait until that page is there and quiet.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {function(): Promise<*>} act What opens it.
 */
const follows = async(page, act) => {
    await Promise.all([page.waitForNavigation({waitUntil: 'networkidle'}), act()]);
};

/**
 * Wait until the page has taken its new shape: laid out, and every transition that ends has ended.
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

module.exports = {follows, settled, resized};
