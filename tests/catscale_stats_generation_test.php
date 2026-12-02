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

namespace local_catquiz;

use advanced_testcase;
use local_catquiz\local\attempt_cache;

/**
 * The generation of the question statistics of a session (adapter #13, mod_adaptivequiz #27): a start rolled back by
 * the host takes back its own renewal, and only that one.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\catscale::class)]
final class catscale_stats_generation_test extends advanced_testcase {
    /**
     * Only the generation a renewal set is taken back, once; a later renewal stays.
     */
    public function test_only_the_renewal_still_in_place_is_taken_back(): void {
        $this->resetAfterTest();
        attempt_cache::cache()->purge();
        $this->assertSame(0, catscale::user_question_stats_generation());
        catscale::renew_user_question_stats(3);
        $this->assertSame(1, catscale::user_question_stats_generation());

        $this->assertTrue(catscale::undo_user_question_stats_renewal(1));
        $this->assertSame(0, catscale::user_question_stats_generation());
        $this->assertFalse(catscale::undo_user_question_stats_renewal(1), 'Taken back twice.');
        $this->assertFalse(catscale::undo_user_question_stats_renewal(0), 'Below the first generation.');

        catscale::renew_user_question_stats(3);
        catscale::renew_user_question_stats(4);
        $this->assertFalse(catscale::undo_user_question_stats_renewal(1), 'A later renewal was taken back.');
        $this->assertSame(2, catscale::user_question_stats_generation());
    }
}
