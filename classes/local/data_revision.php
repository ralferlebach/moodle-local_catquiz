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
 * Committed revisions of the cached data an attempt computes with (issue #179 AK1, option C; re-audit 08.12.2026).
 *
 * The caches catquiz_item_params (the parameters of the estimation), cattest_active_scales and catscales_num_items (the
 * scales of a test and the number of its items) and catcontexts were kept current by purges alone. A purge does not
 * always remove what a reader wrote meanwhile (the file store with asyncpurge names the directory of a purge after the
 * second; a loader can store after the purge what it read before the commit). The revision of 07.12. lived in the
 * cache itself, outside the transaction of the change - the re-audit of 08.12. showed three ways to an old or an
 * uncommitted value (C179a-c), each executed as RED in data_revision_test.
 *
 * The truth of a revision is now the database (local_catquiz_datarevision, one row, a random token per revision):
 * - Writers set a new token in the transaction of their change (changed()); writers that wrote without a transaction
 *   run in one now (atomic()). The change and its revision are committed together or not at all: a token that cannot
 *   be written fails the change. Nothing is repaired later by a task.
 * - Every cached entry carries the token it was loaded under. A reader takes an entry only under the token of its read
 *   boundary: the committed row, read once per logical request (begin_request(), and again after an own change, the
 *   end of an own transaction, and in a long process - cron, CLI, Lab - after BOUNDARYSECONDS at the latest). The cache
 *   is an accelerator; a purge that removes nothing cannot make an entry current.
 * - A loader reads the committed token right before and right after the load. Only an unchanged token makes the load a
 *   consistent state of that revision: it is stored under it, and the read boundary moves on to it. A change during the
 *   load is loaded again, at most loadattempts times; then the read fails with a technical error (datarevisionunstable)
 *   - never a load that cannot be shown to be committed state.
 * - Inside a transaction of its own the process may read its uncommitted change: it reads the database and leaves the
 *   shared cache alone - no hit, no entry -, so nothing uncommitted or rolled back reaches another reader.
 * - Item parameter lists (P179, #161 AK10/#177 AK13) are read many times per request with the same key. The first read
 *   of a key keeps the list as a base of the request, under its key and token; every caller gets its own copy of the base
 *   (model_item_param_list::copy(): the list and its parameters), as before every read was its own unserialized copy.
 *   The base is never handed out, it lives only within the read boundary, and at most MAXBASES of them are kept.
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

    /** @var array The column of the row of each revision. */
    private const COLUMNS = [
        self::ITEMPARAMS => 'itemparams',
        self::TESTSCALES => 'testscales',
        self::CATCONTEXTS => 'catcontexts',
    ];

    /** @var array The revisions an invalidation event of the plugin changes - the events the definitions listen to. */
    private const EVENTS = [
        'changesinitemparams' => [self::ITEMPARAMS],
        'changesintestitems' => [self::ITEMPARAMS, self::TESTSCALES],
        'changesincatscales' => [self::ITEMPARAMS, self::TESTSCALES],
        'changesinquizsettings' => [self::TESTSCALES],
        'changesincatcontexts' => [self::CATCONTEXTS],
    ];

    /** @var int At most this many bases of a request (P179); beyond, the oldest go. */
    private const MAXBASES = 64;

    /** @var int A read boundary is read again after this many seconds - for the long processes (cron, CLI, Lab). */
    public const BOUNDARYSECONDS = 10;

    /** @var int Loads of one read before it fails with datarevisionunstable. */
    public static int $loadattempts = 3;

    /**
     * Test seam: called after a load, before the token is compared - as fn(string $revision, string $key, string $token).
     * @var \Closure|null
     */
    public static ?\Closure $afterload = null;

    /**
     * Test seam: writes the tokens of a change instead of the database, as fn(array $tokens): int - the number written.
     * @var \Closure|null
     */
    public static ?\Closure $writer = null;

    /**
     * Counters: reads served from the cache (hit) or from a base of the request (reused), loads (load), loads stored
     * (stored), loads repeated because the revision changed meanwhile (changed), reads failed after loadattempts
     * (unstable), reads of an own transaction (bypass), reads without a revision row (unrevised), reads of the row
     * (boundary), changes written (bumped), logical requests begun (requests).
     * @var array
     */
    public static array $stats = [
        'hit' => 0, 'reused' => 0, 'load' => 0, 'stored' => 0, 'changed' => 0, 'unstable' => 0, 'bypass' => 0,
        'unrevised' => 0, 'boundary' => 0, 'bumped' => 0, 'requests' => 0,
    ];

    /** @var array|null The read boundary: the committed token of each revision, false without a row; null: not read. */
    private static ?array $boundary = null;

    /** @var float When the boundary was read (microtime). */
    private static float $boundarytime = 0.0;

    /** @var bool The boundary holds tokens of an own transaction: read again once it has ended. */
    private static bool $boundaryintransaction = false;

    /** @var array The bases of the request (P179): key => [token, data]. */
    private static array $bases = [];

    /**
     * A new logical request: the read boundary is read again with the next read, the bases of the request go. An engine
     * step (catquiz_handler::fetch_question_id()) and a task of the plugin each begin one; a web request is one anyway; a
     * process that begins none (cron, CLI, Lab) reads the boundary again after BOUNDARYSECONDS.
     */
    public static function begin_request(): void {
        self::$boundary = null;
        self::$boundaryintransaction = false;
        self::$bases = [];
        self::$stats['requests']++;
    }

    /**
     * Reads a cached entry under the committed revision of the read boundary, or loads and stores it.
     *
     * @param \cache $cache
     * @param string|int $key
     * @param string $revision One of the constants.
     * @param callable $load Loads the data from the database.
     * @param callable|null $copy For data a caller may change: makes the copy a caller gets. With it the first read of a
     *     key keeps the data as a base of the request (P179); without it every read reads the cache.
     * @return mixed
     */
    public static function read($cache, $key, string $revision, callable $load, ?callable $copy = null) {
        if (self::in_own_transaction()) {
            // The process may read its own uncommitted change: the database, and nothing of it into the shared cache.
            self::$stats['bypass']++;
            return $load();
        }
        $token = self::boundary($revision);
        if ($token === false) {
            self::$stats['unrevised']++;
            return $load();
        }
        $basekey = $revision . '|' . $key;
        if ($copy !== null && isset(self::$bases[$basekey]) && self::$bases[$basekey][0] === $token) {
            self::$stats['reused']++;
            return $copy(self::$bases[$basekey][1]);
        }
        $entry = $cache->get($key);
        if (is_array($entry) && ($entry['revision'] ?? null) === $token && array_key_exists('data', $entry)) {
            self::$stats['hit']++;
            $data = $entry['data'];
        } else {
            [$token, $data] = self::load($cache, $key, $revision, $load);
            if ($token === false) {
                return $data;
            }
        }
        if ($copy === null) {
            return $data;
        }
        unset(self::$bases[$basekey]);
        if (count(self::$bases) >= self::MAXBASES) {
            array_shift(self::$bases);
        }
        self::$bases[$basekey] = [$token, $data];
        return $copy($data);
    }

    /**
     * Loads between two reads of the committed token; stores the load under the token only if it did not change.
     *
     * @param \cache $cache
     * @param string|int $key
     * @param string $revision
     * @param callable $load
     * @return array [token, data]
     */
    private static function load($cache, $key, string $revision, callable $load): array {
        for ($attempt = 1; $attempt <= self::$loadattempts; $attempt++) {
            $before = self::committed()[$revision];
            self::$stats['load']++;
            $data = $load();
            if (self::$afterload !== null) {
                (self::$afterload)($revision, (string) $key, (string) $before);
            }
            $row = self::committed();
            if ($before === false && $row[$revision] === false) {
                self::$stats['unrevised']++;
                return [false, $data];
            }
            if ($row[$revision] === $before) {
                $cache->set($key, ['revision' => $before, 'data' => $data]);
                self::$stats['stored']++;
                if (self::$boundary !== $row) {
                    // The request reads on from the state it has just loaded: the boundary moves forward, never back.
                    self::$boundary = $row;
                    self::$boundarytime = microtime(true);
                    self::$bases = [];
                }
                // Loaded outside a transaction of its own: committed state.
                self::$boundaryintransaction = false;
                return [$before, $data];
            }
            self::$stats['changed']++;
        }
        self::$stats['unstable']++;
        throw new \moodle_exception('datarevisionunstable', 'local_catquiz', '', $revision);
    }

    /**
     * The token of a revision at the read boundary - false without a revision row.
     *
     * @param string $revision
     * @return string|false
     */
    public static function token(string $revision) {
        return self::boundary($revision);
    }

    /**
     * The token of a revision as the database holds it now (for this connection), false without a row.
     *
     * @param string $revision
     * @return string|false
     */
    public static function current(string $revision) {
        return self::committed()[$revision];
    }

    /**
     * The data of revisions changed: new tokens, written in the transaction of the change.
     *
     * A token that cannot be written is an error of the change (dml exception, or datarevisionnotwritten): inside a
     * transaction - every writer of the plugin runs in one - the change is rolled back with it.
     *
     * @param string[] $revisions
     */
    public static function changed(array $revisions): void {
        $revisions = array_values(array_unique(array_intersect($revisions, array_keys(self::COLUMNS))));
        if (!$revisions || during_initial_install()) {
            // During the installation of the site nothing is cached yet that a revision could make unreadable.
            return;
        }
        $tokens = [];
        foreach ($revisions as $revision) {
            $tokens[$revision] = bin2hex(random_bytes(6));
        }
        if (self::$writer !== null) {
            if ((int) (self::$writer)($tokens) !== count($tokens)) {
                throw new \moodle_exception('datarevisionnotwritten', 'local_catquiz', '', implode(',', $revisions));
            }
        } else {
            self::write($tokens);
        }
        self::$stats['bumped']++;
        // The own change is the state this process reads on from; inside a transaction only until it ends.
        if (self::$boundary !== null) {
            self::$boundary = array_merge(self::$boundary, $tokens);
        }
        self::$boundaryintransaction = self::$boundaryintransaction || self::in_own_transaction();
        self::$bases = [];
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
     * Runs a change and the writing of its revisions in one transaction: committed together, or rolled back together -
     * with the exception. Inside a transaction of the caller the change is part of that one: no nested transaction, so
     * a caller that handles an exception of the change keeps the semantics it had. That holds for the transaction of the
     * PHPUnit runner on PostgreSQL too: a nested one rolled back would leave the runner's disposed; a test of the
     * rollback itself runs without it (preventResetByRollback()).
     *
     * @param callable $change
     * @return mixed what the change returns
     */
    public static function atomic(callable $change) {
        global $DB;
        if ($DB->is_transaction_started()) {
            return $change();
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            $result = $change();
            $transaction->allow_commit();
            return $result;
        } catch (\Throwable $e) {
            $transaction->rollback($e);
            throw $e;
        }
    }

    /**
     * Makes sure the row of the revisions exists (installation, upgrade).
     */
    public static function ensure_row(): void {
        global $DB;
        if (!$DB->record_exists('local_catquiz_datarevision', [])) {
            $row = ['timemodified' => time()];
            foreach (self::COLUMNS as $column) {
                $row[$column] = bin2hex(random_bytes(6));
            }
            $DB->insert_record('local_catquiz_datarevision', (object) $row);
        }
    }

    /**
     * The read boundary of a revision: the committed row, read once per logical request.
     *
     * @param string $revision
     * @return string|false
     */
    private static function boundary(string $revision) {
        if (
            self::$boundary === null
            || (self::$boundaryintransaction && !self::in_own_transaction())
            || microtime(true) - self::$boundarytime > self::BOUNDARYSECONDS
        ) {
            self::$boundary = self::committed();
            self::$boundarytime = microtime(true);
            self::$boundaryintransaction = self::in_own_transaction();
            self::$bases = [];
        }
        return self::$boundary[$revision];
    }

    /**
     * The row of the revisions as the database holds it now: revision => token, false where there is no row.
     *
     * @return array
     */
    private static function committed(): array {
        global $DB;
        self::$stats['boundary']++;
        $row = $DB->get_record('local_catquiz_datarevision', [], '*', IGNORE_MULTIPLE);
        $tokens = [];
        foreach (self::COLUMNS as $revision => $column) {
            $tokens[$revision] = $row && (string) $row->$column !== '' ? (string) $row->$column : false;
        }
        return $tokens;
    }

    /**
     * Writes tokens into the row (creating it when it is missing).
     *
     * @param array $tokens revision => token
     */
    private static function write(array $tokens): void {
        global $DB;
        $row = $DB->get_record('local_catquiz_datarevision', [], 'id', IGNORE_MULTIPLE);
        if (!$row) {
            self::ensure_row();
            $row = $DB->get_record('local_catquiz_datarevision', [], 'id', IGNORE_MULTIPLE);
        }
        $update = ['id' => $row->id, 'timemodified' => time()];
        foreach ($tokens as $revision => $token) {
            $update[self::COLUMNS[$revision]] = $token;
        }
        $DB->update_record('local_catquiz_datarevision', (object) $update);
    }

    /**
     * Whether the process is inside a database transaction of its own.
     *
     * PHPUnit on PostgreSQL runs every test in a transaction of the runner (advanced_testcase::runBare() in 4.5,
     * setup_test_environment() in 5.x) and rolls it back afterwards: that one is not a transaction of the plugin, the
     * test reads as a request without one.
     *
     * @return bool
     */
    private static function in_own_transaction(): bool {
        global $DB;
        if (!$DB->is_transaction_started()) {
            return false;
        }
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            return true;
        }
        $transactions = (new \ReflectionProperty($DB, 'transactions'))->getValue($DB);
        $outer = reset($transactions);
        // The function that started the outermost transaction: the first frame after start_delegated_transaction().
        $caller = [];
        foreach ($outer ? (array) $outer->get_backtrace() : [] as $frame) {
            if (($frame['function'] ?? '') !== 'start_delegated_transaction') {
                $caller = $frame;
                break;
            }
        }
        $runner = in_array($caller['function'] ?? '', ['runBare', 'setup_test_environment'], true)
            && is_a($caller['class'] ?? '', \advanced_testcase::class, true);
        return count($transactions) > ($runner ? 1 : 0);
    }
}
