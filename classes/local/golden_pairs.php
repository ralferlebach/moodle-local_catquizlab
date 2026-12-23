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
 * subsets — two lists that missed the same sitting were "identical". The 2026122201 comparison still passed two lists
 * whose sittings had failed alike, were invalid alike or had not played a question (re-audit 2026122201 section 8): a
 * golden sitting is one that ended as designed, so its end must be a regular one of its strategy, valid, with its
 * questions, ability, standard error and stop reason; and the manifest carries the design (runs, seeds, pool, people)
 * and the end state of every sitting in the lab and in the engine, which must be collected and complete.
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
     * The manifest of an experiment: its design, the sittings its runs planned, by strategy and twin, and how each
     * ended in the lab and in the engine.
     *
     * @param int $experimentid The experiment.
     * @return array{experimentid: int, sittings: string[], planned: array<string, int>, design: array<array<mixed>>,
     *     states: array<string, array<string, mixed>>}
     */
    public static function manifest(int $experimentid): array {
        global $DB;

        $sittings = [];
        $planned = [];
        $design = [];
        $states = [];
        foreach ((new results_query(['experimentid' => $experimentid, 'validity' => 'all']))->runs() as $runid => $run) {
            $strategy = (string) $run['strategy'];
            foreach ($DB->get_fieldset_select('local_catquizlab_person', 'twinid', 'runid = ?', [(int) $runid]) as $twin) {
                $sittings[] = $strategy . '|' . (string) $twin;
                $planned[$strategy] = ($planned[$strategy] ?? 0) + 1;
            }
            $design[] = self::design((int) $runid, $strategy);
            $states += self::states((int) $runid, $strategy);
        }
        sort($sittings);
        ksort($planned);
        ksort($states);
        usort($design, static fn(array $a, array $b): int => [$a['strategy'], $a['replication'], $a['definition']]
            <=> [$b['strategy'], $b['replication'], $b['definition']]);

        return ['experimentid' => $experimentid, 'sittings' => $sittings, 'planned' => $planned, 'design' => $design,
            'states' => $states];
    }

    /**
     * What makes a run the same design as another: strategy, seeds, definition, pool and people, without the ids of this
     * play.
     *
     * @param int $runid The run.
     * @param string $strategy Its strategy.
     * @return array<string, mixed>
     */
    protected static function design(int $runid, string $strategy): array {
        global $DB;

        /** @var \stdClass $run */
        $run = $DB->get_record('local_catquizlab_run', ['id' => $runid], 'id, masterseed, replication, manifestjson', MUST_EXIST);
        $definition = (array) (json_decode((string) $run->manifestjson, true)['config'] ?? []);
        // The name of the experiment and the cell are this play's, not the design's.
        unset($definition['cellkey'], $definition['definition'], $definition['experiment']);
        $pool = [];
        foreach (item_identity::for_runs([$runid])[$runid] ?? [] as $row) {
            $pool[(string) $row['itemkey']] = (string) $row['fingerprint'];
        }
        $people = [];
        foreach ($DB->get_records('local_catquizlab_person', ['runid' => $runid], '', 'id, twinid, profilejson') as $person) {
            $people[(string) $person->twinid] = classic_reference::canonical(json_decode((string) $person->profilejson, true));
        }
        ksort($people);

        return ['strategy' => $strategy, 'masterseed' => (int) $run->masterseed, 'replication' => (int) $run->replication,
            'definition' => hash('sha256', json_encode(classic_reference::canonical($definition), JSON_THROW_ON_ERROR)),
            'items' => count($pool), 'pool' => item_identity::pool_fingerprint($pool),
            'people' => hash('sha256', json_encode($people, JSON_THROW_ON_ERROR))];
    }

    /**
     * How every sitting of a run ended, in the lab and in the engine: what a list of results alone does not show.
     *
     * @param int $runid The run.
     * @param string $strategy Its strategy.
     * @return array<string, array<string, mixed>> Sitting => lab, engine, answers.
     */
    protected static function states(int $runid, string $strategy): array {
        global $DB;

        $out = [];
        $rows = $DB->get_records_sql(
            "SELECT a.id, a.status, p.twinid, aa.attemptstate, aa.questionsattempted
               FROM {local_catquizlab_attempt} a
               JOIN {local_catquizlab_person} p ON p.id = a.personid
          LEFT JOIN {adaptivequiz_attempt} aa ON aa.id = a.engineattemptid
              WHERE a.runid = :run
           ORDER BY a.id",
            ['run' => $runid]
        );
        foreach ($rows as $row) {
            $key = $strategy . '|' . (string) $row->twinid;
            // A twin with two sittings has no one end.
            $out[$key] = isset($out[$key]) ? ['lab' => 'twice', 'engine' => 'twice', 'answers' => 0]
                : ['lab' => in_array((int) $row->status, [attempt_scheduler::STATUS_COLLECTED,
                    attempt_scheduler::STATUS_VALIDATED], true) ? 'collected'
                        : attempt_scheduler::status_label((int) $row->status),
                    'engine' => (string) $row->attemptstate, 'answers' => (int) $row->questionsattempted];
        }

        return $out;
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
        $design = $manifest['design'] ?? null;
        if (!is_array($design) || $design === []) {
            $problems[] = "$label: the manifest does not carry the design (runs, seeds, pool, people)";
        }
        foreach ($planned as $sitting) {
            $state = (array) ($manifest['states'][$sitting] ?? []);
            if (($state['lab'] ?? '') !== 'collected' || ($state['engine'] ?? '') !== 'complete') {
                $problems[] = "$label: $sitting did not end: lab " . (string) ($state['lab'] ?? '?') . ', engine '
                    . (string) ($state['engine'] ?? '?') . ' (collected and complete expected)';
            }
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
            $strategy = explode('|', (string) $sitting)[0];
            $regular = array_diff(reason_catalog::OUTCOMES, reason_catalog::INVALID_OUTCOMES, ['timeout', 'finished_other']);
            if (!in_array($end['status'], $regular, true)) {
                $problems[] = "$label: $sitting ended {$end['status']}: not a regular end";
            } else if (
                strategy_catalog::has($strategy)
                    && strategy_catalog::fixed_form($strategy) !== ($end['status'] === 'fixed_form_complete')
            ) {
                $problems[] = "$label: $sitting ended {$end['status']}: not an end of $strategy";
            }
            if ($end['valid'] !== result_validity::VALID) {
                $problems[] = "$label: $sitting is {$end['valid']}: a golden sitting is valid";
            }
            if ($end['stopreason'] === '') {
                $problems[] = "$label: $sitting without its stop reason";
            }
            if (!is_numeric($end['theta']) || !is_numeric($end['se']) || (float) $end['se'] <= 0) {
                $problems[] = "$label: $sitting ends without an ability and its standard error";
            }
            if (!ctype_digit($end['nitems']) || (int) $end['nitems'] < 1) {
                $problems[] = "$label: $sitting ended without a question played";
            }
            $keys = [];
            foreach ($steps as $step => $row) {
                if ($step === 'end') {
                    continue;
                }
                if ($row['itemkey'] === '' || !is_numeric($row['score'])) {
                    $problems[] = "$label: $sitting step $step without its item or its score";
                } else if (isset($keys[$row['itemkey']])) {
                    $problems[] = "$label: $sitting step $step plays {$row['itemkey']} again";
                }
                $keys[$row['itemkey']] = true;
            }
            $answers = $manifest['states'][$sitting]['answers'] ?? null;
            if ($answers !== null && (string) $answers !== $end['nitems']) {
                $problems[] = "$label: $sitting has {$end['nitems']} item(s), the engine counted $answers answer(s)";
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
        if (is_array($ma) && is_array($mb) && json_encode($ma['design'] ?? null) !== json_encode($mb['design'] ?? null)) {
            $problems[] = 'A and B are of other designs (seeds, definition, pool or people)';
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
