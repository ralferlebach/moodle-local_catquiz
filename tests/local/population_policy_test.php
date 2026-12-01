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
use local_catquiz\teststrategy\preselect_task\firstquestionselector;
use local_catquiz\teststrategy\preselect_task\updatepersonability_testing;

/**
 * The minimum population for start value and prior as a setting (issue #181).
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(population_policy::class)]
#[\PHPUnit\Framework\Attributes\CoversMethod(firstquestionselector::class, 'get_mean_ability')]
final class population_policy_test extends advanced_testcase {
    /**
     * Stored values and their policy.
     *
     * @return array
     */
    public static function values(): array {
        return [
            'unset' => [false, true, 50, 'default'],
            'empty' => ['', true, 50, 'default'],
            '0: off' => ['0', false, 0, 'config'],
            '1' => ['1', true, 1, 'config'],
            '25' => ['25', true, 25, 'config'],
            '50' => ['50', true, 50, 'config'],
            '400' => ['400', true, 400, 'config'],
            'blanks' => [' 7 ', true, 7, 'config'],
            'negative' => ['-1', true, 50, 'default-invalid'],
            'not a number' => ['abc', true, 50, 'default-invalid'],
            'fraction' => ['1.5', true, 50, 'default-invalid'],
            'beyond the range' => ['1234567', true, 50, 'default-invalid'],
            'beyond an integer' => ['99999999999999999999', true, 50, 'default-invalid'],
            'largest' => ['999999', true, 999999, 'config'],
        ];
    }

    /**
     * #181 AK01: unset is 50, 0 is off, a positive integer is the minimum, anything else is 50 and says so.
     *
     * @param mixed $raw
     * @param bool $enabled
     * @param int $threshold
     * @param string $source
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('values')]
    public function test_the_policy_of_a_stored_value($raw, bool $enabled, int $threshold, string $source): void {
        $this->assertSame(
            ['enabled' => $enabled, 'threshold' => $threshold, 'source' => $source],
            population_policy::parse($raw)
        );
    }

    /**
     * #181 AK02: n-1, n, n+1 around each minimum; 0 never suffices.
     */
    public function test_a_population_suffices_from_the_minimum_on(): void {
        foreach ([1, 25, 49, 50, 51, 400] as $n) {
            $policy = population_policy::parse((string) $n);
            $this->assertFalse(population_policy::suffices($policy, $n - 1), "$n - 1");
            $this->assertTrue(population_policy::suffices($policy, $n), "$n");
            $this->assertTrue(population_policy::suffices($policy, $n + 1), "$n + 1");
        }
        $off = population_policy::parse('0');
        foreach ([0, 1, 50, 10000] as $size) {
            $this->assertFalse(population_policy::suffices($off, $size), "off, $size persons");
        }
    }

    /**
     * Abilities of a population.
     *
     * @param int $n
     * @param float $mean
     * @return array
     */
    private static function population(int $n, float $mean = -1.0): array {
        $abilities = [];
        for ($i = 0; $i < $n; $i++) {
            $abilities[] = (object) ['ability' => $mean + (($i % 2) ? 0.5 : -0.5)];
        }
        if ($n % 2) {
            $abilities[$n - 1]->ability = $mean;
        }
        return $abilities;
    }

    /**
     * The start value of a person without an ability of their own, by the policy of the run.
     *
     * @return array
     */
    public static function start_values(): array {
        return [
            'default 50, 49 persons' => [false, 49, 0.0],
            'default 50, 50 persons' => [false, 50, -1.0],
            'default 50, 51 persons' => [false, 51, -1.0],
            '25, 24 persons' => ['25', 24, 0.0],
            '25, 25 persons' => ['25', 25, -1.0],
            '1, 1 person' => ['1', 1, -1.0],
            '400, 399 persons' => ['400', 399, 0.0],
            '400, 400 persons' => ['400', 400, -1.0],
            'off, 400 persons' => ['0', 400, 0.0],
            'invalid, 50 persons' => ['-3', 50, -1.0],
        ];
    }

    /**
     * #181 AK02/DoD01: the start value (and so the prior) of the estimation follows the policy of the run; 50 by default
     * as before. RED before: the minimum was 50 whatever the setting.
     *
     * @param mixed $setting
     * @param int $persons
     * @param float $start
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('start_values')]
    public function test_the_start_value_follows_the_policy($setting, int $persons, float $start): void {
        $this->resetAfterTest();
        if ($setting !== false) {
            set_config('population_minimum', $setting, 'local_catquiz');
        }
        $task = (new updatepersonability_testing())->set_context([
            'fake_ability_was_calculated' => false,
            'catscaleid' => 1,
            'fake_existing_abilities' => self::population($persons),
            'person_ability' => [1 => null],
            'population_policy' => population_policy::effective(),
        ]);
        $this->assertEqualsWithDelta($start, $task->get_initial_ability(), 1e-12);
    }

    /**
     * #181 AK02: switched off, the spread is 1 and the population is not read at all; with a minimum of 25 and 25
     * persons the spread is theirs. Non-finite abilities do not count (issue #116 stays).
     */
    public function test_off_reads_no_population_and_the_spread_is_one(): void {
        $this->resetAfterTest();
        $reads = 0;
        $task = new class ($reads) extends updatepersonability_testing {
            /** @var int */
            private $reads;

            /**
             * Counts the reads.
             *
             * @param int $reads
             */
            public function __construct(int &$reads) {
                $this->reads = &$reads;
            }

            /**
             * The population, counted.
             *
             * @return array
             */
            protected function get_existing_personparams(): array {
                $this->reads++;
                return parent::get_existing_personparams();
            }
        };
        $sd = new \ReflectionMethod($task, 'calculate_sd_from_past_attempts');
        $task->set_context([
            'catscaleid' => 1,
            'fake_ability_was_calculated' => false,
            'fake_existing_abilities' => self::population(400),
            'population_policy' => population_policy::parse('0'),
        ]);
        $this->assertSame(1.0, $sd->invoke($task));
        $this->assertSame(0.0, $task->get_initial_ability());
        $this->assertSame(0, $reads, 'Off: the population is not read.');

        // A run reads its population once (issue #167): a new task per run.
        $class = get_class($task);
        $task = new $class($reads);
        $task->set_context([
            'catscaleid' => 1,
            'fake_ability_was_calculated' => false,
            'fake_existing_abilities' => self::population(25),
            'population_policy' => population_policy::parse('25'),
        ]);
        $this->assertEqualsWithDelta(0.4898979485566356, $sd->invoke($task), 1e-12);

        $withinf = self::population(25);
        $withinf[] = (object) ['ability' => INF];
        $withinf[] = (object) ['ability' => NAN];
        $withinf[0]->ability = NAN;
        $task = new $class($reads);
        $task->set_context([
            'catscaleid' => 1,
            'fake_ability_was_calculated' => false,
            'fake_existing_abilities' => $withinf,
            'population_policy' => population_policy::parse('25'),
        ]);
        $this->assertSame(1.0, $sd->invoke($task), '24 finite abilities: below 25.');
    }

    /**
     * #181 AK02: the first question selector, switched off, asks the database nothing for the population.
     */
    public function test_the_first_question_selector_reads_no_population_when_off(): void {
        global $DB;
        $this->resetAfterTest();
        $selector = new firstquestionselector();
        $context = new \ReflectionProperty($selector, 'context');
        $context->setValue($selector, ['contextid' => 1, 'catscaleid' => 1, 'population_policy' => population_policy::parse('0')]);
        $mean = new \ReflectionMethod($selector, 'get_mean_ability');
        $reads = $DB->perf_get_reads();
        $this->assertNull($mean->invoke($selector));
        $this->assertSame(0, $DB->perf_get_reads() - $reads);
    }

    /**
     * #181 AK03: the setting saves and reloads 0, 1, 50, 400 and refuses what is no integer of 0 or more.
     */
    public function test_the_setting_saves_and_reloads(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        foreach (['0', '1', '50', '400'] as $value) {
            admin_write_settings((object) ['s_local_catquiz_population_minimum' => $value]);
            $this->assertSame($value, get_config('local_catquiz', 'population_minimum'));
            $this->assertSame((int) $value, population_policy::effective()['threshold']);
        }
        foreach (['-1', 'abc', '2.5', '1234567', '99999999999999999999'] as $value) {
            admin_write_settings((object) ['s_local_catquiz_population_minimum' => $value]);
            $this->assertSame('400', get_config('local_catquiz', 'population_minimum'), "$value is refused");
        }
    }

    /**
     * A first question selector on a population of the test, as the database gives it: n persons with the ability
     * -1 +/- 0.5, in context 7, scale 3.
     *
     * @param int $n
     * @param array $policy
     * @return firstquestionselector
     */
    private function selector_on_db(int $n, array $policy): firstquestionselector {
        global $DB;
        $rows = [];
        foreach (self::population($n) as $i => $ability) {
            $user = $this->getDataGenerator()->create_user();
            $rows[] = (object) [
                'userid' => $user->id, 'catscaleid' => 3, 'contextid' => 7, 'ability' => $ability->ability,
                'standarderror' => 0.3, 'isvalid' => 1, 'timecreated' => 1000 + $i, 'timemodified' => 1000 + $i,
            ];
        }
        $DB->insert_records('local_catquiz_personparams', $rows);
        $selector = new firstquestionselector();
        (new \ReflectionProperty($selector, 'context'))->setValue(
            $selector,
            ['contextid' => 7, 'catscaleid' => 3, 'population_policy' => $policy]
        );
        return $selector;
    }

    /**
     * Populations and minimums for the first question selector on the database.
     *
     * @return array
     */
    public static function populations(): array {
        return [
            'default 50, 49' => [false, 49, null],
            'default 50, 50' => [false, 50, -1.0],
            'default 50, 51' => [false, 51, -1.0],
            '1, 0' => ['1', 0, null],
            '1, 1' => ['1', 1, -1.0],
            '25, 24' => ['25', 24, null],
            '25, 25' => ['25', 25, -1.0],
            '25, 26' => ['25', 26, -1.0],
            'off, 60' => ['0', 60, null],
        ];
    }

    /**
     * #181 AK02/DoD01 (re-audit 01.12.2026): the real first question selector on the rows of the database, with a
     * positive minimum: n-1/n/n+1, and the mean as the formula before (sum / count) - the default 50 gives what the
     * fixed 50 gave.
     *
     * @param mixed $setting
     * @param int $persons
     * @param float|null $mean
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('populations')]
    public function test_the_first_question_selector_on_the_database($setting, int $persons, ?float $mean): void {
        $this->resetAfterTest();
        $selector = $this->selector_on_db($persons, population_policy::parse($setting));
        $result = (new \ReflectionMethod($selector, 'get_mean_ability'))->invoke($selector);
        if ($mean === null) {
            $this->assertNull($result);
        } else {
            $this->assertEqualsWithDelta($mean, $result, 1e-12);
        }
    }

    /**
     * #181 AK02 (re-audit 01.12.2026): non-finite abilities do not count in the first question selector either - the
     * rule of the estimation (updatepersonability). 50 rows, 2 of them NaN and INF: 48 persons, below 50, no mean;
     * with a minimum of 48 the mean of the finite ones, not NaN. RED before: 50 rows counted, and the mean was NaN.
     * The same population in both paths gives the same decision.
     */
    public function test_non_finite_abilities_count_in_neither_path(): void {
        $this->resetAfterTest();
        $population = self::population(50);
        $population[0]->ability = NAN;
        $population[1]->ability = INF;
        $selector = new class ($population) extends firstquestionselector {
            /** @var array */
            private array $rows;

            /**
             * The population of the test.
             *
             * @param array $rows
             */
            public function __construct(array $rows) {
                $this->rows = $rows;
            }

            /**
             * The population, as given.
             *
             * @return array
             */
            protected function get_population(): array {
                return $this->rows;
            }
        };
        $context = new \ReflectionProperty($selector, 'context');
        $mean = new \ReflectionMethod($selector, 'get_mean_ability');
        foreach ([['50', true], ['48', false]] as [$minimum, $isnull]) {
            $context->setValue($selector, [
                'contextid' => 1,
                'catscaleid' => 1,
                'population_policy' => population_policy::parse($minimum),
            ]);
            $result = $mean->invoke($selector);
            $task = (new updatepersonability_testing())->set_context([
                'fake_ability_was_calculated' => false,
                'catscaleid' => 1,
                'fake_existing_abilities' => $population,
                'person_ability' => [1 => null],
                'population_policy' => population_policy::parse($minimum),
            ]);
            if ($isnull) {
                $this->assertNull($result, "minimum $minimum: 48 finite persons");
                $this->assertSame(0.0, $task->get_initial_ability(), "minimum $minimum: the estimation agrees");
            } else {
                $this->assertTrue(is_finite($result), "minimum $minimum: a finite mean");
                $expected = array_sum(population_policy::finite_abilities($population)) / 48;
                $this->assertSame($expected, $result);
                $this->assertSame($expected, $task->get_initial_ability(), "minimum $minimum: the estimation agrees");
            }
        }
    }

    /**
     * #181 AK02 (re-audit 01.12.2026): no spread - every person has the same ability. The mean is that ability; the
     * spread of the estimation is 0 and goes to the protection of the trusted region as before (not changed here).
     */
    public function test_a_population_without_spread(): void {
        $this->resetAfterTest();
        $same = array_map(fn() => (object) ['ability' => 0.7], range(1, 25));
        $task = (new updatepersonability_testing())->set_context([
            'fake_ability_was_calculated' => false,
            'catscaleid' => 1,
            'fake_existing_abilities' => $same,
            'person_ability' => [1 => null],
            'population_policy' => population_policy::parse('25'),
        ]);
        $this->assertEqualsWithDelta(0.7, $task->get_initial_ability(), 1e-12);
        $this->assertEqualsWithDelta(0.0, (new \ReflectionMethod($task, 'calculate_sd_from_past_attempts'))->invoke($task), 1e-12);
    }

    /**
     * #181 AK03 (re-audit 01.12.2026): an own ability - from an earlier attempt, a resumed or carried over one - is the
     * start whatever the policy: off, 1, 50 or 400, and with a population of 400 persons that would give another mean.
     * Only the start of a person without an own value depends on the policy.
     */
    public function test_an_own_ability_does_not_depend_on_the_policy(): void {
        $this->resetAfterTest();
        foreach (['0', '1', '50', '400'] as $minimum) {
            $task = (new updatepersonability_testing())->set_context([
                'fake_ability_was_calculated' => true,
                'catscaleid' => 1,
                'fake_existing_abilities' => self::population(400, 2.0),
                'person_ability' => [1 => -0.37],
                'population_policy' => population_policy::parse($minimum),
            ]);
            $this->assertSame(-0.37, $task->get_initial_ability(), "minimum $minimum");
        }
    }
}
