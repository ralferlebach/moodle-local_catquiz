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
use cache;
use local_catquiz\local\pool_revision;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/catquiz/lib.php');
require_once($CFG->dirroot . '/local/catquiz/tests/fixtures/concurrent_processes.php');

/**
 * One loader per missing pool, in real processes against the shared store (issues #180 and #179).
 *
 * Every test forks processes with database connections of their own; they meet the shared cache store of the site
 * (the file store in the CI) and the locks of the database. Where the order of two processes matters, it is set by
 * barriers - files a process writes and the other one waits for -, never by a sleep. What each process did comes
 * from catscale::$poolstats: the reason of the miss, the time waited, the second read, the loads, whether the pool
 * was published. With CATQUIZ_TEST_ARTIFACTS set, each test writes them to a JSON file there (the CI keeps it).
 *
 * The parent never reads the pool through the cache: its static acceleration would be copied into the processes it
 * forks. It reads the store directly.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversMethod(catscale::class, 'get_testitems')]
#[\PHPUnit\Framework\Attributes\CoversMethod(pool_revision::class, 'of')]
final class pool_single_flight_test extends advanced_testcase {
    use \local_catquiz_concurrent_processes;

    /** @var int A CAT context that covers now. */
    private int $contextid;

    /** @var int[] Root scales, each with a pool of its own. */
    private array $scaleids = [];

    /** @var int[][] The question ids of the pool of each scale. */
    private array $questionids = [];

    /**
     * Three root scales with four questions each in a CAT context, committed - the processes read them with their
     * own connections. The caches of the pools and their revisions are empty.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->require_concurrent_processes();
        $this->preventResetByRollback();
        $this->setAdminUser();
        $this->contextid = (int) $DB->insert_record('local_catquiz_catcontext', (object) [
            'name' => 'Single-flight context', 'description' => '', 'descriptionformat' => FORMAT_HTML,
            'starttimestamp' => time() - 1000, 'endtimestamp' => time() + 10000,
            'timecreated' => time(), 'timemodified' => time(), 'usermodified' => 0,
        ]);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        for ($s = 0; $s < 3; $s++) {
            $scaleid = (int) $DB->insert_record('local_catquiz_catscales', (object) [
                'parentid' => 0, 'name' => "Scale $s", 'contextid' => $this->contextid,
                'timecreated' => time(), 'timemodified' => time(),
            ]);
            $this->scaleids[] = $scaleid;
            for ($i = 0; $i < 4; $i++) {
                $question = $generator->create_question('truefalse', null, ['category' => $category->id]);
                $DB->insert_record('local_catquiz_items', (object) [
                    'componentid' => $question->id, 'componentname' => 'question', 'catscaleid' => $scaleid,
                    'contextid' => $this->contextid, 'status' => LOCAL_CATQUIZ_TESTITEM_STATUS_ACTIVE,
                ]);
                $this->questionids[$s][] = (int) $question->id;
            }
            sort($this->questionids[$s]);
        }
        $this->reset_seams();
        cache::make('local_catquiz', 'runtimepool')->purge();
        pool_revision::cache()->purge();
    }

    /**
     * Resets the seams.
     */
    protected function tearDown(): void {
        $this->reset_seams();
        parent::tearDown();
    }

    /**
     * The seams and settings of the loader as in production.
     */
    private function reset_seams(): void {
        catscale::$beforeload = null;
        catscale::$afterload = null;
        catscale::$beforeread = null;
        catscale::$publish = null;
        catscale::$now = null;
        catscale::$poolstats = [];
        catscale::$poollocktimeout = 60;
        catscale::$poolloadattempts = 3;
        pool_revision::$beforecreate = null;
        pool_revision::$locktimeout = 10;
    }

    /**
     * The work of a process: the pool of a scale as an attempt reads it, and what the loader did.
     *
     * @param int $scale index of the scale
     * @return array ids of the pool, stats
     */
    private function read_pool(int $scale): array {
        catscale::$poolstats = [];
        $pool = (new catscale($this->scaleids[$scale]))->get_testitems($this->contextid, false);
        $ids = array_map('intval', array_keys($pool));
        sort($ids);
        return ['ids' => $ids, 'stats' => catscale::$poolstats];
    }

    /**
     * The work of a process: the pool of a scale with the difficulty of each question, and what the loader did.
     *
     * @param int $scale
     * @return array
     */
    private function read_pool_rows(int $scale): array {
        catscale::$poolstats = [];
        $pool = (new catscale($this->scaleids[$scale]))->get_testitems($this->contextid, false);
        $ids = array_map('intval', array_keys($pool));
        sort($ids);
        return [
            'ids' => $ids,
            'difficulty' => array_map(fn($row) => $row->difficulty ?? null, $pool),
            'stats' => catscale::$poolstats,
        ];
    }

    /**
     * The pool of a scale as the store holds it - read from the store, past the static acceleration of this process.
     *
     * @param int $scale
     * @param string|null $key a key of the pool; default: the one of now
     * @return array|false
     */
    private function stored(int $scale, ?string $key = null) {
        $poolcache = cache::make('local_catquiz', 'runtimepool');
        $key = $key ?? catscale::pool_key($this->contextid, false, $this->scaleids[$scale], []);
        $store = (new \ReflectionMethod($poolcache, 'get_store'))->invoke($poolcache);
        $parsed = (new \ReflectionMethod($poolcache, 'parse_key'))->invoke($poolcache, $key);
        $data = $store->get($parsed);
        if ($data instanceof \core_cache\ttl_wrapper) {
            return $data->has_expired() ? false : $data->data;
        }
        return $data;
    }

    /**
     * Lets the pool of a scale expire in the store, as its lifetime of 600 s does: the entry stays, its time is over.
     *
     * @param int $scale
     */
    private function expire(int $scale): void {
        $this->expire_key(catscale::pool_key($this->contextid, false, $this->scaleids[$scale], []));
        $this->assertFalse($this->stored($scale), 'Expired.');
    }

    /**
     * Lets an entry of the store of the pools expire, as its lifetime of 600 s does.
     *
     * @param string $key
     */
    private function expire_key(string $key): void {
        $poolcache = cache::make('local_catquiz', 'runtimepool');
        $store = (new \ReflectionMethod($poolcache, 'get_store'))->invoke($poolcache);
        $parsed = (new \ReflectionMethod($poolcache, 'parse_key'))->invoke($poolcache, $key);
        $data = $store->get($parsed);
        $this->assertNotFalse($data, 'The entry is in the store before it expires.');
        if ($data instanceof \core_cache\ttl_wrapper) {
            // A store without a lifetime of its own: the cache keeps it with the data.
            $this->assertTrue($store->set($parsed, new \core_cache\ttl_wrapper($data->data, -10)));
        } else {
            // The file store keeps the lifetime itself, by the time of the file (Moodle 5.x).
            $this->assertInstanceOf(\cachestore_file::class, $store);
            $file = (new \ReflectionMethod($store, 'file_path_for_key'))->invoke($store, $parsed);
            $this->assertTrue(touch($file, \core_cache\cache::now() - 700));
            clearstatcache();
            $this->reset_store_index($store);
        }
    }

    /**
     * Forgets the times of the files the file store keeps in memory for this process (its "keys" index), so that it
     * reads the time of the file again.
     *
     * @param \cachestore_file $store
     */
    private function reset_store_index($store): void {
        if (property_exists($store, 'keys')) {
            $property = new \ReflectionProperty($store, 'keys');
            $property->setValue($store, []);
        }
    }

    /**
     * The answers of the processes: none failed unless allowed, and their stats in one list.
     *
     * @param array $answers
     * @param bool $errorsallowed
     * @return array[] stats of all processes, each with the number of its process
     */
    private function stats_of(array $answers, bool $errorsallowed = false): array {
        $all = [];
        foreach ($answers as $i => $answer) {
            if (!$errorsallowed) {
                $this->assertArrayNotHasKey('error', $answer, "Process $i: " . ($answer['error'] ?? ''));
            }
            foreach ($answer['ok']['stats'] ?? [] as $stat) {
                $all[] = ['process' => $i] + $stat;
            }
        }
        return $all;
    }

    /**
     * The loads per pool scope and revision.
     *
     * @param array[] $stats
     * @return int[] "scope/revision" => loads
     */
    private static function loads(array $stats): array {
        $loads = [];
        foreach ($stats as $stat) {
            $key = $stat['scope'] . '/' . $stat['revision'];
            $loads[$key] = ($loads[$key] ?? 0) + (int) $stat['loads'];
        }
        return $loads;
    }

    /**
     * Writes what the processes did to the directory CATQUIZ_TEST_ARTIFACTS, if set.
     *
     * @param string $name
     * @param array $data
     */
    private static function artifact(string $name, array $data): void {
        $dir = getenv('CATQUIZ_TEST_ARTIFACTS');
        if (!$dir) {
            return;
        }
        @mkdir($dir, 0777, true);
        file_put_contents("$dir/pool-single-flight-$name.json", json_encode($data, JSON_PRETTY_PRINT));
    }

    /**
     * Two and thirty processes.
     *
     * @return array
     */
    public static function processes(): array {
        return ['2 processes' => [2], '30 processes' => [30]];
    }

    /**
     * #180 DoD1: the processes meet the store of the site, each through a connection of its own (re-audit 04.12.2026:
     * the Redis variant of these tests). With CATQUIZ_EXPECT_CACHESTORE set (the CI cell of a store), that store and no
     * other: a run that fell back to the file store would not pass for the Redis evidence.
     */
    public function test_the_processes_meet_the_store_of_the_site(): void {
        $store = self::store_of('runtimepool');
        $expected = getenv('CATQUIZ_EXPECT_CACHESTORE');
        if ($expected !== false && $expected !== '') {
            $this->assertSame('cachestore_' . $expected, $store);
        }
        $results = $this->at_the_same_time(2, function (int $i): array {
            $cache = cache::make('local_catquiz', 'runtimepool');
            $cache->set('storeprobe' . $i, $i);
            return [self::store_of('runtimepool'), $cache->get('storeprobe' . (1 - $i))];
        });
        foreach ($results as $i => $result) {
            $this->assertArrayNotHasKey('error', $result, "Process $i: " . ($result['error'] ?? ''));
            $this->assertSame($store, $result['ok'][0], "Process $i uses another store.");
        }
        // What one process wrote, the other one can read - one shared store (the second may have read before the first wrote).
        $shared = cache::make('local_catquiz', 'runtimepool');
        $this->assertSame([0, 1], [$shared->get('storeprobe0'), $shared->get('storeprobe1')]);
        $shared->purge();
    }

    /**
     * The class of the store behind a cache of this plugin.
     *
     * @param string $area
     * @return string
     */
    private static function store_of(string $area): string {
        $cache = cache::make('local_catquiz', $area);
        $method = new \ReflectionMethod($cache, 'get_store');
        return get_class($method->invoke($cache));
    }

    /**
     * #180 AK1, DoD1: processes that miss the same pool at the same instant build it once; the others wait and read it
     * from the store. RED before: every process that missed loaded the pool itself (CLARA: 30 loads in one wave).
     *
     * @param int $n
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('processes')]
    public function test_a_cold_miss_of_many_processes_loads_once(int $n): void {
        $answers = $this->at_the_same_time($n, fn(int $i) => $this->read_pool(0));
        $stats = $this->stats_of($answers);
        self::artifact("cold-$n", $stats);
        foreach ($answers as $i => $answer) {
            $this->assertSame($this->questionids[0], $answer['ok']['ids'], "Process $i reads the whole pool.");
        }
        $loads = self::loads($stats);
        $this->assertSame(1, array_sum($loads), 'One load for all: ' . json_encode($stats));
        $this->assertCount(1, $loads, 'One scope, one revision.');
        $this->assertCount(1, array_filter($stats, fn($s) => $s['published']), 'Published once.');
        foreach ($stats as $stat) {
            if (!$stat['loads']) {
                $this->assertSame('hit', $stat['recheck'], 'Who did not load read the pool after the lock.');
            }
        }
        $this->assertNotFalse($this->stored(0), 'The pool is in the store.');
    }

    /**
     * #180 DoD1: two waves of 30 processes, each after the lifetime of the pool ran out - one load per wave, and the
     * reason of the miss says so. RED before: 30 loads per wave.
     */
    public function test_two_expiry_waves_load_once_each(): void {
        $first = $this->stats_of($this->at_the_same_time(30, fn(int $i) => $this->read_pool(0)));
        $this->assertSame(1, array_sum(self::loads($first)), 'Wave 1: ' . json_encode($first));
        $this->expire(0);
        $second = $this->stats_of($this->at_the_same_time(30, fn(int $i) => $this->read_pool(0)));
        self::artifact('expiry-waves', ['wave1' => $first, 'wave2' => $second]);
        $this->assertSame(1, array_sum(self::loads($second)), 'Wave 2: ' . json_encode($second));
        foreach ($second as $stat) {
            $this->assertSame('evicted_or_expired', $stat['reason'], 'The pool of this revision ran out.');
        }
        $this->assertNotFalse($this->stored(0));
    }

    /**
     * #180 AK4 (re-audit 02.12.2026): a real expiry takes the pool and the record of its revisions together - both have
     * the lifetime of the store. The reason of the miss says what can be known: cold_or_expired, not cold. A pool gone
     * alone (an eviction) still says evicted_or_expired. RED before: a real expiry was reported as cold.
     */
    public function test_a_real_expiry_is_not_reported_as_cold(): void {
        // Each read in a process of its own: no static acceleration of this process in between.
        $first = $this->stats_of($this->at_the_same_time(1, fn(int $i) => $this->read_pool(0)));
        $this->assertSame(1, array_sum(self::loads($first)));
        $this->assertSame('cold_or_expired', $first[0]['reason'], 'Never built: not told apart from expired.');

        $this->expire(0);
        $this->expire_key('last_' . catscale::pool_base_key($this->contextid, false, $this->scaleids[0], []));
        $again = $this->stats_of($this->at_the_same_time(1, fn(int $i) => $this->read_pool(0)));
        $this->assertSame(1, array_sum(self::loads($again)));
        $this->assertSame('cold_or_expired', $again[0]['reason'], 'Pool and record ran out together.');

        $this->expire(0);
        $evicted = $this->stats_of($this->at_the_same_time(1, fn(int $i) => $this->read_pool(0)));
        $this->assertSame('evicted_or_expired', $evicted[0]['reason'], 'The pool alone is gone.');
    }

    /**
     * #180 AK1, DoD1: several pools at the same time - one load per pool, and the loads run side by side: no global
     * lock. The loader of each pool waits under its lock until the loaders of the other two are under theirs; with
     * one lock for all, they would never meet (the barrier would time out).
     */
    public function test_several_pools_load_once_each_and_side_by_side(): void {
        $answers = $this->at_the_same_time(30, function (int $i) {
            $scale = $i % 3;
            catscale::$beforeload = function () use ($scale) {
                $this->signal("loading-$scale");
                foreach ([0, 1, 2] as $other) {
                    if (!$this->wait_for("loading-$other")) {
                        throw new \coding_exception("The loader of pool $other never started beside the one of $scale.");
                    }
                }
            };
            return $this->read_pool($scale);
        });
        $stats = $this->stats_of($answers);
        self::artifact('several-scopes', $stats);
        foreach ($answers as $i => $answer) {
            $this->assertSame($this->questionids[$i % 3], $answer['ok']['ids'], "Process $i reads the pool of its scale.");
        }
        $loads = self::loads($stats);
        $this->assertCount(3, $loads, 'Three scopes.');
        $this->assertSame([1, 1, 1], array_values($loads), 'One load per scope: ' . json_encode($stats));
    }

    /**
     * #180 AK2: the loader fails. Nothing is published, its request gets the error - never an empty pool -, the lock
     * is released and the next request in line loads the pool once.
     */
    public function test_a_failed_load_publishes_nothing_and_the_next_one_loads(): void {
        $answers = $this->at_the_same_time(10, function (int $i) {
            catscale::$beforeload = function () {
                if ($this->first('thrown')) {
                    throw new \moodle_exception('generalexceptionmessage', 'error', '', 'loader failed');
                }
            };
            try {
                return $this->read_pool(0);
            } catch (\moodle_exception $e) {
                return ['ids' => null, 'failure' => get_class($e), 'stats' => catscale::$poolstats];
            }
        });
        $stats = $this->stats_of($answers);
        self::artifact('loader-failure', $stats);
        $failed = array_filter($answers, fn($a) => isset($a['ok']['failure']));
        $this->assertCount(1, $failed, 'One request gets the failure: ' . json_encode($answers));
        foreach ($answers as $i => $answer) {
            if (!isset($answer['ok']['failure'])) {
                $this->assertSame($this->questionids[0], $answer['ok']['ids'], "Process $i: the whole pool, not an empty one.");
            }
        }
        $outcomes = array_count_values(array_map(fn($s) => (string) $s['outcome'], $stats));
        $failures = array_filter(
            array_keys($outcomes),
            fn($o) => str_starts_with($o, 'load failed: ') && str_ends_with($o, 'moodle_exception')
        );
        $this->assertCount(1, $failures, json_encode($stats));
        $this->assertSame(1, $outcomes[reset($failures)], json_encode($stats));
        $this->assertSame(1, $outcomes['built and published'] ?? 0, 'The next one in line loads once: ' . json_encode($stats));
        $this->assertSame(2, array_sum(self::loads($stats)), 'The failed load and the one after it, no more.');
        $this->assertSame($this->questionids[0], array_map('intval', array_keys($this->stored(0))));
    }

    /**
     * #180 AK1/AK2 (re-audit 30.11.2026 evening): the items change while the pool is loaded - after the query, before the
     * revision is compared: a parameter gets another difficulty, an item is set inactive, as the writers of the plugin do
     * it, with their new revision. The loader neither publishes nor returns that pool - its rows are of before the change
     * -, it loads again under the key of now and publishes the pool of after the change. The second request computed its
     * key before the change and waited for the lock; under the lock it reads the new pool. The order, by barriers.
     * RED before: the loader returned the pool of before the change to its request (not published).
     */
    public function test_a_change_of_the_items_during_the_load_is_loaded_again(): void {
        global $DB;
        $changed = $this->questionids[0][0];
        $inactive = $this->questionids[0][1];
        $answers = $this->at_the_same_time(2, function (int $i) use ($changed, $inactive) {
            global $DB;
            if ($i === 0) {
                catscale::$afterload = function (array $stat) use ($changed, $inactive) {
                    global $DB;
                    if (!$this->first('changed')) {
                        return;
                    }
                    file_put_contents($this->barriers() . '/old-key', $stat['revision']);
                    $this->signal('loading');
                    $this->wait_for('second-has-key');
                    $item = $DB->get_record('local_catquiz_items', ['componentid' => $changed, 'catscaleid' => $this->scaleids[0]]);
                    $paramid = $DB->insert_record('local_catquiz_itemparams', (object) [
                        'itemid' => $item->id, 'componentid' => $changed, 'componentname' => 'question',
                        'contextid' => $this->contextid, 'model' => 'rasch', 'difficulty' => 1.75,
                        'status' => LOCAL_CATQUIZ_STATUS_UPDATED_MANUALLY,
                        'usable' => 1, 'timecreated' => time(), 'timemodified' => time(),
                    ]);
                    $DB->set_field('local_catquiz_items', 'activeparamid', $paramid, ['id' => $item->id]);
                    $DB->set_field('local_catquiz_items', 'status', LOCAL_CATQUIZ_TESTITEM_STATUS_INACTIVE, [
                        'componentid' => $inactive, 'catscaleid' => $this->scaleids[0],
                    ]);
                    pool_revision::params_changed($this->contextid, [$this->scaleids[0]]);
                };
                return $this->read_pool_rows(0);
            }
            $this->wait_for('loading');
            catscale::$beforeread = function (string $key) {
                catscale::$beforeread = null;
                file_put_contents($this->barriers() . '/second-key', substr(sha1($key), 0, 12));
                $this->signal('second-has-key');
            };
            return $this->read_pool_rows(0);
        });
        $stats = $this->stats_of($answers);
        self::artifact('items-changed-during-load', $stats);
        $old = file_get_contents($this->barriers() . '/old-key');
        $this->assertSame($old, file_get_contents($this->barriers() . '/second-key'), 'Both asked for the revision before.');
        $expected = array_values(array_diff($this->questionids[0], [$inactive]));
        foreach ($answers as $i => $answer) {
            $this->assertSame($expected, $answer['ok']['ids'], "Process $i: the pool of after the change, no inactive item.");
            $this->assertEqualsWithDelta(1.75, (float) $answer['ok']['difficulty'][$changed], 1e-9, "Process $i: new parameter.");
        }
        $loader = $answers[0]['ok']['stats'][0];
        $this->assertSame(2, $loader['loads'], 'Loaded again after the change: ' . json_encode($stats));
        $this->assertTrue($loader['published']);
        $this->assertSame('built and published', $loader['outcome']);
        $this->assertNotSame($old, $loader['revision'], 'Published for the revision of after the change.');
        $next = $answers[1]['ok']['stats'][0];
        $this->assertSame(0, $next['loads'], 'The second request reads the new pool under the lock.');
        $this->assertSame('hit', $next['recheck']);
        $stored = $this->stored(0);
        $this->assertNotFalse($stored);
        $this->assertEqualsWithDelta(1.75, (float) $stored[$changed]->difficulty, 1e-9);
        $this->assertArrayNotHasKey($inactive, $stored);
    }

    /**
     * #180 AK2 (re-audit 30.11.2026 evening): the revision changes during every load. After poolloadattempts loads the
     * request fails with poolunstable - a technical error, no regular stop, no pool of mixed revisions -, and nothing
     * is published. RED before: the first pool loaded was returned.
     */
    public function test_a_pool_whose_revision_keeps_changing_fails_after_bounded_loads(): void {
        catscale::$afterload = fn() => pool_revision::scale_changed($this->scaleids[0]);
        catscale::$poolstats = [];
        try {
            (new catscale($this->scaleids[0]))->get_testitems($this->contextid, false);
            $this->fail('poolunstable expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('poolunstable', $e->errorcode);
        }
        $stat = catscale::$poolstats[0];
        $this->assertSame(3, $stat['loads']);
        $this->assertFalse($stat['published']);
        $this->assertSame('revision kept changing', $stat['outcome']);
        catscale::$afterload = null;
        $this->assertFalse($this->stored(0), 'Nothing published.');
    }

    /**
     * #180 AK2/AK3 (re-audit 30.11.2026 evening): the store fails to take the pool - it answers false, or it throws. The
     * request gets its pool (it is of one revision), nothing counts as published, the record of the revisions stays
     * untouched; the next request loads again and publishes. RED before: published was set whatever set() answered,
     * and the record of the revisions was written for a pool that was not there.
     *
     * @param string $fault
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['false'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['exception'])]
    public function test_a_store_that_fails_to_take_the_pool_publishes_nothing(string $fault): void {
        catscale::$publish = fn() => $fault === 'false' ? false : throw new \coding_exception('store down');
        catscale::$poolstats = [];
        $pool = (new catscale($this->scaleids[0]))->get_testitems($this->contextid, false);
        $ids = array_map('intval', array_keys($pool));
        sort($ids);
        $this->assertSame($this->questionids[0], $ids, 'The request has its pool.');
        $stat = catscale::$poolstats[0];
        $this->assertFalse($stat['published'], json_encode($stat));
        $this->assertStringStartsWith('write failed: ', $stat['outcome']);
        $this->assertFalse($this->stored(0), 'Not in the store.');
        catscale::$publish = null;
        catscale::$poolstats = [];
        (new catscale($this->scaleids[0]))->get_testitems($this->contextid, false);
        $stat = catscale::$poolstats[0];
        $this->assertSame('cold_or_expired', $stat['reason'], 'No revision recorded for a pool not there.');
        $this->assertSame(1, $stat['loads']);
        $this->assertTrue($stat['published']);
        $this->assertNotFalse($this->stored(0));
    }

    /**
     * #180 AK2: no lock within the time: the request reads the store once more and, with the pool still missing, fails
     * with locktimeout - no load without the lock, no empty pool.
     */
    public function test_a_request_without_the_lock_in_time_fails_and_loads_nothing(): void {
        $answers = $this->at_the_same_time(2, function (int $i) {
            if ($i === 0) {
                catscale::$beforeload = function () {
                    $this->signal('holding');
                    $this->wait_for('gave-up');
                };
                return $this->read_pool(0);
            }
            $this->wait_for('holding');
            catscale::$poollocktimeout = 1;
            try {
                return $this->read_pool(0);
            } finally {
                $this->signal('gave-up');
            }
        });
        $this->assertArrayNotHasKey('error', $answers[0], $answers[0]['error'] ?? '');
        $this->assertSame($this->questionids[0], $answers[0]['ok']['ids']);
        $this->assertArrayHasKey('error', $answers[1], 'The second request fails: ' . json_encode($answers[1]));
        $this->assertStringContainsString('moodle_exception', $answers[1]['error']);
        $this->assertStringContainsString(get_string('locktimeout', 'local_catquiz'), $answers[1]['error']);
    }

    /**
     * #180 AK2/AK3 (re-audit 30.11.2026 evening): a request waits for the lock in vain while the revision changes and
     * the pool of the new revision lands in the store. After the timeout it reads the pool of now - computed again, not
     * the key of before its wait. RED before: it read the key of before, missed, and failed with locktimeout.
     */
    public function test_after_a_lock_timeout_the_pool_of_now_is_read(): void {
        $answers = $this->at_the_same_time(2, function (int $i) {
            if ($i === 0) {
                catscale::$beforeload = function () {
                    if (!$this->first('holder')) {
                        return;
                    }
                    $this->signal('holding');
                    $this->wait_for('waiting');
                    // The revision changes, and the pool of the new one lands in the store (built here, under the lock
                    // this process holds already - the locks of the site are re-entrant in one connection).
                    pool_revision::scale_changed($this->scaleids[0]);
                    (new catscale($this->scaleids[0]))->get_testitems($this->contextid, false);
                    $this->signal('new-pool-stored');
                    $this->wait_for('gave-up');
                };
                return $this->read_pool(0);
            }
            $this->wait_for('holding');
            catscale::$poollocktimeout = 2;
            catscale::$beforeread = function () {
                catscale::$beforeread = null;
                $this->signal('waiting');
            };
            catscale::$poolstats = [];
            try {
                $pool = (new catscale($this->scaleids[0]))->get_testitems($this->contextid, false);
                $ids = array_map('intval', array_keys($pool));
                sort($ids);
                $stored = is_file($this->barriers() . '/new-pool-stored');
                return ['ids' => $ids, 'stats' => catscale::$poolstats, 'stored' => $stored];
            } finally {
                $this->signal('gave-up');
            }
        });
        $this->assertArrayNotHasKey('error', $answers[1], $answers[1]['error'] ?? '');
        $this->assertTrue($answers[1]['ok']['stored'], 'The pool of the new revision was in the store before the timeout.');
        $this->assertSame($this->questionids[0], $answers[1]['ok']['ids'], 'The pool of now, read after the timeout.');
        $this->assertSame('read after lock timeout', $answers[1]['ok']['stats'][0]['outcome']);
        $this->assertSame(0, $answers[1]['ok']['stats'][0]['loads']);
    }

    /**
     * #180 AK1/AK2 (re-audit 30.11.2026 evening): the tokens of the revisions are missing (after a purge), and another
     * process holds the lock of the tokens. A request that cannot take it in time writes nothing and fails with
     * locktimeout; the holder then changes the revision of a scale, as a writer does. That token is not written over:
     * the next request creates only the tokens still missing. RED before: the request wrote its own tokens without the
     * lock.
     */
    public function test_missing_tokens_are_not_written_without_their_lock(): void {
        $root = 'r' . $this->scaleids[0];
        $answers = $this->at_the_same_time(2, function (int $i) {
            if ($i === 0) {
                $lock = \core\lock\lock_config::get_lock_factory('local_catquiz')->get_lock('runtimepoolrevision', 10);
                $this->signal('holding');
                $this->wait_for('tried');
                pool_revision::scale_changed($this->scaleids[0]);
                $lock->release();
                return pool_revision::cache()->get('r' . $this->scaleids[0]);
            }
            $this->wait_for('holding');
            pool_revision::$locktimeout = 1;
            try {
                pool_revision::of($this->contextid, $this->scaleids[0]);
                $result = 'no failure';
            } catch (\moodle_exception $e) {
                $result = $e->errorcode;
            }
            $tokens = pool_revision::cache()->get_many(['g', 'c' . $this->contextid]);
            $this->signal('tried');
            return [$result, $tokens];
        });
        $this->assertArrayNotHasKey('error', $answers[0], $answers[0]['error'] ?? '');
        $this->assertArrayNotHasKey('error', $answers[1], $answers[1]['error'] ?? '');
        [$result, $tokens] = $answers[1]['ok'];
        $this->assertSame('locktimeout', $result);
        $this->assertSame(['g' => false, 'c' . $this->contextid => false], $tokens, 'Nothing written without the lock.');
        $bumped = $answers[0]['ok'];
        $this->assertIsString($bumped);
        $revision = pool_revision::of($this->contextid, $this->scaleids[0]);
        $this->assertStringContainsString($bumped, $revision, 'The token of the writer stays.');
        $this->assertSame($bumped, pool_revision::cache()->get($root));
    }

    /**
     * #179 DoD1 (re-audit 30.11.2026 evening): a reader that computed the key of a revision reads that pool while
     * another process changes the pool once or three times and builds each new pool. The pool of the reader is still
     * there: a replaced pool stays catscale::$revisiongrace seconds, whatever the number of changes. Two real
     * processes, the order by barriers. RED before: after two changes the pool was gone, the reader missed it.
     *
     * @param int $changes
     */
    #[\PHPUnit\Framework\Attributes\TestWith([1])]
    #[\PHPUnit\Framework\Attributes\TestWith([3])]
    public function test_a_reader_of_an_old_revision_while_a_writer_changes_the_pool(int $changes): void {
        $this->at_the_same_time(1, fn(int $i) => $this->read_pool(0));
        $answers = $this->at_the_same_time(2, function (int $i) use ($changes) {
            if ($i === 0) {
                catscale::$beforeread = function (string $key) {
                    catscale::$beforeread = null;
                    file_put_contents($this->barriers() . '/reader-key', $key);
                    $this->signal('reader-has-key');
                    $this->wait_for('writer-done');
                };
                return $this->read_pool(0);
            }
            $this->wait_for('reader-has-key');
            for ($c = 0; $c < $changes; $c++) {
                pool_revision::scale_changed($this->scaleids[0]);
                $this->read_pool(0);
            }
            $this->signal('writer-done');
            return ['ids' => [], 'stats' => []];
        });
        $this->stats_of($answers);
        $this->assertSame($this->questionids[0], $answers[0]['ok']['ids'], 'The reader gets the whole pool.');
        $readerkey = file_get_contents($this->barriers() . '/reader-key');
        $stats = $answers[0]['ok']['stats'];
        self::artifact("reader-writer-$changes", ['reader' => $stats]);
        $this->assertSame([], $stats, 'The pool of the reader is still there: no miss, no load.');
        $this->assertNotFalse($this->stored(0, $readerkey));
    }

    /**
     * #179 DoD1, #180 AK3: the shared pool holds nothing of a person - always checked, never only when the pool happens
     * to be in the store. Ten persons, each with a question seen, read the pool at the same time.
     */
    public function test_the_shared_pool_holds_nothing_of_a_person(): void {
        $users = [];
        for ($i = 0; $i < 10; $i++) {
            $users[$i] = $this->getDataGenerator()->create_user();
        }
        $answers = $this->at_the_same_time(10, function (int $i) use ($users) {
            $this->setUser($users[$i]);
            // A statistic of this person for one question, as the selection writes it.
            catscale::$poolstats = [];
            $pool = (new catscale($this->scaleids[0]))->get_testitems($this->contextid, false);
            $question = $pool[$this->questionids[0][$i % 4]];
            $question->userlastattempttime = 1000 + $i;
            catscale::update_testitem($this->contextid, $question, $this->scaleids[0]);
            $pool = (new catscale($this->scaleids[0]))->get_testitems($this->contextid, false);
            return [
                'ids' => array_map('intval', array_keys($pool)),
                'stats' => catscale::$poolstats,
                'seen' => $pool[$this->questionids[0][$i % 4]]->userlastattempttime,
                'others' => array_values(array_filter(
                    array_map(fn($row) => $row->userlastattempttime, $pool),
                    fn($v) => $v !== null && $v !== 1000 + $i
                )),
            ];
        });
        $this->stats_of($answers);
        foreach ($answers as $i => $answer) {
            $this->assertSame(1000 + $i, $answer['ok']['seen'], "Process $i sees its own statistic.");
            $this->assertSame([], $answer['ok']['others'], "Process $i sees nothing of another person.");
        }
        $stored = $this->stored(0);
        $this->assertNotFalse($stored, 'The pool is in the store: the check below always runs.');
        $this->assertCount(4, $stored);
        foreach ($stored as $row) {
            $this->assertNull($row->userid ?? null, 'Nothing of a person in the shared pool.');
            $this->assertNull($row->userattempts ?? null, 'Nothing of a person in the shared pool.');
            $this->assertNull($row->userlastattempttime ?? null, 'Nothing of a person in the shared pool.');
        }
    }

    /**
     * #180 AK1: two processes that both find the revision tokens missing - after a purge - get the same tokens, the ones
     * in the store: they compute the same key and build one pool. The two meet, by barriers, after both found the tokens
     * missing and before either writes. RED before: each wrote tokens of its own, the last writer won, and the other
     * one built a pool under a key nobody else computed.
     */
    public function test_missing_revision_tokens_are_created_once_for_all(): void {
        $answers = $this->at_the_same_time(2, function (int $i) {
            pool_revision::$beforecreate = function () use ($i) {
                pool_revision::$beforecreate = null;
                $this->signal("missing-$i");
                $this->wait_for('missing-' . (1 - $i));
            };
            return pool_revision::of($this->contextid, $this->scaleids[0]);
        });
        $this->assertArrayNotHasKey('error', $answers[0], $answers[0]['error'] ?? '');
        $this->assertArrayNotHasKey('error', $answers[1], $answers[1]['error'] ?? '');
        $this->assertSame($answers[0]['ok'], $answers[1]['ok'], 'One set of tokens for both.');
        $this->assertSame($answers[0]['ok'], pool_revision::of($this->contextid, $this->scaleids[0]), 'The ones in the store.');
    }
}
