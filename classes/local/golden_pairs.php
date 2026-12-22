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
 * Golden pairs (#183 DoD02): two plays of one design compared, fail-closed (re-audit 2026122200).
 *
 * A golden list (cli/golden_pairs.php --list) is one row per played step and one per end of every sitting; beside it
 * its manifest, the sittings the design planned (strategy and twin of every person of every run) — written from the
 * runs, not from the list. The comparison is red for a list that cannot be read as written (a row of another width, a
 * header that is not the list's, a key twice, a step that is no step), for a list that is not its manifest's (a planned
 * sitting without its end, one not planned, an end without its reason, steps with a gap or not as many as the end
 * says), for two manifests of different designs, and for any difference of item, answer, θ, SE or end. The 2026122200
 * comparison skipped rows it could not read, let the last of two rows of one key stand, and passed any two identical
 * subsets — two lists that missed the same sitting were "identical".
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class golden_pairs {
    /** @var string[] The columns of a golden list. */
    public const COLUMNS = ['strategy', 'twinid', 'step', 'itemkey', 'score', 'theta', 'se', 'status', 'valid', 'nitems',
        'stopreason'];

    /**
     * The manifest of an experiment: the sittings its runs planned, by strategy and twin.
     *
     * @param int $experimentid The experiment.
     * @return array{experimentid: int, sittings: string[], planned: array<string, int>}
     */
    public static function manifest(int $experimentid): array {
        global $DB;

        $sittings = [];
        $planned = [];
        foreach ((new results_query(['experimentid' => $experimentid, 'validity' => 'all']))->runs() as $runid => $run) {
            $strategy = (string) $run['strategy'];
            foreach ($DB->get_fieldset_select('local_catquizlab_person', 'twinid', 'runid = ?', [(int) $runid]) as $twin) {
                $sittings[] = $strategy . '|' . (string) $twin;
                $planned[$strategy] = ($planned[$strategy] ?? 0) + 1;
            }
        }
        sort($sittings);
        ksort($planned);

        return ['experimentid' => $experimentid, 'sittings' => $sittings, 'planned' => $planned];
    }

    /**
     * A golden list as written, with every reason it is not one.
     *
     * @param string $file The CSV.
     * @return array{rows: array<string, array<string, array<string, string>>>, problems: string[]} Sitting => step => row.
     */
    public static function read(string $file): array {
        $rows = [];
        $problems = [];
        $handle = @fopen($file, 'r');
        if ($handle === false) {
            return ['rows' => [], 'problems' => ["$file: cannot be read"]];
        }
        $header = fgetcsv($handle, null, ',', '"', '');
        if (!is_array($header) || array_map('strval', $header) !== self::COLUMNS) {
            fclose($handle);
            return ['rows' => [], 'problems' => ["$file: the header is not the golden list's"]];
        }
        $line = 1;
        while (($fields = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $line++;
            if ($fields === [null]) {
                $problems[] = "$file line $line: empty";
                continue;
            }
            if (count($fields) !== count(self::COLUMNS)) {
                $problems[] = "$file line $line: " . count($fields) . ' field(s), ' . count(self::COLUMNS) . ' expected';
                continue;
            }
            $row = array_combine(self::COLUMNS, array_map('strval', $fields));
            if ($row['strategy'] === '' || $row['twinid'] === '' || !preg_match('/^(end|\d{4})$/', $row['step'])) {
                $problems[] = "$file line $line: no sitting or no step ({$row['strategy']}|{$row['twinid']} {$row['step']})";
                continue;
            }
            $sitting = $row['strategy'] . '|' . $row['twinid'];
            if (isset($rows[$sitting][$row['step']])) {
                $problems[] = "$file line $line: $sitting step {$row['step']} twice";
                continue;
            }
            $rows[$sitting][$row['step']] = $row;
        }
        fclose($handle);

        return ['rows' => $rows, 'problems' => $problems];
    }

    /**
     * Whether a list is its manifest's: every planned sitting ended, nothing else, its steps complete.
     *
     * @param string[][][] $rows read()'s rows.
     * @param mixed $manifest The manifest (manifest()), as read back.
     * @param string $label A or B.
     * @return string[] Problems.
     */
    public static function check(array $rows, $manifest, string $label): array {
        if (
            !is_array($manifest) || !isset($manifest['sittings']) || !is_array($manifest['sittings'])
                || $manifest['sittings'] === []
        ) {
            return ["$label: no manifest of planned sittings (or an empty one)"];
        }
        $problems = [];
        $planned = array_map('strval', $manifest['sittings']);
        if (count($planned) !== count(array_unique($planned))) {
            $problems[] = "$label: the manifest names a sitting twice";
        }
        foreach (array_diff($planned, array_keys($rows)) as $sitting) {
            $problems[] = "$label: $sitting planned, not in the list";
        }
        foreach (array_diff(array_keys($rows), $planned) as $sitting) {
            $problems[] = "$label: $sitting in the list, not planned";
        }
        foreach ($rows as $sitting => $steps) {
            $end = $steps['end'] ?? null;
            if ($end === null) {
                $problems[] = "$label: $sitting without its end";
                continue;
            }
            if ($end['status'] === '' || $end['valid'] === '') {
                $problems[] = "$label: $sitting ends without its reason or validity";
            }
            $played = array_values(array_filter(array_keys($steps), static fn($s): bool => $s !== 'end'));
            sort($played);
            $want = array_map(static fn(int $n): string => sprintf('%04d', $n), range(1, max(1, count($played))));
            if ($played !== [] && $played !== $want) {
                $problems[] = "$label: $sitting steps not 0001.." . sprintf('%04d', count($played)) . ' without a gap';
            }
            if ((string) count($played) !== $end['nitems']) {
                $problems[] = "$label: $sitting " . count($played) . " step(s), its end says {$end['nitems']}";
            }
        }

        return $problems;
    }

    /**
     * Two lists and their manifests compared: every problem of either, other designs, and every difference.
     *
     * @param string $fa List A.
     * @param string $fb List B.
     * @return array{ok: bool, sittings: int, steps: int, problems: string[]}
     */
    public static function compare(string $fa, string $fb): array {
        $a = self::read($fa);
        $b = self::read($fb);
        $ma = json_decode((string) @file_get_contents($fa . '.manifest.json'), true);
        $mb = json_decode((string) @file_get_contents($fb . '.manifest.json'), true);
        $problems = array_merge(
            $a['problems'],
            $b['problems'],
            self::check($a['rows'], $ma, 'A'),
            self::check($b['rows'], $mb, 'B')
        );
        if (
            is_array($ma) && is_array($mb) && (($ma['sittings'] ?? null) !== ($mb['sittings'] ?? null)
                || ($ma['planned'] ?? null) !== ($mb['planned'] ?? null))
        ) {
            $problems[] = 'A and B planned other sittings: not two plays of one design';
        }
        foreach (array_unique(array_merge(array_keys($a['rows']), array_keys($b['rows']))) as $sitting) {
            if (!isset($a['rows'][$sitting], $b['rows'][$sitting])) {
                $problems[] = "$sitting: only in " . (isset($a['rows'][$sitting]) ? 'A' : 'B');
                continue;
            }
            foreach (array_unique(array_merge(array_keys($a['rows'][$sitting]), array_keys($b['rows'][$sitting]))) as $step) {
                $ra = $a['rows'][$sitting][$step] ?? null;
                $rb = $b['rows'][$sitting][$step] ?? null;
                if ($ra === null || $rb === null) {
                    $problems[] = "$sitting step $step: only in " . ($ra !== null ? 'A' : 'B');
                    break;
                }
                $fields = array_filter(self::COLUMNS, static fn(string $f): bool => $ra[$f] !== $rb[$f]);
                if ($fields !== []) {
                    $problems[] = "$sitting step $step: " . implode(', ', array_map(
                        static fn(string $f): string => "$f A={$ra[$f]} B={$rb[$f]}",
                        $fields
                    ));
                    break;
                }
            }
        }
        $steps = array_sum(array_map(static fn(array $s): int => count($s) - 1, $a['rows']));

        return ['ok' => $a['rows'] !== [] && $problems === [], 'sittings' => count($a['rows']), 'steps' => $steps,
            'problems' => $problems];
    }
}
