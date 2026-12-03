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
use local_catquiz\local\monitoring\timeline;
use local_catquiz\local\question\question_answer_evaluation;
use local_catquiz\teststrategy\progress;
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
 * The effect of the minimum population on a whole run (issue #181 DoD01/02, re-audit 02.12.2026).
 *
 * The goldens of the simulation pool (cold_warm_selection_test::test_policy_goldens) do not tell the population apart:
 * its items lie in subscales, whose abilities decide the selection, and the estimate converges to the same end. Here
 * the same items lie in the root scale only (a flat pool), the scale the population is read for. Each case records
 * what the run actually used - the start value and its standard error, the start and spread of every estimation and
 * how many persons gave them (from the trace of the run, timeline) - with the questions and the estimates after each
 * answer: tests/fixtures/population_effect_goldens.json (CATQUIZ_WRITE_GOLDEN=1). The numbers used are also computed
 * here from the population itself, independently of the engine.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\teststrategy\preselect_task\firstquestionselector::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\teststrategy\preselect_task\updatepersonability::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\local\population_policy::class)]
final class population_effect_test extends advanced_testcase {
    /** @var int Answers per run. */
    private const ANSWERS = 5;

    /** @var float Mean of the population. */
    private const MEAN = 1.5;

    /** @var \stdClass The activity. */
    private \stdClass $adaptivequiz;

    /** @var int The root scale. */
    private int $rootid;

    /** @var int The CAT context. */
    private int $contextid;

    /**
     * Imports the simulation questions with all their items in the root scale.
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
        $this->assertTrue($this->qformat('simulation.xml', $course)->importprocess());
        // The items of the simulation, each in the root scale "Simulation" and no subscale ("0": the root, issue #76).
        $lines = explode("\n", trim((string) file_get_contents(__DIR__ . '/../fixtures/simulation.csv')));
        $flat = [array_shift($lines)];
        foreach ($lines as $line) {
            $cells = explode(';', $line);
            $cells[8] = 'Simulation';
            $cells[9] = '0';
            $flat[] = implode(';', $cells);
        }
        (new testitemimporter())->execute_testitems_csv_import(
            (object) ['delimiter_name' => 'semicolon', 'encoding' => null, 'dateparseformat' => null],
            implode("\n", $flat) . "\n"
        );
        $root = $DB->get_record('local_catquiz_catscales', ['parentid' => 0], '*', MUST_EXIST);
        $root->minscalevalue = -10.0;
        $root->maxscalevalue = 10.0;
        $DB->update_record('local_catquiz_catscales', $root);
        $this->rootid = (int) $root->id;
        $this->contextid = (int) catscale::get_context_id($this->rootid);
        $this->assertSame([], catscale::get_subscale_ids($this->rootid), 'A flat pool.');
        set_config(timeline::CONFIG, 1, 'local_catquiz');
        timeline::reset();
    }

    /**
     * Switches the trace off again.
     */
    public function tearDown(): void {
        putenv('CATQUIZ_TESTING_SKIP_FEEDBACK');
        timeline::reset();
        parent::tearDown();
    }

    /**
     * An XML importer for a fixture file.
     *
     * @param string $filename
     * @param \stdClass $course
     * @return \qformat_xml
     */
    private function qformat(string $filename, \stdClass $course): \qformat_xml {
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
        $qformat->setFilename(__DIR__ . '/../fixtures/' . $filename);
        $qformat->setRealfilename($filename);
        $qformat->setMatchgrades('error');
        $qformat->setCatfromfile(1);
        $qformat->setContextfromfile(1);
        $qformat->setStoponerror(1);
        $qformat->setCattofile(1);
        $qformat->setContexttofile(1);
        $qformat->set_display_progress(false);
        return $qformat;
    }

    /**
     * The settings of the test: FASTEST in the root scale, the first question at the start value (level normal).
     */
    private function settings(): void {
        $data = json_decode(file_get_contents(__DIR__ . '/../fixtures/testenvironment.json'));
        $data->catquiz_catscales = $this->rootid;
        $data->catscaleid = $this->rootid;
        $data->catquiz_catcontext = $this->contextid;
        $data->{'catquiz_subscalecheckbox_' . $this->rootid} = true;
        $data->componentid = (string) $this->adaptivequiz->id;
        $data->component = 'mod_adaptivequiz';
        $data->catquiz_selectteststrategy = LOCAL_CATQUIZ_STRATEGY_FASTEST;
        $data->catquiz_selectfirstquestion = 0;
        $data->maxquestionsgroup->catquiz_minquestions = self::ANSWERS + 2;
        $data->maxquestionsgroup->catquiz_maxquestions = self::ANSWERS + 2;
        $data->maxquestionsscalegroup->catquiz_maxquestionspersubscale = 0;
        $data->maxquestionsscalegroup->catquiz_minquestionspersubscale = 0;
        $data->catquiz_standarderrorgroup->catquiz_standarderror_min = 0.0001;
        $data->catquiz_standarderrorgroup->catquiz_standarderror_max = 10.0;
        $data->catquiz_pp_min_inc = 0.0001;
        $data->catquiz_includepilotquestions = false;
        $data->catquiz_pilotratio = 0;
        $data->json = json_encode($data);
        (new testenvironment($data))->save_or_update();
    }

    /**
     * Other persons with an ability in the root scale: mean 1.5, spread 0.5 (an odd last one at the mean).
     *
     * @param int $n
     * @return float[] Their abilities.
     */
    private function population(int $n): array {
        global $DB;
        $abilities = [];
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $ability = ($n % 2 && $i === $n - 1) ? self::MEAN : self::MEAN + (($i % 2) ? 0.5 : -0.5);
            $abilities[] = $ability;
            $rows[] = (object) ['userid' => 900000 + $i, 'catscaleid' => $this->rootid, 'contextid' => $this->contextid,
                'ability' => $ability, 'standarderror' => 0.3, 'isvalid' => 1,
                'timecreated' => 1000 + $i, 'timemodified' => 1000 + $i];
        }
        if ($rows) {
            $DB->insert_records('local_catquiz_personparams', $rows);
        }
        return $abilities;
    }

    /**
     * The notes of the trace of one step of the selection in this request.
     *
     * @param string $step
     * @return array|null
     */
    private static function notes(string $step): ?array {
        foreach (timeline::get_spans() as $span) {
            if (($span['name'] ?? '') === 'strategy:' . $step) {
                $meta = $span['meta'] ?? [];
                unset($meta['candidates']);
                return $meta;
            }
        }
        return null;
    }

    /**
     * A number for a golden: 6 places, null stays null.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function round($value) {
        return is_float($value) ? round($value, 6) : $value;
    }

    /**
     * Plays the answers of a run; the first and the fourth wrong.
     *
     * @return array per question: label, what the selector and the estimation used, root ability after it
     */
    private function play(): array {
        global $DB, $USER;
        putenv('CATQUIZ_TESTING_SKIP_FEEDBACK=true');
        \cache_helper::purge_all();
        catquiz_handler::prepare_attempt_caches();
        $cm = get_coursemodule_from_instance('adaptivequiz', $this->adaptivequiz->id);
        $quba = question_engine::make_questions_usage_by_activity('mod_adaptivequiz', context_module::instance($cm->id));
        $quba->set_preferred_behaviour('deferredfeedback');
        $attemptid = (int) (new attempt($this->adaptivequiz, $USER->id))->get_attempt()->id;
        $steps = [];
        for ($i = 0; $i < self::ANSWERS; $i++) {
            timeline::reset();
            $record = $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid], '*', MUST_EXIST);
            $attempt = new attempt($this->adaptivequiz, $record->userid);
            $result = catquiz_handler::fetch_question_id(
                (int) $this->adaptivequiz->id,
                'mod_adaptivequiz',
                $attempt->get_attempt()
            );
            $this->assertNotEmpty($result[0], 'A question at step ' . ($i + 1));
            $abilities = progress::load($attemptid, 'mod_adaptivequiz', $this->contextid)->get_abilities();
            $steps[] = [
                'question' => self::labels([(int) $result[0]])[0],
                'start' => array_map([self::class, 'round'], self::notes('first_question_selector') ?? []),
                'estimation' => array_map([self::class, 'round'], self::notes('update_personability') ?? []),
                'ability' => self::round(isset($abilities[$this->rootid]) ? (float) $abilities[$this->rootid] : null),
            ];
            $slot = $quba->add_question(question_bank::load_question($result[0]));
            $quba->start_question($slot);
            $answer = $quba->get_correct_response($slot)['answer'];
            $right = !in_array($i, [0, 3], true);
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
        return $steps;
    }

    /**
     * The questions by their labels.
     *
     * @param int[] $ids
     * @return string[]
     */
    private static function labels(array $ids): array {
        global $DB;
        return array_map(fn(int $id) => (string) $DB->get_field_sql(
            'SELECT qbe.idnumber FROM {question_bank_entries} qbe
               JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id
              WHERE qv.questionid = ?',
            [$id]
        ), $ids);
    }

    /**
     * Minimum (null: not set), persons of the population, own earlier ability of the person (null: none).
     *
     * @return array
     */
    public static function cases(): array {
        return [
            'off, 60' => ['0', 60, null],
            '1, 0' => ['1', 0, null],
            '1, 1 (no spread)' => ['1', 1, null],
            '25, 24' => ['25', 24, null],
            '25, 25' => ['25', 25, null],
            '25, 26' => ['25', 26, null],
            'not set (50), 49' => [null, 49, null],
            'not set (50), 50' => [null, 50, null],
            'not set (50), 51' => [null, 51, null],
            '400, 399' => ['400', 399, null],
            '400, 400' => ['400', 400, null],
            '400, 401' => ['400', 401, null],
            'not set (50), 60, own earlier ability' => [null, 60, -0.37],
        ];
    }

    /**
     * One run per case against its golden; what the run used is checked against the population itself.
     *
     * @param string|null $minimum
     * @param int $persons
     * @param float|null $own
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function test_the_run_uses_the_population_of_the_policy(?string $minimum, int $persons, ?float $own): void {
        global $DB, $USER;
        $this->settings();
        if ($minimum === null) {
            unset_config('population_minimum', 'local_catquiz');
        } else {
            set_config('population_minimum', $minimum, 'local_catquiz');
        }
        $abilities = $this->population($persons);
        if ($own !== null) {
            $DB->insert_record('local_catquiz_personparams', (object) ['userid' => $USER->id, 'catscaleid' => $this->rootid,
                'contextid' => $this->contextid, 'ability' => $own, 'standarderror' => 0.3, 'isvalid' => 1,
                'timecreated' => 2000, 'timemodified' => 2000]);
        }
        $steps = $this->play();

        // What the run used, computed here from the population (the own earlier value belongs to the population too).
        $threshold = $minimum === null ? 50 : (int) $minimum;
        $population = $own === null ? $abilities : [...$abilities, $own];
        $used = $threshold > 0 && count($population) >= $threshold;
        $first = $steps[0];
        if ($own !== null) {
            $this->assertSame([], $first['start'], 'An own earlier ability: the start is not taken from others.');
        } else if ($threshold === 0) {
            $this->assertSame(['population_read' => false, 'start_source' => 'default', 'start_ability' => 0.0], $first['start']);
        } else if ($used) {
            $mean = array_sum($population) / count($population);
            $this->assertSame(count($population), $first['start']['population_n']);
            $this->assertSame('population', $first['start']['start_source']);
            $this->assertEqualsWithDelta($mean, $first['start']['start_mean'], 1e-6);
        } else {
            $this->assertSame(
                ['population_n' => count($population), 'start_source' => 'default', 'start_ability' => 0.0],
                $first['start']
            );
        }
        // The first estimation (after the first answer): the start and the spread of the population, or 0 and 1.
        $estimation = $steps[1]['estimation'];
        if ($used && $own === null) {
            $mean = array_sum($population) / count($population);
            $sd = sqrt(array_sum(array_map(fn($a) => ($a - $mean) ** 2, $population)) / count($population));
            $this->assertSame('population', $estimation['prior_source']);
            $this->assertEqualsWithDelta($mean, $estimation['prior_mean'], 1e-6);
            $this->assertEqualsWithDelta($sd, $estimation['prior_sd'], 1e-6);
        } else if ($own === null) {
            $this->assertSame('default', $estimation['prior_source']);
            $this->assertSame(0.0, $estimation['prior_mean']);
            $this->assertSame(1.0, $estimation['prior_sd']);
        }

        $key = ($minimum ?? 'unset') . ':' . $persons . ($own === null ? '' : ':own');
        $file = __DIR__ . '/../fixtures/population_effect_goldens.json';
        $golden = file_exists($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        if (getenv('CATQUIZ_WRITE_GOLDEN')) {
            $golden[$key] = $steps;
            ksort($golden);
            file_put_contents($file, json_encode($golden, JSON_PRETTY_PRINT) . "\n");
        }
        $this->assertArrayHasKey($key, $golden, 'No golden: ' . json_encode($steps));
        $this->assertEquals($golden[$key], $steps, 'Run: ' . json_encode($steps), 1e-6);
    }

    /**
     * The goldens tell the population apart: n-1 and n persons at a minimum start and estimate from different values
     * and select differently; a minimum that is not reached runs as switched off. (The first question is the same here:
     * in this pool one item is the most informative at 0 and at 1.5 - the second differs.)
     */
    public function test_the_goldens_tell_the_population_apart(): void {
        $golden = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/population_effect_goldens.json'), true);
        $run = fn(array $steps) => array_map(fn($s) => [$s['question'], $s['ability']], $steps);
        foreach ([['25:24', '25:25'], ['unset:49', 'unset:50'], ['400:399', '400:400'], ['1:0', '1:1']] as [$below, $at]) {
            $this->assertNotEquals($run($golden[$below]), $run($golden[$at]), "$below and $at run the same.");
            $this->assertNotEquals($golden[$below][0]['start'], $golden[$at][0]['start'], "$below and $at start alike.");
            $this->assertNotEquals(
                $golden[$below][1]['estimation'],
                $golden[$at][1]['estimation'],
                "$below and $at estimate from the same start."
            );
        }
        foreach (['25:24', 'unset:49', '400:399', '1:0'] as $below) {
            $this->assertSame($run($golden['0:60']), $run($golden[$below]), "$below runs as switched off.");
        }
    }
}
