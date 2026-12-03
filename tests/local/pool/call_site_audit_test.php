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

namespace local_catquiz\local\pool;

/**
 * The static audit of the call sites of items and item parameters (issue #157, re-audit 01.12.2026): every function
 * of the plugin that names local_catquiz_items, local_catquiz_itemparams or activeparamid is classified in
 * tests/fixtures/issue157_call_sites.json - with the test that checks it, or the reason it needs none.
 *
 * A new call site, or one that is gone, turns this test red until the manifest says what it is. A reference to a test
 * must name an existing test method. Read-only, no database.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class call_site_audit_test extends \basic_testcase {
    /** @var string[] The classes of the manifest. */
    private const CLASSES = ['pool', 'fixed', 'context', 'calibration', 'context-copy', 'by-id', 'progress', 'integrity',
        'assignment', 'admin', 'event', 'cli', 'upgrade'];

    /** @var string[] Classes whose reference must be a test. */
    private const TESTED = ['pool', 'fixed'];

    /**
     * @var string[] The readers of the runtime pool (re-audit 02.12.2026): a call of one of them is an indirect site,
     * listed as "reader:<file>::<class>::<function>".
     */
    private const READERS = ['return_sql_for_catscalequestions', 'get_testitems', 'load_pool', 'load_pool_once'];

    /**
     * The plugin root.
     *
     * @return string
     */
    private static function root(): string {
        return dirname(__DIR__, 3);
    }

    /**
     * Every site: "file::class::function" (or "file::function", "(file)" outside a function) of every token outside a
     * comment that names the tables or the reference.
     *
     * @return string[]
     */
    public static function sites(): array {
        $root = self::root();
        $files = [];
        foreach (['classes', 'cli'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator("$root/$dir", \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (substr((string) $file, -4) === '.php') {
                    $files[] = substr((string) $file, strlen($root) + 1);
                }
            }
        }
        foreach (['lib.php', 'db/upgrade.php', 'db/upgradelib.php'] as $file) {
            if (is_file("$root/$file")) {
                $files[] = $file;
            }
        }
        sort($files);
        $sites = [];
        foreach ($files as $file) {
            $code = file_get_contents("$root/$file");
            foreach (self::sites_of($code) as $site) {
                $sites[$file . '::' . $site] = true;
            }
            foreach (self::sites_of($code, true) as $site) {
                $sites['reader:' . $file . '::' . $site] = true;
            }
        }
        return array_keys($sites);
    }

    /**
     * The sites of one file: the functions that name the tables or the reference - or, with $readers, the functions
     * that call a reader of the runtime pool (self::READERS).
     *
     * @param string $code
     * @param bool $readers
     * @return string[] "class::function" or "function"
     */
    private static function sites_of(string $code, bool $readers = false): array {
        $sites = [];
        $function = '(file)';
        $class = '';
        $stack = [];
        $pendingfunction = false;
        $pendingclass = false;
        $previous = null;
        foreach (token_get_all($code) as $token) {
            $last = $previous;
            if (is_array($token)) {
                [$id, $text] = $token;
                if (!in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    $previous = $id;
                }
                if ($id === T_FUNCTION) {
                    $pendingfunction = true;
                    continue;
                }
                if (in_array($id, [T_CLASS, T_TRAIT, T_INTERFACE], true) && $last !== T_DOUBLE_COLON) {
                    $pendingclass = true;
                    continue;
                }
                if ($id === T_STRING && $pendingfunction === true) {
                    $pendingfunction = $text;
                    continue;
                }
                if ($id === T_STRING && $pendingclass === true) {
                    $pendingclass = $text;
                    continue;
                }
                if (in_array($id, [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    $stack[] = null;
                    continue;
                }
                if ($readers) {
                    $iscall = $id === T_STRING && in_array($text, self::READERS, true)
                        && in_array($last, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true);
                } else {
                    $iscall = !in_array($id, [T_COMMENT, T_DOC_COMMENT], true)
                        && preg_match('~local_catquiz_items\b|local_catquiz_itemparams|activeparamid~i', $text);
                }
                if ($iscall) {
                    $name = is_string($pendingfunction) ? $pendingfunction : $function;
                    $sites[($class !== '' ? $class . '::' : '') . $name] = true;
                }
                continue;
            }
            $previous = $token;
            if ($token === '(' && $pendingfunction === true) {
                $pendingfunction = '{closure}';
            }
            if ($token === '{') {
                if (is_string($pendingclass)) {
                    $stack[] = ['class', $class];
                    $class = $pendingclass;
                    $pendingclass = false;
                } else if (is_string($pendingfunction)) {
                    if ($pendingfunction === '{closure}' && $function !== '(file)') {
                        $stack[] = null;
                    } else {
                        $stack[] = ['function', $function];
                        $function = $pendingfunction;
                    }
                    $pendingfunction = false;
                } else {
                    $stack[] = null;
                }
            } else if ($token === '}') {
                $top = array_pop($stack);
                if ($top !== null) {
                    if ($top[0] === 'function') {
                        $function = $top[1];
                    } else {
                        $class = $top[1];
                    }
                }
            } else if ($token === ';' && is_string($pendingfunction)) {
                $pendingfunction = false;
            }
        }
        return array_keys($sites);
    }

    /**
     * Every call site is in the manifest, and every entry of the manifest is a call site.
     */
    public function test_every_call_site_is_classified(): void {
        $manifest = json_decode(file_get_contents(self::root() . '/tests/fixtures/issue157_call_sites.json'), true);
        $this->assertIsArray($manifest);
        $sites = self::sites();
        $this->assertGreaterThan(50, count($sites), 'The scan finds the call sites.');
        $new = array_values(array_diff($sites, array_keys($manifest)));
        $gone = array_values(array_diff(array_keys($manifest), $sites));
        $this->assertSame([], $new, 'New call sites - classify them in tests/fixtures/issue157_call_sites.json.');
        $this->assertSame([], $gone, 'Call sites gone - remove them from tests/fixtures/issue157_call_sites.json.');
    }

    /**
     * Every entry has a known class and a reference; a test named exists, and the pool and every fix of the audit name
     * one.
     */
    public function test_every_entry_names_its_test_or_its_reason(): void {
        $manifest = json_decode(file_get_contents(self::root() . '/tests/fixtures/issue157_call_sites.json'), true);
        foreach ($manifest as $site => $entry) {
            $this->assertContains($entry['class'] ?? null, self::CLASSES, $site);
            $this->assertNotSame('', trim((string) ($entry['ref'] ?? '')), "$site: a test or a reason.");
            $istest = str_starts_with($entry['ref'], 'tests/');
            if (in_array($entry['class'], self::TESTED, true)) {
                $this->assertTrue($istest, "$site: the class {$entry['class']} names its test.");
            }
            if (!$istest) {
                continue;
            }
            [$file] = explode(' ', explode('::', $entry['ref'])[0]);
            $this->assertFileExists(self::root() . '/' . $file, $site);
            if (preg_match('~::(\w+)$~', $entry['ref'], $match)) {
                $this->assertMatchesRegularExpression(
                    '~function ' . $match[1] . '\(~',
                    file_get_contents(self::root() . '/' . $file),
                    "$site: the test {$match[1]} exists."
                );
            }
        }
    }
}
