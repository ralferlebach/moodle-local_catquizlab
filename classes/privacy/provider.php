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
 * Privacy provider for local_catquizlab.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use context;
use context_system;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\deletion_log;
use local_catquizlab\local\result_snapshots;
use local_catquizlab\local\run_revision;
use local_catquizlab\local\simulated_account;
use local_catquizlab\local\sitting_lock;
use local_catquizlab\local\sitting_packets;

/**
 * Privacy provider.
 *
 * Two kinds of accounts appear in the plugin's tables, and they are treated apart:
 *
 * - People who work with the suite: who changed, started, imported, paused, exported or explained something, with the note
 *   they gave. All of it is personal data, listed in ACTORS and in JSON; exported on request. On deletion the record of
 *   what happened stays — a measurement has to remain explicable — but no longer says who, and the notes go. The action
 *   trace, kept for days only, goes altogether.
 * - Simulated people: accounts the plugin made for a measurement, recognised by their reserved address. They are nobody's
 *   data: no request finds them, and none deletes a frozen or running result with them. A person row that names a real
 *   account instead (made by hand) is that person's data: exported, and on deletion no longer linked; sittings still open
 *   are cancelled, and the result keeps its simulated ability, which was never the person's.
 *
 * The inventory with its reasons: docs/dev/datenschutz.md.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * @var array<string, array{by: string[], notes: string[], shown: string[], remove?: bool}> Every table that says who did
     *     something: the columns that say who, the free text given with it, what else is exported, and whether the row goes.
     */
    protected const ACTORS = [
        'local_catquizlab_experiment' => ['by' => ['usermodified'], 'notes' => [],
            'shown' => ['name', 'timecreated', 'timemodified']],
        'local_catquizlab_run' => ['by' => ['usermodified'], 'notes' => [],
            'shown' => ['experimentid', 'timecreated', 'timemodified']],
        'local_catquizlab_preset' => ['by' => ['usermodified'], 'notes' => [],
            'shown' => ['kind', 'name', 'timecreated', 'timemodified']],
        'local_catquizlab_exportlog' => ['by' => ['usermodified'], 'notes' => [],
            'shown' => ['runid', 'experimentid', 'format', 'dataset', 'timecreated']],
        'local_catquizlab_runlog' => ['by' => ['userid'], 'notes' => [],
            'shown' => ['runid', 'event', 'detail', 'timecreated']],
        'local_catquizlab_debug' => ['by' => ['userid'], 'notes' => [], 'remove' => true,
            'shown' => ['channel', 'action', 'page', 'params', 'outcome', 'timecreated']],
        'local_catquizlab_execqueue' => ['by' => ['userid'], 'notes' => [],
            'shown' => ['experimentid', 'state', 'timecreated']],
        'local_catquizlab_provenance' => ['by' => ['userid'], 'notes' => ['note'],
            'shown' => ['attemptid', 'decision', 'note', 'timecreated']],
        'local_catquizlab_retired' => ['by' => ['userid'], 'notes' => ['note'],
            'shown' => ['attemptid', 'reason', 'note', 'timecreated']],
        'local_catquizlab_remeasure' => ['by' => ['userid'], 'notes' => ['note'],
            'shown' => ['attemptid', 'state', 'note', 'timecreated']],
        'local_catquizlab_recovery' => ['by' => ['userid'], 'notes' => [],
            'shown' => ['attemptid', 'state', 'outcome', 'timecreated']],
        'local_catquizlab_chain' => ['by' => ['userid'], 'notes' => [],
            'shown' => ['phase', 'object', 'state', 'timecreated']],
        'local_catquizlab_globalop' => ['by' => ['userid'], 'notes' => ['reason'],
            'shown' => ['kind', 'reason', 'timecreated']],
        'local_catquizlab_importlog' => ['by' => ['userid'], 'notes' => [],
            'shown' => ['path', 'experimentid', 'timecreated']],
        'local_catquizlab_transfer' => ['by' => ['sourceuserid'], 'notes' => [],
            'shown' => ['runref', 'timecreated']],
        'local_catquizlab_classicref' => ['by' => ['usercreated', 'userrevoked'], 'notes' => ['note', 'revokereason'],
            'shown' => ['targetexperimentid', 'sourceexperimentid', 'note', 'revokereason', 'timecreated', 'timerevoked']],
    ];

    /** @var array<string, string[]> Tables with entries in JSON that name who confirmed something, and their text columns. */
    protected const IN_JSON = [
        'local_catquizlab_runlog' => ['detail'],
        'local_catquizlab_attemptlog' => ['diagnosis'],
    ];

    /**
     * Describe the personal data the plugin stores.
     *
     * @param collection $collection The metadata collection to add to.
     * @return collection The updated collection.
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'local_catquizlab_person',
            [
                'runid'         => 'privacy:metadata:local_catquizlab_person:runid',
                'moodleuserid'  => 'privacy:metadata:local_catquizlab_person:moodleuserid',
                'stratum'       => 'privacy:metadata:local_catquizlab_person:stratum',
                'abilityglobal' => 'privacy:metadata:local_catquizlab_person:abilityglobal',
                'profilejson'   => 'privacy:metadata:local_catquizlab_person:profilejson',
            ],
            'privacy:metadata:local_catquizlab_person'
        );
        foreach (self::ACTORS as $table => $of) {
            $fields = [];
            foreach (array_unique(array_merge($of['by'], $of['notes'], $of['shown'])) as $column) {
                $fields[$column] = 'privacy:metadata:column:' . $column;
            }
            $collection->add_database_table($table, $fields, 'privacy:metadata:' . $table);
        }
        $collection->add_database_table('local_catquizlab_attemptlog', [
            'diagnosis' => 'privacy:metadata:local_catquizlab_attemptlog:diagnosis',
            'timecreated' => 'privacy:metadata:column:timecreated',
        ], 'privacy:metadata:local_catquizlab_attemptlog');
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');
        $collection->add_external_location_link('hub', [
            'run' => 'privacy:metadata:hub:run',
            'persons' => 'privacy:metadata:hub:persons',
        ], 'privacy:metadata:hub');

        return $collection;
    }

    /**
     * Find the contexts that hold data for a user (the system context).
     *
     * @param int $userid The user.
     * @return contextlist The context list.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        if (self::holds($userid)) {
            $contextlist->add_system_context();
        }

        return $contextlist;
    }

    /**
     * Whether anything here is about an account.
     *
     * @param int $userid The account.
     * @return bool
     */
    protected static function holds(int $userid): bool {
        global $DB;

        if ($userid <= 0) {
            return false;
        }
        if (self::people($userid) !== []) {
            return true;
        }
        foreach (self::ACTORS as $table => $of) {
            foreach ($of['by'] as $column) {
                if ($DB->record_exists($table, [$column => $userid])) {
                    return true;
                }
            }
        }
        foreach (array_keys(self::IN_JSON) as $table) {
            if (self::entries($table, $userid, 1) !== []) {
                return true;
            }
        }

        return $DB->record_exists('files', ['component' => 'local_catquizlab', 'userid' => $userid]);
    }

    /**
     * The person rows that name a real account; those of simulated accounts are nobody's data.
     *
     * @param int $userid The account, or 0 for every real one.
     * @return \stdClass[]
     */
    protected static function people(int $userid = 0): array {
        global $DB;

        return $DB->get_records_sql(
            'SELECT p.id, p.runid, p.stratum, p.abilityglobal, p.profilejson, p.moodleuserid
               FROM {local_catquizlab_person} p
               JOIN {user} u ON u.id = p.moodleuserid
              WHERE ' . $DB->sql_like('u.email', ':address', true, true, true)
                . ($userid > 0 ? ' AND p.moodleuserid = :userid' : '') . '
           ORDER BY p.id',
            ['address' => '%@' . simulated_account::DOMAIN] + ($userid > 0 ? ['userid' => $userid] : [])
        );
    }

    /**
     * The rows whose JSON names an account.
     *
     * @param string $table One of IN_JSON.
     * @param int $userid The account.
     * @param int $limit At most this many, 0 for all.
     * @return \stdClass[]
     */
    protected static function entries(string $table, int $userid, int $limit = 0): array {
        global $DB;

        $where = [];
        $params = [];
        foreach (self::IN_JSON[$table] as $column) {
            foreach (['userid', 'user'] as $name) {
                // Followed by the end of the number: 12 is not 123.
                foreach ([',', '}'] as $end) {
                    $key = 'p' . count($params);
                    $where[] = $DB->sql_like($column, ':' . $key);
                    $params[$key] = '%' . $DB->sql_like_escape('"' . $name . '":' . $userid . $end) . '%';
                }
            }
        }

        return $DB->get_records_select($table, implode(' OR ', $where), $params, 'id', '*', 0, $limit);
    }

    /**
     * Find the users who have data in the given (system) context.
     *
     * @param userlist $userlist The user list to add to.
     * @return void
     */
    public static function get_users_in_context(userlist $userlist): void {
        global $DB;

        if (!$userlist->get_context() instanceof context_system) {
            return;
        }
        $userlist->add_users(array_map('intval', array_column(self::people(), 'moodleuserid')));
        foreach (self::ACTORS as $table => $of) {
            foreach ($of['by'] as $column) {
                $userlist->add_from_sql($column, "SELECT $column FROM {" . $table . "} WHERE $column > 0", []);
            }
        }
        foreach (self::IN_JSON as $table => $columns) {
            foreach ($columns as $column) {
                $like = $DB->sql_like($column, ':one') . ' OR ' . $DB->sql_like($column, ':two');
                $rows = $DB->get_recordset_select($table, $like, ['one' => '%"userid":%', 'two' => '%"user":%'], '', "id, $column");
                $named = [];
                foreach ($rows as $row) {
                    preg_match_all('/"user(?:id)?":([1-9]\d*)[,}]/', (string) $row->$column, $found);
                    $named += array_flip(array_map('intval', $found[1]));
                }
                $rows->close();
                $userlist->add_users(array_keys($named));
            }
        }
        $userlist->add_from_sql(
            'userid',
            'SELECT userid FROM {files} WHERE component = :component AND userid > 0',
            ['component' => 'local_catquizlab']
        );
    }

    /**
     * Export the user's data to the system context.
     *
     * @param approved_contextlist $contextlist The approved contexts for the user.
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        if (!self::has_system_context($contextlist->get_contexts())) {
            return;
        }

        $userid = (int) $contextlist->get_user()->id;
        $writer = writer::with_context(context_system::instance());
        $root = get_string('pluginname', 'local_catquizlab');
        foreach (self::ACTORS as $table => $of) {
            $rows = [];
            $mine = implode(' OR ', array_map(static fn(string $column): string => "$column = ?", $of['by']));
            foreach ($DB->get_records_select($table, $mine, array_fill(0, count($of['by']), $userid), 'id') as $row) {
                $rows[] = self::shown($row, $of, $userid);
            }
            if ($rows !== []) {
                $writer->export_data(
                    [$root, get_string('privacy:path:operations', 'local_catquizlab'), substr($table, strlen('local_catquizlab_'))],
                    (object) ['entries' => $rows]
                );
            }
        }
        $confirmed = [];
        foreach (self::entries('local_catquizlab_attemptlog', $userid) as $row) {
            $said = json_decode((string) $row->diagnosis, true)['reconciliation'] ?? [];
            $confirmed[] = ['attemptid' => (int) $row->attemptid, 'note' => $said['note'] ?? null,
                'timecreated' => transform::datetime($row->timecreated)];
        }
        if ($confirmed !== []) {
            $writer->export_data(
                [$root, get_string('privacy:path:operations', 'local_catquizlab'), 'attemptlog'],
                (object) ['entries' => $confirmed]
            );
        }
        $data = [];
        foreach (self::people($userid) as $row) {
            $data[] = [
                'runid'         => $row->runid,
                'stratum'       => $row->stratum,
                'abilityglobal' => $row->abilityglobal,
                'profile'       => $row->profilejson,
            ];
        }
        if ($data !== []) {
            $writer->export_data([$root], (object) ['persons' => $data]);
        }
    }

    /**
     * A row as its author gets it: a note of somebody else on the same row is not theirs.
     *
     * @param \stdClass $row The row.
     * @param mixed[] $of Its entry of ACTORS.
     * @param int $userid Whose data is exported.
     * @return array<string, mixed>
     */
    protected static function shown(\stdClass $row, array $of, int $userid): array {
        $out = [];
        foreach ($of['shown'] as $column) {
            $value = $row->$column;
            if (in_array($column, $of['notes'], true) && (int) $row->{self::author_of($column, $of)} !== $userid) {
                $value = null;
            } else if (str_starts_with($column, 'time')) {
                $value = (int) $value > 0 ? transform::datetime($value) : null;
            }
            $out[$column] = $value;
        }

        return $out;
    }

    /**
     * The column that says who wrote a note.
     *
     * @param string $note The note's column.
     * @param mixed[] $of The table's entry of ACTORS.
     * @return string
     */
    protected static function author_of(string $note, array $of): string {
        return $of['by'][min((int) array_search($note, $of['notes'], true), count($of['by']) - 1)];
    }

    /**
     * Delete the data of all users in a context: the system context.
     *
     * @param context $context The context.
     * @return void
     */
    public static function delete_data_for_all_users_in_context(context $context): void {
        if (!$context instanceof context_system) {
            return;
        }
        $userlist = new userlist($context, 'local_catquizlab');
        self::get_users_in_context($userlist);
        self::forget(array_map('intval', $userlist->get_userids()));
    }

    /**
     * Delete one user's data within the approved contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts.
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        if (self::has_system_context($contextlist->get_contexts())) {
            self::forget([(int) $contextlist->get_user()->id]);
        }
    }

    /**
     * Delete several users' data within a context.
     *
     * @param approved_userlist $userlist The approved user list.
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        if ($userlist->get_context() instanceof context_system) {
            self::forget(array_map('intval', $userlist->get_userids()));
        }
    }

    /**
     * Say no longer who: the records of what happened stay, without the account and without its notes.
     *
     * One account in one transaction. A run is told that something of it changed, so that no stored figure of before is
     * shown on; its seeds, sittings, answers and estimates are not touched.
     *
     * @param int[] $userids The accounts.
     * @return void
     */
    protected static function forget(array $userids): void {
        global $DB;

        foreach (array_filter($userids, static fn(int $id): bool => $id > 0) as $userid) {
            $locks = self::quiet($userid);
            try {
                self::forget_one($userid);
            } finally {
                foreach (array_reverse($locks) as $lock) {
                    $lock->release();
                }
            }
        }
    }

    /**
     * Nothing of the sittings an account still plays moves while it is taken off them (#206 AK03).
     *
     * A worker's report, the recovery and the collection of a trace each hold the sitting's lock: what one of them has begun is
     * done first, and the sitting stands as it left it. A claim holds the claim lock. Without them a report that had read the
     * sitting before could write it back into the queue after it was cancelled, with no account to play it.
     *
     * @param int $userid The account.
     * @return \core\lock\lock[] To be released afterwards. The order is the one used everywhere: sittings, then the claim.
     * @throws \moodle_exception When one of them takes too long. Nothing was changed, and the request can be made again.
     */
    protected static function quiet(int $userid): array {
        global $DB;

        $people = array_keys(self::people($userid));
        if ($people === []) {
            return [];
        }
        $locks = [];
        $get = static function (?\core\lock\lock $lock) use (&$locks): void {
            if ($lock === null) {
                foreach (array_reverse($locks) as $had) {
                    $had->release();
                }
                throw new \moodle_exception('privacy:busy', 'local_catquizlab');
            }
            $locks[] = $lock;
        };
        foreach (array_chunk($people, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'p');
            $open = $DB->get_fieldset_select(
                'local_catquizlab_attempt',
                'id',
                "personid $insql AND status IN (:queued, :running, :pending) ORDER BY id",
                $params + ['queued' => attempt_scheduler::STATUS_QUEUED, 'running' => attempt_scheduler::STATUS_RUNNING,
                    'pending' => attempt_scheduler::STATUS_TRACEPENDING]
            );
            foreach ($open as $sittingid) {
                $get(sitting_lock::acquire((int) $sittingid, sitting_lock::REPORT_WAIT));
            }
        }
        $get(\core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', 10) ?: null);

        return $locks;
    }

    /**
     * One account, in one transaction.
     *
     * @param int $userid The account.
     * @return void
     */
    protected static function forget_one(int $userid): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        self::unlink_people($userid);
        foreach (self::ACTORS as $table => $of) {
            if (!empty($of['remove'])) {
                $DB->delete_records($table, [$of['by'][0] => $userid]);
                continue;
            }
            foreach ($of['notes'] as $note) {
                $DB->set_field($table, $note, null, [self::author_of($note, $of) => $userid]);
            }
            foreach ($of['by'] as $column) {
                $DB->set_field($table, $column, 0, [$column => $userid]);
            }
        }
        foreach (self::IN_JSON as $table => $columns) {
            self::forget_in_json($table, $columns, $userid);
        }
        $DB->set_field('files', 'userid', null, ['component' => 'local_catquizlab', 'userid' => $userid]);
        $transaction->allow_commit();
        // Files are no part of a transaction: after it, so that a rolled back request changes none.
        deletion_log::forget($userid);
    }

    /**
     * Take a real account off the simulated people it was linked to.
     *
     * The person row stays: sittings, pairs of twins and results refer to it. What is still to be played is cancelled —
     * without its account it cannot be — and an execution in play is refused with its next call.
     *
     * @param int $userid The account.
     * @return void
     */
    protected static function unlink_people(int $userid): void {
        global $DB;

        $people = self::people($userid);
        if ($people === []) {
            return;
        }
        foreach (array_chunk(array_keys($people), 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'p');
            $DB->set_field_select('local_catquizlab_person', 'moodleuserid', null, "id $insql", $params);
            $open = $DB->get_fieldset_select(
                'local_catquizlab_attempt',
                'id',
                "personid $insql AND status IN (:queued, :running, :pending)",
                $params + ['queued' => attempt_scheduler::STATUS_QUEUED, 'running' => attempt_scheduler::STATUS_RUNNING,
                    'pending' => attempt_scheduler::STATUS_TRACEPENDING]
            );
            // Those a stop had cancelled before are not taken up again either when the experiment goes on.
            $DB->set_field_select('local_catquizlab_attempt', 'lasterror', sitting_packets::UNLINKED, "personid $insql
                AND status = :cancelled", $params + ['cancelled' => attempt_scheduler::STATUS_CANCELLED]);
            $DB->execute(
                "UPDATE {local_catquizlab_attempt}
                    SET status = :cancelled, lasterror = '" . sitting_packets::UNLINKED . "', leaseowner = NULL, leaseexpires = 0,
                        timemodified = :now
                  WHERE personid $insql AND status IN (:queued, :running, :pending)",
                $params + ['cancelled' => attempt_scheduler::STATUS_CANCELLED, 'now' => time(),
                    'queued' => attempt_scheduler::STATUS_QUEUED, 'running' => attempt_scheduler::STATUS_RUNNING,
                    'pending' => attempt_scheduler::STATUS_TRACEPENDING]
            );
            attempt_history::record_many(
                array_map('intval', $open),
                attempt_history::CANCELLED,
                sitting_packets::UNLINKED,
                get_string('history:accountunlinked', 'local_catquizlab')
            );
        }
        $runids = array_values(array_unique(array_map('intval', array_column($people, 'runid'))));
        run_revision::bump($runids);
        foreach ($runids as $runid) {
            // What was derived from the runs with the link is not kept until somebody asks: it goes now.
            result_snapshots::drop(0, $runid);
        }
    }

    /**
     * Take an account and its note out of entries kept as JSON.
     *
     * @param string $table The table.
     * @param string[] $columns Its JSON columns.
     * @param int $userid The account.
     * @return void
     */
    protected static function forget_in_json(string $table, array $columns, int $userid): void {
        global $DB;

        foreach (self::entries($table, $userid) as $row) {
            foreach ($columns as $column) {
                $said = json_decode((string) $row->$column, true);
                if (!is_array($said)) {
                    continue;
                }
                $notes = [];
                $said = deletion_log::without($said, $userid, $notes);
                $change = ['id' => $row->id, $column => json_encode($said, JSON_UNESCAPED_SLASHES)];
                if ($table === 'local_catquizlab_attemptlog') {
                    // The line people read repeats the note.
                    $change['detail'] = str_replace($notes, '…', (string) $row->detail);
                }
                $DB->update_record($table, (object) $change);
            }
        }
    }

    /**
     * Whether the approved contexts include the system context.
     *
     * @param mixed[] $contexts The approved contexts.
     * @return bool
     */
    protected static function has_system_context(array $contexts): bool {
        foreach ($contexts as $context) {
            if ($context instanceof context_system) {
                return true;
            }
        }
        return false;
    }
}
