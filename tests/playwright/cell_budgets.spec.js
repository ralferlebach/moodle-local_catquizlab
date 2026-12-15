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
 * A cell's own budgets are checked in the browser as the server checks them (#191 AK03/AK04, re-audit 11.12.2026): the
 * cell's own budget over the strategy's, over the swept level, over the shared field. Client, server and the reopened
 * form agree; save, reload and copy lose nothing; English, German (decimal comma, #192) and a narrow screen.
 */

const {test, expect} = require('@playwright/test');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';

const login = async(page) => {
    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', ADMIN);
    await page.fill('#password', PASSWORD);
    await page.click('#loginbtn');
    await page.waitForLoadState('networkidle');
};

const expandAll = async(page) => {
    const expand = page.locator('a.collapseexpand').first();
    if (await expand.count() && !(await expand.getAttribute('class')).includes('collapse-all')) {
        await expand.click();
    }
};

/**
 * A saved experiment of the 9 × 25 pool: allsubs, two feasible levels of the global budget — two cells with rows of
 * their own budgets when it is opened again.
 *
 * @param {object} page The page.
 * @param {string} lang The interface language.
 * @returns {Promise<string>} The edit page's URL.
 */
const savedTwoCells = async(page, lang) => {
    await page.goto('/local/catquizlab/experiment.php?lang=' + lang, {waitUntil: 'networkidle'});
    await page.fill('#id_name', `Cell budgets ${lang} ${Date.now()}`);
    await expandAll(page);
    await page.selectOption('#id_strategy', 'allsubs');
    await page.fill('#id_poolcategories', '1');
    await page.fill('#id_poolsubcategories', '9');
    await page.fill('#id_poolitems', '25');
    await page.fill('#id_globalmin', '27');
    await page.fill('#id_globalmax', '34');
    await page.fill('#id_subscalemin', '3');
    await page.fill('#id_subscalemax', '5');
    await page.evaluate(() => {
        document.getElementById('id_sweepglobalbudgets').value = '27/34\n30/34';
        document.getElementById('id_sweepglobalbudgets').dispatchEvent(new Event('change', {bubbles: true}));
    });
    await page.click('#id_submitbutton');
    await page.waitForLoadState('networkidle');
    await expect(page.locator('[data-catquizlab-cell]')).toHaveCount(2);
    return page.url();
};

/**
 * The cell row whose swept global level is the one given.
 *
 * @param {object} page The page.
 * @param {string} level e.g. "30/34".
 * @returns {Promise<string>} Its field prefix.
 */
const cellPrefix = async(page, level) => page.locator(`[data-catquizlab-cell][data-global="${level}"]`)
    .getAttribute('data-catquizlab-cell');

for (const [lang, viewport] of [['en', {width: 1280, height: 900}], ['de', {width: 375, height: 800}]]) {
    test(`#191 a cell's own budget is checked in the browser as on the server (${lang}, ${viewport.width}px)`, async({page}) => {
        await page.setViewportSize(viewport);
        await login(page);
        const url = await savedTwoCells(page, lang);
        await expandAll(page);
        const box = page.locator('[data-catquizlab-feasibility]');
        await expect(box).toBeHidden();

        // The cell 30/34 given 300/400 of its own: impossible with 9 × 25, said in the browser — by the cell's own budget,
        // which the combinations alone would not know.
        const prefix = await cellPrefix(page, '30/34');
        await page.fill(`#id_${prefix}globalmin`, '300');
        await page.fill(`#id_${prefix}globalmax`, '400');
        await expect(box).toBeVisible();
        await expect(box).toHaveAttribute('role', 'alert');
        await expect(box).toContainText('300');
        // The server says the same, on the cell's row.
        await page.click('#id_submitbutton');
        await page.waitForLoadState('networkidle');
        await expect(page.locator(`#fgroup_id_${prefix}group, #id_error_${prefix}group`).first()).toContainText('300');

        // A feasible own budget: nothing said, here or there; saved.
        await page.fill(`#id_${prefix}globalmin`, '28');
        await page.fill(`#id_${prefix}globalmax`, '33');
        await expect(box).toBeHidden();
        await page.click('#id_submitbutton');
        await page.waitForLoadState('networkidle');
        await expect(page.locator('body')).toContainText(/saved|gespeichert/i);

        // Reloaded: the cell's own budget as saved, the other cell's empty (it follows the levels).
        await page.goto(url, {waitUntil: 'networkidle'});
        await expandAll(page);
        const again = await cellPrefix(page, '30/34');
        await expect(page.locator(`#id_${again}globalmin`)).toHaveValue('28');
        await expect(page.locator(`#id_${again}globalmax`)).toHaveValue('33');
        const other = await cellPrefix(page, '27/34');
        await expect(page.locator(`#id_${other}globalmin`)).toHaveValue('');
        await expect(box).toBeHidden();

        // The SE bound in the language's decimal mark (#192): typed with the other mark, read and shown in this one.
        const mark = lang === 'de' ? ',' : '.';
        await page.fill('#id_semin', lang === 'de' ? '0.4' : '0,4');
        await page.click('#id_submitbutton');
        await page.waitForLoadState('networkidle');
        await expect(page.locator('body')).toContainText(/saved|gespeichert/i);
        await page.goto(url, {waitUntil: 'networkidle'});
        await expandAll(page);
        await expect(page.locator('#id_semin')).toHaveValue(`0${mark}4`);
        // A number that is none is refused, not read as 0 or infinity.
        await page.fill('#id_semin', '1e999');
        await page.click('#id_submitbutton');
        await page.waitForLoadState('networkidle');
        await expect(page.locator('#id_error_semin, #fitem_id_semin .invalid-feedback').first()).not.toBeEmpty();
    });
}

test('#191 a copy keeps the cells\' own budgets', async({page}) => {
    await login(page);
    await savedTwoCells(page, 'en');
    await expandAll(page);
    const prefix = await cellPrefix(page, '30/34');
    await page.fill(`#id_${prefix}globalmin`, '29');
    await page.fill(`#id_${prefix}globalmax`, '32');
    await page.click('#id_submitbutton');
    await page.waitForLoadState('networkidle');
    const id = new URL(page.url()).searchParams.get('id');
    // The copy by its button, a POST (#129), as the read-only notice offers it; the copy opens at its own id.
    const opened = page.waitForURL((u) => u.pathname.endsWith('/local/catquizlab/experiment.php')
        && u.searchParams.get('id') !== null && u.searchParams.get('id') !== id, {waitUntil: 'networkidle'});
    await page.evaluate(async(experimentid) => {
        const form = document.createElement('form');
        form.method = 'post';
        form.action = M.cfg.wwwroot + '/local/catquizlab/experiment.php';
        for (const [name, value] of Object.entries({id: experimentid, action: 'duplicate', sesskey: M.cfg.sesskey})) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.appendChild(input);
        }
        document.body.appendChild(form);
        form.submit();
    }, id);
    await opened;
    expect(new URL(page.url()).searchParams.get('id')).not.toBe(id);
    await expandAll(page);
    const copied = await cellPrefix(page, '30/34');
    await expect(page.locator(`#id_${copied}globalmin`)).toHaveValue('29');
    await expect(page.locator(`#id_${copied}globalmax`)).toHaveValue('32');
});
