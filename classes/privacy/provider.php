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
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use context;
use context_system;

/**
 * Privacy provider.
 *
 * The lab store links a simulated person's ground-truth ability profile to the
 * Moodle user provisioned to embody it (local_catquizlab_person.moodleuserid).
 * That link makes the row personal data, so the plugin declares it and answers
 * export/delete requests at the system context.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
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
        // The operator's own records (#194, #195): who paused, stopped or resumed all execution, and who imported what.
        $collection->add_database_table('local_catquizlab_globalop', [
            'userid' => 'privacy:metadata:local_catquizlab_globalop:userid',
            'reason' => 'privacy:metadata:local_catquizlab_globalop:reason',
            'timecreated' => 'privacy:metadata:local_catquizlab_globalop:timecreated',
        ], 'privacy:metadata:local_catquizlab_globalop');
        $collection->add_database_table('local_catquizlab_importlog', [
            'userid' => 'privacy:metadata:local_catquizlab_importlog:userid',
            'path' => 'privacy:metadata:local_catquizlab_importlog:path',
            'timecreated' => 'privacy:metadata:local_catquizlab_importlog:timecreated',
        ], 'privacy:metadata:local_catquizlab_importlog');
        $collection->add_database_table('local_catquizlab_classicref', [
            'usercreated' => 'privacy:metadata:local_catquizlab_classicref:usercreated',
            'userrevoked' => 'privacy:metadata:local_catquizlab_classicref:userrevoked',
            'note' => 'privacy:metadata:local_catquizlab_classicref:note',
            'timecreated' => 'privacy:metadata:local_catquizlab_classicref:timecreated',
        ], 'privacy:metadata:local_catquizlab_classicref');
        return $collection;
    }

    /**
     * Return the contexts that contain data for the given user.
     *
     * @param int $userid The user to search.
     * @return contextlist The list of contexts.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();

        // The person data lives at the system context; add it when this user has any.
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                 WHERE ctx.contextlevel = :level
                   AND (EXISTS (
                       SELECT 1
                         FROM {local_catquizlab_person} p
                        WHERE p.moodleuserid = :userid
                   ) OR EXISTS (SELECT 1 FROM {local_catquizlab_globalop} g WHERE g.userid = :userid2)
                     OR EXISTS (SELECT 1 FROM {local_catquizlab_importlog} i WHERE i.userid = :userid3)
                     OR EXISTS (SELECT 1 FROM {local_catquizlab_classicref} c
                                 WHERE c.usercreated = :userid4 OR c.userrevoked = :userid5))";
        $contextlist->add_from_sql($sql, ['level' => \CONTEXT_SYSTEM, 'userid' => $userid, 'userid2' => $userid,
            'userid3' => $userid, 'userid4' => $userid, 'userid5' => $userid]);

        return $contextlist;
    }

    /**
     * Return the users who have data in the given (system) context.
     *
     * @param userlist $userlist The userlist to add matching users to.
     * @return void
     */
    public static function get_users_in_context(userlist $userlist): void {
        if (!$userlist->get_context() instanceof context_system) {
            return;
        }

        $sql = "SELECT moodleuserid
                  FROM {local_catquizlab_person}
                 WHERE moodleuserid IS NOT NULL";
        $userlist->add_from_sql('moodleuserid', $sql, []);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_catquizlab_globalop} WHERE userid > 0', []);
        $userlist->add_from_sql('userid', 'SELECT userid FROM {local_catquizlab_importlog} WHERE userid > 0', []);
        $userlist->add_from_sql(
            'usercreated',
            'SELECT usercreated FROM {local_catquizlab_classicref} WHERE usercreated > 0',
            []
        );
        $userlist->add_from_sql(
            'userrevoked',
            'SELECT userrevoked FROM {local_catquizlab_classicref} WHERE userrevoked > 0',
            []
        );
    }

    /**
     * Export all lab-store data for the approved contexts of a user.
     *
     * @param approved_contextlist $contextlist The approved contexts to export for.
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        if (!self::has_system_context($contextlist->get_contexts())) {
            return;
        }

        $userid = $contextlist->get_user()->id;
        $operations = array_values(array_map(
            static fn($r): array => ['kind' => $r->kind, 'reason' => $r->reason,
            'time' => \core_privacy\local\request\transform::datetime($r->timecreated)],
            $DB->get_records('local_catquizlab_globalop', ['userid' => $userid], 'id')
        ));
        $imports = array_values(array_map(
            static fn($r): array => ['path' => $r->path, 'experimentid' => $r->experimentid,
            'time' => \core_privacy\local\request\transform::datetime($r->timecreated)],
            $DB->get_records('local_catquizlab_importlog', ['userid' => $userid], 'id')
        ));
        $references = array_values(array_map(
            static fn($r): array => ['targetexperimentid' => $r->targetexperimentid,
                'sourceexperimentid' => $r->sourceexperimentid, 'note' => (int) $r->usercreated === (int) $userid
                    ? $r->note : null, 'assigned' => (int) $r->usercreated === (int) $userid
                    ? \core_privacy\local\request\transform::datetime($r->timecreated) : null,
                'revoked' => (int) $r->userrevoked === (int) $userid
                    ? \core_privacy\local\request\transform::datetime($r->timerevoked) : null],
            $DB->get_records_select(
                'local_catquizlab_classicref',
                'usercreated = ? OR userrevoked = ?',
                [$userid, $userid],
                'id'
            )
        ));
        if ($operations !== [] || $imports !== [] || $references !== []) {
            writer::with_context(context_system::instance())->export_data(
                [get_string('pluginname', 'local_catquizlab'), get_string('privacy:path:operations', 'local_catquizlab')],
                (object) ['operations' => $operations, 'imports' => $imports, 'classicreferences' => $references]
            );
        }
        $rows = $DB->get_records('local_catquizlab_person', ['moodleuserid' => $userid]);
        if (!$rows) {
            return;
        }

        $data = [];
        foreach ($rows as $row) {
            $data[] = [
                'runid'         => $row->runid,
                'stratum'       => $row->stratum,
                'abilityglobal' => $row->abilityglobal,
                'profile'       => $row->profilejson,
            ];
        }

        writer::with_context(context_system::instance())->export_data(
            [get_string('pluginname', 'local_catquizlab')],
            (object) ['persons' => $data]
        );
    }

    /**
     * Delete all lab-store person data in the given (system) context.
     *
     * The synthetic person rows are throwaway experiment fixtures, so the row is
     * removed outright rather than anonymised.
     *
     * @param context $context The context to delete in.
     * @return void
     */
    public static function delete_data_for_all_users_in_context(context $context): void {
        global $DB;

        if ($context instanceof context_system) {
            self::delete_people('moodleuserid IS NOT NULL', []);
            // The audits stay as records of what happened; who did it is no longer said.
            $DB->execute('UPDATE {local_catquizlab_globalop} SET userid = 0');
            $DB->execute('UPDATE {local_catquizlab_importlog} SET userid = 0');
            $DB->execute('UPDATE {local_catquizlab_classicref} SET usercreated = 0, userrevoked = 0');
        }
    }

    /**
     * Delete a user's lab-store person data across their approved contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts to delete in.
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;

        if (!self::has_system_context($contextlist->get_contexts())) {
            return;
        }
        self::delete_people('moodleuserid = :person', ['person' => $contextlist->get_user()->id]);
        $DB->set_field('local_catquizlab_globalop', 'userid', 0, ['userid' => $contextlist->get_user()->id]);
        $DB->set_field('local_catquizlab_importlog', 'userid', 0, ['userid' => $contextlist->get_user()->id]);
        $DB->set_field('local_catquizlab_classicref', 'usercreated', 0, ['usercreated' => $contextlist->get_user()->id]);
        $DB->set_field('local_catquizlab_classicref', 'userrevoked', 0, ['userrevoked' => $contextlist->get_user()->id]);
    }

    /**
     * Delete the data of the approved users in the given (system) context.
     *
     * @param approved_userlist $userlist The approved users to delete.
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;

        if (!$userlist->get_context() instanceof context_system) {
            return;
        }
        $userids = $userlist->get_userids();
        if (!$userids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        self::delete_people("moodleuserid $insql", $params);
        $DB->execute("UPDATE {local_catquizlab_globalop} SET userid = 0 WHERE userid $insql", $params);
        $DB->execute("UPDATE {local_catquizlab_importlog} SET userid = 0 WHERE userid $insql", $params);
        $DB->execute("UPDATE {local_catquizlab_classicref} SET usercreated = 0 WHERE usercreated $insql", $params);
        $DB->execute("UPDATE {local_catquizlab_classicref} SET userrevoked = 0 WHERE userrevoked $insql", $params);
    }

    /**
     * Delete people, and say so to what was computed of their runs (#199 AK05): a comparison stored before would go on
     * showing them.
     *
     * @param string $select Which.
     * @param mixed[] $params Its parameters.
     * @return void
     */
    protected static function delete_people(string $select, array $params): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $runids = $DB->get_fieldset_select('local_catquizlab_person', 'DISTINCT runid', $select, $params);
        $DB->delete_records_select('local_catquizlab_person', $select, $params);
        \local_catquizlab\local\run_revision::bump(array_map('intval', $runids));
        $transaction->allow_commit();
    }

    /**
     * Whether the given context list contains the system context.
     *
     * @param context[] $contexts The contexts to check.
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
