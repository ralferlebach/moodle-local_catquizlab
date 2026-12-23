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
 * The revision of a run's stored data (#199 AK04/AK05): one counter per run, raised by every change of what its results
 * are made of, in the transaction of the change.
 *
 * A second-grained time and the counts of a table do not tell two changes within one second apart, and asking them is a
 * scan. The counter is written in the transaction of the change itself: a reader sees the new data and the new revision
 * together, or neither. What is made from a run (result_snapshots) names the revision it was read at and is never
 * served for another one.
 *
 * Raised for: a sitting's status, trace, digest or engine attempt, new or deleted sittings, people, items and scales, a
 * run's status or manifest. Not for what no result reads: leases, retry times, the clock of a heartbeat. The write sites
 * are held to that by a test that reads the code (tests/result_snapshots_test.php).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_revision {
    /**
     * Start a run's counter: called with the insert of the run.
     *
     * @param int $runid The run.
     * @return int The run, for the caller's convenience.
     */
    public static function start(int $runid): int {
        global $DB;

        if ($runid > 0 && !$DB->record_exists('local_catquizlab_revision', ['runid' => $runid])) {
            $DB->insert_record('local_catquizlab_revision', (object) ['runid' => $runid, 'revision' => 1]);
        }

        return $runid;
    }

    /**
     * Raise the revision of runs, in the caller's transaction where it has one.
     *
     * @param int|int[] $runids The runs.
     * @return void
     */
    public static function bump(int|array $runids): void {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $runids))));
        // One order for every writer, so that two transactions over several runs cannot wait for each other.
        sort($ids);
        if ($ids !== []) {
            // This request knew the states before.
            result_snapshots::forget_states();
        }
        foreach ($ids as $id) {
            $DB->execute('UPDATE {local_catquizlab_revision} SET revision = revision + 1 WHERE runid = :runid', ['runid' => $id]);
        }
    }

    /**
     * Raise the revision of the runs of sittings.
     *
     * @param int|int[] $attemptids The sittings.
     * @return void
     */
    public static function bump_attempts(int|array $attemptids): void {
        global $DB;

        $runids = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', (array) $attemptids))), 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'att');
            $runids = array_merge($runids, $DB->get_fieldset_select(
                'local_catquizlab_attempt',
                'DISTINCT runid',
                'id ' . $insql,
                $params
            ));
        }
        self::bump(array_map('intval', $runids));
    }

    /**
     * The revisions of runs; a run without a counter is left out.
     *
     * @param int[] $runids The runs.
     * @return array<int, int> Run => revision, by run.
     */
    public static function of(array $runids): array {
        global $DB;

        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $runids))), 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'run');
            $rows = $DB->get_records_select_menu('local_catquizlab_revision', 'runid ' . $insql, $params, '', 'runid, revision');
            foreach ($rows as $runid => $revision) {
                $out[(int) $runid] = (int) $revision;
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * Counters for runs that have none (made outside the lab's own ways: a restored site, a script).
     *
     * @return int How many were started.
     */
    public static function start_missing(): int {
        global $DB;

        $missing = $DB->get_fieldset_sql(
            'SELECT r.id FROM {local_catquizlab_run} r
          LEFT JOIN {local_catquizlab_revision} v ON v.runid = r.id
              WHERE v.id IS NULL'
        );
        foreach ($missing as $runid) {
            self::start((int) $runid);
        }

        return count($missing);
    }
}
