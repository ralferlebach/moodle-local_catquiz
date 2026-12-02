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
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * The settings of issues #181 (minimum population) and #182 (time penalty) in a real browser (re-audit 01.12.2026
 * evening, #181 DoD02, #182 DoD01): saved and read again as the engine reads them - 0, the default, a large value;
 * refused values leave the stored one; English and German; a person without the right does not reach them; the
 * upgrade from a site without them gives the defaults and keeps what is set.
 *
 * What the browser cannot see comes from policy_settings_helper.php on the same machine.
 *
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {execFileSync} from 'child_process';
import * as path from 'path';
import {expect, Page, test} from '@playwright/test';
import {loginAdmin, loginOverHttp, watchErrors} from '../support/catpath';

test.describe.configure({mode: 'serial', retries: 0});

const SETTINGS = '/admin/settings.php?section=local_catquiz_settings';
const POPULATION = '#id_s_local_catquiz_population_minimum';
const PENALTY = '#id_s_local_catquiz_time_penalty_threshold';

/**
 * Runs the helper on the site (the Moodle root is four levels up from here).
 *
 * @param args
 */
const helper = (...args: string[]): any => {
    const script = path.join(__dirname, '..', 'policy_settings_helper.php');
    return JSON.parse(execFileSync('php', [script, ...args], {encoding: 'utf8'}).trim().split('\n').pop() as string);
};

/**
 * Saves values on the settings page and says whether the page reported an error.
 *
 * @param page
 * @param values selector => value
 */
const save = async(page: Page, values: Record<string, string>): Promise<boolean> => {
    await page.goto(SETTINGS);
    for (const [selector, value] of Object.entries(values)) {
        await page.locator(selector).fill(value);
    }
    await Promise.all([page.waitForLoadState('load'), page.locator('#adminsettings button[type="submit"]').click()]);
    return await page.locator('#adminsettings .error, .alert-danger, .form-item .text-danger').count() > 0;
};

test.describe('Settings of #181 and #182 @policies', () => {
    test.beforeAll(() => {
        helper('--prepare');
    });

    test('values are saved and read as the engine reads them; refused ones change nothing', async({page}) => {
        const errors = watchErrors(page);
        await loginAdmin(page);
        // Saved: 0 (off), the default, a large value.
        for (const [population, days, expected] of [
            ['400', '0', {population: {enabled: true, threshold: 400}, timepenalty: {enabled: false, days: 0}}],
            ['0', '10', {population: {enabled: false, threshold: 0}, timepenalty: {enabled: true, days: 10}}],
            ['50', '1', {population: {enabled: true, threshold: 50}, timepenalty: {enabled: true, days: 1}}],
        ] as [string, string, any][]) {
            expect(await save(page, {[POPULATION]: population, [PENALTY]: days}), `${population}/${days}`).toBe(false);
            await page.goto(SETTINGS);
            await expect(page.locator(POPULATION)).toHaveValue(population);
            await expect(page.locator(PENALTY)).toHaveValue(days);
            const config = helper('--config');
            expect(config.stored).toEqual({population_minimum: population, time_penalty_threshold: days});
            expect(config.effective.population).toMatchObject({...expected.population, source: 'config'});
            expect(config.effective.timepenalty).toMatchObject({...expected.timepenalty, source: 'config'});
        }
        // Refused: negative, not a number, beyond the limits (6 and 5 digits). The stored values stay.
        for (const [selector, value] of [
            [POPULATION, '-1'], [POPULATION, 'abc'], [POPULATION, '1234567'], [POPULATION, '1.5'],
            [PENALTY, '-1'], [PENALTY, 'x'], [PENALTY, '100000'],
        ]) {
            expect(await save(page, {[selector]: value}), `${selector} ${value}`).toBe(true);
            expect(helper('--config').stored).toEqual({population_minimum: '50', time_penalty_threshold: '1'});
        }
        expect(errors).toEqual([]);
    });

    test('the settings speak English and German', async({page}) => {
        await loginAdmin(page);
        await page.goto(SETTINGS + '&lang=en');
        await expect(page.locator('#admin-population_minimum')).toContainText('Minimum population');
        await page.goto(SETTINGS + '&lang=de');
        await expect(page.locator('#admin-population_minimum')).toContainText('Mindestgröße der Population für Startwert und Prior');
        await expect(page.locator('#admin-time_penalty_threshold')).toContainText('Wiederholungsverzögerung in Tagen');
        await page.goto(SETTINGS + '&lang=en');
    });

    test('a person without the right does not reach the settings', async({page}) => {
        await loginOverHttp(page, 'policy_nonadmin', 'Policy!23');
        await page.goto(SETTINGS);
        await expect(page.locator(POPULATION)).toHaveCount(0);
        await expect(page.locator(PENALTY)).toHaveCount(0);
    });

    test('the upgrade from a site without the settings gives the defaults and keeps what is set', async() => {
        // From before the settings: both unset - the engine reads its defaults; the upgrade writes them.
        let config = helper('--unset');
        expect(config.stored).toEqual({population_minimum: false, time_penalty_threshold: false});
        expect(config.effective.population).toMatchObject({enabled: true, threshold: 50, source: 'default'});
        expect(config.effective.timepenalty).toMatchObject({enabled: true, days: 10, source: 'default'});
        config = helper('--apply-defaults');
        expect(config.stored).toEqual({population_minimum: '50', time_penalty_threshold: '10'});
        // Set before (0 and 10): an upgrade keeps them.
        helper('--set-population=0');
        config = helper('--apply-defaults');
        expect(config.stored).toEqual({population_minimum: '0', time_penalty_threshold: '10'});
        expect(config.effective.population).toMatchObject({enabled: false, threshold: 0, source: 'config'});
    });
});
