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

namespace local_catquiz\teststrategy;

use advanced_testcase;
use local_catquiz\local\data_revision;
use local_catquiz\local\monitoring\timeline;
use local_catquiz\local\status;
use local_catquiz\teststrategy\preselect_task\remove_uncalculated;

defined('MOODLE_INTERNAL') || die();
global $CFG;

require_once(__DIR__ . '/classic_hierarchy_trait.php');

/**
 * Issue #64, the diagnosis of the end of a selection: the stage that emptied the pool (D64a) and the items a filter
 * dropped for a fault of their parameters (D64b).
 *
 * The pool of the report (24 calculated items, CLASSIC), played through the real selection - without the trace and
 * without store_debug_info, as in the report. Each case changes the fixture in one place only.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\teststrategy\strategy::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\teststrategy\preselect_task\remove_uncalculated::class)]
final class issue64_diagnosis_test extends advanced_testcase {
    use classic_hierarchy_trait;

    /**
     * The pool of the report, without store_debug_info and without the trace.
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('store_debug_info', 0, 'local_catquiz');
        $this->set_up_hierarchy();
    }

    /**
     * Unsets the switches of the testing classes again.
     */
    public function tearDown(): void {
        $this->unset_testing_switches();
        parent::tearDown();
    }

    /**
     * Leaves the given questions without active parameters - uncalculated items, as remove_uncalculated sees them: the
     * pool reads no model for them.
     *
     * @param array $questionids
     */
    private function drop_models(array $questionids): void {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal($questionids);
        $select = "componentname = 'question' AND componentid $insql";
        $DB->set_field_select('local_catquiz_items', 'activeparamid', 0, $select, $params);
        data_revision::purge_by_event('changesintestitems');
    }

    /**
     * The diagnosis stored with the CAT attempt.
     *
     * @param int $attemptid adaptivequiz attempt id
     * @return array|null
     */
    private function stored_diagnosis(int $attemptid): ?array {
        global $DB;
        \cache_helper::purge_by_definition('local_catquiz', 'adaptivequizattempt');
        $json = json_decode((string) $DB->get_field('local_catquiz_attempts', 'json', ['attemptid' => $attemptid]), true);
        return $json['selectiondiagnosis'] ?? null;
    }

    /**
     * D64a: after the first answer every other item loses its model. remove_uncalculated then removes the last
     * candidates itself and reports the empty pool - the diagnosis stored with the attempt names that stage and its
     * counts, without trace and store_debug_info. The status of the end is the one it was before.
     */
    public function test_a_filter_that_removes_the_last_candidates_is_named_with_its_counts(): void {
        global $DB;
        $this->settings();
        $this->assertFalse(timeline::enabled(), 'The trace must be off.');
        $this->assertSame('0', (string) get_config('local_catquiz', 'store_debug_info'));
        $all = $DB->get_fieldset_select('local_catquiz_items', 'componentid', "componentname = 'question'");

        [$ids, $status, $attemptid] = $this->play(5, true, function (int $i, array $ids) use ($all) {
            if ($i === 0) {
                $this->drop_models(array_values(array_diff($all, [$ids[0]])));
            }
        });

        $this->assertCount(1, $ids);
        // The end as before: no item left before the minimum.
        $this->assertSame(status::ERROR_NO_REMAINING_QUESTIONS_BEFORE_MINIMUM, $status);
        $diagnosis = $this->stored_diagnosis($attemptid);
        $this->assertIsArray($diagnosis, 'No diagnosis stored with the attempt.');
        $this->assertSame($status, $diagnosis['status']);
        $this->assertSame([
            'stage' => 'remove_uncalculated',
            'status' => status::ERROR_NO_REMAINING_QUESTIONS_BEFORE_MINIMUM,
            'before' => 23,
            'after' => 0,
        ], $diagnosis['failedstage'] ?? null, 'The stage that emptied the pool is not named.');
        $this->assertSame(0, $diagnosis['counts']['remove_uncalculated'] ?? null);
        $this->assertSame(23, $diagnosis['counts']['noremainingquestions'] ?? null, 'The pool before the filter.');
        $this->assertSame(24, $diagnosis['pool']['loaded'] ?? null);
        $this->assertSame(0, $diagnosis['pool']['excluded'] ?? null);
        $this->assertSame(1, $diagnosis['played']);
        $this->assertSame(23, $diagnosis['discarded']['remove_uncalculated']['count'] ?? null);
    }

    /**
     * D64b: one item of the pool has no model. The diagnosis names it - its id and the missing property - and the
     * valid rest of the pool is played as before: every other item, once.
     */
    public function test_an_item_without_model_is_named_and_the_rest_of_the_pool_stays(): void {
        global $DB;
        $this->settings();
        $broken = (int) $DB->get_field_sql(
            "SELECT MIN(componentid) FROM {local_catquiz_items} WHERE componentname = 'question'"
        );
        $this->drop_models([$broken]);
        $item = $DB->get_record('local_catquiz_items', ['componentid' => $broken, 'componentname' => 'question']);

        [$ids, $status, $attemptid] = $this->play(60);

        $this->assertNotContains($broken, $ids);
        $this->assertCount(23, $ids, 'The valid items are not all played.');
        $this->assertSame(23, count(array_unique($ids)));
        $this->assertSame(status::ERROR_NO_REMAINING_QUESTIONS, $status);
        $diagnosis = $this->stored_diagnosis($attemptid);
        $this->assertIsArray($diagnosis);
        $this->assertSame(
            ['count' => 1, 'items' => [['id' => $broken, 'catscaleid' => (int) $item->catscaleid, 'missing' => 'model']]],
            $diagnosis['discarded']['remove_uncalculated'] ?? null,
            'The dropped item is not named.'
        );
        $this->assertSame([], array_diff_key($diagnosis['discarded'], ['remove_uncalculated' => 1]));
    }

    /**
     * D64b: the diagnosis names at most MAXNAMED of the dropped items and counts the others.
     */
    public function test_the_named_items_are_bounded(): void {
        global $DB;
        $this->settings();
        $all = $DB->get_fieldset_select('local_catquiz_items', 'componentid', "componentname = 'question'", null);
        sort($all);
        // Twelve without model: more than MAXNAMED, the other twelve stay valid.
        $this->drop_models(array_slice($all, 0, 12));

        [$ids, , $attemptid] = $this->play(60);

        $this->assertCount(12, $ids, 'The twelve valid items are not all played.');
        $discarded = $this->stored_diagnosis($attemptid)['discarded'] ?? null;
        $this->assertSame(12, $discarded['remove_uncalculated']['count'] ?? null);
        $this->assertCount(remove_uncalculated::MAXNAMED, $discarded['remove_uncalculated']['items']);
        foreach ($discarded['remove_uncalculated']['items'] as $named) {
            $this->assertContains((string) $named['id'], array_map('strval', array_slice($all, 0, 12)));
            $this->assertSame('model', $named['missing']);
        }
    }
}
