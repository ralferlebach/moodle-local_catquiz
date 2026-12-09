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
 * Class remove_uncalculated.
 *
 * @package local_catquiz
 * @copyright 2024 Wunderbyte GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquiz\teststrategy\preselect_task;

use local_catquiz\local\result;
use local_catquiz\teststrategy\preselect_task;

/**
 * Removes questions for which no item parameters were calculated yet
 *
 * @package local_catquiz
 * @copyright 2024 Wunderbyte GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class remove_uncalculated extends preselect_task {
    /** @var int At most this many dropped items are named in the diagnosis (issue #64); the others are counted. */
    public const MAXNAMED = 10;

    /**
     * Run preselect task.
     *
     * @param array $context
     *
     * @return result
     *
     */
    public function run(array &$context): result {
        $dropped = array_filter($context['questions'], fn($item) => is_null($item->model));
        if ($dropped) {
            $context['questions'] = array_diff_key($context['questions'], $dropped);
            // Issue #64 (D64b): which items went and why - the rule is the one above (no model), nothing new. Ids and
            // the missing property only, at most MAXNAMED of them; the rest is counted.
            $named = [];
            foreach (array_slice($dropped, 0, self::MAXNAMED, true) as $key => $item) {
                $named[] = [
                    'id' => (int) ($item->id ?? $key),
                    'catscaleid' => isset($item->catscaleid) ? (int) $item->catscaleid : null,
                    'missing' => 'model',
                ];
            }
            $context['discarded']['remove_uncalculated'] = ['count' => count($dropped), 'items' => $named];
        }
        // After removing questions, check if we still  have some.
        $noremainingquestions = new noremainingquestions();
        return $noremainingquestions->run(
            $context,
            fn ($context) => result::ok($context)
        );
    }
}
