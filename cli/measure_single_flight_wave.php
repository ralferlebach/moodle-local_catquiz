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
 * Issue #180 (measurement campaign B, re-audit 01.12.2026): one process of a wave of readers of the same pool - for a
 * development or staging site, never production.
 *
 * Start N processes with the same --start: each waits for the common start, reads the pool of a context and root
 * scale once (catscale::get_testitems()) and prints one JSON line: time to the pool, what the single flight did
 * (catscale::$poolstats: miss reason, lock wait, recheck, loads, publication, outcome, query rows), memory, peak,
 * queries. A cold wave: before it, --prepare=cold removes the pool of the scope from the store (only that key - no
 * purge). A wave after the lifetime: nothing is prepared; the driver waits past the TTL of the store (600 s).
 *
 *   php local/catquiz/cli/measure_single_flight_wave.php --contextid=C --scaleid=R --start=T
 *   php local/catquiz/cli/measure_single_flight_wave.php --contextid=C --scaleid=R --prepare=cold
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_catquiz\catscale;

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/local/catquiz/lib.php');

[$options] = cli_get_params(['help' => false, 'contextid' => 0, 'scaleid' => 0, 'start' => 0, 'prepare' => ''], ['h' => 'help']);
if ($options['help'] || !$options['contextid'] || !$options['scaleid']) {
    cli_writeln("Issue #180: one reader of a wave on the same pool.\n");
    cli_writeln('  --contextid=N --scaleid=N (root scale)  --start=UNIXTIME (common start)  --prepare=cold');
    exit(0);
}
\core\session\manager::set_user(get_admin());
$contextid = (int) $options['contextid'];
$scaleid = (int) $options['scaleid'];

if ($options['prepare'] === 'cold') {
    $key = catscale::pool_key($contextid, true, $scaleid, []);
    $deleted = \cache::make('local_catquiz', 'runtimepool')->delete($key);
    echo json_encode(['prepare' => 'cold', 'key' => substr(sha1($key), 0, 12), 'deleted' => $deleted]) . "\n";
    exit(0);
}

$start = (float) ($options['start'] ?: microtime(true));
while (microtime(true) < $start) {
    usleep(500);
}
$late = round((microtime(true) - $start) * 1000, 1);
$queries = $DB->perf_get_queries();
$t0 = hrtime(true);
$error = null;
$size = null;
try {
    $size = count((new catscale($scaleid))->get_testitems($contextid, true));
} catch (\Throwable $e) {
    $error = get_class($e) . ': ' . $e->getMessage();
}
$ms = round((hrtime(true) - $t0) / 1e6, 1);
$rss = null;
if (is_readable('/proc/self/status') && preg_match('~VmRSS:\s+(\d+) kB~', file_get_contents('/proc/self/status'), $m)) {
    $rss = (int) $m[1];
}
echo json_encode([
    'pid' => getmypid(), 'moodle' => $CFG->release, 'dbtype' => $CFG->dbtype, 'late_ms' => $late, 'ms' => $ms,
    'poolsize' => $size, 'error' => $error, 'queries' => $DB->perf_get_queries() - $queries,
    // An engine before single-flight (#180) has no statistics of the load: null (A/B of the re-audit 02.12.2026).
    'stats' => property_exists(catscale::class, 'poolstats') ? catscale::$poolstats : null,
    'memory_kb' => (int) (memory_get_usage() / 1024),
    'peak_kb' => (int) (memory_get_peak_usage() / 1024), 'rss_kb' => $rss,
]) . "\n";
