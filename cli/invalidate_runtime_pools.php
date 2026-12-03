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
 * Invalidates runtime pools selectively, for a deployment (issues #157, #179, #180).
 *
 * Sets new revisions (local_catquiz\local\pool_revision) for the pools named: the next request builds them once
 * (single-flight). Nothing else is purged - no session, no progress, no feedback, no other context; unlike a purge of
 * all caches or of the events, an open attempt keeps its state. Writes no table.
 *
 * Usage:
 *   php local/catquiz/cli/invalidate_runtime_pools.php --contextid=1605            the pools of a CAT context
 *   php local/catquiz/cli/invalidate_runtime_pools.php --contextid=1605 --scaleid=22  of a root scale in it
 *   php local/catquiz/cli/invalidate_runtime_pools.php --scaleid=22                of a root scale in every context
 *   php local/catquiz/cli/invalidate_runtime_pools.php --all                       every pool
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognised] = cli_get_params(['contextid' => 0, 'scaleid' => 0, 'all' => false, 'help' => false], ['h' => 'help']);
$named = !empty($options['contextid']) || !empty($options['scaleid']) || !empty($options['all']);
$mixed = !empty($options['all']) && (!empty($options['contextid']) || !empty($options['scaleid']));
if ($options['help'] || $unrecognised || !$named || $mixed) {
    cli_writeln('Invalidates runtime pools by new revisions - no session, progress or other cache is purged.');
    cli_writeln('  --contextid=ID            the pools of a CAT context');
    cli_writeln('  --contextid=ID --scaleid=ID  the pools of the root scale of the scale in that context');
    cli_writeln('  --scaleid=ID              the pools of the root scale of the scale, in every context');
    cli_writeln('  --all                     every pool');
    exit($options['help'] ? 0 : 1);
}
$done = \local_catquiz\local\pool_revision::invalidate_for_deployment(
    (int) $options['contextid'],
    (int) $options['scaleid'],
    !empty($options['all'])
);
cli_writeln("New revision: $done. The next request builds the pool once.");
exit(0);
