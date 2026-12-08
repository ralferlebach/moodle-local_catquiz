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

/**
 * Revisions of the cached data an attempt computes with (issue #179 AK1, option C of 07.12.2026).
 *
 * The caches catquiz_item_params (the parameters of the estimation), cattest_active_scales and catscales_num_items (the
 * scales of a test and the number of its items) and catcontexts were kept current by purges alone. A purge does not
 * always remove what a reader wrote between two changes:
 * - The file store of Moodle 4.5 with asyncpurge names the directory of a purge after the second; a second purge of the
 *   same definition in the same second lands in the same directory and removes nothing (cachestore_file::purge()).
 * - Any store: a reader that loaded before a change was committed can write its entry after the purge of that change.
 * Then a reader of the cache got the state after the first change until the next purge or cron run.
 *
 * Now each of the definitions has a revision - a random token in the cache of the revisions (pool_revision::cache(), no
 * static acceleration, so every request reads the token of now):
 * - Every entry carries the token it was loaded under. A reader takes an entry only under the token of now.
 * - A loader reads the token before the load and stores only if it is the same after the load (read()).
 * - A writer sets a new token after its change (changed()). Inside a database transaction it sets one at once and one
 *   more after the commit (event data_revisions_committed, delivered by Moodle after the commit; dropped on a
 *   rollback). So no entry loaded before the commit stays readable after it.
 * The purges stay; they clean up. The truth of a revision does not depend on them.
 *
 * Tokens are random, never counters, and every write of a token is a new one: an entry is stored under a token only when
 * that token was current before and after its load, so whoever writes a token - a writer or a reader that found it
 * missing - can make entries unreadable, never an old entry readable again. A missing token (a purge, an eviction) is
 * created by the reader without a lock for that reason.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class data_revision {
    /** @var string The revision of catquiz_item_params. */
    public const ITEMPARAMS = 'dip';

    /** @var string The revision of cattest_active_scales and catscales_num_items. */
    public const TESTSCALES = 'dts';

    /** @var string The revision of catcontexts. */
    public const CATCONTEXTS = 'dcc';

    /** @var array The revisions an invalidation event of the plugin changes - the events the definitions listen to. */
    private const EVENTS = [
        'changesinitemparams' => [self::ITEMPARAMS],
        'changesintestitems' => [self::ITEMPARAMS, self::TESTSCALES],
        'changesincatscales' => [self::ITEMPARAMS, self::TESTSCALES],
        'changesinquizsettings' => [self::TESTSCALES],
        'changesincatcontexts' => [self::CATCONTEXTS],
    ];

    /** @var int Loads of one read before its data is returned without being stored. */
    public static int $loadattempts = 3;

    /**
     * Test seam: called after a load, before the token is compared - as fn(string $revision, string $key, string $token).
     * @var \Closure|null
     */
    public static ?\Closure $afterload = null;

    /**
     * Test seam: writes tokens instead of the store, as fn(array $tokens): int - the number written.
     * @var \Closure|null
     */
    public static ?\Closure $writer = null;

    /**
     * Counters: reads served from the cache (hit), loads (load), loads stored (stored), loads not stored because the
     * revision changed meanwhile (changed), reads that returned a load without storing it (unstable), or because the
     * store held no revision (unrevised), changes written (bumped), written again after a commit (committed), not taken
     * by the store and queued again (deferred).
     * @var array
     */
    public static array $stats = [
        'hit' => 0, 'load' => 0, 'stored' => 0, 'changed' => 0, 'unstable' => 0, 'unrevised' => 0,
        'bumped' => 0, 'committed' => 0, 'deferred' => 0,
    ];

    /**
     * Reads a cached entry under the revision of now, or loads and stores it.
     *
     * The loader reads the token before the load and compares it after: a change during the load is loaded again, at
     * most loadattempts times; then the last load is returned - read from the database, not stored -, never an entry
     * of before the change. A store that holds no revision after the load gets nothing stored either.
     *
     * @param \cache $cache
     * @param string|int $key
     * @param string $revision One of the constants.
     * @param callable $load Loads the data from the database.
     * @return mixed
     */
    public static function read($cache, $key, string $revision, callable $load) {
        $attempt = 0;
        while (true) {
            $attempt++;
            $token = self::token($revision);
            $entry = $cache->get($key);
            if (is_array($entry) && ($entry['revision'] ?? null) === $token && array_key_exists('data', $entry)) {
                self::$stats['hit']++;
                return $entry['data'];
            }
            self::$stats['load']++;
            $data = $load();
            if (self::$afterload !== null) {
                (self::$afterload)($revision, (string) $key, $token);
            }
            $now = self::current($revision);
            if ($now === $token) {
                $cache->set($key, ['revision' => $token, 'data' => $data]);
                self::$stats['stored']++;
                return $data;
            }
            if ($now === false) {
                // The store holds no revision: it did not take the token, or the revisions were purged meanwhile. The
                // load is returned as read from the database and stored under no revision.
                self::$stats['unrevised']++;
                return $data;
            }
            self::$stats['changed']++;
            if ($attempt >= self::$loadattempts) {
                self::$stats['unstable']++;
                return $data;
            }
        }
    }

    /**
     * The token of a revision; a missing one is created (after a purge, an eviction).
     *
     * @param string $revision
     * @return string
     */
    public static function token(string $revision): string {
        $token = self::current($revision);
        if ($token !== false) {
            return $token;
        }
        $token = self::new_token();
        // Not taken by the store: current() differs from this token after the load, so nothing is stored under it.
        self::write([$revision => $token]);
        return $token;
    }

    /**
     * The token of a revision as the store holds it now, false when it is missing.
     *
     * @param string $revision
     * @return string|false
     */
    public static function current(string $revision) {
        $token = pool_revision::cache()->get($revision);
        return is_string($token) && $token !== '' ? $token : false;
    }

    /**
     * The data of revisions changed: new tokens - now, and inside a transaction once more after its commit.
     *
     * @param string[] $revisions
     */
    public static function changed(array $revisions): void {
        global $DB;
        $known = [self::ITEMPARAMS, self::TESTSCALES, self::CATCONTEXTS];
        $revisions = array_values(array_unique(array_intersect($revisions, $known)));
        if (!$revisions || during_initial_install()) {
            // During the installation of the site nothing is cached yet that a revision could make unreadable, and the
            // caches are disabled (CACHE_DISABLE_ALL): a token would not be taken and its task would run in the
            // installation (PHPUnit runs the queued tasks there, with the caches still disabled).
            return;
        }
        self::bump($revisions);
        if ($DB->is_transaction_started()) {
            // An entry loaded before the commit - the change not yet visible - can be stored under the token just
            // written. The event comes after the commit (an observer that is not internal) and writes new tokens.
            \local_catquiz\event\data_revisions_committed::create([
                'context' => \context_system::instance(),
                'other' => ['revisions' => $revisions],
            ])->trigger();
        }
    }

    /**
     * The revisions an invalidation event of the plugin stands for changed.
     *
     * @param string $event
     */
    public static function changed_by_event(string $event): void {
        self::changed(self::EVENTS[$event] ?? []);
    }

    /**
     * Purges the caches of an invalidation event, as cache_helper::purge_by_event(), and changes its revisions.
     *
     * @param string $event
     */
    public static function purge_by_event(string $event): void {
        \cache_helper::purge_by_event($event);
        self::changed_by_event($event);
    }

    /**
     * After a commit: the revisions of the changes inside the transaction, once more (event data_revisions_committed).
     *
     * @param \local_catquiz\event\data_revisions_committed $event
     */
    public static function committed(\local_catquiz\event\data_revisions_committed $event): void {
        $revisions = array_map('strval', (array) ($event->other['revisions'] ?? []));
        self::$stats['committed']++;
        self::changed($revisions);
    }

    /**
     * Writes new tokens; not taken by the store, they are written again by the task of the pool revisions (issue #180),
     * until they stick.
     *
     * @param string[] $revisions
     */
    private static function bump(array $revisions): void {
        $tokens = [];
        foreach ($revisions as $revision) {
            $tokens[$revision] = self::new_token();
        }
        self::$stats['bumped']++;
        if (self::write($tokens)) {
            return;
        }
        self::$stats['deferred']++;
        debugging(
            'local_catquiz: data revisions written again later (issue #179): ' . implode(',', $revisions),
            DEBUG_DEVELOPER
        );
        $task = new \local_catquiz\task\pool_revision_rebump();
        $task->set_custom_data(['keys' => $revisions]);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Writes tokens and says whether the store took all of them; an error of the store counts as not taken.
     *
     * @param array $tokens revision => token
     * @return bool
     */
    private static function write(array $tokens): bool {
        try {
            $written = self::$writer !== null ? (self::$writer)($tokens) : pool_revision::cache()->set_many($tokens);
        } catch (\Throwable $e) {
            return false;
        }
        return (int) $written === count($tokens);
    }

    /**
     * A token no revision had before.
     *
     * @return string
     */
    private static function new_token(): string {
        return bin2hex(random_bytes(6));
    }
}
