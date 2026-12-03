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

namespace local_catquiz\task;

use core\task\adhoc_task;
use local_catquiz\local\pool_revision;

/**
 * Writes the revisions of a change again under their lock, when the change may not have stuck (issue #180, re-audit
 * 02.12.2026): the lock was not had twice, or the store did not take the tokens. New tokens each time - a pool load
 * too many at most. Not had or not taken again: the task fails and Moodle runs it again later.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pool_revision_rebump extends adhoc_task {
    /** @var int Seconds the task waits for the lock of the tokens. */
    public const LOCK_TIMEOUT = 60;

    /**
     * Writes the tokens again.
     *
     * @throws \moodle_exception locktimeout when the lock is not had or the store does not take them
     */
    public function execute() {
        $keys = array_map('strval', (array) ($this->get_custom_data()->keys ?? []));
        if (!pool_revision::bump_again($keys, self::LOCK_TIMEOUT)) {
            $debug = 'pool revisions: ' . implode(',', $keys);
            throw new \moodle_exception('locktimeout', 'local_catquiz', '', null, $debug);
        }
    }
}
