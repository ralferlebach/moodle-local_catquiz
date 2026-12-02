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

/**
 * The number of items of a test environment counts the items of the context the test takes its items from (issue #157,
 * audit of the call sites, 01.12.2026). The same scales in another context do not count.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquiz\testenvironment
 */
#[\PHPUnit\Framework\Attributes\CoversClass(testenvironment::class)]
final class testenvironment_num_items_test extends advanced_testcase {
    /**
     * Items of the active scales in the context of the root scale count, those in another context do not.
     */
    public function test_the_items_of_the_context_of_the_test(): void {
        global $DB;
        $this->resetAfterTest();
        $now = time();
        $scale = fn(int $parentid, int $contextid) => (int) $DB->insert_record('local_catquiz_catscales', (object) [
            'parentid' => $parentid, 'name' => 'scale ' . random_string(4), 'contextid' => $contextid,
            'timecreated' => $now, 'timemodified' => $now,
        ]);
        $root = $scale(0, 7001);
        $child = $scale($root, 0);
        $testid = (int) $DB->insert_record('local_catquiz_tests', (object) [
            'componentid' => 42001, 'component' => 'mod_adaptivequiz', 'catscaleid' => $root, 'contextid' => 7001,
            'courseid' => 1, 'name' => 'test', 'status' => 1, 'timecreated' => $now, 'timemodified' => $now,
            'json' => json_encode(['catquiz_subscalecheckbox_' . $root => '1', 'catquiz_subscalecheckbox_' . $child => '1']),
        ]);
        $item = fn(int $scaleid, int $contextid, int $questionid) => $DB->insert_record('local_catquiz_items', (object) [
            'componentid' => $questionid, 'componentname' => 'question', 'catscaleid' => $scaleid,
            'contextid' => $contextid, 'status' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $item($root, 7001, 1);
        $item($child, 7001, 2);
        foreach ([3, 4, 5] as $questionid) {
            $item($child, 7002, $questionid);
        }
        \cache_helper::purge_all();

        $this->assertSame(2, testenvironment::get_num_items_for_test($testid));
    }
}
