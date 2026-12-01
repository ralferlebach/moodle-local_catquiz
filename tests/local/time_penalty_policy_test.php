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
            'beyond the range' => ['100000', true, 10, 'default-invalid'],
            'largest' => ['99999', true, 99999, 'config'],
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
        foreach (['-1', '100000', '99999999999999999999'] as $value) {
            admin_write_settings((object) ['s_local_catquiz_time_penalty_threshold' => $value]);
            $this->assertSame('10', get_config('local_catquiz', 'time_penalty_threshold'), "$value is refused");
        }
    }

    /**
     * #182 DoD01 (re-audit 01.12.2026): positive ranges give exactly the factor of the formula before - 1, 10 and 30 days,
     * at fixed distances in time (just played, half the range, the range, twice, ten times, never played).
     */
    public function test_positive_ranges_give_the_factor_of_the_formula_before(): void {
        $task = new lasttimeplayedpenalty();
        $now = 1764547200;
        foreach ([1, 10, 30] as $days) {
            $range = (float) ($days * DAYSECS);
            foreach ([0.0, 0.5, 1.0, 2.0, 10.0, null] as $ago) {
                $lastplayed = $ago === null ? 0 : (int) ($now - $ago * $range);
                // The formula before issue #182, as it was written.
                $before = 1 / (1 + exp(lasttimeplayedpenalty::EXP_FACTOR / $range * (($lastplayed - $now) + $range)));
                $this->assertSame(
                    $before,
                    $task->get_penalty_factor((object) ['userlastattempttime' => $lastplayed], $now, $range),
                    "$days days, " . ($ago === null ? 'never played' : "$ago ranges ago")
                );
            }
        }
    }

    /**
     * #182 AK03 (re-audit 01.12.2026): a factor left on a question object from an earlier run is never used - every run
     * writes the factor of every question anew, by the policy of the run: off gives 1.0, on gives the formula.
     */
    public function test_a_factor_of_an_earlier_run_is_written_anew(): void {
        $task = new lasttimeplayedpenalty();
        $now = time();
        $question = (object) ['id' => 1, 'userlastattempttime' => $now, 'lasttimeplayedpenaltyfactor' => 0.3];
        $context = ['penalty_threshold' => 0, 'questions' => [1 => $question]];
        $task->run($context);
        $this->assertSame(1.0, $question->lasttimeplayedpenaltyfactor, 'Off: 1.0, not the factor of before.');
        $context = ['penalty_threshold' => 10 * DAYSECS, 'questions' => [1 => $question]];
        $task->run($context);
        $this->assertSame($task->get_penalty_factor($question, $now, 10 * DAYSECS), $question->lasttimeplayedpenaltyfactor);
        $this->assertLessThan(0.01, $question->lasttimeplayedpenaltyfactor, 'On again: the formula, not 1.0.');
    }

    /**
     * #182 AK03 (re-audit 01.12.2026): the two other scores that use the factor - FASTEST (strategyfastestscore) and the
     * pilot selection (strategybalancedscore) - take it once, as before: a quarter of the factor, a quarter of the
     * score. CLASSIC has no score with the factor.
     */
    public function test_fastest_and_the_pilot_score_take_the_factor_once(): void {
        $scores = function (float $factor): array {
            $questions = [];
            foreach ([1 => 0.4, 2 => 0.9] as $id => $information) {
                $questions[$id] = (object) [
                    'id' => $id, 'fisherinformation' => [5 => $information], 'numberofgeneralattempts' => $id,
                    'lasttimeplayedpenaltyfactor' => $factor,
                ];
            }
            $fastest = ['catscaleid' => 5, 'questions' => array_map(fn($q) => clone $q, $questions)];
            (new \local_catquiz\teststrategy\preselect_task\strategyfastestscore())->run($fastest);
            $balanced = ['generalnumberofattempts_max' => 4, 'questions' => array_map(fn($q) => clone $q, $questions)];
            (new \local_catquiz\teststrategy\preselect_task\strategybalancedscore())->run($balanced);
            return [
                array_map(fn($q) => $q->score, $fastest['questions']),
                array_map(fn($q) => $q->score, $balanced['questions']),
            ];
        };
        [$fastest1, $balanced1] = $scores(1.0);
        [$fastest4, $balanced4] = $scores(0.25);
        foreach ([1, 2] as $id) {
            $this->assertEqualsWithDelta($fastest1[$id] * 0.25, $fastest4[$id], 1e-15, "FASTEST, question $id");
            $this->assertEqualsWithDelta($balanced1[$id] * 0.25, $balanced4[$id], 1e-15, "pilot score, question $id");
        }
    }
}
