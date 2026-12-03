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
 * Issue #179 (re-audit 01.12.2026): readers of the runtime pool while the caches are cleared or the pool changes - the
 * real path of the store, in separate processes, for a development or staging site.
 *
 * Start several processes at once with the same --start and --seconds, one role each:
 *   - reader:  reads the pool of a context and root scale (catscale::get_testitems()) again and again and compares the
 *              questions with those it read first; counts reads, warnings of PHP (by message), exceptions, wrong pools.
 *   - purger:  clears the caches of an event of the plugin (cache_helper::purge_by_event(), the path of the core),
 *              by default changesinitemparams - it clears the revisions of the pools (runtimepoolrevision).
 *   - changer: gives the pool a new revision the way the plugin does (pool_revision::params_changed()), no purge;
 *   - definitionpurger: clears the definitions of the pools and their revisions whole, as "Purge all caches" of an
 *     administrator does (cache_helper::purge_by_definition(); re-audit 02.12.2026: asyncpurge of the file store).
 * Nothing in the database is changed; the pools are built anew while it runs. Warnings are counted and passed on to
 * PHP as they are, not suppressed. Output: one JSON line.
 *
 *   php local/catquiz/cli/measure_cache_purge_race.php --role=reader --contextid=C --scaleid=R --start=T --seconds=20
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_catquiz\catscale;
use local_catquiz\local\pool_revision;

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/local/catquiz/lib.php');

[$options] = cli_get_params([
    'help' => false, 'role' => 'reader', 'contextid' => 0, 'scaleid' => 0, 'start' => 0, 'seconds' => 20,
    'event' => 'changesinitemparams', 'pause' => 2000, 'grace' => null, 'budget' => null,
], ['h' => 'help']);
if ($options['help'] || !in_array($options['role'], ['reader', 'purger', 'changer', 'definitionpurger'], true)) {
    cli_writeln("Issue #179: readers of the runtime pool while caches are cleared.\n");
    cli_writeln('  --role=reader|purger|changer|definitionpurger  --contextid=N --scaleid=N (root scale)');
    cli_writeln('  --start=UNIXTIME  common start  --seconds=N  duration (default 20)');
    cli_writeln('  --event=NAME      event of the purger (default changesinitemparams)  --pause=MICROSECONDS (default 2000)');
    cli_writeln('  --grace=SECONDS --budget=N  retention of replaced pools for this run (catscale::$revisiongrace,');
    cli_writeln('                    $maxoldrevisions); 0/0 drops every replaced pool at the next change - a stress of the');
    cli_writeln('                    drop under readers (#179, re-audit 02.12.2026). Give the same to every process.');
    exit(0);
}

/**
 * The store of a cache of the plugin, and for the file store whether it purges asynchronously.
 *
 * @param string $area
 * @return string
 */
function measure_store(string $area): string {
    $cache = cache::make('local_catquiz', $area);
    $store = (new \ReflectionMethod($cache, 'get_store'))->invoke($cache);
    if (!$store instanceof \cachestore_file) {
        return get_class($store);
    }
    return 'cachestore_file, asyncpurge=' . (int) (new \ReflectionProperty($store, 'asyncpurge'))->getValue($store);
}

\core\session\manager::set_user(get_admin());
$contextid = (int) $options['contextid'];
$scaleid = (int) $options['scaleid'];
$warnings = [];
$suppressed = [];
set_error_handler(function (int $errno, string $message) use (&$warnings, &$suppressed): bool {
    $kind = preg_replace('~/[^ ):]+~', '<path>', $message);
    // A message silenced with @ by the core (error_reporting() without it) is counted apart: nobody sees it.
    if (error_reporting() & $errno) {
        $warnings[$kind] = ($warnings[$kind] ?? 0) + 1;
    } else {
        $suppressed[$kind] = ($suppressed[$kind] ?? 0) + 1;
    }
    // Counted and passed on: PHP handles it as always.
    return false;
}, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);

if ($options['grace'] !== null) {
    catscale::$revisiongrace = (int) $options['grace'];
}
if ($options['budget'] !== null) {
    catscale::$maxoldrevisions = (int) $options['budget'];
}
$scale = new catscale($scaleid);
$reference = null;
if ($options['role'] === 'reader') {
    $reference = array_map('intval', array_keys($scale->get_testitems($contextid, true)));
    sort($reference);
}
$start = (float) ($options['start'] ?: microtime(true));
while (microtime(true) < $start) {
    usleep(1000);
}
$end = $start + (float) $options['seconds'];
$count = ['operations' => 0, 'exceptions' => 0, 'wrongpools' => 0, 'emptypools' => 0];
$exceptions = [];
while (microtime(true) < $end) {
    try {
        switch ($options['role']) {
            case 'reader':
                $ids = array_map('intval', array_keys($scale->get_testitems($contextid, true)));
                sort($ids);
                if (!$ids) {
                    $count['emptypools']++;
                } else if ($ids !== $reference) {
                    $count['wrongpools']++;
                }
                break;
            case 'purger':
                cache_helper::purge_by_event($options['event']);
                usleep((int) $options['pause']);
                break;
            case 'changer':
                pool_revision::params_changed($contextid, [$scaleid]);
                usleep((int) $options['pause']);
                break;
            case 'definitionpurger':
                cache_helper::purge_by_definition('local_catquiz', 'runtimepool');
                cache_helper::purge_by_definition('local_catquiz', 'runtimepoolrevision');
                usleep((int) $options['pause']);
                break;
        }
        $count['operations']++;
    } catch (\Throwable $e) {
        $count['exceptions']++;
        $kind = get_class($e) . ': ' . preg_replace('~/[^ ):]+~', '<path>', $e->getMessage());
        $exceptions[$kind] = ($exceptions[$kind] ?? 0) + 1;
    }
}
restore_error_handler();
echo json_encode([
    'role' => $options['role'], 'pid' => getmypid(), 'moodle' => $CFG->release, 'contextid' => $contextid,
    'scaleid' => $scaleid, 'event' => $options['role'] === 'purger' ? $options['event'] : null,
    'stores' => ['runtimepool' => measure_store('runtimepool'), 'runtimepoolrevision' => measure_store('runtimepoolrevision')],
    'grace' => catscale::$revisiongrace, 'budget' => catscale::$maxoldrevisions,
    'revisionstats' => property_exists(catscale::class, 'revisionstats') ? catscale::$revisionstats : null,
    'seconds' => (float) $options['seconds'], 'poolsize' => $reference === null ? null : count($reference),
] + $count + ['warnings' => $warnings, 'silenced' => $suppressed, 'exceptionkinds' => $exceptions]) . "\n";
