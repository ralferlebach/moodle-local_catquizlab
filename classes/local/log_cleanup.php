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
 * Log entries the simulation has caused, deleted up to a moment a person names.
 *
 * Every answer of a simulated person leaves entries in Moodle's log, as a person's does; with thousands of sittings that is
 * most of what a site's log holds. Nothing here runs by itself. Somebody names a moment and the kinds of entries, sees how
 * many there are, and confirms; the background deletes them in packets (mass_chain).
 *
 * Only what the simulation caused is deleted, never an entry of a person: by the simulated accounts, by the workers' calls,
 * by the background tasks. What results rest on stays — the history of the sittings and of the runs, the record of exports,
 * decisions and deletions.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class log_cleanup implements chain_work {
    /** @var string The mass work's phase. */
    public const PHASE = 'logcleanup';

    /** @var string[] The kinds of entries, in the order they are deleted. */
    public const KINDS = ['people', 'workers', 'setup', 'grades', 'tasks', 'debug'];

    /** @var array<string, array{0: string, 1: string}> Kind => its table and the column with its time. */
    protected const TABLES = [
        'people' => ['logstore_standard_log', 'timecreated'],
        'workers' => ['logstore_standard_log', 'timecreated'],
        'setup' => ['logstore_standard_log', 'timecreated'],
        'grades' => ['grade_grades_history', 'timemodified'],
        'tasks' => ['task_log', 'timestart'],
        'debug' => ['local_catquizlab_debug', 'timecreated'],
    ];

    /** @var int Ids looked at in one statement. */
    protected const WINDOW = 10000;

    /** @var float Seconds after which a packet ends, whatever it has deleted. */
    protected const SECONDS = 5.0;

    /** @var int|null Tests: another window. */
    public static ?int $window = null;

    /**
     * How it is worked: what is deleted and how far it has come are one commit.
     *
     * @param string $phase The phase.
     * @return array{limit: int, atomic: bool, share: string, held: bool}
     */
    public static function terms(string $phase): array {
        return ['limit' => 20000, 'atomic' => true, 'share' => work_budget::BULK, 'held' => false];
    }

    /**
     * The condition a kind's entries meet, on the table without an alias.
     *
     * @param string $kind One of KINDS.
     * @param int $before Entries older than this.
     * @return array{0: string, 1: mixed[]}
     */
    protected static function condition(string $kind, int $before): array {
        global $DB;

        $params = ['before' => $before];
        // A deleted account's name is its address and the time; its address is a hash then.
        $people = 'SELECT u.id FROM {user} u WHERE ' . $DB->sql_like('u.email', ':address') . ' OR (u.deleted = 1 AND '
            . $DB->sql_like('u.username', ':was') . ')';
        $again = strtr($people, [':address' => ':address2', ':was' => ':was2']);
        $address = '%@' . $DB->sql_like_escape(simulated_account::DOMAIN);
        $of = [
            // What they did, and what a background task did with them: enrolled, given a role, deleted.
            'people' => ["(userid IN ({$people}) OR (origin = 'cli' AND relateduserid IN ({$again})))", [
                'address' => $address, 'was' => $address . '.%', 'address2' => $address, 'was2' => $address . '.%',
            ]],
            // The workers ask for a sitting, an answer, a permission; Moodle writes an entry for each question.
            'workers' => ['eventname = :called AND ' . $DB->sql_like('other', ':function'), [
                'called' => '\core\event\webservice_function_called',
                'function' => '%"' . $DB->sql_like_escape('local_catquizlab_') . '%']],
            // The setup and the deletion of runs in the experiments' course, and their questions entered into scales.
            'setup' => ["origin = 'cli' AND (courseid = :course OR (component = 'local_catquiz' AND target = 'testiteminscale'))", [
                // No course chosen yet: none.
                'course' => (int) get_config('local_catquizlab', experiment_container::SETTING_COURSE) ?: -1]],
            'grades' => ["userid IN ({$people})", ['address' => $address, 'was' => $address . '.%']],
            'tasks' => ['component = :component', ['component' => 'local_catquizlab']],
            'debug' => ['1 = 1', []],
        ][$kind];

        return [self::TABLES[$kind][1] . ' < :before AND (' . $of[0] . ')', $params + $of[1]];
    }

    /**
     * How many entries of each kind there are. Reads only; on a big log it takes some seconds.
     *
     * @param int $before Entries older than this.
     * @param string[] $kinds The kinds.
     * @return array<string, int>
     */
    public static function count(int $before, array $kinds): array {
        global $DB;

        $out = [];
        foreach (array_intersect(self::KINDS, $kinds) as $kind) {
            [$where, $params] = self::condition($kind, $before);
            $out[$kind] = $DB->count_records_select(self::TABLES[$kind][0], $where, $params);
        }

        return $out;
    }

    /**
     * What the tables take up: rows and bytes as the database estimates them, and the statement that gives the space back.
     *
     * Deleting frees space inside a table; the files get smaller only when the table is written anew. That locks it, so it
     * is somebody's decision and never done here.
     *
     * @return array<string, array{rows: int, bytes: int, free: int, statement: string}> By table name.
     */
    public static function usage(): array {
        global $CFG, $DB;

        $names = array_values(array_unique(array_column(self::TABLES, 0)));
        $tables = array_map(static fn(string $n): string => $CFG->prefix . $n, $names);
        [$in, $params] = $DB->get_in_or_equal($tables, SQL_PARAMS_NAMED);
        $postgres = $DB->get_dbfamily() === 'postgres';
        $found = $DB->get_records_sql($postgres
            ? "SELECT c.relname AS name, c.reltuples AS estimate, pg_total_relation_size(c.oid) AS bytes, 0 AS free
                 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND c.relname {$in}"
            : "SELECT table_name AS name, table_rows AS estimate, data_length + index_length AS bytes, data_free AS free
                 FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name {$in}", $params);
        $out = [];
        foreach ($names as $name) {
            $row = $found[$CFG->prefix . $name] ?? null;
            $out[$name] = ['rows' => max(0, (int) ($row->estimate ?? 0)), 'bytes' => (int) ($row->bytes ?? 0),
                'free' => (int) ($row->free ?? 0), 'statement' => ($postgres ? 'VACUUM (FULL, ANALYZE) ' : 'OPTIMIZE TABLE ')
                    . $CFG->prefix . $name . ';'];
        }

        return $out;
    }

    /**
     * Have the background delete them. A cleanup under way is taken over by the new one.
     *
     * @param int $before Entries older than this; not after now.
     * @param string[] $kinds The kinds.
     * @return \stdClass|null The chain, or null where there is nothing to do.
     */
    public static function begin(int $before, array $kinds): ?\stdClass {
        global $DB;

        $kinds = array_values(array_intersect(self::KINDS, $kinds));
        if ($before <= 0 || $before > time() || $kinds === []) {
            return null;
        }
        $total = array_sum(self::count($before, $kinds));
        if ($total === 0) {
            return null;
        }
        // The last entry of now: what is written while this is done is newer anyway.
        $upto = [];
        foreach ($kinds as $kind) {
            $upto[$kind] = (int) $DB->get_field_sql('SELECT MAX(id) FROM {' . self::TABLES[$kind][0] . '}');
        }

        return mass_chain::begin(self::PHASE, 'site', random_string(20), ['before' => $before, 'kinds' => $kinds,
            'upto' => $upto], 0, $total, 'entries', false);
    }

    /**
     * Do the next packet: the entries of the ids after the cursor, kind by kind.
     *
     * @param \stdClass $chain The chain.
     * @param int $limit The most entries, but for the last window.
     * @return array{lastid: int, done: int, more: bool, carry: mixed[]} lastid: the cursor within the kind; carry: which
     *     kind it is, and how many of each are deleted.
     */
    public static function packet(\stdClass $chain, int $limit): array {
        global $DB;

        $begun = microtime(true);
        $window = self::$window ?? self::WINDOW;
        [$kinds, $lastid, $done] = [$chain->data['kinds'], (int) $chain->lastid, 0];
        $carry = $chain->carry + ['kind' => 0, 'deleted' => []];
        while (isset($kinds[$carry['kind']])) {
            $kind = $kinds[$carry['kind']];
            $table = self::TABLES[$kind][0];
            if ($lastid >= (int) $chain->data['upto'][$kind]) {
                $carry['kind']++;
                $lastid = 0;
                continue;
            }
            if ($done >= $limit || microtime(true) - $begun > self::SECONDS) {
                break;
            }
            [$where, $params] = self::condition($kind, (int) $chain->data['before']);
            // From the next entry there is: ids may have wide gaps.
            $from = (int) $DB->get_field_sql('SELECT MIN(id) FROM {' . $table . '} WHERE id > ?', [$lastid]);
            if ($from === 0) {
                $lastid = (int) $chain->data['upto'][$kind];
                continue;
            }
            $lastid = min($from + $window - 1, (int) $chain->data['upto'][$kind]);
            $where = 'id >= :fromid AND id <= :lastid AND ' . $where;
            $params += ['fromid' => $from, 'lastid' => $lastid];
            $n = $DB->count_records_select($table, $where, $params);
            if ($n > 0) {
                $DB->delete_records_select($table, $where, $params);
                $done += $n;
                $carry['deleted'][$kind] = ($carry['deleted'][$kind] ?? 0) + $n;
            }
        }

        return ['lastid' => $lastid, 'done' => $done, 'more' => isset($kinds[$carry['kind']]), 'carry' => $carry];
    }

    /**
     * Nothing to be compared: every id up to the last one was looked at.
     *
     * @param \stdClass $chain The chain.
     * @return string
     */
    public static function verify(\stdClass $chain): string {
        return '';
    }

    /**
     * After the last packet: nothing more.
     *
     * @param \stdClass $chain The chain.
     * @return void
     */
    public static function finished(\stdClass $chain): void {
    }

    /**
     * The cleanups there were, the newest first.
     *
     * @param int $most At most this many.
     * @return \stdClass[] Chains with data and carry decoded.
     */
    public static function earlier(int $most = 10): array {
        global $DB;

        $rows = $DB->get_records('local_catquizlab_chain', ['phase' => self::PHASE], 'id DESC', '*', 0, $most);
        foreach ($rows as $row) {
            $row->data = (array) json_decode((string) $row->data, true);
            $row->carry = (array) json_decode((string) $row->carry, true);
        }

        return $rows;
    }
}
