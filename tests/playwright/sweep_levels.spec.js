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
 * Varied factors as levels: folded when unused, rows instead of textareas, every bad level refused (#126).
 */

const {test, expect} = require('@playwright/test');
const {follows} = require('./support/page');

const ADMIN = process.env.MOODLE_ADMIN || 'admin';
const PASSWORD = process.env.MOODLE_ADMIN_PASSWORD || '';

const login = async(page) => {
    await page.goto('/login/index.php', {waitUntil: 'networkidle'});
    await page.fill('#username', ADMIN);
    await page.fill('#password', PASSWORD);
    await follows(page, () => page.click('#loginbtn'));
};

test('no empty textareas in the normal view; levels as rows; the single value hidden when varied', async({page}) => {
    await login(page);
    await page.goto('/local/catquizlab/experiment.php', {waitUntil: 'networkidle'});

    // Folded, and no bare textarea anywhere in it.
    const section = page.locator('#id_sweepmore');
    await expect(section.locator('textarea:visible')).toHaveCount(0);
    await expect(page.locator('[data-catquizlab-levels-state="sweepglobalbudgets"]')).toBeHidden();
    await page.locator('#id_sweepmore .ftoggler a, #id_sweepmore legend a').first().click();
    await expect(page.locator('[data-catquizlab-levels-state="sweepglobalbudgets"]')).toContainText('Not varied');
    await expect(section.locator('textarea:visible')).toHaveCount(0);

    // Two levels of the global budget, by keyboard.
    const editor = page.locator('[data-region="catquizlab-levels-sweepglobalbudgets"]');
    await editor.getByRole('button', {name: 'Add level'}).click();
    await page.keyboard.type('10');
    await page.keyboard.press('Tab');
    await page.keyboard.type('15');
    await editor.getByRole('button', {name: 'Add level'}).click();
    await page.keyboard.type('30');
    await page.keyboard.press('Tab');
    await page.keyboard.type('20');
    // Said at the row, in words, before anything is sent.
    await expect(editor.locator('li[data-level="2"] [role="status"]')).toHaveText('The minimum is above the maximum.');
    await expect(editor.locator('li[data-level="2"] input').first()).toHaveAttribute('aria-invalid', 'true');
    await expect(page.locator('#id_sweepglobalbudgets')).toHaveValue('10/15\n30/20');
    await expect(page.locator('[data-catquizlab-levels-state="sweepglobalbudgets"]')).toContainText('Varied: 2 level(s)');
    // The single budget above no longer applies: hidden.
    await expect(page.locator('#id_globalmin')).toBeHidden();

    // Removed again: not varied, the single value back.
    await editor.getByRole('button', {name: 'Remove level 2'}).click();
    await editor.getByRole('button', {name: 'Remove level 1'}).click();
    await expect(page.locator('#id_sweepglobalbudgets')).toHaveValue('');
    await expect(page.locator('#id_globalmin')).toBeVisible();
});

test('a bad level is refused on saving, with its line; good levels come back as rows after saving', async({page}) => {
    await login(page);
    await page.goto('/local/catquizlab/experiment.php', {waitUntil: 'networkidle'});
    const name = 'Levels ' + Date.now();
    await page.fill('#id_name', name);
    await page.locator('#id_sweepmore .ftoggler a, #id_sweepmore legend a').first().click();

    // A strength with an unknown key, written as it would be typed into the plain field.
    const strengths = page.locator('[data-region="catquizlab-levels-sweepstrengths"]');
    await strengths.getByRole('button', {name: 'Add level'}).click();
    await strengths.locator('select').first().selectOption('shift');
    await strengths.locator('input').first().fill('1.0');
    const budgets = page.locator('[data-region="catquizlab-levels-sweepglobalbudgets"]');
    await budgets.getByRole('button', {name: 'Add level'}).click();
    await budgets.locator('input').nth(0).fill('10');
    await budgets.locator('input').nth(1).fill('15');
    await budgets.getByRole('button', {name: 'Add level'}).click();
    await budgets.locator('input').nth(2).fill('20');
    await budgets.locator('input').nth(3).fill('30');
    // A level the editor cannot express goes through the field itself and is refused by the server.
    await page.evaluate(() => {
        const area = document.getElementById('id_sweepse');
        area.value = '0.3/0.5\n0.6-0.9';
    });
    await page.click('#id_submitbutton');
    await page.waitForLoadState('networkidle');
    await expect(page.locator('#id_error_sweepse, #fitem_id_sweepse .invalid-feedback').first())
        .toContainText(/Line 2|min\/max/);

    // Fixed: saved; reopened, the levels are rows again.
    await page.evaluate(() => {
        document.getElementById('id_sweepse').value = '0.3/0.5';
    });
    await page.click('#id_submitbutton');
    await page.waitForLoadState('networkidle');
    await expect(page.locator('body')).toContainText(/saved|gespeichert/i);
    const reopened = page.locator('[data-region="catquizlab-levels-sweepglobalbudgets"] li');
    await expect(reopened).toHaveCount(2);
    await expect(reopened.nth(1).locator('input').first()).toHaveValue('20');
    await expect(page.locator('[data-catquizlab-levels-state="sweepstrengths"]')).toContainText('Varied: 1 level(s)');
});

test('several strategies with levels: each level a row with its own name, twins refused, the preview multiplies', async({page}) => {
    // #126: strategies × levels, as the server will create them, and the editor's checks named per row.
    await login(page);
    await page.goto('/local/catquizlab/experiment.php', {waitUntil: 'networkidle'});
    await page.fill('#id_name', 'Strategies and levels ' + Date.now());
    // Every section open, as somebody filling the whole form has it.
    const expand = page.locator('a.collapseexpand').first();
    if (await expand.count() && !(await expand.getAttribute('class')).includes('collapse-all')) {
        await expand.click();
    }
    await page.selectOption('#id_sweepstrategies', ['fastest', 'allsubs', 'relsubs']);
    // A pool every strategy can play within its budget: 2 × 2 subscales, one question each at least.
    await page.fill('#id_poolcategories', '2');
    await page.fill('#id_poolsubcategories', '2');
    await page.fill('#id_subscalemin', '1');

    const budgets = page.locator('[data-region="catquizlab-levels-sweepglobalbudgets"]');
    for (const [min, max] of [['10', '15'], ['20', '30'], [' 10 ', '15']]) {
        await budgets.getByRole('button', {name: 'Add level'}).click();
        await budgets.locator('li').last().locator('input').nth(0).fill(min);
        await budgets.locator('li').last().locator('input').nth(1).fill(max);
    }
    // Each field named with its level, in words a screen reader reads.
    await expect(budgets.getByRole('textbox', {name: 'Minimum of level 3'})).toHaveCount(1);
    await expect(budgets.getByRole('button', {name: 'Remove level 3'})).toHaveCount(1);
    // The third is the first again, only spelt differently: said at the row, as the server would.
    await expect(budgets.locator('li[data-level="3"] [role="status"]')).toHaveText('The same level twice.');
    await budgets.getByRole('button', {name: 'Remove level 3'}).click();
    await expect(budgets.locator('li')).toHaveCount(2);
    await expect(budgets.locator('[role="status"]').filter({hasText: /\S/})).toHaveCount(0);

    // Disturbance strengths: the keys by name, an unknown one impossible to choose.
    const strengths = page.locator('[data-region="catquizlab-levels-sweepstrengths"]');
    await strengths.getByRole('button', {name: 'Add level'}).click();
    const keys = await strengths.locator('select option').allTextContents();
    expect(keys).toEqual(expect.arrayContaining(['Shift (shift)', 'Factor (factor)', 'Standard deviation (sd)']));

    await strengths.getByRole('button', {name: 'Remove level 1'}).click();
    await page.click('#id_previewbutton');
    await page.waitForLoadState('networkidle');
    await expect(page.locator('[data-region="catquizlab-preview-unsaved"]')).toBeVisible();
    // Three strategies × two budgets.
    const cells = await page.locator('.card', {hasText: 'Sweep preview'}).locator('li').first().locator('strong').innerText();
    expect(Number(cells)).toBe(6);
});

test('#191 AK03: the budget check in the browser uses the swept levels, as the run does', async({page}) => {
    await login(page);
    await page.goto('/local/catquizlab/experiment.php', {waitUntil: 'networkidle'});
    const expand = page.locator('a.collapseexpand').first();
    if (await expand.count() && !(await expand.getAttribute('class')).includes('collapse-all')) {
        await expand.click();
    }
    // The CAT has no subscale budgets (#191 AK02): the shared subscale fields are not offered for it.
    await page.selectOption('#id_strategy', 'fastest');
    await expect(page.locator('#id_subscalemin')).toBeHidden();
    await expect(page.locator('#id_subscalemin')).toBeDisabled();
    await page.selectOption('#id_strategy', 'allsubs');
    await expect(page.locator('#id_subscalemin')).toBeEnabled();
    await page.fill('#id_poolcategories', '1');
    await page.fill('#id_poolsubcategories', '9');
    await page.fill('#id_poolitems', '25');
    await page.fill('#id_globalmin', '27');
    await page.fill('#id_globalmax', '34');
    await page.fill('#id_subscalemin', '3');
    await page.fill('#id_subscalemax', '5');
    const box = page.locator('[data-catquizlab-feasibility]');
    await expect(box).toBeHidden();

    // One possible and one impossible swept level: the impossible one is said.
    const editor = page.locator('[data-region="catquizlab-levels-sweepglobalbudgets"]');
    for (const [min, max] of [['27', '34'], ['300', '400']]) {
        await editor.getByRole('button', {name: 'Add level'}).click();
        await page.keyboard.type(min);
        await page.keyboard.press('Tab');
        await page.keyboard.type(max);
    }
    await expect(page.locator('#id_sweepglobalbudgets')).toHaveValue('27/34\n300/400');
    await expect(box).toBeVisible();
    await expect(box).toContainText('300');

    // Without the impossible level, nothing is said.
    await editor.getByRole('button', {name: 'Remove level 2'}).click();
    await expect(page.locator('#id_sweepglobalbudgets')).toHaveValue('27/34');
    await expect(box).toBeHidden();
});
