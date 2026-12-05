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

namespace local_catquiz\local\attempt;

use advanced_testcase;
use context_course;
use context_module;
use core_question\local\bank\question_edit_contexts;
use local_catquiz\catquiz_handler;
use local_catquiz\catscale;
use local_catquiz\importer\testitemimporter;
use local_catquiz\local\monitoring\timeline;
use local_catquiz\local\question\question_answer_evaluation;
use local_catquiz\teststrategy\progress;
use local_catquiz\testenvironment;
use mod_adaptivequiz\local\attempt;
use question_bank;
use question_engine;
use question_usage_by_activity;

defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/completionlib.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');
require_once($CFG->dirroot . '/question/format.php');
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/editlib.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');
require_once($CFG->dirroot . '/local/catquiz/lib.php');

/**
 * One shared trace of a whole attempt against its golden (Abschlussauftrag 04.12.2026, AP3).
 *
 * An attempt is played through the engine and ended through the host, as a site does. Its trace is the golden
 * `tests/fixtures/attempt_trace_golden.json`. It holds:
 *
 * - the ordered calls of every request (the spans of the attempt trace, by name and depth; mod_adaptivequiz #29 DoD02,
 *   #161 AK11/DoD7);
 * - the input of the estimation in order (the answers the engine reads, question and fraction), the question chosen,
 *   whether it is a pilot, and the abilities after the request (#161 AK11/DoD7, #177 AK4/DoD3);
 * - the fraction of each answer and the records of the question usage (#177 AK4/DoD3);
 * - a repeated slot: the host administers one question a second time, whose later answer the estimation does not read
 *   (#161 DoD7, #177 DoD10);
 * - at the end: the stop, the finalisation through the host (the result rows, the stored snapshot with its graph data),
 *   the grade in the gradebook and the completion (#177 AK4/DoD3).
 *
 * The same attempt is played once more with the caches of the running attempt evicted in the middle (#177 DoD10). Its
 * trace is the same golden: the eviction changes nothing of it.
 *
 * Two attempts: one without pilot questions and one with them (#177 AK4/DoD3: pilot and provenance). With
 * CATQUIZ_ATTEMPT_TRACE_OUT the test writes the trace to that path instead of comparing it - this records older
 * revisions for the comparison before and after (doc/attempt-trace-golden.md). With CATQUIZ_WRITE_GOLDEN it writes the
 * golden.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquiz\catquiz_handler
 * @covers     \local_catquiz\local\attempt\attempt_finalizer
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\catquiz_handler::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\local\attempt\attempt_finalizer::class)]
final class attempt_trace_golden_test extends advanced_testcase {
    /** @var string The golden of the trace. */
    private const GOLDEN = __DIR__ . '/../../fixtures/attempt_trace_golden.json';

    /** @var int The step whose question the host administers a second time, right after its answer. */
    private const REPEATED = 3;

    /** @var int The step before whose request the caches of the running attempt are evicted (eviction case). */
    private const EVICTED = 6;

    /** @var \stdClass The activity. */
    private \stdClass $adaptivequiz;

    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var int The root scale of the pool. */
    private int $rootid;

    /**
     * Imports the simulation pool and creates the activity, with grade and completion.
     */
    public function setUp(): void {
        global $DB, $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->enablecompletion = 1;

        $this->course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $this->adaptivequiz = $this->getDataGenerator()->get_plugin_generator('mod_adaptivequiz')->create_instance([
            'highestlevel' => 10, 'lowestlevel' => 1, 'standarderror' => 14, 'course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionattemptcompleted' => 1,
        ]);
        $qformat = new \qformat_xml();
        $qformat->setContexts((new question_edit_contexts(context_course::instance($this->course->id)))->all());
        $qformat->setCourse($this->course);
        if (class_exists('\core_question\local\bank\question_bank_helper')) {
            $qbank = \core_question\local\bank\question_bank_helper::get_default_open_instance_system_type($this->course, true);
            $category = question_get_default_category(context_module::instance($qbank->id)->id, true);
        } else {
            $category = question_get_default_category(context_course::instance($this->course->id)->id, true);
        }
        if ($category) {
            $qformat->setCategory($category);
        }
        $qformat->setFilename(__DIR__ . '/../../fixtures/simulation.xml');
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
            file_get_contents(__DIR__ . '/../../fixtures/simulation.csv')
        );
        $root = $DB->get_record('local_catquiz_catscales', ['parentid' => 0], '*', MUST_EXIST);
        $root->minscalevalue = -10.0;
        $root->maxscalevalue = 10.0;
        $DB->update_record('local_catquiz_catscales', $root);
        $this->rootid = (int) $root->id;
    }

    /**
     * The cases: two attempts, each also with the caches evicted in the middle.
     *
     * @return array
     */
    public static function cases(): array {
        return [
            'without pilot questions' => ['plain', false],
            'without pilot questions, caches evicted' => ['plain', true],
            'with pilot questions' => ['pilot', false],
            'with pilot questions, caches evicted' => ['pilot', true],
        ];
    }

    /**
     * The trace of an attempt against the golden.
     *
     * @dataProvider cases
     * @param string $name
     * @param bool $evict
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function test_the_trace_of_the_attempt(string $name, bool $evict): void {
        $trace = $this->trace($name === 'pilot', $evict);
        $out = getenv('CATQUIZ_ATTEMPT_TRACE_OUT');
        if ($out) {
            file_put_contents($out . '.' . $name . ($evict ? '.evicted' : '') . '.json', json_encode($trace, JSON_PRETTY_PRINT));
            $this->assertNotEmpty($trace['steps']);
            return;
        }
        $golden = is_readable(self::GOLDEN) ? json_decode(file_get_contents(self::GOLDEN), true) : [];
        if (getenv('CATQUIZ_WRITE_GOLDEN') && !$evict) {
            $golden[$name] = $trace;
            ksort($golden);
            file_put_contents(self::GOLDEN, json_encode($golden, JSON_PRETTY_PRINT) . "\n");
        }
        $this->assertArrayHasKey($name, $golden, 'The golden holds this attempt.');
        $expected = $golden[$name];
        if ($evict) {
            // The request after the eviction reads again what the caches held: its calls are those of the golden and
            // the loads of the evicted entries, in the same order. Everything else is the golden, unchanged.
            $calls = $trace['steps'][self::EVICTED]['calls'];
            $this->assertSame(
                $expected['steps'][self::EVICTED]['calls'],
                array_values(array_intersect($calls, $expected['steps'][self::EVICTED]['calls'])),
                'After the eviction: the calls of the golden, in order.'
            );
            $this->assertNotSame($expected['steps'][self::EVICTED]['calls'], $calls, 'The evicted entries are loaded again.');
            $trace['steps'][self::EVICTED]['calls'] = $expected['steps'][self::EVICTED]['calls'];
        }
        $this->assert_same_trace($expected, $trace, '');

        // What the trace has to show at all, so a golden of a broken attempt cannot pass.
        $steps = $trace['steps'];
        $this->assertGreaterThan(self::EVICTED + 1, count($steps), 'The attempt runs past the eviction.');
        $first = $steps[self::REPEATED];
        $repeated = $steps[self::REPEATED + 1]['repeated'];
        $this->assertSame($first['question'], $repeated['question'], 'The repeated slot has the question again.');
        $this->assertNotSame($first['fraction'], $repeated['fraction'], 'Its later answer differs.');
        $after = $steps[self::REPEATED + 2];
        $this->assertCount(self::REPEATED + 1, $after['input'], 'Each question once in the input of the estimation.');
        $this->assertContains([$first['question'], $first['fraction']], $after['input'], 'With its first answer.');
        $this->assertSame($steps[self::REPEATED + 1]['abilities'], $after['abilities'], 'The later answer moves no ability.');
        $named = $steps[self::REPEATED + 1]['question'];
        $this->assertSame($named, $after['question'], 'The question named and not answered comes again.');
        // The later answer stays in the question usage, its slot graded. The engine takes the request for a reload of the
        // question it named: it neither counts the later answer nor logs it as a later event (doc/attempt-trace-golden.md).
        $this->assertContains([$repeated['slot'], $repeated['fraction'] ? 'gradedright' : 'gradedwrong', 3], $after['usage']);
        $this->assertSame([], $after['later']);
        $this->assertNotEmpty($trace['end']['rows'], 'Result rows.');
        $this->assertSame(1, $trace['end']['result']['resultvalid'], 'A valid result.');
        $this->assertEqualsWithDelta($trace['end']['result']['resultpercent'], $trace['end']['grade'], 1e-5, 'Its grade.');
        $this->assertSame(COMPLETION_COMPLETE, $trace['end']['completion'], 'The activity is complete.');
        $pilots = array_filter(array_column($steps, 'pilot'));
        if ($name === 'pilot') {
            $this->assertNotEmpty($pilots, 'Pilot questions are played.');
        } else {
            $this->assertEmpty($pilots, 'No pilot question.');
        }
    }

    /**
     * Compares a trace with the expected one: floating point values to 1e-9, everything else exactly.
     *
     * @param mixed $expected
     * @param mixed $actual
     * @param string $path
     */
    private function assert_same_trace($expected, $actual, string $path): void {
        if (is_array($expected)) {
            $this->assertIsArray($actual, $path);
            $this->assertSame(array_keys($expected), array_keys($actual), "$path: the keys.");
            foreach ($expected as $key => $value) {
                $this->assert_same_trace($value, $actual[$key], "$path/$key");
            }
            return;
        }
        if (is_float($expected) || is_float($actual)) {
            $this->assertEqualsWithDelta($expected, $actual, 1e-9, $path);
            return;
        }
        $this->assertSame($expected, $actual, $path);
    }

    /**
     * Sets the test up: the scales, the strategy and, for the pilot case, every second question of a scale as pilot.
     *
     * @param bool $pilot
     * @return array scale id => position (root 0, its subscales in the order of their ids)
     */
    private function settings(bool $pilot): array {
        global $DB;
        $data = json_decode(file_get_contents(__DIR__ . '/../../fixtures/testenvironment.json'));
        $data->catquiz_catscales = $this->rootid;
        $data->catscaleid = $this->rootid;
        $scales = [$this->rootid, ...catscale::get_subscale_ids($this->rootid)];
        sort($scales);
        $data->catquiz_catcontext = (int) catscale::get_context_id($this->rootid);
        foreach ($scales as $scaleid) {
            $data->{'catquiz_subscalecheckbox_' . $scaleid} = true;
            // Three feedback ranges per scale, so that every section of the feedback is generated.
            foreach ([1 => [-10, -2], 2 => [-2, 2], 3 => [2, 10]] as $range => [$lower, $upper]) {
                $data->{"feedback_scaleid_limit_lower_{$scaleid}_{$range}"} = $lower;
                $data->{"feedback_scaleid_limit_upper_{$scaleid}_{$range}"} = $upper;
                $data->{"wb_colourpicker_{$scaleid}_{$range}"} = ['3', '5', '6'][$range - 1];
            }
        }
        $data->numberoffeedbackoptionsselect = 3;
        $data->componentid = (string) $this->adaptivequiz->id;
        $data->component = 'mod_adaptivequiz';
        $data->catquiz_selectteststrategy = LOCAL_CATQUIZ_STRATEGY_FASTEST;
        $data->maxquestionsgroup->catquiz_minquestions = 10;
        $data->maxquestionsgroup->catquiz_maxquestions = 30;
        $data->maxquestionsscalegroup->catquiz_maxquestionspersubscale = 0;
        $data->maxquestionsscalegroup->catquiz_minquestionspersubscale = 0;
        $data->catquiz_standarderrorgroup->catquiz_standarderror_min = 0.3;
        $data->catquiz_standarderrorgroup->catquiz_standarderror_max = 1.0;
        $data->catquiz_pp_min_inc = 0.05;
        $data->catquiz_includepilotquestions = $pilot;
        if ($pilot) {
            $data->catquiz_pilotratio = 30;
            // Calculated, not confirmed and never answered: below the threshold of answers, so a pilot.
            $params = $DB->get_records_sql(
                'SELECT p.id, q.name FROM {local_catquiz_itemparams} p JOIN {question} q ON q.id = p.componentid'
            );
            foreach ($params as $param) {
                if (preg_match('~-0[13579]$~', $param->name)) {
                    $DB->set_field('local_catquiz_itemparams', 'status', LOCAL_CATQUIZ_STATUS_CALCULATED, ['id' => $param->id]);
                }
            }
        }
        $data->json = json_encode($data);
        (new testenvironment($data))->save_or_update();
        return array_flip($scales);
    }

    /**
     * Plays the attempt and ends it through the host; returns its trace. Scales are named by position, questions by
     * name: ids differ between installations, positions and names do not.
     *
     * @param bool $pilot
     * @param bool $evict
     * @return array steps, end
     */
    private function trace(bool $pilot, bool $evict): array {
        global $DB, $USER;
        $position = $this->settings($pilot);
        // The share of pilot questions is drawn with rand() (maybe_return_pilot): the same draws in every run.
        mt_srand(20261205);
        set_config(timeline::CONFIG, 1, 'local_catquiz');
        \cache_helper::purge_all();
        catquiz_handler::prepare_attempt_caches();
        $cm = get_coursemodule_from_instance('adaptivequiz', $this->adaptivequiz->id);
        $context = context_module::instance($cm->id);
        $quba = question_engine::make_questions_usage_by_activity('mod_adaptivequiz', $context);
        $quba->set_preferred_behaviour('deferredfeedback');
        $attemptid = (int) (new attempt($this->adaptivequiz, $USER->id))->get_attempt()->id;
        $name = fn($id) => (string) $DB->get_field('question', 'name', ['id' => $id]);
        $steps = [];
        $questionids = [];
        $status = '';
        for ($i = 0; $i < 40; $i++) {
            if ($evict && $i === self::EVICTED) {
                foreach (['adaptivequizattempt', 'progresscurrent'] as $area) {
                    // Revisions before 2026112701 have no cache progresscurrent.
                    if (\cache_config::instance()->get_definition_by_id('local_catquiz/' . $area)) {
                        \cache::make('local_catquiz', $area)->purge();
                    }
                }
            }
            timeline::reset();
            $record = $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid], '*', MUST_EXIST);
            $attemptrecord = (new attempt($this->adaptivequiz, $record->userid))->get_attempt();
            $attemptrecord->questionsattempted = (int) ($attemptrecord->questionsattempted ?? 0);
            $result = catquiz_handler::fetch_question_id((int) $this->adaptivequiz->id, 'mod_adaptivequiz', $attemptrecord);
            $step = [
                'calls' => array_map(fn($span) => str_repeat('  ', (int) $span['depth']) . $span['name'], timeline::get_spans()),
            ];
            $progress = $this->progress($attemptid);
            $step['input'] = [];
            foreach ($progress ? (array) $progress->get_responses() : [] as $questionid => $response) {
                $step['input'][] = [$name($questionid), (float) ((array) $response)['fraction']];
            }
            $step['abilities'] = [];
            foreach ($progress ? $progress->get_abilities() : [] as $scaleid => $ability) {
                if (isset($position[$scaleid])) {
                    $step['abilities'][$position[$scaleid]] = (float) $ability;
                }
            }
            ksort($step['abilities']);
            if (empty($result[0])) {
                $status = (string) ($result[2] ?? '');
                $steps[] = $step;
                break;
            }
            $step['later'] = [];
            $laterresponses = $progress && method_exists($progress, 'get_later_responses') ? $progress->get_later_responses() : [];
            foreach ($laterresponses as $later) {
                $later = (array) $later;
                $step['later'][] = [$name($later['questionid']), (int) $later['slot'], (float) $later['fraction']];
            }
            $step['question'] = $name($result[0]);
            $last = $progress ? $progress->get_last_question() : null;
            $step['pilot'] = (bool) ($last->is_pilot ?? false);
            $right = $i % 3 !== 1;
            if ($i === self::REPEATED + 1) {
                // The host administers the question of the step before a second time - a reload, a resumed request -
                // instead of the one named now, and its answer differs: a later answer, taken in by the next request.
                $again = $this->answer($quba, $questionids[self::REPEATED], !$steps[self::REPEATED]['fraction']);
                $step['repeated'] = ['question' => $name($quba->get_question($again)->id), 'slot' => $again,
                    'fraction' => (float) $quba->get_question_fraction($again)];
            } else {
                $slot = $this->answer($quba, (int) $result[0], $right);
                $questionids[$i] = (int) $result[0];
                $step['fraction'] = (float) $quba->get_question_fraction($slot);
            }
            $step['usage'] = $this->usage($quba);
            $record = $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid], '*', MUST_EXIST);
            $record->timemodified = time();
            $record->questionsattempted = ($record->questionsattempted ?? 0) + 1;
            $DB->update_record('adaptivequiz_attempt', $record);
            if ($i === 0) {
                $owner = new attempt($this->adaptivequiz, $record->userid);
                $owner->get_attempt();
                $owner->set_quba_id($quba->get_id());
            }
            $steps[] = $step;
        }
        timeline::reset();
        set_config(timeline::CONFIG, 0, 'local_catquiz');
        return ['steps' => $steps, 'end' => $this->end($attemptid, $status, $context, $position)];
    }

    /**
     * Administers a question in a new slot and answers it, as the host does: the answer, the question finished (only
     * this one), the evaluation, the usage saved.
     *
     * @param question_usage_by_activity $quba
     * @param int $questionid
     * @param bool $right
     * @return int the slot
     */
    private function answer(question_usage_by_activity $quba, int $questionid, bool $right): int {
        $slot = $quba->add_question(question_bank::load_question($questionid));
        $quba->start_question($slot);
        $answer = $quba->get_correct_response($slot)['answer'];
        $quba->process_action($slot, ['answer' => $right ? $answer : ($answer >= 1 ? $answer - 1 : $answer + 1)]);
        $quba->finish_question($slot, time());
        (new question_answer_evaluation($quba))->perform($slot);
        question_engine::save_questions_usage_by_activity($quba);
        return $slot;
    }

    /**
     * The progress of the attempt as the engine keeps it, read without changing it. Null before the first request.
     *
     * @param int $attemptid adaptivequiz_attempt.id
     * @return progress|null
     */
    private function progress(int $attemptid): ?progress {
        global $DB;
        $catattemptid = $DB->get_field('local_catquiz_attempts', 'id', ['attemptid' => $attemptid]);
        return $catattemptid ? progress::load_for_reading((int) $catattemptid) : null;
    }

    /**
     * The records of the question usage: per slot the state, the fraction and the number of its steps.
     *
     * @param question_usage_by_activity $quba
     * @return array
     */
    private function usage(question_usage_by_activity $quba): array {
        global $DB;
        $rows = $DB->get_records_sql(
            'SELECT qa.slot, COUNT(s.id) AS steps, MAX(s.sequencenumber) AS lastsequence
               FROM {question_attempts} qa
               JOIN {question_attempt_steps} s ON s.questionattemptid = qa.id
              WHERE qa.questionusageid = ?
           GROUP BY qa.slot
           ORDER BY qa.slot',
            [$quba->get_id()]
        );
        $usage = [];
        foreach ($rows as $row) {
            $usage[] = [(int) $row->slot, (string) $quba->get_question_state((int) $row->slot), (int) $row->steps];
        }
        return $usage;
    }

    /**
     * The end: the host completes the attempt (CAT model, result, grade, event); the trace keeps the stop, the result
     * rows, the stored snapshot, the grade and the completion.
     *
     * @param int $attemptid
     * @param string $status
     * @param context_module $context
     * @param array $position
     * @return array
     */
    private function end(int $attemptid, string $status, context_module $context, array $position): array {
        global $DB;
        $record = $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid], '*', MUST_EXIST);
        $catquiz = clone $this->adaptivequiz;
        $catquiz->catmodel = 'catquiz';
        adaptivequiz_complete_attempt_record($record, $catquiz, $context, (int) $record->userid, $status);

        $row = $DB->get_record('local_catquiz_attempts', ['attemptid' => $attemptid], '*', MUST_EXIST);
        $name = fn($id) => (string) $DB->get_field('question', 'name', ['id' => $id]);
        $rows = [];
        foreach ($DB->get_records('local_catquiz_personparams', ['attemptid' => $row->id]) as $result) {
            if (isset($position[$result->catscaleid])) {
                $rows[$position[$result->catscaleid]] = [(float) $result->ability, $result->standarderror === null
                    ? null : (float) $result->standarderror];
            }
        }
        ksort($rows);
        $json = json_decode((string) $row->json, true) ?: [];
        $snapshot = [];
        foreach (['personabilities', 'se'] as $part) {
            foreach ((array) ($json[$part] ?? []) as $scaleid => $value) {
                if (isset($position[$scaleid]) && is_numeric(is_array($value) ? ($value['value'] ?? null) : $value)) {
                    $snapshot[$part][$position[$scaleid]] = (float) (is_array($value) ? $value['value'] : $value);
                }
            }
            ksort($snapshot[$part]);
        }
        // The graph of the result page and the comparison, as stored with the snapshot.
        $graph = [];
        $parts = ['graphicalsummary_data', 'personabilities_abilities', 'testaverageability', 'comparetotestaverage_has_worse'];
        foreach ($parts as $part) {
            $graph[$part] = $json[$part] ?? null;
        }
        // Ids differ between installations: the questions by name, the scales by position, no attempt ids.
        foreach ((array) $graph['graphicalsummary_data'] as $index => $point) {
            $point = (array) $point;
            if (isset($point['id'])) {
                $point['id'] = $name((int) $point['id']);
            }
            if (isset($point['questionscale'])) {
                $point['questionscale'] = $position[$point['questionscale']] ?? 'other';
            }
            unset($point['questionattemptid']);
            $graph['graphicalsummary_data'][$index] = $point;
        }
        $abilities = [];
        foreach ((array) $graph['personabilities_abilities'] as $scaleid => $entry) {
            $abilities[$position[$scaleid] ?? 'other'] = $entry;
        }
        ksort($abilities);
        $graph['personabilities_abilities'] = $abilities;
        $grades = grade_get_grades($this->course->id, 'mod', 'adaptivequiz', $this->adaptivequiz->id, $record->userid);
        $grade = $grades->items[0]->grades[$record->userid]->grade ?? null;
        $cm = get_coursemodule_from_instance('adaptivequiz', $this->adaptivequiz->id);
        $completion = (new \completion_info($this->course))->get_data($cm, false, $record->userid);
        $final = $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid], '*', MUST_EXIST);
        $result = [];
        foreach (['stopcode', 'resultstatus', 'resultreason', 'resultlink'] as $field) {
            $result[$field] = property_exists($final, $field) ? $final->$field : 'n/a';
        }
        foreach (['resultvalid'] as $field) {
            $result[$field] = property_exists($final, $field) ? (int) $final->$field : 'n/a';
        }
        foreach (['measure', 'standarderror', 'resultscore', 'resultlower', 'resultupper', 'resultpercent'] as $field) {
            $result[$field] = !property_exists($final, $field) ? 'n/a' : ($final->$field === null ? null : (float) $final->$field);
        }
        // The stored events of the working state, in order (#177; revisions before 2026112701 have none): per event the
        // type, the item, its slot and the step of the usage (by slot and sequence number), fraction, pilot, scale, the
        // version of the item parameters (model and values), difficulty and information, and the estimates it carries -
        // per scale ability, standard error and number of answers (#161 AK11/DoD7: the input and output of each step).
        $events = [];
        if ($DB->get_manager()->table_exists('local_catquiz_progress_steps')) {
            foreach ($DB->get_records('local_catquiz_progress_steps', ['catattemptid' => $row->id], 'seq') as $event) {
                $param = $event->paramid ? $DB->get_record('local_catquiz_itemparams', ['id' => $event->paramid]) : null;
                $stepnumber = $event->questionattemptstepid
                    ? $DB->get_field('question_attempt_steps', 'sequencenumber', ['id' => $event->questionattemptstepid]) : null;
                $estimates = [];
                foreach ((array) json_decode((string) $event->estimatesdelta, true) as $scaleid => $estimate) {
                    $estimates[$position[$scaleid] ?? 'other'] = array_map(
                        fn($value) => $value === null ? null : (float) $value,
                        array_values((array) $estimate)
                    );
                }
                ksort($estimates);
                $events[] = [
                    'type' => (string) $event->eventtype,
                    'item' => $event->itemid ? $name((int) $event->itemid) : null,
                    'slot' => $event->slot === null ? null : (int) $event->slot,
                    'step' => $stepnumber === null || $stepnumber === false ? null : (int) $stepnumber,
                    'fraction' => $event->fraction === null ? null : (float) $event->fraction,
                    'pilot' => $event->ispilot === null ? null : (bool) $event->ispilot,
                    'scale' => $event->catscaleid ? ($position[$event->catscaleid] ?? 'other') : null,
                    'param' => $param ? [(string) $param->model, (float) $param->difficulty, (float) $param->discrimination,
                        (float) $param->guessing, (int) $param->status] : null,
                    'difficulty' => $event->difficulty === null ? null : (float) $event->difficulty,
                    'information' => $event->information === null ? null : (float) $event->information,
                    'estimates' => $estimates,
                ];
            }
        }
        // The setting of the estimation: start value, initial standard error, bounds, limits of the standard error.
        $setting = [];
        $keys = ['ability_before_attempt', 'initial_standarderror', 'lowerscalelimit', 'upperscalelimit', 'se_min', 'se_max',
            'pp_min_inc', 'minimumquestions', 'maximumquestions', 'pilot_ratio', 'pilot_attempts_threshold', 'num_pilot_questions',
            'number_of_testitems_used', 'teststrategy'];
        foreach ($keys as $key) {
            $setting[$key] = $json[$key] ?? null;
        }
        return [
            'status' => $status,
            'setting' => $setting,
            'events' => $events,
            'attemptstate' => (string) $final->attemptstate,
            'result' => $result,
            'catstatus' => (int) $row->status,
            'rows' => $rows,
            'snapshot' => $snapshot,
            'snapshotparts' => array_keys($json),
            'graph' => $graph,
            'grade' => $grade === null ? null : (float) $grade,
            'completion' => (int) $completion->completionstate,
        ];
    }
}
