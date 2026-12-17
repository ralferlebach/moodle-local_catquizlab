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

    /**
     * Check the collected sittings of runs.
     *
     * @param int[] $runids The runs.
     * @return array{sittings: array<int, array<string, mixed>>, mismatches: int, checked: int}
     */
    public static function runs(array $runids): array {
        $out = ['sittings' => [], 'mismatches' => 0, 'checked' => 0];
        foreach ($runids as $runid) {
            foreach (self::run((int) $runid) as $row) {
                $out['sittings'][] = $row;
                $out['checked']++;
                $out['mismatches'] += $row['verdict'] === 'MATCH' ? 0 : 1;
            }
        }

        return $out;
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
        $out = [];
        $sittings = $DB->get_records_select(
            'local_catquizlab_attempt',
            'runid = :runid AND tracejson IS NOT NULL',
            ['runid' => $runid],
            'id',
            'id, runid, engineattemptid, tracejson, digestjson'
        );
        foreach ($sittings as $sitting) {
            $trace = trace_digest::decode($sitting);
            if ($trace === []) {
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
            if ($engine['se'] === null) {
                $problems[] = 'no engine root SE';
            }
            foreach ($shown as $where => $value) {
                if ($engine['se'] !== null && (!is_numeric($value) || abs((float) $value - $engine['se']) > self::TOLERANCE)) {
                    $problems[] = "SE $where " . var_export($value, true);
                }
            }
            foreach ($thetas as $where => $value) {
                if ($engine['thetarow'] !== null && (!is_numeric($value) || abs((float) $value - $engine['thetarow']) > 0.001)) {
                    $problems[] = "θ $where " . var_export($value, true);
                }
            }
            if (isset($trace['finalthetasource']) && $trace['finalthetasource'] !== se_source::ENGINE_ROOT) {
                $problems[] = 'θ source ' . $trace['finalthetasource'];
            }
            if (($trace['finalsesource'] ?? '') !== se_source::ENGINE_ROOT) {
                $problems[] = 'source ' . ($trace['finalsesource'] ?? 'none');
            }
            $deviation = $fisher !== null && $engine['se'] !== null ? ($fisher - $engine['se']) / $engine['se'] : null;
            if ($deviation === null || abs($deviation) > self::FISHER) {
                $problems[] = 'Fisher ' . var_export($fisher, true);
            }
            $out[] = ['sitting' => (int) $sitting->id, 'runid' => $runid, 'root' => $root, 'engine' => $engine,
                'shown' => $shown, 'thetas' => $thetas, 'fisher' => $fisher, 'deviation' => $deviation,
                'counts' => $reference['counts'],
                'problems' => $problems, 'verdict' => $problems === [] ? 'MATCH' : 'MISMATCH'];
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
     * @return array{theta: ?float, se: ?float, thetarow: ?float, catattemptid: int, pilots: ?int[]}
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
        $lines = array_map('str_getcsv', explode("\n", trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $text))));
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
     * The research package's attempts table of a run.
     *
     * @param int $experimentid The experiment.
     * @param int $runid The run.
     * @return array<int, array<string, string>>
     */
    protected static function research(int $experimentid, int $runid): array {
        $zip = make_request_directory() . '/research.zip';
        research_package::write_file(['experimentid' => $experimentid, 'runid' => $runid,
            'validity' => result_validity::ALL], $zip);
        $archive = new \ZipArchive();
        $out = [];
        if ($archive->open($zip) === true) {
            for ($i = 0; $i < $archive->numFiles; $i++) {
                if (preg_match('~(^|/)attempts\.csv$~', (string) $archive->getNameIndex($i))) {
                    $out = self::table((string) $archive->getFromIndex($i));
                }
            }
            $archive->close();
        }

        return $out;
    }
}
