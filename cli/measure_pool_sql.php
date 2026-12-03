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
 * Issue #180 AK5/DoD4 (measurement campaign D, re-audit 01.12.2026): the query of the runtime pool on its own - exactly
 * the SQL catscale::load_pool() runs - for a test site, never production.
 *
 * Per repetition: execution time, raw rows, rows after one row per question, bytes of the raw rows (serialised), and
 * the plan with run times (PostgreSQL: EXPLAIN (ANALYZE, BUFFERS); MariaDB/MySQL: ANALYZE FORMAT=JSON). The first
 * repetition is reported apart (first read after the start of the script; the cache of the database server is not
 * emptied - that is not possible from here). Plus the volume of the site the plan depends on. Output: JSON; the plans
 * as text files with --plans=DIR.
 *
 *   php local/catquiz/cli/measure_pool_sql.php --contextid=C --scaleid=R [--repeats=3] [--plans=DIR]
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_catquiz\catquiz;
use local_catquiz\catscale;

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/local/catquiz/lib.php');

[$options] = cli_get_params(
    ['help' => false, 'contextid' => 0, 'scaleid' => 0, 'repeats' => 3, 'plans' => ''],
    ['h' => 'help']
);
if ($options['help'] || !$options['contextid'] || !$options['scaleid']) {
    cli_writeln("Issue #180: the query of the runtime pool on its own.\n");
    cli_writeln('  --contextid=N --scaleid=N (root scale)  --repeats=N (default 3)  --plans=DIR');
    exit(0);
}
\core\session\manager::set_user(get_admin());
$contextid = (int) $options['contextid'];
$scaleid = (int) $options['scaleid'];
$scaleids = array_merge([$scaleid], catscale::get_subscale_ids($scaleid));
// As catscale::load_pool(): without a person, hidden and draft questions and deactivated items left out.
[$select, $from, $where, , $params] = catquiz::return_sql_for_catscalequestions(
    $scaleids,
    $contextid,
    [],
    0,
    null,
    null,
    true,
    true
);
$sql = "SELECT $select FROM $from WHERE $where";

$family = $DB->get_dbfamily();
$runs = [];
for ($i = 0; $i < (int) $options['repeats']; $i++) {
    $t0 = hrtime(true);
    $rows = [];
    $bytes = 0;
    $rs = $DB->get_recordset_sql($sql, $params);
    foreach ($rs as $row) {
        $rows[] = $row;
        $bytes += strlen(serialize($row));
    }
    $rs->close();
    $executems = round((hrtime(true) - $t0) / 1e6, 1);
    $perquestion = count(array_unique(array_map(fn($r) => (int) $r->id, $rows)));
    [$plansql, $planparams] = $DB->fix_sql_params($sql, $params);
    $explain = $family === 'postgres' ? 'EXPLAIN (ANALYZE, BUFFERS) ' : 'ANALYZE FORMAT=JSON ';
    $plan = '';
    $t1 = hrtime(true);
    // No recordset: on PostgreSQL it runs in a cursor, and a cursor cannot hold an EXPLAIN.
    foreach ($DB->get_fieldset_sql($explain . $plansql, $planparams) as $line) {
        $plan .= $line . "\n";
    }
    $planms = round((hrtime(true) - $t1) / 1e6, 1);
    if ($options['plans']) {
        file_put_contents(rtrim($options['plans'], '/') . "/plan-$family-$contextid-$scaleid-$i.txt", $plan);
    }
    $total = null;
    if (preg_match('~Execution Time: ([\d.]+) ms~', $plan, $m)) {
        $total = (float) $m[1];
    } else if (preg_match('~"r_total_time_ms":\s*([\d.]+)~', $plan, $m)) {
        $total = (float) $m[1];
    }
    $runs[] = ['repeat' => $i, 'first' => $i === 0, 'execute_ms' => $executems, 'rawrows' => count($rows),
        'questions' => $perquestion, 'rawbytes' => $bytes, 'plan_execution_ms' => $total, 'explain_ms' => $planms];
}
echo json_encode([
    'moodle' => $CFG->release, 'db' => $family, 'dbversion' => $DB->get_server_info()['version'] ?? null,
    'contextid' => $contextid, 'scaleid' => $scaleid, 'scales' => count($scaleids),
    'volume' => [
        'items' => $DB->count_records('local_catquiz_items', ['contextid' => $contextid]),
        'questions' => $DB->count_records('question'),
        'question_attempts' => $DB->count_records('question_attempts'),
        'question_attempt_steps' => $DB->count_records('question_attempt_steps'),
        'catquiz_attempts' => $DB->count_records('local_catquiz_attempts'),
        'users' => $DB->count_records('user'),
    ],
    'runs' => $runs,
], JSON_PRETTY_PRINT) . "\n";
