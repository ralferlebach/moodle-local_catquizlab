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
 * A read-only comparison of the stored and the corrected global standard errors of a run's sittings (#197 AK04/DoD03).
 *
 * One run at a time, its collected sittings read page by page — no join over the engine's tables (the engine's
 * evidence is the copy each trace kept). Per run: how many sittings are of which provenance (se_source), the
 * quantiles of the stored and the corrected error and of their difference, the coverage of the true ability by one and
 * two standard errors under each, the RMSE (the same under both: the estimate is not touched), and how many sittings
 * pass the run's maximum standard error under each. Nothing is written: the stored values stay as they are.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class se_audit {
    /** @var int Sittings read per page. */
    public const PAGE = 500;

    /**
     * The comparison for one run.
     *
     * @param int $runid The run.
     * @return array<string, mixed>
     */
    public static function run(int $runid): array {
        global $DB;

        $thresholds = engine_validity::thresholds($runid);
        $root = (int) $thresholds['rootscaleid'];
        $semax = $thresholds['semax'];
        $out = ['runid' => $runid, 'rootscaleid' => $root, 'semax' => $semax, 'rule' => se_source::VERSION,
            'sittings' => 0, 'statuses' => [], 'stored' => [], 'corrected' => [], 'difference' => [],
            'coverage' => ['stored' => ['one' => 0, 'two' => 0, 'n' => 0], 'corrected' => ['one' => 0, 'two' => 0, 'n' => 0]],
            'rmse' => null, 'semaxpass' => ['stored' => null, 'corrected' => null]];
        $stored = [];
        $corrected = [];
        $difference = [];
        $squares = 0.0;
        $estimates = 0;
        $semaxpass = ['stored' => 0, 'corrected' => 0];
        $lastid = 0;
        do {
            $rows = $DB->get_records_select(
                'local_catquizlab_attempt',
                'runid = :runid AND id > :lastid AND tracejson IS NOT NULL',
                ['runid' => $runid, 'lastid' => $lastid],
                'id ASC',
                'id, runid, personid, tracejson',
                0,
                self::PAGE
            );
            $persons = $rows === [] ? [] : $DB->get_records_list(
                'local_catquizlab_person',
                'id',
                array_unique(array_map(static fn($r): int => (int) $r->personid, $rows)),
                '',
                'id, abilityglobal'
            );
            foreach ($rows as $row) {
                $lastid = (int) $row->id;
                $trace = trace_digest::decode($row);
                if ($trace === []) {
                    continue;
                }
                $out['sittings']++;
                $source = se_source::global($trace, $root);
                $out['statuses'][$source['status']] = ($out['statuses'][$source['status']] ?? 0) + 1;
                $old = se_source::usable($source['stored']);
                $new = $source['se'];
                $old !== null && $stored[] = $old;
                $new !== null && $corrected[] = $new;
                if ($old !== null && $new !== null) {
                    $difference[] = $old - $new;
                }
                $truth = isset($persons[(int) $row->personid]) ? (float) $persons[(int) $row->personid]->abilityglobal : null;
                $estimate = is_numeric($trace['finaltheta'] ?? null) ? (float) $trace['finaltheta'] : null;
                if ($truth !== null && $estimate !== null) {
                    $error = abs($estimate - $truth);
                    $squares += $error ** 2;
                    $estimates++;
                    foreach (['stored' => $old, 'corrected' => $new] as $kind => $se) {
                        if ($se !== null) {
                            $out['coverage'][$kind]['n']++;
                            $out['coverage'][$kind]['one'] += $error <= $se ? 1 : 0;
                            $out['coverage'][$kind]['two'] += $error <= 2 * $se ? 1 : 0;
                        }
                    }
                }
                if ($semax !== null) {
                    $semaxpass['stored'] += $old !== null && $old <= $semax ? 1 : 0;
                    $semaxpass['corrected'] += $new !== null && $new <= $semax ? 1 : 0;
                }
            }
        } while (count($rows) === self::PAGE);
        ksort($out['statuses']);
        $out['stored'] = self::summary($stored);
        $out['corrected'] = self::summary($corrected);
        $out['difference'] = self::summary($difference);
        foreach (['stored', 'corrected'] as $kind) {
            $n = $out['coverage'][$kind]['n'];
            $out['coverage'][$kind]['one'] = $n > 0 ? round($out['coverage'][$kind]['one'] / $n, 4) : null;
            $out['coverage'][$kind]['two'] = $n > 0 ? round($out['coverage'][$kind]['two'] / $n, 4) : null;
        }
        $out['rmse'] = $estimates > 0 ? round(sqrt($squares / $estimates), 5) : null;
        $out['semaxpass'] = $semax === null ? ['stored' => null, 'corrected' => null] : $semaxpass;

        return $out;
    }

    /**
     * n, mean and the 5/50/95 % quantiles of a list, nearest rank.
     *
     * @param float[] $values The values.
     * @return array{n: int, mean: ?float, p05: ?float, p50: ?float, p95: ?float}
     */
    public static function summary(array $values): array {
        $n = count($values);
        if ($n === 0) {
            return ['n' => 0, 'mean' => null, 'p05' => null, 'p50' => null, 'p95' => null];
        }
        sort($values);
        $at = static fn(float $p): float => round($values[max(0, (int) ceil($p * $n) - 1)], 5);

        return ['n' => $n, 'mean' => round(array_sum($values) / $n, 5), 'p05' => $at(0.05), 'p50' => $at(0.5),
            'p95' => $at(0.95)];
    }
}
