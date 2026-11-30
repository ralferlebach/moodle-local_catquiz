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

/**
 * Class cancel_expired_attempts.
 *
 * @package local_catquiz
 * @author David Szkiba <david.szkiba@wunderbyte.at>
 * @copyright 2024 Wunderbyte GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquiz\task;

use cache_helper;
use context_module;
use dml_exception;
use local_catquiz\catquiz;
use local_catquiz\local\attempt\expiry_policy;
use local_catquiz\local\status;
use mod_adaptivequiz\local\attempt\attempt_state;
use core\lock\lock_config;
use stdClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once("$CFG->dirroot/mod/adaptivequiz/locallib.php");

/**
 * Closes open CAT quiz attempts whose time is over, by the effective expiry policy of their test (#178).
 *
 * The policy: expiry_policy (doc/issue-178-ablaufpolicy.md). An attempt is closed under the lock of its item
 * administration (the lock of mod_adaptivequiz the question requests hold): an attempt in a request right now - a last
 * answer, a resume - is left for the next run. Under the lock the attempt and its policy are read again; only an
 * attempt still in progress and still expired by the policy of now is closed, with the stop code "timelimit", in one
 * transaction with its status - a failure leaves it open for the next run. The engine status is set only for an attempt
 * closed by this run: one completed by its own request in the meantime keeps its end.
 * Each decision is logged with the attempt, the activity, the limit and its source - no data of a person or an answer.
 *
 * @package local_catquiz
 * @author David Szkiba <david.szkiba@wunderbyte.at>
 * @copyright 2024 Wunderbyte GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cancel_expired_attempts extends \core\task\scheduled_task {
    /**
     * Allow some extra time before closing an expired attempt.
     * @var float
     */
    const BUFFER_TIME_FACTOR = expiry_policy::BUFFER_FACTOR;

    /**
     * Seconds the task waits for the lock of an attempt: none, a request holds it, the next run tries again.
     * @var int
     */
    public static int $locktimeout = 0;

    /**
     * Test seam (#178 AK04): called inside the transaction of a closure, after the completion and the status, before
     * the commit. A failure there - or anywhere in the closure - leaves the attempt as it was, for the next run.
     * @var \Closure|null
     */
    public static ?\Closure $beforecommit = null;

    /** @var int Activities whose kept and unlimited attempts the log lists one by one; the rest in a sum. */
    public const LOGGED_ACTIVITIES = 50;

    /** @var int Attempt ids a line of the log names per activity and decision; the rest as a number (#178 AK05). */
    public const LOGGED_ATTEMPTS = 20;

    /**
     * The attempts kept or left without a limit by the policy of the start of the run: activity => decision => ids.
     * @var array
     */
    private array $quiet = [];

    /**
     * Holds adaptivequiz records as stdClass entires.
     * @var array
     */
    private array $quizzes = [];

    /**
     * The policies of the activities with open attempts, by activity id.
     * @var expiry_policy[]
     */
    private array $policies = [];

    /**
     * Current timestamp
     * @var int
     */
    private int $currenttime;

    /**
     * Returns task name.
     * @return string
     */
    public function get_name() {
        return get_string('cancelexpiredattempts', 'local_catquiz');
    }

    /**
     * Cancel expired quiz attempts.
     *
     * @return void
     */
    public function execute() {
        global $DB, $CFG;
        mtrace("Running cancel_expired_attempts task.");
        $this->currenttime = time();
        $this->policies = [];
        $this->quiet = [];

        $sql = <<<SQL
        SELECT aa.*
        FROM {adaptivequiz} a
        JOIN {adaptivequiz_attempt} aa
            ON a.id = aa.instance
        WHERE a.catmodel = 'catquiz'
            AND aa.attemptstate = :inprogress
        SQL;
        $params = ['inprogress' => attempt_state::IN_PROGRESS];
        if (!$records = $DB->get_records_sql($sql, $params)) {
            mtrace("No attempts are in progress. Exiting.");
            return;
        }

        $statusmessage = get_string('attemptclosedbytimelimit', 'local_catquiz');
        require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');
        $decisions = [];
        foreach ($records as $record) {
            $decision = $this->decide($record, $statusmessage);
            $decisions[$decision] = ($decisions[$decision] ?? 0) + 1;
        }
        // Issue #178 AK05 (audit 30.11.2026): only the attempts the policy of the start of the run kept, with that policy. The
        // ones kept under the lock by a policy changed meanwhile have a line of their own, with the policy of then -
        // before, they were counted here under the policy of the start, which the log then contradicted.
        $this->log_quiet($this->quiet);
        ksort($decisions);
        $summary = implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($decisions), $decisions));
        mtrace(sprintf(
            'Processed %d open attempts in %d seconds and marked %d as completed (%s)',
            count($records),
            time() - $this->currenttime,
            $decisions['closed'] ?? 0,
            $summary
        ));
    }

    /**
     * Decides about one open attempt and logs what it did unless it was kept.
     *
     * @param stdClass $record adaptivequiz_attempt record, as read at the start of the run
     * @param string $statusmessage
     * @return string closed, kept, unlimited, locked, ended, error
     */
    public function decide(stdClass $record, string $statusmessage): string {
        $policy = $this->policy_of((int) $record->instance);
        if ($policy->seconds === null) {
            $this->quiet[(int) $record->instance]['unlimited'][] = (int) $record->id;
            return 'unlimited';
        }
        if (!$policy->expired((int) $record->timecreated, $this->currenttime)) {
            $this->quiet[(int) $record->instance]['kept'][] = (int) $record->id;
            return 'kept';
        }
        $resource = 'adaptivequiz_itemadministration_' . (int) $record->instance . '_' . (int) $record->userid;
        $lock = lock_config::get_lock_factory('mod_adaptivequiz')->get_lock($resource, self::$locktimeout);
        if (!$lock) {
            $this->log($record, $policy, 'locked', 'a request holds the attempt; the next run tries again');
            return 'locked';
        }
        try {
            return $this->close_locked($record, $policy, $statusmessage);
        } catch (\Throwable $e) {
            // One attempt that cannot be closed - a broken record, a missing course module - does not stop the
            // others (mod_adaptivequiz #5).
            // The class and the code of the error, not its message: that can hold SQL or data of a person (#178 AK05).
            $code = $e instanceof \moodle_exception ? ' ' . $e->errorcode : '';
            $this->log($record, $policy, 'error', get_class($e) . $code . '; the next run tries again');
            return 'error';
        } finally {
            $lock->release();
        }
    }

    /**
     * Closes an attempt with the lock of its item administration held, if it is still open and expired.
     *
     * @param stdClass $record
     * @param expiry_policy $policy
     * @param string $statusmessage
     * @return string closed or ended
     */
    private function close_locked(stdClass $record, expiry_policy $policy, string $statusmessage): string {
        global $DB;
        $current = $DB->get_record('adaptivequiz_attempt', ['id' => $record->id]);
        if (!$current || $current->attemptstate !== attempt_state::IN_PROGRESS) {
            $this->log($record, $policy, 'ended', 'completed or removed by another request meanwhile');
            return 'ended';
        }
        // Issue #178 AK04 (audit 30.11.2026): the policy is read again and the attempt closed under the lock of the settings
        // of the test too - the lock its writers hold (expiry_policy::set_for_activity(), the save of the activity). A
        // writer comes before the read (the attempt is decided by its policy) or after the commit (the attempt was closed
        // by the policy before it), never between the two. Lock order: item administration, then the settings, then
        // the pool (catscale); no writer of the settings takes the lock of an item administration.
        // RED before: a policy written after the read and before the commit did not stop the closure.
        try {
            $settingslock = expiry_policy::lock_settings((int) $current->instance, self::$locktimeout);
        } catch (\moodle_exception $e) {
            if ($e->errorcode !== 'locktimeout') {
                throw $e;
            }
            $this->log($current, $policy, 'locked', 'the settings of the test are being written; the next run tries again');
            return 'locked';
        }
        try {
            // Issue #178 AK03 (audit 28.11.2026): the policy read again, not the one of the start of the run - the lab may
            // have set "none" or a longer limit meanwhile. RED before: the attempt was closed by the old limit.
            $policy = expiry_policy::for_activity((int) $current->instance);
            if ($policy->seconds === null) {
                $this->log($current, $policy, 'unlimited', 'the policy changed meanwhile');
                return 'unlimited';
            }
            if (!$policy->expired((int) $current->timecreated, time())) {
                $this->log($current, $policy, 'kept', 'the limit changed meanwhile');
                return 'kept';
            }
            // Issue #178 AK04: the completion, the status and what they write, all or nothing. A failure leaves the
            // attempt open for the next run - no attempt complete without its status, no grade without its end.
            $transaction = $DB->start_delegated_transaction();
            try {
                $completed = $this->complete($current, $statusmessage);
                if (self::$beforecommit !== null) {
                    (self::$beforecommit)($current);
                }
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
        } finally {
            $settingslock->release();
        }
        // After the commit: a request that fills the caches again reads the closed attempt.
        cache_helper::purge_by_event('changesinquizattempts');
        if (!$completed) {
            $this->log($current, $policy, 'ended', 'completed by another request meanwhile');
            return 'ended';
        }
        $this->log($current, $policy, 'closed', 'time over');
        return 'closed';
    }

    /**
     * One line per activity for the attempts kept and the ones without a limit by the policy of the start of the run:
     * they are not logged one by one, but the log says which policy kept them and which attempts (#178 AK05) - the
     * attempt ids of the activity (adaptivequiz_attempt.id), at most LOGGED_ATTEMPTS per decision, the rest as a
     * number; no user, no answer. At most LOGGED_ACTIVITIES lines; the rest in one sum.
     *
     * @param array $quiet activity id => decision => attempt ids
     */
    private function log_quiet(array $quiet): void {
        ksort($quiet);
        $shown = 0;
        $rest = [];
        foreach ($quiet as $activity => $ids) {
            if ($shown >= self::LOGGED_ACTIVITIES) {
                foreach ($ids as $decision => $list) {
                    $rest[$decision] = ($rest[$decision] ?? 0) + count($list);
                }
                continue;
            }
            $policy = $this->policy_of($activity);
            ksort($ids);
            $parts = [];
            foreach ($ids as $decision => $list) {
                sort($list);
                $named = array_slice($list, 0, self::LOGGED_ATTEMPTS);
                $more = count($list) - count($named);
                $parts[] = sprintf('%s %d [%s%s]', $decision, count($list), implode(' ', $named), $more ? " +$more" : '');
            }
            mtrace(sprintf(
                '  activity %d: %s; limit %s s (%s%s)',
                $activity,
                implode(', ', $parts),
                $policy->seconds === null ? 'none' : (string) $policy->seconds,
                $policy->source,
                $policy->note !== '' ? ', ' . $policy->note : ''
            ));
            $shown++;
        }
        if ($rest) {
            ksort($rest);
            mtrace(sprintf(
                '  %d more activities: %s',
                count($quiet) - $shown,
                implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($rest), $rest))
            ));
        }
    }

    /**
     * Writes one decision to the log of the task: the attempt, the activity, the limit and its source, run time and the
     * time since the last change. No user, no answer.
     *
     * @param stdClass $record
     * @param expiry_policy $policy
     * @param string $decision
     * @param string $reason
     */
    private function log(stdClass $record, expiry_policy $policy, string $decision, string $reason): void {
        mtrace(sprintf(
            '  attempt %d (activity %d): %s - %s; limit %s s (%s%s), run time %d s, last change %d s ago',
            (int) $record->id,
            (int) $record->instance,
            $decision,
            $reason,
            $policy->seconds === null ? 'none' : (string) $policy->seconds,
            $policy->source,
            $policy->note !== '' ? ', ' . $policy->note : '',
            $this->currenttime - (int) $record->timecreated,
            $this->currenttime - (int) ($record->timemodified ?? $record->timecreated)
        ));
    }

    /**
     * Closes one attempt with the completion every other end uses.
     *
     * By its id where the activity offers that (mod_adaptivequiz #5): an attempt without a question has
     * uniqueid 0, and several of those cannot be told apart by it.
     *
     * @param stdClass $record adaptivequiz_attempt record.
     * @param string $statusmessage
     * @return bool whether this call completed it (false: it was completed already)
     */
    private function complete(stdClass $record, string $statusmessage): bool {
        $quiz = $this->get_adaptivequiz($record->instance);
        $cm = get_coursemodule_from_instance('adaptivequiz', $record->instance, 0, false, MUST_EXIST);
        $context = context_module::instance($cm->id);
        // The code of mod_adaptivequiz's stop_reason::TIMELIMIT (issue #20), written out: an older activity has
        // neither the class nor the parameter and ignores it.
        if (function_exists('adaptivequiz_complete_attempt_by_id')) {
            $completed = adaptivequiz_complete_attempt_by_id((int) $record->id, $quiz, $context, $statusmessage, 'timelimit');
        } else {
            adaptivequiz_complete_attempt(
                (int) $record->uniqueid,
                $quiz,
                $context,
                (int) $record->userid,
                (string) $record->standarderror,
                $statusmessage,
                'timelimit'
            );
            $completed = true;
        }
        if ($completed) {
            // Only the attempt this run closed: an attempt completed by its own request keeps its status (#178 AK03).
            catquiz::set_final_attempt_status($record->id, status::CLOSED_BY_TIMELIMIT);
        }
        return $completed;
    }

    /**
     * The policy of an activity, read once per run.
     *
     * @param int $adaptivequizid
     * @return expiry_policy
     */
    private function policy_of(int $adaptivequizid): expiry_policy {
        if (!isset($this->policies[$adaptivequizid])) {
            $this->policies[$adaptivequizid] = expiry_policy::for_activity($adaptivequizid);
        }
        return $this->policies[$adaptivequizid];
    }

    /**
     * Checks whether the given attempt exceeds the max attempt time of its test (expiry_policy).
     *
     * @param stdClass $record The attempt record
     * @return bool
     */
    public function exceeds_maxtime(stdClass $record): bool {
        $this->currenttime = $this->currenttime ?? time();
        return $this->policy_of((int) $record->instance)->expired((int) $record->timecreated, $this->currenttime);
    }

    /**
     * Returns an adaptivequiz with the given ID.
     *
     * @param int $id
     * @return stdClass
     * @throws dml_exception
     */
    private function get_adaptivequiz(int $id): stdClass {
        global $DB;
        if (array_key_exists($id, $this->quizzes)) {
            return $this->quizzes[$id];
        }

        $adaptivequiz = $DB->get_record('adaptivequiz', ['id' => $id], '*', MUST_EXIST);
        $this->quizzes[$adaptivequiz->id] = $adaptivequiz;
        return $adaptivequiz;
    }
}
