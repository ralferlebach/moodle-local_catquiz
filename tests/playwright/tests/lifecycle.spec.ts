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
 * The lifecycle of an attempt in a real browser, over host, CAT model and engine (re-audit 01.12.2026 evening, §3.3
 * and §4): a page whose attempt was deleted or reset meanwhile gets no question form and writes nothing (host #27);
 * a change of the settings of #181/#182 during a CLASSIC and an adaptive attempt is kept with the attempt and in its
 * export, also after the retention removed the working state (#181 DoD02, #182 AK04). No orphans afterwards.
 *
 * Seed: seed_cat_path.php (users catpath_lifecycle, catpath_lifecycleb, catpath_policyclassic, catpath_policyfastest).
 * What the browser cannot see: lifecycle_helper.php.
 *
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {execFileSync} from 'child_process';
import * as path from 'path';
import {expect, Page, test} from '@playwright/test';
import {answer, catpath, loginAs, nextQuestionOrEnd, shownSlot, startAttempt, watchErrors} from '../support/catpath';

test.describe.configure({mode: 'serial', retries: 0});

/**
 * Runs lifecycle_helper.php on the site.
 *
 * @param args
 */
const helper = (...args: string[]): any => {
    const script = path.join(catpath('DIRROOT'), 'local/catquiz/tests/playwright/lifecycle_helper.php');
    return JSON.parse(execFileSync('php', [script, ...args], {encoding: 'utf8'}).trim().split('\n').pop() as string);
};

/**
 * The answer is submitted on a page whose attempt is gone: an error page, no question form, nothing written.
 *
 * @param page
 */
const answerIntoTheVoid = async(page: Page): Promise<void> => {
    await answer(page, true);
    await page.waitForLoadState('domcontentloaded');
    await expect(page.locator('form#responseform')).toHaveCount(0);
    await expect(page.locator('body')).toContainText(/does not exist any more|existiert nicht mehr/i);
};

test.describe('Attempt lifecycle @lifecycle', () => {
    test('host #27: an answer for an attempt deleted meanwhile gets no form and writes nothing', async({page}) => {
        const cmid = catpath('CMID_FASTEST');
        // What the inventory of the activity names before: the seed of the statistics files CAT attempts without a host
        // attempt in some activities (4.5: 12 here). The story must add nothing to it.
        const baseline = helper(`--cmid=${cmid}`, '--username=catpath_lifecycle', '--inventory').problems;
        await loginAs(page, 'lifecycle');
        await startAttempt(page, cmid);
        const before = await shownSlot(page);
        await answer(page, true);
        expect(await nextQuestionOrEnd(page, before)).not.toBeNull();
        // The teacher deletes the attempt while the page shows its second question.
        expect(helper(`--cmid=${cmid}`, '--username=catpath_lifecycle', '--delete').deleted).toBeGreaterThan(0);
        await answerIntoTheVoid(page);
        const state = helper(`--cmid=${cmid}`, '--username=catpath_lifecycle', '--inventory');
        expect(state.rows).toBe(0);
        expect(state.catattempts).toBe(0);
        expect(state.problems, 'nothing left behind by the story').toBe(baseline);
    });

    test('host #27: an answer after a course reset gets no form and starts no new attempt', async({page}) => {
        // In a course of its own: the reset takes every attempt of the course.
        const cmid = catpath('CMID_RESET');
        await loginAs(page, 'lifecycleb');
        await startAttempt(page, cmid);
        helper(`--cmid=${cmid}`, '--reset');
        await answerIntoTheVoid(page);
        const state = helper(`--cmid=${cmid}`, '--username=catpath_lifecycleb', '--inventory');
        expect(state.rows).toBe(0);
        expect(state.catattempts).toBe(0);
        expect(state.problems).toBe(0);
    });

    for (const [user, key] of [['policyclassic', 'CLASSIC'], ['policyfastest', 'FASTEST']]) {
        test(`#181/#182: a change of the settings during a ${key} attempt is kept with it, also after the retention`,
            async({page}) => {
                const errors = watchErrors(page);
                const cmid = catpath('CMID_' + key);
                helper('--population=50', '--penalty=10');
                await loginAs(page, user);
                await startAttempt(page, cmid);
                let slot = await shownSlot(page);
                for (let i = 0; i < 4 && slot !== null; i++) {
                    if (i === 2) {
                        helper('--population=0', '--penalty=0');
                    }
                    await answer(page, i % 2 === 0);
                    slot = await nextQuestionOrEnd(page, slot);
                }
                let state = helper(`--cmid=${cmid}`, `--username=catpath_${user}`, '--policies');
                expect(state.policies.status).toBe('recorded');
                const entries = state.policies.entries;
                expect(entries[0].policy.population).toMatchObject({enabled: true, threshold: 50, source: 'config'});
                expect(entries[0].policy.timepenalty).toMatchObject({enabled: true, days: 10, source: 'config'});
                const last = entries[entries.length - 1];
                // Changed before the third answer: the request of that answer reads the new policies.
                expect(last.fromanswer).toBe(3);
                expect(last.policy.population).toMatchObject({enabled: false, source: 'config'});
                expect(last.policy.timepenalty).toMatchObject({enabled: false, source: 'config'});
                // Played to its end, the attempt keeps them in its result; the retention removes the working state.
                while (slot !== null) {
                    await answer(page, true);
                    slot = await nextQuestionOrEnd(page, slot);
                }
                helper(`--cmid=${cmid}`, `--username=catpath_${user}`, '--retention');
                state = helper(`--cmid=${cmid}`, `--username=catpath_${user}`, '--policies');
                expect(state.policies.source).toBe('attempt');
                expect(state.policies.entries).toEqual(entries);
                expect(state.export).toContain('0:population=50(config),timepenalty=10d(config)');
                expect(state.export).toContain('3:population=off(config),timepenalty=off(config)');
                helper('--population=50', '--penalty=10');
                expect(errors).toEqual([]);
            });
    }
});
