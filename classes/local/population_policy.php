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
 * The minimum population for a start value and a prior from other persons (issue #181).
 *
 * Without an ability of their own, a person starts at the mean ability of the persons of the test in the scale, with
 * their spread as prior - when there are at least this many; otherwise at 0 with spread 1. The setting
 * local_catquiz/population_minimum (Site administration > Plugins > Local plugins > CAT Quiz):
 * - unset (an upgrade from before 2026120100/2026120101): 50, as the code had it;
 * - 0: switched off - the start value and the prior never come from the population (mean 0, spread 1), and the
 *   population is not read; it does not mean "from zero persons on";
 * - a positive integer: the minimum; nothing else changes - the own earlier values, resume and carry-over, the regular
 *   reestimation, the protection against non-finite and too small samples;
 * - anything else (negative, not an integer): 50, and effective() says so ('default-invalid').
 * The effective policy is put into the context of a run (catquiz_handler, 'population_policy'), so that a run decides
 * by one reading of it; a reader of another plugin (the lab) takes it from effective().
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class population_policy {
    /** @var int The minimum without a setting, as before the setting. */
    public const DEFAULT_MINIMUM = 50;

    /**
     * @var string What the setting accepts: an integer of 0 to 999999 (re-audit 01.12.2026: a value beyond what an
     * integer holds is refused, not saturated). The form and parse() use the same rule.
     */
    public const PATTERN = '/^\d{1,6}$/';

    /**
     * The policy in force.
     *
     * @return array ['enabled' => bool, 'threshold' => int (0 when switched off), 'source' => config|default|default-invalid]
     */
    public static function effective(): array {
        return self::parse(get_config('local_catquiz', 'population_minimum'));
    }

    /**
     * The policy of a stored value.
     *
     * @param mixed $raw as get_config() gives it
     * @return array see effective()
     */
    public static function parse($raw): array {
        if ($raw === false || $raw === null || trim((string) $raw) === '') {
            return ['enabled' => true, 'threshold' => self::DEFAULT_MINIMUM, 'source' => 'default'];
        }
        $value = trim((string) $raw);
        if (!preg_match(self::PATTERN, $value)) {
            return ['enabled' => true, 'threshold' => self::DEFAULT_MINIMUM, 'source' => 'default-invalid'];
        }
        $threshold = (int) $value;
        return ['enabled' => $threshold > 0, 'threshold' => $threshold, 'source' => 'config'];
    }

    /**
     * The policy of a run: the one put into its context, else the one in force.
     *
     * @param array|null $context
     * @return array see effective()
     */
    public static function of_context(?array $context): array {
        $policy = $context['population_policy'] ?? null;
        return is_array($policy) && isset($policy['enabled'], $policy['threshold']) ? $policy : self::effective();
    }

    /**
     * The finite abilities of a population, in their order (issue #181 AK02, re-audit 01.12.2026): the one rule for
     * the first question selector and the estimation of the first ability. A value that is no number, infinite or
     * NaN does not count as a person of the population - before, the first question selector counted every row the
     * database gave and took them into its mean.
     *
     * @param iterable $personparams rows with ->ability
     * @return float[]
     */
    public static function finite_abilities(iterable $personparams): array {
        $abilities = [];
        foreach ($personparams as $pp) {
            if (isset($pp->ability) && is_numeric($pp->ability) && is_finite((float) $pp->ability)) {
                $abilities[] = (float) $pp->ability;
            }
        }
        return $abilities;
    }

    /**
     * Whether a population of this size gives the start value and the prior.
     *
     * @param array $policy see effective()
     * @param int $size persons with a finite ability
     * @return bool
     */
    public static function suffices(array $policy, int $size): bool {
        return $policy['enabled'] && $size >= $policy['threshold'];
    }
}
