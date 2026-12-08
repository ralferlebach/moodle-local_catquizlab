<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_catquizlab\local;

/**
 * A run's progress as an export reads it: the figures the page, the poll and the forecast show, from the same snapshot
 * (#180 AK05, 0.7.90).
 *
 * Until 0.7.89 a run's export held its answer matrix only; how far the run was when it was exported — how many sittings
 * collected, on hold, failed for good, how many questions ahead — had to be read off the page. Now the export writes
 * them beside it, one row per figure, with its unit: sittings, executions and questions apart, the total of the
 * questions with its kind (exact, estimate, upper bound, unknown), the remaining time with its reliability.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class progress_export {
    /** @var string[] The columns. */
    public const COLUMNS = ['measure', 'unit', 'value', 'kind'];

    /**
     * The run's progress as a table (run_exporter's columns and rows).
     *
     * @param int $runid The run.
     * @param array<mixed>|null $snapshot Its experiment's live_progress::snapshot(), when it is at hand.
     * @return array{columns: string[], rows: array<array<mixed>>, xml: string[]}
     */
    public static function table(int $runid, ?array $snapshot = null): array {
        global $DB;

        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid], MUST_EXIST);
        $snapshot = $snapshot ?? live_progress::snapshot($experimentid);
        $row = array_column($snapshot['runs'], null, 'runid')[$runid] ?? null;
        $time = array_column($snapshot['time']['runs'] ?? [], null, 'runid')[$runid] ?? null;
        $rows = [];
        $add = static function (string $measure, string $unit, mixed $value, string $kind = '') use (&$rows): void {
            $rows[] = ['measure' => $measure, 'unit' => $unit, 'value' => $value === null ? '' : $value, 'kind' => $kind];
        };
        $add('computed', 'unixtime', (int) ($snapshot['time']['computed'] ?? time()));
        if ($row === null) {
            return ['columns' => self::COLUMNS, 'rows' => $rows, 'xml' => ['progress', 'figure']];
        }
        $sittings = ['total' => 'planned', 'done' => 'collected', 'inflight' => 'inflight', 'queued' => 'queued',
            'tracepending' => 'tracepending', 'heldsittings' => 'held', 'failed' => 'failedforgood',
            'cancelled' => 'cancelled'];
        foreach ($sittings as $key => $measure) {
            $add($measure, 'sittings', (int) ($row[$key] ?? 0));
        }
        $add('partial', 'executions', (int) ($row['partialexecutions'] ?? 0));
        $q = $row['questions'];
        $kind = (string) ($q['kind'] ?? '');
        $add('expected', 'questions', $q['expected'] ?? null, $kind);
        $add('done', 'questions', (int) ($q['done'] ?? 0));
        $add('remaining', 'questions', $q['remaining'] ?? null, $kind);
        foreach (['held', 'discarded', 'unknown'] as $key) {
            $add($key, 'questions', (int) ($q[$key] ?? 0));
        }
        if ($time !== null) {
            $reliability = (string) ($time['reliability'] ?? '');
            $add('remaining', 'seconds', $time['remaining'] ?? null, $reliability);
            $add('finish', 'unixtime', $time['finish'] ?? null, $reliability);
        }

        return ['columns' => self::COLUMNS, 'rows' => $rows, 'xml' => ['progress', 'figure']];
    }
}
