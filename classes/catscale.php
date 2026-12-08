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

/**
 * Entities Class to display list of entity records.
 *
 * @package local_catquiz
 * @author Thomas Winkler
 * @copyright 2021 Wunderbyte GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquiz;

use cache;
use cache_helper;
use dml_exception;
use html_writer;
use local_catquiz\event\testitem_deleted;
use local_catquiz\event\testitemactivitystatus_updated;
use local_catquiz\event\testiteminscale_added;
use local_catquiz\event\testiteminscale_updated;
use local_catquiz\local\result;
use local_catquiz\local\status;
use local_catquiz\local\attempt_cache;
use context_system;
use Exception;
use local_catquiz\data\dataapi;
use local_catquiz\local\model\model_item_param_list;
use local_catquiz\local\model\model_model;
use local_catquiz\local\model\model_strategy;
use local_catquiz\local\monitoring\timeline;
use local_catquiz\output\catscales;
use moodle_exception;
use moodle_url;
use stdClass;
use local_catquiz\local\itemparam_validity;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/local/catquiz/lib.php');

/**
 * Class catquiz
 *
 * @author Georg Maißer
 * @copyright 2024 Wunderbyte GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class catscale {
    /** @var string Session key of the generation of the question statistics of a person (issue #146). */
    private const STATS_GENERATION_KEY = 'userquestionstatsgeneration';

    /** @var int Seconds a request waits for the loader of a missing pool (issue #180), then it reads once more. */
    public static int $poollocktimeout = 60;

    /**
     * @var int Loads of a pool in one request while its revision keeps changing during the load (issue #180, re-audit
     * 30.11.2026 evening); then the request fails with poolunstable - never a pool of mixed revisions.
     */
    public static int $poolloadattempts = 3;

    /**
     * @var int Seconds the pool of a revision stays after a newer one replaced it (issue #179): a reader that computed its
     * key before the change reads it within this time, whatever the number of changes meanwhile.
     */
    public static int $revisiongrace = 60;

    /** @var int Pools of replaced revisions kept per pool at most, within the grace too (memory budget, issue #179). */
    public static int $maxoldrevisions = 8;

    /**
     * @var string What the key of a dropped pool holds (issue #179, re-audit 02.12.2026): never a pool. A dropped pool
     * is not deleted - its key is written over with this mark, as the store writes (the file store: a temporary file
     * renamed over the old one), so that nothing is unlinked under a reader. A reader that reads it has a miss.
     */
    public const REPLACED = 'catquiz:pool-replaced';

    /**
     * @var array Counts of the retention of replaced pools in this process (issue #179): marked, markfailed (the mark
     * could not be written - the pool stays until its lifetime, retried with the next change), recordfailed (the record
     * of the revisions could not be written), replacedread (a reader read a mark).
     */
    public static array $revisionstats = ['marked' => 0, 'markfailed' => 0, 'recordfailed' => 0, 'replacedread' => 0];

    /** @var int|null Test seam (issue #179): the time of the retention of revisions; null: time(). */
    public static ?int $now = null;

    /**
     * Test seam (issue #180): called instead of the write of a pool to the store, with the store, key and pool; its
     * result is the result of the write (false, or an exception, as a store may give).
     * @var \Closure|null
     */
    public static ?\Closure $publish = null;

    /** @var int Rows the last query of a pool returned, before one row per question (issue #180 AK4). */
    private static int $lastqueryrows = 0;

    /** @var array[] What the loads of pools in this request did (issue #180): see load_pool_once(). */
    public static array $poolstats = [];

    /**
     * Test seam (issue #180): called under the lock of the pool, after the second read missed, before the load. A
     * failure there is a failure of the load.
     * @var \Closure|null
     */
    public static ?\Closure $beforeload = null;

    /**
     * Test seam (issue #180): called under the lock after the query of the pool, before the revision is compared - where
     * a change of the items lands during the load.
     * @var \Closure|null
     */
    public static ?\Closure $afterload = null;

    /**
     * Test seam (issues #179, #180): called with the key of the pool after it was computed, before the store is read -
     * where a request that computed the key of a revision reads the pool while another one changes it.
     * @var \Closure|null
     */
    public static ?\Closure $beforeread = null;

    /**
     *
     * @var stdClass $catscale.
     */
    public ?stdClass $catscale = null;

    /**
     *
     * @var ?int $catscaleid.
     */
    public ?int $catscaleid = null;

    /**
     * Catscale constructor.
     *
     * @param int $catscaleid
     */
    public function __construct(int $catscaleid) {

        $catscale = self::return_catscale_object($catscaleid);
        $this->catscale = $catscale;
        $this->catscaleid = $catscaleid;
    }

    /**
     * Static function to return catscale object.
     *
     * @param int $catscaleid
     * @return stdClass|null
     */
    public static function return_catscale_object(int $catscaleid) {
        global $DB;
        $cache = cache::make('local_catquiz', 'catscales');
        if ($catscale = $cache->get($catscaleid)) {
            return $catscale;
        }
        $catscale = $DB->get_record('local_catquiz_catscales', ['id' => $catscaleid]);
        if (! $catscale) {
            throw new \Exception(sprintf('Could not find a scale with ID %s', $catscaleid));
        }
        $cache->set($catscaleid, $catscale);
        return $catscale;
    }

    /**
     * Static function to return catscale object.
     *
     * @param string $catscalename
     * @return stdClass|null
     */
    public static function return_catscale_by_name(string $catscalename) {
        global $DB;
        $catscale = $DB->get_record('local_catquiz_catscales', ['name' => $catscalename]) ?: null;
        return $catscale;
    }

    /**
     * Static function to return array with key catscaleid and value link to catscale.
     *
     * @param int $componentid
     * @param string $componentname
     * @param bool $returnlink
     * @return array
     */
    public static function return_catscaleids_and_links_for_testitemitem(
        int $componentid,
        string $componentname = "question",
        bool $returnlink = false
    ) {
        global $DB;

        $sql = "SELECT catscaleid
        FROM {local_catquiz_items}
        WHERE componentid = :componentid
        AND componentname = :componentname";
        $catscaleids = $DB->get_fieldset_sql($sql, [
            'componentid' => $componentid,
            'componentname' => $componentname,
        ]);
        if ($returnlink) {
            $returndata = [];
            foreach ($catscaleids as $catscaleid) {
                $returndata[$catscaleid] = self::get_link_to_catscale($catscaleid);
            }
            return $returndata;
        } else {
            return $catscaleids;
        }
    }

    /**
     * Returns the contextid associated with a catscale.
     *
     * If a catscale does not have a contextid, it returns the contextid of the
     * ancestor scale that has one.
     *
     * @param int $catscaleid
     * @return int|false
     */
    public static function get_context_id(int $catscaleid): int {
        try {
            $catscale = self::return_catscale_object($catscaleid);
            if ($catscale->contextid) {
                return $catscale->contextid;
            }
            if ($catscale->parentid === 0) {
                return catquiz::get_default_context_id();
            }
            return self::get_context_id($catscale->parentid);
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Whether a stored bound is set: a number, 0 included.
     *
     * @param mixed $bound
     * @return bool
     */
    private static function is_set($bound): bool {
        return is_numeric($bound);
    }

    /**
     * Returns the minscalevalue and maxscalevalue of ability associated with a catscale.
     *
     * This returns the values of the main ancestor scale.
     *
     * @param int $catscaleid
     * @return array
     */
    public function get_ability_range(int $catscaleid = 0): array {
        if (empty($catscaleid)) {
            $catscaleid = $this->catscaleid;
        }
        $catscale = self::return_catscale_object($catscaleid);
        // A bound of 0 is a bound (mod_adaptivequiz issue #14): the check used to be a truthiness
        // test, which sent a numeric 0 to the default range. Only bounds that are not set fall
        // back. Bounds that are set but form no range (upper <= lower) are returned as they are:
        // replacing them with the default would hide a configuration error that has to stop
        // grading, not be graded on a range nobody chose.
        if ($catscale->parentid == 0 && self::is_set($catscale->minscalevalue) && self::is_set($catscale->maxscalevalue)) {
            return [
                'minscalevalue' => $catscale->minscalevalue,
                'maxscalevalue' => $catscale->maxscalevalue,
            ];
        }
        if ($catscale->parentid == 0) {
            return [
                'minscalevalue' => LOCAL_CATQUIZ_PERSONABILITY_LOWER_LIMIT,
                'maxscalevalue' => LOCAL_CATQUIZ_PERSONABILITY_UPPER_LIMIT,
            ];
        }
        return $this->get_ability_range($catscale->parentid);
    }

    /**
     * Adds or updates attribution of question to scale.
     *
     * @param int $catscaleid
     * @param int $testitemid
     * @param int $status // Just to check if status is changed, we make a nonsense default.
     * @param string $component
     * @param bool $overridecatscale // When true, an item already assigned to a catscale of the same tree will be updated.
     *
     * @return mixed
     *
     */
    public static function add_or_update_testitem_to_scale(
        int $catscaleid,
        int $testitemid,
        int $status = LOCAL_CATQUIZ_TESTITEM_STATUS_UNDEFINED,
        string $component = 'question',
        bool $overridecatscale = false
    ) {
        // Issue #179 AK1 (C179c): the change and its revisions in one transaction - committed together or not at all.
        $change = function () use ($catscaleid, $testitemid, $status, $component, $overridecatscale) {
            global $DB;
            $context = context_system::instance();

            $searchparams = [
                'componentid' => $testitemid,
                'componentname' => $component,
                'catscaleid' => $catscaleid,
            ];
            if ($overridecatscale) {
                unset($searchparams['catscaleid']);
            }

            // Check if status is changed.
            $statuschanged = false;
            if ($status == LOCAL_CATQUIZ_TESTITEM_STATUS_UNDEFINED) {
                $status = LOCAL_CATQUIZ_TESTITEM_STATUS_ACTIVE;
            } else {
                $statuschanged = true;
            }

            $data = $searchparams;
            $data['status'] = $status;

            // We need the default context for the events that will be triggered.
            $catcontext = catquiz::get_default_context_id();

            // The item belongs to the context of its scale. Without, the item of the scale was not found in it: the
            // page of the item failed, and a context change of the scale passed over it (issues #82, #148).
            $scalecontextid = (int) self::get_context_id($catscaleid);

            if ($record = $DB->get_record('local_catquiz_items', $searchparams)) {
                // Right now, there is nothing to do, as we don't have more data.
                $id = $record->id;
                $data['id'] = $id;
                if ($overridecatscale) {
                    $data['catscaleid'] = $catscaleid;
                }
                if (empty($record->contextid) && $scalecontextid) {
                    $data['contextid'] = $scalecontextid;
                }
                $DB->update_record('local_catquiz_items', (object)$data);

                if ($statuschanged) {
                    // Trigger status changed event.
                    $event = testitemactivitystatus_updated::create([
                        'objectid' => $testitemid,
                        'context' => $context,
                        'other' => [
                            'activitystatus' => $status,
                            'testitemid' => $testitemid,
                            'catscaleid' => $catscaleid,
                            'context' => $catcontext,
                            'component' => $component,
                        ],
                        ]);
                    $event->trigger();
                }

                // Trigger general testitem updated event.
                $event = testiteminscale_updated::create([
                    'objectid' => $testitemid,
                    'context' => $context,
                    'other' => [
                        'catscaleid' => $catscaleid,
                        'testitemid' => $testitemid,
                        'context' => $catcontext,
                        'component' => $component,
                    ],
                    ]);
                $event->trigger();
            } else {
                // We won't allow an item to be assigned to both a scale and its sub- or parent-scale.
                if (
                    self::is_assigned_to_parent_scale($catscaleid, $testitemid)
                    || self::is_assigned_to_subscale($catscaleid, $testitemid)
                ) {
                        return result::err(status::ERROR_TESTITEM_ALREADY_IN_RELATED_SCALE, $testitemid);
                }

                $now = time();
                $data['timemodified'] = $now;
                $data['timecreated'] = $now;
                if ($scalecontextid) {
                    $data['contextid'] = $scalecontextid;
                }
                $id = $DB->insert_record('local_catquiz_items', (object)$data);

                // Trigger event.
                $event = testiteminscale_added::create([
                    'objectid' => $testitemid,
                    'context' => $context,
                    'other' => [
                        'testitemid' => $testitemid,
                        'catscaleid' => $catscaleid,
                        'context' => $catcontext,
                        'component' => $component,
                    ],
                    ]);
                $event->trigger();
            }
            // Issue #146: the pools of this scale's root, no others.
            \local_catquiz\local\pool_revision::purge_others('changesintestitems');
            \local_catquiz\local\pool_revision::scale_changed($catscaleid);
            return result::ok($id);
        };
        return \local_catquiz\local\data_revision::atomic($change);
    }

    /**
     * Check is assigned to parent scale.
     *
     * @param mixed $catscaleid
     * @param int $testitemid
     *
     * @return bool
     *
     */
    public static function is_assigned_to_parent_scale($catscaleid, int $testitemid): bool {
        $ancestorids = self::get_ancestors($catscaleid);
        if (empty($ancestorids)) {
            return false;
        }

        global $DB;
        [$insql, $inparams] = $DB->get_in_or_equal($ancestorids, SQL_PARAMS_NAMED, 'ctx');
        $records = $DB->get_records_sql(
            <<<SQL
                SELECT *
                FROM {local_catquiz_items}
                WHERE componentid = :testitemid AND catscaleid $insql
            SQL,
            array_merge($inparams, ['testitemid' => $testitemid])
        );
        return !empty($records);
    }

    /**
     * Check is assigned to subscale.
     *
     * @param mixed $catscaleid
     * @param int $testitemid
     *
     * @return bool
     *
     */
    public static function is_assigned_to_subscale($catscaleid, int $testitemid): bool {
        $childids = self::get_subscale_ids($catscaleid);
        if (empty($childids)) {
            return false;
        }

        global $DB;
        [$insql, $inparams] = $DB->get_in_or_equal($childids, SQL_PARAMS_NAMED, 'ctx');
        $records = $DB->get_records_sql(
            <<<SQL
                SELECT *
                FROM {local_catquiz_items}
                WHERE componentid = :testitemid AND catscaleid $insql
            SQL,
            array_merge($inparams, ['testitemid' => $testitemid])
        );
        return !empty($records);
    }

    /**
     * Removes attribution of question to scale.
     *
     * @param int $catscaleid
     * @param int $testidemid
     * @param string $component
     *
     * @return void
     *
     */
    public static function remove_testitem_from_scale(int $catscaleid, int $testidemid, string $component = 'question') {
        // Issue #179 AK1 (C179c): the change and its revisions in one transaction - committed together or not at all.
        \local_catquiz\local\data_revision::atomic(function () use ($catscaleid, $testidemid, $component) {
            global $DB;

            $data = [
                'componentid' => $testidemid,
                'componentname' => $component,
                'catscaleid' => $catscaleid,
            ];

            $DB->delete_records('local_catquiz_items', $data);
            unset($data['catscaleid']);
            $DB->delete_records('local_catquiz_itemparams', $data);

            // Trigger testitem deleted event.
            $event = testitem_deleted::create([
                'objectid' => $testidemid,
                'context' => context_system::instance(),
                'other' => [
                    'componentid' => $testidemid,
                    'catscaleid' => $catscaleid,
                    'componentname' => $component,
                ],
            ]);
            $event->trigger();

            // Issue #146: the pools of this scale's root, no others.
            \local_catquiz\local\pool_revision::purge_others('changesintestitems');
            \local_catquiz\local\pool_revision::scale_changed($catscaleid);
        });
    }

    /**
     * Returns the testitems for this scale and all the subscales.
     *
     * @param int $contextid
     * @param bool $includesubscales
     * @param string|null $orderby If given, sort items by that field
     * @param array $selectedsubscales Ids of subscales to be treated
     *
     * @return array
     *
     */
    public function get_testitems(
        int $contextid,
        bool $includesubscales = false,
        ?string $orderby = null,
        array $selectedsubscales = []
    ): array {

        if (empty($this->catscale)) {
            return [];
        }

        /* Issue #146: the pool is the same for everybody - items, parameters, usage in the CAT context - and
           is kept in an application cache of its own, invalidated by the events of items, parameters and
           scales. What depends on the person - when they last saw a question, how often - is added from a
           small table per person in the session ({@see self::user_question_stats()}). Before, the hydrated
           pool sat in the session cache, was written back whole for every question, and every attempt
           start purged it - with the progress and feedback of any other open attempt of the session. */
        $poolkey = self::pool_key($contextid, $includesubscales, (int) $this->catscale->id, $selectedsubscales);
        $poolcache = cache::make('local_catquiz', 'runtimepool');
        $lastkey = 'last_' . self::pool_base_key($contextid, $includesubscales, (int) $this->catscale->id, $selectedsubscales);
        if (self::$beforeread !== null) {
            (self::$beforeread)($poolkey);
        }
        // Issue #136: whether the pool came from the cache, and what a miss costs.
        timeline::start('pool:cache_lookup');
        $read = $poolcache->get($poolkey);
        $testitems = self::pool_of($read);
        timeline::stop('pool:cache_lookup', [
            'pool_cache' => $testitems !== false ? 'hit' : ($read === self::REPLACED ? 'replaced' : 'miss'),
            'pool_items' => $testitems !== false ? count($testitems) : 0,
        ]);

        if ($testitems === false) {
            // Issue #180: one loader per pool, not one per request that missed it (single-flight).
            $testitems = $this->load_pool_once($poolcache, $contextid, $includesubscales, $selectedsubscales, $poolkey, $lastkey);
        }
        $testitems = self::order_pool($testitems, $orderby);

        global $USER;
        $stats = self::user_question_stats((int) $USER->id);
        foreach ($testitems as $id => $item) {
            $seen = $stats[$id] ?? null;
            $item->userid = $seen ? (int) $USER->id : null;
            $item->userattempts = $seen ? $seen[0] : null;
            $item->userlastattempttime = $seen ? $seen[1] : null;
        }
        return $testitems;
    }

    /**
     * A pool in the order asked for (issue #147), the same with a cold and a warm cache.
     *
     * Without an order: by question id. With one: by that field ascending - numbers as numbers -, rows without
     * a value (a pilot without difficulty) last, equal values by question id. The SQL order it replaces put
     * NULL last on PostgreSQL and first on MariaDB, and left ties to the database.
     *
     * @param array $testitems Keyed by question id.
     * @param string|null $orderby A field of the rows, e.g. difficulty.
     * @return array Keyed by question id.
     */
    public static function order_pool(array $testitems, ?string $orderby): array {
        if ($orderby === null || $orderby === '') {
            ksort($testitems, SORT_NUMERIC);
            return $testitems;
        }
        $field = trim(preg_replace('/\s+(ASC|DESC)$/i', '', $orderby));
        uksort($testitems, function ($a, $b) use ($testitems, $field): int {
            $va = $testitems[$a]->$field ?? null;
            $vb = $testitems[$b]->$field ?? null;
            $nulla = $va === null || $va === '';
            $nullb = $vb === null || $vb === '';
            if ($nulla !== $nullb) {
                return $nulla ? 1 : -1;
            }
            if (!$nulla) {
                $cmp = is_numeric($va) && is_numeric($vb) ? ((float) $va <=> (float) $vb) : strcmp((string) $va, (string) $vb);
                if ($cmp !== 0) {
                    return $cmp;
                }
            }
            return (int) $a <=> (int) $b;
        });
        return $testitems;
    }

    /**
     * Issue #180: builds a missing pool once per pool and revision, whatever the number of requests that miss it at
     * the same time (single-flight), and publishes it only for the revision it was built for.
     *
     * The contract (doc/issue-180-single-flight.md):
     * - One lock per pool scope (the pool key without its revision, `runtimepool_<sha1 of the base key>`), from the
     *   lock factory of the site (advisory locks on PostgreSQL and MariaDB). No global lock: other pools are built
     *   at the same time.
     * - Under the lock the key is computed again - the revision may have changed while the request waited - and the
     *   shared store is read again: whoever waited reads the pool the first one built and loads nothing.
     * - The revision is compared before and after the load. When it changed during the load, the pool may hold rows
     *   of before and after the change: it is neither published nor returned, the pool is loaded again under the key
     *   of now - at most $poolloadattempts loads; then the request fails with poolunstable (re-audit 30.11.2026
     *   evening; before, the request used that pool).
     * - A failure of the load publishes nothing; the lock is released, the next request in line loads. The request
     *   gets the exception, never an empty pool.
     * - The write to the store can fail (false or an exception): the request gets its pool - it is of one revision -,
     *   nothing is recorded as published, the record of the revisions is not touched; the next request loads again.
     * - No lock within $poollocktimeout seconds: the key is computed again and the store read once more; if the pool
     *   is still missing, the request fails with locktimeout. No load without the lock - that would be the stampede.
     * - Lock order: item administration (host), settings of a test (#178), this lock, the lock of the revision
     *   tokens (pool_revision). Under a lock only a later one is taken.
     * - The record of the revisions (keep_revisions(), #179) is written under the same lock.
     *
     * What happened is in self::$poolstats (per request, for tests and the trace): scope and revision as short
     * hashes, the reason of the miss, the time waited for the lock, the result of the second read, loads, whether
     * the pool was published, rows of the query and of the pool - no data of a person.
     *
     * @param \cache $poolcache
     * @param int $contextid
     * @param bool $includesubscales
     * @param array $selectedsubscales
     * @param string $poolkey the key that missed
     * @param string $lastkey the record of the revisions of this pool
     * @return array the pool, by question id
     */
    private function load_pool_once(
        \cache $poolcache,
        int $contextid,
        bool $includesubscales,
        array $selectedsubscales,
        string $poolkey,
        string $lastkey
    ): array {
        $stat = [
            'scope' => substr(sha1($lastkey), 0, 12),
            'revision' => substr(sha1($poolkey), 0, 12),
            'reason' => self::miss_reason($poolcache, $lastkey, $poolkey),
            'lockwait_ms' => 0.0,
            'recheck' => null,
            'loads' => 0,
            'published' => false,
            'outcome' => null,
        ];
        $keyofnow = fn(): string => self::pool_key($contextid, $includesubscales, (int) $this->catscale->id, $selectedsubscales);
        timeline::start('pool:single_flight');
        try {
            $start = hrtime(true);
            try {
                $lock = \core\lock\lock_config::get_lock_factory('local_catquiz')
                    ->get_lock('runtimepool_' . sha1($lastkey), self::$poollocktimeout);
            } catch (\Throwable $e) {
                $stat['outcome'] = 'lock failed: ' . get_class($e);
                throw $e;
            } finally {
                $stat['lockwait_ms'] = round((hrtime(true) - $start) / 1e6, 1);
            }
            if (!$lock) {
                // The revision may have changed while this request waited: the key of now, not the one of before.
                $poolkey = $keyofnow();
                $stat['revision'] = substr(sha1($poolkey), 0, 12);
                $testitems = self::pool_of($poolcache->get($poolkey));
                $stat['recheck'] = $testitems !== false ? 'hit' : 'miss';
                if ($testitems !== false) {
                    $stat['outcome'] = 'read after lock timeout';
                    return $testitems;
                }
                $stat['outcome'] = 'lock timeout';
                throw new moodle_exception('locktimeout', 'local_catquiz');
            }
            try {
                return $this->load_under_lock(
                    $poolcache,
                    $keyofnow,
                    $contextid,
                    $includesubscales,
                    $selectedsubscales,
                    $lastkey,
                    $stat
                );
            } catch (\Throwable $e) {
                $stat['outcome'] = $stat['outcome'] ?? 'load failed: ' . get_class($e);
                throw $e;
            } finally {
                $lock->release();
            }
        } finally {
            // The last 100 per process: a long run (cron, CLI) does not collect them without end.
            self::$poolstats = array_slice(array_merge(self::$poolstats, [$stat]), -100);
            timeline::stop('pool:single_flight', [
                'pool_scope' => $stat['scope'],
                'pool_revision' => $stat['revision'],
                'pool_miss_reason' => $stat['reason'],
                'pool_lockwait_ms' => $stat['lockwait_ms'],
                'pool_recheck' => (string) $stat['recheck'],
                'pool_loads' => $stat['loads'],
                'pool_published' => $stat['published'],
                'pool_query_rows' => $stat['queryrows'] ?? 0,
                'pool_rows' => $stat['rows'] ?? 0,
                'pool_bytes' => $stat['bytes'] ?? 0,
            ]);
        }
    }

    /**
     * The part of load_pool_once() under the lock: second read, load, comparison of the revision, publication.
     *
     * @param \cache $poolcache
     * @param \Closure $keyofnow the key of the pool for the revision of now
     * @param int $contextid
     * @param bool $includesubscales
     * @param array $selectedsubscales
     * @param string $lastkey
     * @param array $stat
     * @return array
     */
    private function load_under_lock(
        \cache $poolcache,
        \Closure $keyofnow,
        int $contextid,
        bool $includesubscales,
        array $selectedsubscales,
        string $lastkey,
        array &$stat
    ): array {
        for ($attempt = 1; $attempt <= max(1, self::$poolloadattempts); $attempt++) {
            $stat['outcome'] = null;
            // The revision may have changed while this request waited, or during the load before: the key of now.
            $poolkey = $keyofnow();
            $stat['revision'] = substr(sha1($poolkey), 0, 12);
            $testitems = self::pool_of($poolcache->get($poolkey));
            if ($attempt === 1) {
                $stat['recheck'] = $testitems !== false ? 'hit' : 'miss';
            }
            if ($testitems !== false) {
                $stat['outcome'] = $attempt === 1 ? 'built by another request' : 'built by another request after a change';
                return $testitems;
            }
            $stat['loads']++;
            if (self::$beforeload !== null) {
                (self::$beforeload)($stat);
            }
            // Issue #147: the cached pool is canonical - by question id - whatever order the first caller asked
            // for; the order is applied by the caller, on every return.
            $testitems = $this->load_pool($contextid, $includesubscales, null, $selectedsubscales);
            ksort($testitems, SORT_NUMERIC);
            if (self::$afterload !== null) {
                (self::$afterload)($stat);
            }
            $stat['queryrows'] = self::$lastqueryrows;
            $stat['rows'] = count($testitems);
            if (timeline::enabled()) {
                // The size of the pool serialized by PHP, as a store holds it - only when the trace is on.
                $stat['bytes'] = strlen(serialize($testitems));
            }
            if ($keyofnow() !== $poolkey) {
                // Rows of before and after a change, maybe: neither published nor returned; loaded again.
                $stat['outcome'] = 'revision changed during the load';
                continue;
            }
            $written = self::write_pool($poolcache, $poolkey, $testitems, $stat);
            if ($written) {
                // Issue #146/#179: the record of the revisions, under the lock; the replaced pools stay for a while.
                self::keep_revisions($poolcache, $lastkey, $poolkey);
            }
            $stat['published'] = $written;
            $stat['outcome'] = $written ? 'built and published' : $stat['outcome'];
            return $testitems;
        }
        $stat['outcome'] = 'revision kept changing';
        throw new moodle_exception('poolunstable', 'local_catquiz');
    }

    /**
     * Writes a pool to the store; whether it is there afterwards (issue #180). A store that answers false or throws
     * leaves the pool unpublished - the request has it, the next one loads again.
     *
     * @param \cache $poolcache
     * @param string $poolkey
     * @param array $testitems
     * @param array $stat
     * @return bool
     */
    private static function write_pool(\cache $poolcache, string $poolkey, array $testitems, array &$stat): bool {
        try {
            $written = timeline::span(
                'pool:cache_write',
                fn() => self::$publish !== null
                    ? (self::$publish)($poolcache, $poolkey, $testitems)
                    : $poolcache->set($poolkey, $testitems),
                ['pool_items' => count($testitems)]
            );
        } catch (\Throwable $e) {
            $stat['outcome'] = 'write failed: ' . get_class($e);
            return false;
        }
        if ($written !== true) {
            $stat['outcome'] = 'write failed: the store answered false';
            return false;
        }
        return true;
    }

    /**
     * Why a pool was not in the store (issue #180): cold_or_expired (no record of the revisions of this scope: no pool
     * built yet, or built and gone with its record - the record lives in the same store with the same TTL, so a real
     * expiry and a first build are not told apart; re-audit 02.12.2026, before: 'cold'), revision (the pool of another
     * revision is the newest one), evicted_or_expired (the record says the pool of this revision was built, and the
     * pool is gone).
     *
     * @param \cache $poolcache
     * @param string $lastkey
     * @param string $poolkey
     * @return string
     */
    private static function miss_reason(\cache $poolcache, string $lastkey, string $poolkey): string {
        $current = self::read_revisions($poolcache, $lastkey)['current'];
        if (!is_string($current)) {
            return 'cold_or_expired';
        }
        return $current === $poolkey ? 'evicted_or_expired' : 'revision';
    }

    /**
     * The record of the revisions of a pool (`last_<base key>`): the current key and the keys it replaced, each with
     * the time it was replaced. Older records - the current key alone (until 2026112800), [before, current] (until
     * 2026113001) - are read as such, a replaced key as replaced now.
     *
     * @param \cache $poolcache
     * @param string $lastkey
     * @return array ['current' => string|null, 'old' => [key => time replaced]]
     */
    private static function read_revisions(\cache $poolcache, string $lastkey): array {
        $record = $poolcache->get($lastkey);
        if (is_string($record)) {
            $record = ['current' => $record, 'old' => []];
        } else if (is_array($record) && array_key_exists('current', $record) && is_array($record['old'] ?? null)) {
            $record = ['current' => $record['current'], 'old' => $record['old']];
        } else if (is_array($record) && count($record) === 2 && array_key_exists(1, $record)) {
            [$before, $current] = $record;
            $record = ['current' => $current, 'old' => is_string($before) ? [$before => self::$now ?? time()] : []];
        } else {
            $record = ['current' => null, 'old' => []];
        }
        /* Issue #179 (re-audit 01.12.2026, faults of the metadata): the record is data of the store, not trusted. Only
           keys of pools of this scope count - a key of another scope is never deleted from here -, and a time is a
           number. A time that was no number broke the retention with a TypeError, and with it the load of the pool.
           What is dropped from the record is not deleted: it goes with its lifetime in the store. */
        $prefix = substr($lastkey, strlen('last_')) . '_';
        $own = fn($key): bool => is_string($key) && str_starts_with($key, $prefix);
        $old = [];
        foreach ($record['old'] as $key => $replaced) {
            if ($own((string) $key) && is_numeric($replaced)) {
                $old[(string) $key] = (int) $replaced;
            }
        }
        return ['current' => $own($record['current']) ? $record['current'] : null, 'old' => $old];
    }

    /**
     * Issue #179 (re-audit 30.11.2026 evening): records a new revision of a pool and drops replaced pools by a contract
     * of lifetime, not by their number.
     *
     * - The pool of a replaced revision stays $revisiongrace seconds after it was replaced, whatever the number of
     *   changes meanwhile: a request that computed its key before a change reads that pool within this time. Before,
     *   the pool two revisions back was dropped at once - two quick changes could delete it between the check of the
     *   file and its opening in a request that was reading it (cachestore_file::get()).
     * - At most $maxoldrevisions replaced pools per pool (the budget of the store): beyond, the oldest go, within the
     *   grace too - a request that waited longer than $maxoldrevisions changes misses, and builds the pool of now
     *   under the lock (load_pool_once()). No data of another revision.
     * - A pool that goes is written over with the mark REPLACED, not deleted (re-audit 02.12.2026): no file is
     *   unlinked under a reader, also not one that waited longer than the grace or than $maxoldrevisions changes - it
     *   reads the mark, a miss. The budget in bytes holds: a mark is a few bytes.
     * - Every pool goes at the latest with its lifetime in the store (600 s).
     * - Written under the lock of the pool scope only; readers take no lock.
     *
     * @param \cache $poolcache
     * @param string $lastkey
     * @param string $poolkey the pool just written
     */
    private static function keep_revisions(\cache $poolcache, string $lastkey, string $poolkey): void {
        $record = self::read_revisions($poolcache, $lastkey);
        if ($record['current'] === $poolkey) {
            return;
        }
        $now = self::$now ?? time();
        $old = $record['old'];
        if (is_string($record['current'])) {
            $old[$record['current']] = $now;
        }
        unset($old[$poolkey]);
        asort($old);
        foreach ($old as $key => $replaced) {
            if ($now - $replaced > self::$revisiongrace || count($old) > max(0, self::$maxoldrevisions)) {
                // Re-audit 02.12.2026: written over with a mark, not deleted - nothing is unlinked under a reader
                // that found the file of the pool, however long ago it computed its key. A mark that could not be
                // written stays in the record and is tried again with the next change; the pool goes at the latest
                // with its lifetime.
                if (self::store_write($poolcache, $key, self::REPLACED)) {
                    self::$revisionstats['marked']++;
                    unset($old[$key]);
                } else {
                    self::$revisionstats['markfailed']++;
                    debugging('local_catquiz: a replaced runtime pool could not be marked; it stays until its lifetime '
                        . '(retried with the next change).', DEBUG_DEVELOPER);
                }
            }
        }
        if (!self::store_write($poolcache, $lastkey, ['current' => $poolkey, 'old' => $old])) {
            // The pools replaced with this step are not in the record: they stay until their lifetime (600 s).
            self::$revisionstats['recordfailed']++;
            debugging('local_catquiz: the record of the runtime pool revisions could not be written; replaced pools stay '
                . 'until their lifetime.', DEBUG_DEVELOPER);
        }
    }

    /**
     * Writes to the store; whether it took the value (a store that answers false or throws did not).
     *
     * @param \cache $poolcache
     * @param string $key
     * @param mixed $value
     * @return bool
     */
    private static function store_write(\cache $poolcache, string $key, $value): bool {
        try {
            return (bool) $poolcache->set($key, $value);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * A pool as read from the store, or false: the mark of a dropped pool (REPLACED) and anything that is no pool are a
     * miss (issue #179).
     *
     * @param mixed $read
     * @return array|false
     */
    private static function pool_of($read) {
        if (is_array($read)) {
            return $read;
        }
        if ($read === self::REPLACED) {
            self::$revisionstats['replacedread']++;
        }
        return false;
    }

    /**
     * The key of a runtime pool (issue #146): CAT context, scale, whether with subscales, which subscales - and the
     * revision of the pool.
     *
     * Nothing of a person or a session is part of the pool - it is the same for everybody who plays it. The revision
     * (pool_revision::of()) changes with the items, parameters and scales the pool is built from, and only with
     * those; the scales of the pool tree are part of it, so a scale moved or deleted changes the key of every pool
     * it left or joined.
     *
     * @param int $contextid
     * @param bool $includesubscales
     * @param int $catscaleid
     * @param array $selectedsubscales
     * @return string
     */
    public static function pool_key(int $contextid, bool $includesubscales, int $catscaleid, array $selectedsubscales): string {
        $tree = [$catscaleid];
        if ($includesubscales) {
            $tree = array_merge($tree, $selectedsubscales ?: self::get_subscale_ids($catscaleid));
        }
        $tree = array_map('intval', $tree);
        sort($tree);
        $parents = self::hierarchy()['parent'];
        $root = $catscaleid;
        for ($guard = 0; !empty($parents[$root]) && $guard < 1000; $guard++) {
            $root = (int) $parents[$root];
        }
        return sprintf(
            '%s_%s_%s',
            self::pool_base_key($contextid, $includesubscales, $catscaleid, $selectedsubscales),
            hash('crc32b', implode('_', $tree)),
            substr(sha1(\local_catquiz\local\pool_revision::of($contextid, $root)), 0, 16)
        );
    }

    /**
     * The part of a pool key without the revision: which pool, whatever its revision.
     *
     * @param int $contextid
     * @param bool $includesubscales
     * @param int $catscaleid
     * @param array $selectedsubscales
     * @return string
     */
    public static function pool_base_key(
        int $contextid,
        bool $includesubscales,
        int $catscaleid,
        array $selectedsubscales
    ): string {
        $selected = array_map('intval', $selectedsubscales);
        sort($selected);
        return sprintf(
            'pool_%d_%d_%d_%s',
            $contextid,
            $includesubscales ? 1 : 0,
            $catscaleid,
            $selected ? hash('crc32b', implode('_', $selected)) : 'all'
        );
    }

    /**
     * Reads a runtime pool from the database, without the statistics of a person.
     *
     * @param int $contextid
     * @param bool $includesubscales
     * @param string|null $orderby
     * @param array $selectedsubscales
     * @return array Rows keyed by question id.
     */
    private function load_pool(int $contextid, bool $includesubscales, ?string $orderby, array $selectedsubscales): array {
        global $DB;
        $scaleids = [$this->catscale->id];
        if ($includesubscales) {
            // Subscales ids for checked subscale boxes.
            $subscaleids = !empty($selectedsubscales) ? $selectedsubscales : self::get_subscale_ids($this->catscale->id);
            $scaleids = array_merge($scaleids, $subscaleids);
        }

        // Issue #26: the runtime pool is cached per scale and context, and the cache
        // holds the hydrated rows. The manager interface needs the question, category
        // and scale names; the selection does not - it works on ids, scale ids and
        // item parameters. Leaving them out of this path takes 36 % off a payload
        // that measured 206 MB at 250.000 items.
        // Issue #146: without a person (user id 0) - their statistics are added per request.
        [$select, $from, $where, , $params] = catquiz::return_sql_for_catscalequestions(
            $scaleids,
            $contextid,
            [],
            0,
            $orderby,
            null,
            true,
            // Issue #82: hidden and draft questions and items deactivated in their scale are not played.
            true
        );

        $sql = "SELECT $select FROM $from WHERE $where";

        // Issue #104: one entry per question, by a fixed rule. A question can be in two sibling scales;
        // the query then has a row per scale, both with the question id first, and get_records_sql()
        // kept one of them at random (and reported the duplicate). The selection plays a question once,
        // so it gets one row - the one of the scale the question was assigned to first, the lowest item id.
        // Issue #180 AK4: the execution of the query and the hydration of its rows apart, inside the span as before.
        $pool = timeline::span(
            'pool:query',
            function () use ($DB, $sql, $params): array {
                $rows = timeline::span('pool:query_execute', fn() => $DB->get_recordset_sql($sql, $params));
                return timeline::span('pool:query_hydrate', fn() => self::one_row_per_question($rows));
            },
            ['pool_scales' => count($scaleids)]
        );
        // Issue #157: items of the context whose reference to active parameters does not resolve were left out by the
        // query - they are neither pilots nor calibrated. Say so, once per pool built.
        \local_catquiz\local\integrity\item_param_integrity::report($contextid, $scaleids);
        // Issue #153: an item whose model is not installed cannot be selected or scored; the manager says why
        // (item_availability()).
        return model_strategy::rows_of_installed_models($pool);
    }

    /**
     * When a person last saw each question, and how often (issue #146).
     *
     * Kept in the session per person, in one small table for all pools: question id => [times seen, last
     * time]. Read from the database once per generation - a new attempt starts a new one - and kept up to
     * date with every question handed out ({@see self::update_testitem()}).
     *
     * @param int $userid
     * @return array
     */
    public static function user_question_stats(int $userid): array {
        $cache = attempt_cache::cache();
        $key = self::user_stats_key($userid);
        $stats = $cache->get($key);
        if ($stats === false) {
            $stats = timeline::span('pool:user_stats', fn() => catquiz::get_user_question_stats($userid));
            $cache->set($key, $stats);
        }
        return $stats;
    }

    /**
     * The session key of the question statistics of a person, in the current generation.
     *
     * @param int $userid
     * @return string
     */
    private static function user_stats_key(int $userid): string {
        return sprintf('userquestionstats_%d_%d', $userid, (int) attempt_cache::cache()->get(self::STATS_GENERATION_KEY));
    }

    /**
     * A new generation of the question statistics of a person: read anew from the database at their next use.
     *
     * At the start of an attempt - what other attempts showed since, also on other devices, is taken in.
     * The other open attempts of the session lose nothing: their state is not in these statistics.
     *
     * @param int $userid
     */
    public static function renew_user_question_stats(int $userid): void {
        $cache = attempt_cache::cache();
        $cache->delete(self::user_stats_key($userid));
        $cache->set(self::STATS_GENERATION_KEY, (int) $cache->get(self::STATS_GENERATION_KEY) + 1);
    }

    /**
     * The generation of the question statistics of this session (adapter #13): renew_user_question_stats() counts it up.
     *
     * @return int
     */
    public static function user_question_stats_generation(): int {
        return (int) attempt_cache::cache()->get(self::STATS_GENERATION_KEY);
    }

    /**
     * Takes back the renewal of an attempt start that was rolled back (mod_adaptivequiz #27, adapter #13) - only that
     * one: when the generation is still the one the start set, the generation before it is restored. A renewal of any
     * later request is left alone. The statistics the start dropped are read again when needed.
     *
     * @param int $generation the generation the start set
     * @return bool whether it was taken back
     */
    public static function undo_user_question_stats_renewal(int $generation): bool {
        $cache = attempt_cache::cache();
        if ($generation <= 0 || (int) $cache->get(self::STATS_GENERATION_KEY) !== $generation) {
            return false;
        }
        $cache->set(self::STATS_GENERATION_KEY, $generation - 1);
        return true;
    }

    /** @var string Issue #82: the question is played in this scale. */
    public const AVAILABILITY_ACTIVE = 'active';

    /** @var string Issue #82: deactivated in this scale only; other scales may play it. */
    public const AVAILABILITY_SCALEINACTIVE = 'scaleinactive';

    /** @var string Issue #82: hidden in the question bank - no test plays it, whatever the scale says. */
    public const AVAILABILITY_GLOBALHIDDEN = 'globalhidden';

    /** @var string Issue #82: a draft in the question bank - no test plays it until it is ready. */
    public const AVAILABILITY_GLOBALDRAFT = 'globaldraft';

    /** @var string Issue #153: the model of its parameters is not installed - no test can select or score it. */
    public const AVAILABILITY_MODELNOTINSTALLED = 'modelnotinstalled';

    /**
     * Whether a test may play a question in a scale, from both levels that hide it (issue #82).
     *
     * The question bank comes first: a hidden or draft newest version keeps the question out of every test,
     * and no scale can bring it back. The scale can only narrow further.
     *
     * Issue #153: an item whose parameters name a model that is not installed is left out of the runtime pool; the
     * manager reads why here.
     *
     * @param string|null $questionstatus Status of the newest version in the question bank.
     * @param int|string|null $testitemstatus local_catquiz_items.status in the scale.
     * @param string|null $model The model of the active parameters of the item, if it has any.
     * @return string One of the AVAILABILITY_* constants.
     */
    public static function item_availability(?string $questionstatus, $testitemstatus, ?string $model = null): string {
        if ($questionstatus === \core_question\local\bank\question_version_status::QUESTION_STATUS_DRAFT) {
            return self::AVAILABILITY_GLOBALDRAFT;
        }
        if ($questionstatus !== \core_question\local\bank\question_version_status::QUESTION_STATUS_READY) {
            return self::AVAILABILITY_GLOBALHIDDEN;
        }
        if ($model !== null && $model !== '' && !array_key_exists($model, model_strategy::get_installed_models())) {
            return self::AVAILABILITY_MODELNOTINSTALLED;
        }
        if ((int) $testitemstatus === LOCAL_CATQUIZ_TESTITEM_STATUS_INACTIVE) {
            return self::AVAILABILITY_SCALEINACTIVE;
        }
        return self::AVAILABILITY_ACTIVE;
    }

    /**
     * The questions of a list that no test may hand out now (issue #82).
     *
     * A question is out when the newest version of its bank entry is not ready - hidden or a draft - or when
     * it is gone. The runtime pool is cached, and the question bank can hide a question without any event:
     * question_delete_question() on a question in use only sets the status of its versions. So the selection
     * asks this for the question it is about to hand out - one query - and drops what it names.
     *
     * @param int[] $questionids
     * @return int[] The ids that are not available.
     */
    public static function unavailable_question_ids(array $questionids): array {
        global $DB;
        $ids = array_values(array_unique(array_filter(array_map('intval', $questionids))));
        $unavailable = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'availq');
            $params['availready'] = \core_question\local\bank\question_version_status::QUESTION_STATUS_READY;
            $ready = $DB->get_fieldset_sql(
                "SELECT qv.questionid
                   FROM {question_versions} qv
                   JOIN {question_versions} qvl ON qvl.questionbankentryid = qv.questionbankentryid
                    AND qvl.version = (SELECT MAX(qvm.version) FROM {question_versions} qvm
                                        WHERE qvm.questionbankentryid = qv.questionbankentryid)
                  WHERE qv.questionid $insql AND qvl.status = :availready",
                $params
            );
            $unavailable = array_merge($unavailable, array_diff($chunk, array_map('intval', $ready)));
        }
        return array_values($unavailable);
    }

    /**
     * The rows of the runtime pool, one per question: the row with the active parameters of the CAT context
     * (local_catquiz_items.activeparamid); without such a row, the row without parameters.
     *
     * The order of the rows is kept - the position of a question is that of its first row.
     *
     * Issue #150 (re-audit 28.10.2026): the pool of a context also holds the rows of items of other contexts that
     * have no parameters (piloting, catquiz::return_sql_for_catscalequestions()). An item of an earlier context,
     * created first, has the lower id: its row without parameters won over the row with the parameters of this
     * context, and the question counted as a pilot - in the selection and in the test information. A row with
     * parameters always has them in this context (lcipcontextid; the query admits no other), so it is taken. Only
     * between rows alike - a question in two sibling scales, both calibrated or both without parameters - the lowest
     * item id decides, so that the choice is fixed (issue #104). The selection excludes a question played once by
     * its question id (removeplayedquestions), so with every item it has.
     *
     * @param \moodle_recordset $rows Rows with the question id first and the item id as itemid.
     * @return array Rows keyed by question id.
     */
    public static function one_row_per_question(\moodle_recordset $rows): array {
        $items = [];
        $calibrated = fn($row): bool => isset($row->lcipcontextid) && $row->lcipcontextid !== '';
        self::$lastqueryrows = 0;
        foreach ($rows as $row) {
            self::$lastqueryrows++;
            $id = $row->id;
            if (
                !isset($items[$id])
                || ($calibrated($row) && !$calibrated($items[$id]))
                || ($calibrated($row) === $calibrated($items[$id]) && (int) $row->itemid < (int) $items[$id]->itemid)
            ) {
                $items[$id] = $row;
            }
        }
        $rows->close();
        return $items;
    }

    /**
     * Records that a question was handed out to a person: in their question statistics (issue #146).
     *
     * The pool itself is the same for everybody and is not changed. The parameters of the pool are no
     * longer needed and kept for the callers.
     *
     * @param int $contextid
     * @param mixed $question The question, with the time it was handed out as userlastattempttime.
     * @param mixed $catscaleid
     * @param bool $includesubscales
     * @param array $selectedsubscales
     *
     * @return void
     *
     */
    public static function update_testitem(
        int $contextid,
        $question,
        $catscaleid,
        $includesubscales = false,
        array $selectedsubscales = []
    ) {
        global $USER;
        /* Issue #146: only what changes - the person has seen the question now. Before, the whole hydrated
           pool was read and written back to the session for every question handed out. */
        $userid = (int) ($question->userid ?? 0) ?: (int) $USER->id;
        $stats = self::user_question_stats($userid);
        $seen = $stats[(int) $question->id] ?? [0, 0];
        $stats[(int) $question->id] = [
            (int) $seen[0] + 1,
            (int) ($question->userlastattempttime ?? time()),
        ];
        attempt_cache::cache()->set(self::user_stats_key($userid), $stats);
    }

    /**
     * Get all subscale IDs
     *
     * @param int|null $catscaleid
     *
     * @return array
     *
     */
    public static function get_subscale_ids(?int $catscaleid = null): array {
        if ($catscaleid === null) {
            return [];
        }
        // Issue #169: from the index of the hierarchy, built once per revision of the scales - not from all scales
        // on every call.
        return self::collect_subscale_ids($catscaleid, self::hierarchy()['children'], [$catscaleid => true]);
    }

    /**
     * The index of the scale hierarchy (issue #169): parent by scale, children by parent in the order of all scales.
     *
     * Built once per revision of the scales and kept beside them in the cache 'catscales': a change of the scales
     * purges both (event changesincatscales). The index carries the fingerprint of the list of scales it was built
     * from (ids and parents, in order) and is rebuilt when the list differs - so a rebuild of the list of scales
     * needs no deletion of the index, which raced with readers of it in other requests (CI 27.11.2026). No session
     * purge, nothing global beyond the scales themselves.
     *
     * @return array ['parent' => [id => parentid], 'children' => [parentid => [id, ...]]]
     */
    public static function hierarchy(): array {
        $cache = cache::make('local_catquiz', 'catscales');
        $scales = dataapi::get_all_catscales();
        $pairs = [];
        foreach ($scales as $scale) {
            $pairs[] = (int) $scale->id . ':' . (int) $scale->parentid;
        }
        $fingerprint = sha1(implode(',', $pairs));
        $index = $cache->get('hierarchy');
        if (is_array($index) && isset($index['parent'], $index['children']) && ($index['of'] ?? '') === $fingerprint) {
            unset($index['of']);
            return $index;
        }
        $index = ['parent' => [], 'children' => []];
        foreach ($scales as $scale) {
            $id = (int) $scale->id;
            $parent = (int) $scale->parentid;
            $index['parent'][$id] = $parent;
            $index['children'][$parent][] = $id;
        }
        $cache->set('hierarchy', $index + ['of' => $fingerprint]);
        return $index;
    }

    /**
     * The subscale ids below a scale, depth first, each followed by its own subscales (issue #169).
     *
     * @param int $parentid
     * @param array $children Ids by the id of their parent.
     * @param array $path Ids on the way down: a scale met again is a cycle.
     * @return int[]
     * @throws moodle_exception On a cycle.
     */
    private static function collect_subscale_ids(int $parentid, array $children, array $path): array {
        $result = [];
        foreach ($children[$parentid] ?? [] as $id) {
            if (isset($path[$id])) {
                self::refuse_cycle($id);
            }
            $result[] = $id;
            foreach (self::collect_subscale_ids($id, $children, $path + [$id => true]) as $sub) {
                $result[] = $sub;
            }
        }
        return $result;
    }

    /**
     * Add subscales.
     *
     * @param ?int $parentid
     * @param mixed $all
     *
     * @return array|null
     *
     */
    private static function add_subscales(?int $parentid, $all): ?array {
        if ($parentid === null) {
            return [];
        }
        // Issue #169: the children of every scale in one pass, in the order of $all; then the same depth-first
        // order as before, without searching all scales again for every node.
        $children = [];
        foreach ($all as $scale) {
            $children[intval($scale->parentid)][] = $scale;
        }
        return self::collect_subscales($parentid, $children, [$parentid => true]);
    }

    /**
     * The cycles in the scale hierarchy, for a diagnosis (issue #169).
     *
     * A cycle cannot be created through the plugin (issue #52); it can come from a direct change of the database or
     * an old import. Every walk through the hierarchy refuses it (scalecycle); this finds them all, read-only.
     *
     * @param array|null $all All scales keyed by id; null reads them.
     * @return int[][] One list of scale ids per cycle, each starting with its smallest id.
     */
    public static function find_cycles(?array $all = null): array {
        $all ??= dataapi::get_all_catscales();
        $parent = [];
        foreach ($all as $scale) {
            $parent[intval($scale->id)] = intval($scale->parentid);
        }
        $cycles = [];
        $done = [];
        foreach (array_keys($parent) as $start) {
            $onpath = [];
            $id = $start;
            while ($id !== 0 && isset($parent[$id]) && !isset($done[$id]) && !isset($onpath[$id])) {
                $onpath[$id] = count($onpath);
                $id = $parent[$id];
            }
            if ($id !== 0 && isset($onpath[$id])) {
                $cycle = array_slice(array_keys($onpath), $onpath[$id]);
                $min = array_search(min($cycle), $cycle, true);
                $cycles[] = array_merge(array_slice($cycle, $min), array_slice($cycle, 0, $min));
            }
            $done += $onpath;
        }
        return $cycles;
    }

    /**
     * Refuses a cycle met on a walk through the hierarchy (issue #169).
     *
     * Before, the walk skipped the scale it met again: the attempt went on with a hierarchy that was silently cut.
     *
     * @param int $scaleid The scale met again.
     * @throws moodle_exception Always.
     */
    private static function refuse_cycle(int $scaleid): void {
        throw new moodle_exception('scalecycle', 'local_catquiz', '', $scaleid);
    }

    /**
     * The subscales below a scale, depth first, each scale followed by its own subscales.
     *
     * @param int $parentid
     * @param array $children Scales by the id of their parent, in the order of all scales.
     * @param array $path Ids on the way down: a scale met again there is a cycle (issue #169).
     * @return array
     * @throws moodle_exception On a cycle.
     */
    private static function collect_subscales(int $parentid, array $children, array $path): array {
        $result = [];
        foreach ($children[$parentid] ?? [] as $scale) {
            $id = intval($scale->id);
            if (isset($path[$id])) {
                self::refuse_cycle($id);
            }
            $result = [...$result, $scale->id, ...self::collect_subscales($id, $children, $path + [$id => true])];
        }
        return $result;
    }

    /** Returns an array with the ids of only the next subscale of the given scale.
     *
     * @param array $catscaleids
     * @return array
     *
     */
    public static function get_next_level_subscales_ids_from_parent(array $catscaleids) {
        global $DB;
        $select = "*";
        $from = "{local_catquiz_catscales}";

        $params = [];

        [$insql, $inparams] = $DB->get_in_or_equal($catscaleids, SQL_PARAMS_NAMED);

        $where = ' parentid ' . $insql;
        $params = array_merge($params, $inparams);
        $sql = "SELECT $select FROM $from WHERE $where";
        $subscaleids = $DB->get_records_sql($sql, $params);

        return $subscaleids;
    }

    /**
     * Get IDs of parentscales.
     * The highest parent being the last value in array.
     * With return names, returnvalue is either only the scaleids (1),
     * scalenames (2) or both (3).
     *
     * @param int $catscaleid
     * @param int $returnnames
     *
     * @return array
     *
     */
    public static function get_ancestors(int $catscaleid, int $returnnames = 1) {
        // Issue #169: up the index of the hierarchy, without the list of all scales for the ids alone.
        $parent = self::hierarchy()['parent'];
        $ancestorsintarray = [];
        $seen = [$catscaleid => true];
        $id = $catscaleid;
        while (isset($parent[$id]) && $parent[$id] !== 0) {
            $id = $parent[$id];
            $ancestorsintarray[] = $id;
            if (isset($seen[$id])) {
                self::refuse_cycle($id);
            }
            $seen[$id] = true;
        }
        if ($returnnames === 1) {
            return $ancestorsintarray;
        }
        $all = dataapi::get_all_catscales();
        switch ($returnnames) {
            case 1:
                return $ancestorsintarray;
            case 2:
                return array_map(fn($a) => $all[$a]->name, $ancestorsintarray);
            case 3:
                $parentscales = array_filter($ancestorsintarray, fn($a) => $all[$a]->parentid == 0);
                return [
                    'catscalenames' => array_map(fn($a) => $all[$a]->name, $ancestorsintarray),
                    'catscaleids' => $ancestorsintarray,
                    'mainscale' => reset($parentscales),
                ];
            default:
                return $ancestorsintarray;
        }
    }

    /**
     * Add parentscales.
     *
     * @param int $scaleid
     * @param array $all
     *
     * @return array|null
     *
     */
    private static function add_parentscales(int $scaleid, array $all): ?array {
        // Issue #169: up the tree by the scale's id instead of searching all scales on every level. $all is keyed by
        // id (dataapi::get_all_catscales()); a list keyed otherwise is indexed first. A cycle is refused.
        $byid = [];
        foreach ($all as $scale) {
            $byid[intval($scale->id)] ??= $scale;
        }
        $result = [];
        $seen = [$scaleid => true];
        while (isset($byid[$scaleid]) && intval($byid[$scaleid]->parentid) !== 0) {
            $parent = $byid[$scaleid]->parentid;
            $result[] = $parent;
            $scaleid = intval($parent);
            if (isset($seen[$scaleid])) {
                self::refuse_cycle($scaleid);
            }
            $seen[$scaleid] = true;
        }
        return $result;
    }

    /**
     * Get HTML link to scale detail view.
     *
     * @param int $catscaleid
     * @param string $url
     *
     * @return string
     */
    public static function get_link_to_catscale(int $catscaleid, $url = '/local/catquiz/manage_catscales.php') {

        try {
            $catscale = self::return_catscale_object($catscaleid);
            if (!empty($catscale->name)) {
                $catscalename = $catscale->name;

                // Tab as a parameter, not as a fragment - see above.
                $url = new moodle_url($url, [
                    'tab' => 'catscales',
                    'scaleid' => $catscaleid,
                ]);
                $linktoscale = html_writer::link($url, $catscalename);

                return $linktoscale;
            }
        } catch (\Exception $e) {
            return get_string("deletedcatscale", "local_catquiz");
        }
    }

    /**
     * Get HTML link to testitem detail view.
     *
     * @param int $testitemid
     * @param int $catscaleid
     * @param int $context
     * @param string $component
     * @param string $linktext
     * @param string $url
     *
     * @return string
     */
    public static function get_link_to_testitem(
        int $testitemid,
        int $catscaleid,
        int $context,
        string $component,
        string $linktext = "",
        $url = '/local/catquiz/manage_catscales.php'
    ) {

        if (empty($linktext)) {
            $linktext = get_string('testitem', 'local_catquiz', $testitemid);
        }
        $url = new moodle_url($url);
        $url->param('id', $testitemid);
        $url->param('contextid', $context);
        $url->param('scaleid', $catscaleid);
        $url->param('component', $component);
        // Issue #32: the tab is a request parameter since #29; the anchor landed on the default tab.
        $url->param('tab', 'questions');

        $linktoscale = html_writer::link($url, $linktext);

        return $linktoscale;
    }

    /**
     * This function duplicates all the records from the old context for the new context.
     *
     * Following steps are performed for each existing local_catquiz_itemparams item parameter:
     * 1. Duplicate the item parameter
     * 2. Duplicate the local_catquiz_items item that pointed to the previous
     *    item parameter and make it point to the new item parameter via its
     *    `activeparamid` field.
     * 3. Update the duplicated item parameter so that its `itemid` field points to the duplicated item.
     *
     * @param mixed $scaleid
     * @param mixed $oldcontextid
     * @param mixed $contextid
     * @return void
     * @throws dml_exception
     */
    public static function duplicate_testitemparams_for_scale_with_new_contextid($scaleid, $oldcontextid, $contextid) {

        global $DB;

        // Make sure we don't do unnecessary work.
        if ($oldcontextid == $contextid) {
            return;
        }

        $scaleids = self::get_subscale_ids($scaleid);
        $scaleids[] = $scaleid;
        [$inorequal, $params] = $DB->get_in_or_equal($scaleids, SQL_PARAMS_NAMED);

        $sql = "SELECT lcip.*
                FROM {local_catquiz_items} lci
                JOIN {local_catquiz_itemparams} lcip
                ON (lci.id = lcip.itemid AND lci.contextid = lcip.contextid)
                WHERE lci.catscaleid $inorequal
                AND lcip.contextid=:contextid";
        $params['catscaleid'] = $scaleid;
        $params['contextid'] = $oldcontextid;

        $itemparams = $DB->get_records_sql($sql, $params);

        // This holds a mapping of old itemparam to new itemparam, where the key is the old ID and the value the new ID.
        $mapping = [];
        $saved = [];
        foreach ($itemparams as $record) {
            $record->contextid = $contextid;
            $oldid = $record->id;
            unset($record->id);
            // Keep the persisted usability flag in step with the rule.
            itemparam_validity::stamp($record);
            $newid = $DB->insert_record('local_catquiz_itemparams', $record);
            $record->id = $newid;
            $saved[$newid] = $record;
            $mapping[$oldid] = $newid;
        }

        if (!$mapping) {
            return;
        }

        // For each new record that was pointed to as active param by a local_catquiz_items item, we duplicate that item
        // for the new context and update the active param to point to the duplicated item param.
        [$insql, $inparams] = $DB->get_in_or_equal(
            array_keys($mapping),
            SQL_PARAMS_NAMED,
            'inoldparams'
        );
        $sql = <<<SQL
            SELECT *
            FROM {local_catquiz_items} lci
            WHERE lci.contextid = :contextid
            AND lci.activeparamid $insql
        SQL;

        $newitems = [];
        $originalitems = $DB->get_records_sql(
            $sql,
            array_merge(['contextid' => $oldcontextid], $inparams)
        );
        foreach ($originalitems as $i) {
            $i->contextid = $contextid;
            $i->activeparamid = $mapping[$i->activeparamid];
            unset($i->id);
            $newitemid = $DB->insert_record('local_catquiz_items', $i);
            $newitems[$i->activeparamid] = $newitemid;
        }

        // Now update the item params to point to the duplicated items.
        foreach ($newitems as $ipid => $itemid) {
            $itemparam = $saved[$ipid];
            $itemparam->itemid = $itemid;
            itemparam_validity::stamp($itemparam);
            $DB->update_record('local_catquiz_itemparams', $itemparam, true);
        }
    }

    /**
     * This function duplicates all the records from the old context for the new context.
     *
     * @param int $scaleid
     * @param int $oldcontextid
     * @param int $contextid
     * @return void
     * @throws dml_exception
     */
    public static function duplicate_items_for_scale_with_new_contextid(int $scaleid, int $oldcontextid, int $contextid) {
        global $DB;

        // Make sure we don't do unnecessary work.
        if ($oldcontextid == $contextid) {
            return;
        }

        $sql = "SELECT lci.*
                FROM {local_catquiz_items} lci
                WHERE lci.catscaleid = :scaleid
                AND lci.contextid = :contextid";
        $params['contextid'] = $oldcontextid;
        $params['scaleid'] = $scaleid;

        $records = $DB->get_records_sql($sql, $params);

        foreach ($records as $record) {
            $record->contextid = $contextid;
            unset($record->id);
            $DB->insert_record('local_catquiz_items', $record);
        }
    }

    /**
     * Returns the standard error for the given ability and items
     *
     * @param float $ability
     * @param model_item_param_list $items
     * @param float $default
     * @return float
     */
    public static function get_standarderror(
        float $ability,
        model_item_param_list $items,
        float $default = 1.0
    ): float {
        if (count($items) === 0) {
            return $default;
        }

        $fisherinfo = 0.0;
        foreach ($items as $item) {
            $fisherinfo += model_model::get_instance($item->get_model_name())
                ->fisher_info(['ability' => $ability], $item->get_params_array());
        }

        $fisherinfo = max(10 ** -6, $fisherinfo);
        return (1 / sqrt($fisherinfo));
    }

    /**
     * Calculates the test potential for the items of a scale.
     *
     * This returns the sum of the fisher information of the X items with the
     * greatest fisher information, where X is the number of remaining
     * questions that can be drawn from the scale.
     *
     * @param float $ability The person ability in the given scale.
     * @param model_item_param_list $items The items in the scale.
     * @param int $remaining The number of items that can be drawn.
     * @return float
     */
    public static function get_testpotential(float $ability, model_item_param_list $items, int $remaining): float {
        if ($remaining < 1) {
            return 0.0;
        }

        $fi = [];
        foreach ($items as $item) {
            $fi[] = model_model::get_instance($item->get_model_name())
                ->fisher_info(['ability' => $ability], $item->get_params_array());
        }
        rsort($fi, SORT_NUMERIC);
        $mostinformative = array_slice($fi, 0, $remaining);
        return array_sum($mostinformative);
    }

    /**
     * Calculates the test information of the given items.
     *
     * This returns the sum of the fisher information of the given items.     *
     *
     * @param float $ability The person ability in the given scale.
     * @param model_item_param_list $items The items in the scale.
     * @return float
     */
    public static function get_testinformation(float $ability, model_item_param_list $items): float {
        $fi = [];
        foreach ($items as $item) {
            $fi[] = model_model::get_instance($item->get_model_name())->fisher_info(
                ['ability' => $ability],
                $item->get_params_array()
            );
        }
        return array_sum($fi);
    }
}
