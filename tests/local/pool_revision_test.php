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
use cache;
use local_catquiz\catquiz_handler;
use local_catquiz\catscale;
use local_catquiz\data\dataapi;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/catquiz/lib.php');

/**
 * Issue #146: revisioned runtime pools - a change rebuilds the pools it touches, and no others; nothing is purged at
 * the start of an attempt; the store keeps the current pool and at most the one before; memory and cache bytes.
 *
 * Fixture: two CAT contexts C1 and C2; root R1 with subscale S1, root R2; items of R1, S1 and R2 in both contexts,
 * with parameters. Four pools: (C1, R1 with subscales), (C1, R2), (C2, R1 with subscales), (C2, R2).
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquiz\local\pool_revision
 * @covers     \local_catquiz\catscale
 */
#[\PHPUnit\Framework\Attributes\CoversClass(pool_revision::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(catscale::class)]
final class pool_revision_test extends advanced_testcase {
    /** @var int[] Contexts C1, C2. */
    private array $contexts = [];

    /** @var int[] Scales R1, S1, R2. */
    private array $scales = [];

    /** @var array Question ids by scale name. */
    private array $questions = [];

    /** @var array Item ids by context and scale name. */
    private array $items = [];

    /** @var int A question category. */
    private int $category;

    /**
     * The fixture of the class comment.
     *
     * @param int $perscale Questions per scale.
     */
    private function build(int $perscale = 3): void {
        global $DB;
        $now = time();
        foreach (['C1', 'C2'] as $name) {
            $this->contexts[$name] = (int) $DB->insert_record('local_catquiz_catcontext', (object) [
                'name' => $name, 'description' => '', 'descriptionformat' => FORMAT_HTML,
                'starttimestamp' => $now - 1000, 'endtimestamp' => $now + 100000,
                'timecreated' => $now, 'timemodified' => $now, 'usermodified' => 0,
            ]);
        }
        $this->scales['R1'] = $this->scale('R1', 0);
        $this->scales['S1'] = $this->scale('S1', $this->scales['R1']);
        $this->scales['R2'] = $this->scale('R2', 0);
        \cache_helper::purge_all();
        $this->category = (int) $this->getDataGenerator()->get_plugin_generator('core_question')->create_question_category()->id;
        foreach (['R1', 'S1', 'R2'] as $scale) {
            $this->questions[$scale] = $this->questions_in_bulk($perscale);
            foreach ($this->contexts as $context => $contextid) {
                $this->items[$context][$scale] = $this->items_in_bulk($this->questions[$scale], $this->scales[$scale], $contextid);
            }
        }
        \cache_helper::purge_all();
    }

    /**
     * A scale.
     *
     * @param string $name
     * @param int $parentid
     * @return int
     */
    private function scale(string $name, int $parentid): int {
        global $DB;
        return (int) $DB->insert_record('local_catquiz_catscales', (object) [
            'parentid' => $parentid, 'name' => $name, 'contextid' => $this->contexts['C1'],
            'minscalevalue' => -5, 'maxscalevalue' => 5, 'timecreated' => time(), 'timemodified' => time(),
        ]);
    }

    /**
     * Questions, ready in the question bank: one through the generator, the others copied in bulk.
     *
     * @param int $n
     * @return int[]
     */
    private function questions_in_bulk(int $n): array {
        global $DB;
        if ($n <= 0) {
            return [];
        }
        $first = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->create_question('truefalse', null, ['category' => $this->category]);
        $ids = [(int) $first->id];
        $template = $DB->get_record('question', ['id' => $first->id]);
        for ($i = 1; $i < $n; $i++) {
            $question = clone $template;
            unset($question->id);
            $question->name = "Q $i";
            $question->stamp = make_unique_id_code();
            $questionid = (int) $DB->insert_record('question', $question);
            $entryid = (int) $DB->insert_record('question_bank_entries', (object) [
                'questioncategoryid' => $this->category, 'idnumber' => null, 'ownerid' => 2,
            ]);
            $DB->insert_record('question_versions', (object) [
                'questionbankentryid' => $entryid, 'version' => 1, 'questionid' => $questionid,
                'status' => \core_question\local\bank\question_version_status::QUESTION_STATUS_READY,
            ]);
            $ids[] = $questionid;
        }
        return $ids;
    }

    /**
     * Items of questions in a scale and context, each with parameters of that context.
     *
     * @param int[] $questionids
     * @param int $scaleid
     * @param int $contextid
     * @return int[] Item ids.
     */
    private function items_in_bulk(array $questionids, int $scaleid, int $contextid): array {
        global $DB;
        $itemids = [];
        foreach ($questionids as $i => $questionid) {
            $itemid = (int) $DB->insert_record('local_catquiz_items', (object) [
                'componentid' => $questionid, 'componentname' => 'question', 'catscaleid' => $scaleid,
                'contextid' => $contextid, 'status' => LOCAL_CATQUIZ_TESTITEM_STATUS_ACTIVE,
            ]);
            $paramid = (int) $DB->insert_record('local_catquiz_itemparams', (object) [
                'itemid' => $itemid, 'componentid' => $questionid, 'componentname' => 'question',
                'contextid' => $contextid, 'model' => 'raschbirnbaum', 'difficulty' => ($i % 9) - 4.0,
                'discrimination' => 1.0, 'guessing' => 0, 'json' => '{}', 'status' => LOCAL_CATQUIZ_STATUS_CALCULATED,
                'usable' => 1, 'timecreated' => time(), 'timemodified' => time(),
            ]);
            $DB->set_field('local_catquiz_items', 'activeparamid', $paramid, ['id' => $itemid]);
            $itemids[] = $itemid;
        }
        return $itemids;
    }

    /**
     * The four pools, by name.
     *
     * @return array name => [contextid, scaleid, with subscales]
     */
    private function pools(): array {
        return [
            'C1/R1' => [$this->contexts['C1'], $this->scales['R1'], true],
            'C1/R2' => [$this->contexts['C1'], $this->scales['R2'], true],
            'C2/R1' => [$this->contexts['C2'], $this->scales['R1'], true],
            'C2/R2' => [$this->contexts['C2'], $this->scales['R2'], true],
        ];
    }

    /**
     * The keys of the four pools now.
     *
     * @return string[]
     */
    private function keys(): array {
        return array_map(fn($p) => catscale::pool_key($p[0], $p[2], $p[1], []), $this->pools());
    }

    /**
     * Reads every pool once (so that each is cached), and returns them.
     *
     * @return array name => pool
     */
    private function read_all(): array {
        $pools = [];
        foreach ($this->pools() as $name => [$contextid, $scaleid, $subs]) {
            $pools[$name] = (new catscale($scaleid))->get_testitems($contextid, $subs);
        }
        return $pools;
    }

    /**
     * The pools a change touched: their keys changed. The others are read warm - without a database read - and the
     * changed ones are what a cold read gives.
     *
     * @param callable $change
     * @return string[] Names of the pools with a new key.
     */
    private function touched(callable $change): array {
        global $DB;
        $this->read_all();
        $before = $this->keys();
        $change();
        $after = $this->keys();
        $touched = array_keys(array_diff_assoc($after, $before));
        $poolcache = cache::make('local_catquiz', 'runtimepool');
        foreach ($this->pools() as $name => [$contextid, $scaleid, $subs]) {
            if (in_array($name, $touched, true)) {
                $this->assertFalse($poolcache->get($after[$name]), "$name is built anew.");
                continue;
            }
            // Not built anew: the pool is still in the cache under its key, and reading it runs no pool query.
            $this->assertNotFalse($poolcache->get($after[$name]), "$name is kept.");
            $reads = $DB->perf_get_reads();
            (new catscale($scaleid))->get_testitems($contextid, $subs);
            $this->assertLessThanOrEqual(1, $DB->perf_get_reads() - $reads, "$name: no pool query (the scale itself at most).");
        }
        $warm = $this->read_all();
        \cache_helper::purge_by_definition('local_catquiz', 'runtimepool');
        \cache_helper::purge_by_definition('local_catquiz', pool_revision::CACHE);
        $this->assertEquals($this->read_all(), $warm, 'Every pool read after the change is the cold read.');
        return $touched;
    }

    /**
     * Issue #180 (re-audit 01.12.2026 evening): a change that does not get the lock of the tokens in time is not lost
     * to a creation of missing tokens that held the lock meanwhile - its tokens are written again under the lock. Only
     * when the lock is not had twice does the unlocked write stand alone, counted and reported.
     */
    public function test_a_change_is_never_lost_to_a_creation_holding_the_lock(): void {
        $this->resetAfterTest();
        pool_revision::cache()->purge();
        pool_revision::$bumpstats = array_fill_keys(['locked', 'relocked', 'unlocked', 'deferred', 'createfailed'], 0);
        $before = pool_revision::of(5, 7);
        $calls = 0;
        pool_revision::$locker = function (int $timeout) use (&$calls) {
            $calls++;
            if ($calls === 1) {
                // The first attempt times out: create_missing() holds the lock ...
                return false;
            }
            // ... and, having read the key as missing before, writes a token of its own after the unlocked write.
            pool_revision::cache()->set('r7', 'heldbycreation');
            return \core\lock\lock_config::get_lock_factory('local_catquiz')->get_lock('runtimepoolrevision', $timeout);
        };
        try {
            pool_revision::scale_changed(7);
        } finally {
            pool_revision::$locker = null;
        }
        $this->assertNotSame('heldbycreation', pool_revision::cache()->get('r7'), 'The change was lost to the creation.');
        $this->assertNotSame($before, pool_revision::of(5, 7));
        $this->assertSame(
            ['locked' => 0, 'relocked' => 1, 'unlocked' => 0, 'deferred' => 0, 'createfailed' => 0],
            pool_revision::$bumpstats
        );

        // Not had twice: written anyway, counted, reported.
        $before = pool_revision::of(5, 7);
        pool_revision::$locker = fn(int $timeout) => false;
        try {
            pool_revision::scale_changed(7);
        } finally {
            pool_revision::$locker = null;
        }
        $this->assertDebuggingCalled();
        $this->assertNotSame($before, pool_revision::of(5, 7));
        $this->assertSame(1, pool_revision::$bumpstats['unlocked']);
        $this->assertSame(1, pool_revision::$bumpstats['deferred'], 'Written again later by a task.');
    }

    /**
     * Issue #180 AK2 (re-audit 02.12.2026): a change that may not have stuck is written again with new tokens by a
     * task under the lock - not had twice while a creation writes over the unlocked write, or not taken by the store.
     * A creation whose tokens the store does not take builds under tokens nobody reads; nothing fails. RED before: the
     * creation's token stayed until the lifetime ran out, and the answer of set_many() was not read.
     */
    public function test_a_change_that_may_not_have_stuck_is_written_again(): void {
        $this->resetAfterTest();
        pool_revision::cache()->purge();
        pool_revision::$bumpstats = array_fill_keys(['locked', 'relocked', 'unlocked', 'deferred', 'createfailed'], 0);
        pool_revision::of(5, 7);

        // The lock not had twice; a creation that read the key as missing writes over the unlocked write.
        pool_revision::$locker = fn(int $timeout) => false;
        pool_revision::$writer = function (array $tokens): int {
            $written = pool_revision::cache()->set_many($tokens);
            pool_revision::cache()->set('r7', 'heldbycreation');
            return $written;
        };
        try {
            pool_revision::scale_changed(7);
        } finally {
            pool_revision::$locker = null;
            pool_revision::$writer = null;
        }
        $this->assertDebuggingCalled();
        $this->assertSame('heldbycreation', pool_revision::cache()->get('r7'));
        $this->assertSame(1, pool_revision::$bumpstats['deferred']);
        $this->runAdhocTasks(\local_catquiz\task\pool_revision_rebump::class);
        $this->assertNotSame('heldbycreation', pool_revision::cache()->get('r7'), 'Lost to the creation.');

        // The lock had, the store does not take the tokens: written again later.
        $before = pool_revision::cache()->get('r7');
        pool_revision::$writer = fn(array $tokens): int => 0;
        try {
            pool_revision::scale_changed(7);
        } finally {
            pool_revision::$writer = null;
        }
        $this->assertDebuggingCalled();
        $this->assertSame($before, pool_revision::cache()->get('r7'), 'Nothing stuck.');
        $this->assertSame(2, pool_revision::$bumpstats['deferred']);
        $this->runAdhocTasks(\local_catquiz\task\pool_revision_rebump::class);
        $this->assertNotSame($before, pool_revision::cache()->get('r7'), 'The change was lost to the store.');

        // A creation the store does not take: the request has its tokens, nothing fails, it is counted.
        pool_revision::cache()->purge();
        pool_revision::$writer = fn(array $tokens): int => 0;
        try {
            $revision = pool_revision::of(5, 7);
        } finally {
            pool_revision::$writer = null;
        }
        $this->assertSame(4, count(explode('.', $revision)));
        $this->assertSame(1, pool_revision::$bumpstats['createfailed']);
        $this->assertFalse(pool_revision::cache()->get('r7'));
    }

    /**
     * Issue #180 AK2 (re-audit 03.12.2026): a store that fails with an error - a shared store not reachable - loses no
     * change and breaks no data change: the change is written again by the task, a creation builds under its own
     * tokens, the task itself fails and runs again. RED before: the error left bump() before the deferral and reached
     * the caller of the data change.
     */
    public function test_a_store_failing_with_an_error_loses_no_change(): void {
        $this->resetAfterTest();
        pool_revision::cache()->purge();
        pool_revision::$bumpstats = array_fill_keys(['locked', 'relocked', 'unlocked', 'deferred', 'createfailed'], 0);
        $before = pool_revision::of(5, 7);
        $failing = function (array $tokens): int {
            throw new \RuntimeException('store not reachable');
        };

        // A change: no error for its caller, written again by the task once the store is back.
        pool_revision::$writer = $failing;
        try {
            pool_revision::scale_changed(7);
        } finally {
            pool_revision::$writer = null;
        }
        $this->assertDebuggingCalled(
            'local_catquiz: pool revisions written again later (issue #180), the store did not take the tokens '
            . '(RuntimeException: store not reachable): r7'
        );
        $this->assertSame(1, pool_revision::$bumpstats['deferred']);
        $this->assertSame(1, pool_revision::$bumpstats['storeerror']);
        $this->assertSame($before, pool_revision::of(5, 7), 'Nothing stuck yet.');

        // The task while the store still fails: it fails, Moodle runs it again.
        pool_revision::$writer = $failing;
        try {
            $this->assertFalse(pool_revision::bump_again(['r7'], 1));
        } finally {
            pool_revision::$writer = null;
        }
        $this->runAdhocTasks(\local_catquiz\task\pool_revision_rebump::class);
        $this->assertNotSame($before, pool_revision::of(5, 7), 'The change was lost to the failing store.');

        // A creation: the request has its tokens, nothing fails, it is counted.
        pool_revision::cache()->purge();
        pool_revision::$writer = $failing;
        try {
            $revision = pool_revision::of(5, 7);
        } finally {
            pool_revision::$writer = null;
        }
        $this->assertSame(4, count(explode('.', $revision)));
        $this->assertSame(1, pool_revision::$bumpstats['createfailed']);
        $this->assertSame(3, pool_revision::$bumpstats['storeerror']);
    }

    /**
     * Issue #180 AK2 (re-audit 02.12.2026, partial write): a store that takes only part of the tokens of a change
     * leaves the change standing on the part it took. The whole change is written again by the task under the lock;
     * until then the pools of the key not taken can be read under the old revision - counted, never silent. Boundary
     * test: write() counts a write as taken only when every token was (a check of "some taken" fails here).
     */
    public function test_a_change_the_store_takes_only_in_part_is_written_again(): void {
        $this->resetAfterTest();
        pool_revision::cache()->purge();
        pool_revision::$bumpstats = array_fill_keys(['locked', 'relocked', 'unlocked', 'deferred', 'createfailed'], 0);
        pool_revision::of(5, 7);
        pool_revision::of(5, 8);
        $before = pool_revision::cache()->get_many(['cr5_7', 'cr5_8']);

        pool_revision::$writer = function (array $tokens): int {
            $first = array_key_first($tokens);
            pool_revision::cache()->set($first, $tokens[$first]);
            return 1;
        };
        try {
            pool_revision::params_changed(5, [7, 8]);
        } finally {
            pool_revision::$writer = null;
        }
        $this->assertDebuggingCalled();
        $after = pool_revision::cache()->get_many(['cr5_7', 'cr5_8']);
        $this->assertNotSame($before['cr5_7'], $after['cr5_7'], 'The part taken.');
        $this->assertSame($before['cr5_8'], $after['cr5_8'], 'The part not taken.');
        $this->assertSame(1, pool_revision::$bumpstats['deferred']);

        $this->runAdhocTasks(\local_catquiz\task\pool_revision_rebump::class);
        $done = pool_revision::cache()->get_many(['cr5_7', 'cr5_8']);
        $this->assertNotSame($before['cr5_8'], $done['cr5_8'], 'The part not taken was lost.');
        $this->assertNotSame($after['cr5_7'], $done['cr5_7'], 'The whole change is written again.');
    }

    /**
     * Each kind of change rebuilds exactly the pools it touches (AK4).
     */
    public function test_a_change_rebuilds_only_the_pools_it_touches(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->build();

        $this->assertSame(['C1/R1'], $this->touched(function () {
            $list = \local_catquiz\local\model\model_item_param_list::load_from_db(
                $this->contexts['C1'],
                'raschbirnbaum',
                [$this->scales['R1']]
            );
            $param = $list[$this->questions['R1'][0]];
            $param->set_parameters(['difficulty' => 2.5, 'discrimination' => 1.0]);
            $list->save_to_db($this->contexts['C1'], [$this->scales['R1']]);
        }), 'Parameters of R1 in C1.');

        $this->assertSame(['C2/R2'], $this->touched(function () use ($DB) {
            $record = $DB->get_record('local_catquiz_itemparams', ['itemid' => $this->items['C2']['R2'][1]]);
            $record->difficulty = -1.25;
            \local_catquiz\local\model\model_item_param::from_record($record)->save();
        }), 'One parameter of R2 in C2.');

        $this->assertSame(['C1/R1', 'C2/R1'], $this->touched(function () {
            $question = $this->getDataGenerator()->get_plugin_generator('core_question')
                ->create_question('truefalse', null, ['category' => $this->category]);
            catscale::add_or_update_testitem_to_scale($this->scales['S1'], (int) $question->id);
        }), 'A new item of the subscale S1: the pools of its root R1, in both contexts.');

        $this->assertSame(['C1/R2', 'C2/R2'], $this->touched(fn() => dataapi::update_catscale((object) [
            'id' => $this->scales['R2'], 'name' => 'R2 renamed', 'parentid' => 0,
        ])), 'The scale R2.');

        $this->assertSame(['C1/R2', 'C2/R2'], $this->touched(function () use ($DB) {
            $question = $DB->get_record('question', ['id' => $this->questions['R2'][2]]);
            $question->category = $this->category;
            $DB->set_field(
                'question_versions',
                'status',
                \core_question\local\bank\question_version_status::QUESTION_STATUS_HIDDEN,
                ['questionid' => $question->id]
            );
            \core\event\question_updated::create_from_question_instance($question, \context_system::instance())->trigger();
        }), 'A question of R2 hidden in the question bank.');

        $this->assertSame(['C1/R1', 'C1/R2'], $this->touched(
            fn() => pool_revision::context_changed($this->contexts['C1'])
        ), 'Everything of C1.');

        $this->assertSame([], $this->touched(function () {
            $other = $this->getDataGenerator()->get_plugin_generator('core_question')
                ->create_question('truefalse', null, ['category' => $this->category]);
            \core\event\question_updated::create_from_question_instance($other, \context_system::instance())->trigger();
        }), 'A question that is no item.');

        // The subscale S1 moves from R1 to R2: both roots, in both contexts; its items with it.
        $this->assertSame(['C1/R1', 'C1/R2', 'C2/R1', 'C2/R2'], $this->touched(fn() => dataapi::update_catscale((object) [
            'id' => $this->scales['S1'], 'parentid' => $this->scales['R2'],
        ])), 'S1 moved to R2.');
        $pools = $this->read_all();
        $this->assertArrayHasKey($this->questions['S1'][1], $pools['C1/R2']);
        $this->assertArrayNotHasKey($this->questions['S1'][1], $pools['C1/R1']);

        // The events alone, as other code triggers them: every pool.
        $this->assertSame(
            ['C1/R1', 'C1/R2', 'C2/R1', 'C2/R2'],
            $this->touched(fn() => \cache_helper::purge_by_event('changesintestitems')),
            'The event: all.'
        );
    }

    /**
     * The store keeps the pools of replaced revisions by a contract of lifetime and a budget (#179, re-audit 30.11.2026
     * evening): within catscale::$revisiongrace after it was replaced a pool stays, at most catscale::$maxoldrevisions
     * of them (the oldest go first), and after the grace they go with the next change (AK6: memory). RED before: the
     * pool two revisions back went at once, whatever its age - a reader of it could find it gone.
     */
    public function test_the_store_keeps_replaced_pools_by_lifetime_and_budget(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->build();
        $cache = cache::make('local_catquiz', 'runtimepool');
        $scale = new catscale($this->scales['R1']);
        catscale::$now = 1000000;
        try {
            $keys = [];
            for ($i = 0; $i < 10; $i++) {
                $scale->get_testitems($this->contexts['C1'], true);
                $keys[] = catscale::pool_key($this->contexts['C1'], true, $this->scales['R1'], []);
                pool_revision::params_changed($this->contexts['C1'], [$this->scales['R1']]);
            }
            $this->assertCount(10, array_unique($keys), 'Ten revisions, ten keys.');
            $this->assertSame(
                catscale::REPLACED,
                $cache->get($keys[0]),
                'Nine replaced within the grace: the oldest goes (budget of 8) - marked, not deleted.'
            );
            foreach (array_slice($keys, 1, 9, true) as $i => $key) {
                $this->assertNotFalse($cache->get($key), "The pool of revision $i stays within the grace.");
            }
            catscale::$now += catscale::$revisiongrace + 1;
            $scale->get_testitems($this->contexts['C1'], true);
            $current = catscale::pool_key($this->contexts['C1'], true, $this->scales['R1'], []);
            foreach (array_slice($keys, 0, 9, true) as $i => $key) {
                $this->assertSame(catscale::REPLACED, $cache->get($key), "Revision $i: replaced before the grace, dropped.");
            }
            $this->assertNotFalse($cache->get($keys[9]), 'Replaced just now: stays.');
            $this->assertNotFalse($cache->get($current));
        } finally {
            catscale::$now = null;
        }
    }

    /**
     * #179 (re-audit 02.12.2026): a store that does not take the mark of a dropped pool, or the record of the revisions,
     * says so and keeps what it could not drop in the record - tried again with the next change; nothing is lost
     * silently, and nothing but marks is written over (no pool of now, no key of another scope).
     */
    public function test_a_store_that_does_not_take_a_mark_says_so_and_tries_again(): void {
        $this->resetAfterTest();
        $keep = new \ReflectionMethod(catscale::class, 'keep_revisions');
        $written = [];
        $fail = true;
        $store = [];
        $cache = $this->createMock(\cache::class);
        $cache->method('get')->willReturnCallback(function ($key) use (&$store) {
            return $store[$key] ?? false;
        });
        $cache->method('set')->willReturnCallback(function ($key, $value) use (&$written, &$fail, &$store) {
            $written[] = [$key, $value];
            if ($fail && $value === catscale::REPLACED) {
                return false;
            }
            $store[$key] = $value;
            return true;
        });
        catscale::$now = 5000000;
        catscale::$revisionstats = array_fill_keys(array_keys(catscale::$revisionstats), 0);
        try {
            $last = 'last_pool_1_1_9_all';
            $store[$last] = ['current' => 'pool_1_1_9_all_a', 'old' => ['pool_1_1_9_all_z' => 1]];
            $keep->invoke(null, $cache, $last, 'pool_1_1_9_all_b');
            $this->assertDebuggingCalled();
            $this->assertSame(1, catscale::$revisionstats['markfailed']);
            $this->assertSame(
                ['pool_1_1_9_all_z' => 1, 'pool_1_1_9_all_a' => 5000000],
                $store[$last]['old'],
                'Not marked: kept in the record.'
            );
            // The next change, the store takes the mark: the pool long replaced goes now.
            $fail = false;
            $keep->invoke(null, $cache, $last, 'pool_1_1_9_all_c');
            $this->assertSame(catscale::REPLACED, $store['pool_1_1_9_all_z']);
            $this->assertSame(['pool_1_1_9_all_a' => 5000000, 'pool_1_1_9_all_b' => 5000000], $store[$last]['old']);
            $marked = array_column(array_filter($written, fn($w) => $w[1] === catscale::REPLACED), 0);
            $this->assertSame(['pool_1_1_9_all_z', 'pool_1_1_9_all_z'], $marked, 'Only the dropped pool is written over.');

            // The record itself is not taken: said so.
            $cache2 = $this->createMock(\cache::class);
            $cache2->method('get')->willReturn(false);
            $cache2->method('set')->willReturn(false);
            $keep->invoke(null, $cache2, $last, 'pool_1_1_9_all_d');
            $this->assertDebuggingCalled();
            $this->assertSame(1, catscale::$revisionstats['recordfailed']);
        } finally {
            catscale::$now = null;
        }
    }

    /**
     * The start of an attempt changes no revision and drops no pool (issue #146: no purge at the start).
     */
    public function test_an_attempt_start_leaves_every_pool(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->build();
        $this->read_all();
        $keys = $this->keys();
        $tokens = pool_revision::cache()->get_many(['g', 'c' . $this->contexts['C1'], 'r' . $this->scales['R1']]);
        catquiz_handler::prepare_attempt_caches(4601);
        catquiz_handler::prepare_attempt_caches(4602);
        $this->assertSame($keys, $this->keys());
        $this->assertSame($tokens, pool_revision::cache()->get_many(['g', 'c' . $this->contexts['C1'], 'r' . $this->scales['R1']]));
        $reads = $DB->perf_get_reads();
        foreach ($this->pools() as [$contextid, $scaleid, $subs]) {
            $key = catscale::pool_key($contextid, $subs, $scaleid, []);
            $this->assertNotFalse(cache::make('local_catquiz', 'runtimepool')->get($key));
        }
        $this->assertSame(0, $DB->perf_get_reads() - $reads);
    }

    /**
     * A revision that falls out of its cache comes back as a new one: never an older pool (the revisions are tokens).
     */
    public function test_a_lost_revision_never_serves_an_older_pool(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->build();
        $scale = new catscale($this->scales['R1']);
        $scale->get_testitems($this->contexts['C1'], true);
        $first = catscale::pool_key($this->contexts['C1'], true, $this->scales['R1'], []);
        pool_revision::cache()->delete('r' . $this->scales['R1']);
        $second = catscale::pool_key($this->contexts['C1'], true, $this->scales['R1'], []);
        $this->assertNotSame($first, $second);
        pool_revision::cache()->delete('r' . $this->scales['R1']);
        $this->assertNotContains(catscale::pool_key($this->contexts['C1'], true, $this->scales['R1'], []), [$first, $second]);
    }

    /**
     * Pool sizes 100, 500 and 1,000: the cache bytes grow with the items, by a bounded amount per item; reading a
     * warm pool costs memory of the order of the pool, and the session holds no pool (AK6).
     *
     * @return array
     */
    public static function pool_sizes(): array {
        return ['100 items' => [100], '500 items' => [500], '1000 items' => [1000]];
    }

    /**
     * The bytes of a pool by its size.
     *
     * @dataProvider pool_sizes
     * @param int $n
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pool_sizes')]
    public function test_the_bytes_of_a_pool(int $n): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->build(0);
        $this->questions['big'] = $this->questions_in_bulk($n);
        $this->items_in_bulk($this->questions['big'], $this->scales['R2'], $this->contexts['C1']);
        $scale = new catscale($this->scales['R2']);
        $pool = $scale->get_testitems($this->contexts['C1'], false);
        $this->assertCount($n, $pool);
        $cached = cache::make('local_catquiz', 'runtimepool')->get(
            catscale::pool_key($this->contexts['C1'], false, $this->scales['R2'], [])
        );
        $bytes = strlen(serialize($cached));
        $this->assertLessThan(2500 * $n, $bytes, 'At most 2.5 KB per item in the cache.');
        $this->assertGreaterThan(100 * $n, $bytes);

        gc_collect_cycles();
        $before = memory_get_usage();
        $warm = $scale->get_testitems($this->contexts['C1'], false);
        $grown = memory_get_usage() - $before;
        $this->assertCount($n, $warm);
        $this->assertLessThan(4 * $bytes + 1048576, $grown, 'A warm read: of the order of the pool, no copies beyond.');
        unset($warm);

        // The session holds the statistics of the person, not the pool.
        $session = serialize(catscale::user_question_stats((int) $GLOBALS['USER']->id));
        $this->assertLessThan(200, strlen($session));
    }

    /**
     * Questions handed out in an attempt - 10, 50, 100, 150: the session grows by a pair of numbers per question, the
     * shared pool not at all (AK5, AK6).
     */
    public function test_the_session_by_questions_handed_out(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->build(0);
        $this->questions['big'] = $this->questions_in_bulk(150);
        $this->items_in_bulk($this->questions['big'], $this->scales['R2'], $this->contexts['C1']);
        $scale = new catscale($this->scales['R2']);
        $pool = $scale->get_testitems($this->contexts['C1'], false);
        $key = catscale::pool_key($this->contexts['C1'], false, $this->scales['R2'], []);
        $poolbytes = strlen(serialize(cache::make('local_catquiz', 'runtimepool')->get($key)));
        $sizes = [];
        $handed = 0;
        foreach ([10, 50, 100, 150] as $n) {
            for (; $handed < $n; $handed++) {
                $question = $pool[$this->questions['big'][$handed]];
                $question->userlastattempttime = 1700000000 + $handed;
                catscale::update_testitem($this->contexts['C1'], $question, $this->scales['R2']);
            }
            $sizes[$n] = strlen(serialize(catscale::user_question_stats((int) $GLOBALS['USER']->id)));
            $this->assertSame($poolbytes, strlen(serialize(cache::make('local_catquiz', 'runtimepool')->get($key))));
        }
        $perquestion = ($sizes[150] - $sizes[10]) / 140;
        $this->assertLessThan(80, $perquestion, 'A question handed out: a pair of numbers. ' . json_encode($sizes));
        $this->assertLessThan($poolbytes / 10, $sizes[150], 'Far below the pool.');
    }

    /**
     * #157, #179, #180 (audit 30.11.2026): the invalidation for a deployment (cli/invalidate_runtime_pools.php) gives new
     * revisions to exactly the pools named - a context, a root scale in a context, a root scale everywhere, all - and
     * purges nothing else: the state of an open attempt in the session and its progress stay.
     */
    public function test_a_deployment_invalidates_the_pools_named_and_nothing_else(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->build();
        $session = \local_catquiz\local\attempt_cache::cache();
        $progress = cache::make('local_catquiz', 'progresscurrent');
        $session->set('deployment_probe', 'attempt state');
        $progress->set('deployment_probe', 'progress');
        $cases = [
            [$this->contexts['C1'], 0, false, ['C1/R1', 'C1/R2']],
            [$this->contexts['C2'], $this->scales['S1'], false, ['C2/R1']],
            [0, $this->scales['R2'], false, ['C1/R2', 'C2/R2']],
            [0, 0, true, ['C1/R1', 'C1/R2', 'C2/R1', 'C2/R2']],
        ];
        foreach ($cases as [$contextid, $scaleid, $all, $expected]) {
            $this->assertSame($expected, $this->touched(
                fn() => pool_revision::invalidate_for_deployment($contextid, $scaleid, $all)
            ), json_encode([$contextid, $scaleid, $all]));
            $this->assertSame('attempt state', $session->get('deployment_probe'), 'The session is not purged.');
            $this->assertSame('progress', $progress->get('deployment_probe'), 'The progress is not purged.');
        }
        $this->expectException(\coding_exception::class);
        pool_revision::invalidate_for_deployment(0, 0, false);
    }
    /**
     * Faults of the record of the revisions (issue #179, re-audit 01.12.2026): whatever the store holds under the key of
     * the record, the next load of the pool works, writes a sound record and never deletes a pool of another scope.
     * Before, a time that was no number ended the load with a TypeError.
     */
    public function test_a_faulty_record_of_the_revisions_breaks_nothing(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->build();
        $cache = cache::make('local_catquiz', 'runtimepool');
        $context = $this->contexts['C1'];
        $own = new catscale($this->scales['R1']);
        (new catscale($this->scales['R2']))->get_testitems($context, true);
        $other = catscale::pool_key($context, true, $this->scales['R2'], []);
        $base = catscale::pool_base_key($context, true, $this->scales['R1'], []);
        $lastkey = 'last_' . $base;
        $faults = [
            'a time that is no number' => fn(string $current) => ['current' => $current, 'old' => [$base . '_x' => 'yesterday']],
            'the key of another scope' => fn(string $current) => ['current' => $current, 'old' => [$other => 1]],
            'a number' => fn(string $current) => 42,
            'a list' => fn(string $current) => [1, 2, 3],
            'a current that is no key' => fn(string $current) => ['current' => 7, 'old' => [7 => 1]],
            'a pair with another scope' => fn(string $current) => [$other, $other],
        ];
        foreach ($faults as $name => $fault) {
            $own->get_testitems($context, true);
            $current = catscale::pool_key($context, true, $this->scales['R1'], []);
            $cache->set($lastkey, $fault($current));
            pool_revision::params_changed($context, [$this->scales['R1']]);
            $pool = $own->get_testitems($context, true);
            $this->assertNotEmpty($pool, "$name: the pool loads.");
            $new = catscale::pool_key($context, true, $this->scales['R1'], []);
            $this->assertNotSame($current, $new);
            $this->assertNotFalse($cache->get($new), "$name: the new pool is stored.");
            $this->assertNotFalse($cache->get($other), "$name: the pool of another scope stays.");
            $record = $cache->get($lastkey);
            $this->assertSame($new, $record['current'], "$name: a sound record.");
            foreach ($record['old'] as $key => $replaced) {
                $this->assertStringStartsWith($base . '_', (string) $key, "$name: only keys of this scope.");
                $this->assertIsInt($replaced, "$name: times are numbers.");
            }
        }
    }
    /**
     * The budget of a pool scope in bytes (issue #179, re-audit 01.12.2026): the current pool, at most
     * catscale::$maxoldrevisions replaced ones and the record - (1 + $maxoldrevisions) times the largest pool plus the
     * record, whatever the number of changes. With CATQUIZ_EVIDENCE_DIR the bytes after every change are written to
     * issue179-budget.json there.
     */
    public function test_a_scope_keeps_its_budget_in_bytes(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->build(12);
        $cache = cache::make('local_catquiz', 'runtimepool');
        $context = $this->contexts['C1'];
        $scale = new catscale($this->scales['R1']);
        $lastkey = 'last_' . catscale::pool_base_key($context, true, $this->scales['R1'], []);
        catscale::$now = 2000000;
        $series = [];
        try {
            $largest = 0;
            for ($i = 0; $i < 20; $i++) {
                $scale->get_testitems($context, true);
                $record = $cache->get($lastkey);
                $keys = array_merge([$record['current']], array_keys($record['old']));
                $bytes = strlen(serialize($record));
                foreach ($keys as $key) {
                    $pool = $cache->get($key);
                    $this->assertNotFalse($pool, "Change $i: a pool the record names is there.");
                    $size = strlen(serialize($pool));
                    $largest = max($largest, $size);
                    $bytes += $size;
                }
                $budget = (1 + catscale::$maxoldrevisions) * $largest + strlen(serialize($record));
                $this->assertLessThanOrEqual($budget, $bytes, "Change $i: within the budget.");
                $this->assertLessThanOrEqual(1 + catscale::$maxoldrevisions, count($keys));
                $series[] = ['change' => $i, 'pools' => count($keys), 'bytes' => $bytes, 'largestpool' => $largest,
                    'budget' => $budget];
                pool_revision::params_changed($context, [$this->scales['R1']]);
                catscale::$now += 5;
            }
        } finally {
            catscale::$now = null;
        }
        $this->assertSame(1 + catscale::$maxoldrevisions, end($series)['pools'], 'The budget is reached and held.');
        if ($dir = getenv('CATQUIZ_EVIDENCE_DIR')) {
            file_put_contents($dir . '/issue179-budget.json', json_encode([
                'maxoldrevisions' => catscale::$maxoldrevisions, 'grace' => catscale::$revisiongrace, 'series' => $series,
            ], JSON_PRETTY_PRINT));
        }
    }
}
