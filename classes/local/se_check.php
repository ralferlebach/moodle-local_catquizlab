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
 * The global θ and SE of real sittings, everywhere they are shown, against the engine and an explicit Fisher
 * reference (#197 DoD02, re-audit 2026121700): a regression a worker run of any strategy ends with.
 *
 * Per collected sitting: the engine's record of its own CAT attempt (the attempt's JSON: θ and SE of the root scale,
 * the row's θ) | the trace (finaltheta, finalse, finalsesource) | the results row (what pages, scatter and fallbacks use)
 * | the attempt CSV | the research package's attempts table — and the reference 1/√I, I = Σ a²·P·(1−P) at the engine's
 * root θ over the engine's productive root items (answered, played on the root, not a pilot by the engine's own
 * per-question record; unanswered questions out) at the parameters the lab gave the engine, with its counts. Read only.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class se_check {
    /** @var float Agreement of the shown values with the engine's (the table keeps four decimals, exports five). */
    public const TOLERANCE = 0.0001;

    /** @var float Largest relative deviation of the engine's SE from the Fisher reference (θ rounded to 2 decimals). */
    public const FISHER = 0.02;

    /** @var string Every surface shows the engine's SE, and it agrees with the Fisher reference. */
    public const MATCH = 'MATCH';

    /** @var string The engine kept no root SE and no surface shows one: unknown everywhere, said as such (#197 AK03). */
    public const UNKNOWN = 'UNKNOWN';

    /** @var string Anything else: a surface that differs, a value where the engine has none, no trace, no record. */
    public const MISMATCH = 'MISMATCH';

    /**
     * Check the collected sittings of runs.
     *
     * @param int[] $runids The runs.
     * @return array{sittings: array<int, array<string, mixed>>, mismatches: int, checked: int, expected: int, matches: int,
     *     unknown: int, unanswered: int, local: int, localknown: int}
     */
    public static function runs(array $runids): array {
        $out = ['sittings' => [], 'mismatches' => 0, 'checked' => 0, 'expected' => 0, 'matches' => 0, 'unknown' => 0,
            'unanswered' => 0, 'local' => 0, 'localknown' => 0];
        foreach ($runids as $runid) {
            $out['expected'] += count(self::expected((int) $runid));
            foreach (self::run((int) $runid) as $row) {
                $out['sittings'][] = $row;
                $out['checked']++;
                $out['mismatches'] += $row['verdict'] === self::MISMATCH ? 1 : 0;
                $out['matches'] += $row['verdict'] === self::MATCH ? 1 : 0;
                $out['unknown'] += $row['verdict'] === self::UNKNOWN ? 1 : 0;
                $out['unanswered'] += ($row['counts']['unanswered'] ?? 0) > 0 ? 1 : 0;
                $out['local'] += count($row['local'] ?? []);
                $out['localknown'] += count(array_filter((array) ($row['local'] ?? []), static fn(array $l): bool =>
                    $l['engine'] !== null));
            }
        }

        return $out;
    }

    /**
     * Whether a report passes (#197 DoD02, re-audit 2026122100): every expected sitting checked — none skipped, also
     * without a trace —, none a mismatch, at least one with the engine's SE (a check of only unknowns proves nothing).
     *
     * @param mixed[] $report runs().
     * @return bool
     */
    public static function passes(array $report): bool {
        // Local scales too (re-audit 2026122200): where the design has subscales, unknowns alone prove nothing.
        return $report['expected'] > 0 && $report['checked'] === $report['expected'] && $report['mismatches'] === 0
            && $report['matches'] > 0 && ((int) ($report['local'] ?? 0) === 0 || (int) ($report['localknown'] ?? 0) > 0);
    }

    /**
     * The sittings a run must be checked for: every one collected or validated since. Each of them has ended with its
     * results; one without a trace is a finding, not a sitting to leave out.
     *
     * @param int $runid The run.
     * @return int[] Their ids.
     */
    public static function expected(int $runid): array {
        global $DB;

        $ended = [attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED];
        [$insql, $params] = $DB->get_in_or_equal($ended, SQL_PARAMS_NAMED, 'st');
        $select = "runid = :runid AND status {$insql}";
        $ids = $DB->get_fieldset_select('local_catquizlab_attempt', 'id', $select, ['runid' => $runid] + $params);

        return array_map('intval', $ids);
    }

    /**
     * One run.
     *
     * @param int $runid The run.
     * @return array<int, array<string, mixed>> One row per collected sitting.
     */
    public static function run(int $runid): array {
        global $DB;

        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], 'id, experimentid', MUST_EXIST);
        $items = $DB->get_records(
            'local_catquizlab_item',
            ['runid' => $runid],
            '',
            'questionid, storeddifficulty, discrimination, guessing'
        );
        $rows = [];
        foreach ((new results_query(['runid' => $runid, 'validity' => result_validity::ALL]))->each_observation() as $row) {
            $rows[(int) $row['attemptid']] = $row;
        }
        $csv = self::table(results_export::to_csv(results_export::dataset(
            new results_query(['runid' => $runid, 'validity' => result_validity::ALL]),
            'attempt'
        )));
        $research = self::research((int) $run->experimentid, $runid);
        $subscales = self::subscales($runid);
        $map = (new results_query(['runid' => $runid]))->scale_maps()[$runid] ?? [];
        $categories = $DB->get_records_select_menu(
            'local_catquizlab_scalemap',
            'runid = :r AND level = :l',
            ['r' => $runid, 'l' => scale_provisioner::LEVEL_CATEGORY],
            'id',
            'catscaleid, nodekey'
        );
        $out = [];
        $expected = self::expected($runid);
        $sittings = $expected === [] ? [] : $DB->get_records_list(
            'local_catquizlab_attempt',
            'id',
            $expected,
            'id',
            'id, runid, engineattemptid, tracejson, digestjson'
        );
        $none = ['theta' => null, 'se' => null, 'scalethetas' => [], 'thetarow' => null, 'catattemptid' => 0, 'pilots' => null];
        foreach ($sittings as $sitting) {
            $trace = $sitting->tracejson === null ? [] : trace_digest::decode($sitting);
            if ($trace === []) {
                // An ended sitting without its trace: nothing to check it against, and not a sitting to leave out.
                $out[] = ['sitting' => (int) $sitting->id, 'runid' => $runid, 'root' => 0, 'engine' => $none,
                    'shown' => ['trace' => null, 'results' => $rows[(int) $sitting->id]['se'] ?? null,
                        'csv' => $csv[(int) $sitting->id]['se'] ?? null, 'research' => $research[(int) $sitting->id]['se'] ?? null],
                    'thetas' => [], 'fisher' => null, 'deviation' => null,
                    'counts' => ['presented' => 0, 'answered' => 0, 'productive' => 0, 'pilot' => 0, 'unanswered' => 0,
                        'withparams' => 0],
                    'local' => [], 'problems' => ['no trace'], 'verdict' => self::MISMATCH];
                continue;
            }
            $root = se_source::root_of($trace);
            $engine = self::engine((int) $sitting->engineattemptid, $root);
            $reference = self::reference($trace, $root, $engine['theta'], $items, $engine['pilots']);
            $fisher = $reference['fisher'];
            $shown = ['trace' => $trace['finalse'] ?? null, 'results' => $rows[(int) $sitting->id]['se'] ?? null,
                'csv' => $csv[(int) $sitting->id]['se'] ?? null, 'research' => $research[(int) $sitting->id]['se'] ?? null];
            $thetas = ['trace' => $trace['finaltheta'] ?? null, 'results' => $rows[(int) $sitting->id]['esttheta'] ?? null,
                'csv' => $csv[(int) $sitting->id]['esttheta'] ?? null,
                'research' => $research[(int) $sitting->id]['esttheta'] ?? null];
            $problems = [];
            $unknown = false;
            if ($engine['se'] === null) {
                // Unknown is a result where it is unknown everywhere (#197 AK03): no surface may show a number then.
                $unknown = true;
                foreach ($shown as $where => $value) {
                    if (is_numeric($value)) {
                        $problems[] = "SE $where " . var_export($value, true) . ' without the engine\'s';
                    }
                }
                if (!isset($rows[(int) $sitting->id])) {
                    $problems[] = 'not in the results';
                }
            } else {
                foreach ($shown as $where => $value) {
                    if (!is_numeric($value) || abs((float) $value - $engine['se']) > self::TOLERANCE) {
                        $problems[] = "SE $where " . var_export($value, true);
                    }
                }
                foreach ($thetas as $where => $value) {
                    $off = !is_numeric($value) || abs((float) $value - (float) $engine['thetarow']) > 0.001;
                    if ($engine['thetarow'] !== null && $off) {
                        $problems[] = "θ $where " . var_export($value, true);
                    }
                }
                if (isset($trace['finalthetasource']) && $trace['finalthetasource'] !== se_source::ENGINE_ROOT) {
                    $problems[] = 'θ source ' . $trace['finalthetasource'];
                }
                if (($trace['finalsesource'] ?? '') !== se_source::ENGINE_ROOT) {
                    $problems[] = 'source ' . ($trace['finalsesource'] ?? 'none');
                }
            }
            $deviation = $fisher !== null && $engine['se'] !== null ? ($fisher - $engine['se']) / $engine['se'] : null;
            if (!$unknown && ($deviation === null || abs($deviation) > self::FISHER)) {
                $problems[] = 'Fisher ' . var_export($fisher, true);
            }
            $profiles = $research['profiles'][(int) $sitting->id] ?? [];
            $local = self::local(
                (int) $sitting->id,
                (int) $sitting->engineattemptid,
                $root,
                $trace,
                $map,
                $subscales,
                $profiles,
                $categories
            );
            foreach ($local as $index => $scale) {
                // The same reference for each local SE (#197 DoD02): 1/√I at the scale's own θ over its productive items.
                $at = self::reference(
                    $trace,
                    $scale['scaleid'],
                    $engine['scalethetas'][$scale['scaleid']] ?? null,
                    $items,
                    $engine['pilots']
                );
                $off = $at['fisher'] !== null && $scale['engine'] !== null
                    ? ($at['fisher'] - $scale['engine']) / $scale['engine'] : null;
                $local[$index] += ['theta' => $engine['scalethetas'][$scale['scaleid']] ?? null, 'fisher' => $at['fisher'],
                    'deviation' => $off, 'productive' => $at['counts']['productive']];
                if ($scale['engine'] !== null && ($off === null || abs($off) > self::FISHER)) {
                    $scale['problems'][] = 'Fisher ' . var_export($at['fisher'], true);
                    $local[$index]['problems'] = $scale['problems'];
                }
                foreach ($scale['problems'] as $problem) {
                    $problems[] = 'scale ' . $scale['key'] . ': ' . $problem;
                }
            }
            $out[] = ['sitting' => (int) $sitting->id, 'runid' => $runid, 'root' => $root, 'engine' => $engine,
                'shown' => $shown, 'thetas' => $thetas, 'fisher' => $fisher, 'deviation' => $deviation,
                'counts' => $reference['counts'], 'local' => $local, 'problems' => $problems,
                'verdict' => $problems !== [] ? self::MISMATCH : ($unknown ? self::UNKNOWN : self::MATCH)];
        }
        // A row in a table for a sitting that has not ended with its results: shown as if it had (fail-closed).
        $shownids = array_merge(array_keys($rows), array_keys($csv), array_keys(array_diff_key($research, ['profiles' => 1])));
        $unexpected = array_diff(array_unique($shownids), $expected);
        foreach ($unexpected as $id) {
            $out[] = ['sitting' => (int) $id, 'runid' => $runid, 'root' => 0, 'engine' => $none,
                'shown' => ['trace' => null, 'results' => $rows[$id]['se'] ?? null, 'csv' => $csv[$id]['se'] ?? null,
                    'research' => $research[$id]['se'] ?? null],
                'thetas' => [], 'fisher' => null, 'deviation' => null,
                'counts' => ['presented' => 0, 'answered' => 0, 'productive' => 0, 'pilot' => 0, 'unanswered' => 0,
                    'withparams' => 0],
                'local' => [], 'problems' => ['shown, but not an ended sitting of the run'], 'verdict' => self::MISMATCH];
        }

        return $out;
    }

    /**
     * The reference of a sitting: 1/√I at θ over the engine's productive root items, and what it counted.
     *
     * Presented questions are those of the trace; answered ones have a numeric response; pilots are the answered ones
     * the engine recorded as pilots (its per-question record — its played lists keep them); productive ones are the
     * other answered ones the engine played on the root; unanswered the presented rest. Productive questions without
     * parameters in the run, or no pilot record, leave the reference unknown rather than smaller.
     *
     * @param mixed[] $trace The trace.
     * @param int $root The sitting's root scale.
     * @param ?float $theta The engine's root θ (null: no reference).
     * @param \stdClass[] $items The run's items by question id (storeddifficulty, discrimination, guessing).
     * @param int[]|null $pilots The engine's pilots of the attempt; null: no record.
     * @return array{fisher: ?float, information: float, counts: array<string, int>}
     */
    public static function reference(array $trace, int $root, ?float $theta, array $items, ?array $pilots): array {
        $byscale = array_map('intval', (array) ($trace['progress']['playedquestionsbyscale'][$root] ?? []));
        $responses = (array) ($trace['responses'] ?? []);
        $presented = array_values(array_unique(array_map('intval', (array) ($trace['items'] ?? []))));
        $answered = array_values(array_filter($presented, static fn(int $q): bool => is_numeric($responses[$q] ?? null)));
        $pilotset = array_map('intval', (array) $pilots);
        $piloted = array_values(array_intersect($answered, $pilotset));
        $productive = array_values(array_diff(array_intersect($answered, $byscale), $pilotset));
        $information = 0.0;
        $withparams = 0;
        foreach ($productive as $q) {
            if (isset($items[$q]) && $theta !== null) {
                $withparams++;
                $information += precision::item_information(
                    $theta,
                    (float) $items[$q]->storeddifficulty,
                    (float) $items[$q]->discrimination,
                    (float) ($items[$q]->guessing ?? 0.0)
                );
            }
        }

        $known = $theta !== null && $pilots !== null && $withparams === count($productive);

        return ['fisher' => $known ? precision::standard_error($information) : null,
            'information' => $information,
            'counts' => ['presented' => count($presented), 'answered' => count($answered), 'productive' => count($productive),
                'pilot' => count($piloted), 'unanswered' => count($presented) - count($answered),
                'withparams' => $withparams]];
    }

    /**
     * The engine's record of a host attempt's CAT attempt: the root's θ and SE in its JSON, the row's θ.
     *
     * @param int $hostattemptid The adaptivequiz attempt.
     * @param int $root The root scale.
     * @return array{theta: ?float, se: ?float, scalethetas: array<int, float>, thetarow: ?float, catattemptid: int,
     *     pilots: ?int[]}
     */
    protected static function engine(int $hostattemptid, int $root): array {
        global $DB;

        $aq = $DB->get_record('adaptivequiz_attempt', ['id' => $hostattemptid], 'id, userid');
        $cat = $aq ? $DB->get_record_select(
            'local_catquiz_attempts',
            "attemptid = :a AND userid = :u AND component IN ('adaptivequiz', 'mod_adaptivequiz')",
            ['a' => $hostattemptid, 'u' => (int) $aq->userid]
        ) : false;
        $json = $cat ? (json_decode((string) $cat->json, true) ?: []) : [];

        return ['theta' => is_numeric($json['personabilities'][$root] ?? null) ? (float) $json['personabilities'][$root] : null,
            'se' => se_source::usable($json['se'][$root] ?? null),
            'scalethetas' => array_map('floatval', array_filter((array) ($json['personabilities'] ?? []), 'is_numeric')),
            'thetarow' => $cat ? (float) $cat->personability_after_attempt : null,
            'catattemptid' => $cat ? (int) $cat->id : 0, 'pilots' => attempt_collector::read_engine_pilots($cat)];
    }

    /**
     * A CSV text as rows keyed by attempt id.
     *
     * @param string $text The CSV.
     * @return array<int, array<string, string>>
     */
    protected static function table(string $text): array {
        $lines = array_map(
            static fn(string $l): array => str_getcsv($l, ',', '"', ''),
            explode("\n", trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $text)))
        );
        $head = [];
        $out = [];
        foreach ($lines as $index => $line) {
            $line = array_map('strval', $line);
            if ($index === 0) {
                $head = $line;
                continue;
            }
            if (count($line) === count($head)) {
                $row = array_combine($head, $line);
                $out[(int) ($row['attemptid'] ?? 0)] = $row;
            }
        }

        return $out;
    }

    /**
     * The research package's attempts table of a run, and its local SEs (estimated_profiles) under 'profiles'.
     *
     * @param int $experimentid The experiment.
     * @param int $runid The run.
     * @return array<int|string, array<mixed>>
     */
    protected static function research(int $experimentid, int $runid): array {
        $zip = make_request_directory() . '/research.zip';
        research_package::write_file(['experimentid' => $experimentid, 'runid' => $runid,
            'validity' => result_validity::ALL], $zip);
        $archive = new \ZipArchive();
        $out = [];
        $profiles = [];
        if ($archive->open($zip) === true) {
            for ($i = 0; $i < $archive->numFiles; $i++) {
                $name = (string) $archive->getNameIndex($i);
                if (preg_match('~(^|/)attempts\.csv$~', $name) && !str_contains($name, 'reference_')) {
                    $out = self::table((string) $archive->getFromIndex($i));
                } else if (preg_match('~(^|/)estimated_profiles\.csv$~', $name) && !str_contains($name, 'reference_')) {
                    $profiles = self::scale_table((string) $archive->getFromIndex($i));
                }
            }
            $archive->close();
        }

        return $out + ['profiles' => $profiles];
    }

    /**
     * Local SEs of a CSV of the subscale level, by sitting and "category:subscale".
     *
     * @param string $text The CSV (columns attemptid, category, subscale, localse).
     * @return array<int, array<string, string>>
     */
    protected static function scale_table(string $text): array {
        $out = [];
        $lines = array_map(
            static fn(string $l): array => str_getcsv($l, ',', '"', ''),
            explode("\n", trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $text)))
        );
        $head = array_map('strval', (array) array_shift($lines));
        foreach ($lines as $line) {
            if (count($line) !== count($head)) {
                continue;
            }
            $row = array_combine($head, array_map('strval', $line));
            $out[(int) ($row['attemptid'] ?? 0)][(int) ($row['category'] ?? 0) . ':' . (int) ($row['subscale'] ?? 0)] =
                (string) ($row['localse'] ?? '');
        }

        return $out;
    }

    /**
     * The local SEs of a run as the subscale CSV gives them.
     *
     * @param int $runid The run.
     * @return array<int, array<string, string>>
     */
    protected static function subscales(int $runid): array {
        return self::scale_table(results_export::to_csv(results_export::dataset(
            new results_query(['runid' => $runid, 'validity' => result_validity::ALL]),
            results_export::LEVEL_SUBSCALE
        )));
    }

    /**
     * Every local scale of a sitting the engine estimated (#197 DoD02, re-audit 2026122100): the engine's own SE of the
     * scale in its attempt record, against the trace, the subscale CSV and the research package. A scale the design
     * does not map is said, not left out; one with no SE at the engine must show none anywhere.
     *
     * @param int $sittingid The sitting.
     * @param int $hostattemptid Its host attempt.
     * @param int $root The root scale (not a local one).
     * @param mixed[] $trace The trace.
     * @param string[] $map Engine scale id => "category:subscale".
     * @param string[][] $csv The subscale CSV's local SEs.
     * @param string[] $profiles The package's local SEs of this sitting.
     * @param string[] $categories The run's categories by engine scale id.
     * @return array<array{scaleid: int, key: string, engine: ?float, trace: mixed, csv: mixed, research: mixed,
     *     problems: string[]}>
     */
    protected static function local(
        int $sittingid,
        int $hostattemptid,
        int $root,
        array $trace,
        array $map,
        array $csv,
        array $profiles,
        array $categories
    ): array {
        global $DB;

        $aq = $DB->get_record('adaptivequiz_attempt', ['id' => $hostattemptid], 'id, userid');
        $cat = $aq ? $DB->get_record_select(
            'local_catquiz_attempts',
            "attemptid = :a AND userid = :u AND component IN ('adaptivequiz', 'mod_adaptivequiz')",
            ['a' => $hostattemptid, 'u' => (int) $aq->userid]
        ) : false;
        $json = $cat ? (json_decode((string) $cat->json, true) ?: []) : [];
        $engine = array_filter((array) ($json['se'] ?? []), static fn($v): bool => se_source::usable($v) !== null);

        return self::compare_local(
            $engine,
            (array) ($trace['scalestandarderrors'] ?? []),
            $root,
            $map,
            $csv[$sittingid] ?? [],
            $profiles,
            $categories
        );
    }

    /**
     * The local scales of one sitting compared, against the design's expected set (re-audit 2026122200): every subscale
     * the design maps is one entry — one the engine and the trace leave out is unknown, and a surface that shows a value
     * for it is a problem —; a subscale with values under two of its engine scales is ambiguous; an engine scale with an
     * SE that the design does not map, other than the root, is said, not left out.
     *
     * @param mixed[] $engine The engine's usable local SEs by engine scale.
     * @param mixed[] $traced The trace's local SEs by engine scale.
     * @param int $root The root scale.
     * @param string[] $map Engine scale id => "category:subscale" (the design's subscales).
     * @param string[] $csvrow The subscale CSV's local SEs of the sitting, by key.
     * @param string[] $profiles The package's local SEs of the sitting, by key.
     * @param string[] $categories The design's categories by engine scale id.
     * @return array<array{scaleid: int, key: string, engine: ?float, trace: mixed, csv: mixed, research: mixed,
     *     problems: string[]}>
     */
    public static function compare_local(
        array $engine,
        array $traced,
        int $root,
        array $map,
        array $csvrow,
        array $profiles,
        array $categories = []
    ): array {
        $owners = [];
        foreach ($map as $scaleid => $key) {
            $owners[(string) $key][] = (int) $scaleid;
        }
        $has = static fn(int $id): bool => se_source::usable($engine[$id] ?? null) !== null
            || is_numeric($traced[$id] ?? null);
        $out = [];
        // Engine scales with a local SE outside the design's subscales (other than the root): said, not left out.
        $mapped = array_map('intval', array_keys($map));
        $outside = array_diff(array_unique(array_merge(
            array_map('intval', array_keys($engine)),
            array_map('intval', array_keys($traced))
        )), $mapped, [$root], array_map('intval', array_keys($categories)));
        sort($outside);
        // The design's categories, between root and subscales: the engine estimates them, the trace keeps them, and no
        // table shows them by design (they have no column) — engine against trace.
        foreach ($categories as $scaleid => $key) {
            $se = se_source::usable($engine[$scaleid] ?? null);
            $value = $traced[$scaleid] ?? null;
            if ($se === null && !is_numeric($value)) {
                continue;
            }
            $off = $se === null || !is_numeric($value) || abs((float) $value - $se) > self::TOLERANCE;
            $out[] = ['scaleid' => (int) $scaleid, 'key' => (string) $key, 'engine' => $se, 'trace' => $value, 'csv' => null,
                'research' => null, 'problems' => $off ? ['local SE trace ' . var_export($value, true)] : []];
        }
        foreach ($outside as $scaleid) {
            if ($scaleid > 0 && $has($scaleid)) {
                $out[] = ['scaleid' => $scaleid, 'key' => '', 'engine' => se_source::usable($engine[$scaleid] ?? null),
                    'trace' => $traced[$scaleid] ?? null, 'csv' => null, 'research' => null,
                    'problems' => ['local SE of a scale the design does not map']];
            }
        }
        // Every subscale of the design once (a key may stand for the scales of several generations): the one with the
        // sitting's values; none of them with a value — unknown, and no surface may show one; two of them — ambiguous.
        ksort($owners);
        foreach ($owners as $key => $scaleids) {
            sort($scaleids);
            $with = array_values(array_filter($scaleids, $has));
            $scaleid = $with[0] ?? $scaleids[0];
            $se = se_source::usable($engine[$scaleid] ?? null);
            $values = ['trace' => $traced[$scaleid] ?? null, 'csv' => $csvrow[$key] ?? null,
                'research' => $profiles[$key] ?? null];
            $problems = [];
            if (count($with) > 1) {
                $problems[] = 'subscale ' . $key . ': values under ' . count($with) . ' engine scales (' . implode(',', $with)
                    . '): ambiguous';
            }
            foreach ($values as $where => $value) {
                if ($se === null ? is_numeric($value) : (!is_numeric($value) || abs((float) $value - $se) > self::TOLERANCE)) {
                    $problems[] = "local SE $where " . var_export($value, true) . ($se === null ? ' without the engine\'s' : '');
                }
            }
            $out[] = ['scaleid' => $scaleid, 'key' => $key, 'engine' => $se] + $values + ['problems' => $problems];
        }

        return $out;
    }

    /**
     * The research package's R re-analysis of an experiment against the dashboard, fail-closed (#197 DoD02, re-audit
     * 2026122100: the paired script ran no R comparison). Passes only when R ends without error, every figure it
     * computes is the dashboard's, and the SE figures are among them: the global SE (overview), the coverage of the
     * local SE (robustness: within one and two SE) and the SE after each step (test flow).
     *
     * @param int $experimentid The experiment.
     * @param string $rscript The Rscript binary.
     * @return array{ok: bool, status: int, figures: int, failed: int, se: array{global: int, local: int, steps: int},
     *     output: string[]}
     */
    public static function reanalysis(int $experimentid, string $rscript): array {
        $dir = make_request_directory();
        $zip = $dir . '/package.zip';
        research_package::write_file(['experimentid' => $experimentid, 'validity' => result_validity::ALL], $zip);
        $archive = new \ZipArchive();
        if ($archive->open($zip) === true) {
            $archive->extractTo($dir . '/package');
            $archive->close();
        }
        $root = $dir . '/package';
        $command = escapeshellarg($rscript) . ' ' . escapeshellarg($root . '/reanalysis/run_all.R') . ' '
            . escapeshellarg($root) . ' --out=' . escapeshellarg($root . '/out') . ' 2>&1';
        $output = [];
        $status = 1;
        exec($command, $output, $status);
        $out = ['ok' => false, 'status' => $status, 'figures' => 0, 'failed' => 0,
            'se' => ['global' => 0, 'local' => 0, 'steps' => 0], 'output' => array_slice($output, -20)];
        $file = $root . '/out/comparison.csv';
        if (!is_readable($file)) {
            return $out;
        }
        $handle = fopen($file, 'r');
        if ($handle === false) {
            return $out;
        }
        $head = fgetcsv($handle, null, ',', '"', '');
        if (!is_array($head)) {
            fclose($handle);
            return $out;
        }
        $head = array_map('strval', $head);
        while (($line = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if (count($line) !== count($head)) {
                continue;
            }
            $row = array_combine($head, $line);
            $out['figures']++;
            $out['failed'] += $row['status'] === 'PASS' ? 0 : 1;
            $out['se']['global'] += $row['tab'] === 'overview' && $row['metric'] === 'se' ? 1 : 0;
            $out['se']['local'] += $row['tab'] === 'robustness' && in_array($row['metric'], ['within1se', 'within2se'], true)
                ? 1 : 0;
            $out['se']['steps'] += $row['tab'] === 'testflow' && $row['metric'] === 'se' ? 1 : 0;
        }
        fclose($handle);
        $out['ok'] = $out['status'] === 0 && $out['figures'] > 0 && $out['failed'] === 0 && $out['se']['global'] > 0
            && $out['se']['local'] > 0 && $out['se']['steps'] > 0;

        return $out;
    }
}
