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
use local_catquiz\catcontext;
use local_catquiz\catscale;
use local_catquiz\data\dataapi;
use local_catquiz\local\model\model_item_param;
use local_catquiz\local\model\model_item_param_list;
use local_catquiz\testenvironment;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/catquiz/lib.php');
require_once($CFG->dirroot . '/local/catquiz/tests/fixtures/concurrent_processes.php');
require_once($CFG->dirroot . '/cache/tests/fixtures/lib.php');

/**
 * Issue #179 AK1, option C (07.12.2026): the cached data an attempt computes with is read under its revision.
 *
 * The four definitions - catquiz_item_params, cattest_active_scales, catscales_num_items, catcontexts - were kept
 * current by purges alone. RED before:
 * - The file store with asyncpurge (Moodle 4.5 and 5.x, cachestore_file::purge()): two changes in one second purge into
 *   the same directory; what a reader stored between them was read after the second change.
 * - Any store: an entry loaded before the commit of a change, stored after its purge, was read after the commit.
 * Each case runs the writer of the plugin and its reader as an attempt calls it; the order by barriers, the
 * second by the clock of the store, which the test checks.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquiz\local\data_revision
 */
#[\PHPUnit\Framework\Attributes\CoversClass(data_revision::class)]
final class data_revision_test extends advanced_testcase {
    use \local_catquiz_concurrent_processes;

    /** @var string[] The definitions of the plugin on the store with asyncpurge - with the revisions. */
    private const ASYNC = [
        'catquiz_item_params', 'cattest_active_scales', 'catscales_num_items', 'catcontexts', 'runtimepoolrevision',
    ];

    /** @var int CAT context of the fixture. */
    private int $contextid = 0;

    /** @var int A second CAT context. */
    private int $othercontextid = 0;

    /** @var int[] Root scales. */
    private array $scaleids = [];

    /** @var int The parameter of question 801 in the context. */
    private int $paramid = 0;

    /** @var int A test with the first scale active. */
    private int $testid = 0;

    /**
     * Two contexts, two root scales, question 801 an item with a parameter in each context, a test.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        foreach (['Revision context', 'Other context'] as $i => $name) {
            $id = (int) $DB->insert_record('local_catquiz_catcontext', (object) [
                'name' => $name, 'description' => '', 'descriptionformat' => FORMAT_HTML, 'json' => '{}',
                'starttimestamp' => 0, 'endtimestamp' => time() + 10000,
                'timecreated' => time(), 'timemodified' => time(), 'usermodified' => 0,
            ]);
            $i === 0 ? $this->contextid = $id : $this->othercontextid = $id;
        }
        foreach (['First', 'Second'] as $name) {
            $this->scaleids[] = (int) $DB->insert_record('local_catquiz_catscales', (object) [
                'parentid' => 0, 'name' => $name, 'contextid' => $this->contextid, 'minscalevalue' => -5,
                'maxscalevalue' => 5, 'timecreated' => 0, 'timemodified' => 0,
            ]);
        }
        foreach ([$this->contextid => 0.5, $this->othercontextid => -1.5] as $contextid => $difficulty) {
            $itemid = (int) $DB->insert_record('local_catquiz_items', (object) [
                'componentname' => 'question', 'componentid' => 801, 'catscaleid' => $this->scaleids[0],
                'contextid' => $contextid, 'lastupdated' => 0, 'status' => 0,
            ]);
            $paramid = (int) $DB->insert_record('local_catquiz_itemparams', (object) [
                'itemid' => $itemid, 'componentid' => 801, 'componentname' => 'question', 'contextid' => $contextid,
                'model' => 'rasch', 'difficulty' => $difficulty, 'json' => '{}', 'status' => 4,
                'timecreated' => 0, 'timemodified' => 0,
            ]);
            $DB->set_field('local_catquiz_items', 'activeparamid', $paramid, ['id' => $itemid]);
            if ($contextid === $this->contextid) {
                $this->paramid = $paramid;
            }
        }
        $this->testid = $this->insert_test([$this->scaleids[0]]);
        $this->reset_seams();
        \cache_helper::purge_all();
    }

    /**
     * Resets the seams.
     */
    protected function tearDown(): void {
        $this->reset_seams();
        parent::tearDown();
    }

    /**
     * The seams and counters as in production.
     */
    private function reset_seams(): void {
        data_revision::$afterload = null;
        data_revision::$writer = null;
        data_revision::$loadattempts = 3;
        foreach (array_keys(data_revision::$stats) as $name) {
            data_revision::$stats[$name] = 0;
        }
    }

    /**
     * A test with these scales active, of the first scale.
     *
     * @param int[] $active
     * @return int
     */
    private function insert_test(array $active): int {
        global $DB;
        return (int) $DB->insert_record('local_catquiz_tests', (object) [
            'componentid' => 0, 'component' => 'mod_adaptivequiz', 'catscaleid' => $this->scaleids[0],
            'courseid' => 0, 'name' => 'Revision test', 'description' => '', 'descriptionformat' => FORMAT_HTML,
            'json' => $this->settings($active), 'status' => 0, 'parentid' => 0, 'timecreated' => 0, 'timemodified' => 0,
        ]);
    }

    /**
     * The settings of a test with these scales active.
     *
     * @param int[] $active
     * @return string
     */
    private function settings(array $active): string {
        $settings = ['catquiz_catscales' => $this->scaleids[0]];
        foreach ($this->scaleids as $scaleid) {
            $settings['catquiz_subscalecheckbox_' . $scaleid] = in_array($scaleid, $active, true) ? '1' : '0';
        }
        return json_encode($settings);
    }

    /**
     * The four cached definitions: how an attempt reads each, and how the plugin changes it - value n.
     *
     * @return array name => [definition, reader, writer]
     */
    private function cases(): array {
        return [
            'catquiz_item_params' => [
                'catquiz_item_params',
                fn() => (float) model_item_param_list::get($this->contextid, null, [$this->scaleids[0]])[801]->get_difficulty(),
                fn(int $n) => model_item_param::get($this->paramid)->set_difficulty((float) $n)->save(),
            ],
            'cattest_active_scales' => [
                'cattest_active_scales',
                fn() => count(testenvironment::get_active_scales($this->testid)),
                function (int $n) {
                    global $DB;
                    // The update of testenvironment::save_or_update() and what follows it.
                    $DB->set_field('local_catquiz_tests', 'json', $this->settings(array_slice($this->scaleids, 0, $n)), [
                        'id' => $this->testid,
                    ]);
                    data_revision::purge_by_event('changesinquizsettings');
                },
            ],
            'catscales_num_items' => [
                'catscales_num_items',
                fn() => testenvironment::get_num_items_for_test($this->testid),
                fn(int $n) => catscale::add_or_update_testitem_to_scale($this->scaleids[0], 900 + $n),
            ],
            'catcontexts' => [
                'catcontexts',
                fn() => dataapi::get_all_catcontexts()[$this->contextid]->name,
                fn(int $n) => catcontext::load_from_db($this->contextid)->save_or_update((object) ['name' => "Revision $n"]),
            ],
        ];
    }

    /**
     * The definitions of the plugin on a file store with asyncpurge, as the supported configuration of 4.5 has it.
     */
    private function use_async_file_store(): void {
        $config = \cache_config_testing::instance();
        $config->phpunit_add_file_store('catquiz_async');
        $config->phpunit_edit_store_config('catquiz_async', ['asyncpurge' => true]);
        foreach (self::ASYNC as $area) {
            $config->phpunit_add_definition_mapping('local_catquiz/' . $area, 'catquiz_async', 1);
        }
        \cache_factory::instance()->reset_cache_instances();
    }

    /**
     * A new request: the stores are created again and find the directory of the last purge (initialise()).
     */
    private function next_request(): void {
        \cache_factory::instance()->reset_cache_instances();
    }

    /**
     * The store of a definition: the file store with asyncpurge, and the directory it reads.
     *
     * @param string $area
     * @return string
     */
    private function directory_of(string $area): string {
        $cache = cache::make('local_catquiz', $area);
        $store = (new \ReflectionMethod($cache, 'get_store'))->invoke($cache);
        $this->assertInstanceOf(\cachestore_file::class, $store, "$area is on the file store.");
        $this->assertTrue((bool) (new \ReflectionProperty($store, 'asyncpurge'))->getValue($store), "$area: asyncpurge.");
        return (string) (new \ReflectionProperty($store, 'path'))->getValue($store);
    }

    /**
     * Runs the steps within one second of the clock - starting right after a full second; the steps take milliseconds.
     * A second passed meanwhile (a slow machine): the steps run again, at most three times.
     *
     * @param callable $steps returns what the test checks
     * @return mixed
     */
    private function within_one_second(callable $steps) {
        for ($try = 0; $try < 3; $try++) {
            $now = microtime(true);
            usleep((int) ((floor($now) + 1 - $now) * 1000000) + 2000);
            $second = time();
            $result = $steps();
            if (time() === $second) {
                return $result;
            }
        }
        $this->fail('The steps did not fit into one second three times.');
    }

    /**
     * Provider: the four definitions.
     *
     * @return array
     */
    public static function definitions(): array {
        return [
            'catquiz_item_params' => ['catquiz_item_params'],
            'cattest_active_scales' => ['cattest_active_scales'],
            'catscales_num_items' => ['catscales_num_items'],
            'catcontexts' => ['catcontexts'],
        ];
    }

    /**
     * File store with asyncpurge: a change, a read that stores, a second change in the same second. The reader of the
     * next request sees the second committed revision. Both purges went into the same directory of the store - the
     * case of cachestore_file::purge() - and the test checks that they did. RED before: the value after the first change.
     *
     * @dataProvider definitions
     * @param string $name
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('definitions')]
    public function test_a_second_change_in_the_same_second_is_read_with_asyncpurge(string $name): void {
        [$area, $read, $write] = $this->cases()[$name];
        $this->use_async_file_store();
        $this->assertNotSame('', $this->directory_of($area));
        $seen = $this->within_one_second(function () use ($area, $read, $write) {
            $write(1);
            $this->next_request();
            $first = $read();
            $directory = $this->directory_of($area);
            $write(2);
            $this->next_request();
            return ['first' => $first, 'second' => $read(), 'same' => $directory === $this->directory_of($area)];
        });
        $this->assertTrue($seen['same'], 'Both purges in the same directory of the store.');
        $this->next_request();
        $expected = $this->expected($name);
        $this->assertSame($expected[1], $seen['first'], 'After the first change.');
        $this->assertSame($expected[2], $seen['second'], 'After the second change in the same second: the second revision.');
        $this->assertSame($expected[2], $read(), 'And in the next request.');
    }

    /**
     * What the reader of a case reads after change n.
     *
     * @param string $name
     * @return array n => value
     */
    private function expected(string $name): array {
        switch ($name) {
            case 'catquiz_item_params':
                return [1 => 1.0, 2 => 2.0];
            case 'cattest_active_scales':
                return [1 => 1, 2 => 2];
            case 'catscales_num_items':
                return [1 => 2, 2 => 3];
            default:
                return [1 => 'Revision 1', 2 => 'Revision 2'];
        }
    }

    /**
     * A change in a database transaction: a reader in another process loads before the commit - the change is not yet
     * visible to it - and stores under the revision the writer has written inside the transaction. After the commit the
     * reader of the next request reads the change: the revision is written once more after the commit. RED before (and
     * without the event after the commit): the value of before the change, from the cache.
     */
    public function test_an_entry_loaded_before_the_commit_is_not_read_after_it(): void {
        $this->require_concurrent_processes();
        $this->preventResetByRollback();
        $answers = $this->at_the_same_time(2, function (int $i) {
            global $DB;
            if ($i === 0) {
                $transaction = $DB->start_delegated_transaction();
                model_item_param::get($this->paramid)->set_difficulty(2.0)->save();
                $this->signal('changed');
                $this->wait_for('read');
                $transaction->allow_commit();
                $this->signal('committed');
                return 'committed';
            }
            $this->wait_for('changed');
            $before = $this->read_difficulty();
            $this->signal('read');
            $this->wait_for('committed');
            \cache_factory::instance()->reset_cache_instances();
            return ['before' => $before, 'after' => $this->read_difficulty()];
        });
        $this->assertSame(['ok' => 'committed'], $answers[0]);
        $this->assertEqualsWithDelta(0.5, $answers[1]['ok']['before'], 1e-12, 'Before the commit: the committed value.');
        $this->assertEqualsWithDelta(2.0, $answers[1]['ok']['after'], 1e-12, 'After the commit: the change.');
    }

    /**
     * A change rolled back: what a reader stored meanwhile is the committed state - it stays readable, and the reader
     * gets no error and no value of the rolled back change.
     */
    public function test_a_change_rolled_back_leaves_the_committed_state(): void {
        $this->require_concurrent_processes();
        $this->preventResetByRollback();
        $answers = $this->at_the_same_time(2, function (int $i) {
            global $DB;
            if ($i === 0) {
                $transaction = $DB->start_delegated_transaction();
                model_item_param::get($this->paramid)->set_difficulty(2.0)->save();
                $this->signal('changed');
                $this->wait_for('read');
                try {
                    $transaction->rollback(new \moodle_exception('rolled back'));
                } catch (\moodle_exception $e) {
                    $this->signal('rolledback');
                }
                return 'rolled back';
            }
            $this->wait_for('changed');
            $before = $this->read_difficulty();
            $this->signal('read');
            $this->wait_for('rolledback');
            \cache_factory::instance()->reset_cache_instances();
            return ['before' => $before, 'after' => $this->read_difficulty()];
        });
        $this->assertSame(['ok' => 'rolled back'], $answers[0]);
        $this->assertEqualsWithDelta(0.5, $answers[1]['ok']['before'], 1e-12);
        $this->assertEqualsWithDelta(0.5, $answers[1]['ok']['after'], 1e-12, 'The committed state, not the rolled back one.');
    }

    /**
     * The difficulty of question 801 in the context, as an attempt reads it.
     *
     * @return float
     */
    private function read_difficulty(): float {
        return (float) model_item_param_list::get($this->contextid, null, [$this->scaleids[0]])[801]->get_difficulty();
    }

    /**
     * A loader that runs while the data changes: the change comes after its query, before it compares the revision.
     * It loads again and stores the state of after the change; the next read is a hit of that state.
     */
    public function test_a_change_during_the_load_is_loaded_again(): void {
        data_revision::$afterload = function () {
            data_revision::$afterload = null;
            model_item_param::get($this->paramid)->set_difficulty(2.0)->save();
        };
        $this->assertEqualsWithDelta(2.0, $this->read_difficulty(), 1e-12, 'The state of after the change.');
        $this->assertSame(2, data_revision::$stats['load']);
        $this->assertSame(1, data_revision::$stats['changed']);
        $this->assertSame(1, data_revision::$stats['stored']);
        $this->assertEqualsWithDelta(2.0, $this->read_difficulty(), 1e-12);
        $this->assertSame(1, data_revision::$stats['hit']);
    }

    /**
     * The data changes during every load: after loadattempts loads the last one is returned - read from the database
     * after the change before it - and nothing is stored.
     */
    public function test_a_load_that_never_settles_is_returned_and_not_stored(): void {
        $n = 0;
        data_revision::$afterload = function () use (&$n) {
            $n++;
            model_item_param::get($this->paramid)->set_difficulty((float) $n)->save();
        };
        $this->assertEqualsWithDelta(2.0, $this->read_difficulty(), 1e-12, 'The load after the second change.');
        $this->assertSame(3, data_revision::$stats['load']);
        $this->assertSame(0, data_revision::$stats['stored']);
        $this->assertSame(1, data_revision::$stats['unstable']);
        data_revision::$afterload = null;
        $this->assertEqualsWithDelta(3.0, $this->read_difficulty(), 1e-12, 'Then the state of now.');
    }

    /**
     * The store does not take the tokens of a change: the change is queued for the task of the revisions, and until it
     * has run nothing is stored under a revision the store did not take. The task writes them.
     */
    public function test_a_change_the_store_does_not_take_is_written_by_the_task(): void {
        $this->assertEqualsWithDelta(0.5, $this->read_difficulty(), 1e-12);
        data_revision::$writer = fn(array $tokens) => 0;
        model_item_param::get($this->paramid)->set_difficulty(2.0)->save();
        $this->assertDebuggingCalled('local_catquiz: data revisions written again later (issue #179): dip,dts');
        $this->assertSame(1, data_revision::$stats['deferred']);
        $tasks = \core\task\manager::get_adhoc_tasks(\local_catquiz\task\pool_revision_rebump::class);
        $queued = [];
        foreach ($tasks as $task) {
            $queued = array_merge($queued, (array) $task->get_custom_data()->keys);
        }
        $this->assertContains(data_revision::ITEMPARAMS, $queued);
        // The purge of the writer emptied the default store: the reader loads the change.
        $this->assertEqualsWithDelta(2.0, $this->read_difficulty(), 1e-12);
        $before = data_revision::current(data_revision::ITEMPARAMS);
        data_revision::$writer = null;
        $this->runAdhocTasks(\local_catquiz\task\pool_revision_rebump::class);
        $this->assertNotSame($before, data_revision::current(data_revision::ITEMPARAMS), 'The task wrote a new revision.');
        $this->assertEqualsWithDelta(2.0, $this->read_difficulty(), 1e-12, 'After the task: the change.');
    }

    /**
     * A token missing (a purge of the revisions, an eviction) is created by the reader; a reader whose token the store
     * does not take stores nothing and reads the database.
     */
    public function test_a_missing_token_is_created_and_one_not_taken_stores_nothing(): void {
        pool_revision::cache()->purge();
        $this->assertFalse(data_revision::current(data_revision::ITEMPARAMS));
        $this->assertEqualsWithDelta(0.5, $this->read_difficulty(), 1e-12);
        $this->assertNotFalse(data_revision::current(data_revision::ITEMPARAMS), 'Created by the reader.');
        $this->assertSame(1, data_revision::$stats['stored']);

        pool_revision::cache()->purge();
        data_revision::$writer = fn(array $tokens) => 0;
        $this->assertEqualsWithDelta(0.5, $this->read_difficulty(), 1e-12);
        $this->assertEqualsWithDelta(0.5, $this->read_difficulty(), 1e-12);
        $this->assertSame(1, data_revision::$stats['stored'], 'Nothing stored under a token the store did not take.');
        $this->assertSame(3, data_revision::$stats['load'], 'One load per read.');
        $this->assertSame(2, data_revision::$stats['unrevised']);
    }

    /**
     * Scope: the entries of a context, a test, a set of scales are their own - the same question in another context
     * has its own parameter, another test its own scales and count. Each event changes at least its revisions; the
     * settings of tests and the contexts only theirs. The events of items, parameters and scales also purge the cache
     * of the revisions (as for the pools of #146): then every revision is new - entries loaded again, never kept.
     */
    public function test_the_entries_keep_their_scope(): void {
        $other = (float) model_item_param_list::get($this->othercontextid, null, [$this->scaleids[0]])[801]->get_difficulty();
        $this->assertEqualsWithDelta(-1.5, $other, 1e-12);
        $this->assertEqualsWithDelta(0.5, $this->read_difficulty(), 1e-12);
        $both = $this->insert_test($this->scaleids);
        $this->assertSame([$this->scaleids[0]], testenvironment::get_active_scales($this->testid));
        $this->assertSame($this->scaleids, testenvironment::get_active_scales($both));
        $this->assertSame(1, testenvironment::get_num_items_for_test($this->testid));

        $revisions = [data_revision::ITEMPARAMS, data_revision::TESTSCALES, data_revision::CATCONTEXTS];
        $tokens = fn() => array_combine($revisions, array_map(fn($r) => data_revision::token($r), $revisions));
        $expected = [
            'changesinitemparams' => [data_revision::ITEMPARAMS],
            'changesintestitems' => [data_revision::ITEMPARAMS, data_revision::TESTSCALES],
            'changesincatscales' => [data_revision::ITEMPARAMS, data_revision::TESTSCALES],
            'changesinquizsettings' => [data_revision::TESTSCALES],
            'changesincatcontexts' => [data_revision::CATCONTEXTS],
            'changesintestenvironments' => [],
        ];
        foreach ($expected as $event => $changed) {
            $before = $tokens();
            data_revision::purge_by_event($event);
            $after = $tokens();
            $new = array_keys(array_diff_assoc($after, $before));
            if (in_array($event, ['changesinitemparams', 'changesintestitems', 'changesincatscales'], true)) {
                $this->assertSame($changed, array_values(array_intersect($changed, $new)), $event);
            } else {
                $this->assertSame($changed, $new, $event);
            }
        }
    }

    /**
     * The writers of the plugin change the revisions of what they change: a parameter, an item of a scale, a scale, a
     * context, the copy of a context.
     */
    public function test_the_writers_change_their_revisions(): void {
        $revisions = [data_revision::ITEMPARAMS, data_revision::TESTSCALES, data_revision::CATCONTEXTS];
        $changed = function (callable $writer) use ($revisions): array {
            $before = array_map(fn($r) => data_revision::token($r), $revisions);
            $writer();
            $after = array_map(fn($r) => data_revision::token($r), $revisions);
            return array_values(array_intersect_key($revisions, array_diff_assoc($after, $before)));
        };
        $this->assertSame([data_revision::ITEMPARAMS, data_revision::TESTSCALES], $changed(
            fn() => model_item_param::get($this->paramid)->set_difficulty(1.25)->save()
        ), 'A parameter.');
        $this->assertSame([data_revision::ITEMPARAMS, data_revision::TESTSCALES], $changed(
            fn() => catscale::add_or_update_testitem_to_scale($this->scaleids[1], 802)
        ), 'An item added to a scale.');
        $this->assertSame([data_revision::ITEMPARAMS, data_revision::TESTSCALES], $changed(
            fn() => catscale::remove_testitem_from_scale($this->scaleids[1], 802)
        ), 'An item removed from a scale.');
        $this->assertSame([data_revision::ITEMPARAMS, data_revision::TESTSCALES], $changed(
            fn() => dataapi::invalidate_catscale_caches($this->scaleids[1])
        ), 'A scale created, changed or deleted.');
        $this->assertSame([data_revision::CATCONTEXTS], $changed(
            fn() => catcontext::load_from_db($this->othercontextid)->save_or_update((object) ['name' => 'Renamed'])
        ), 'A context.');
        $this->assertSame([data_revision::ITEMPARAMS, data_revision::TESTSCALES], $changed(
            fn() => (new \local_catquiz\catquiz())->create_items_in_new_context($this->othercontextid, $this->contextid)
        ), 'The items of a context copied into another.');
    }
}
