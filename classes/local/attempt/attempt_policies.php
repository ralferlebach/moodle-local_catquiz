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

use stdClass;

/**
 * The policies an attempt was decided by (issues #181/#182 AK04), durably.
 *
 * While the attempt runs, its progress head holds them (`progress::record_policies()`): each request of the attempt
 * reads the policies once and adds an entry when they differ from the last one. At the end the finaliser copies them
 * into the result of the CAT attempt (`local_catquiz_attempts.json`, key `policies`), which stays when the retention
 * removes the working state (issue #177) and goes into the export of the attempt and the privacy export.
 *
 * An attempt with nothing recorded is `unknown` - it ran before 1.3.2 (2026120103) / 1.2.2 (2026120102), or its working
 * state is gone without a copy. Unknown is never read as a policy, neither as "off" nor as the default.
 *
 * @package    local_catquiz
 * @copyright  2026 onwards Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class attempt_policies {
    /** @var string Recorded with the attempt. */
    public const RECORDED = 'recorded';

    /** @var string Nothing recorded: an attempt from before, or its working state is gone. */
    public const UNKNOWN = 'unknown';

    /**
     * The policies of a CAT attempt: from its result once finalised, from its working state while it runs.
     *
     * @param int $catattemptid local_catquiz_attempts.id
     * @return array ['status' => recorded|unknown, 'source' => attempt|progress|null, 'entries' => [...],
     *      'dropped' => int]
     */
    public static function of(int $catattemptid): array {
        global $DB;
        $json = $DB->get_field('local_catquiz_attempts', 'json', ['id' => $catattemptid]);
        $stored = self::from_json($json === false ? null : (string) $json);
        if ($stored !== null) {
            return ['status' => self::RECORDED, 'source' => 'attempt'] + $stored;
        }
        $head = $DB->get_field('local_catquiz_progress', 'json', ['attemptid' => $catattemptid]);
        $running = self::from_progress($head === false ? null : (string) $head);
        if ($running !== null) {
            return ['status' => self::RECORDED, 'source' => 'progress'] + $running;
        }
        return ['status' => self::UNKNOWN, 'source' => null, 'entries' => [], 'dropped' => 0];
    }

    /**
     * Copies the policies of the working state into the result of a CAT attempt, for the finaliser. A result that has
     * them already, or a working state without any, is left as it is.
     *
     * @param stdClass $catattempt local_catquiz_attempts row, changed in place
     * @return bool whether they were copied
     */
    public static function persist(stdClass $catattempt): bool {
        global $DB;
        $result = json_decode((string) ($catattempt->json ?? ''), true);
        $result = is_array($result) ? $result : [];
        if (isset($result['policies'])) {
            return false;
        }
        $head = $DB->get_field('local_catquiz_progress', 'json', ['attemptid' => $catattempt->id]);
        $policies = self::from_progress($head === false ? null : (string) $head);
        if ($policies === null) {
            return false;
        }
        $result['policies'] = $policies;
        $catattempt->json = json_encode($result);
        return true;
    }

    /**
     * One line for an export: each entry as `from answer: population, time penalty`, entries separated by `|`; or
     * `unknown`.
     *
     * @param array $policies of of()
     * @return string e.g. `0:population=50(default),timepenalty=10d(config)|2:population=off(config),...`
     */
    public static function summary(array $policies): string {
        if ($policies['status'] !== self::RECORDED) {
            return self::UNKNOWN;
        }
        $parts = [];
        foreach ($policies['entries'] as $entry) {
            $population = $entry['policy']['population'] ?? [];
            $timepenalty = $entry['policy']['timepenalty'] ?? [];
            $parts[] = sprintf(
                '%d:population=%s(%s),timepenalty=%s(%s)',
                (int) ($entry['fromanswer'] ?? 0),
                empty($population['enabled']) ? 'off' : (int) ($population['threshold'] ?? 0),
                (string) ($population['source'] ?? ''),
                empty($timepenalty['enabled']) ? 'off' : ((int) ($timepenalty['days'] ?? 0)) . 'd',
                (string) ($timepenalty['source'] ?? '')
            );
        }
        $dropped = (int) ($policies['dropped'] ?? 0);
        return implode('|', $parts) . ($dropped > 0 ? "|+{$dropped} dropped" : '');
    }

    /**
     * The policies in a stored result.
     *
     * @param string|null $json
     * @return array|null ['entries' => [...], 'dropped' => int]
     */
    private static function from_json(?string $json): ?array {
        $result = json_decode((string) $json, true);
        if (!is_array($result) || !isset($result['policies']['entries']) || !is_array($result['policies']['entries'])) {
            return null;
        }
        return ['entries' => $result['policies']['entries'], 'dropped' => (int) ($result['policies']['dropped'] ?? 0)];
    }

    /**
     * The policies in a progress head.
     *
     * @param string|null $json
     * @return array|null ['entries' => [...], 'dropped' => int]; null without any
     */
    private static function from_progress(?string $json): ?array {
        $head = json_decode((string) $json, true);
        if (!is_array($head) || empty($head['policies']) || !is_array($head['policies'])) {
            return null;
        }
        return ['entries' => array_values($head['policies']), 'dropped' => (int) ($head['policiesdropped'] ?? 0)];
    }
}
