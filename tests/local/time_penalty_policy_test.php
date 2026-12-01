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

use advanced_testcase;
use local_catquiz\teststrategy\preselect_task\lasttimeplayedpenalty;

/**
 * The time penalty can be switched off (issue #182).
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(time_penalty_policy::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(lasttimeplayedpenalty::class)]
final class time_penalty_policy_test extends advanced_testcase {
    /**
     * Stored values and their policy.
     *
     * @return array
     */
    public static function values(): array {
        return [
            'unset' => [false, true, 10, 'default'],
            '0: off' => ['0', false, 0, 'config'],
            '1' => ['1', true, 1, 'config'],
            '10' => ['10', true, 10, 'config'],
            '30' => ['30', true, 30, 'config'],
            'negative' => ['-2', true, 10, 'default-invalid'],
            'not a number' => ['x', true, 10, 'default-invalid'],
        ];
    }

    /**
     * #182 AK01: 0 is off and stays 0 - never the default; unset is 10 days. RED before: unset gave 0 seconds and a
     * division by zero.
     *
     * @param mixed $raw
     * @param bool $enabled
     * @param int $days
     * @param string $source
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('values')]
    public function test_the_policy_of_a_stored_value($raw, bool $enabled, int $days, string $source): void {
        $this->assertSame(
            ['enabled' => $enabled, 'days' => $days, 'seconds' => $days * DAYSECS, 'source' => $source],
            time_penalty_policy::parse($raw)
        );
    }

    /**
     * #182 AK02: switched off, every question has exactly the factor 1.0 - also one without any history of the person
     * (the property is not even read); positive ranges are as before. RED before: a division by zero.
     */
    public function test_off_gives_exactly_one_without_reading_the_history(): void {
        $task = new lasttimeplayedpenalty();
        $context = ['penalty_threshold' => 0, 'questions' => [
            1 => (object) ['id' => 1],
            2 => (object) ['id' => 2, 'userlastattempttime' => time()],
        ]];
        $this->assertTrue($task->run($context)->isOk());
        $this->assertSame(1.0, $context['questions'][1]->lasttimeplayedpenaltyfactor);
        $this->assertSame(1.0, $context['questions'][2]->lasttimeplayedpenaltyfactor);
        $this->assertSame(1.0, $task->get_penalty_factor((object) ['userlastattempttime' => time()], time(), 0));

        $now = time();
        $context = ['penalty_threshold' => 10 * DAYSECS, 'questions' => [
            1 => (object) ['id' => 1, 'userlastattempttime' => $now - 10 * DAYSECS],
        ]];
        $task->run($context);
        $this->assertEqualsWithDelta(0.5, $context['questions'][1]->lasttimeplayedpenaltyfactor, 0.01, 'Positive: as before.');
    }

    /**
     * #182 AK03: the setting saves and reloads 0 (before: refused) and positive values; it refuses the rest.
     */
    public function test_the_setting_saves_and_reloads_zero(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        foreach (['0', '1', '10'] as $value) {
            admin_write_settings((object) ['s_local_catquiz_time_penalty_threshold' => $value]);
            $this->assertSame($value, get_config('local_catquiz', 'time_penalty_threshold'));
            $this->assertSame((int) $value, time_penalty_policy::effective()['days']);
        }
        admin_write_settings((object) ['s_local_catquiz_time_penalty_threshold' => '-1']);
        $this->assertSame('10', get_config('local_catquiz', 'time_penalty_threshold'), '-1 is refused');
    }
}
