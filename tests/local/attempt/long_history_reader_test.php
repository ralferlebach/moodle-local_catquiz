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
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;
use local_catquiz\local\progress_retention;
use local_catquiz\privacy\provider;
use local_catquiz\task\cleanup_attempt_progress;
use local_catquiz\teststrategy\progress;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/catquiz/lib.php');

/**
 * The readers of a long history (Nacharbeitsauftrag 07.12.2026, R3 and R4; #168 DoD6, #177 AK9/AK13/DoD3/DoD6/DoD10,
 * #161 AK10, mod_adaptivequiz #29 AK01/DoD01).
 *
 * An attempt of N answers is written as cli/simulate_progress_writes.php writes it - with the methods the strategy calls:
 * a question handed out and saved, the response taken in, the abilities and standard errors set, the state after the
 * answer recorded, saved. No question is played: the history is synthetic, as R3 asks (10,000 events, no real attempt of
 * 10,000 questions). Then every reader of it is compared with what was written:
 *
 * - the working state read again without any cache (progress::load) - responses in order with their fractions, the
 *   questions played, the abilities, the state after each answer (the history of the result page);
 * - the export of the person (privacy provider): the working state with all its answers, and the result;
 * - the retention task in its data-sparing mode removes head and steps; the history is kept in the stored data first
 *   (progress_retention::preserve_for_display) - one row per answer, in order, with fraction, scale and slot;
 * - after it: the historical progress (progress::load_historical, what the result page reads then) and the export.
 *
 * In the regular CI it runs with 250 answers. With CATQUIZ_HISTORY_EVENTS=25,100,...,10000 it runs those lengths, and
 * with CATQUIZ_HISTORY_PROFILE=<file> it writes per length what R4 asks of each reader: time, queries, rows and bytes
 * read, PHP memory used/allocated/peak, the RSS of the process, the objects of the state by class, the bytes of the
 * session cache, the stored data and the export (doc/issue-177-r3-r4-profil.md).
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquiz\teststrategy\progress
 * @covers     \local_catquiz\local\progress_retention
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\teststrategy\progress::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquiz\local\progress_retention::class)]
final class long_history_reader_test extends advanced_testcase {
    /** @var int The root scale. */
    private int $root = 0;

    /** @var int[] Two subscales. */
    private array $subs = [];

    /** @var \stdClass The activity, with the settings of a CAT test. */
    private \stdClass $adaptivequiz;

    /**
     * The lengths of the history: CATQUIZ_HISTORY_EVENTS, else 250.
     *
     * @return int[]
     */
    private static function lengths(): array {
        $env = (string) getenv('CATQUIZ_HISTORY_EVENTS');
        $lengths = $env === '' ? [250] : array_map('intval', explode(',', $env));
        return array_values(array_filter($lengths, fn($n) => $n > 0));
    }

    /**
     * A history of each length, written and read by every reader.
     */
    public function test_every_reader_of_a_long_history_reads_what_was_written(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $now = time();
        $this->root = (int) $DB->insert_record('local_catquiz_catscales', (object) [
            'name' => 'long history', 'parentid' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        foreach (['A', 'B'] as $name) {
            $this->subs[] = (int) $DB->insert_record('local_catquiz_catscales', (object) [
                'name' => "long history $name", 'parentid' => $this->root, 'timecreated' => $now, 'timemodified' => $now,
            ]);
        }
        \cache::make('local_catquiz', 'catscales')->purge();
        // The activity and its CAT settings: the historical progress takes the settings of the test.
        $course = $this->getDataGenerator()->create_course();
        $this->adaptivequiz = $this->getDataGenerator()->get_plugin_generator('mod_adaptivequiz')->create_instance([
            'highestlevel' => 10, 'lowestlevel' => 1, 'standarderror' => 14, 'course' => $course->id,
        ]);
        $DB->insert_record('local_catquiz_tests', (object) [
            'componentid' => $this->adaptivequiz->id, 'component' => 'mod_adaptivequiz', 'catscaleid' => $this->root,
            'courseid' => $course->id, 'name' => 'long history', 'description' => '', 'descriptionformat' => FORMAT_HTML,
            'json' => json_encode(['catquiz_catscales' => $this->root, 'catquiz_selectteststrategy' => 4,
                'modulename' => 'adaptivequiz']),
            'status' => 0, 'parentid' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $profile = [];
        foreach (self::lengths() as $n) {
            $profile[$n] = $this->one_length($n);
        }
        $out = getenv('CATQUIZ_HISTORY_PROFILE');
        if ($out) {
            $meta = [
                'moodle' => $GLOBALS['CFG']->release, 'db' => $DB->get_dbfamily() . ' ' . ($DB->get_server_info()['version'] ?? ''),
                'php' => PHP_VERSION, 'catquiz' => get_config('local_catquiz', 'version'),
            ];
            file_put_contents($out, json_encode(['meta' => $meta, 'lengths' => $profile], JSON_PRETTY_PRINT) . "\n");
        }
    }

    /**
     * One history of n answers: written, read, exported, kept, removed, read and exported again.
     *
     * @param int $n
     * @return array the profile of the readers
     */
    private function one_length(int $n): array {
        global $DB, $USER;
        $now = time();
        $attemptid = (int) $DB->insert_record('adaptivequiz_attempt', (object) [
            'instance' => $this->adaptivequiz->id, 'userid' => $USER->id, 'uniqueid' => 0, 'attemptstate' => 'inprogress',
            'attemptstopcriteria' => '', 'questionsattempted' => 0, 'difficultysum' => 0, 'standarderror' => 1,
            'measure' => 0, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $catattemptid = (int) $DB->insert_record('local_catquiz_attempts', (object) [
            'userid' => $USER->id, 'attemptid' => $attemptid, 'component' => 'mod_adaptivequiz', 'contextid' => 0,
            'scaleid' => $this->root, 'status' => 2, 'json' => '{}', 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $settings = (object) [
            'catquiz_catscales' => $this->root, 'catquiz_selectteststrategy' => 4, 'modulename' => 'adaptivequiz',
            'catquiz_minquestions' => $n, 'catquiz_maxquestions' => $n,
        ];
        $expected = $this->write_history($attemptid, $settings, $n);
        $profile = ['n' => $n, 'written' => $expected['written']];

        // The stored working state: the head and its steps.
        $profile['stored'] = $this->stored($catattemptid);
        $this->assertSame($expected['events'], $profile['stored']['steps'], 'Every event is stored.');

        // Reader 1: the working state without any cache.
        $this->purge();
        [$loaded, $profile['load_cold']] = $this->measure(fn() => progress::load($attemptid, 'mod_adaptivequiz', 0, $settings));
        $this->assert_same_state($expected, $loaded, "cold, $n");
        $profile['load_cold']['objects'] = $this->objects($loaded);
        $profile['load_cold']['sessionbytes'] = strlen(serialize($loaded));
        unset($loaded);
        // Reader 2: the same request again - the session cache of the attempt.
        [$warm, $profile['load_warm']] = $this->measure(fn() => progress::load($attemptid, 'mod_adaptivequiz', 0, $settings));
        $this->assert_same_state($expected, $warm, "warm, $n");
        unset($warm);

        // Reader 3: the export of the person, with the working state.
        $this->purge();
        [$export, $profile['export_live']] = $this->measure(fn() => $this->export($catattemptid));
        $this->assertCount($n, (array) $export->workingstate->responses, 'The export holds every answer.');
        $this->assertSame(array_map('strval', array_keys($expected['responses'])), array_map(
            'strval',
            array_keys((array) $export->workingstate->responses)
        ), 'In order.');
        $profile['export_live']['bytes'] = strlen(json_encode($export));
        unset($export);

        // The attempt ends; the retention task in its data-sparing mode keeps the history and removes head and steps.
        $abilities = $expected['abilities'];
        $DB->update_record('local_catquiz_attempts', (object) [
            'id' => $catattemptid, 'endtime' => time() - 1, 'number_of_testitems_used' => $n,
            'json' => json_encode(['catscaleid' => $this->root, 'personabilities' => $abilities]),
        ]);
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'complete', ['id' => $attemptid]);
        set_config('progressretention', 'minimal', 'local_catquiz');
        ob_start();
        [, $profile['retention']] = $this->measure(fn() => (new cleanup_attempt_progress())->execute());
        ob_end_clean();
        $this->assertFalse($DB->record_exists('local_catquiz_progress', ['attemptid' => $catattemptid]), 'Head removed.');
        $this->assertSame(0, $DB->count_records('local_catquiz_progress_steps', ['catattemptid' => $catattemptid]), 'Steps too.');
        $storedjson = (string) $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]);
        $profile['snapshotbytes'] = strlen($storedjson);
        $stored = json_decode($storedjson, true);
        $rows = (array) $stored['retention_history'];
        $this->assertCount($n, $rows, 'One row of the history per answer.');
        foreach (array_values($expected['responses']) as $i => $response) {
            $row = $rows[$i];
            $this->assertSame((string) $response['qid'], $row['id'], "Row $i: the question.");
            $this->assertSame(round((float) $response['fraction'], 2), (float) $row['lastresponse'], "Row $i: its fraction.");
            $this->assertSame((string) $response['scale'], $row['questionscale'], "Row $i: its scale.");
            $this->assertSame($response['pilot'], $row['pilot'], "Row $i: pilot.");
            $this->assertSame($i + 1, $row['slot'], "Row $i: its slot.");
        }

        // Reader 4: the historical progress - what the result page reads after the cleanup.
        $this->purge();
        [$historical, $profile['load_historical']] = $this->measure(
            fn() => progress::load_historical($attemptid, 'mod_adaptivequiz')
        );
        $this->assertNotNull($historical);
        $this->assertTrue($historical->is_historical());
        $this->assertSame($n, $historical->get_num_playedquestions(), 'Every question played.');
        $this->assertSame(
            array_map('strval', array_keys($expected['responses'])),
            array_map('strval', array_keys((array) $historical->get_playedquestions())),
            'In order.'
        );
        $fractions = array_map(fn($r) => round((float) ((array) $r)['fraction'], 2), (array) $historical->get_responses());
        $this->assertSame(array_map(fn($r) => round((float) $r['fraction'], 2), $expected['responses']), $fractions);
        $this->assertEqualsWithDelta($abilities, $historical->get_abilities(), 1e-9, 'The abilities of the result.');
        $profile['load_historical']['objects'] = $this->objects($historical);
        unset($historical);

        // Reader 5: the export after the cleanup - no working state, the result with its history.
        $this->purge();
        [$export, $profile['export_historical']] = $this->measure(fn() => $this->export($catattemptid));
        $this->assertNull($export->workingstate, 'No working state after the cleanup.');
        $this->assertCount($n, (array) $export->result->retention_history, 'The history in the result.');
        $profile['export_historical']['bytes'] = strlen(json_encode($export));
        return $profile;
    }

    /**
     * Writes the history of n answers as the strategy does; returns what was written.
     *
     * @param int $attemptid
     * @param \stdClass $settings
     * @param int $n
     * @return array responses (qid => qid, scale, fraction, pilot), history, abilities, events, written
     */
    private function write_history(int $attemptid, \stdClass $settings, int $n): array {
        global $DB;
        $progress = progress::load($attemptid, 'mod_adaptivequiz', 0, $settings);
        $property = new \ReflectionProperty(progress::class, 'responses');
        $expected = ['responses' => [], 'history' => []];
        $start = microtime(true);
        $saves = 0;
        for ($i = 1; $i <= $n; $i++) {
            $qid = 70000000 + $i;
            $scale = $this->subs[$i % 2];
            $pilot = $i % 13 === 0;
            $progress->add_playedquestion($this->question($qid, $scale, $pilot));
            $list = $property->getValue($progress);
            $right = $i % 3 !== 0;
            $list[$qid] = [
                'id' => (string) (5000000 + $i), 'questionattemptid' => (string) (4000000 + $i), 'slot' => (string) $i,
                'state' => $right ? 'gradedright' : 'gradedwrong', 'fraction' => $right ? '1.000' : '0.000',
                'timecreated' => (string) time(), 'userid' => '2', 'questionusageid' => '9000000', 'questionid' => (string) $qid,
            ];
            $property->setValue($progress, $list);
            $theta = round(sin($i / 7) * 1.5, 6);
            $progress->set_ability($theta, $this->root);
            $progress->set_ability(round($theta / 2, 6), $scale);
            $progress->record_standard_errors([$this->root => 1 / sqrt($i + 1), $scale => 1 / sqrt($i / 2 + 1)]);
            $progress->record_answer_state($theta);
            $expected['responses'][$qid] = ['qid' => $qid, 'scale' => $scale, 'fraction' => $right ? 1.0 : 0.0,
                'pilot' => $pilot];
            // Saved after every answer, as the strategy does; the shown question is in the same save here.
            $progress->save();
            $saves++;
        }
        $expected['history'] = $progress->get_answer_history();
        $expected['abilities'] = $progress->get_abilities();
        $expected['written'] = ['saves' => $saves, 'seconds' => round(microtime(true) - $start, 2)];
        $expected['events'] = $DB->count_records('local_catquiz_progress_steps', [
            'catattemptid' => (int) $progress->get_catattemptid(),
        ]);
        return $expected;
    }

    /**
     * A question as the selection hands it to the progress (the fields of a candidate, as the simulation has them).
     *
     * @param int $id
     * @param int $scaleid
     * @param bool $pilot
     * @return \stdClass
     */
    private function question(int $id, int $scaleid, bool $pilot): \stdClass {
        $difficulty = (($id * 37) % 400) / 100 - 2;
        return (object) [
            'id' => (string) $id, 'componentid' => (string) $id, 'catscaleid' => (string) $scaleid, 'is_pilot' => $pilot,
            'activeparamid' => (string) (900000 + $id), 'model' => 'raschbirnbaum',
            'difficulty' => sprintf('%.4f', $difficulty), 'discrimination' => '1.2345', 'guessing' => '0.0000',
            'json' => '{"difficulty":' . $difficulty . ',"discrimination":1.2345}', 'status' => '4',
            'fisherinformation' => [$this->root => 0.2 + ($id % 50) / 1000, $scaleid => 0.2 + ($id % 50) / 1000],
            'label' => 'ITEM-' . $id, 'qtype' => 'multichoice', 'component' => 'question', 'itemid' => (string) $id,
        ];
    }

    /**
     * The state read is the state written: responses in order with their fractions, the questions played, the
     * abilities, the history of the states after each answer.
     *
     * @param array $expected
     * @param progress $progress
     * @param string $case
     */
    private function assert_same_state(array $expected, progress $progress, string $case): void {
        $responses = (array) $progress->get_responses();
        $order = array_map('strval', array_keys($expected['responses']));
        $this->assertSame($order, array_map('strval', array_keys($responses)), "$case: order");
        foreach ($expected['responses'] as $qid => $response) {
            $fraction = (float) ((array) $responses[$qid])['fraction'];
            $this->assertEqualsWithDelta($response['fraction'], $fraction, 1e-9, "$case: $qid");
        }
        $this->assertSame(count($expected['responses']), $progress->get_num_playedquestions(), "$case: played");
        $this->assertEqualsWithDelta($expected['abilities'], $progress->get_abilities(), 1e-9, "$case: abilities");
        // The head is JSON: an ability of 1.0 is read back as 1 - the same value.
        $this->assertEqualsWithDelta($expected['history'], $progress->get_answer_history(), 1e-9, "$case: history");
    }

    /**
     * The head and the steps as the database holds them: rows and bytes of the text columns.
     *
     * @param int $catattemptid
     * @return array
     */
    private function stored(int $catattemptid): array {
        global $DB;
        $head = $DB->get_record('local_catquiz_progress', ['attemptid' => $catattemptid]);
        $bytes = 0;
        $rows = 0;
        $rs = $DB->get_recordset('local_catquiz_progress_steps', ['catattemptid' => $catattemptid]);
        foreach ($rs as $row) {
            $rows++;
            foreach ((array) $row as $value) {
                $bytes += strlen((string) $value);
            }
        }
        $rs->close();
        return [
            'headbytes' => strlen((string) $head->json) + strlen((string) $head->quizsettings),
            'steps' => $rows, 'stepbytes' => $bytes,
        ];
    }

    /**
     * Runs a reader and measures it: time, queries and their time, PHP memory used, allocated and peak (each as the
     * growth during the reader), and the resident set of the process (its peak reset before, Linux clear_refs).
     *
     * @param callable $reader
     * @return array [result, measurement]
     */
    private function measure(callable $reader): array {
        global $DB;
        gc_collect_cycles();
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        @file_put_contents('/proc/self/clear_refs', '5');
        $used = memory_get_usage();
        $allocated = memory_get_usage(true);
        $rss = self::rss();
        $queries = $DB->perf_get_queries();
        $querytime = method_exists($DB, 'perf_get_queries_time') ? $DB->perf_get_queries_time() : null;
        $start = hrtime(true);
        $result = $reader();
        $ms = (hrtime(true) - $start) / 1e6;
        $after = self::rss();
        return [$result, [
            'ms' => round($ms, 2),
            'queries' => $DB->perf_get_queries() - $queries,
            'querymsdb' => $querytime === null ? null : round(($DB->perf_get_queries_time() - $querytime) * 1000, 2),
            'usedkb' => (int) ((memory_get_usage() - $used) / 1024),
            'allocatedkb' => (int) ((memory_get_usage(true) - $allocated) / 1024),
            'peakkb' => (int) ((memory_get_peak_usage() - $used) / 1024),
            'rsskb' => $after['rss'] === null || $rss['rss'] === null ? null : $after['rss'] - $rss['rss'],
            'rsshwmkb' => $after['hwm'],
        ]];
    }

    /**
     * Resident set and its peak of this process in KB (Linux), null where not readable.
     *
     * @return array rss, hwm
     */
    private static function rss(): array {
        $status = @file_get_contents('/proc/self/status');
        $value = function (string $key) use ($status): ?int {
            return $status !== false && preg_match('~^' . $key . ':\s+(\d+) kB~m', $status, $m) ? (int) $m[1] : null;
        };
        return ['rss' => $value('VmRSS'), 'hwm' => $value('VmHWM')];
    }

    /**
     * The objects reachable from the state, by class, and how many of them are reached more than once.
     *
     * @param object $root
     * @return array class => count, plus "(arrays)" and "(shared)"
     */
    private function objects(object $root): array {
        $seen = [];
        $counts = ['(arrays)' => 0, '(shared)' => 0];
        $walk = function ($value) use (&$walk, &$seen, &$counts): void {
            if (is_array($value)) {
                $counts['(arrays)']++;
                foreach ($value as $item) {
                    $walk($item);
                }
                return;
            }
            if (!is_object($value) || $value instanceof \Closure) {
                return;
            }
            $id = spl_object_id($value);
            if (isset($seen[$id])) {
                $counts['(shared)']++;
                return;
            }
            $seen[$id] = true;
            $class = get_class($value);
            $counts[$class] = ($counts[$class] ?? 0) + 1;
            foreach ((array) $value as $item) {
                $walk($item);
            }
        };
        $walk($root);
        ksort($counts);
        return $counts;
    }

    /**
     * The export of the person, as the privacy provider writes it: the attempt, in the context of the activity.
     *
     * @param int $catattemptid
     * @return \stdClass
     */
    private function export(int $catattemptid): \stdClass {
        global $USER;
        writer::reset();
        $cm = get_coursemodule_from_instance('adaptivequiz', $this->adaptivequiz->id);
        $context = \context_module::instance($cm->id);
        provider::export_user_data(new approved_contextlist($USER, 'local_catquiz', [$context->id]));
        $plugin = get_string('pluginname', 'local_catquiz');
        $data = writer::with_context($context)->get_data([$plugin, get_string('privacy:attempt', 'local_catquiz', $catattemptid)]);
        $this->assertIsObject($data, 'The attempt is exported.');
        return $data;
    }

    /**
     * Empties the caches of the attempt and of the plugin: the next reader reads the database.
     */
    private function purge(): void {
        \cache_helper::purge_all();
    }
}
