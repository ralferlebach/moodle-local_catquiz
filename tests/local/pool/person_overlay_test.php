<?php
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

namespace local_catquiz;

use advanced_testcase;
use cache;
use local_catquiz\local\attempt_cache;
use local_catquiz\local\pool_revision;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/catquiz/lib.php');

/**
 * The person's overlay on the shared pool (issue #180 AK3, re-audit 02.12.2026): what get_testitems() adds for a
 * person - userid, userattempts, userlastattempttime - goes onto the copy this call returns, never onto the pool in the
 * store or onto the copy another call returned. The definition `runtimepool` is not simple data, so its static
 * acceleration keeps the pool serialized and every read is a copy of its own (cache::static_acceleration_set()).
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversMethod(catscale::class, 'get_testitems')]
final class person_overlay_test extends advanced_testcase {
    /**
     * Two people read the pool in one request; each keeps their own overlay, the stored pool holds none.
     */
    public function test_each_read_of_the_pool_has_its_own_overlay(): void {
        global $DB;
        $this->resetAfterTest();
        $contextid = (int) $DB->insert_record('local_catquiz_catcontext', (object) [
            'name' => 'Overlay context', 'description' => '', 'descriptionformat' => FORMAT_HTML,
            'starttimestamp' => time() - 1000, 'endtimestamp' => time() + 10000,
            'timecreated' => time(), 'timemodified' => time(), 'usermodified' => 0,
        ]);
        $scaleid = (int) $DB->insert_record('local_catquiz_catscales', (object) [
            'parentid' => 0, 'name' => 'Overlay scale', 'contextid' => $contextid,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $questionids = [];
        for ($i = 0; $i < 3; $i++) {
            $question = $generator->create_question('truefalse', null, ['category' => $category->id]);
            $DB->insert_record('local_catquiz_items', (object) [
                'componentid' => $question->id, 'componentname' => 'question', 'catscaleid' => $scaleid,
                'contextid' => $contextid, 'status' => LOCAL_CATQUIZ_TESTITEM_STATUS_ACTIVE,
            ]);
            $questionids[] = (int) $question->id;
        }
        cache::make('local_catquiz', 'runtimepool')->purge();
        pool_revision::cache()->purge();
        $alice = $this->getDataGenerator()->create_user();
        $bob = $this->getDataGenerator()->create_user();
        // Alice has seen the first question three times; Bob nothing. The statistics live in the session of each (the
        // session cache is emptied when the user changes).
        $this->setUser($alice);
        $this->set_stats((int) $alice->id, [$questionids[0] => [3, 1000]]);
        $forher = (new catscale($scaleid))->get_testitems($contextid, false);
        $this->assertSame((int) $alice->id, $forher[$questionids[0]]->userid);
        $this->setUser($bob);
        $this->set_stats((int) $bob->id, []);
        $forhim = (new catscale($scaleid))->get_testitems($contextid, false);

        $this->assertSame((int) $alice->id, $forher[$questionids[0]]->userid, 'Bob\'s read changed Alice\'s copy.');
        $this->assertSame(3, $forher[$questionids[0]]->userattempts);
        $this->assertSame(1000, $forher[$questionids[0]]->userlastattempttime);
        $this->assertNull($forhim[$questionids[0]]->userid);
        $this->assertNull($forhim[$questionids[0]]->userattempts);
        $this->assertNotSame($forher[$questionids[0]], $forhim[$questionids[0]], 'One object for two people.');

        // The pool as the cache gives it out holds nothing of a person.
        $key = catscale::pool_key($contextid, false, $scaleid, []);
        $stored = cache::make('local_catquiz', 'runtimepool')->get($key);
        $this->assertNotFalse($stored);
        foreach ($stored as $item) {
            $this->assertNull($item->userid ?? null);
            $this->assertNull($item->userattempts ?? null);
            $this->assertNull($item->userlastattempttime ?? null);
        }
    }

    /**
     * Sets the question statistics of a person in the session, as catscale::user_question_stats() keeps them.
     *
     * @param int $userid
     * @param array $stats question id => [attempts, last time]
     */
    private function set_stats(int $userid, array $stats): void {
        $key = (new \ReflectionMethod(catscale::class, 'user_stats_key'))->invoke(null, $userid);
        attempt_cache::cache()->set($key, $stats);
    }
}
