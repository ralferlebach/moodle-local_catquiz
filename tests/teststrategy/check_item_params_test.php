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
use context_course;
use context_module;
use core_question\local\bank\question_edit_contexts;
use local_catquiz\importer\testitemimporter;
use local_catquiz\local\model\model_item_param_list;
use local_catquiz\teststrategy\progress;
use local_catquiz\teststrategy\strategy;
use local_catquiz\teststrategy\strategy\teststrategy_fastest;

defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');
require_once($CFG->dirroot . '/question/format.php');
require_once($CFG->dirroot . '/question/editlib.php');
require_once($CFG->dirroot . '/local/catquiz/lib.php');

/**
 * The check of the item parameters before the selection drops exactly the scales without active parameters (issue
 * #161 AK10, re-audit 02.12.2026): the same scales, in the same order, as when every scale's list is loaded - also
 * with fewer loads (a scale with items makes its ancestors non-empty).
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\teststrategy\strategy::class)]
final class check_item_params_test extends advanced_testcase {
    /**
     * A root with items in two branches, and two scales without: one below the root, one below a scale with items.
     *
     * @return array name => scale id, and 'context'
     */
    private function scales(): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $qformat = new \qformat_xml();
        $qformat->setContexts((new question_edit_contexts(context_course::instance($course->id)))->all());
        $qformat->setCourse($course);
        if (class_exists('\core_question\local\bank\question_bank_helper')) {
            $qbank = \core_question\local\bank\question_bank_helper::get_default_open_instance_system_type($course, true);
            $category = question_get_default_category(context_module::instance($qbank->id)->id, true);
        } else {
            $category = question_get_default_category(context_course::instance($course->id)->id, true);
        }
        if ($category) {
            $qformat->setCategory($category);
        }
        $qformat->setFilename(__DIR__ . '/../fixtures/simulation.xml');
        $qformat->setRealfilename('simulation.xml');
        $qformat->setMatchgrades('error');
        $qformat->setCatfromfile(1);
        $qformat->setContextfromfile(1);
        $qformat->setStoponerror(1);
        $qformat->setCattofile(1);
        $qformat->setContexttofile(1);
        $qformat->set_display_progress(false);
        $this->assertTrue($qformat->importprocess());
        $csv = "componentid;status;qtype;model;difficulty;discrimination;guessing;label;catscalename;parentscalenames;"
            . "componentname\n"
            . "0;4;Multiple-Choice;raschbirnbaum;-1.0;1.2;0.0000;SIMA01-00;A1;Simulation|A;question\n"
            . "0;4;Multiple-Choice;raschbirnbaum;0.5;1.1;0.0000;SIMA01-01;A1;Simulation|A;question\n"
            . "0;4;Multiple-Choice;raschbirnbaum;0.2;0.9;0.0000;SIMB01-00;B;Simulation;question\n";
        (new testitemimporter())->execute_testitems_csv_import(
            (object) ['delimiter_name' => 'semicolon', 'encoding' => null, 'dateparseformat' => null],
            $csv
        );
        $ids = $DB->get_records_menu('local_catquiz_catscales', null, '', 'name, id');
        foreach (['C' => 'Simulation', 'D' => 'A'] as $name => $parent) {
            $ids[$name] = \local_catquiz\data\dataapi::create_catscale(new \local_catquiz\data\catscale_structure([
                'name' => $name, 'parentid' => (int) $ids[$parent], 'description' => '',
                'timecreated' => time(), 'timemodified' => time(),
            ]));
        }
        $ids = array_map('intval', $ids);
        $ids['context'] = (int) catscale::get_context_id($ids['Simulation']);
        return $ids;
    }

    /**
     * Runs check_item_params() of a strategy with a progress that records the dropped scales.
     *
     * @param array $ids
     * @param int[] $selected the selected subscales, in their order
     * @param int $contextid 0: no context of the attempt
     * @return int[] the dropped scales, in the order they were dropped
     */
    private function dropped(array $ids, array $selected, int $contextid): array {
        $dropped = [];
        $progress = $this->createMock(progress::class);
        $progress->method('get_selected_subscales')->willReturn($selected);
        $progress->method('drop_scale')->willReturnCallback(function ($scaleid) use (&$dropped, $progress) {
            $dropped[] = (int) $scaleid;
            return $progress;
        });
        $strategy = new teststrategy_fastest();
        $property = new \ReflectionProperty(strategy::class, 'context');
        $property->setAccessible(true);
        $property->setValue($strategy, ['catscaleid' => $ids['Simulation'], 'contextid' => $contextid, 'progress' => $progress]);
        $method = new \ReflectionMethod(strategy::class, 'check_item_params');
        $method->setAccessible(true);
        $method->invoke($strategy);
        return $dropped;
    }

    /**
     * The same scales dropped, in the same order, as by loading the list of every scale.
     */
    public function test_the_scales_without_parameters_are_dropped_as_before(): void {
        $ids = $this->scales();
        $selected = [$ids['A'], $ids['C'], $ids['A1'], $ids['D'], $ids['B']];
        // The reference: every scale's list loaded, as before the re-audit of 02.12.2026.
        $expected = [];
        foreach ([$ids['Simulation'], ...$selected] as $scaleid) {
            $list = model_item_param_list::get($ids['context'], null, [$scaleid, ...catscale::get_subscale_ids($scaleid)]);
            if ($list->count() === 0) {
                $expected[] = $scaleid;
            }
        }
        $this->assertSame([$ids['C'], $ids['D']], $expected, 'The fixture: C and D have no items.');
        $this->assertSame($expected, $this->dropped($ids, $selected, $ids['context']));
        // Without the context of the attempt, every scale in its own context: the same.
        $this->assertSame($expected, $this->dropped($ids, $selected, 0));
    }
}
