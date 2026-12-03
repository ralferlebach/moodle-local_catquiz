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

namespace local_catquiz\local;

/**
 * The time penalty of a question played before (issue #182).
 *
 * A question a person answered in an earlier attempt is asked again with a smaller weight, by the time since then
 * (lasttimeplayedpenalty). The setting local_catquiz/time_penalty_threshold, in days:
 * - unset: 10, the default of the setting;
 * - 0: switched off - the factor is exactly 1.0 for every question, and the history of the person is not read for it;
 * - a positive integer: the range, as before;
 * - anything else: 10, and effective() says so ('default-invalid'). A 0 is never turned into the default.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class time_penalty_policy {
    /** @var int Days without a setting. */
    public const DEFAULT_DAYS = 10;

    /**
     * @var string What the setting accepts: 0 to 99999 days (re-audit 01.12.2026) - in seconds at most 8.64e9, far
     * within an integer of PHP; a longer value is refused, not saturated. The form and parse() use the same rule.
     */
    public const PATTERN = '/^\d{1,5}$/';

    /**
     * The policy in force.
     *
     * @return array ['enabled' => bool, 'days' => int, 'seconds' => int, 'source' => config|default|default-invalid]
     */
    public static function effective(): array {
        return self::parse(get_config('local_catquiz', 'time_penalty_threshold'));
    }

    /**
     * The policy of a stored value.
     *
     * @param mixed $raw as get_config() gives it
     * @return array see effective()
     */
    public static function parse($raw): array {
        $source = 'config';
        $value = $raw === false || $raw === null ? '' : trim((string) $raw);
        if ($value === '') {
            [$days, $source] = [self::DEFAULT_DAYS, 'default'];
        } else if (!preg_match(self::PATTERN, $value)) {
            [$days, $source] = [self::DEFAULT_DAYS, 'default-invalid'];
        } else {
            $days = (int) $value;
        }
        return ['enabled' => $days > 0, 'days' => $days, 'seconds' => $days * DAYSECS, 'source' => $source];
    }
}
