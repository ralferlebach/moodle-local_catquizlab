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
 * Upgrade steps for local_catquizlab.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Execute the local_catquizlab upgrade from the given old version.
 *
 * @param int $oldversion The version we are upgrading from.
 * @return bool Always true on success.
 */
function xmldb_local_catquizlab_upgrade($oldversion): bool {
    global $CFG, $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026081000) {
        // Round E0: add the seven tables that turn the single-table stub into
        // the full lab store. The definitions are read straight from the
        // plugin's own install.xml, so a fresh install (which ran install.xml)
        // and an upgraded install converge on the identical schema with no
        // duplicated table definitions to drift apart.
        $newtables = [
            'local_catquizlab_run',
            'local_catquizlab_pool',
            'local_catquizlab_person',
            'local_catquizlab_attempt',
            'local_catquizlab_result',
            'local_catquizlab_exportlog',
            'local_catquizlab_transfer',
        ];

        $xmldbfile = new xmldb_file($CFG->dirroot . '/local/catquizlab/db/install.xml');
        $xmldbfile->loadXMLStructure();
        $structure = $xmldbfile->getStructure();

        foreach ($newtables as $tablename) {
            if (!$dbman->table_exists($tablename)) {
                $dbman->create_table($structure->getTable($tablename));
            }
        }

        upgrade_plugin_savepoint(true, 2026081000, 'local', 'catquizlab');
    }

    if ($oldversion < 2026081001) {
        // Correction (architektur.md 2.6.A): different item parameterisations are
        // realised as physically different questions grouped by item scales, not
        // as CAT contexts (which model calibration scopes of the same items and
        // would blur ground truth, tagging and depletion). The pool table drops
        // contextid in favour of scaleid + questioncategoryid.
        $table = new xmldb_table('local_catquizlab_pool');

        $contextid = new xmldb_field('contextid');
        if ($dbman->field_exists($table, $contextid)) {
            $dbman->drop_field($table, $contextid);
        }

        $scaleid = new xmldb_field('scaleid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'recipejson');
        if (!$dbman->field_exists($table, $scaleid)) {
            $dbman->add_field($table, $scaleid);
        }

        $questioncategoryid = new xmldb_field('questioncategoryid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'scaleid');
        if (!$dbman->field_exists($table, $questioncategoryid)) {
            $dbman->add_field($table, $questioncategoryid);
        }

        upgrade_plugin_savepoint(true, 2026081001, 'local', 'catquizlab');
    }

    if ($oldversion < 2026081011) {
        // E2.4: a run records the course its simulated users are enrolled in and
        // the adaptivequiz CAT test's course-module id.
        local_catquizlab_upgrade_add_run_course_columns($dbman);
        upgrade_plugin_savepoint(true, 2026081011, 'local', 'catquizlab');
    }

    if ($oldversion < 2026081033) {
        // E2.1: mapping of a run's materialised engine scales to the profile.
        local_catquizlab_upgrade_add_scalemap_table($dbman);
        upgrade_plugin_savepoint(true, 2026081033, 'local', 'catquizlab');
    }

    if ($oldversion < 2026081048) {
        // E3.1: attempt retry limiting and staggering/backoff.
        local_catquizlab_upgrade_add_attempt_retry_columns($dbman);
        upgrade_plugin_savepoint(true, 2026081048, 'local', 'catquizlab');
    }

    if ($oldversion < 2026083100) {
        // Schema 2: the ground truth of an item is kept apart from what the
        // engine was told, so calibration and tagging errors become real
        // robustness conditions instead of annotations nobody reads.
        local_catquizlab_upgrade_add_item_table($dbman);
        local_catquizlab_upgrade_add_pool_lifecycle_columns($dbman);
        local_catquizlab_upgrade_add_person_twin_columns($dbman);
        local_catquizlab_upgrade_add_run_masterseed($dbman);
        upgrade_plugin_savepoint(true, 2026083100, 'local', 'catquizlab');
    }

    if ($oldversion < 2026083102) {
        // Reusable pool and person building blocks, so a new experiment can
        // cite an existing scale structure or person model instead of
        // restating it and hoping the numbers match.
        local_catquizlab_upgrade_add_preset_table($dbman);
        upgrade_plugin_savepoint(true, 2026083102, 'local', 'catquizlab');
    }

    if ($oldversion < 2026083109) {
        // Issue #8: experiments live in one shared course, one section each,
        // instead of a course per run.
        local_catquizlab_upgrade_add_experiment_container($dbman);
        upgrade_plugin_savepoint(true, 2026083109, 'local', 'catquizlab');
    }

    if ($oldversion < 2026091301) {
        // A claim needs an owner and an expiry. Recovery used to key on
        // timemodified, which a worker refreshes while it works, so a genuinely
        // stuck attempt and a slow one looked alike.
        $table = new xmldb_table('local_catquizlab_attempt');

        $field = new xmldb_field('leaseowner', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'tries');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('leaseexpires', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'leaseowner');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $field = new xmldb_field('lasterror', XMLDB_TYPE_TEXT, null, null, null, null, null, 'leaseexpires');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // The worker registry. Without it a worker exists only as a process,
        // and nothing can say whether a slot is already taken.
        $table = new xmldb_table('local_catquizlab_worker');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $table->add_field('workerid', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
            $table->add_field('slot', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('status', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('pid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
            $table->add_field('hostname', XMLDB_TYPE_CHAR, '255', null, null, null, null);
            $table->add_field('jobsdone', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('lasterror', XMLDB_TYPE_TEXT, null, null, null, null, null);
            $table->add_field('heartbeat', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_index('workerid', XMLDB_INDEX_UNIQUE, ['workerid']);
            $table->add_index('slotstatus', XMLDB_INDEX_NOTUNIQUE, ['slot', 'status']);
            $table->add_index('heartbeat', XMLDB_INDEX_NOTUNIQUE, ['heartbeat']);
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026091301, 'local', 'catquizlab');
    }

    if ($oldversion < 2026091401) {
        // A worker only spoke when it claimed and when it finished, and an
        // attempt takes minutes: a working worker went quiet for as long as the
        // timeout that declares it dead.
        $table = new xmldb_table('local_catquizlab_worker');

        foreach (
            [
            ['currentattempt', XMLDB_TYPE_INTEGER, '10', XMLDB_NOTNULL, '0', 'lasterror'],
            ['workerstate', XMLDB_TYPE_CHAR, '20', null, null, 'currentattempt'],
            ['stoprequested', XMLDB_TYPE_INTEGER, '10', XMLDB_NOTNULL, '0', 'workerstate'],
            ] as [$name, $type, $precision, $notnull, $default, $previous]
        ) {
            $field = new xmldb_field($name, $type, $precision, null, $notnull, null, $default, $previous);
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_plugin_savepoint(true, 2026091401, 'local', 'catquizlab');
    }

    if ($oldversion < 2026091411) {
        // A failed run's story was spread across the Moodle task log, the run
        // manifest, the worker log, the interface and the database — and a
        // reset destroyed most of it. This keeps it, per execution attempt.
        $table = new xmldb_table('local_catquizlab_runlog');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('runid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('attemptno', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '1');
        $table->add_field('event', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
        $table->add_field('stage', XMLDB_TYPE_CHAR, '40', null, null, null, null);
        $table->add_field('detail', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('dbqueries', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('duration', XMLDB_TYPE_NUMBER, '10, 3', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('runattempt', XMLDB_INDEX_NOTUNIQUE, ['runid', 'attemptno']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026091411, 'local', 'catquizlab');
    }

    if ($oldversion < 2026091414) {
        // Diagnosis was spread over Moodle notifications, task logs, worker
        // logs, the run manifest, the operations page and the database, so a
        // defect could not be reconstructed as a sequence: what was clicked,
        // what ran, with what parameters, and what came back.
        $table = new xmldb_table('local_catquizlab_debug');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('channel', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('action', XMLDB_TYPE_CHAR, '80', null, XMLDB_NOTNULL, null, null);
        $table->add_field('page', XMLDB_TYPE_CHAR, '120', null, null, null, null);
        $table->add_field('params', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('outcome', XMLDB_TYPE_CHAR, '20', null, null, null, null);
        $table->add_field('detail', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('runid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('timecreated', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026091414, 'local', 'catquizlab');
    }

    if ($oldversion < 2026091604) {
        // UNIQUE(runid, catscaleid) stopped the same physical scale appearing
        // twice and said nothing about a run owning two different roots, which
        // is the shape the defect actually took. A logical key can say it.
        $table = new xmldb_table('local_catquizlab_scalemap');

        $nodekey = new xmldb_field(
            'nodekey',
            XMLDB_TYPE_CHAR,
            '40',
            null,
            XMLDB_NOTNULL,
            null,
            'root',
            'subscaleindex'
        );
        if (!$dbman->field_exists($table, $nodekey)) {
            $dbman->add_field($table, $nodekey);
        }

        $generation = new xmldb_field(
            'generation',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '1',
            'nodekey'
        );
        if (!$dbman->field_exists($table, $generation)) {
            $dbman->add_field($table, $generation);
        }

        // Existing rows get their logical key from the indices they already
        // carry, and their generation from the order the roots were created —
        // so an installation with duplicates can take the index rather than
        // being refused by it.
        foreach ($DB->get_fieldset_sql('SELECT DISTINCT runid FROM {local_catquizlab_scalemap}') as $runid) {
            $generationno = 0;
            $context = [];

            foreach ($DB->get_records('local_catquizlab_scalemap', ['runid' => $runid], 'id ASC') as $row) {
                $contextid = (int) $row->contextid;
                if (!array_key_exists($contextid, $context)) {
                    $context[$contextid] = ++$generationno;
                }

                $level = (int) $row->level;
                if ($level === 0) {
                    $key = 'root';
                } else if ($level === 1) {
                    $key = 'c' . (int) $row->categoryindex;
                } else {
                    $key = 'c' . (int) $row->categoryindex . 's' . (int) $row->subscaleindex;
                }

                $DB->update_record('local_catquizlab_scalemap', (object) [
                    'id'         => $row->id,
                    'nodekey'    => $key,
                    'generation' => $context[$contextid],
                ]);
            }
        }

        // Now that every row has one, the column can say so.
        $notnull = new xmldb_field(
            'nodekey',
            XMLDB_TYPE_CHAR,
            '40',
            null,
            XMLDB_NOTNULL,
            null,
            null,
            'subscaleindex'
        );
        // A site from before this table got it on the way here in its present form, index and all: nothing is left to do.
        $index = new xmldb_index('runnodekey', XMLDB_INDEX_UNIQUE, ['runid', 'generation', 'nodekey']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->change_field_notnull($table, $notnull);
            $dbman->add_index($table, $index);
        }

        upgrade_plugin_savepoint(true, 2026091604, 'local', 'catquizlab');
    }

    if ($oldversion < 2026091609) {
        // One click produces entries in the debug trace, the run log, a task
        // and a worker. Without a shared id they are a list of things that
        // happened near each other, and reading a defect means guessing which
        // belong together.
        $additions = [
            'local_catquizlab_debug' => [
                ['correlationid', XMLDB_TYPE_CHAR, '32', null, null, 'runid'],
                ['taskclassname', XMLDB_TYPE_CHAR, '120', null, null, 'correlationid'],
            ],
            'local_catquizlab_runlog' => [
                ['correlationid', XMLDB_TYPE_CHAR, '32', null, null, 'duration'],
                ['taskid', XMLDB_TYPE_INTEGER, '10', XMLDB_NOTNULL, '0', 'correlationid'],
                ['taskclassname', XMLDB_TYPE_CHAR, '120', null, null, 'taskid'],
            ],
        ];

        foreach ($additions as $tablename => $fields) {
            $table = new xmldb_table($tablename);
            if (!$dbman->table_exists($table)) {
                continue;
            }

            foreach ($fields as [$name, $type, $precision, $notnull, $default, $previous]) {
                $field = new xmldb_field($name, $type, $precision, null, $notnull, null, $default, $previous);
                if (!$dbman->field_exists($table, $field)) {
                    $dbman->add_field($table, $field);
                }
            }
        }

        $table = new xmldb_table('local_catquizlab_debug');
        $index = new xmldb_index('correlationid', XMLDB_INDEX_NOTUNIQUE, ['correlationid']);
        if ($dbman->table_exists($table) && !$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        upgrade_plugin_savepoint(true, 2026091609, 'local', 'catquizlab');
    }

    if ($oldversion < 2026091710) {
        // Experiments waiting their turn. A queue held in a task's memory
        // forgets everything the moment cron restarts, and somebody who queued
        // five experiments before going home would find none of them had run.
        $table = new xmldb_table('local_catquizlab_execqueue');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('experimentid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('state', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'waiting');
        $table->add_field('position', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('reason', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timestarted', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timefinished', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('statepos', XMLDB_INDEX_NOTUNIQUE, ['state', 'position']);
        $table->add_index('experimentid', XMLDB_INDEX_NOTUNIQUE, ['experimentid']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026091710, 'local', 'catquizlab');
    }

    if ($oldversion < 2026091902) {
        // The pipeline task used to ship disabled, and Moodle re-applies the
        // shipped default whenever a plugin upgrade rewrites the task table.
        // Every upgrade therefore switched the pipeline off on installations
        // that had it on. The task ships enabled now; this restores it on any
        // installation whose plugin is enabled, which is the state they had.
        if (get_config('local_catquizlab', 'enabled')) {
            $task = $DB->get_record('task_scheduled', [
                'classname' => '\\local_catquizlab\\task\\pipeline_tick',
            ]);
            if ($task && (int) $task->disabled === 1) {
                $DB->set_field('task_scheduled', 'disabled', 0, ['id' => $task->id]);
            }
        }

        upgrade_plugin_savepoint(true, 2026091902, 'local', 'catquizlab');
    }

    if ($oldversion < 2026091903) {
        // Room for the stop reason beside the state: "stopped:stop-requested"
        // is longer than the twenty characters the column had.
        $table = new xmldb_table('local_catquizlab_worker');
        $field = new xmldb_field('workerstate', XMLDB_TYPE_CHAR, '40', null, null, null, null, 'currentattempt');
        if ($dbman->field_exists($table, $field)) {
            $dbman->change_field_precision($table, $field);
        }

        // Where the circuit breaker keeps the cause. It wrote lasterror to the
        // run since 0.6.63, and Moodle dropped the field silently because the
        // column did not exist — so the cause was never stored on the run and
        // "Division by zero (×10)" was read from the attempts each time.
        $table = new xmldb_table('local_catquizlab_run');
        $field = new xmldb_field('lasterror', XMLDB_TYPE_TEXT, null, null, null, null, null);
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026091903, 'local', 'catquizlab');
    }

    if ($oldversion < 2026092302) {
        // Indexes the queue needs once it is large. On fifty thousand queued
        // sittings a claim took 4.8 seconds and a live poll 6.9, because every
        // question about "queued and due" or "this person is busy" scanned the
        // whole table. With six workers claiming and a browser polling every
        // two seconds, that is the server's whole capacity spent on finding
        // work rather than doing it.
        $table = new xmldb_table('local_catquizlab_attempt');
        // Counting the queue groups by run within one status, so the status
        // comes first: the other way round the database reads every row to
        // answer "how many are queued, per run".
        $indexes = [
            'status-nextruntime'  => ['status', 'nextruntime'],
            'personid-status'     => ['personid', 'status'],
            'status-leaseexpires' => ['status', 'leaseexpires'],
            'status-runid'        => ['status', 'runid'],
        ];
        foreach ($indexes as $name => $fields) {
            $index = new xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, $fields);
            if (!$dbman->index_exists($table, $index)) {
                $dbman->add_index($table, $index);
            }
        }

        upgrade_plugin_savepoint(true, 2026092302, 'local', 'catquizlab');
    }

    if ($oldversion < 2026092310) {
        // The history of a sitting's executions. A retry cleared tries,
        // nextruntime and lasterror, so the diagnosis of the try before it was
        // gone — exactly when somebody needs it, which is after a retry did not
        // help either.
        $table = new xmldb_table('local_catquizlab_attemptlog');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('attemptid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('runid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('tryno', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('outcome', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
            $table->add_field('workerid', XMLDB_TYPE_CHAR, '100');
            $table->add_field('engineattemptid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('runtimems', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('detail', XMLDB_TYPE_TEXT);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_index('attemptid-id', XMLDB_INDEX_NOTUNIQUE, ['attemptid', 'id']);
            $table->add_index('runid-outcome', XMLDB_INDEX_NOTUNIQUE, ['runid', 'outcome']);
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026092310, 'local', 'catquizlab');
    }

    if ($oldversion < 2026092311) {
        // What the log filters need to be more than free text: millisecond
        // time, so two entries of the same second keep their order, and the
        // sitting, worker and experiment an entry is about, as columns rather
        // than as words inside a JSON blob that only a text search could find.
        $debug = new xmldb_table('local_catquizlab_debug');
        $fields = [
            new xmldb_field('timecreatedms', XMLDB_TYPE_INTEGER, '13'),
            new xmldb_field('attemptid', XMLDB_TYPE_INTEGER, '10'),
            new xmldb_field('workerid', XMLDB_TYPE_CHAR, '100'),
            new xmldb_field('experimentid', XMLDB_TYPE_INTEGER, '10'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($debug, $field)) {
                $dbman->add_field($debug, $field);
            }
        }
        foreach (['workerid' => ['workerid'], 'attemptid' => ['attemptid']] as $name => $fields) {
            $index = new xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, $fields);
            if (!$dbman->index_exists($debug, $index)) {
                $dbman->add_index($debug, $index);
            }
        }

        $runlog = new xmldb_table('local_catquizlab_runlog');
        $field = new xmldb_field('timecreatedms', XMLDB_TYPE_INTEGER, '13');
        if (!$dbman->field_exists($runlog, $field)) {
            $dbman->add_field($runlog, $field);
        }

        upgrade_plugin_savepoint(true, 2026092311, 'local', 'catquizlab');
    }

    if ($oldversion < 2026092706) {
        // The diagnosis of an execution in fields, and the request it came in
        // on. A failure used to be one line of text: the phase, the page, the
        // error code and the engine's exception were all in it, and none of
        // them could be filtered, counted or linked.
        $table = new xmldb_table('local_catquizlab_attemptlog');
        $fields = [
            new xmldb_field('diagnosis', XMLDB_TYPE_TEXT),
            new xmldb_field('correlationid', XMLDB_TYPE_CHAR, '64'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_plugin_savepoint(true, 2026092706, 'local', 'catquizlab');
    }

    if ($oldversion < 2026092806) {
        // A normalised reason per execution (#107): countable and filterable
        // where the reported text is neither.
        $table = new xmldb_table('local_catquizlab_attemptlog');
        $field = new xmldb_field('reasoncode', XMLDB_TYPE_CHAR, '40');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $index = new xmldb_index('runid-reasoncode', XMLDB_INDEX_NOTUNIQUE, ['runid', 'reasoncode']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        upgrade_plugin_savepoint(true, 2026092806, 'local', 'catquizlab');
    }

    if ($oldversion < 2026100100) {
        // One claim per twin and run (#116). Existing people are left as they
        // are — duplicates included, which only an operator may remove — but
        // every (run, twin) already present is claimed, so that none of them
        // can be materialised again. A site installed (not upgraded) with an early build has no twin columns yet: they
        // were missing from its installation.
        local_catquizlab_upgrade_add_person_twin_columns($dbman);
        local_catquizlab_upgrade_add_run_masterseed($dbman);
        $table = new xmldb_table('local_catquizlab_twinclaim');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
            $table->add_field('runid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
            $table->add_field('twinid', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
            $table->add_field('personid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('runid', XMLDB_KEY_FOREIGN, ['runid'], 'local_catquizlab_run', ['id']);
            $table->add_index('runid-twinid', XMLDB_INDEX_UNIQUE, ['runid', 'twinid']);
            $dbman->create_table($table);
        }
        $groups = $DB->get_recordset_sql(
            "SELECT runid, twinid, MIN(id) AS personid
               FROM {local_catquizlab_person}
              WHERE twinid IS NOT NULL AND twinid <> ''
           GROUP BY runid, twinid"
        );
        foreach ($groups as $group) {
            $claimed = $DB->record_exists('local_catquizlab_twinclaim', ['runid' => $group->runid, 'twinid' => $group->twinid]);
            if ($claimed === false) {
                $DB->insert_record('local_catquizlab_twinclaim', (object) [
                    'runid' => $group->runid, 'twinid' => $group->twinid,
                    'personid' => $group->personid, 'timecreated' => time(),
                ]);
            }
        }
        $groups->close();
        upgrade_plugin_savepoint(true, 2026100100, 'local', 'catquizlab');
    }

    if ($oldversion < 2026100106) {
        // When a staggered worker begins to claim work (#120).
        $table = new xmldb_table('local_catquizlab_worker');
        $field = new xmldb_field('startsat', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'heartbeat');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026100106, 'local', 'catquizlab');
    }

    if ($oldversion < 2026101301) {
        // Runs the circuit breaker held as failed become runs held as paused
        // (#133): not terminal, resumable after a readiness check, with their cause.
        \local_catquizlab\local\circuit_breaker::migrate_failed_held();
        upgrade_plugin_savepoint(true, 2026101301, 'local', 'catquizlab');
    }

    if ($oldversion < 2026101302) {
        // The process's own start (#124): the registry row is reused when a
        // worker identity restarts, and its age is not the process's uptime.
        $table = new xmldb_table('local_catquizlab_worker');
        $field = new xmldb_field('timestarted', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'startsat');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026101302, 'local', 'catquizlab');
    }

    if ($oldversion < 2026101303) {
        // The load guard counts the last minutes over the whole installation (#124).
        $log = new xmldb_table('local_catquizlab_attemptlog');
        $index = new xmldb_index('timecreated-outcome', XMLDB_INDEX_NOTUNIQUE, ['timecreated', 'outcome']);
        if (!$dbman->index_exists($log, $index)) {
            $dbman->add_index($log, $index);
        }
        upgrade_plugin_savepoint(true, 2026101303, 'local', 'catquizlab');
    }

    if ($oldversion < 2026110902) {
        // Deleting is a state of the experiment (0.7.50), not something read off the task queue: a delete whose
        // task failed or vanished had left the experiment looking untouched.
        $table = new xmldb_table('local_catquizlab_experiment');
        $fields = [
            new xmldb_field('timedeleting', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timemodified'),
            new xmldb_field('deleteerror', XMLDB_TYPE_TEXT, null, null, null, null, null, 'timedeleting'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026110902, 'local', 'catquizlab');
    }

    if ($oldversion < 2026111001) {
        // The size of each trace, kept beside it (#147): the results read traces in batches bounded by bytes, and
        // measuring every trace on every page would read them all twice.
        $table = new xmldb_table('local_catquizlab_attempt');
        $field = new xmldb_field('tracebytes', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'tracejson');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        local_catquizlab_upgrade_measure_traces();
        upgrade_plugin_savepoint(true, 2026111001, 'local', 'catquizlab');
    }

    if ($oldversion < 2026111101) {
        // The digest of each trace beside it (#147): the results read the end of a sitting, its items and responses,
        // not the engine's record of every step, which is nine tenths of a long trace. Filled in by a task for the
        // sittings collected before; until then the results take the digest from the trace as they read it.
        $table = new xmldb_table('local_catquizlab_attempt');
        $fields = [
            new xmldb_field('digestjson', XMLDB_TYPE_TEXT, null, null, null, null, null, 'tracebytes'),
            new xmldb_field('digestbytes', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'digestjson'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        \core\task\manager::queue_adhoc_task(new \local_catquizlab\task\build_trace_digests(), true);
        upgrade_plugin_savepoint(true, 2026111101, 'local', 'catquizlab');
    }

    if ($oldversion < 2026111500) {
        // The canonical item across runs and the fingerprints of items and pools (#154). Filled in when a pool is
        // materialised from now on; items and pools from before stay without, said as such, never guessed.
        $table = new xmldb_table('local_catquizlab_item');
        $fields = [
            new xmldb_field('itemkey', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'mistagged'),
            new xmldb_field('contentfp', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'itemkey'),
            new xmldb_field('fingerprint', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'contentfp'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $index = new xmldb_index('runid-itemkey', XMLDB_INDEX_NOTUNIQUE, ['runid', 'itemkey']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        $pool = new xmldb_table('local_catquizlab_pool');
        $field = new xmldb_field('fingerprint', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'questioncategoryid');
        if (!$dbman->field_exists($pool, $field)) {
            $dbman->add_field($pool, $field);
        }
        upgrade_plugin_savepoint(true, 2026111500, 'local', 'catquizlab');
    }

    if ($oldversion < 2026111501) {
        // Sittings an operator closed are cancelled, not failed (#166). From 0.7.49 a stopped experiment, and the
        // operations page's "stop the pipeline", closed the open sittings as failed with a fixed text as their error;
        // the progress pages counted them as failures (CLARA: 4982 "failed for good" of 6000 after a stop). Exactly
        // those are reclassified, by that text, which nothing else writes: from a stop, only in runs that are
        // cancelled. A sitting that failed for any other reason stays failed. Nothing else of the row changes.
        local_catquizlab_upgrade_reclassify_cancelled();
        upgrade_plugin_savepoint(true, 2026111501, 'local', 'catquizlab');
    }

    if ($oldversion < 2026112102) {
        // Decisions on whose engine progress a sitting carries (#168).
        if (!$dbman->table_exists('local_catquizlab_provenance')) {
            $dbman->install_one_table_from_xmldb_file(
                $CFG->dirroot . '/local/catquizlab/db/install.xml',
                'local_catquizlab_provenance'
            );
        }
        upgrade_plugin_savepoint(true, 2026112102, 'local', 'catquizlab');
    }

    if ($oldversion < 2026112701) {
        // The execution's identity (#173, re-audit 27.11.2026): every call that changes a sitting names the execution
        // holding its claim; the history keeps it. Try numbers are cleared by a reset — CLARA run 103 went 2, 3, 2 —
        // so they cannot be it. Sittings of earlier versions have none (0): a call naming none is fenced, and a
        // running sitting of an earlier version is handed back by the lease recovery as before.
        $table = new xmldb_table('local_catquizlab_attempt');
        $fields = [
            new xmldb_field('executionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'leaseexpires'),
            new xmldb_field('completionjson', XMLDB_TYPE_TEXT, null, null, null, null, null, 'executionid'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $log = new xmldb_table('local_catquizlab_attemptlog');
        $field = new xmldb_field('executionid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'tryno');
        if (!$dbman->field_exists($log, $field)) {
            $dbman->add_field($log, $field);
        }
        // Engine attempts an explicit recovery decision took out of a sitting.
        if (!$dbman->table_exists('local_catquizlab_retired')) {
            $dbman->install_one_table_from_xmldb_file(
                $CFG->dirroot . '/local/catquizlab/db/install.xml',
                'local_catquizlab_retired'
            );
        }
        upgrade_plugin_savepoint(true, 2026112701, 'local', 'catquizlab');
    }

    if ($oldversion < 2026120103) {
        // A cleanup of the person's engine parameters cut off after the trace was stored is resumed, not lost (order of
        // 01.12.2026 §3.1, #174 AK02): the flag is set with the trace and cleared once the parameters are gone. Sittings
        // collected before have 0: nothing historical is changed; cli/param_cleanup.php lists them, read-only.
        $table = new xmldb_table('local_catquizlab_attempt');
        $field = new xmldb_field('paramcleanup', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'completionjson');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $index = new xmldb_index('paramcleanup', XMLDB_INDEX_NOTUNIQUE, ['paramcleanup']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026120103, 'local', 'catquizlab');
    }

    if ($oldversion < 2026120502) {
        // The worker process's generation (#184, re-audit 05.12.2026): written with every registration of a process, and
        // every claim, heartbeat, report, stop and release must name it. Rows of processes registered before stay
        // without one; such a process is refused work by its contract (job_claim::WORKER_CONTRACT) and can only stop.
        $table = new xmldb_table('local_catquizlab_worker');
        $field = new xmldb_field('generation', XMLDB_TYPE_CHAR, '32', null, null, null, null, 'timestarted');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // The engine strategies' fingerprint moved to an application cache (#182 DoD02): the config value is gone.
        unset_config('enginestrategyfingerprint', 'local_catquizlab');
        upgrade_plugin_savepoint(true, 2026120502, 'local', 'catquizlab');
    }

    if ($oldversion < 2026120801) {
        // The run's own adaptive quiz instance, persisted (#161 AK3/AK-CI-02/03, re-audit 08.12.2026): a deep deletion
        // whose activity is gone cleans the CAT rows of that instance only, never of one it derives from CAT attempts.
        // Filled from the course module where it still exists; a run whose module is gone already stays without one,
        // and its leftover CAT rows block the deletion with the reason instead of being guessed.
        $table = new xmldb_table('local_catquizlab_run');
        $field = new xmldb_field('testinstance', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'testcmid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $module = (int) $DB->get_field('modules', 'id', ['name' => 'adaptivequiz']);
        if ($module > 0) {
            $rows = $DB->get_recordset_sql(
                'SELECT r.id, cm.instance FROM {local_catquizlab_run} r
                   JOIN {course_modules} cm ON cm.id = r.testcmid AND cm.module = :module
                  WHERE r.testcmid > 0 AND r.testinstance IS NULL',
                ['module' => $module]
            );
            foreach ($rows as $row) {
                $DB->set_field('local_catquizlab_run', 'testinstance', (int) $row->instance, ['id' => (int) $row->id]);
            }
            $rows->close();
        }
        upgrade_plugin_savepoint(true, 2026120801, 'local', 'catquizlab');
    }

    if ($oldversion < 2026120902) {
        // The global execution control (#194): its operations, one row each (the audit), and the mode as one value —
        // the row every admission of new work locks in its own commit. Written as running: an upgrade holds nothing.
        $table = new xmldb_table('local_catquizlab_globalop');
        if (!$dbman->table_exists($table)) {
            $dbman->install_one_table_from_xmldb_file(
                $CFG->dirroot . '/local/catquizlab/db/install.xml',
                'local_catquizlab_globalop'
            );
        }
        // What an archive import stored, entry by entry (#195): nothing twice on a resubmission.
        $table = new xmldb_table('local_catquizlab_importlog');
        if (!$dbman->table_exists($table)) {
            $dbman->install_one_table_from_xmldb_file(
                $CFG->dirroot . '/local/catquizlab/db/install.xml',
                'local_catquizlab_importlog'
            );
        }
        if (get_config('local_catquizlab', 'globalcontrol') === false) {
            set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
        }
        // The execution order of #186: the line's entry carries its pending intent, its generation, its plan and the
        // artefacts confirmed so far; and the runs an operator's stop of the experiment cancelled (#194).
        $table = new xmldb_table('local_catquizlab_execqueue');
        $fields = [
            new xmldb_field('intent', XMLDB_TYPE_CHAR, '20', null, null, null, null, 'timefinished'),
            new xmldb_field('intentrun', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'intent'),
            new xmldb_field('generation', XMLDB_TYPE_CHAR, '32', null, null, null, null, 'intentrun'),
            new xmldb_field('planned', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'generation'),
            new xmldb_field('planhash', XMLDB_TYPE_CHAR, '40', null, null, null, null, 'planned'),
            new xmldb_field('confirmed', XMLDB_TYPE_TEXT, null, null, null, null, null, 'planhash'),
            new xmldb_field('stopped', XMLDB_TYPE_TEXT, null, null, null, null, null, 'confirmed'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        // The runtime a worker process runs on, bound by the server (#196).
        $table = new xmldb_table('local_catquizlab_worker');
        $field = new xmldb_field('runtimefp', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'startsat');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026120902, 'local', 'catquizlab');
    }

    if ($oldversion < 2026122200) {
        // Explicit CLASSIC references across campaigns (#198). A new table, empty after the upgrade: no experiment is
        // paired with another one by the upgrade, and no existing result changes.
        $table = new xmldb_table('local_catquizlab_classicref');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('targetexperimentid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('sourceexperimentid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('status', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1');
        $table->add_field('compatjson', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('compathash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('note', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('usercreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('userrevoked', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timerevoked', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('revokereason', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('targetexperimentid', XMLDB_KEY_FOREIGN, ['targetexperimentid'], 'local_catquizlab_experiment', ['id']);
        $table->add_key('sourceexperimentid', XMLDB_KEY_FOREIGN, ['sourceexperimentid'], 'local_catquizlab_experiment', ['id']);
        $table->add_index('targetstatus', XMLDB_INDEX_NOTUNIQUE, ['targetexperimentid', 'status']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026122200, 'local', 'catquizlab');
    }

    if ($oldversion < 2026122201) {
        // At most one active CLASSIC reference per target, held by the database (#198 AK01, re-audit 2026122200):
        // activetarget is the target while a row is active, null once revoked, under a unique index. Filled for the
        // rows active now; a target with more than one active row (assign() refused that, but nothing held it) keeps
        // none filled, stays refused by classic_reference::active() and is repaired by nobody but the operator.
        $table = new xmldb_table('local_catquizlab_classicref');
        $field = new xmldb_field('activetarget', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'revokereason');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $counts = $DB->get_records_sql_menu(
            "SELECT targetexperimentid, COUNT(id) FROM {local_catquizlab_classicref} WHERE status = 1
           GROUP BY targetexperimentid"
        );
        foreach ($counts as $target => $n) {
            if ((int) $n === 1) {
                $DB->execute(
                    "UPDATE {local_catquizlab_classicref} SET activetarget = targetexperimentid
                      WHERE targetexperimentid = :t AND status = 1",
                    ['t' => (int) $target]
                );
            }
        }
        $index = new xmldb_index('activetarget', XMLDB_INDEX_UNIQUE, ['activetarget']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        // The engine's validity measures of old sittings, written by a task now — a view writes nothing (#199).
        \core\task\manager::queue_adhoc_task(new \local_catquizlab\task\backfill_engine_measures());
        upgrade_plugin_savepoint(true, 2026122201, 'local', 'catquizlab');
    }

    if ($oldversion < 2026122301) {
        // The revision of every run's data and the snapshots of finished results (#199 AK04/AK05). The counters start
        // for the runs there are, in one statement; no sitting is read. The snapshots are built in the background.
        foreach (['local_catquizlab_revision', 'local_catquizlab_snapshot'] as $name) {
            if (!$dbman->table_exists(new xmldb_table($name))) {
                $dbman->install_one_table_from_xmldb_file($CFG->dirroot . '/local/catquizlab/db/install.xml', $name);
            }
        }
        $DB->execute('INSERT INTO {local_catquizlab_revision} (runid, revision)
            SELECT r.id, 1 FROM {local_catquizlab_run} r
             WHERE NOT EXISTS (SELECT 1 FROM {local_catquizlab_revision} v WHERE v.runid = r.id)');
        // The newest line of each run in the two logs: what the live view's revision asks for at every poll.
        foreach (['local_catquizlab_runlog', 'local_catquizlab_attemptlog'] as $name) {
            $table = new xmldb_table($name);
            $index = new xmldb_index('runid-id', XMLDB_INDEX_NOTUNIQUE, ['runid', 'id']);
            if (!$dbman->index_exists($table, $index)) {
                $dbman->add_index($table, $index);
            }
        }

        upgrade_plugin_savepoint(true, 2026122301, 'local', 'catquizlab');
    }

    if ($oldversion < 2026122400) {
        // The engine each execution is played under (#198 AK02). The executions there are keep none: what they were played
        // under is proven by the upgrade log or not at all, never filled in here.
        $table = new xmldb_table('local_catquizlab_attemptlog');
        $field = new xmldb_field('engine', XMLDB_TYPE_CHAR, '120', null, null, null, null, 'reasoncode');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026122400, 'local', 'catquizlab');
    }

    if ($oldversion < 2026122800) {
        // The account of a simulated person is open only while its sitting is played: every one nobody plays with is
        // suspended, without a password, its sessions ended. A sitting in play keeps its account until it ends. The
        // reserved address says whose account it is, never a person's.
        local_catquizlab_upgrade_close_simulated_accounts();
        unset_config('worker_login_suffix', 'local_catquizlab');
        // A new service key: workers of the build before are not admitted any more, and the old key ends with them.
        local_catquizlab_upgrade_renew_worker_token();
        // A run handed to the central installation is known by its counterpart and its own name (#203).
        local_catquizlab_upgrade_add_transfer_identity($dbman);
        // Installed or upgraded, the tables are the same (#204).
        local_catquizlab_upgrade_align_tables($dbman);

        upgrade_plugin_savepoint(true, 2026122800, 'local', 'catquizlab');
    }

    if ($oldversion < 2026122900) {
        // The sittings bound to an engine attempt are looked up by it (the settings page, a start's preview): without an
        // index each look-up read the whole table.
        $table = new xmldb_table('local_catquizlab_attempt');
        $index = new xmldb_index('engineattemptid', XMLDB_INDEX_NOTUNIQUE, ['engineattemptid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        upgrade_plugin_savepoint(true, 2026122900, 'local', 'catquizlab');
    }

    if ($oldversion < 2026123100) {
        // Who may be in a course while it is changed (#217).
        local_catquizlab_upgrade_add_tables($dbman, ['local_catquizlab_coursegate', 'local_catquizlab_gatehold']);
        // What holds a share of the site's capacity (#218), and mass work done packet by packet (#219).
        local_catquizlab_upgrade_add_tables($dbman, ['local_catquizlab_budget', 'local_catquizlab_chain']);
        // Sittings approved to be measured again (#215).
        local_catquizlab_upgrade_add_tables($dbman, ['local_catquizlab_remeasure']);
        upgrade_plugin_savepoint(true, 2026123100, 'local', 'catquizlab');
    }

    if ($oldversion < 2027010100) {
        // Incomplete sittings confirmed to be put back (#221).
        local_catquizlab_upgrade_add_tables($dbman, ['local_catquizlab_recovery']);
        upgrade_plugin_savepoint(true, 2027010100, 'local', 'catquizlab');
    }

    // Every upgrade (#196): the worker runtime this release requires is
    // asked for once. Only a task is queued here — no npm, no network, nothing in this request or its transaction. A
    // request that cannot be queued now is asked for again by the next start or the setup.
    try {
        \local_catquizlab\local\runtime_installer::request('upgrade');
    } catch (\Throwable $e) {
        debugging('local_catquizlab: worker runtime not requested: ' . $e->getMessage(), DEBUG_DEVELOPER);
    }

    return true;
}

/**
 * Reclassify the sittings a stop closed as failed before 2026111501 as cancelled (#166).
 *
 * @return int How many.
 */
function local_catquizlab_upgrade_reclassify_cancelled(): int {
    global $DB;

    $error = $DB->sql_compare_text('a.lasterror', 255);
    [$stopsql, $stopparams] = $DB->get_in_or_equal(
        \local_catquizlab\local\experiment_stop::LEGACY_TEXTS,
        SQL_PARAMS_NAMED,
        'stoptext'
    );
    [$pipesql, $pipeparams] = $DB->get_in_or_equal(
        \local_catquizlab\local\purger::LEGACY_PIPELINE_TEXTS,
        SQL_PARAMS_NAMED,
        'pipetext'
    );
    $ids = $DB->get_fieldset_sql(
        "SELECT a.id
           FROM {local_catquizlab_attempt} a
           JOIN {local_catquizlab_run} r ON r.id = a.runid
          WHERE a.status = :failed
                AND (({$error} {$stopsql} AND r.status = :runcancelled) OR {$error} {$pipesql})",
        $stopparams + $pipeparams + [
            'failed' => \local_catquizlab\local\attempt_scheduler::STATUS_FAILED,
            'runcancelled' => \local_catquizlab\local\registry::STATUS_CANCELLED,
        ]
    );
    foreach (array_chunk($ids, 1000) as $chunk) {
        [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'sitting');
        $DB->set_field_select(
            'local_catquizlab_attempt',
            'status',
            \local_catquizlab\local\attempt_scheduler::STATUS_CANCELLED,
            "id {$insql}",
            $params
        );
    }

    return count($ids);
}

/**
 * Write the size of every stored trace that has none yet (#147), a thousand sittings per statement.
 *
 * @return void
 */
function local_catquizlab_upgrade_measure_traces(): void {
    global $DB;

    $total = $DB->count_records_select('local_catquizlab_attempt', 'tracejson IS NOT NULL AND tracebytes IS NULL');
    if ($total === 0) {
        return;
    }
    $progress = new progress_bar('local_catquizlab_tracebytes', 500, true);
    $done = 0;
    $lastid = 0;
    do {
        $ids = array_keys($DB->get_records_select(
            'local_catquizlab_attempt',
            'id > :lastid AND tracejson IS NOT NULL AND tracebytes IS NULL',
            ['lastid' => $lastid],
            'id ASC',
            'id',
            0,
            1000
        ));
        if ($ids === []) {
            break;
        }
        upgrade_set_timeout();
        [$in, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $DB->execute(
            'UPDATE {local_catquizlab_attempt} SET tracebytes = ' . $DB->sql_length('tracejson') . ' WHERE id ' . $in,
            $params
        );
        $lastid = (int) end($ids);
        $done += count($ids);
        $progress->update(min($done, $total), $total, get_string('upgrade:tracebytes', 'local_catquizlab', (object) [
            'done' => min($done, $total), 'total' => $total,
        ]));
    } while (count($ids) === 1000);
}

/**
 * Create the local_catquizlab_scalemap table from the install definition.
 *
 * @param database_manager $dbman The database manager.
 * @return void
 */
function local_catquizlab_upgrade_add_scalemap_table(database_manager $dbman): void {
    $table = new xmldb_table('local_catquizlab_scalemap');
    if (!$dbman->table_exists($table)) {
        $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', 'local_catquizlab_scalemap');
    }
}

/**
 * Add the courseid and testcmid columns (and the course foreign key) to the run table.
 *
 * @param database_manager $dbman The database manager.
 * @return void
 */
function local_catquizlab_upgrade_add_run_course_columns(database_manager $dbman): void {
    $table = new xmldb_table('local_catquizlab_run');

    $courseid = new xmldb_field('courseid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'manifestjson');
    if (!$dbman->field_exists($table, $courseid)) {
        $dbman->add_field($table, $courseid);
    }

    $testcmid = new xmldb_field('testcmid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'courseid');
    if (!$dbman->field_exists($table, $testcmid)) {
        $dbman->add_field($table, $testcmid);
    }

    $key = new xmldb_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
    $dbman->add_key($table, $key);
}

/**
 * Add the retry-count and next-run-time columns to the attempt table.
 *
 * @param database_manager $dbman The database manager.
 * @return void
 */
function local_catquizlab_upgrade_add_attempt_retry_columns(database_manager $dbman): void {
    $table = new xmldb_table('local_catquizlab_attempt');

    $tries = new xmldb_field('tries', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0', 'runtimems');
    if (!$dbman->field_exists($table, $tries)) {
        $dbman->add_field($table, $tries);
    }

    $nextruntime = new xmldb_field('nextruntime', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'tries');
    if (!$dbman->field_exists($table, $nextruntime)) {
        $dbman->add_field($table, $nextruntime);
    }
}

/**
 * Add the per-item ground-truth table.
 *
 * @param database_manager $dbman The database manager.
 * @return void
 */
function local_catquizlab_upgrade_add_item_table(database_manager $dbman): void {
    global $CFG;

    $table = new xmldb_table('local_catquizlab_item');
    if ($dbman->table_exists($table)) {
        return;
    }
    // Read the definition from the plugin's own install.xml, so an upgraded
    // install and a fresh one cannot drift apart.
    $dbman->install_one_table_from_xmldb_file(
        $CFG->dirroot . '/local/catquizlab/db/install.xml',
        'local_catquizlab_item'
    );
}

/**
 * Add the run binding and seed columns that make the pool table part of the run lifecycle.
 *
 * @param database_manager $dbman The database manager.
 * @return void
 */
function local_catquizlab_upgrade_add_pool_lifecycle_columns(database_manager $dbman): void {
    $table = new xmldb_table('local_catquizlab_pool');

    $fields = [
        new xmldb_field('runid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'experimentid'),
        new xmldb_field('poolseed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'runid'),
        new xmldb_field('mutationseed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'poolseed'),
        new xmldb_field('itemcount', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'mutationseed'),
    ];
    foreach ($fields as $field) {
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
    }
}

/**
 * Add the digital-twin and severity columns to the person table.
 *
 * @param database_manager $dbman The database manager.
 * @return void
 */
function local_catquizlab_upgrade_add_person_twin_columns(database_manager $dbman): void {
    $table = new xmldb_table('local_catquizlab_person');

    $fields = [
        // Nullable rather than NOT NULL with an empty default: Moodle rejects
        // an empty-string default on a CHAR column, and a NOT NULL column
        // without one cannot be added to a table that already has rows.
        // Null is also the honest value for persons generated before the
        // paired design existed — they have no twin.
        new xmldb_field('twinid', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'runid'),
        new xmldb_field('twinindex', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'twinid'),
        new xmldb_field('severity', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null, 'none', 'twinindex'),
    ];
    foreach ($fields as $field) {
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
    }
}

/**
 * Add the master-seed column to the run table.
 *
 * @param database_manager $dbman The database manager.
 * @return void
 */
function local_catquizlab_upgrade_add_run_masterseed(database_manager $dbman): void {
    $table = new xmldb_table('local_catquizlab_run');

    $field = new xmldb_field('masterseed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'cellkey');
    if (!$dbman->field_exists($table, $field)) {
        $dbman->add_field($table, $field);
    }
}

/**
 * Add the reusable-preset table.
 *
 * @param database_manager $dbman The database manager.
 * @return void
 */
function local_catquizlab_upgrade_add_preset_table(database_manager $dbman): void {
    global $CFG;

    $table = new xmldb_table('local_catquizlab_preset');
    if ($dbman->table_exists($table)) {
        return;
    }
    $dbman->install_one_table_from_xmldb_file(
        $CFG->dirroot . '/local/catquizlab/db/install.xml',
        'local_catquizlab_preset'
    );
}

/**
 * Add the shared-course container columns to the experiment table.
 *
 * Nullable, because an experiment that has never been provisioned belongs to no
 * course, and because a NOT NULL column cannot be added to a populated table.
 * Existing runs keep their own courseid; the upgrade moves nothing.
 *
 * @param database_manager $dbman The database manager.
 * @return void
 */
function local_catquizlab_upgrade_add_experiment_container(database_manager $dbman): void {
    $table = new xmldb_table('local_catquizlab_experiment');

    $fields = [
        new xmldb_field('courseid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'tier'),
        new xmldb_field('sectionid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'courseid'),
    ];
    foreach ($fields as $field) {
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
    }
}

/**
 * Suspend the accounts of simulated people nobody plays with, and end their sessions.
 *
 * @return void
 */
function local_catquizlab_upgrade_close_simulated_accounts(): void {
    global $DB;

    $address = $DB->sql_like('email', ':address');
    $idle = "deleted = 0 AND $address AND NOT EXISTS (
                 SELECT 1
                   FROM {local_catquizlab_person} p
                   JOIN {local_catquizlab_attempt} a ON a.personid = p.id AND a.status = 10
                  WHERE p.moodleuserid = {user}.id)";
    $DB->execute("UPDATE {user} SET suspended = 1, password = :none WHERE $idle", [
        'none' => AUTH_PASSWORD_NOT_CACHED,
        'address' => '%@catlab.invalid',
    ]);
    // Moodle's own session table names who is signed in; another session store ends them with the suspended account's
    // next sign-in and its own lifetime.
    $signedin = $DB->get_fieldset_sql(
        "SELECT DISTINCT s.userid
           FROM {sessions} s
           JOIN {user} u ON u.id = s.userid
          WHERE u.suspended = 1 AND " . $DB->sql_like('u.email', ':address'),
        ['address' => '%@catlab.invalid']
    );
    foreach ($signedin as $userid) {
        \core\session\manager::destroy_user_sessions((int) $userid);
    }
}

/**
 * Add what identifies a transferred run, and what the hub computed for it (#203).
 *
 * Entries from before have no identity and get none: nothing is guessed for them.
 *
 * @param database_manager $dbman The database manager.
 * @return void
 */
function local_catquizlab_upgrade_add_transfer_identity(database_manager $dbman): void {
    $table = new xmldb_table('local_catquizlab_transfer');
    $fields = [
        new xmldb_field('sourcekey', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'status'),
        new xmldb_field('runref', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'sourcekey'),
        new xmldb_field('sourceuserid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'runref'),
        new xmldb_field('bytes', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'sourceuserid'),
        new xmldb_field('resultjson', XMLDB_TYPE_TEXT, null, null, null, null, null, 'bytes'),
        new xmldb_field('error', XMLDB_TYPE_TEXT, null, null, null, null, null, 'resultjson'),
    ];
    foreach ($fields as $field) {
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
    }
    $index = new xmldb_index('direction-sourcekey-runref', XMLDB_INDEX_UNIQUE, ['direction', 'sourcekey', 'runref']);
    if (!$dbman->index_exists($table, $index)) {
        $dbman->add_index($table, $index);
    }
}

/**
 * A site installed with one of the builds from 0.5 on lacks what the upgrade gave the others: defaults and two indexes.
 *
 * Nothing is done where they are there already, which is every site that was upgraded.
 *
 * @param database_manager $dbman The database manager.
 * @return void
 */
function local_catquizlab_upgrade_align_tables(database_manager $dbman): void {
    global $DB;

    $defaults = [
        ['local_catquizlab_runlog', 'runid', XMLDB_TYPE_INTEGER, '10', '0', ['runattempt' => ['runid', 'attemptno'],
            'runid-id' => ['runid', 'id']]],
        ['local_catquizlab_runlog', 'timecreated', XMLDB_TYPE_INTEGER, '10', '0', []],
        ['local_catquizlab_debug', 'timecreated', XMLDB_TYPE_INTEGER, '10', '0', ['timecreated' => ['timecreated']]],
        ['local_catquizlab_execqueue', 'experimentid', XMLDB_TYPE_INTEGER, '10', '0', ['experimentid' => ['experimentid']]],
        ['local_catquizlab_execqueue', 'state', XMLDB_TYPE_CHAR, '20', 'waiting', ['statepos' => ['state', 'position']]],
        ['local_catquizlab_execqueue', 'timecreated', XMLDB_TYPE_INTEGER, '10', '0', []],
        ['local_catquizlab_scalemap', 'nodekey', XMLDB_TYPE_CHAR, '40', 'root',
            ['runnodekey' => ['runid', 'generation', 'nodekey']]],
    ];
    foreach ($defaults as [$tablename, $name, $type, $length, $default, $indexes]) {
        $column = $DB->get_columns($tablename, false)[$name];
        if ($column->has_default && (string) $column->default_value === $default) {
            continue;
        }
        $table = new xmldb_table($tablename);
        // A column with an index over it cannot be changed: the index goes and comes back.
        $over = [];
        foreach ($indexes as $indexname => $fields) {
            $unique = $indexname === 'runnodekey' ? XMLDB_INDEX_UNIQUE : XMLDB_INDEX_NOTUNIQUE;
            $over[] = new xmldb_index($indexname, $unique, $fields);
        }
        foreach ($over as $index) {
            if ($dbman->index_exists($table, $index)) {
                $dbman->drop_index($table, $index);
            }
        }
        $dbman->change_field_default($table, new xmldb_field($name, $type, $length, null, XMLDB_NOTNULL, null, $default));
        foreach ($over as $index) {
            $dbman->add_index($table, $index);
        }
    }
    $debug = new xmldb_table('local_catquizlab_debug');
    foreach (['workerid', 'attemptid'] as $name) {
        $index = new xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, [$name]);
        if (!$dbman->index_exists($debug, $index)) {
            $dbman->add_index($debug, $index);
        }
    }
}

/**
 * Give the worker's service account a new key, where the plugin keeps one.
 *
 * Only the key the plugin itself stored for its own service is replaced, in place; every other token of the site stays.
 *
 * @return void
 */
function local_catquizlab_upgrade_renew_worker_token(): void {
    global $DB;

    $stored = (string) get_config('local_catquizlab', 'worker_token');
    $service = $DB->get_field('external_services', 'id', ['shortname' => 'local_catquizlab_worker']);
    if ($stored === '' || !$service) {
        return;
    }
    $id = $DB->get_field('external_tokens', 'id', ['token' => $stored, 'externalserviceid' => $service]);
    if ($id) {
        $new = bin2hex(random_bytes(16));
        $transaction = $DB->start_delegated_transaction();
        $DB->update_record('external_tokens', (object) ['id' => $id, 'token' => $new, 'privatetoken' => random_string(64)]);
        set_config('worker_token', $new, 'local_catquizlab');
        $transaction->allow_commit();
    }
}

/**
 * Create tables as db/install.xml describes them, where they are not there.
 *
 * @param database_manager $dbman The database manager.
 * @param string[] $names The tables.
 * @return void
 */
function local_catquizlab_upgrade_add_tables(database_manager $dbman, array $names): void {
    foreach ($names as $name) {
        if (!$dbman->table_exists(new xmldb_table($name))) {
            $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', $name);
        }
    }
}
