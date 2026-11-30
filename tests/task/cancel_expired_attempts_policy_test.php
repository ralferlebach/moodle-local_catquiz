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
use local_catquiz\local\attempt\expiry_policy;
use local_catquiz\local\status;
use local_catquiz\task\cancel_expired_attempts;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/catquiz/tests/fixtures/concurrent_processes.php');

/**
 * The expiry policy in the database and the task that applies it (#178): the policy of the lab, both spellings of the
 * component, the default of the site not set, the lock of a request, an attempt completed meanwhile, the log.
 *
 * @package    local_catquiz
 * @copyright  2026 Wunderbyte GmbH <info@wunderbyte.at>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\task\cancel_expired_attempts::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\local\attempt\expiry_policy::class)]
final class cancel_expired_attempts_policy_test extends advanced_testcase {
    use \local_catquiz_concurrent_processes;

    /** @var \stdClass */
    private \stdClass $quiz;

    /** @var \stdClass */
    private \stdClass $user;

    /**
     * An activity with the CAT model and a student.
     *
     * @param array|null $settings settings of the test, null: no row
     * @param string $component spelling of the component of the settings row
     */
    private function activity(?array $settings, string $component = 'mod_adaptivequiz'): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $this->quiz = $this->getDataGenerator()->create_module('adaptivequiz', [
            'course' => $course->id, 'attemptfeedbackeditor' => ['text' => '', 'format' => FORMAT_HTML],
        ]);
        $DB->set_field('adaptivequiz', 'catmodel', 'catquiz', ['id' => $this->quiz->id]);
        $this->user = $this->getDataGenerator()->create_and_enrol($course, 'student');
        if ($settings !== null) {
            $this->settings_row($settings, $component);
        }
    }

    /**
     * A settings row of the test of the activity.
     *
     * @param array $settings
     * @param string $component
     * @return int
     */
    private function settings_row(array $settings, string $component): int {
        global $DB;
        return (int) $DB->insert_record('local_catquiz_tests', (object) [
            'componentid' => $this->quiz->id, 'component' => $component, 'json' => json_encode((object) $settings),
            'contextid' => 1, 'status' => 2, 'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * An open attempt started some time ago, with its CAT attempt.
     *
     * @param int $age seconds since the start
     * @return int adaptivequiz_attempt.id
     */
    private function open_attempt(int $age): int {
        global $DB;
        static $unique = 9100;
        $created = time() - $age;
        $id = (int) $DB->insert_record('adaptivequiz_attempt', (object) [
            'instance' => $this->quiz->id, 'userid' => $this->user->id, 'uniqueid' => $unique++,
            'attemptstate' => 'inprogress', 'attemptstopcriteria' => '', 'questionsattempted' => 1500,
            'difficultysum' => 0, 'standarderror' => 0.3, 'measure' => 0, 'timecreated' => $created, 'timemodified' => time() - 30,
        ]);
        $DB->insert_record('local_catquiz_attempts', (object) [
            'userid' => $this->user->id, 'attemptid' => $id, 'component' => 'mod_adaptivequiz', 'contextid' => 1,
            'status' => 2, 'timecreated' => $created, 'timemodified' => $created,
        ]);
        return $id;
    }

    /**
     * Runs the task and returns its log.
     *
     * @return string
     */
    private function run_task(): string {
        ob_start();
        (new cancel_expired_attempts())->execute();
        return (string) ob_get_clean();
    }

    /**
     * State and engine status of an attempt.
     *
     * @param int $id
     * @return array
     */
    private function state(int $id): array {
        global $DB;
        return [
            $DB->get_field('adaptivequiz_attempt', 'attemptstate', ['id' => $id]),
            (int) $DB->get_field('local_catquiz_attempts', 'status', ['attemptid' => $id]),
        ];
    }

    /**
     * Run 103 (CLARA, 16./17.11.2026): a lab test with the time limit switched off ran into the default of the site and
     * was closed after a day. With the policy "none" set by the lab it stays open; a regular test next to it keeps the
     * default. The lab reads the policy back. Removing the policy restores the default.
     */
    public function test_the_policy_of_the_lab_keeps_a_long_run_open(): void {
        $this->resetAfterTest();
        set_config('maximum_attempt_duration_hours', 24, 'local_catquiz');
        $this->activity(['catquiz_includetimelimit' => '0']);
        $this->assertSame(1, expiry_policy::set_for_activity((int) $this->quiz->id, expiry_policy::NONE));
        $this->assertSame(
            ['seconds' => null, 'source' => expiry_policy::SOURCE_TEST_NONE, 'note' => ''],
            expiry_policy::for_activity((int) $this->quiz->id)->describe()
        );
        $long = $this->open_attempt(30 * HOURSECS);
        $lab = $this->quiz;
        $this->activity(['catquiz_includetimelimit' => '0']);
        $regular = $this->open_attempt(30 * HOURSECS);

        $log = $this->run_task();
        $this->assertSame('inprogress', $this->state($long)[0], 'The long run of the lab stays open.');
        $this->assertSame(['complete', status::to_int(status::CLOSED_BY_TIMELIMIT)], $this->state($regular));
        $this->assertMatchesRegularExpression(
            '/attempt ' . $regular . ' \(activity ' . $this->quiz->id . '\): closed - time over; limit 86400 s \(site-default/',
            $log
        );
        $this->assertStringContainsString('unlimited 1', $log);
        // Issue #178 AK05: the attempts without a limit are not logged one by one, but per activity with their policy.
        $this->assertStringContainsString(
            '  activity ' . $lab->id . ': unlimited 1 [' . $long . ']; limit none s (test-policy-none)',
            $log
        );

        // The lab removes its policy: the default applies again.
        expiry_policy::set_for_activity((int) $lab->id, null);
        $this->run_task();
        $this->assertSame('complete', $this->state($long)[0]);
    }

    /**
     * The settings of both spellings of the component are read; the newest row wins; the lab writes all rows.
     */
    public function test_both_spellings_of_the_component(): void {
        $this->resetAfterTest();
        $this->activity(['catquiz_expirypolicy' => 600], 'adaptivequiz');
        $this->assertSame(600, expiry_policy::for_activity((int) $this->quiz->id)->seconds);
        $this->settings_row(['catquiz_expirypolicy' => 1200], 'mod_adaptivequiz');
        $this->assertSame(1200, expiry_policy::for_activity((int) $this->quiz->id)->seconds, 'The newest row wins.');
        $this->assertSame(2, expiry_policy::set_for_activity((int) $this->quiz->id, 3600));
        $this->assertSame(3600, expiry_policy::for_activity((int) $this->quiz->id)->seconds);
        $this->expectException(\coding_exception::class);
        expiry_policy::set_for_activity((int) $this->quiz->id, 0);
    }

    /**
     * The default of the site not set is 24 hours. RED before: intval(false) made it 0, no limit at all.
     */
    public function test_the_default_of_the_site_not_set_is_a_day(): void {
        $this->resetAfterTest();
        unset_config('maximum_attempt_duration_hours', 'local_catquiz');
        $this->activity(null);
        $young = $this->open_attempt(23 * HOURSECS);
        $old = $this->open_attempt(25 * HOURSECS);
        $this->run_task();
        $this->assertSame('inprogress', $this->state($young)[0]);
        $this->assertSame('complete', $this->state($old)[0]);
    }

    /**
     * An attempt in a request - the lock of its item administration is held, a last answer is processed - is left for
     * the next run; then it is closed. RED before: the task closed it under the running request.
     */
    public function test_an_attempt_in_a_request_is_left_for_the_next_run(): void {
        global $CFG;
        $this->resetAfterTest();
        // Locks of the files: a second lock of the same resource in this process is refused, as for another request.
        $CFG->lock_factory = '\core\lock\file_lock_factory';
        $this->activity(['catquiz_expirypolicy' => 3600]);
        $attempt = $this->open_attempt(2 * HOURSECS);
        $lock = \core\lock\lock_config::get_lock_factory('mod_adaptivequiz')
            ->get_lock('adaptivequiz_itemadministration_' . $this->quiz->id . '_' . $this->user->id, 0);
        $this->assertNotFalse($lock);
        try {
            $log = $this->run_task();
        } finally {
            $lock->release();
        }
        $this->assertSame('inprogress', $this->state($attempt)[0]);
        $this->assertMatchesRegularExpression('/attempt ' . $attempt . ' .*: locked - /', $log);
        $this->assertStringContainsString('locked 1', $log);

        $this->run_task();
        $this->assertSame(['complete', status::to_int(status::CLOSED_BY_TIMELIMIT)], $this->state($attempt));
    }

    /**
     * An attempt removed after the task read it - a reset, the deletion of the attempt or of the activity - is not
     * touched: no error, nothing written for it (host #27, lab #178).
     */
    public function test_an_attempt_removed_meanwhile_is_left_alone(): void {
        global $DB;
        $this->resetAfterTest();
        $this->activity(['catquiz_expirypolicy' => 3600]);
        $attempt = $this->open_attempt(2 * HOURSECS);
        $read = $DB->get_record('adaptivequiz_attempt', ['id' => $attempt]);
        $DB->delete_records('adaptivequiz_attempt', ['id' => $attempt]);

        ob_start();
        $task = new cancel_expired_attempts();
        (new \ReflectionProperty($task, 'currenttime'))->setValue($task, time());
        $decision = $task->decide($read, 'closed by the time limit');
        $log = (string) ob_get_clean();
        $this->assertSame('ended', $decision);
        $this->assertMatchesRegularExpression('/attempt ' . $attempt . ' .*: ended - completed or removed/', $log);
        $this->assertSame(2, (int) $DB->get_field('local_catquiz_attempts', 'status', ['attemptid' => $attempt]));
    }

    /**
     * An attempt completed by its own request after the task read it keeps its end: no second completion, no status of
     * the time limit. RED before: the engine status was overwritten with "closed by the time limit".
     */
    public function test_an_attempt_completed_meanwhile_keeps_its_end(): void {
        global $DB;
        $this->resetAfterTest();
        $this->activity(['catquiz_expirypolicy' => 3600]);
        $attempt = $this->open_attempt(2 * HOURSECS);
        $read = $DB->get_record('adaptivequiz_attempt', ['id' => $attempt]);
        // The request of the attempt ends it regularly, before the task gets to it.
        $DB->update_record('adaptivequiz_attempt', (object) ['id' => $attempt, 'attemptstate' => 'complete',
            'attemptstopcriteria' => 'regular', 'timefinished' => time()]);
        $precision = status::to_int(status::STOP_TARGET_PRECISION);
        $DB->set_field('local_catquiz_attempts', 'status', $precision, ['attemptid' => $attempt]);

        ob_start();
        $task = new cancel_expired_attempts();
        (new \ReflectionProperty($task, 'currenttime'))->setValue($task, time());
        $decision = $task->decide($read, 'closed by the time limit');
        $log = (string) ob_get_clean();

        $this->assertSame('ended', $decision);
        $this->assertSame(['complete', status::to_int(status::STOP_TARGET_PRECISION)], $this->state($attempt));
        $this->assertSame('regular', $DB->get_field('adaptivequiz_attempt', 'attemptstopcriteria', ['id' => $attempt]));
        $this->assertMatchesRegularExpression('/attempt ' . $attempt . ' .*: ended - /', $log);

        // The same between the second reading and the completion (a completion of the host that takes no lock): the
        // completion says it did nothing, and the status stays.
        $complete = new \ReflectionMethod($task, 'complete');
        $this->assertFalse($complete->invoke($task, $read, 'closed by the time limit'));
        $this->assertSame(['complete', status::to_int(status::STOP_TARGET_PRECISION)], $this->state($attempt));
        $this->assertStringNotContainsString('user', $log, 'The log names no user.');
    }

    /**
     * #178 AK03 (audit 28.11.2026): the policy is read again under the lock. The lab sets "none" or a longer limit after
     * the task read the policy and before it closes the attempt: the attempt stays open. RED before: it was closed by the
     * limit of the start of the run.
     */
    public function test_a_policy_changed_after_the_read_of_the_task_is_read_again(): void {
        global $DB;
        $this->resetAfterTest();
        $this->activity(['catquiz_expirypolicy' => 3600]);
        $attempt = $this->open_attempt(2 * HOURSECS);
        $read = $DB->get_record('adaptivequiz_attempt', ['id' => $attempt]);
        foreach ([[expiry_policy::NONE, 'unlimited'], [3 * 3600, 'kept']] as [$value, $expected]) {
            $task = new cancel_expired_attempts();
            (new \ReflectionProperty($task, 'currenttime'))->setValue($task, time());
            // The task reads the policy of the activity: one hour, the attempt is expired.
            $this->assertTrue($task->exceeds_maxtime($read));
            expiry_policy::set_for_activity((int) $this->quiz->id, $value);
            ob_start();
            $decision = $task->decide($read, 'closed by the time limit');
            $log = (string) ob_get_clean();
            $this->assertSame($expected, $decision);
            $this->assertSame(['inprogress', 2], $this->state($attempt));
            $this->assertMatchesRegularExpression(
                '/attempt ' . $attempt . ' .*: ' . $expected . ' - the (policy|limit) changed/',
                $log
            );
            expiry_policy::set_for_activity((int) $this->quiz->id, 3600);
        }
    }

    /**
     * #178 AK04: a failure in the closure - after the completion and the status, before the commit - leaves the attempt
     * open with its status, and the next run closes it. The log names the class and the code of the error, not its
     * message. RED before: the attempt was complete without the status of the time limit, and the message was logged.
     */
    public function test_a_failure_in_the_closure_leaves_the_attempt_for_the_next_run(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $this->activity(['catquiz_expirypolicy' => 3600]);
        $attempt = $this->open_attempt(2 * HOURSECS);
        cancel_expired_attempts::$beforecommit = function () {
            throw new \moodle_exception('generalexceptionmessage', 'error', '', 'SELECT email FROM mdl_user WHERE id = 7');
        };
        try {
            $log = $this->run_task();
        } finally {
            cancel_expired_attempts::$beforecommit = null;
        }
        $this->assertSame(['inprogress', 2], $this->state($attempt), 'Nothing of the closure is left.');
        $this->assertMatchesRegularExpression(
            '/attempt ' . $attempt . ' .*: error - (core\\\\exception\\\\)?moodle_exception generalexceptionmessage; the next run/',
            $log
        );
        $this->assertStringNotContainsString('SELECT', $log);
        $this->assertStringNotContainsString('email', $log);

        $this->run_task();
        $this->assertSame(['complete', status::to_int(status::CLOSED_BY_TIMELIMIT)], $this->state($attempt));
    }

    /**
     * #178 AK02: settings that are no JSON object are not replaced by an empty object - nothing is written, the call
     * throws. RED before: the broken row was overwritten with {"catquiz_expirypolicy": "none"}, every other setting gone.
     */
    public function test_settings_that_cannot_be_read_are_not_overwritten(): void {
        global $DB;
        $this->resetAfterTest();
        $this->activity(['catquiz_selectteststrategy' => 2]);
        $broken = $this->settings_row(['x' => 1], 'mod_adaptivequiz');
        $DB->set_field('local_catquiz_tests', 'json', '{"catquiz_selectteststrategy": 2,', ['id' => $broken]);
        $before = $DB->get_records_menu('local_catquiz_tests', ['componentid' => $this->quiz->id], 'id', 'id, json');
        try {
            expiry_policy::set_for_activity((int) $this->quiz->id, expiry_policy::NONE);
            $this->fail('Broken settings are not overwritten.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('no JSON object', $e->getMessage());
        }
        $this->assertSame(
            $before,
            $DB->get_records_menu('local_catquiz_tests', ['componentid' => $this->quiz->id], 'id', 'id, json'),
            'No row was written, not even the readable one.'
        );
    }

    /**
     * #178 AK02: an activity without settings has no test to set a policy for - setting one throws, removing one is 0.
     * RED before: both returned 0, and the lab could not tell a policy set from none.
     */
    public function test_an_activity_without_settings_is_said(): void {
        $this->resetAfterTest();
        $this->activity(null);
        $this->assertSame(0, expiry_policy::set_for_activity((int) $this->quiz->id, null));
        $this->expectException(\coding_exception::class);
        $this->expectExceptionMessage('has no settings of a test');
        expiry_policy::set_for_activity((int) $this->quiz->id, expiry_policy::NONE);
    }

    /**
     * #178 AK02: the policy of the lab is no field of the form; saving the activity keeps it. RED before: the save wrote
     * the settings of the form, the policy was gone, and the long run of the lab fell back to the default of the site.
     */
    public function test_saving_the_activity_keeps_the_policy_of_the_lab(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->activity(null);
        $form = (object) [
            'id' => $this->quiz->id, 'instance' => $this->quiz->id, 'course' => $this->quiz->course, 'section' => 1,
            'catquiz_catscales' => 1, 'numberoffeedbackoptions' => 2,
        ];
        catquiz_handler::add_or_update_instance_callback(clone $form);
        $this->assertSame(1, expiry_policy::set_for_activity((int) $this->quiz->id, expiry_policy::NONE));

        catquiz_handler::add_or_update_instance_callback(clone $form);
        $this->assertSame(expiry_policy::SOURCE_TEST_NONE, expiry_policy::for_activity((int) $this->quiz->id)->source);

        // A form that brings a policy of its own (a copy of the settings) wins.
        catquiz_handler::add_or_update_instance_callback((object) ((array) $form + [expiry_policy::SETTING => 600]));
        $this->assertSame(600, expiry_policy::for_activity((int) $this->quiz->id)->seconds);
    }

    /**
     * #178 AK02: the lab and the save of the activity write the settings under one lock; a writer that cannot get it in
     * time writes nothing and says so.
     */
    public function test_a_writer_waits_for_the_lock_of_the_settings(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $CFG->lock_factory = '\core\lock\file_lock_factory';
        $this->activity(['catquiz_expirypolicy' => 600]);
        $held = expiry_policy::lock_settings((int) $this->quiz->id);
        $timeout = expiry_policy::$locktimeout;
        expiry_policy::$locktimeout = 0;
        try {
            expiry_policy::set_for_activity((int) $this->quiz->id, expiry_policy::NONE);
            $this->fail('The lock is held by another writer.');
        } catch (\moodle_exception $e) {
            $this->assertSame('locktimeout', $e->errorcode);
        } finally {
            expiry_policy::$locktimeout = $timeout;
            $held->release();
        }
        $this->assertSame(600, expiry_policy::for_activity((int) $this->quiz->id)->seconds);
        $this->assertSame(1, expiry_policy::set_for_activity((int) $this->quiz->id, expiry_policy::NONE));
    }

    /**
     * #178 AK05 (audit 30.11.2026): the line of an activity names the attempts its policy kept - their ids, at most
     * LOGGED_ATTEMPTS, the rest as a number - and only those the policy of the start of the run decided. An attempt kept
     * under the lock by a policy changed meanwhile has its own line with that policy. RED before: it was counted in the
     * line of the activity under the policy of the start ("unlimited 1; limit 3600 s"), which contradicted its own line;
     * and no line named an attempt.
     */
    public function test_the_lines_of_the_kept_attempts_name_them_and_the_policy_that_decided(): void {
        global $DB;
        $this->resetAfterTest();
        $this->activity(['catquiz_expirypolicy' => expiry_policy::NONE]);
        $lab = $this->quiz;
        $kept = [];
        for ($i = 0; $i < cancel_expired_attempts::LOGGED_ATTEMPTS + 3; $i++) {
            $kept[] = $this->open_attempt(30 * HOURSECS);
        }
        $this->activity(['catquiz_expirypolicy' => 3600]);
        $first = $this->open_attempt(2 * HOURSECS);
        $second = $this->open_attempt(2 * HOURSECS);
        $changed = $this->quiz;
        // While the first attempt is closed, the lab sets "none": the second one is decided under the lock by that.
        cancel_expired_attempts::$beforecommit = function () use ($DB, $changed) {
            cancel_expired_attempts::$beforecommit = null;
            $DB->set_field_select(
                'local_catquiz_tests',
                'json',
                json_encode(['catquiz_expirypolicy' => expiry_policy::NONE]),
                'componentid = ?',
                [$changed->id]
            );
        };
        try {
            $log = $this->run_task();
        } finally {
            cancel_expired_attempts::$beforecommit = null;
        }
        sort($kept);
        $this->assertStringContainsString(
            '  activity ' . $lab->id . ': unlimited 23 [' . implode(' ', array_slice($kept, 0, 20)) . ' +3]; limit none s '
                . '(test-policy-none)',
            $log
        );
        $this->assertSame('complete', $this->state($first)[0]);
        $this->assertSame('inprogress', $this->state($second)[0]);
        $this->assertMatchesRegularExpression(
            '/attempt ' . $second . ' \\(activity ' . $changed->id . '\\): unlimited - the policy changed meanwhile; '
                . 'limit none s \\(test-policy-none/',
            $log
        );
        $this->assertStringNotContainsString('  activity ' . $changed->id . ':', $log, 'No line under the policy of the start.');
    }

    /**
     * #178 AK04 (audit 30.11.2026), two processes: the task has read the policy and is closing the attempt; a writer of
     * the policy (the lab) comes now. It cannot take the lock of the settings until the task committed, and writes its
     * policy after. The order is set by barriers. RED before: the writer took the lock at once and changed the policy
     * between the read of the task and its commit - the attempt was closed by a policy no longer in force.
     */
    public function test_a_writer_cannot_change_the_policy_between_the_read_and_the_commit(): void {
        $this->resetAfterTest();
        $this->require_concurrent_processes();
        $this->preventResetByRollback();
        $this->activity(['catquiz_expirypolicy' => 3600]);
        $attempt = $this->open_attempt(2 * HOURSECS);
        $answers = $this->at_the_same_time(2, function (int $i) {
            if ($i === 0) {
                cancel_expired_attempts::$beforecommit = function () {
                    $this->signal('in-commit');
                    $this->wait_for('writer-tried');
                };
                return $this->run_task();
            }
            if (!$this->wait_for('in-commit')) {
                return 'the task never came to its commit';
            }
            try {
                expiry_policy::lock_settings((int) $this->quiz->id, 0)->release();
                $first = 'got the lock';
            } catch (\moodle_exception $e) {
                $first = $e->errorcode;
            }
            $this->signal('writer-tried');
            expiry_policy::$locktimeout = 20;
            return [$first, expiry_policy::set_for_activity((int) $this->quiz->id, expiry_policy::NONE)];
        });
        $this->assertArrayNotHasKey('error', $answers[0], $answers[0]['error'] ?? '');
        $this->assertArrayNotHasKey('error', $answers[1], $answers[1]['error'] ?? '');
        $this->assertSame(['locktimeout', 1], $answers[1]['ok'], 'The writer waits for the commit of the task.');
        $this->assertMatchesRegularExpression('/attempt ' . $attempt . ' .*: closed - time over; limit 3600 s/', $answers[0]['ok']);
        $this->assertSame(['complete', status::to_int(status::CLOSED_BY_TIMELIMIT)], $this->state($attempt));
        $this->assertSame(expiry_policy::SOURCE_TEST_NONE, expiry_policy::for_activity((int) $this->quiz->id)->source);
    }

    /**
     * #178 AK04 (audit 30.11.2026), two processes: a writer of the policy holds the lock of the settings when the task
     * comes to the attempt. The task does not decide by the policy being replaced: it leaves the attempt for the next
     * run, and says why. The next run reads the new policy. RED before: the task closed the attempt by the old policy
     * while the writer was replacing it.
     */
    public function test_the_task_leaves_an_attempt_whose_policy_is_being_written(): void {
        $this->resetAfterTest();
        $this->require_concurrent_processes();
        $this->preventResetByRollback();
        $this->activity(['catquiz_expirypolicy' => 3600]);
        $attempt = $this->open_attempt(2 * HOURSECS);
        $answers = $this->at_the_same_time(2, function (int $i) {
            if ($i === 1) {
                $lock = expiry_policy::lock_settings((int) $this->quiz->id);
                $this->signal('writer-holds');
                $this->wait_for('task-done');
                $lock->release();
                return 'released';
            }
            $this->wait_for('writer-holds');
            try {
                return $this->run_task();
            } finally {
                $this->signal('task-done');
            }
        });
        $this->assertArrayNotHasKey('error', $answers[0], $answers[0]['error'] ?? '');
        $this->assertMatchesRegularExpression(
            '/attempt ' . $attempt . ' .*: locked - the settings of the test are being written; the next run tries again/',
            $answers[0]['ok']
        );
        $this->assertSame(['inprogress', 2], $this->state($attempt));
        expiry_policy::set_for_activity((int) $this->quiz->id, expiry_policy::NONE);
        $this->assertStringContainsString('unlimited 1 [' . $attempt . ']', $this->run_task());
        $this->assertSame('inprogress', $this->state($attempt)[0]);
    }
}
