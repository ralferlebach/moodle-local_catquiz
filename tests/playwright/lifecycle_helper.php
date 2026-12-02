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
 * What lifecycle.spec.ts cannot do or see in the browser (host #27, adapter #13, engine #181/#182). Test sites only.
 *
 *   --cmid=N --username=U --delete    deletes the person's attempt as delattempt.php does (adaptivequiz_delete_attempt)
 *   --cmid=N --reset                  resets the course of the activity as the course reset does
 *   --cmid=N --inventory              lifecycle::inventory() of the activity and lifecycle::problems()
 *   --cmid=N --username=U --policies  the policies of the person's last attempt (attempt_policies::of()) and the
 *                                     policies column of its export
 *   --cmid=N --username=U --retention removes the working state of the last attempt (head and steps), as the retention
 *   --population=V / --penalty=V      stores a setting of #181 / #182
 *
 * Prints one JSON line.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/locallib.php');
require_once($CFG->dirroot . '/mod/adaptivequiz/lib.php');

[$options] = cli_get_params(['cmid' => 0, 'username' => '', 'delete' => false, 'reset' => false, 'inventory' => false,
    'policies' => false, 'retention' => false, 'population' => null, 'penalty' => null]);
$out = [];
if ($options['population'] !== null) {
    set_config('population_minimum', (string) $options['population'], 'local_catquiz');
}
if ($options['penalty'] !== null) {
    set_config('time_penalty_threshold', (string) $options['penalty'], 'local_catquiz');
}
$cm = $options['cmid'] ? get_coursemodule_from_id('adaptivequiz', (int) $options['cmid'], 0, false, MUST_EXIST) : null;
$adaptivequiz = $cm ? $DB->get_record('adaptivequiz', ['id' => $cm->instance], '*', MUST_EXIST) : null;
$user = $options['username'] ? $DB->get_record('user', ['username' => $options['username']], '*', MUST_EXIST) : null;
$attempt = ($adaptivequiz && $user) ? $DB->get_records(
    'adaptivequiz_attempt',
    ['instance' => $adaptivequiz->id, 'userid' => $user->id],
    'id DESC',
    '*',
    0,
    1
) : [];
$attempt = $attempt ? reset($attempt) : null;

if ($options['delete'] && $attempt) {
    adaptivequiz_delete_attempt($adaptivequiz, $attempt);
    $out['deleted'] = (int) $attempt->id;
}
if ($options['reset'] && $adaptivequiz) {
    $status = adaptivequiz_reset_userdata((object) ['courseid' => $adaptivequiz->course, 'reset_adaptivequiz_all' => 1]);
    $out['reset'] = array_values(array_map(fn($entry) => (bool) $entry['error'], $status));
}
if ($options['retention'] && $attempt) {
    $catattemptid = \local_catquiz\teststrategy\progress::get_cat_attempt_id((int) $attempt->id, 'mod_adaptivequiz');
    $DB->delete_records('local_catquiz_progress', ['attemptid' => $catattemptid]);
    if ($DB->get_manager()->table_exists('local_catquiz_progress_steps')) {
        $DB->delete_records('local_catquiz_progress_steps', ['catattemptid' => $catattemptid]);
    }
    $out['retention'] = (int) $catattemptid;
}
if ($options['policies'] && $attempt) {
    $catattemptid = \local_catquiz\teststrategy\progress::get_cat_attempt_id((int) $attempt->id, 'mod_adaptivequiz');
    $out['attemptid'] = (int) $attempt->id;
    $out['state'] = (string) $attempt->attemptstate;
    $out['policies'] = $catattemptid ? \local_catquiz\local\attempt\attempt_policies::of((int) $catattemptid) : null;
    $rows = \local_catquiz\local\attempt\attempt_export::rows((int) $attempt->id);
    $out['export'] = $rows[0]['policies'] ?? null;
}
if ($options['inventory'] && $adaptivequiz) {
    $inventory = \mod_adaptivequiz\local\attempt\lifecycle::inventory((int) $adaptivequiz->id);
    $out['problems'] = \mod_adaptivequiz\local\attempt\lifecycle::problems($inventory);
    $out['attempts'] = $DB->count_records('adaptivequiz_attempt', ['instance' => $adaptivequiz->id]);
}
if ($user && $adaptivequiz) {
    $out['rows'] = $DB->count_records('adaptivequiz_attempt', ['instance' => $adaptivequiz->id, 'userid' => $user->id]);
    $out['catattempts'] = $DB->count_records('local_catquiz_attempts', ['instanceid' => $adaptivequiz->id,
        'userid' => $user->id]);
}
echo json_encode($out) . "\n";
