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
 * Which lines of Moodle's task log belong to processes a check started itself (#211).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Tells a check's own task runs from everybody else's.
 *
 * Moodle's command lines end with exit code 0 although a task failed: the failure is only in the task log. A window of time
 * and the task's class do not say whose line it is; cron runs the same tasks meanwhile. Host and process id do, within the
 * window, because a process id is used again later.
 */
final class task_log_probe {
    /** @var string[] The tasks looked at. */
    public const CLASSES = ['local_catquizlab\\task\\pipeline_tick', 'local_catquizlab\\task\\kick_pipeline'];

    /**
     * The lines of the window, own and others', and what is wrong with the own ones.
     *
     * @param mixed[] $entries The processes: entry (a name), pid, host, exit.
     * @param int $since When the first was started.
     * @param int $until When the last had ended.
     * @return array{own: array<int, array<string, mixed>>, others: array<int, array<string, mixed>>, problems: string[]}
     */
    public static function of(array $entries, int $since, int $until): array {
        global $DB;

        $mine = [];
        $problems = [];
        foreach ($entries as $entry) {
            $entry = (array) $entry;
            $name = (string) ($entry['entry'] ?? '?');
            if ((int) ($entry['pid'] ?? 0) <= 0) {
                $problems[] = $name . ': its process id is not known, so its task log cannot be told from others\'';
                continue;
            }
            $mine[(string) ($entry['host'] ?? '') . '/' . (int) $entry['pid']] = $name;
        }
        [$insql, $params] = $DB->get_in_or_equal(self::CLASSES, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_select(
            'task_log',
            "timestart >= :since AND timestart <= :until AND classname {$insql}",
            $params + ['since' => $since, 'until' => $until + 1],
            'id ASC',
            'id, classname, type, result, pid, hostname, timestart, timeend, output'
        );
        $own = $others = [];
        foreach ($rows as $row) {
            $key = (string) $row->hostname . '/' . (int) $row->pid;
            $failed = (int) $row->result !== 0;
            $line = [
                'classname' => (string) $row->classname, 'type' => (int) $row->type, 'result' => (int) $row->result,
                'pid' => (int) $row->pid, 'entry' => $mine[$key] ?? '',
                'seconds' => round((float) $row->timeend - (float) $row->timestart, 3),
                // A failed task in its own words, without what a log must not carry.
                'said' => $failed ? attempt_history::redact(trim(\core_text::substr((string) $row->output, -3000))) : '',
            ];
            if (!isset($mine[$key])) {
                $others[] = $line;
                continue;
            }
            $own[] = $line;
            if ($failed) {
                $problems[] = $line['entry'] . ' (process ' . $line['pid'] . ', ' . $line['seconds'] . ' s) failed: '
                    . $line['said'];
            }
        }

        return ['own' => $own, 'others' => $others, 'problems' => $problems];
    }
}
