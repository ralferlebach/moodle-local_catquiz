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
use local_catquiz\local\attempt\progress_steps_maintenance;

/**
 * The working state as a head of fixed size and events that are only appended (issue #177).
 *
 * Every answer used to write the whole progress again: its size grew with the answers given, the bytes written with
 * their square. Now a save appends what happened since the last one and writes the head, whose size does not depend on
 * the number of answers. What is read back is what the code read before - played questions in the order they were
 * handed out, by scale, the responses, the given up and excluded questions, the history, the estimates.
 *
 * The answers are real answers of a question usage, so the identities of the usage (step, slot, question attempt) are
 * those of Moodle (AK3).
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\teststrategy\progress::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\local\attempt\progress_steps_maintenance::class)]
final class progress_events_test extends advanced_testcase {
    /** @var int The attempt of the activity. */
    private int $adaptiveattemptid;

    /** @var int The CAT attempt. */
    private int $catattemptid;

    /** @var int The root scale. */
    private int $root;

    /** @var int[] The two subscales below the root. */
    private array $subscales;

    /** @var \question_usage_by_activity The usage of the attempt. */
    private \question_usage_by_activity $quba;

    /** @var int[] Questions of the bank, by number. */
    private array $questions = [];

    /**
     * A running attempt with its CAT attempt, a question usage and a hierarchy root > two subscales.
     *
     * @param int $questions How many questions the bank holds.
     */
    private function attempt(int $questions): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/question/engine/lib.php');
        $this->setAdminUser();
        $now = time();
        $this->root = (int) $DB->insert_record('local_catquiz_catscales', (object) [
            'name' => 'Root', 'parentid' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $this->subscales = [];
        foreach (['A', 'B'] as $name) {
            $this->subscales[] = (int) $DB->insert_record('local_catquiz_catscales', (object) [
                'name' => $name, 'parentid' => $this->root, 'timecreated' => $now, 'timemodified' => $now,
            ]);
        }
        \cache::make('local_catquiz', 'catscales')->purge();

        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        for ($i = 1; $i <= $questions; $i++) {
            $this->questions[$i] = (int) $generator->create_question(
                'truefalse',
                null,
                ['category' => $category->id, 'name' => "Q$i"]
            )->id;
        }
        $this->quba = \question_engine::make_questions_usage_by_activity('mod_adaptivequiz', \context_system::instance());
        $this->quba->set_preferred_behaviour('deferredfeedback');
        \question_engine::save_questions_usage_by_activity($this->quba);

        $this->adaptiveattemptid = (int) $DB->insert_record('adaptivequiz_attempt', (object) [
            'instance' => 1, 'userid' => $USER->id, 'uniqueid' => $this->quba->get_id(), 'attemptstate' => 'inprogress',
            'attemptstopcriteria' => '', 'questionsattempted' => 0, 'difficultysum' => 0,
            'standarderror' => 1, 'measure' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $this->catattemptid = (int) $DB->insert_record('local_catquiz_attempts', (object) [
            'userid' => $USER->id, 'attemptid' => $this->adaptiveattemptid, 'component' => 'mod_adaptivequiz',
            'contextid' => 9, 'status' => 2, 'timecreated' => $now, 'timemodified' => $now,
        ]);
    }

    /**
     * The progress of the attempt, as the strategy loads it.
     *
     * @return progress
     */
    private function load(): progress {
        return progress::load(
            $this->adaptiveattemptid,
            'mod_adaptivequiz',
            9,
            (object) ['catquiz_catscales' => $this->root, 'catquiz_selectteststrategy' => 1]
        );
    }

    /**
     * Drops the session cache: the next load reads head and events.
     */
    private function forget(): void {
        \cache::make('local_catquiz', 'adaptivequizattempt')->purge();
        \cache::make('local_catquiz', 'progresscurrent')->purge();
    }

    /**
     * The played question as the selection hands it out.
     *
     * @param int $number
     * @param bool $pilot
     * @return \stdClass
     */
    private function question(int $number, bool $pilot = false): \stdClass {
        $scale = $this->subscales[$number % 2];
        return (object) [
            'id' => (string) $this->questions[$number],
            'componentid' => (string) $this->questions[$number],
            'catscaleid' => (string) $scale,
            'label' => "L$number",
            'model' => 'raschbirnbaum',
            'difficulty' => (string) (0.1 * $number),
            'discrimination' => '1.2',
            'is_pilot' => $pilot,
            'activeparamid' => null,
            'fisherinformation' => [$this->root => 0.2 + $number / 1000, $scale => 0.3],
            'json' => str_repeat('x', 300),
        ];
    }

    /**
     * One answer as the strategy processes it: the question is handed out and saved, answered in the usage, the
     * response is taken in, the estimates are updated and the progress is saved again.
     *
     * @param progress $progress
     * @param int $number
     * @param bool $right
     * @param bool $pilot
     */
    private function answer(progress $progress, int $number, bool $right, bool $pilot = false): void {
        $progress->add_playedquestion($this->question($number, $pilot))->save();
        $slot = $this->quba->add_question(\question_bank::load_question($this->questions[$number]));
        $this->quba->start_question($slot);
        $this->quba->process_action($slot, ['answer' => $right ? 1 : 0, '-submit' => 1]);
        $this->quba->finish_question($slot);
        \question_engine::save_questions_usage_by_activity($this->quba);
        $progress->update_cached_responses();
        $theta = ($right ? 0.1 : -0.1) * $number;
        $progress->set_ability($theta, $this->root);
        $progress->set_ability($theta / 2, (int) $this->question($number)->catscaleid);
        $progress->record_standard_errors([$this->root => 1 / sqrt($number + 1), $this->subscales[0] => INF]);
        $progress->record_answer_state($theta);
        $progress->save();
    }

    /**
     * What the code reads of a progress (the readers of the field inventory, #177 part A).
     *
     * @param progress $progress
     * @return array
     */
    private function view(progress $progress): array {
        $played = [];
        foreach ($progress->get_playedquestions() as $id => $question) {
            $played[(string) $id] = [
                (string) $question->catscaleid,
                (bool) $question->is_pilot,
                (float) $question->difficulty,
                ((array) $question->fisherinformation)[$this->root] ?? null,
            ];
        }
        $byscale = [];
        foreach ($progress->get_playedquestions(true) as $scaleid => $questions) {
            $byscale[$scaleid] = array_map(fn($q) => (string) $q->id, array_values($questions));
        }
        $responses = [];
        foreach ($progress->get_responses() as $id => $response) {
            $responses[(string) $id] = array_diff_key((array) $response, array_flip(progress::RESPONSE_TEXTS));
        }
        $reflection = new \ReflectionClass($progress);
        $get = function (string $name) use ($reflection, $progress) {
            $property = $reflection->getProperty($name);
            return $property->getValue($progress);
        };
        return [
            'played' => $played,
            'byscale' => $byscale,
            'last' => $progress->get_last_question() ? (string) $progress->get_last_question()->id : null,
            'responses' => $responses,
            'excluded' => array_map('intval', $progress->get_excluded_questions()),
            'gaveup' => array_map('intval', $get('gaveupquestions')),
            'history' => $progress->get_answer_history(),
            'abilities' => $progress->get_abilities(),
            'answered' => $progress->get_num_answered_questions(),
            'productive' => $progress->get_num_answered_productive_questions(),
            'debug' => $progress->get_debug_rows(),
        ];
    }

    /**
     * The events of the attempt, in order.
     *
     * @return array
     */
    private function events(): array {
        global $DB;
        return array_values($DB->get_records('local_catquiz_progress_steps', ['catattemptid' => $this->catattemptid], 'seq ASC'));
    }

    /**
     * A question handed out in a new slot of the usage that fails there, as the host and the strategy leave it: given
     * up (finished without an answer) or, after a reload past the time limit, answered wrong by
     * catquiz::mark_last_question_failed(). The usage is read again afterwards.
     *
     * @param int $number
     * @param bool $reload true: the strategy path (reload past the time limit), false: given up
     * @return int the slot
     */
    private function fail_in_usage(int $number, bool $reload): int {
        $slot = $this->quba->add_question(\question_bank::load_question($this->questions[$number]));
        $this->quba->start_question($slot);
        if (!$reload) {
            $this->quba->finish_question($slot);
        }
        \question_engine::save_questions_usage_by_activity($this->quba);
        if ($reload) {
            \local_catquiz\catquiz::mark_last_question_failed((int) $this->quba->get_id());
        }
        $this->quba = \question_engine::load_questions_usage_by_activity($this->quba->get_id());
        return $slot;
    }

    /**
     * The final step of a slot of the usage.
     *
     * @param int $slot
     * @return int
     */
    private function step_of(int $slot): int {
        global $DB;
        return (int) $DB->get_field_sql(
            'SELECT MAX(id) FROM {question_attempt_steps} WHERE questionattemptid = ?',
            [$this->quba->get_question_attempt($slot)->get_database_id()]
        );
    }

    /**
     * Head and events give back what the code read before - after the cache is gone, and after a question was handed
     * out again (a reload adds it once more). RED before: the head of fixed size holds no played question, no response.
     */
    public function test_head_and_events_give_back_the_working_state(): void {
        $this->resetAfterTest();
        $this->attempt(8);
        $progress = $this->load();
        for ($i = 1; $i <= 6; $i++) {
            $this->answer($progress, $i, $i % 3 !== 0, $i === 4);
        }
        // A reload hands out the last question again (strategy::check_break()), the next one is excluded.
        $progress->add_playedquestion($progress->get_last_question())->save();
        $progress->exclude_question($this->questions[7]);
        $progress->add_debug_row(['questionattemptid' => 1, 'personabilities' => [$this->root => 0.5]]);
        $progress->save();
        $expected = $this->view($progress);

        $this->forget();
        $loaded = $this->load();
        $this->assertEquals($expected, $this->view($loaded));
        // One object per question, as before a save (populate_from_object() resolves by id).
        foreach ($loaded->get_playedquestions(true) as $questions) {
            foreach ($questions as $question) {
                $this->assertSame($loaded->get_playedquestions()[$question->id], $question);
            }
        }
        $this->assertSame($loaded->get_playedquestions()[$loaded->get_last_question()->id], $loaded->get_last_question());
        // The reload counts twice in the lists by scale, once in the played questions.
        $this->assertCount(7, $loaded->get_playedquestions(true)[$this->root]);
        $this->assertCount(6, $loaded->get_playedquestions());
    }

    /**
     * The head does not grow with the answers, and every answer appends the same few events (AK1). RED before: the
     * stored JSON grew with every answer (the format before #177 is what jsonSerialize() still gives).
     */
    public function test_the_head_has_a_fixed_size_and_an_answer_appends_two_events(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(40);
        $progress = $this->load();
        $heads = [];
        $before = [];
        $events = [];
        for ($i = 1; $i <= 40; $i++) {
            $count = $DB->count_records('local_catquiz_progress_steps', ['catattemptid' => $this->catattemptid]);
            $this->answer($progress, $i, $i % 2 === 0);
            $events[] = $DB->count_records('local_catquiz_progress_steps', ['catattemptid' => $this->catattemptid]) - $count;
            $heads[$i] = strlen((string) $DB->get_field('local_catquiz_progress', 'json', ['attemptid' => $this->catattemptid]));
            $before[$i] = strlen(json_encode($progress));
        }
        // Two events per answer: the question handed out, the answer.
        $this->assertSame(array_fill(0, 40, 2), $events);
        // The head: the same size after 10 answers and after 40, give or take the digits of the numbers in it.
        $this->assertLessThan(60, abs($heads[40] - $heads[10]), json_encode([$heads[10], $heads[40]]));
        // The format before grew by every question and answer.
        $this->assertGreaterThan(3 * $before[10], $before[40]);
        $this->assertLessThan($before[40] / 3, $heads[40]);
    }

    /**
     * Events of the attempt left over without their head - a cleanup that did not know them, a number given out again
     * after a restore - do not block its first save: the head is filed new, so none of them is its own. RED before: the
     * first event took the place of a left over one and every save of the attempt failed (unique index).
     */
    public function test_left_over_events_do_not_block_a_new_working_state(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(2);
        foreach ([1, 2, 3] as $seq) {
            $DB->insert_record('local_catquiz_progress_steps', (object) [
                'catattemptid' => $this->catattemptid, 'seq' => $seq, 'eventtype' => 'shown', 'itemid' => 99,
                'ispilot' => 0, 'timecreated' => time(), 'formatversion' => 1,
            ]);
        }
        $progress = $this->load();
        $this->answer($progress, 1, true);
        $this->assertSame([1, 2], array_map(fn($e) => (int) $e->seq, $this->events()));
        $this->assertNotContains(99, array_map(fn($e) => (int) $e->itemid, $this->events()));
        $this->forget();
        $this->assertSame([(string) $this->questions[1]], array_map('strval', array_keys($this->load()->get_playedquestions())));
    }

    /**
     * The settings are written with the head when they are not stored as they are - with the first save, after a
     * change - and not again with every answer: they are the largest part of the head and do not change during an
     * attempt. RED before: every save wrote them again.
     */
    public function test_the_settings_are_written_only_when_they_changed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(4);
        $stored = fn() => $DB->get_field('local_catquiz_progress', 'quizsettings', ['attemptid' => $this->catattemptid]);
        $progress = $this->load();
        $this->answer($progress, 1, true);
        $settingsread = json_decode((string) $stored());
        $this->assertEquals($this->root, $settingsread->catquiz_catscales);

        // A mark in the column: the next saves leave it as long as the settings are the same.
        $DB->set_field('local_catquiz_progress', 'quizsettings', '{"mark":1}', ['attemptid' => $this->catattemptid]);
        $this->answer($progress, 2, false);
        $this->assertSame('{"mark":1}', $stored());

        // Changed settings are written with the next save.
        $settings = new \ReflectionProperty(progress::class, 'quizsettings');
        $changed = clone $settings->getValue($progress);
        $changed->catquiz_maxquestions = 3;
        $settings->setValue($progress, $changed);
        $this->answer($progress, 3, true);
        $settingsread = json_decode((string) $stored());
        $this->assertEquals(3, $settingsread->catquiz_maxquestions);

        // A progress loaded from the database knows what is stored: unchanged, nothing is written.
        $DB->set_field('local_catquiz_progress', 'quizsettings', json_encode($changed), ['attemptid' => $this->catattemptid]);
        $this->forget();
        $loaded = $this->load();
        $before = $stored();
        $DB->set_field('local_catquiz_progress', 'quizsettings', $before . ' ', ['attemptid' => $this->catattemptid]);
        $this->answer($loaded, 4, true);
        $this->assertSame($before . ' ', $stored());
    }

    /**
     * The events are numbers and identities: no text of the question usage (D) - the given answer, the right answer,
     * the question summary are read from the usage when they are shown.
     */
    public function test_the_events_hold_no_texts_of_the_usage(): void {
        $this->resetAfterTest();
        $this->attempt(3);
        $progress = $this->load();
        for ($i = 1; $i <= 3; $i++) {
            $this->answer($progress, $i, true);
        }
        // The response in memory holds the texts the usage gave.
        $this->assertArrayHasKey('responsesummary', (array) $progress->get_responses()[$this->questions[1]]);
        foreach ($this->events() as $event) {
            foreach (['questionsummary', 'rightanswer', 'responsesummary', 'True', 'False', 'Q1', 'L1'] as $text) {
                $this->assertStringNotContainsString($text, (string) $event->diagnostics, "event {$event->seq}");
            }
        }
        $this->forget();
        $this->assertArrayNotHasKey('responsesummary', (array) $this->load()->get_responses()[$this->questions[1]]);
    }

    /**
     * The identities of the usage are columns of the answer event, distinct from each other and from the CAT attempt
     * (AK3): step, slot, question attempt, usage, item.
     */
    public function test_the_answer_event_names_the_step_of_the_usage(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(2);
        $progress = $this->load();
        $this->answer($progress, 1, true);
        $this->answer($progress, 2, false);
        $answers = array_values(array_filter($this->events(), fn($e) => $e->eventtype === progress::EVENT_ANSWER));
        $this->assertCount(2, $answers);
        foreach ($answers as $n => $event) {
            $slot = $n + 1;
            $qa = $this->quba->get_question_attempt($slot);
            $this->assertSame($this->quba->get_id(), (int) $event->questionusageid);
            $this->assertSame($slot, (int) $event->slot);
            $this->assertSame((int) $qa->get_database_id(), (int) $event->questionattemptid);
            $this->assertSame($this->questions[$n + 1], (int) $event->itemid);
            $step = $DB->get_record('question_attempt_steps', ['id' => $event->questionattemptstepid], '*', MUST_EXIST);
            $this->assertSame((int) $qa->get_database_id(), (int) $step->questionattemptid);
            $this->assertEqualsWithDelta($n === 0 ? 1.0 : 0.0, (float) $event->fraction, 1e-9);
        }
    }

    /**
     * The estimates of an answer: the scales that changed, root included, with the precision they have; a standard error
     * without information is null, never INF (C, AK8). Replayed in order, they are the estimates of the head.
     */
    public function test_the_estimates_are_deltas_of_the_changed_scales(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(4);
        $progress = $this->load();
        for ($i = 1; $i <= 4; $i++) {
            $this->answer($progress, $i, true);
        }
        $replayed = [];
        foreach ($this->events() as $event) {
            if ($event->estimatesdelta === null) {
                continue;
            }
            $this->assertStringNotContainsString('INF', $event->estimatesdelta);
            $this->assertStringNotContainsString('NAN', $event->estimatesdelta);
            $delta = json_decode($event->estimatesdelta, true);
            $this->assertArrayHasKey($this->root, $delta, 'The root scale changes with every answer.');
            foreach ($delta as $scaleid => $estimate) {
                $replayed[$scaleid] = $estimate;
            }
        }
        $head = json_decode((string) $DB->get_field('local_catquiz_progress', 'json', ['attemptid' => $this->catattemptid]), true);
        $this->assertEquals($head['estimates'], $replayed);
        // The ability with the precision it has: 0.4 for the root after the fourth answer, not a rounded value.
        $this->assertSame(0.4, $replayed[$this->root][0]);
        $this->assertNull($replayed[$this->subscales[0]][1], 'An infinite standard error is stored as null.');
        $this->assertSame(4, $replayed[$this->root][2], 'Four productive answers in the root scale.');
        // The second answer is in subscale A; subscale B did not change with it.
        $second = array_values(array_filter($this->events(), fn($e) => $e->eventtype === progress::EVENT_ANSWER))[1];
        $this->assertArrayNotHasKey($this->subscales[1], json_decode($second->estimatesdelta, true));
    }

    /**
     * A session behind the stored state does not overwrite it (AK3, no lost update): the cache of the other session is
     * dropped when it is loaded, and a save from a state that is behind stores nothing. RED before: the older state of
     * the session cache was written over the newer one.
     */
    public function test_a_stale_working_state_is_not_written_over_a_newer_one(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(4);
        $progress = $this->load();
        $this->answer($progress, 1, true);
        $stale = clone $progress;

        // The other session goes on.
        $this->answer($progress, 2, true);
        $seq = (int) $DB->get_field('local_catquiz_progress', 'lastseq', ['attemptid' => $this->catattemptid]);
        $events = count($this->events());

        // The stale one tries to save what it did meanwhile.
        $stale->add_playedquestion($this->question(3));
        try {
            $stale->save();
            $this->fail('The stale state was saved.');
        } catch (progress_conflict_exception $e) {
            $this->assertStringContainsString('expected 2, stored 4', $e->debuginfo);
        }
        $this->assertSame($seq, (int) $DB->get_field('local_catquiz_progress', 'lastseq', ['attemptid' => $this->catattemptid]));
        $this->assertCount($events, $this->events());

        // A stale session cache is not handed out: the stored state is read instead.
        \cache::make('local_catquiz', 'adaptivequizattempt')->set('progress_cat_' . $this->catattemptid, $stale);
        \cache::make('local_catquiz', 'progresscurrent')->purge();
        $this->assertSame(2, $this->load()->get_num_answered_questions());
    }

    /**
     * A save whose events cannot be stored stores nothing - neither events nor head - and the next save stores what it
     * would have (crash before the commit). RED before: an event inserted on its own would have been followed by a head
     * that does not name it.
     */
    public function test_a_failed_save_stores_nothing_and_the_next_one_stores_it(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->attempt(3);
        $progress = $this->load();
        $this->answer($progress, 1, true);
        $head = $DB->get_record('local_catquiz_progress', ['attemptid' => $this->catattemptid]);
        // Somebody took the place of the next event (a writer outside the lock).
        $DB->insert_record('local_catquiz_progress_steps', (object) [
            'catattemptid' => $this->catattemptid, 'seq' => $head->lastseq + 1, 'eventtype' => 'scalestate',
            'ispilot' => 0, 'timecreated' => time(), 'formatversion' => 1,
        ]);
        $progress->add_playedquestion($this->question(2));
        try {
            $progress->save();
            $this->fail('The save went through.');
        } catch (\dml_write_exception $e) {
            $this->assertInstanceOf(\dml_write_exception::class, $e);
        }
        $this->assertEquals($head, $DB->get_record('local_catquiz_progress', ['attemptid' => $this->catattemptid]));
        $this->assertCount((int) $head->lastseq + 1, $this->events());
        // The place is free again: the same save stores the question now, once.
        $DB->delete_records('local_catquiz_progress_steps', ['catattemptid' => $this->catattemptid, 'seq' => $head->lastseq + 1]);
        $progress->save();
        $shown = array_filter($this->events(), fn($e) => $e->eventtype === progress::EVENT_SHOWN);
        $this->assertCount(2, $shown);
        $this->forget();
        $this->assertCount(2, $this->load()->get_playedquestions());
    }

    /**
     * #177 AK3/DoD2 (Nacharbeitsauftrag 03.12.2026): a crash after the commit of a save, before the session cache is
     * written. The next request finds the cache one answer behind the stored state: it reads the stored state, goes on
     * from it, and no answer is lost or counted twice - exact rowset of the events, also read cold. The stale cache never
     * writes.
     */
    public function test_a_crash_after_the_commit_loses_no_answer_and_counts_none_twice(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(3);
        $progress = $this->load();
        $this->answer($progress, 1, true);
        $cache = \cache::make('local_catquiz', 'adaptivequizattempt');
        $key = 'progress_cat_' . $this->catattemptid;
        $behind = $cache->get($key);
        $this->assertNotFalse($behind, 'The session cache holds the working state.');

        // Question 2: stored and committed; the process dies before its session cache is written.
        $this->answer($progress, 2, false);
        $cache->set($key, $behind);
        \cache::make('local_catquiz', 'progresscurrent')->purge();

        // The next request.
        $progress = $this->load();
        $this->assertSame(2, $progress->get_num_answered_questions(), 'The committed answer is not lost.');
        $this->answer($progress, 3, true);

        $answers = fn() => array_map(
            fn($e) => [(int) $e->itemid, (int) $e->slot, (float) $e->fraction],
            array_values(array_filter($this->events(), fn($e) => $e->eventtype === progress::EVENT_ANSWER))
        );
        $expected = [
            [$this->questions[1], 1, 1.0],
            [$this->questions[2], 2, 0.0],
            [$this->questions[3], 3, 1.0],
        ];
        $this->assertSame($expected, $answers());
        $seqs = array_map(fn($e) => (int) $e->seq, $this->events());
        $this->assertSame(range(1, count($seqs)), $seqs, 'No gap, no place taken twice.');
        $this->assertSame(
            count($seqs),
            (int) $DB->get_field('local_catquiz_progress', 'lastseq', ['attemptid' => $this->catattemptid])
        );
        $this->assertCount(3, array_filter($this->events(), fn($e) => $e->eventtype === progress::EVENT_SHOWN));

        // Read cold: the same three answers, each once.
        $this->forget();
        $this->assertSame(3, $this->load()->get_num_answered_questions());
        $this->assertSame($expected, $answers());
    }

    /**
     * Contract (DoD2, decision 8 of 21.11.2026): a question given up is stored as a gave-up event of its response. A
     * question answered before and given up when it is handed out again (a reload, a technical duplicate of the host)
     * is logged as a later event - the first processed answer counts, also after reading head and events again.
     * RED before (27.11.2026): mark_lastquestion_failed() overwrote the first answer, which then counted as wrong.
     */
    public function test_a_given_up_question_and_a_later_failure_of_an_answered_one(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(3);
        $progress = $this->load();
        $this->answer($progress, 1, true);

        // Question 2 is handed out and given up (progress::load(): no response in the usage, the time is over).
        $progress->add_playedquestion($this->question(2))->save();
        $gaveup = new \ReflectionProperty(progress::class, 'gaveupquestions');
        $gaveup->setValue($progress, [...$gaveup->getValue($progress), (string) $this->questions[2]]);
        $progress->mark_lastquestion_failed();
        $progress->save();

        // Question 1 is handed out again in a new slot and fails there (strategy: the page was reloaded).
        $progress->add_playedquestion($this->question(1));
        $this->fail_in_usage(1, true);
        $progress->mark_lastquestion_failed();
        $progress->save();

        $types = array_map(fn($e) => [$e->eventtype, (int) $e->itemid], array_values(array_filter(
            $this->events(),
            fn($e) => $e->eventtype !== progress::EVENT_SHOWN && $e->eventtype !== progress::EVENT_SCALESTATE
        )));
        $this->assertSame([
            [progress::EVENT_ANSWER, $this->questions[1]],
            [progress::EVENT_GAVEUP, $this->questions[2]],
            [progress::EVENT_LATER, $this->questions[1]],
        ], $types);

        foreach ([false, true] as $cold) {
            if ($cold) {
                $this->forget();
                $progress = $this->load();
            }
            $responses = $progress->get_responses();
            $this->assertCount(2, $responses);
            $this->assertEquals(1.0, (float) $responses[$this->questions[1]]['fraction'], 'The first answer counts.');
            $this->assertEquals(0.0, (float) $responses[$this->questions[2]]['fraction']);
            $later = $progress->get_later_responses();
            $this->assertCount(1, $later);
            $this->assertSame((string) $this->questions[1], (string) $later[0]['questionid']);
            $this->assertEquals(0.0, (float) $later[0]['fraction']);
            $this->assertSame([(string) $this->questions[2]], array_map('strval', $gaveup->getValue($progress)));
            $this->assertSame(2, $progress->get_num_answered_questions());
        }
        $this->assertSame(0, (int) $DB->count_records_select(
            'local_catquiz_progress_steps',
            'catattemptid = ? AND eventtype = ? AND itemid = ?',
            [$this->catattemptid, progress::EVENT_GAVEUP, $this->questions[1]]
        ));
    }

    /**
     * Re-audit 28.11.2026 (#177 P0, pending slot): a question answered in slot 1 and handed out again in a newer slot
     * that has no finished step yet fails there. The failure belongs to the newer slot - not to the finished step of
     * slot 1 - and is logged once as a later response: slot and question attempt named, no step made up, the first
     * answer and N unchanged; warm and after a reload, called again and after the reload.
     * RED before: the finished step of slot 1 was taken as the identity, known already - the failure was lost.
     */
    public function test_a_failure_in_a_pending_newer_slot_belongs_to_that_slot(): void {
        $this->resetAfterTest();
        $this->attempt(2);
        $progress = $this->load();
        $this->answer($progress, 1, true);

        // Question 1 again in a newer slot, started, not finished.
        $progress->add_playedquestion($this->question(1))->save();
        $slot = $this->quba->add_question(\question_bank::load_question($this->questions[1]));
        $this->quba->start_question($slot);
        \question_engine::save_questions_usage_by_activity($this->quba);

        $progress->mark_lastquestion_failed()->mark_lastquestion_failed()->save();
        $this->forget();
        $progress = $this->load();
        $progress->mark_lastquestion_failed()->save();

        $usage = (int) $this->quba->get_id();
        $qa = fn(int $s) => (int) $this->quba->get_question_attempt($s)->get_database_id();
        $rows = array_map(function ($e) {
            $r = json_decode((string) $e->diagnostics, true)['r'] ?? [];
            return [
                $e->eventtype, (int) $e->itemid, $e->questionusageid === null ? null : (int) $e->questionusageid,
                $e->slot === null ? null : (int) $e->slot,
                $e->questionattemptid === null ? null : (int) $e->questionattemptid,
                $e->questionattemptstepid === null ? null : (int) $e->questionattemptstepid,
                (float) $e->fraction, $r['failurekey'] ?? null,
            ];
        }, array_values(array_filter(
            $this->events(),
            fn($e) => in_array($e->eventtype, [progress::EVENT_ANSWER, progress::EVENT_GAVEUP, progress::EVENT_LATER], true)
        )));
        $this->assertSame([
            [progress::EVENT_ANSWER, $this->questions[1], $usage, 1, $qa(1), $this->step_of(1), 1.0, null],
            [progress::EVENT_LATER, $this->questions[1], $usage, $slot, $qa($slot), null, 0.0,
                'failed:' . $this->questions[1] . ':' . $slot],
        ], $rows);

        $this->forget();
        $progress = $this->load();
        $this->assertSame(1, $progress->get_num_answered_questions());
        $this->assertEquals(1.0, (float) $progress->get_responses()[$this->questions[1]]['fraction'], 'The first answer counts.');
        $later = $progress->get_later_responses();
        $this->assertCount(1, $later);
        $this->assertSame($slot, (int) $later[0]['slot'], 'The slot of the failure is named, not only in the key.');
        $this->assertArrayNotHasKey('id', $later[0], 'No step is made up.');
    }

    /**
     * Re-audit 27.11.2026 evening (#177 P0): a failure is identified by the step of the usage it left - the gave-up
     * step, or the step catquiz::mark_last_question_failed() writes - and taken in once: called twice, again after a
     * crash before the save of the CAT attempt, and once more when the regular path takes in the same step. A failure
     * without a step of the usage gets the key "failed:<question>:<latest slot>"; no step is made up. Exact rows.
     * RED before: the failure had no identity - a second call logged a later response, and the regular path took the
     * gave-up step in once more as a later response.
     */
    public function test_a_failure_is_known_by_its_step_and_taken_in_once(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(3);
        $progress = $this->load();
        $this->answer($progress, 1, true);

        // Question 2 is handed out and given up in the usage; the failure is taken in twice, saved.
        $progress->add_playedquestion($this->question(2))->save();
        $slot2 = $this->fail_in_usage(2, false);
        $progress->mark_lastquestion_failed()->mark_lastquestion_failed()->save();
        // A second request takes the same failure in and crashes before the CAT attempt is saved.
        $this->forget();
        $this->load()->mark_lastquestion_failed();
        $this->forget();
        // The next request: the regular path sees the gave-up step as the last response, the strategy marks again.
        $progress = $this->load();
        $progress->update_cached_responses()->mark_lastquestion_failed()->save();

        // Question 1 is handed out again in slot 3, the page is reloaded past the time limit: twice, and after a reload.
        $progress->add_playedquestion($this->question(1))->save();
        $slot3 = $this->fail_in_usage(1, true);
        $progress->mark_lastquestion_failed()->mark_lastquestion_failed()->save();
        $this->forget();
        $progress = $this->load();
        $progress->mark_lastquestion_failed()->save();

        // Question 3 fails without a step of the usage (no slot): a key, no step.
        $progress->add_playedquestion($this->question(3));
        $progress->mark_lastquestion_failed()->mark_lastquestion_failed()->save();
        $this->forget();
        $progress = $this->load();
        $progress->mark_lastquestion_failed()->save();

        $usage = (int) $this->quba->get_id();
        $qa = fn(int $slot) => (int) $this->quba->get_question_attempt($slot)->get_database_id();
        $rows = array_map(function ($e) {
            $r = json_decode((string) $e->diagnostics, true)['r'] ?? [];
            return [
                $e->eventtype, (int) $e->itemid, $e->questionusageid === null ? null : (int) $e->questionusageid,
                $e->slot === null ? null : (int) $e->slot,
                $e->questionattemptid === null ? null : (int) $e->questionattemptid,
                $e->questionattemptstepid === null ? null : (int) $e->questionattemptstepid,
                (float) $e->fraction, $r['failurekey'] ?? null,
            ];
        }, array_values(array_filter(
            $this->events(),
            fn($e) => in_array($e->eventtype, [progress::EVENT_ANSWER, progress::EVENT_GAVEUP, progress::EVENT_LATER], true)
        )));
        $this->assertSame([
            [progress::EVENT_ANSWER, $this->questions[1], $usage, 1, $qa(1), $this->step_of(1), 1.0, null],
            [progress::EVENT_ANSWER, $this->questions[2], $usage, $slot2, $qa($slot2), $this->step_of($slot2), 0.0, null],
            [progress::EVENT_LATER, $this->questions[1], $usage, $slot3, $qa($slot3), $this->step_of($slot3), 0.0, null],
            [progress::EVENT_ANSWER, $this->questions[3], $usage, null, null, null, 0.0, 'failed:' . $this->questions[3] . ':0'],
        ], $rows);

        $this->forget();
        $progress = $this->load();
        $this->assertSame(3, $progress->get_num_answered_questions());
        $this->assertEquals(1.0, (float) $progress->get_responses()[$this->questions[1]]['fraction'], 'The first answer counts.');
        $this->assertCount(1, $progress->get_later_responses());
        $this->assertSame([], array_filter(
            progress_steps_maintenance::check([$this->catattemptid])['findings'],
            fn($v, $k) => $v && in_array($k, progress_steps_maintenance::ERRORS, true),
            ARRAY_FILTER_USE_BOTH
        ));
        $this->assertSame(0, $DB->count_records_select(
            'local_catquiz_progress_steps',
            'catattemptid = ? AND questionattemptstepid IS NOT NULL AND questionattemptstepid NOT IN
                (SELECT id FROM {question_attempt_steps})',
            [$this->catattemptid]
        ), 'Every step named in the events is a step of the usage.');
    }

    /**
     * P0 of the re-audit of 27.11.2026 (#177 AK3/DoD2): the same question in two slots of the usage - the host hands a
     * question named again out once more (technical duplicate) - with different fractions. Both answers stay apart with
     * their identities of the usage, also after reading head and events again; the first counts (decision 8), the
     * second is logged. RED before: the second answer was dropped without a trace (the response was known by the id
     * of the question).
     */
    public function test_the_same_question_in_two_slots_keeps_both_answers_apart(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(3);
        $progress = $this->load();
        $this->answer($progress, 1, true);
        $this->answer($progress, 2, false);
        $this->answer($progress, 1, false);

        $step = fn(int $slot) => (int) $DB->get_field_sql(
            'SELECT MAX(id) FROM {question_attempt_steps} WHERE questionattemptid = ?',
            [$this->quba->get_question_attempt($slot)->get_database_id()]
        );
        $rows = array_map(fn($e) => [
            $e->eventtype, (int) $e->itemid, (int) $e->questionusageid, (int) $e->slot, (int) $e->questionattemptid,
            (int) $e->questionattemptstepid, (float) $e->fraction, (int) $e->catattemptid,
        ], array_values(array_filter(
            $this->events(),
            fn($e) => in_array($e->eventtype, [progress::EVENT_ANSWER, progress::EVENT_LATER], true)
        )));
        $usage = (int) $this->quba->get_id();
        $qa = fn(int $slot) => (int) $this->quba->get_question_attempt($slot)->get_database_id();
        $this->assertSame([
            [progress::EVENT_ANSWER, $this->questions[1], $usage, 1, $qa(1), $step(1), 1.0, $this->catattemptid],
            [progress::EVENT_ANSWER, $this->questions[2], $usage, 2, $qa(2), $step(2), 0.0, $this->catattemptid],
            [progress::EVENT_LATER, $this->questions[1], $usage, 3, $qa(3), $step(3), 0.0, $this->catattemptid],
        ], $rows);

        foreach ([false, true] as $cold) {
            if ($cold) {
                $this->forget();
                $progress = $this->load();
            }
            $responses = $progress->get_responses();
            $this->assertSame(
                [(string) $this->questions[1], (string) $this->questions[2]],
                array_map('strval', array_keys($responses))
            );
            $this->assertEquals(1.0, (float) $responses[$this->questions[1]]['fraction']);
            $this->assertSame(1, (int) $responses[$this->questions[1]]['slot']);
            $later = $progress->get_later_responses();
            $this->assertCount(1, $later);
            $this->assertSame(3, (int) $later[0]['slot']);
            $this->assertSame($qa(3), (int) $later[0]['questionattemptid']);
            $this->assertSame($step(3), (int) $later[0]['id']);
            $this->assertEquals(0.0, (float) $later[0]['fraction']);
            $this->assertSame(2, $progress->get_num_answered_questions(), 'Each question counts once.');
            $this->assertSame(2, $progress->get_num_answered_productive_questions($this->root));
            // Taking in the responses again changes nothing: the step is known.
            $progress->update_cached_responses()->save();
            $this->assertCount(3, array_filter(
                $this->events(),
                fn($e) => in_array($e->eventtype, [progress::EVENT_ANSWER, progress::EVENT_LATER], true)
            ));
        }
        // The readers of the stored structure see the later answer as well (export, retention).
        $stored = progress::stored_structure($this->catattemptid);
        $this->assertCount(1, $stored['laterresponses']);
        $this->assertSame(3, (int) $stored['laterresponses'][0]['slot']);

        // The check counts the later event (head and events agree); the way back keeps it, the next save converts it
        // again, once.
        $check = progress_steps_maintenance::check([$this->catattemptid]);
        foreach (progress_steps_maintenance::ERRORS as $error) {
            $this->assertArrayNotHasKey($error, array_filter($check['findings']), $error);
        }
        $this->assertSame([], progress_steps_maintenance::rollback([$this->catattemptid], true)['failed']);
        $old = json_decode((string) $DB->get_field('local_catquiz_progress', 'json', ['attemptid' => $this->catattemptid]), true);
        $this->assertSame(3, (int) $old['laterresponses'][0]['slot']);
        $this->forget();
        $this->load()->save();
        $this->assertSame(1, $DB->count_records(
            'local_catquiz_progress_steps',
            ['catattemptid' => $this->catattemptid, 'eventtype' => progress::EVENT_LATER]
        ));
        $this->forget();
        $this->assertSame(3, (int) $this->load()->get_later_responses()[0]['slot']);
    }

    /**
     * The host hands a question answered before out again instead of the one named last; the request after that answer
     * finds the named question unanswered and hands it out again (a reload for the strategy, which ends before its save).
     * Decision 8 of #177: the later answer is logged as its own event, once - also when the request is repeated or the
     * cache is gone - and the first answer still counts. RED before (Nacharbeitsauftrag 05.12.2026, P0): the later answer
     * was taken in in memory only and lost with the request; no event, attempt_trace_golden_test showed it.
     */
    public function test_a_later_answer_on_the_path_of_a_reload_is_logged_once(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(3);
        $progress = $this->load();
        $this->answer($progress, 1, true);
        $abilities = $progress->get_abilities();
        // Question 2 is named and handed out; the host shows question 1 again instead, and it is answered wrong.
        $progress->add_playedquestion($this->question(2))->save();
        $slot = $this->quba->add_question(\question_bank::load_question($this->questions[1]));
        $this->quba->start_question($slot);
        $this->quba->process_action($slot, ['answer' => 0, '-submit' => 1]);
        $this->quba->finish_question($slot);
        \question_engine::save_questions_usage_by_activity($this->quba);

        $later = fn() => $DB->count_records(
            'local_catquiz_progress_steps',
            ['catattemptid' => $this->catattemptid, 'eventtype' => progress::EVENT_LATER]
        );
        // The request: the loader takes the responses in; the named question is unanswered, so the strategy hands it
        // out again and stores what it took in. Then the same request again, and once more without the cache.
        foreach (['request' => true, 'repeated request' => false, 'request without the cache' => false] as $case => $stores) {
            if ($case === 'request without the cache') {
                $this->forget();
            }
            $progress = $this->load();
            $this->assertTrue($progress->page_was_reloaded(), "$case: a reload for the strategy.");
            $progress->update_cached_responses();
            $this->assertSame($stores, $progress->save_later_responses_of_a_reload(), $case);
            $this->assertSame(1, $later(), "$case: the later answer, logged once.");
            $this->forget();
            $progress = $this->load();
            $this->assertSame([(string) $this->questions[1]], array_map('strval', array_keys($progress->get_responses())), $case);
            $first = $progress->get_responses()[$this->questions[1]];
            $this->assertEquals(1.0, (float) $first['fraction'], "$case: the first counts.");
            $this->assertSame($slot, (int) $progress->get_later_responses()[0]['slot'], $case);
            $this->assertSame($this->step_of($slot), (int) $progress->get_later_responses()[0]['id'], "$case: by its step.");
            $this->assertSame($abilities, $progress->get_abilities(), "$case: no estimate moves.");
            $this->assertSame(1, $progress->get_num_answered_questions(), $case);
            $this->assertSame((string) $this->questions[2], (string) $progress->get_last_question()->id, "$case: still named.");
        }
    }

    /**
     * A later step of the same slot - a manual grade of the answer - is logged with its step and does not change the
     * answer that counts; the same step taken in twice (a second submit, a reload, a second request after a crash
     * before the save of the CAT attempt) is one event. RED before: the changed step was not recorded at all.
     */
    public function test_a_changed_step_of_a_slot_is_logged_and_a_step_is_taken_in_once(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(2);
        $progress = $this->load();
        $this->answer($progress, 1, true);

        // The answer is graded by hand afterwards: a new step of slot 1 (a finished state).
        $this->quba->manual_grade(1, 'Teacher', 0.25, FORMAT_HTML);
        \question_engine::save_questions_usage_by_activity($this->quba);
        // A crash after the step of the usage, before the CAT attempt is saved: the object of the request is lost.
        $progress->update_cached_responses();
        $this->forget();
        $progress = $this->load();
        $progress->update_cached_responses()->save();
        $progress->update_cached_responses()->save();

        $later = array_values(array_filter($this->events(), fn($e) => $e->eventtype === progress::EVENT_LATER));
        $this->assertCount(1, $later);
        $this->assertSame(1, (int) $later[0]->slot);
        $this->assertEquals(0.25, (float) $later[0]->originalfraction);
        $answers = array_values(array_filter($this->events(), fn($e) => $e->eventtype === progress::EVENT_ANSWER));
        $this->assertCount(1, $answers);
        $this->assertNotSame((int) $answers[0]->questionattemptstepid, (int) $later[0]->questionattemptstepid);
        $this->forget();
        $loaded = $this->load();
        $this->assertEquals(1.0, (float) $loaded->get_responses()[$this->questions[1]]['fraction']);
        $this->assertCount(1, $loaded->get_later_responses());
    }

    /**
     * A running attempt of the format before is converted by its next save - all events, then the head - and reads
     * the same afterwards (AK5). An ended attempt is not touched; nothing is converted by reading.
     */
    public function test_a_progress_of_the_format_before_is_converted_by_its_next_save(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(5);
        $progress = $this->load();
        for ($i = 1; $i <= 4; $i++) {
            $this->answer($progress, $i, $i !== 2);
        }
        $progress->add_playedquestion($progress->get_last_question())->save();
        $expected = $this->view($progress);
        // As the code before #177 stored it.
        $DB->set_field('local_catquiz_progress', 'json', json_encode($progress), ['attemptid' => $this->catattemptid]);
        $DB->set_field('local_catquiz_progress', 'lastseq', 0, ['attemptid' => $this->catattemptid]);
        $DB->delete_records('local_catquiz_progress_steps', ['catattemptid' => $this->catattemptid]);
        $this->forget();

        // Reading converts nothing.
        $this->assertNotNull(progress::load_for_reading($this->catattemptid));
        $this->assertSame(0, $DB->count_records('local_catquiz_progress_steps', ['catattemptid' => $this->catattemptid]));

        $loaded = $this->load();
        $this->assertEquals($expected, $this->view($loaded));
        $loaded->save();
        $head = json_decode((string) $DB->get_field('local_catquiz_progress', 'json', ['attemptid' => $this->catattemptid]));
        $this->assertSame(progress::FORMAT_STEPS, $head->progressformat);
        $this->assertSame(5, count(array_filter($this->events(), fn($e) => $e->eventtype === progress::EVENT_SHOWN)));
        $this->forget();
        $this->assertEquals($expected, $this->view($this->load()));
        $this->assertSame(['heads' => [progress::FORMAT_STEPS => 1], 'findings' => array_fill_keys(
            [...progress_steps_maintenance::ERRORS, progress_steps_maintenance::PARAMS_GONE],
            []
        )], progress_steps_maintenance::check([$this->catattemptid]));
    }

    /**
     * #177 AK5/DoD5 (Nacharbeitsauftrag 03.12.2026): a running attempt of the format before in two requests (two tabs)
     * while it is converted. The first answer converts it; the second request, still holding the format before, must not
     * write its older working state over the converted one - neither delete the events nor drop the answer of the
     * first. It is refused like any stale working state, and the attempt goes on from the stored state.
     */
    public function test_a_second_request_of_the_format_before_does_not_undo_the_conversion(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(5);
        $progress = $this->load();
        for ($i = 1; $i <= 3; $i++) {
            $this->answer($progress, $i, $i !== 2);
        }
        // As the code before #177 stored it.
        $DB->set_field('local_catquiz_progress', 'json', json_encode($progress), ['attemptid' => $this->catattemptid]);
        $DB->set_field('local_catquiz_progress', 'lastseq', 0, ['attemptid' => $this->catattemptid]);
        $DB->delete_records('local_catquiz_progress_steps', ['catattemptid' => $this->catattemptid]);
        $this->forget();

        // Both requests read the format before.
        $first = $this->load();
        $this->forget();
        $second = $this->load();
        $this->forget();

        // The first converts it with its answer.
        $this->answer($first, 4, true);
        $converted = $this->events();
        $this->assertSame(4, count(array_filter($converted, fn($e) => $e->eventtype === progress::EVENT_ANSWER)));

        // The second saves what it did meanwhile: refused, nothing changed.
        $second->add_playedquestion($this->question(5));
        try {
            $second->save();
            $this->fail('The working state of the format before was written over the converted one.');
        } catch (progress_conflict_exception $e) {
            $this->assertInstanceOf(progress_conflict_exception::class, $e);
        }
        $this->assertEquals($converted, $this->events());
        $head = json_decode((string) $DB->get_field('local_catquiz_progress', 'json', ['attemptid' => $this->catattemptid]));
        $this->assertSame(progress::FORMAT_STEPS, $head->progressformat);

        // The attempt goes on from the stored state.
        $this->forget();
        $this->assertSame(4, $this->load()->get_num_answered_questions());
    }

    /**
     * A conversion that was interrupted - events written, the head not switched (a crash outside the transaction, a
     * copy of the database taken in between) - leaves the format before standing; the next save converts it once,
     * without the events of the interrupted run twice. Reading converts nothing (re-audit 27.11.2026, AK5).
     */
    public function test_an_interrupted_conversion_is_done_once_by_the_next_save(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(4);
        $progress = $this->load();
        for ($i = 1; $i <= 3; $i++) {
            $this->answer($progress, $i, $i !== 2);
        }
        $expected = $this->view($progress);
        $events = $this->events();
        // The state an interrupted conversion leaves: the format before in the head, its events (in part) present.
        $DB->set_field('local_catquiz_progress', 'json', json_encode($progress), ['attemptid' => $this->catattemptid]);
        $DB->set_field('local_catquiz_progress', 'lastseq', 0, ['attemptid' => $this->catattemptid]);
        $DB->delete_records_select(
            'local_catquiz_progress_steps',
            'catattemptid = ? AND seq > ?',
            [$this->catattemptid, 2]
        );
        $this->forget();
        $this->assertEquals($expected, $this->view(progress::load_for_reading($this->catattemptid)), 'Read as before.');

        $this->load()->save();
        // The same events, each once (a conversion writes the lists one after the other, not interleaved as they came).
        $kinds = function (array $rows): array {
            $out = array_map(fn($e) => $e->eventtype . ':' . $e->itemid, $rows);
            sort($out);
            return $out;
        };
        $this->assertSame($kinds($events), $kinds($this->events()));
        $this->forget();
        $this->assertEquals($expected, $this->view($this->load()));
        $findings = progress_steps_maintenance::check([$this->catattemptid])['findings'];
        foreach (progress_steps_maintenance::ERRORS as $error) {
            $this->assertSame([], $findings[$error] ?? [], $error);
        }

        // A working state of the format before that is only read (an ended attempt: the readers of history, retention,
        // export) stays as it is.
        $DB->set_field('local_catquiz_progress', 'json', json_encode($progress), ['attemptid' => $this->catattemptid]);
        $before = $DB->get_record('local_catquiz_progress', ['attemptid' => $this->catattemptid]);
        $this->forget();
        progress::load_for_reading($this->catattemptid);
        $this->assertEquals($before, $DB->get_record('local_catquiz_progress', ['attemptid' => $this->catattemptid]));
    }

    /**
     * The way back writes the format before - every played question with the parameters it was shown with, every
     * response with the texts of the usage - and deletes the events, both or neither (decision 5). The check finds a
     * gap in the events.
     */
    public function test_the_way_back_and_the_check(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(4);
        $progress = $this->load();
        for ($i = 1; $i <= 3; $i++) {
            $this->answer($progress, $i, true);
        }
        $expected = $this->view($progress);

        $dry = progress_steps_maintenance::rollback([$this->catattemptid]);
        $this->assertSame(6, $dry['attempts'][$this->catattemptid]['events']);
        $this->assertSame(6, $DB->count_records('local_catquiz_progress_steps', ['catattemptid' => $this->catattemptid]));

        // A gap in the events is found.
        $third = $this->events()[2];
        $DB->delete_records('local_catquiz_progress_steps', ['id' => $third->id]);
        $findings = progress_steps_maintenance::check([$this->catattemptid])['findings'];
        $this->assertSame([$this->catattemptid], $findings[progress_steps_maintenance::SEQ_GAP]);
        $this->assertSame([$this->catattemptid], $findings[progress_steps_maintenance::COUNT_MISMATCH]);
        $DB->insert_record('local_catquiz_progress_steps', $third);

        $result = progress_steps_maintenance::rollback([$this->catattemptid], true);
        $this->assertSame([], $result['failed']);
        $this->assertSame(0, $DB->count_records('local_catquiz_progress_steps', ['catattemptid' => $this->catattemptid]));
        $row = $DB->get_record('local_catquiz_progress', ['attemptid' => $this->catattemptid]);
        $this->assertSame(0, (int) $row->lastseq);
        $old = json_decode((string) $row->json, true);
        $this->assertSame(progress::FORMAT_COMPACT, $old['progressformat']);
        $this->assertArrayHasKey('responsesummary', $old['responses'][$this->questions[1]], 'The texts from the usage.');
        $this->assertCount(3, $old['playedquestions']);
        $this->assertEquals($expected, $this->view(progress::load_for_reading($this->catattemptid)));
    }

    /**
     * Deleting the progress deletes its events (privacy, retention: progress::delete()).
     */
    public function test_deleting_the_progress_deletes_its_events(): void {
        global $DB;
        $this->resetAfterTest();
        $this->attempt(2);
        $progress = $this->load();
        $this->answer($progress, 1, true);
        $this->assertNotEmpty($this->events());
        progress::delete($this->adaptiveattemptid, 'mod_adaptivequiz');
        $this->assertSame(0, $DB->count_records('local_catquiz_progress_steps', ['catattemptid' => $this->catattemptid]));
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $this->catattemptid]));
    }

    /**
     * Issues #181/#182 AK04 (re-audit 01.12.2026): the policies the attempt was decided by are kept with it - in the head,
     * after the cache is gone -, one entry while they stay, a new entry from the answer on which a changed setting held.
     * A progress without a recorded policy keeps its stored structure (no empty key).
     */
    public function test_the_policies_of_the_attempt_are_kept_and_a_change_is_a_new_entry(): void {
        $this->resetAfterTest();
        $this->attempt(6);
        $progress = $this->load();
        $this->assertArrayNotHasKey('policies', $progress->head_data());
        $this->assertArrayNotHasKey('policies', $progress->jsonSerialize());

        $population = \local_catquiz\local\population_policy::parse(false);
        $penalty = \local_catquiz\local\time_penalty_policy::parse('0');
        $progress->record_policies($population, $penalty);
        $this->answer($progress, 1, true);
        $progress->record_policies($population, $penalty);
        $this->answer($progress, 2, false);
        // The administrator switches the population off during the attempt.
        $progress->record_policies(\local_catquiz\local\population_policy::parse('0'), $penalty);
        $this->answer($progress, 3, true);
        $this->forget();

        $policies = $this->load()->get_policies();
        $this->assertCount(2, $policies, 'One entry per policy, not per request.');
        $this->assertSame(0, $policies[0]['fromanswer']);
        $this->assertSame(
            ['enabled' => true, 'threshold' => 50, 'source' => 'default'],
            $policies[0]['policy']['population']
        );
        $this->assertSame(['enabled' => false, 'days' => 0, 'source' => 'config'], $policies[0]['policy']['timepenalty']);
        $this->assertSame(2, $policies[1]['fromanswer'], 'The change held from the third answer on.');
        $this->assertSame(['enabled' => false, 'threshold' => 0, 'source' => 'config'], $policies[1]['policy']['population']);
        $this->assertSame($policies[0]['policy']['timepenalty'], $policies[1]['policy']['timepenalty']);
    }
}
