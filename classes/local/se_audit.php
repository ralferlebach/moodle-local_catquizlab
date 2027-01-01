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
 * A read-only audit of the global standard errors of a run's sittings (#197 AK04/DoD03, re-audit 2026121700).
 *
 * The sittings are read through the results' own pipeline (results_query, every validity), so the figures are those
 * the pages and exports use, beside the values stored at collection. Per run: the provenance of the run (the plugin and
 * engine versions its manifest recorded, the sittings' own root scales — more than one is a run provisioned again),
 * the sittings by source (se_source), and three sets kept apart, each with its own denominator: the stored values (as
 * collected, whatever their source), the verified values (engine root, verified or corrected — the only ones the results
 * use) and the unknown ones (unverified, missing, ambiguous, conflicting — counted, never in a figure). For the first
 * two: quantiles, coverage of the true ability by one and two standard errors, RMSE of the estimate, sittings within the
 * run's maximum SE — over all sittings and over the valid ones (the results' validity, as the pages filter). The raw
 * rows are fingerprinted before and after (SHA-256 over id and stored trace): nothing is written.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class se_audit {
    /** @var int Sittings read per page for the fingerprint. */
    public const PAGE = 500;

    /**
     * The audit of one run.
     *
     * @param int $runid The run.
     * @return array<string, mixed>
     */
    public static function run(int $runid): array {
        global $DB;

        $before = self::fingerprint($runid);
        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], 'id, manifestjson', MUST_EXIST);
        $manifest = json_decode((string) $run->manifestjson, true) ?: [];
        $thresholds = engine_validity::thresholds($runid);
        $semax = $thresholds['semax'];
        $statuses = [];
        $roots = [];
        $sets = ['stored' => [], 'verified' => []];
        $unknown = 0;
        $query = new results_query(['runid' => $runid, 'validity' => result_validity::ALL]);
        $query->whole_traces();
        foreach ($query->each_observation() as $row) {
            $status = (string) ($row['sesource'] ?? se_source::MISSING);
            $statuses[$status] = ($statuses[$status] ?? 0) + 1;
            $truth = is_numeric($row['truetheta'] ?? null) ? (float) $row['truetheta'] : null;
            $estimate = is_numeric($row['esttheta'] ?? null) ? (float) $row['esttheta'] : null;
            $valid = !empty($row['valid']);
            $stored = se_source::usable($row['sestored'] ?? null);
            $verified = in_array($status, se_source::usable_statuses(), true) ? se_source::usable($row['se'] ?? null) : null;
            if ($stored !== null) {
                $sets['stored'][] = [$stored, $truth, $estimate, $valid];
            }
            if ($verified !== null) {
                $sets['verified'][] = [$verified, $truth, $estimate, $valid];
            } else {
                $unknown++;
            }
            $root = isset($row['attemptid']) ? self::root_of_sitting((int) $row['attemptid']) : 0;
            $roots[$root] = ($roots[$root] ?? 0) + 1;
        }
        ksort($statuses);
        ksort($roots);
        $out = ['runid' => $runid, 'rule' => se_source::VERSION, 'semax' => $semax,
            'provenance' => ['plugins' => $manifest['plugins'] ?? null, 'enginegithash' => $manifest['engine']['githash'] ?? null,
                'roots' => $roots, 'reprovisioned' => count(array_filter(array_keys($roots))) > 1],
            'sittings' => array_sum($statuses), 'statuses' => $statuses, 'unknown' => $unknown];
        foreach ($sets as $name => $values) {
            $out[$name] = ['all' => self::figures($values, $semax),
                'valid' => self::figures(array_values(array_filter($values, static fn(array $v): bool => $v[3])), $semax)];
        }
        $out['fingerprint'] = ['before' => $before, 'after' => self::fingerprint($runid)];
        $out['unchanged'] = $out['fingerprint']['before'] === $out['fingerprint']['after'];

        return $out;
    }

    /**
     * The figures of one set of sittings: n, quantiles, coverage, RMSE, within the maximum SE.
     *
     * @param mixed[][] $values Per sitting [SE, truth, estimate, valid].
     * @param float|null $semax The run's maximum standard error.
     * @return array<string, mixed>
     */
    public static function figures(array $values, ?float $semax): array {
        $se = array_column($values, 0);
        $covered = ['n' => 0, 'one' => 0, 'two' => 0];
        $squares = 0.0;
        $estimates = 0;
        $within = 0;
        foreach ($values as [$value, $truth, $estimate]) {
            if ($truth !== null && $estimate !== null) {
                $error = abs($estimate - $truth);
                $squares += $error ** 2;
                $estimates++;
                $covered['n']++;
                $covered['one'] += $error <= $value ? 1 : 0;
                $covered['two'] += $error <= 2 * $value ? 1 : 0;
            }
            $within += $semax !== null && $value <= $semax ? 1 : 0;
        }

        return self::summary($se) + [
            'coverage1' => $covered['n'] > 0 ? round($covered['one'] / $covered['n'], 4) : null,
            'coverage2' => $covered['n'] > 0 ? round($covered['two'] / $covered['n'], 4) : null,
            'coveragen' => $covered['n'],
            'rmse' => $estimates > 0 ? round(sqrt($squares / $estimates), 5) : null,
            'withinsemax' => $semax === null ? null : $within,
        ];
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

    /**
     * The root scale a sitting was measured on (se_source::root_of() of its own trace).
     *
     * @param int $attemptid The sitting.
     * @return int 0 when unknown.
     */
    protected static function root_of_sitting(int $attemptid): int {
        global $DB;

        $row = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid], 'id, tracejson, digestjson');

        return $row ? se_source::root_of(trace_digest::decode($row)) : 0;
    }

    /**
     * SHA-256 over the run's sittings as stored (id, trace, digest), page by page.
     *
     * @param int $runid The run.
     * @return string
     */
    public static function fingerprint(int $runid): string {
        global $DB;

        $hash = hash_init('sha256');
        $lastid = 0;
        do {
            $rows = $DB->get_records_select(
                'local_catquizlab_attempt',
                'runid = :runid AND id > :lastid',
                ['runid' => $runid, 'lastid' => $lastid],
                'id ASC',
                'id, tracejson, digestjson',
                0,
                self::PAGE
            );
            foreach ($rows as $row) {
                $lastid = (int) $row->id;
                hash_update($hash, $row->id . "\0" . (string) $row->tracejson . "\0" . (string) $row->digestjson . "\n");
            }
        } while (count($rows) === self::PAGE);

        return hash_final($hash);
    }
}
