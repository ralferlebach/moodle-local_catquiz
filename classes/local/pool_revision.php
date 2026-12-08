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

use cache;
use local_catquiz\catscale;

/**
 * Revisions of the runtime item pools (issue #146): a change invalidates the pools it touches, not all of them.
 *
 * A runtime pool (catscale::get_testitems(), cache "runtimepool") is the same for everybody who plays a scale in a CAT
 * context. Before, every change of an item, a parameter or a scale anywhere purged every pool of the site (the
 * events changesintestitems, changesinitemparams, changesincatscales): a recalibration of one context rebuilt the
 * pools of all others, and a question that turned out to be hidden in the middle of an attempt purged them all.
 *
 * Now the key of a pool carries revisions (catscale::pool_key()):
 * - "r<root>": the root scale of the pool - its items, its scales, the question bank behind its items;
 * - "c<context>": the CAT context - everything in it (a context copied or filled anew);
 * - "cr<context>_<root>": the parameters of the items of one root scale in one context;
 * - "g": everything - a change whose scope is unknown;
 * - and the scales of the pool tree themselves (catscale::pool_key() hashes them): a scale moved to another root or
 *   deleted changes the trees of both roots at once.
 * A revision is a random token, not a counter: a revision that falls out of its cache comes back as a new token -
 * a pool is rebuilt, never an older one served again. A change sets a new token: the pools under the old key are no
 * longer read, and the next read builds the pool once and drops the one it replaces (catscale::get_testitems()), so
 * a store holds at most the current pool and the one before per pool key.
 *
 * Who changes items, parameters or scales calls the matching method. The events above still purge the caches of
 * the CAT manager and the counts - but the plugin's own changes no longer reach the pools through them. Code that
 * only triggers the events (tests, other plugins) still invalidates every pool: the revisions listen to them.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pool_revision {
    /** @var string The cache of the revisions. */
    public const CACHE = 'runtimepoolrevision';

    /** @var string Every pool. */
    private const GLOBAL = 'g';

    /**
     * Test seam (issue #180): called when a token was found missing, before it is created - where two requests that
     * both found it missing meet.
     * @var \Closure|null
     */
    public static ?\Closure $beforecreate = null;

    /** @var int Seconds to wait for the lock of the tokens (issue #180). */
    public static int $locktimeout = 10;

    /**
     * Test seam (issue #180, re-audit 01.12.2026 evening): takes the lock of the tokens instead of the lock factory,
     * as fn(int $timeout): ?\core\lock\lock|false - a test lets a first attempt time out.
     * @var \Closure|null
     */
    public static ?\Closure $locker = null;

    /**
     * Test seam (issue #180, re-audit 02.12.2026): writes tokens instead of the store, as fn(array $tokens): int - the
     * number written. A test lets the store fail, or lets a creation write in between.
     * @var \Closure|null
     */
    public static ?\Closure $writer = null;

    /**
     * Counters (issue #180): bump() - tokens written under the lock, written late under it, written without it, a
     * change written again later by a task (deferred); create_missing() - tokens the store did not take (createfailed);
     * write() - writes the store failed with an error (storeerror).
     * @var array
     */
    public static array $bumpstats = [
        'locked' => 0, 'relocked' => 0, 'unlocked' => 0, 'deferred' => 0, 'createfailed' => 0, 'storeerror' => 0,
    ];

    /** @var string The error of the last write the store failed (issue #180 AK2), '' when there was none. */
    private static string $storeerror = '';

    /**
     * The revision of the pools of a scale in a CAT context.
     *
     * @param int $contextid
     * @param int $rootid The root scale of the pool's scale.
     * @return string
     */
    public static function of(int $contextid, int $rootid): string {
        $cache = self::cache();
        $keys = [self::GLOBAL, 'c' . $contextid, 'r' . $rootid, 'cr' . $contextid . '_' . $rootid];
        $tokens = $cache->get_many($keys);
        if (in_array(false, $tokens, true) || count($tokens) < count($keys)) {
            if (self::$beforecreate !== null) {
                (self::$beforecreate)($keys);
            }
            $tokens = self::create_missing($keys);
        }
        return implode('.', array_map(fn($key) => $tokens[$key], $keys));
    }

    /**
     * Creates the tokens that are missing - after a purge, an eviction - once for all processes (issue #180).
     *
     * Before, every request that found a token missing wrote one of its own: requests that started together each
     * computed another key, and the last writer of each token won, so a pool could be built under a mix of tokens
     * nobody asked for, and each request built its own pool. Under the lock the tokens are read again and only those
     * still missing are written: whoever comes after reads them; a token a writer set meanwhile (bump(), under the same
     * lock) is never overwritten. The lock is the innermost one (catscale's pool lock may be held when it is taken).
     * Without the lock in time the tokens are read once more; if one is still missing, the request fails with
     * locktimeout - nothing is written without the lock (re-audit 30.11.2026 evening: before, it was).
     *
     * @param string[] $keys
     * @return array key => token
     * @throws \moodle_exception locktimeout
     */
    private static function create_missing(array $keys): array {
        $cache = self::cache();
        $lock = self::lock();
        if (!$lock) {
            $tokens = $cache->get_many($keys);
            if (in_array(false, $tokens, true) || count($tokens) < count($keys)) {
                throw new \moodle_exception('locktimeout', 'local_catquiz');
            }
            return $tokens;
        }
        try {
            $tokens = $cache->get_many($keys);
            $missing = [];
            foreach ($keys as $key) {
                if (($tokens[$key] ?? false) === false) {
                    $tokens[$key] = self::new_token();
                    $missing[$key] = $tokens[$key];
                }
            }
            if ($missing && !self::write($missing)) {
                // Not taken by the store (re-audit 02.12.2026): this request builds under tokens nobody else reads, the
                // next one creates them again - a load too many, never a pool of another revision.
                self::$bumpstats['createfailed']++;
            }
            return $tokens;
        } finally {
            $lock->release();
        }
    }

    /**
     * The items or the structure of a scale changed: the pools of its root scale, in every context.
     *
     * @param int $scaleid Any scale; its root is meant.
     */
    public static function scale_changed(int $scaleid): void {
        if ($scaleid <= 0) {
            return;
        }
        $root = self::root_of($scaleid);
        self::bump(['r' . $root, 'r' . $scaleid]);
    }

    /**
     * Everything of a CAT context changed: the pools of every scale in it.
     *
     * @param int $contextid
     */
    public static function context_changed(int $contextid): void {
        if ($contextid > 0) {
            self::bump(['c' . $contextid]);
        }
    }

    /**
     * Parameters of items changed in a CAT context: the pools of the root scales of those items there.
     *
     * @param int $contextid
     * @param int[] $scaleids The scales of the items (any scale; its root is meant). Empty: the whole context.
     */
    public static function params_changed(int $contextid, array $scaleids): void {
        if ($contextid <= 0) {
            return;
        }
        if (!$scaleids) {
            self::context_changed($contextid);
            return;
        }
        $keys = [];
        foreach (array_unique(array_map('intval', $scaleids)) as $scaleid) {
            if ($scaleid > 0) {
                $keys[] = 'cr' . $contextid . '_' . self::root_of($scaleid);
            }
        }
        self::bump($keys);
    }

    /**
     * Parameters of these items changed in a CAT context: their root scales, found in one query.
     *
     * @param int $contextid
     * @param int[] $itemids local_catquiz_items.id
     */
    public static function params_of_items_changed(int $contextid, array $itemids): void {
        global $DB;
        $itemids = array_values(array_unique(array_filter(array_map('intval', $itemids))));
        if (!$itemids) {
            self::context_changed($contextid);
            return;
        }
        $scales = [];
        foreach (array_chunk($itemids, 1000) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'prvi');
            $scales = array_merge($scales, $DB->get_fieldset_sql(
                "SELECT DISTINCT catscaleid FROM {local_catquiz_items} WHERE id $insql",
                $params
            ));
        }
        $scales ? self::params_changed($contextid, $scales) : self::context_changed($contextid);
    }

    /**
     * Questions changed - in the question bank, or as items: the pools of the root scales they are items of.
     *
     * @param int[] $questionids Question ids (local_catquiz_items.componentid of question items).
     */
    public static function questions_changed(array $questionids): void {
        global $DB;
        $questionids = array_values(array_unique(array_filter(array_map('intval', $questionids))));
        $scales = [];
        foreach (array_chunk($questionids, 1000) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'prvq');
            $params['component'] = 'question';
            $scales = array_merge($scales, $DB->get_fieldset_sql(
                "SELECT DISTINCT catscaleid
                   FROM {local_catquiz_items}
                  WHERE componentid $insql AND componentname = :component",
                $params
            ));
        }
        foreach (array_unique(array_map('intval', $scales)) as $scaleid) {
            self::scale_changed($scaleid);
        }
    }

    /**
     * Purges the caches an event invalidates - except the revisions of the pools (issue #146).
     *
     * For the plugin's own changes: the tables of the CAT manager, the counts, the scales and the item parameters
     * are purged as the event purges them; the pools follow the revisions the caller sets.
     *
     * @param string $event changesintestitems, changesinitemparams or changesincatscales.
     */
    public static function purge_others(string $event): void {
        foreach (\cache_config::instance()->get_definitions() as $definition) {
            if (!in_array($event, $definition['invalidationevents'] ?? [], true)) {
                continue;
            }
            if (($definition['component'] ?? '') === 'local_catquiz' && ($definition['area'] ?? '') === self::CACHE) {
                continue;
            }
            \cache_helper::purge_by_definition($definition['component'], $definition['area']);
        }
        // Issue #179 AK1: the revisions of the cached data of the event - the purge alone may not remove an entry.
        data_revision::changed_by_event($event);
    }

    /**
     * Invalidates pools for a deployment (cli/invalidate_runtime_pools.php; issues #157, #179, #180): new revisions for
     * the pools named, nothing else - no session, no progress, no feedback, no other context, no table.
     *
     * @param int $contextid a CAT context, 0: every context
     * @param int $scaleid a scale (its root is meant), 0: every scale
     * @param bool $all every pool
     * @return string what got a new revision
     */
    public static function invalidate_for_deployment(int $contextid, int $scaleid, bool $all): string {
        if ($all) {
            self::all_changed();
            return 'every pool';
        }
        if ($contextid > 0 && $scaleid > 0) {
            self::params_changed($contextid, [$scaleid]);
            return "the pools of root scale " . self::root_of($scaleid) . " in context $contextid";
        }
        if ($contextid > 0) {
            self::context_changed($contextid);
            return "the pools of context $contextid";
        }
        if ($scaleid > 0) {
            self::scale_changed($scaleid);
            return "the pools of root scale " . self::root_of($scaleid) . " in every context";
        }
        throw new \coding_exception('Name a context, a scale or all.');
    }

    /**
     * A change whose scope is unknown: every pool.
     */
    public static function all_changed(): void {
        self::bump([self::GLOBAL]);
    }

    /**
     * The cache of the revisions.
     *
     * @return \cache_application|\cache
     */
    public static function cache() {
        return cache::make('local_catquiz', self::CACHE);
    }

    /**
     * New tokens for the keys - under the lock of the tokens (issue #180), so that create_missing() never writes over
     * them. Without the lock in time they are written anyway: a change must never be lost, and a token too many costs
     * a pool load, never a wrong pool.
     *
     * Re-audit 02.12.2026: a change whose tokens may not have stuck - the lock not had twice (a creation may have
     * written over the unlocked write), or the store not taking them - is written again with new tokens by a task
     * (task\pool_revision_rebump), under the lock, until it sticks. The change is never lost silently; meanwhile a pool
     * of the old data can be read at most until that task has run - counted and reported.
     *
     * @param string[] $keys
     */
    private static function bump(array $keys): void {
        $tokens = [];
        foreach (array_unique($keys) as $key) {
            $tokens[$key] = self::new_token();
        }
        if (!$tokens) {
            return;
        }
        $lock = self::lock();
        if ($lock) {
            try {
                $written = self::write($tokens);
                self::$bumpstats['locked']++;
            } finally {
                $lock->release();
            }
            if (!$written) {
                self::defer(array_keys($tokens), self::not_taken());
            }
            return;
        }
        // Issue #180 (re-audit 01.12.2026 evening): without the lock in time the change is still written - it must
        // never be lost. But create_missing() may be holding the lock right now, having read these keys as missing: its
        // write would then replace the token of this change with one of its own, and a pool built from the data before
        // the change could stay reachable under it. So the tokens are written once more under the lock, after the
        // holder is done: no later create_missing() writes a key that is present.
        $written = self::write($tokens);
        $lock = self::lock();
        if ($lock) {
            try {
                $written = self::write($tokens);
                self::$bumpstats['relocked']++;
            } finally {
                $lock->release();
            }
            if (!$written) {
                self::defer(array_keys($tokens), self::not_taken());
            }
            return;
        }
        // The lock not had a second time: the change stands on the unlocked write, which a creation may have written
        // over. It is written again by a task under the lock.
        self::$bumpstats['unlocked']++;
        self::defer(array_keys($tokens), 'the lock of the tokens was not had twice');
    }

    /**
     * Writes new tokens for keys of a change under the lock - the task of a change that may not have stuck (issue
     * #180, re-audit 02.12.2026).
     *
     * @param string[] $keys
     * @param int $timeout seconds to wait for the lock
     * @return bool whether the tokens were written under the lock
     */
    public static function bump_again(array $keys, int $timeout): bool {
        $tokens = [];
        foreach (array_unique($keys) as $key) {
            $tokens[(string) $key] = self::new_token();
        }
        if (!$tokens) {
            return true;
        }
        $saved = self::$locktimeout;
        self::$locktimeout = $timeout;
        try {
            $lock = self::lock();
        } finally {
            self::$locktimeout = $saved;
        }
        if (!$lock) {
            return false;
        }
        try {
            return self::write($tokens);
        } finally {
            $lock->release();
        }
    }

    /**
     * Queues a change to be written again (issue #180, re-audit 02.12.2026).
     *
     * @param string[] $keys
     * @param string $why
     */
    private static function defer(array $keys, string $why): void {
        self::$bumpstats['deferred']++;
        debugging(
            'local_catquiz: pool revisions written again later (issue #180), ' . $why . ': ' . implode(',', $keys),
            DEBUG_DEVELOPER
        );
        $task = new \local_catquiz\task\pool_revision_rebump();
        $task->set_custom_data(['keys' => array_values($keys)]);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Writes tokens to the store and says whether it took all of them.
     *
     * A store that fails with an error (a shared store not reachable) counts as not taking them (issue #180 AK2, re-audit
     * 03.12.2026): before, the error left bump() before defer(), and the change was not written again - the caller of
     * the data change got the error of the cache. Now each path handles it as a store not taking the tokens: a change
     * is written again by the task, a creation builds under its own tokens (a load too many), the task fails and runs
     * again. The error is counted and named in the message of the deferral.
     *
     * @param array $tokens key => token
     * @return bool
     */
    private static function write(array $tokens): bool {
        self::$storeerror = '';
        try {
            $written = self::$writer !== null ? (self::$writer)($tokens) : self::cache()->set_many($tokens);
        } catch (\Throwable $e) {
            self::$bumpstats['storeerror'] = (self::$bumpstats['storeerror'] ?? 0) + 1;
            self::$storeerror = get_class($e) . ': ' . $e->getMessage();
            return false;
        }
        return (int) $written === count($tokens);
    }

    /**
     * Why the store did not take the tokens of the last write.
     *
     * @return string
     */
    private static function not_taken(): string {
        return 'the store did not take the tokens' . (self::$storeerror !== '' ? ' (' . self::$storeerror . ')' : '');
    }

    /**
     * The lock of the tokens, or false when it is not had in time.
     *
     * @return \core\lock\lock|false
     */
    private static function lock() {
        if (self::$locker !== null) {
            return (self::$locker)(self::$locktimeout);
        }
        return \core\lock\lock_config::get_lock_factory('local_catquiz')->get_lock('runtimepoolrevision', self::$locktimeout);
    }

    /**
     * A token no revision had before.
     *
     * @return string
     */
    private static function new_token(): string {
        return bin2hex(random_bytes(6));
    }

    /**
     * The root scale of a scale, from the index of the hierarchy; the scale itself when it is not (or no longer) in it.
     *
     * @param int $scaleid
     * @return int
     */
    private static function root_of(int $scaleid): int {
        $parents = catscale::hierarchy()['parent'];
        $seen = [];
        $id = $scaleid;
        while (!empty($parents[$id]) && !isset($seen[$id])) {
            $seen[$id] = true;
            $id = (int) $parents[$id];
        }
        return $id;
    }
}
