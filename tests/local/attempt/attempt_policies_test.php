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

namespace local_catquiz\local\attempt;

use advanced_testcase;
use local_catquiz\teststrategy\progress;

/**
 * The policies of an attempt, durably (issues #181/#182 AK04): unknown for history, the working state while running,
 * the result once finalised, within the budget of issue #177.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(attempt_policies::class)]
final class attempt_policies_test extends advanced_testcase {
    /**
     * A CAT attempt row.
     *
     * @param string|null $json
     * @return \stdClass
     */
    private function cat_attempt(?string $json = null): \stdClass {
        global $DB;
        static $hostid = 777;
        $id = $DB->insert_record('local_catquiz_attempts', (object) ['userid' => 2, 'component' => 'mod_adaptivequiz',
            'attemptid' => $hostid++, 'instanceid' => 1, 'json' => $json, 'timecreated' => time(), 'timemodified' => time()]);
        return $DB->get_record('local_catquiz_attempts', ['id' => $id]);
    }

    /**
     * An entry as progress::record_policies() writes it.
     *
     * @param int $from
     * @param int $threshold 0: off
     * @return array
     */
    private function entry(int $from, int $threshold): array {
        return ['fromanswer' => $from, 'since' => 1800000000, 'policy' => [
            'population' => ['enabled' => $threshold > 0, 'threshold' => $threshold, 'source' => 'config'],
            'timepenalty' => ['enabled' => true, 'days' => 10, 'source' => 'default'],
        ]];
    }

    /**
     * Unknown is neither off nor the default; the working state while running; the result once finalised, also after
     * the working state is gone; a result keeps what it has.
     */
    public function test_history_running_and_finalised(): void {
        global $DB;
        $this->resetAfterTest();
        $old = $this->cat_attempt(json_encode(['ability' => 0.5]));
        $this->assertSame(
            ['status' => 'unknown', 'source' => null, 'entries' => [], 'dropped' => 0],
            attempt_policies::of((int) $old->id)
        );
        $this->assertSame('unknown', attempt_policies::summary(attempt_policies::of((int) $old->id)));
        $this->assertFalse(attempt_policies::persist($old), 'Nothing to copy from an attempt from before.');

        $running = $this->cat_attempt(json_encode(['ability' => 0.1]));
        $DB->insert_record('local_catquiz_progress', (object) ['attemptid' => $running->id, 'userid' => 2,
            'component' => 'mod_adaptivequiz', 'timemodified' => time(),
            'json' => json_encode(['policies' => [$this->entry(0, 50), $this->entry(3, 0)], 'policiesdropped' => 2])]);
        $policies = attempt_policies::of((int) $running->id);
        $this->assertSame(['recorded', 'progress', 2], [$policies['status'], $policies['source'], $policies['dropped']]);
        $this->assertSame('0:population=50(config),timepenalty=10d(default)|3:population=off(config),'
            . 'timepenalty=10d(default)|+2 dropped', attempt_policies::summary($policies));

        $this->assertTrue(attempt_policies::persist($running));
        $DB->update_record('local_catquiz_attempts', $running);
        $DB->delete_records('local_catquiz_progress', ['attemptid' => $running->id]);
        $kept = attempt_policies::of((int) $running->id);
        $this->assertSame(['recorded', 'attempt'], [$kept['status'], $kept['source']]);
        $this->assertSame($policies['entries'], $kept['entries']);
        $this->assertSame(
            0.1,
            json_decode($DB->get_field('local_catquiz_attempts', 'json', ['id' => $running->id]))->ability,
            'The rest of the result stays.'
        );
        $this->assertFalse(attempt_policies::persist($running), 'Copied once.');
    }

    /**
     * Budget (issue #177): at most POLICY_ENTRIES entries in the working state - the first and the latest; the rest is
     * counted. No change, no entry.
     */
    public function test_the_entries_stay_within_the_budget(): void {
        $progress = (new \ReflectionClass(progress::class))->newInstanceWithoutConstructor();
        $responses = new \ReflectionProperty(progress::class, 'responses');
        $responses->setAccessible(true);
        $count = progress::POLICY_ENTRIES + 4;
        for ($i = 0; $i < $count; $i++) {
            $responses->setValue($progress, array_fill(0, $i, ['fraction' => 1]));
            $progress->record_policies(
                ['enabled' => true, 'threshold' => $i + 1, 'source' => 'config'],
                ['enabled' => true, 'days' => 10, 'source' => 'default']
            );
            $progress->record_policies(
                ['enabled' => true, 'threshold' => $i + 1, 'source' => 'config'],
                ['enabled' => true, 'days' => 10, 'source' => 'default']
            );
        }
        $entries = $progress->get_policies();
        $this->assertCount(progress::POLICY_ENTRIES, $entries);
        $this->assertSame(4, $progress->get_policies_dropped());
        $this->assertSame(0, $entries[0]['fromanswer'], 'The first entry stays.');
        $this->assertSame($count - 1, $entries[progress::POLICY_ENTRIES - 1]['fromanswer'], 'The latest stays.');
        $this->assertSame(5, $entries[1]['fromanswer'], 'The oldest after the first were dropped.');
    }
}
