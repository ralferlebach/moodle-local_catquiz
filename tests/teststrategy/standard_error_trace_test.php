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
use context_course;
use context_module;
use core_question\local\bank\question_edit_contexts;
use local_catquiz\catquiz_handler;
use local_catquiz\catscale;
use local_catquiz\importer\testitemimporter;
use local_catquiz\local\attempt\attempt_finalizer;
use local_catquiz\local\question\question_answer_evaluation;
use local_catquiz\testenvironment;
use mod_adaptivequiz\local\attempt;
use question_bank;
use question_engine;

defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');
require_once($CFG->dirroot . '/question/format.php');
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/editlib.php');
require_once($CFG->dirroot . '/local/catquiz/lib.php');

/**
 * The standard error of an attempt step by step, on a controlled fixture (issue #163, re-audit 01.12.2026, DoD3/DoD5).
 *
 * Three strategies play the simulation pool with the same answers (every third answer wrong). The trace - the
 * questions, the status, the standard error of every measured scale after every step, the snapshot and the result
 * rows at the end - is the golden `tests/fixtures/se_trace_golden.json`. A change of the standard error, of a question
 * or of the end turns this test red, also one by a numerical shortcut.
 *
 * The same test file records the trace of older revisions for the comparison before and after 2026102408 (64f1ece):
 * with CATQUIZ_SE_TRACE_OUT it writes the trace there instead of comparing it. Those revisions have no record of the
 * standard error per step; the script of the comparison adds a probe for it (doc/issue-163-se-vergleich.md).
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquiz\teststrategy\preselect_task\addscalestandarderror
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\teststrategy\preselect_task\addscalestandarderror::class)]
final class standard_error_trace_test extends advanced_testcase {
    /** @var string The golden of the trace. */
    private const GOLDEN = __DIR__ . '/../fixtures/se_trace_golden.json';

    /** @var \stdClass The activity. */
    private \stdClass $adaptivequiz;

    /** @var int The root scale of the pool. */
    private int $rootid;

    /** @var string The message of the end of the last trace (recorded with CATQUIZ_SE_TRACE_OUT only). */
    private string $message = '';

    /**
     * Imports the simulation pool and creates the activity.
     */
    public function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $this->adaptivequiz = $this->getDataGenerator()->get_plugin_generator('mod_adaptivequiz')->create_instance([
            'highestlevel' => 10, 'lowestlevel' => 1, 'standarderror' => 14, 'course' => $course->id,
        ]);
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
        (new testitemimporter())->execute_testitems_csv_import(
            (object) ['delimiter_name' => 'semicolon', 'encoding' => null, 'dateparseformat' => null],
            file_get_contents(__DIR__ . '/../fixtures/simulation.csv')
        );
        $root = $DB->get_record('local_catquiz_catscales', ['parentid' => 0], '*', MUST_EXIST);
        $root->minscalevalue = -10.0;
        $root->maxscalevalue = 10.0;
        $DB->update_record('local_catquiz_catscales', $root);
        $this->rootid = (int) $root->id;
    }

    /**
     * The strategies of the trace.
     *
     * @return array
     */
    public static function strategies(): array {
        return [
            'CLASSIC' => ['CLASSIC', LOCAL_CATQUIZ_STRATEGY_CLASSIC],
            'FASTEST' => ['FASTEST', LOCAL_CATQUIZ_STRATEGY_FASTEST],
            'RELSUBS' => ['RELSUBS', LOCAL_CATQUIZ_STRATEGY_RELSUBS],
        ];
    }

    /**
     * The trace of a strategy against its golden.
     *
     * @dataProvider strategies
     * @param string $name
     * @param int $strategy
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('strategies')]
    public function test_the_trace_of_the_standard_error(string $name, int $strategy): void {
        $trace = $this->trace($strategy);
        $out = getenv('CATQUIZ_SE_TRACE_OUT');
        if ($out) {
            $record = $trace + ['message' => $this->message];
            file_put_contents($out . '.' . $name . '.json', json_encode($record, JSON_PRETTY_PRINT));
            $this->assertNotEmpty($trace['ids']);
            return;
        }
        $golden = is_readable(self::GOLDEN) ? json_decode(file_get_contents(self::GOLDEN), true) : [];
        if (getenv('CATQUIZ_WRITE_GOLDEN')) {
            $golden[$name] = $trace;
            ksort($golden);
            file_put_contents(self::GOLDEN, json_encode($golden, JSON_PRETTY_PRINT) . "\n");
        }
        $this->assertArrayHasKey($name, $golden, 'The golden holds this strategy.');
        $expected = $golden[$name];
        $this->assertSame($expected['ids'], $trace['ids'], 'The questions.');
        $this->assertSame($expected['status'], $trace['status'], 'The end.');
        $this->assertSame(array_keys($expected['steps']), array_keys($trace['steps']));
        foreach ($expected['steps'] as $step => $scales) {
            $this->assertSame(array_keys($scales), array_keys($trace['steps'][$step]), "Step $step: the scales measured.");
            foreach ($scales as $scaleid => $se) {
                if ($se === null) {
                    $this->assertNull($trace['steps'][$step][$scaleid], "Step $step, scale $scaleid.");
                    continue;
                }
                $this->assertEqualsWithDelta($se, $trace['steps'][$step][$scaleid], 1e-9, "Step $step, scale $scaleid.");
            }
        }
        foreach (['snapshot', 'rows'] as $part) {
            $this->assertSame(array_keys($expected[$part]), array_keys($trace[$part]), $part);
            foreach ($expected[$part] as $scaleid => $se) {
                $this->assertEqualsWithDelta($se, $trace[$part][$scaleid], 1e-9, "$part, scale $scaleid.");
            }
        }
    }

    /**
     * Plays an attempt with the strategy and returns its trace. Scales are named by their position in the pool (root
     * 0, its subscales in the order of their ids), not by their ids.
     *
     * @param int $strategy
     * @return array ids (names of the questions), status, steps (step => scale => standard error), snapshot, rows
     */
    private function trace(int $strategy): array {
        global $DB, $USER;
        $data = json_decode(file_get_contents(__DIR__ . '/../fixtures/testenvironment.json'));
        $data->catquiz_catscales = $this->rootid;
        $data->catscaleid = $this->rootid;
        $scales = [$this->rootid, ...catscale::get_subscale_ids($this->rootid)];
        sort($scales);
        foreach ($scales as $scaleid) {
            $data->{'catquiz_subscalecheckbox_' . $scaleid} = true;
        }
        $data->componentid = '1';
        $data->component = 'mod_adaptivequiz';
        $data->catquiz_selectteststrategy = $strategy;
        $data->maxquestionsgroup->catquiz_minquestions = 8;
        $data->maxquestionsgroup->catquiz_maxquestions = 14;
        $data->maxquestionsscalegroup->catquiz_maxquestionspersubscale = 0;
        $data->maxquestionsscalegroup->catquiz_minquestionspersubscale = 0;
        $data->catquiz_standarderrorgroup->catquiz_standarderror_min = 0.3;
        $data->catquiz_standarderrorgroup->catquiz_standarderror_max = 1.0;
        $data->catquiz_pp_min_inc = 0.05;
        $data->catquiz_includepilotquestions = false;
        $data->json = json_encode($data);
        (new testenvironment($data))->save_or_update();
        $position = array_flip($scales);
        $probe = getenv('CATQUIZ_SE_PROBE');

        \cache_helper::purge_all();
        catquiz_handler::prepare_attempt_caches();
        $cm = get_coursemodule_from_instance('adaptivequiz', $this->adaptivequiz->id);
        $quba = question_engine::make_questions_usage_by_activity('mod_adaptivequiz', context_module::instance($cm->id));
        $quba->set_preferred_behaviour('deferredfeedback');
        $attemptid = (int) (new attempt($this->adaptivequiz, $USER->id))->get_attempt()->id;
        $ids = [];
        $steps = [];
        $status = null;
        $message = '';
        for ($i = 0; $i < 30; $i++) {
            if ($probe) {
                file_put_contents($probe, json_encode(['step' => $i]) . "\n", FILE_APPEND);
            }
            $record = $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid], '*', MUST_EXIST);
            $attempt = new attempt($this->adaptivequiz, $record->userid);
            $attemptrecord = $attempt->get_attempt();
            // Revisions before 2026111501 read the counter without a default (warning under PHPUnit); as on a site.
            $attemptrecord->questionsattempted = (int) ($attemptrecord->questionsattempted ?? 0);
            $result = catquiz_handler::fetch_question_id(1, 'mod_adaptivequiz', $attemptrecord);
            $steps[$i] = $this->recorded_standard_errors($attemptid, $position);
            if (empty($result[0])) {
                $status = $result[2] ?? null;
                $message = (string) ($result[1] ?? '');
                break;
            }
            $ids[] = (int) $result[0];
            $slot = $quba->add_question(question_bank::load_question($result[0]));
            $quba->start_question($slot);
            $answer = $quba->get_correct_response($slot)['answer'];
            $right = $i % 3 !== 1;
            $quba->process_action($slot, ['answer' => $right ? $answer : ($answer >= 1 ? $answer - 1 : $answer + 1)]);
            $quba->finish_all_questions(time());
            (new question_answer_evaluation($quba))->perform($slot);
            question_engine::save_questions_usage_by_activity($quba);
            $record = $attempt->get_attempt();
            $record->timemodified = time();
            $record->questionsattempted = ($record->questionsattempted ?? 0) + 1;
            $DB->update_record('adaptivequiz_attempt', $record);
            if ($i === 0) {
                $attempt->set_quba_id($quba->get_id());
            }
        }
        $this->message = $message;
        attempt_finalizer::finalize($attemptid, time(), (string) $status);

        $row = $DB->get_record('local_catquiz_attempts', ['attemptid' => $attemptid], '*', MUST_EXIST);
        $json = json_decode((string) $row->json, true);
        $snapshot = [];
        foreach ($json['se'] ?? [] as $scaleid => $se) {
            if (isset($position[$scaleid]) && is_numeric($se)) {
                $snapshot[$position[$scaleid]] = (float) $se;
            }
        }
        ksort($snapshot);
        $rows = [];
        foreach ($DB->get_records('local_catquiz_personparams', ['attemptid' => $row->id]) as $result) {
            if (isset($position[$result->catscaleid]) && $result->standarderror !== null) {
                $rows[$position[$result->catscaleid]] = (float) $result->standarderror;
            }
        }
        ksort($rows);
        // The questions by name: ids differ between installations, the names of the fixture do not.
        $names = array_map(fn($id) => (string) $DB->get_field('question', 'name', ['id' => $id]), $ids);
        return ['ids' => $names, 'status' => (string) $status, 'steps' => $steps, 'snapshot' => $snapshot, 'rows' => $rows];
    }

    /**
     * The standard errors as the history of the attempt keeps them up to now: the estimates of its events
     * (local_catquiz_progress_steps.estimatesdelta, #177), each scale with its last one, by position of the scale. Empty
     * where there is no such history - older revisions, whose probe records the standard errors instead.
     *
     * @param int $attemptid adaptivequiz_attempt.id
     * @param array $position scale id => position
     * @return array position => standard error (null: no information)
     */
    private function recorded_standard_errors(int $attemptid, array $position): array {
        global $DB;
        $catattemptid = $DB->get_field('local_catquiz_attempts', 'id', ['attemptid' => $attemptid]);
        if (!$catattemptid || !$DB->get_manager()->table_exists('local_catquiz_progress_steps')) {
            return [];
        }
        $recorded = [];
        $events = $DB->get_records_select(
            'local_catquiz_progress_steps',
            'catattemptid = :id AND estimatesdelta IS NOT NULL',
            ['id' => $catattemptid],
            'seq',
            'id, seq, estimatesdelta'
        );
        foreach ($events as $event) {
            foreach ((array) json_decode((string) $event->estimatesdelta, true) as $scaleid => $estimate) {
                if (isset($position[$scaleid])) {
                    $recorded[$position[$scaleid]] = isset($estimate[1]) ? (float) $estimate[1] : null;
                }
            }
        }
        ksort($recorded);
        return $recorded;
    }
}
