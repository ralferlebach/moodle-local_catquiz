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

use adaptivequizcatmodel_catquiz\trace_scenario;
use advanced_testcase;
use local_catquiz\local\attempt\expiry_policy;
use local_catquiz\local\status;
use local_catquiz\task\cancel_expired_attempts;
use mod_adaptivequiz\local\attempt\lifecycle;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/adaptivequiz/catmodel/catquiz/tests/fixtures/trace_scenario.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/tests/fixtures/concurrent_processes.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/lib.php');
require_once($CFG->dirroot . '/local/catquiz/lib.php');
require_once($CFG->libdir . '/completionlib.php');

/**
 * The time limit task against the requests of the person and the removals, in real processes over host, CAT model and
 * engine (#178 AK04/DoD02, re-audit 01.12.2026 evening): the last answer while the task runs, a resume while the task
 * closes, a course reset while the task closes. Each ends once - its regular stop or the time limit, never both, never
 * a new attempt, never a CAT write for an attempt that is gone; finalised once.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\task\cancel_expired_attempts::class)]
final class cancel_expired_attempts_race_test extends advanced_testcase {
    use \mod_adaptivequiz_concurrent_processes;

    /** @var trace_scenario */
    private trace_scenario $scenario;

    /**
     * An attempt of two items with one answered, started two hours ago under a policy of one hour.
     *
     * @return \stdClass the attempt row
     */
    private function expired_attempt(): \stdClass {
        global $DB;
        putenv('CATQUIZ_TESTING_SKIP_FEEDBACK=true');
        $this->setAdminUser();
        $this->scenario = trace_scenario::create(
            $this->getDataGenerator(),
            false,
            ['catquiz_maxquestions' => 2, 'catquiz_minquestions' => 2],
            2
        );
        expiry_policy::set_for_activity((int) $this->scenario->adaptivequiz->id, 3600);
        // Completion by a valid result (re-audit 02.12.2026, #178 DoD02): the end must leave it right, once.
        $cm = $this->scenario->adaptivequiz->cm;
        $DB->set_field('course', 'enablecompletion', 1, ['id' => $cm->course]);
        $DB->set_field('adaptivequiz', 'completionvalidresult', 1, ['id' => $this->scenario->adaptivequiz->id]);
        $DB->set_field('course_modules', 'completion', COMPLETION_TRACKING_AUTOMATIC, ['id' => $cm->id]);
        rebuild_course_cache((int) $cm->course, true);
        $this->scenario->adaptivequiz->completionvalidresult = 1;
        $this->setUser($this->scenario->userid);
        $first = $this->scenario->request(null);
        $second = $this->scenario->request(true);
        $this->assertNotNull($second['questionid'], json_encode([$first, $second]));
        $DB->set_field('adaptivequiz_attempt', 'timecreated', time() - 2 * HOURSECS, ['id' => $second['attemptid']]);
        return $DB->get_record('adaptivequiz_attempt', ['id' => $second['attemptid']], '*', MUST_EXIST);
    }

    /**
     * Where the attempt and its CAT attempt stand - with the grade and the completion of the person (re-audit
     * 02.12.2026): the grade rows of the activity's grade item with a grade, the final grade, the stored completion
     * state of the activity.
     *
     * @param int $attemptid
     * @return array
     */
    private function ended(int $attemptid): array {
        global $DB;
        $host = $DB->get_record('adaptivequiz_attempt', ['id' => $attemptid]);
        $cat = $DB->get_record('local_catquiz_attempts', ['attemptid' => $attemptid]);
        $item = $DB->get_record('grade_items', ['itemtype' => 'mod', 'itemmodule' => 'adaptivequiz',
            'iteminstance' => $this->scenario->adaptivequiz->id, 'itemnumber' => 0]);
        $grades = $item ? $DB->get_records_select(
            'grade_grades',
            'itemid = ? AND userid = ? AND finalgrade IS NOT NULL',
            [$item->id, $this->scenario->userid]
        ) : [];
        $completion = $DB->get_field('course_modules_completion', 'completionstate', [
            'coursemoduleid' => $this->scenario->adaptivequiz->cm->id, 'userid' => $this->scenario->userid,
        ]);
        return [
            'resultvalid' => $host ? (int) ($host->resultvalid ?? 0) : null,
            'graded' => count($grades),
            'grade' => $grades ? (float) reset($grades)->finalgrade : null,
            'completion' => $completion === false ? null : (int) $completion,
            'attempts' => $DB->count_records('adaptivequiz_attempt', ['userid' => $this->scenario->userid]),
            'state' => $host ? $host->attemptstate : null,
            'stopcode' => $host ? ($host->stopcode ?? null) : null,
            'catstatus' => $cat ? (int) $cat->status : null,
            'finalised' => $cat ? !empty($cat->endtime) : null,
            'slots' => $host && $host->uniqueid
                ? $DB->count_records('question_attempts', ['questionusageid' => $host->uniqueid]) : 0,
            'catattempts' => $DB->count_records('local_catquiz_attempts', ['userid' => $this->scenario->userid]),
        ];
    }

    /**
     * Runs the task in this process.
     *
     * @param \stdClass $row
     * @return string the decision
     */
    private static function decide(\stdClass $row): string {
        $task = new cancel_expired_attempts();
        (new \ReflectionProperty($task, 'currenttime'))->setValue($task, time());
        ob_start();
        try {
            return $task->decide($row, 'closed by the time limit');
        } finally {
            ob_end_clean();
        }
    }

    /**
     * An answer to the attempt with this usage, as attempt.php of the host processes it: the answer, then the next
     * item for exactly that attempt - never a new one.
     *
     * @param int $uniqueid
     * @return string finished (the attempt has ended), next (a next item), or error:<code>
     */
    private function answer_as_attempt_php(int $uniqueid): string {
        global $DB;
        $adaptivequiz = $this->scenario->adaptivequiz;
        $context = $this->scenario->context;
        $attempt = new \mod_adaptivequiz\local\attempt($adaptivequiz, $this->scenario->userid);
        $simulator = \adaptivequizcatmodel_catquiz\local\monitoring\request_simulator::class;
        $answer = fn(\question_usage_by_activity $quba) => $simulator::answer($quba, max($quba->get_slots()), true);
        try {
            $processed = \mod_adaptivequiz\cat_session::process_administered_item_result(
                $uniqueid,
                $adaptivequiz,
                $attempt,
                $answer,
                $context
            );
            if (method_exists(\mod_adaptivequiz\cat_session::class, 'administer_next_item')) {
                // The 3.0 host: exactly the attempt of the answer goes on.
                if ($attempt->continue_attempt($uniqueid) === null) {
                    return 'finished';
                }
                $evaluation = \mod_adaptivequiz\cat_session::administer_next_item($adaptivequiz, $attempt);
                return $evaluation === null ? 'finished' : 'next';
            }
            // The legacy host.
            $running = ['uniqueid' => $uniqueid, 'attemptstate' => 'inprogress'];
            if (!$processed && !$DB->record_exists('adaptivequiz_attempt', $running)) {
                return 'finished';
            }
            \mod_adaptivequiz\cat_session::run_item_administration($uniqueid, $adaptivequiz, $context, $attempt);
            return !empty($attempt->get_status()) ? 'finished' : 'next';
        } catch (\moodle_exception $e) {
            return 'error:' . $e->errorcode;
        }
    }

    /**
     * The last answer is being saved when the task comes: the task leaves the attempt (the person's request holds it);
     * the answer ends the attempt by its own stop, finalised once; a later run of the task changes nothing.
     */
    public function test_the_last_answer_while_the_task_runs_ends_by_its_own_stop(): void {
        $this->require_concurrent_processes();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $row = $this->expired_attempt();
        $this->barriers();

        $answers = $this->at_the_same_time(2, function (int $process) use ($row) {
            if ($process === 0) {
                $this->setUser($this->scenario->userid);
                lifecycle::simulate_fault(function (string $name): void {
                    if ($name === 'answer:saved') {
                        $this->signal('saved');
                        $this->wait_for('decided');
                    }
                });
                $result = $this->scenario->request(true);
                return ['stopped' => $result['stopped']];
            }
            $this->wait_for('saved');
            $decision = self::decide($row);
            $this->signal('decided');
            return ['decision' => $decision];
        });

        $this->assertSame(['ok' => ['stopped' => true]], $answers[0], json_encode($answers));
        $this->assertSame(['ok' => ['decision' => 'locked']], $answers[1], json_encode($answers));
        $ended = $this->ended((int) $row->id);
        $this->assertSame('complete', $ended['state']);
        $this->assertNotSame('timelimit', $ended['stopcode'], json_encode($ended));
        $this->assertNotSame(status::to_int(status::CLOSED_BY_TIMELIMIT), $ended['catstatus']);
        $this->assertTrue($ended['finalised']);
        $this->assertSame(1, $ended['attempts']);
        // The grade of the host is the result of a valid attempt (adaptivequiz_get_user_grades()): one grade with a valid
        // result, none without.
        $this->assertSame($ended['resultvalid'] === 1 ? 1 : 0, $ended['graded'], 'Graded: ' . json_encode($ended));
        $this->assertSame(
            $ended['resultvalid'] === 1 ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE,
            (int) $ended['completion'],
            'Completion by a valid result: ' . json_encode($ended)
        );
        $this->assertSame('ended', self::decide($row), 'A later run of the task changed the attempt.');
        $this->assertSame($ended, $this->ended((int) $row->id), 'Grade and completion changed on a later run.');
    }

    /**
     * The task closes the attempt while the person resumes it: whichever comes first, the attempt ends once by the time
     * limit, the resumed request writes no answer and starts no new attempt.
     */
    public function test_a_resume_while_the_task_closes_starts_nothing_new(): void {
        $this->require_concurrent_processes();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $row = $this->expired_attempt();
        $before = $this->ended((int) $row->id);
        $this->barriers();

        $answers = $this->at_the_same_time(2, function (int $process) use ($row) {
            if ($process === 0) {
                cancel_expired_attempts::$beforecommit = function (): void {
                    // Closed, not committed: the person's request comes now.
                    $this->signal('closing');
                    $this->wait_for('resuming');
                };
                return ['decision' => self::decide($row)];
            }
            $this->setUser($this->scenario->userid);
            $this->wait_for('closing');
            $this->signal('resuming');
            return ['result' => $this->answer_as_attempt_php((int) $row->uniqueid)];
        });

        $this->assertSame(['ok' => ['decision' => 'closed']], $answers[0], json_encode($answers));
        $this->assertArrayHasKey('ok', $answers[1], json_encode($answers));
        $ended = $this->ended((int) $row->id);
        $this->assertSame('complete', $ended['state']);
        $this->assertSame(status::to_int(status::CLOSED_BY_TIMELIMIT), $ended['catstatus']);
        $this->assertTrue($ended['finalised']);
        $this->assertSame($before['slots'], $ended['slots'], 'The resumed request wrote to the closed attempt.');
        // A technical end: no valid result, no completion by it; graded at most once, and a later run changes nothing.
        $this->assertSame(0, $ended['resultvalid'], 'The time limit made a valid result: ' . json_encode($ended));
        $this->assertNotSame(COMPLETION_COMPLETE, $ended['completion'], json_encode($ended));
        $this->assertSame(0, $ended['graded'], 'A technical end was graded: ' . json_encode($ended));
        $this->assertSame('ended', self::decide($row), 'A later run of the task changed the attempt.');
        $this->assertSame($ended, $this->ended((int) $row->id), 'Grade and completion changed on a later run.');
        $this->assertContains(
            $answers[1]['ok']['result'],
            ['finished', 'error:attemptlost', 'error:errorprocessingresponses'],
            json_encode($answers)
        );
        global $DB;
        $this->assertSame(
            0,
            $DB->count_records_select(
                'adaptivequiz_attempt',
                'userid = ? AND id <> ? AND uniqueid > 0',
                [$this->scenario->userid, $row->id]
            ),
            'An answer went into a new attempt.'
        );
    }

    /**
     * A course reset while the task closes the attempt waits for the task (the person's locks) and then removes the
     * attempt with everything CATquiz holds for it.
     */
    public function test_a_reset_while_the_task_closes_waits_and_leaves_nothing(): void {
        global $DB;
        $this->require_concurrent_processes();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $row = $this->expired_attempt();
        $this->barriers();

        $answers = $this->at_the_same_time(2, function (int $process) use ($row) {
            if ($process === 0) {
                $handshake = null;
                cancel_expired_attempts::$beforecommit = function () use (&$handshake): void {
                    $this->signal('closing');
                    $handshake = $this->hold_until_person_waits();
                };
                return ['decision' => self::decide($row), 'handshake' => $handshake];
            }
            $this->wait_for('closing');
            $this->announce_person_locks();
            adaptivequiz_reset_userdata((object) ['courseid' => $this->scenario->adaptivequiz->course,
                'reset_adaptivequiz_all' => 1]);
            return ['reset' => true];
        });

        $this->assertSame('closed', $answers[0]['ok']['decision'] ?? null, json_encode($answers));
        $this->assertSame('seen', $answers[0]['ok']['handshake'], 'The reset did not wait for the task.');
        $this->assertSame(0, $DB->count_records('adaptivequiz_attempt', ['userid' => $this->scenario->userid]));
        $this->assertSame(0, $DB->count_records('local_catquiz_attempts', ['userid' => $this->scenario->userid]));
        $this->assertSame(0, $DB->count_records('local_catquiz_progress', ['userid' => $this->scenario->userid]));
        $this->assertSame(0, lifecycle::problems(lifecycle::inventory()), json_encode(lifecycle::inventory()));
    }

    /**
     * Resets the hooks.
     */
    protected function tearDown(): void {
        cancel_expired_attempts::$beforecommit = null;
        lifecycle::simulate_fault(null);
        putenv('CATQUIZ_TESTING_SKIP_FEEDBACK');
        parent::tearDown();
    }
}
