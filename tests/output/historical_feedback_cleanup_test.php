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
use local_catquiz\external\render_feedback_tab;
use local_catquiz\importer\testitemimporter;
use local_catquiz\local\attempt\attempt_finalizer;
use local_catquiz\local\question\question_answer_evaluation;
use local_catquiz\output\attemptfeedback;
use local_catquiz\task\cleanup_attempt_progress;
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
 * The result page of a finished attempt after its progress was removed by the retention task (issue #159).
 *
 * A whole attempt is played and finalised, every feedback section is rendered for the participant and for the
 * teacher, the real cleanup task removes the progress, all caches are emptied - and the same sections are rendered
 * again. What was there before is there after: the same values and labels. Nothing is created on the way (no new
 * progress row), nothing is played again.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_catquiz\output\attemptfeedback
 * @covers \local_catquiz\external\render_feedback_tab
 * @covers \local_catquiz\teststrategy\feedbackgenerator
 * @covers \local_catquiz\task\cleanup_attempt_progress
 * @covers \local_catquiz\local\progress_retention
 */
#[\PHPUnit\Framework\Attributes\CoversClass(attemptfeedback::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(render_feedback_tab::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\teststrategy\feedbackgenerator::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(cleanup_attempt_progress::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\local\progress_retention::class)]
final class historical_feedback_cleanup_test extends advanced_testcase {
    /** @var \stdClass The activity. */
    private \stdClass $adaptivequiz;

    /** @var int The root scale. */
    private int $rootid;

    /** @var int The CAT context. */
    private int $contextid;

    /** @var \stdClass */
    private \stdClass $course;

    /**
     * Imports the simulation pool.
     */
    public function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course();
        $this->adaptivequiz = $this->getDataGenerator()->get_plugin_generator('mod_adaptivequiz')->create_instance([
            'highestlevel' => 10, 'lowestlevel' => 1, 'standarderror' => 14, 'course' => $this->course->id,
        ]);
        $this->assertTrue($this->qformat('simulation.xml', $this->course)->importprocess());
        (new testitemimporter())->execute_testitems_csv_import(
            (object) ['delimiter_name' => 'semicolon', 'encoding' => null, 'dateparseformat' => null],
            file_get_contents(__DIR__ . '/../fixtures/simulation.csv')
        );
        $root = $DB->get_record('local_catquiz_catscales', ['parentid' => 0], '*', MUST_EXIST);
        $root->minscalevalue = -10.0;
        $root->maxscalevalue = 10.0;
        $DB->update_record('local_catquiz_catscales', $root);
        $this->rootid = (int) $root->id;
        $this->contextid = (int) catscale::get_context_id($this->rootid);
        $this->purge_caches();
    }

    /**
     * Unsets the switches of the testing classes again.
     */
    public function tearDown(): void {
        putenv('CATQUIZ_TESTING_SKIP_FEEDBACK');
        parent::tearDown();
    }

    /**
     * Empties every cache, the static acceleration of this request included.
     *
     * @return void
     */
    private function purge_caches(): void {
        \cache_helper::purge_all();
        \cache_factory::reset();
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
     * The settings of the test.
     *
     * @param int $strategy
     * @param int $maximum Maximum number of questions; the long run reaches a reportable result.
     * @param array $extra Further settings, name => value.
     * @return void
     */
    private function settings(int $strategy, int $maximum, array $extra = []): void {
        $data = json_decode(file_get_contents(__DIR__ . '/../fixtures/testenvironment.json'));
        $data->catquiz_catscales = $this->rootid;
        $data->catscaleid = $this->rootid;
        $data->catquiz_catcontext = $this->contextid;
        foreach ([$this->rootid, ...catscale::get_subscale_ids($this->rootid)] as $scaleid) {
            $data->{'catquiz_subscalecheckbox_' . $scaleid} = true;
            // Three feedback ranges per scale, so that the comparison and the scale feedback are shown.
            foreach ([1 => [-10, -2], 2 => [-2, 2], 3 => [2, 10]] as $range => [$lower, $upper]) {
                $data->{"feedback_scaleid_limit_lower_{$scaleid}_{$range}"} = $lower;
                $data->{"feedback_scaleid_limit_upper_{$scaleid}_{$range}"} = $upper;
                $data->{"wb_colourpicker_{$scaleid}_{$range}"} = ['3', '5', '6'][$range - 1];
            }
        }
        $data->numberoffeedbackoptionsselect = 3;
        $data->componentid = (string) $this->adaptivequiz->id;
        $data->component = 'mod_adaptivequiz';
        $data->catquiz_selectteststrategy = $strategy;
        $data->maxquestionsgroup->catquiz_minquestions = 8;
        $data->maxquestionsgroup->catquiz_maxquestions = $maximum;
        $data->maxquestionsscalegroup->catquiz_maxquestionspersubscale = $maximum > 15 ? 12 : 4;
        $data->maxquestionsscalegroup->catquiz_minquestionspersubscale = 1;
        $data->catquiz_standarderrorgroup->catquiz_standarderror_min = 0.0001;
        $data->catquiz_standarderrorgroup->catquiz_standarderror_max = 1.0;
        $data->catquiz_pp_min_inc = 0.05;
        $data->catquiz_includepilotquestions = false;
        $data->catquiz_pilotratio = 0;
        foreach ($extra as $name => $value) {
            $data->$name = $value;
        }
        $data->json = json_encode($data);
        (new testenvironment($data))->save_or_update();
    }

    /**
     * Plays an attempt to its end, with the feedback after every answer, and finalises it.
     *
     * @param int $answers How many questions are answered (at most).
     * @param bool $finish Whether the attempt is finished and finalised; false leaves it running.
     * @return int adaptivequiz_attempt.id
     */
    private function play_and_finish(int $answers = 60, bool $finish = true): int {
        global $DB, $USER;
        putenv('CATQUIZ_TESTING_SKIP_FEEDBACK');
        catquiz_handler::prepare_attempt_caches();
        $cm = get_coursemodule_from_instance('adaptivequiz', $this->adaptivequiz->id);
        $quba = question_engine::make_questions_usage_by_activity('mod_adaptivequiz', context_module::instance($cm->id));
        $quba->set_preferred_behaviour('deferredfeedback');
        $attemptid = (int) (new attempt($this->adaptivequiz, $USER->id))->get_attempt()->id;
        for ($i = 0; $i < $answers; $i++) {
            $record = $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid], '*', MUST_EXIST);
            $attempt = new attempt($this->adaptivequiz, $record->userid);
            $result = catquiz_handler::fetch_question_id(
                (int) $this->adaptivequiz->id,
                'mod_adaptivequiz',
                $attempt->get_attempt()
            );
            if (empty($result[0])) {
                break;
            }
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
        if (!$finish) {
            return $attemptid;
        }
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'complete', ['id' => $attemptid]);
        $DB->set_field('adaptivequiz_attempt', 'timemodified', time() - 10, ['id' => $attemptid]);
        $this->assertTrue(attempt_finalizer::finalize($attemptid, time() - 10));
        return $attemptid;
    }

    /**
     * What the result page shows: the page itself and every section, for the participant and the teacher,
     * reduced to the visible text (values and labels).
     *
     * @param int $attemptid
     * @return array section => text
     */
    private function result_page(int $attemptid): array {
        global $PAGE, $OUTPUT;
        $sections = [];
        $generators = [
            render_feedback_tab::WHOLE_ATTEMPT, 'personabilities', 'customscalefeedback', 'comparetotestaverage',
            'graphicalsummary', 'learningprogress',
        ];
        foreach (['student', 'teacher'] as $audience) {
            foreach ($generators as $name) {
                // Every section is its own request, as the lazy tabs load them.
                $PAGE = new \moodle_page();
                $OUTPUT = new \bootstrap_renderer();
                try {
                    $html = render_feedback_tab::execute($attemptid, $name, $audience)['html'];
                    $sections["$audience/$name"] = $this->text($html);
                } catch (\Throwable $e) {
                    $sections["$audience/$name"] = 'EXCEPTION ' . get_class($e) . ': ' . $e->getMessage()
                        . ' @ ' . $e->getFile() . ':' . $e->getLine();
                }
            }
        }
        return $sections;
    }

    /**
     * The visible text of an HTML fragment, without the ids the templates generate per rendering.
     *
     * @param string $html
     * @return string
     */
    private function text(string $html): string {
        $html = preg_replace('~<script\b.*?</script>~s', '', $html);
        $text = html_entity_decode(strip_tags($html));
        $text = preg_replace('~\b(?:[a-z_]*)?[0-9a-f]{13,}\b~i', '#', $text);
        return trim(preg_replace('~\s+~u', ' ', $text));
    }

    /**
     * Writes what a case saw to an evidence file, when CATQUIZ_EVIDENCE_DIR names a directory (issue #159, re-audit
     * of 02.12.2026: the rows before and after, per database). Without it nothing is written.
     *
     * @param string $case
     * @param array $data
     * @return void
     */
    private function evidence(string $case, array $data): void {
        global $CFG, $DB;
        $dir = getenv('CATQUIZ_EVIDENCE_DIR');
        if (!$dir || !is_dir($dir)) {
            return;
        }
        $line = [
            'case' => $case,
            'database' => $DB->get_dbfamily() . ' ' . ($DB->get_server_info()['version'] ?? ''),
            'moodle' => $CFG->release,
            'php' => PHP_VERSION,
        ] + $data;
        file_put_contents(
            $dir . '/historical_feedback_cleanup.jsonl',
            json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
            FILE_APPEND
        );
    }

    /**
     * The rows of an attempt the cleanup may touch or must leave: the head of its progress and its steps, its question
     * usage, and the released result (the host attempt and the CAT attempt, without the stored data).
     *
     * @param int $attemptid adaptivequiz_attempt.id
     * @param int $catattemptid
     * @return array
     */
    private function rows(int $attemptid, int $catattemptid): array {
        global $DB;
        $host = (array) $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid], '*', MUST_EXIST);
        $cat = (array) $DB->get_record('local_catquiz_attempts', ['id' => $catattemptid], '*', MUST_EXIST);
        $json = (string) $cat['json'];
        unset($cat['json']);
        return [
            'attemptid' => $attemptid,
            'catattemptid' => $catattemptid,
            'head' => array_map('intval', array_keys(
                $DB->get_records('local_catquiz_progress', ['attemptid' => $catattemptid], 'id', 'id')
            )),
            'steps' => array_map('intval', array_keys(
                $DB->get_records('local_catquiz_progress_steps', ['catattemptid' => $catattemptid], 'id', 'id')
            )),
            'quba' => (int) $host['uniqueid'],
            'quba_exists' => $DB->record_exists('question_usages', ['id' => $host['uniqueid']]),
            'question_attempts' => $DB->count_records('question_attempts', ['questionusageid' => $host['uniqueid']]),
            'host_attempt' => $host,
            'cat_attempt' => $cat,
            'stored_data_sha1' => sha1($json),
        ];
    }

    /**
     * The sections of a result page as evidence: length and checksum of the visible text per audience and section.
     *
     * @param array $page section => text
     * @return array
     */
    private function digest(array $page): array {
        return array_map(fn(string $text) => ['chars' => \core_text::strlen($text), 'sha1' => sha1($text)], $page);
    }

    /**
     * Every strategy whose result page differs in its sections.
     *
     * @return array
     */
    public static function strategies(): array {
        return [
            'CLASSIC, with a reportable result' => [LOCAL_CATQUIZ_STRATEGY_CLASSIC, 50, true],
            'LOWESTSUB, with a reportable result' => [LOCAL_CATQUIZ_STRATEGY_LOWESTSUB, 50, true],
            'CLASSIC, short' => [LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15, false],
            'LOWESTSUB, short' => [LOCAL_CATQUIZ_STRATEGY_LOWESTSUB, 15, false],
            'RELSUBS, short' => [LOCAL_CATQUIZ_STRATEGY_RELSUBS, 15, false],
        ];
    }

    /**
     * RED before the fix of issue #159: after the real cleanup the result page lost sections or failed.
     *
     * @param int $strategy
     * @param int $maximum
     * @param bool $reportable Whether the run is meant to reach a reportable result.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('strategies')]
    public function test_the_result_page_is_the_same_after_the_progress_cleanup(
        int $strategy,
        int $maximum,
        bool $reportable
    ): void {
        global $DB;
        $this->settings($strategy, $maximum);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        $this->assertTrue($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]));

        $this->purge_caches();
        $rowsbefore = $this->rows($attemptid, $catattemptid);
        $this->assertNotEmpty($rowsbefore['head'], 'The head of the progress is there before the cleanup.');
        $this->assertNotEmpty($rowsbefore['steps'], 'The steps of the progress are there before the cleanup.');
        $before = $this->result_page($attemptid);
        foreach ($before as $section => $text) {
            $this->assertStringNotContainsString('EXCEPTION', $text, "$section before the cleanup");
        }
        $this->assertNotSame('', $before['student/' . render_feedback_tab::WHOLE_ATTEMPT]);
        if ($reportable) {
            // The case that matters: values to compare - the score of the result with its standard error, and the
            // ability after every question of the attempt.
            $this->assertMatchesRegularExpression(
                '~You reached a score of -?\d+\.\d\d \(with a standard error of ± \d+\.\d\d\)~u',
                $before['student/comparetotestaverage']
            );
            $this->assertMatchesRegularExpression('~ 20 Testfrage \S+ \S+ -?\d+\.\d\d~', $before['student/graphicalsummary']);
        }

        // The real retention task, in the data-sparing mode: every finished attempt is swept.
        set_config('progressretention', 'minimal', 'local_catquiz');
        ob_start();
        (new cleanup_attempt_progress())->execute();
        ob_end_clean();
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]));
        $this->purge_caches();

        $attemptsbefore = $DB->count_records('local_catquiz_attempts');
        $rowsafter = $this->rows($attemptid, $catattemptid);
        $this->assertSame([], $rowsafter['head'], 'The head of the progress is removed.');
        $this->assertSame([], $rowsafter['steps'], 'Its steps are removed with it.');
        // The released result is untouched: the host attempt, the CAT attempt and its stored data.
        $this->assertSame($rowsbefore['host_attempt'], $rowsafter['host_attempt']);
        $this->assertSame($rowsbefore['cat_attempt'], $rowsafter['cat_attempt']);
        $this->assertSame($rowsbefore['stored_data_sha1'], $rowsafter['stored_data_sha1']);
        $after = $this->result_page($attemptid);
        $this->assertSame($before, $after, 'The same values and labels after the cleanup.');
        $this->evidence('result page, strategy ' . $strategy . ', maximum ' . $maximum, [
            'before' => $rowsbefore, 'after' => $rowsafter, 'page' => $this->digest($before), 'page_same' => $before === $after,
        ]);
        // The rebuilt progress is read only, even when somebody saves it.
        $historical = \local_catquiz\teststrategy\progress::load_historical($attemptid, 'mod_adaptivequiz');
        $this->assertNotNull($historical);
        $this->assertTrue($historical->is_historical());
        $used = (int) $DB->get_field('local_catquiz_attempts', 'number_of_testitems_used', ['id' => $catattemptid]);
        $this->assertSame($used, $historical->get_num_playedquestions());
        $historical->save();
        $this->assertFalse(\cache::make('local_catquiz', 'adaptivequizattempt')->get('progress_cat_' . $catattemptid));
        // Read only: no progress created again, no attempt row added.
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]));
        $this->assertSame($attemptsbefore, $DB->count_records('local_catquiz_attempts'));
    }

    /**
     * A language pack "de" for the test site: only its language configuration, with the German separators. The plugins
     * bring their German strings (lang/de); the strings of the core fall back to English.
     */
    private function install_german(): void {
        global $CFG;
        $dir = $CFG->dataroot . '/lang/de';
        make_writable_directory($dir);
        file_put_contents($dir . '/langconfig.php', "<?php\n\$string['thislanguage'] = 'Deutsch';\n"
            . "\$string['thislanguageint'] = 'German';\n\$string['parentlanguage'] = '';\n"
            . "\$string['decsep'] = ',';\n\$string['thousandssep'] = '.';\n");
        get_string_manager()->reset_caches(true);
    }

    /**
     * The result page in a language.
     *
     * @param int $attemptid
     * @param string $lang
     * @return array section => visible text
     */
    private function result_page_in(int $attemptid, string $lang): array {
        $previous = force_current_language($lang);
        try {
            $this->assertSame($lang, current_language());
            $this->purge_caches();
            return $this->result_page($attemptid);
        } finally {
            force_current_language($previous);
            $this->purge_caches();
        }
    }

    /**
     * The values a section shows: every number with two decimals, the decimal separator of the language set aside.
     *
     * @param array $page section => text
     * @return array section => numbers
     */
    private static function values(array $page): array {
        return array_map(function (string $text): array {
            // The name of an automatic CAT context carries the time of its creation ("autocontext_Simulation_5/12/26,
            // 08:12"): not a value of the feedback.
            $text = preg_replace('~autocontext_[^\s”"]*(?:\s\d\d:\d\d)?~u', '', $text);
            preg_match_all('~-?\d+[.,]\d\d(?!\d)~u', $text, $matches);
            return array_map(fn(string $n) => str_replace(',', '.', $n), $matches[0]);
        }, $page);
    }

    /**
     * Issue #168 DoD6 (Abschlussauftrag 04.12.2026): the feedback in English and in German - live (a running attempt),
     * final (the finished attempt) and historical (after the retention task removed the progress). In every state the
     * German page shows the same sections, the same values (scores, standard errors, the ability of every question
     * in the graph, the comparison) and German text; the historical page is the final one, in both languages. The
     * sections and values are the golden tests/fixtures/attempt_trace_golden.json (key "feedback, English and German").
     */
    public function test_the_feedback_reads_the_same_in_english_and_german(): void {
        global $DB;
        $this->install_german();
        $this->settings(LOCAL_CATQUIZ_STRATEGY_LOWESTSUB, 50);
        $german = '~Der Test misst|Fähigkeit~u';

        // Live: a running attempt.
        $running = $this->play_and_finish(20, false);
        $this->purge_caches();
        $liveen = $this->result_page_in($running, 'en');
        $livede = $this->result_page_in($running, 'de');
        $this->assertSame(array_keys($liveen), array_keys($livede));
        foreach ($liveen as $section => $text) {
            $this->assertStringNotContainsString('EXCEPTION', $text, "live/en $section");
            $this->assertStringNotContainsString('EXCEPTION', $livede[$section], "live/de $section");
            $this->assertSame($text === '', $livede[$section] === '', "live $section is shown in both or in neither");
        }
        $this->assertSame(self::values($liveen), self::values($livede), 'Live: the same values in both languages.');
        $this->assertMatchesRegularExpression($german, implode(' ', $livede), 'Live: German text.');
        $this->assertDoesNotMatchRegularExpression($german, implode(' ', $liveen));

        // Final: another attempt, finished and finalised.
        $DB->delete_records('adaptivequiz_attempt', ['id' => $running]);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        $this->purge_caches();
        $finalen = $this->result_page_in($attemptid, 'en');
        $finalde = $this->result_page_in($attemptid, 'de');
        $this->assertSame(array_keys($finalen), array_keys($finalde));
        foreach ($finalen as $section => $text) {
            $this->assertStringNotContainsString('EXCEPTION', $finalde[$section], "final/de $section");
            $this->assertSame($text === '', $finalde[$section] === '', "final $section is shown in both or in neither");
        }
        $this->assertSame(self::values($finalen), self::values($finalde), 'Final: the same values in both languages.');
        $this->assertMatchesRegularExpression($german, implode(' ', $finalde), 'Final: German text.');
        $this->assertNotEmpty(array_filter(self::values($finalde)), 'The final page shows values.');

        // Historical: the retention task removes the progress; the page stays the final one, in both languages.
        set_config('progressretention', 'minimal', 'local_catquiz');
        ob_start();
        (new cleanup_attempt_progress())->execute();
        ob_end_clean();
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]));
        $this->assertSame($finalen, $this->result_page_in($attemptid, 'en'), 'Historical = final, in English.');
        $this->assertSame($finalde, $this->result_page_in($attemptid, 'de'), 'Historical = final, in German.');
        // The golden (shared with the trace of the attempt, AP3 of 04.12.2026): per state the sections shown and the
        // values, the same in both languages - so a change of a value turns this red, not only a difference between them.
        $record = [];
        foreach (['live' => $livede, 'final' => $finalde] as $state => $page) {
            $record[$state] = ['shown' => array_map(fn(string $text) => $text !== '', $page), 'values' => self::values($page)];
        }
        $goldenfile = __DIR__ . '/../fixtures/attempt_trace_golden.json';
        $golden = json_decode((string) file_get_contents($goldenfile), true);
        if (getenv('CATQUIZ_WRITE_GOLDEN')) {
            $golden['feedback, English and German'] = $record;
            ksort($golden);
            file_put_contents($goldenfile, json_encode($golden, JSON_PRETTY_PRINT) . "\n");
        }
        $this->assertSame($golden['feedback, English and German'] ?? null, $record, 'The feedback against its golden.');
        $this->evidence('feedback in English and German, live, final, historical', [
            'live' => ['en' => $this->digest($liveen), 'de' => $this->digest($livede), 'values' => self::values($livede)],
            'final' => ['en' => $this->digest($finalen), 'de' => $this->digest($finalde), 'values' => self::values($finalde)],
            'historical_same_as_final' => true,
        ]);
    }

    /**
     * Stored data without a part the page of the result reads from the progress: the history of the answers, or the
     * abilities (data stored before they were kept with the result).
     *
     * @return array
     */
    public static function incomplete_data(): array {
        return [
            'without the history of the answers' => [['graphicalsummary_data'], 'history'],
            'without the abilities' => [
                ['personabilities', 'customscalefeedback_abilities', 'updated_personabilities'], 'abilities',
            ],
        ];
    }

    /**
     * Issue #159, decision of 21.11.2026: before the progress of such an attempt is removed, the retention task keeps
     * what the page needs from it - copied, not computed. RED before: the page lost its result sections.
     *
     * @param array $removed Keys of the stored data the attempt is without.
     * @param string $kept What the task keeps from the progress.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('incomplete_data')]
    public function test_incomplete_stored_data_keeps_its_result_after_the_cleanup(array $removed, string $kept): void {
        global $DB;
        $this->settings(LOCAL_CATQUIZ_STRATEGY_CLASSIC, 50);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        $json = json_decode((string) $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]), true);
        foreach ($removed as $key) {
            $this->assertArrayHasKey($key, $json);
            unset($json[$key]);
        }
        $DB->set_field('local_catquiz_attempts', 'json', json_encode($json), ['id' => $catattemptid]);
        $this->purge_caches();
        $before = $this->result_page($attemptid);
        if ($kept === 'history') {
            // The result with its standard error - its number of answers comes from the progress.
            $this->assertMatchesRegularExpression(
                '~You reached a score of -?\d+\.\d\d \(with a standard error of ± \d+\.\d\d\)~u',
                $before['student/comparetotestaverage']
            );
        }

        set_config('progressretention', 'minimal', 'local_catquiz');
        ob_start();
        (new cleanup_attempt_progress())->execute();
        ob_end_clean();
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]));
        $this->purge_caches();

        $this->assertSame($before, $this->result_page($attemptid), 'The same values and labels after the cleanup.');
        $stored = json_decode((string) $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]), true);
        $this->assertArrayHasKey('retention_' . $kept, $stored, 'Kept from the progress before it was removed.');
        foreach ($removed as $key) {
            $this->assertArrayNotHasKey($key, $stored, "Nothing is added under the keys of the result: $key.");
        }
    }

    /**
     * Complete stored data are left as they are: the task writes nothing for them.
     */
    public function test_complete_stored_data_are_not_written(): void {
        global $DB;
        $this->settings(LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        $json = $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]);
        $this->assertSame([], \local_catquiz\local\progress_retention::preserve_for_display($catattemptid));
        $this->assertSame($json, $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]));
    }

    /**
     * Re-audit 02.11.2026 (traceability, gap 2): the chart "answered questions per person" counts every answer of
     * the attempt once - the join compared an item id with a question id and found nothing or several rows.
     */
    public function test_answers_per_person_counts_each_answer_once(): void {
        global $DB, $USER;
        $this->settings(LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        $used = (int) $DB->get_field('local_catquiz_attempts', 'number_of_testitems_used', ['id' => $catattemptid]);
        $this->assertGreaterThan(0, $used);
        // The person answers in the course of the attempt; enrolled, as the chart counts the enrolled.
        $this->getDataGenerator()->enrol_user($USER->id, $this->course->id);
        $this->assertSame(
            $used,
            catquiz::get_max_questions_answered_per_person($this->contextid, $this->rootid, (int) $this->course->id)
        );
    }

    /**
     * Removes rows from the stored history of an attempt, as old data lack them: the rows and their values in the
     * series of the other scales, and the entries of the answers in the progress (a progress of before #168 had none).
     *
     * @param int $catattemptid
     * @param int[] $indexes Indexes of the rows to remove.
     * @return array The removed rows.
     */
    private function remove_rows(int $catattemptid, array $indexes): array {
        global $DB;
        // Old data are data of the format before #177: the working state goes back to it first (the way back of #177).
        \local_catquiz\local\attempt\progress_steps_maintenance::rollback([$catattemptid], true);
        $json = json_decode((string) $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]), true);
        $rows = $json['graphicalsummary_data'];
        $count = count($rows);
        $removed = [];
        foreach ($indexes as $index) {
            $removed[] = $rows[$index];
            unset($rows[$index]);
        }
        $json['graphicalsummary_data'] = array_values($rows);
        foreach ($json['graphicalsummary_otherscales'] ?? [] as $scaleid => $values) {
            $values = array_values($values);
            $offset = $count - count($values);
            foreach ($indexes as $index) {
                unset($values[$index - $offset]);
            }
            $json['graphicalsummary_otherscales'][$scaleid] = array_values($values);
        }
        $DB->set_field('local_catquiz_attempts', 'json', json_encode($json), ['id' => $catattemptid]);
        $progress = json_decode((string) $DB->get_field('local_catquiz_progress', 'json', ['attemptid' => $catattemptid]), true);
        if (is_array($progress)) {
            unset($progress['answerhistory']);
            $DB->set_field('local_catquiz_progress', 'json', json_encode($progress), ['attemptid' => $catattemptid]);
        }
        $this->purge_caches();
        return $removed;
    }

    /**
     * The label a row of the history is shown with: the one it holds (rows before #177), else the idnumber of the entry
     * of its question in the question bank, as the page reads it (#177, D: the rows hold no texts).
     *
     * @param array $row
     * @return string
     */
    private function label(array $row): string {
        global $DB;
        if (isset($row['questionname'])) {
            return (string) $row['questionname'];
        }
        return (string) $DB->get_field_sql(
            'SELECT qbe.idnumber
               FROM {question_versions} qv
               JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
              WHERE qv.questionid = ?',
            [(int) $row['id']]
        );
    }

    /**
     * The rows of the history table of a section, as text per row.
     *
     * @param string $section The text of the section.
     * @param array $rows Rows of the history.
     * @return void
     */
    private function assert_rows_shown(string $section, array $rows): void {
        foreach ($rows as $row) {
            $this->assertStringContainsString($this->label($row), $section, 'The answer is shown.');
        }
    }

    /**
     * Re-audit of 22.11.2026 (#159): a history that lacks some answers - old data - is complete on the page before the
     * cleanup and after it, the same; the retention copied the rows of the missing answers, nothing else.
     * RED before: the page showed the history without them, and the retention did not keep them.
     */
    public function test_a_history_without_some_answers_is_complete_before_and_after_the_cleanup(): void {
        global $DB;
        $this->settings(LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        $answers = (int) $DB->get_field('local_catquiz_attempts', 'number_of_testitems_used', ['id' => $catattemptid]);
        $removed = $this->remove_rows($catattemptid, [3, 9]);

        $before = $this->result_page($attemptid);
        $this->assert_rows_shown($before['student/graphicalsummary'], $removed);
        $this->assertSame(2, substr_count($before['student/graphicalsummary'], 'Not recorded'), 'Two answers without ability.');

        set_config('progressretention', 'minimal', 'local_catquiz');
        ob_start();
        (new cleanup_attempt_progress())->execute();
        ob_end_clean();
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]));
        $this->purge_caches();

        $this->assertSame($before, $this->result_page($attemptid), 'The same values and labels after the cleanup.');
        $stored = json_decode((string) $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]), true);
        $this->assertSame(
            array_map(fn($row) => (string) $row['id'], $removed),
            array_map(fn($row) => (string) $row['id'], $stored['retention_history']),
            'Kept: the rows of the missing answers, in their order.'
        );
        $this->assertCount($answers - 2, $stored['graphicalsummary_data'], 'The stored rows as they were.');
    }

    /**
     * Re-audit of 22.11.2026 (#159): without the progress and without kept rows - an attempt whose progress went before
     * anything was kept - the answers the history lacks come from the question usage: question, scale and answer, in
     * the order of the slots, the ability not recorded. Nothing is written. RED before: the rows were missing.
     */
    public function test_without_progress_the_missing_answers_come_from_the_question_usage(): void {
        global $DB;
        $this->settings(LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        $full = $this->result_page($attemptid);
        $removed = $this->remove_rows($catattemptid, [0, 5]);
        // The progress removed without keeping anything: as a cleanup before #159 did it.
        \local_catquiz\teststrategy\progress::delete($attemptid, 'mod_adaptivequiz');
        $json = $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]);
        $this->purge_caches();

        $after = $this->result_page($attemptid);
        $this->assert_rows_shown($after['student/graphicalsummary'], $removed);
        $this->assertSame(2, substr_count($after['student/graphicalsummary'], 'Not recorded'));
        // The order of the slots: the first answer is the first row again.
        $first = $this->label($removed[0]);
        $second = $this->label($removed[1]);
        $order = fn(string $text) => strpos($text, $first) < strpos($text, $second);
        $this->assertSame($order($full['student/graphicalsummary']), $order($after['student/graphicalsummary']));
        $this->assertSame($json, $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]), 'Read only.');
    }

    /**
     * Re-audit of 22.11.2026 (#159): a progress that cannot be read (before #174 a non-finite estimate made it empty)
     * holds nothing the page could read. The task removes it and names its attempt; the stored data stay as they are.
     */
    public function test_an_unreadable_progress_is_removed_and_reported(): void {
        global $DB;
        $this->settings(LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        $json = $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]);
        foreach (['', '{"truncated', 'false'] as $broken) {
            $DB->set_field('local_catquiz_progress', 'json', $broken, ['attemptid' => $catattemptid]);
            $this->assertSame(
                [\local_catquiz\local\progress_retention::UNREADABLE],
                \local_catquiz\local\progress_retention::preserve_for_display($catattemptid),
                "Unreadable: '$broken'."
            );
        }
        set_config('progressretention', 'minimal', 'local_catquiz');
        ob_start();
        (new cleanup_attempt_progress())->execute();
        $log = ob_get_clean();
        $this->assertStringContainsString("the progress of CAT attempt $catattemptid could not be read; removed", $log);
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]));
        $this->assertSame($json, $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]));
    }

    /**
     * Re-audit of 22.11.2026 (#159): keeping and removing are one step. When the removal fails after the rows were
     * kept, both are rolled back - the progress stays, the stored data are as before -, the task names the attempt
     * and goes on with the others; the next run removes it. RED before: the progress was removed without a check.
     */
    public function test_a_failed_removal_keeps_both_and_is_retried(): void {
        global $DB;
        // A real transaction, as in a cron run: the reset of the test by rollback would wrap it in one of its own.
        $this->preventResetByRollback();
        $this->settings(LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15);
        $first = $this->play_and_finish();
        $second = $this->play_and_finish();
        $failing = (int) catquiz::get_cat_attempt_id($first, 'mod_adaptivequiz');
        $other = (int) catquiz::get_cat_attempt_id($second, 'mod_adaptivequiz');
        $this->remove_rows($failing, [2]);
        $json = $DB->get_field('local_catquiz_attempts', 'json', ['id' => $failing]);
        set_config('progressretention', 'minimal', 'local_catquiz');

        $task = new class ($failing) extends cleanup_attempt_progress {
            /** @var int The CAT attempt whose removal fails. */
            private int $failing;

            /**
             * Constructor.
             *
             * @param int $failing
             */
            public function __construct(int $failing) {
                $this->failing = $failing;
            }

            /**
             * Fails for one attempt, after its rows were kept.
             *
             * @param \stdClass $row
             */
            protected function delete_progress(\stdClass $row): void {
                if ((int) $row->catattemptid === $this->failing) {
                    throw new \dml_write_exception('the write failed');
                }
                parent::delete_progress($row);
            }
        };
        ob_start();
        $task->execute();
        $log = ob_get_clean();
        $this->assertStringContainsString(
            "the progress of CAT attempt $failing was kept, its removal failed (dml_write_exception)",
            $log
        );
        $this->assertStringContainsString("CAT attempts $failing.", $log);
        $this->assertTrue($DB->record_exists('local_catquiz_progress', ['attemptid' => $failing]), 'The progress stays.');
        $this->assertSame($json, $DB->get_field('local_catquiz_attempts', 'json', ['id' => $failing]), 'Rolled back.');
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $other]), 'The others go on.');

        // The next run.
        ob_start();
        (new cleanup_attempt_progress())->execute();
        ob_end_clean();
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $failing]));
        $stored = json_decode((string) $DB->get_field('local_catquiz_attempts', 'json', ['id' => $failing]), true);
        $this->assertCount(1, $stored['retention_history'], 'Kept on the retry.');
    }

    /**
     * Critical-friend re-audit of 23.11.2026: keeping fails (the rows were written, then the step broke). Both are
     * rolled back - the stored data as before, the progress stays - and the next run keeps and removes it.
     */
    public function test_a_failed_keeping_keeps_the_progress_and_is_retried(): void {
        global $DB;
        $this->preventResetByRollback();
        $this->settings(LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        $this->remove_rows($catattemptid, [3]);
        $json = $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]);
        set_config('progressretention', 'minimal', 'local_catquiz');

        $task = new class extends cleanup_attempt_progress {
            /**
             * Keeps, then fails.
             *
             * @param \stdClass $row
             * @return array
             */
            protected function preserve(\stdClass $row): array {
                parent::preserve($row);
                throw new \dml_write_exception('the write failed');
            }
        };
        ob_start();
        $task->execute();
        $log = ob_get_clean();
        $this->assertStringContainsString("the progress of CAT attempt $catattemptid was kept", $log);
        $this->assertTrue($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]), 'The progress stays.');
        $this->assertSame($json, $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]), 'Rolled back.');

        ob_start();
        (new cleanup_attempt_progress())->execute();
        ob_end_clean();
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]));
        $stored = json_decode((string) $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]), true);
        $this->assertCount(1, $stored['retention_history'], 'Kept on the retry.');
    }

    /**
     * Critical-friend re-audit of 23.11.2026, fail-closed: stored data of the attempt that cannot be read leave the
     * progress as the only readable source of the result. It stays, and the log names the attempt; nothing is written.
     * RED before: the progress was removed.
     */
    public function test_unreadable_stored_data_keep_the_progress(): void {
        global $DB;
        $this->settings(LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        $progress = $DB->get_field('local_catquiz_progress', 'json', ['attemptid' => $catattemptid]);
        $DB->set_field('local_catquiz_attempts', 'json', '{"cut', ['id' => $catattemptid]);
        set_config('progressretention', 'minimal', 'local_catquiz');
        ob_start();
        (new cleanup_attempt_progress())->execute();
        $log = ob_get_clean();
        $this->assertStringContainsString(
            "the stored data of CAT attempt $catattemptid cannot be read; its progress is kept",
            $log
        );
        $this->assertSame($progress, $DB->get_field('local_catquiz_progress', 'json', ['attemptid' => $catattemptid]));
        $this->assertSame('{"cut', $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]));
        // An attempt without stored data (none at all) is no such case: its progress goes as before.
        $DB->set_field('local_catquiz_attempts', 'json', '', ['id' => $catattemptid]);
        ob_start();
        (new cleanup_attempt_progress())->execute();
        ob_end_clean();
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]));
    }

    /**
     * Critical-friend re-audit of 23.11.2026: a progress whose responses are missing (not even none) holds no answer
     * to keep. The log says so, the progress goes, and the page shows every answer all the same - from the question
     * usage.
     */
    public function test_a_progress_without_responses_is_named_and_the_page_completes_from_the_usage(): void {
        global $DB;
        $this->settings(LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        $removed = $this->remove_rows($catattemptid, [1, 4]);
        $progress = json_decode((string) $DB->get_field('local_catquiz_progress', 'json', ['attemptid' => $catattemptid]), true);
        unset($progress['responses']);
        $DB->set_field('local_catquiz_progress', 'json', json_encode($progress), ['attemptid' => $catattemptid]);
        set_config('progressretention', 'minimal', 'local_catquiz');
        ob_start();
        (new cleanup_attempt_progress())->execute();
        $log = ob_get_clean();
        $this->assertStringContainsString("the progress of CAT attempt $catattemptid holds no responses", $log);
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]));
        $this->purge_caches();
        $after = $this->result_page($attemptid);
        $this->assert_rows_shown($after['student/graphicalsummary'], $removed);
    }

    /**
     * Re-audit of 02.12.2026 (#159): old data in both respects - the history in the format before personability_after
     * (issue #152) and the progress in the format before its steps (issue #177) - and the question usage of the attempt
     * gone. The page is the same before and after the real cleanup, for the participant and the teacher; the head
     * goes, the released result stays as it was.
     */
    public function test_an_old_history_without_question_usage_keeps_its_page_after_the_cleanup(): void {
        global $DB;
        $this->settings(LOCAL_CATQUIZ_STRATEGY_CLASSIC, 15);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        // The progress in the format before #177: a head without steps.
        \local_catquiz\local\attempt\progress_steps_maintenance::rollback([$catattemptid], true);
        // The history in the format before #152.
        $json = json_decode((string) $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]), true);
        $this->assertNotEmpty($json['graphicalsummary_data']);
        foreach ($json['graphicalsummary_data'] as &$row) {
            $row['personability'] = $row['personability_after'] ?? null;
            unset($row['personability_after'], $row['pilot']);
        }
        unset($row);
        $DB->set_field('local_catquiz_attempts', 'json', json_encode($json), ['id' => $catattemptid]);
        // The questions of the attempt no longer exist.
        $uniqueid = (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['id' => $attemptid]);
        \question_engine::delete_questions_usage_by_activity($uniqueid);
        $this->purge_caches();

        $rowsbefore = $this->rows($attemptid, $catattemptid);
        $this->assertNotEmpty($rowsbefore['head']);
        $this->assertSame([], $rowsbefore['steps'], 'The old format has no steps.');
        $this->assertFalse($rowsbefore['quba_exists']);
        $before = $this->result_page($attemptid);
        foreach ($before as $section => $text) {
            $this->assertStringNotContainsString('EXCEPTION', $text, "$section before the cleanup");
        }

        set_config('progressretention', 'minimal', 'local_catquiz');
        ob_start();
        (new cleanup_attempt_progress())->execute();
        ob_end_clean();
        $this->purge_caches();

        $rowsafter = $this->rows($attemptid, $catattemptid);
        $this->assertSame([], $rowsafter['head'], 'The head of the progress is removed.');
        $stored = json_decode((string) $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]), true);
        $this->assertCount(count($json['graphicalsummary_data']), $stored['retention_pilots'] ?? [], 'The pilot flags are kept.');
        $this->assertSame(
            json_decode(json_encode($json), true)['graphicalsummary_data'],
            $stored['graphicalsummary_data'],
            'The stored rows as they were.'
        );
        $this->assertSame($rowsbefore['host_attempt'], $rowsafter['host_attempt']);
        $this->assertSame($rowsbefore['cat_attempt'], $rowsafter['cat_attempt']);
        $after = $this->result_page($attemptid);
        $this->assertSame($before, $after, 'The same values and labels after the cleanup.');
        $this->evidence('old history (#152), old progress (#177), no question usage', [
            'before' => $rowsbefore, 'after' => $rowsafter, 'page' => $this->digest($before), 'page_same' => $before === $after,
        ]);
    }

    /**
     * #177 AK10/DoD4 and #168 AK4/DoD2 (Nacharbeitsauftrag 03.12.2026): the other views of a finished attempt before and
     * after the real cleanup - the question of every slot as the "show question" modal and the review render it, the
     * debug export and its PDF, the privacy export of the attempt, the rights of another person, and a scale renamed
     * after the cleanup. Nothing is lost, nothing is made up: what was read from the progress is named as absent.
     */
    public function test_review_modal_exports_rights_and_a_renamed_scale_after_the_cleanup(): void {
        global $DB, $PAGE, $OUTPUT;
        // The rows of the run are kept with the attempt when they are stored at all; the modal shows the questions.
        set_config('store_debug_info', 1, 'local_catquiz');
        $this->settings(LOCAL_CATQUIZ_STRATEGY_CLASSIC, 50, ['catquiz_showquestion' => true]);
        $attemptid = $this->play_and_finish();
        $catattemptid = (int) catquiz::get_cat_attempt_id($attemptid, 'mod_adaptivequiz');
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $quba = question_engine::load_questions_usage_by_activity(
            (int) $DB->get_field('adaptivequiz_attempt', 'uniqueid', ['id' => $attemptid])
        );
        $export = new \ReflectionMethod(\local_catquiz\privacy\provider::class, 'attempt_export');

        $views = function () use ($attemptid, $catattemptid, $quba, $export, $DB, &$PAGE, &$OUTPUT): array {
            $this->purge_caches();
            $modal = [];
            foreach ($quba->get_slots() as $slot) {
                $PAGE = new \moodle_page();
                $OUTPUT = new \bootstrap_renderer();
                $qa = (int) $quba->get_question_attempt($slot)->get_database_id();
                $modal[$slot] = $this->text(
                    \local_catquiz\external\render_question_with_response::execute($slot, $attemptid, $qa)['questionhtml']
                );
            }
            $debug = \local_catquiz\local\attempt\attempt_debug_export::collect($attemptid);
            $pdf = \local_catquiz\local\attempt\attempt_debug_export::pdf($debug, false);
            $privacy = $export->invoke(null, $DB->get_record('local_catquiz_attempts', ['id' => $catattemptid]));
            return ['modal' => $modal, 'debug' => $debug, 'pdf' => $pdf, 'privacy' => $privacy];
        };
        $denied = function () use ($attemptid, $quba, $other, &$PAGE, &$OUTPUT): array {
            $this->setUser($other);
            $out = [];
            foreach (
                ['page' => fn() => render_feedback_tab::execute($attemptid, render_feedback_tab::WHOLE_ATTEMPT, 'student'),
                'modal' => fn() => \local_catquiz\external\render_question_with_response::execute(1, $attemptid, 0)] as $k => $f
            ) {
                $PAGE = new \moodle_page();
                $OUTPUT = new \bootstrap_renderer();
                try {
                    $f();
                    $out[$k] = 'shown';
                } catch (\moodle_exception $e) {
                    $out[$k] = 'denied';
                }
            }
            $this->setAdminUser();
            return $out;
        };

        $before = $views();
        $this->assertCount(count($quba->get_slots()), array_filter($before['modal']), 'Every slot is shown.');
        $this->assertSame(\local_catquiz\local\attempt\attempt_debug_export::PROGRESS_PRESENT, $before['debug']->progressstate);
        $this->assertNotNull($before['privacy']->workingstate);
        $this->assertSame(['page' => 'denied', 'modal' => 'denied'], $denied(), 'Another person sees nothing before.');

        set_config('progressretention', 'minimal', 'local_catquiz');
        ob_start();
        (new cleanup_attempt_progress())->execute();
        ob_end_clean();
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]));

        $after = $views();
        // Review and modal: the same question with the same response, slot by slot.
        $this->assertSame($before['modal'], $after['modal']);
        // Debug export: everything kept that is not the working state; the working state is named absent, not made up.
        foreach (
            ['hostattemptid', 'catattemptid', 'lifecycle', 'host', 'schema', 'snapshot', 'snapshottime', 'debuginfo',
            'foreignprogressrows', 'administrations'] as $field
        ) {
            $this->assertEquals($before['debug']->$field, $after['debug']->$field, "debug export: $field");
        }
        $this->assertNotNull($after['debug']->debuginfo, 'The rows of the run are kept with the attempt.');
        $this->assertSame(\local_catquiz\local\attempt\attempt_debug_export::PROGRESS_ABSENT, $after['debug']->progressstate);
        $this->assertNull($after['debug']->progress);
        $this->assertNull($after['debug']->progresstime);
        $this->assertStringStartsWith('%PDF-', $after['pdf']);
        // Privacy export: the attempt, its result and its scales unchanged; the removed working state is not there.
        $kept = fn(\stdClass $e) => array_diff_key((array) $e, ['workingstate' => true]);
        $this->assertEquals($kept($before['privacy']), $kept($after['privacy']));
        $this->assertNull($after['privacy']->workingstate);
        // Rights: still nothing for another person.
        $this->assertSame(['page' => 'denied', 'modal' => 'denied'], $denied(), 'Another person sees nothing after.');

        // A scale renamed after the cleanup: shown with its new name (decision of #177 D), every number the same.
        $page = $this->result_page($attemptid);
        $old = (string) $DB->get_field('local_catquiz_catscales', 'name', ['id' => $this->rootid]);
        $new = 'Renamed scale 03.12.';
        $this->assertNotSame([], array_filter($page, fn($t) => str_contains($t, $old)), 'The page names the scale.');
        $DB->set_field('local_catquiz_catscales', 'name', $new, ['id' => $this->rootid]);
        $this->purge_caches();
        $renamed = $this->result_page($attemptid);
        // The CAT context keeps its own name (created after the scale at the time); it is not the name of the scale.
        $contextname = (string) $DB->get_field('local_catquiz_catcontext', 'name', ['id' => $this->contextid]);
        $this->assertSame(
            [],
            array_filter($renamed, fn($t) => str_contains(str_replace($contextname, '', $t), $old)),
            'The old name of the scale is shown nowhere.'
        );
        $this->assertSame($page, array_map(fn($t) => str_replace($new, $old, $t), $renamed), 'Only the name changed.');
    }
}
