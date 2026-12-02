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
 * What the browser cannot see, for tests/cat-attempt-path.spec.ts (re-audit 19.11.2026, Playwright P0).
 *
 *   --state --cmid=N --username=U   JSON: the last attempt of the person at the activity - state, stop code, slots,
 *                                   distinct questions, questions answered, result status and validity, grade,
 *                                   completion state, CAT attempts and finalisation, completion events; the result
 *                                   rows of the global scale and of the primary scales, and the standard error of the
 *                                   global scale computed here in closed form (2PL) from the answers (#163/#174)
 *   --break-items                   the item parameters of the site disappear (kept in the data directory): the
 *                                   next selection fails - a real technical error, as in the adapter's replay
 *   --restore-items                 puts them back
 *
 * Not for a production site.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/completionlib.php');

[$options] = cli_get_params(['state' => false, 'cmid' => 0, 'username' => '', 'break-items' => false,
    'restore-items' => false]);
$keep = $CFG->dataroot . '/catpath_itemparams.json';

if ($options['break-items']) {
    if (!file_exists($keep)) {
        file_put_contents($keep, json_encode(array_values($DB->get_records('local_catquiz_itemparams'))));
    }
    $DB->delete_records('local_catquiz_itemparams');
    purge_all_caches();
    echo json_encode(['broken' => true]) . "\n";
    exit(0);
}
if ($options['restore-items']) {
    if (file_exists($keep)) {
        foreach (json_decode(file_get_contents($keep)) as $row) {
            if (!$DB->record_exists('local_catquiz_itemparams', ['id' => $row->id])) {
                $DB->insert_record_raw('local_catquiz_itemparams', $row, false, false, true);
            }
        }
        unlink($keep);
    }
    purge_all_caches();
    echo json_encode(['restored' => true]) . "\n";
    exit(0);
}
if ($options['state']) {
    $cm = get_coursemodule_from_id('adaptivequiz', (int) $options['cmid'], 0, false, MUST_EXIST);
    $user = $DB->get_record('user', ['username' => $options['username']], '*', MUST_EXIST);
    $attempts = $DB->get_records('adaptivequiz_attempt', ['instance' => $cm->instance, 'userid' => $user->id], 'id DESC');
    $attempt = reset($attempts);
    $state = ['attempts' => count($attempts), 'cmid' => (int) $cm->id, 'userid' => (int) $user->id];
    if ($attempt) {
        $slots = $DB->get_records('question_attempts', ['questionusageid' => $attempt->uniqueid], 'slot', 'id, slot, questionid');
        $questions = array_map('intval', array_column($slots, 'questionid'));
        $cats = $DB->get_records('local_catquiz_attempts', ['attemptid' => $attempt->id]);
        $cat = reset($cats);
        $events = $cat && $DB->get_manager()->table_exists('logstore_standard_log')
            ? $DB->count_records('logstore_standard_log', ['eventname' => '\\local_catquiz\\event\\attempt_completed',
                'objectid' => $cat->id]) : null;
        $grades = grade_get_grades($cm->course, 'mod', 'adaptivequiz', $cm->instance, $user->id);
        $grade = null;
        if (!empty($grades->items[0]->grades[$user->id])) {
            $grade = $grades->items[0]->grades[$user->id]->grade;
        }
        $course = get_course($cm->course);
        $completion = (new completion_info($course))->get_data(
            get_fast_modinfo($course, $user->id)->get_cm($cm->id),
            false,
            $user->id
        );
        $state += [
            'attemptid' => (int) $attempt->id,
            'state' => $attempt->attemptstate,
            'stopcode' => $attempt->stopcode ?? null,
            'resultvalid' => isset($attempt->resultvalid) ? (int) $attempt->resultvalid : null,
            'resultstatus' => $attempt->resultstatus ?? null,
            'questionsattempted' => (int) $attempt->questionsattempted,
            'slots' => count($questions),
            'distinct' => count(array_unique($questions)),
            'catattempts' => count($cats),
            'catuserid' => $cat ? (int) $cat->userid : null,
            'finalised' => $cat ? !empty($cat->endtime) : false,
            'completionevents' => $events,
            'grade' => $grade === null ? null : (float) $grade,
            'completion' => (int) $completion->completionstate,
        ] + catpath_results($cat ?: null);
    }
    echo json_encode($state) . "\n";
    exit(0);
}
cli_error('Nothing to do: --state, --break-items or --restore-items.');

/**
 * The result rows of the global scale and of the primary scales of a CAT attempt, the standard error of the global scale
 * in the snapshot, and its reference: 1 / sqrt(sum of a^2 P (1 - P)) over the answered questions with a fraction, pilots
 * left out, with the active parameters of the attempt's context in the global scale and its subscales - at the ability
 * of the result row (engine #163 DoD3/CI, #174 DoD3).
 *
 * @param stdClass|null $cat local_catquiz_attempts
 * @return array
 */
function catpath_results(?stdClass $cat): array {
    global $DB;
    if (!$cat) {
        return ['root' => null, 'primaries' => []];
    }
    $rootid = (int) $cat->scaleid;
    $rows = $DB->get_records('local_catquiz_personparams', ['attemptid' => $cat->id], 'id');
    $row = fn(stdClass $r): array => [
        'scaleid' => (int) $r->catscaleid, 'ability' => $r->ability === null ? null : (float) $r->ability,
        'se' => $r->standarderror === null ? null : (float) $r->standarderror, 'n' => $r->n === null ? null : (int) $r->n,
        'isvalid' => (int) $r->isvalid, 'isprimary' => (int) $r->isprimary, 'source' => $r->resultsource,
    ];
    $root = null;
    $primaries = [];
    foreach ($rows as $r) {
        if ((int) $r->catscaleid === $rootid) {
            $root = $row($r);
        }
        if ((int) $r->isprimary === 1) {
            $primaries[] = $row($r);
        }
    }
    $snapshot = json_decode((string) $cat->json, true);
    $reference = null;
    $progress = \local_catquiz\teststrategy\progress::load_for_reading((int) $cat->id);
    if ($root !== null && $root['ability'] !== null && $progress) {
        $scales = [$rootid, ...\local_catquiz\catscale::get_subscale_ids($rootid)];
        [$insql, $params] = $DB->get_in_or_equal($scales, SQL_PARAMS_NAMED);
        $params['contextid'] = (int) $cat->contextid;
        $parameters = [];
        $models = [];
        foreach (
            $DB->get_records_sql("SELECT p.id, i.componentid, p.difficulty, p.discrimination, p.model
                                         FROM {local_catquiz_items} i
                                         JOIN {local_catquiz_itemparams} p ON p.id = i.activeparamid
                                        WHERE i.contextid = :contextid AND i.componentname = 'question'
                                          AND i.catscaleid $insql
                                     ORDER BY p.id", $params) as $p
        ) {
            $parameters[(int) $p->componentid] ??= [(float) $p->difficulty, (float) $p->discrimination];
            $models[$p->model] = true;
        }
        $played = $progress->get_playedquestions();
        $information = 0.0;
        foreach ($progress->get_user_responses() as $questionid => $response) {
            if (
                !empty($played[$questionid]->is_pilot) || !isset($parameters[$questionid])
                    || !is_numeric($response['fraction'] ?? null)
            ) {
                continue;
            }
            [$b, $a] = $parameters[$questionid];
            $prob = 1 / (1 + exp(-$a * ($root['ability'] - $b)));
            $information += $a ** 2 * $prob * (1 - $prob);
        }
        $reference = array_keys($models) === ['raschbirnbaum'] ? 1 / sqrt(max(10 ** -6, $information)) : null;
    }
    return [
        'root' => $root, 'primaries' => $primaries,
        'snapshotse' => isset($snapshot['se'][$rootid]) ? (float) $snapshot['se'][$rootid] : null,
        'sereference' => $reference,
    ];
}
