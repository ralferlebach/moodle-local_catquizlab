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

namespace local_catquizlab\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\deletion_log;
use local_catquizlab\local\registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\privacy\provider::class)]
/**
 * Who works with the suite and who is simulated, before a data request (#206).
 *
 * Two operators with an entry in every table that names one, simulated people beside them, a finished and a running run:
 * what a request finds, hands out and forgets, and what it must leave exactly as it was.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\privacy\provider
 */
final class provider_test extends \core_privacy\tests\provider_testcase {
    /** @var string[] Columns that name an account, in every table of the plugin. */
    protected const NAMES = ['userid', 'usermodified', 'usercreated', 'userrevoked', 'moodleuserid', 'sourceuserid'];

    /** @var string[] The tables an operator's export has one entry of each in. */
    protected const TABLES = ['experiment', 'run', 'preset', 'exportlog', 'runlog', 'debug', 'execqueue', 'provenance', 'retired',
        'globalop', 'importlog', 'classicref', 'transfer', 'attemptlog', 'remeasure', 'chain'];

    /** @var \stdClass[] The two operators. */
    protected array $operators = [];

    /** @var \stdClass[] The runs: finished and running. */
    protected array $runs = [];

    /** @var int[] Accounts of simulated people. */
    protected array $simulated = [];

    /**
     * An installation somebody worked with.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        foreach (['finished' => registry::STATUS_FINISHED, 'running' => registry::STATUS_RUNNING] as $name => $status) {
            $run = $generator->create_run(['status' => $status]);
            $done = $name === 'finished';
            foreach ([1, 2] as $i) {
                $personid = (int) $DB->insert_record('local_catquizlab_person', (object) ['runid' => $run->id,
                    'stratum' => 'conforming', 'severity' => 'none', 'abilityglobal' => 0.5 * $i, 'moodleuserid' => null,
                    'profilejson' => '{"global":0.5}', 'timecreated' => 1, 'timemodified' => 1]);
                $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id, 'personid' => $personid,
                    'status' => $done ? attempt_scheduler::STATUS_COLLECTED : attempt_scheduler::STATUS_QUEUED,
                    'tracejson' => $done ? '{"scaleabilities":{"1":0.4}}' : null, 'nextruntime' => 0, 'tries' => 0,
                    'timecreated' => 1, 'timemodified' => 1]);
            }
            \local_catquizlab\local\user_provisioner::provision((int) $run->id);
            $this->runs[$name] = $run;
        }
        $this->simulated = array_map('intval', $DB->get_fieldset_select('local_catquizlab_person', 'moodleuserid', '1 = 1'));
        foreach (['Ada', 'Ben'] as $name) {
            $user = $this->getDataGenerator()->create_user(['firstname' => $name]);
            $this->act_as((int) $user->id, $name);
            $this->operators[] = $user;
        }
        \local_catquizlab\local\run_revision::start_missing();
    }

    /**
     * One entry of an operator in every place that names one.
     *
     * @param int $userid The operator.
     * @param string $name Told apart in the notes.
     * @return void
     */
    protected function act_as(int $userid, string $name): void {
        global $DB;

        $runid = (int) $this->runs['finished']->id;
        $experimentid = (int) $this->runs['finished']->experimentid;
        $attemptid = (int) $DB->get_field_sql('SELECT MIN(id) FROM {local_catquizlab_attempt}');
        $note = "note of $name";
        $both = ['timecreated' => 100, 'timemodified' => 100];
        $rows = [
            'experiment' => ['name' => "Study of $name", 'usermodified' => $userid] + $both,
            'run' => ['experimentid' => $experimentid, 'status' => registry::STATUS_CANCELLED, 'usermodified' => $userid] + $both,
            'preset' => ['kind' => 'pool', 'name' => "Pool of $name", 'payloadjson' => '{}', 'fingerprint' => sha1($name),
                'usermodified' => $userid] + $both,
            'exportlog' => ['runid' => $runid, 'experimentid' => $experimentid, 'format' => 'csv', 'dataset' => 'attempt',
                'usermodified' => $userid],
            'runlog' => ['runid' => $runid, 'attemptno' => 1, 'event' => 'worker_reaped', 'userid' => $userid,
                'detail' => json_encode(['why' => 'operator', 'user' => $userid, 'note' => $note, 'slot' => 4])],
            'debug' => ['channel' => 'ui', 'action' => 'start', 'params' => '{}', 'outcome' => 'ok', 'userid' => $userid],
            'execqueue' => ['experimentid' => $experimentid, 'state' => 'done', 'userid' => $userid],
            'provenance' => ['attemptid' => $attemptid, 'decision' => 'keep', 'note' => $note, 'userid' => $userid],
            'retired' => ['attemptid' => $attemptid, 'reason' => 'replaced', 'note' => $note, 'userid' => $userid],
            'remeasure' => ['attemptid' => $attemptid + $userid, 'runid' => $runid, 'experimentid' => $experimentid,
                'generation' => 1, 'batch' => str_pad((string) $userid, 20, 'x'), 'kind' => 'technical',
                'reasoncode' => 'host_timeout', 'state' => 'requeued', 'oldstatus' => 20, 'note' => $note,
                'userid' => $userid],
            'chain' => ['object' => 'run:' . $userid, 'phase' => 'requeue', 'state' => 'done', 'userid' => $userid],
            'globalop' => ['kind' => 'pause', 'state' => 'done', 'reason' => $note, 'userid' => $userid],
            'importlog' => ['token' => 't' . $userid, 'entryhash' => sha1($name), 'path' => "$name.json",
                'experimentid' => $experimentid, 'userid' => $userid],
            'classicref' => ['targetexperimentid' => $experimentid, 'sourceexperimentid' => $userid, 'usercreated' => $userid,
                'userrevoked' => $userid, 'note' => $note, 'revokereason' => $note, 'timerevoked' => 100],
            'transfer' => ['direction' => 'receive', 'remotehost' => 'x', 'payloadhash' => 'x', 'runref' => sha1($name),
                'sourceuserid' => $userid],
            'attemptlog' => ['attemptid' => $attemptid, 'runid' => $runid, 'tryno' => 1 + count($this->operators),
                'outcome' => 'recovered', 'detail' => 'Read from the host.', 'diagnosis' => json_encode(['code' => 7,
                    'reconciliation' => ['source' => 'host', 'note' => $note, 'userid' => $userid]])],
        ];
        $this->assertSame([], array_diff(self::TABLES, array_keys($rows)));
        foreach ($rows as $table => $row) {
            foreach ($DB->get_columns('local_catquizlab_' . $table) as $column) {
                $given = array_key_exists($column->name, $row) || $column->name === 'id';
                if (!$given && $column->name === 'timecreated') {
                    $row['timecreated'] = 100;
                } else if (!$given && $column->not_null && !$column->has_default) {
                    // Whatever else a row of today's schema needs; the number tells two rows of a unique key apart.
                    $number = in_array($column->meta_type, ['I', 'N', 'R'], true);
                    $row[$column->name] = $number ? $userid : 'x' . $userid;
                }
            }
            $DB->insert_record('local_catquizlab_' . $table, (object) $row);
        }
        deletion_log::event(900 + $userid, 'queued', ['userid' => $userid, 'deep' => true]);
        get_file_storage()->create_file_from_string(['contextid' => \context_system::instance()->id,
            'component' => 'local_catquizlab', 'filearea' => 'export', 'itemid' => 0, 'filepath' => '/',
            'filename' => "$name.csv", 'userid' => $userid], 'x');
    }

    /**
     * Every row of the plugin's tables, by table and id.
     *
     * @return array<string, \stdClass[]>
     */
    protected function everything(): array {
        global $DB;

        $out = [];
        foreach ($DB->get_tables(false) as $table) {
            if (str_starts_with($table, 'local_catquizlab_')) {
                $out[$table] = $DB->get_records($table, null, 'id');
            }
        }

        return $out;
    }

    /**
     * The strings of a language file as it is in the plugin.
     *
     * @param string $lang The language.
     * @return string[]
     */
    protected static function strings(string $lang): array {
        $string = [];
        include(__DIR__ . "/../../lang/$lang/local_catquizlab.php");

        return $string;
    }

    /**
     * Every column of the schema that names an account is declared, in both languages: a new one cannot be forgotten.
     *
     * @return void
     */
    public function test_the_metadata_names_every_column_that_names_an_account(): void {
        global $DB;

        $declared = [];
        $texts = ['en' => self::strings('en'), 'de' => self::strings('de')];
        foreach (provider::get_metadata(new collection('local_catquizlab'))->get_collection() as $item) {
            $fields = $item->get_privacy_fields() ?? [];
            $declared[$item->get_name()] = array_keys($fields);
            foreach (array_merge([$item->get_summary()], array_values($fields)) as $name) {
                $this->assertArrayHasKey($name, $texts['en']);
                $this->assertArrayHasKey($name, $texts['de']);
            }
        }
        foreach ($DB->get_tables(false) as $table) {
            if (str_starts_with($table, 'local_catquizlab_')) {
                foreach (array_intersect(self::NAMES, array_keys($DB->get_columns($table))) as $column) {
                    $this->assertContains($column, $declared[$table] ?? [], "$table.$column is not declared");
                }
            }
        }
        $this->assertArrayHasKey('hub', $declared);
        $this->assertArrayHasKey('core_files', $declared);
    }

    /**
     * A request finds the operators, each by any single entry, and no simulated person.
     *
     * @return void
     */
    public function test_discovery(): void {
        global $DB;

        [$ada, $ben] = $this->operators;
        $userlist = new userlist(\context_system::instance(), 'local_catquizlab');
        provider::get_users_in_context($userlist);
        $found = array_map('intval', $userlist->get_userids());
        $this->assertContains((int) $ada->id, $found);
        $this->assertContains((int) $ben->id, $found);
        $this->assertSame([], array_values(array_intersect($this->simulated, $found)));
        $this->assertCount(0, provider::get_contexts_for_userid($this->simulated[0]));

        $alone = $this->getDataGenerator()->create_user();
        $this->assertCount(0, provider::get_contexts_for_userid((int) $alone->id));
        $checked = 0;
        foreach ($this->everything() as $table => $rows) {
            foreach (array_intersect(self::NAMES, array_keys($DB->get_columns($table))) as $column) {
                if ($rows === []) {
                    continue;
                }
                $was = reset($rows);
                $DB->set_field($table, $column, $alone->id, ['id' => $was->id]);
                $this->assertCount(1, provider::get_contexts_for_userid((int) $alone->id), "$table.$column");
                $DB->set_field($table, $column, $was->$column, ['id' => $was->id]);
                $checked++;
            }
        }
        // Every table of an operator (the entry in JSON apart), the second column of a reference, a linked person.
        $this->assertGreaterThanOrEqual(count(self::TABLES) - 1 + 2, $checked);
    }

    /**
     * An operator gets what they did, with their own notes and nobody else's.
     *
     * @return void
     */
    public function test_export(): void {
        [$ada] = $this->operators;
        $system = \context_system::instance();
        provider::export_user_data(new approved_contextlist($ada, 'local_catquizlab', [$system->id]));
        $said = '';
        $path = [get_string('pluginname', 'local_catquizlab'), get_string('privacy:path:operations', 'local_catquizlab')];
        foreach (self::TABLES as $table) {
            $data = writer::with_context($system)->get_data(array_merge($path, [$table]));
            $this->assertCount(1, $data->entries ?? [], $table);
            $said .= json_encode($data);
        }
        $this->assertStringContainsString('note of Ada', $said);
        $this->assertStringContainsString('Study of Ada', $said);
        $this->assertStringNotContainsString('Ben', $said);
    }

    /**
     * How a request to delete reaches the provider.
     *
     * @return array<string, array{0: string}>
     */
    public static function ways(): array {
        return ['one user' => ['user'], 'several users' => ['users'], 'the whole context' => ['context']];
    }

    /**
     * The operator is gone from every table, every JSON and every file; the measurement and the other operator are not.
     *
     * @dataProvider ways
     * @param string $way How.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('ways')]
    public function test_deletion(string $way): void {
        global $DB, $CFG;

        [$ada, $ben] = $this->operators;
        $system = \context_system::instance();
        // The generator's experiments are the administrator's: a second operator beside the two.
        $before = $this->everything();
        if ($way === 'user') {
            provider::delete_data_for_user(new approved_contextlist($ada, 'local_catquizlab', [$system->id]));
        } else if ($way === 'users') {
            // A simulated person in the list changes nothing of the measurement.
            provider::delete_data_for_users(new approved_userlist($system, 'local_catquizlab', [$ada->id, $this->simulated[0]]));
        } else {
            provider::delete_data_for_all_users_in_context($system);
        }
        $after = $this->everything();
        $gone = $way === 'context' ? [(int) $ada->id, (int) $ben->id] : [(int) $ada->id];
        $named = array_merge($gone, $way === 'context' ? [(int) get_admin()->id] : []);

        foreach ($after as $table => $rows) {
            $lost = $table === 'local_catquizlab_debug' ? count($gone) : 0;
            $this->assertCount(count($before[$table]) - $lost, $rows, "$table: the record of what happened stays");
            foreach ($rows as $id => $row) {
                $was = $before[$table][$id];
                $theirs = false;
                foreach (array_diff(self::NAMES, ['moodleuserid']) as $column) {
                    $this->assertFalse(isset($row->$column) && in_array((int) $row->$column, $named, true), "$table.$column");
                    $theirs = $theirs || (isset($was->$column) && in_array((int) $was->$column, $named, true));
                }
                $text = implode(' ', array_map('strval', (array) $row));
                $this->assertStringNotContainsString('note of Ada', $text, $table);
                $this->assertDoesNotMatchRegularExpression('/"user(id)?":' . $ada->id . '[,}]/', $text, $table);
                if (!$theirs && $table !== 'local_catquizlab_attemptlog') {
                    $this->assertEquals($was, $row, "$table: not the operator's, exactly as it was");
                }
            }
        }
        // What was confirmed stays known, without who and without the note.
        foreach ($after['local_catquizlab_attemptlog'] as $row) {
            $said = json_decode($row->diagnosis, true);
            $this->assertSame([7, 'host'], [$said['code'], $said['reconciliation']['source']]);
        }
        $log = json_decode((string) file_get_contents(deletion_log::file(900 + (int) $ada->id)), true);
        $this->assertStringNotContainsString((string) $ada->id, json_encode($log['userid'] ?? 0));
        $this->assertSame(2 - count($gone), $DB->count_records_select(
            'files',
            "component = 'local_catquizlab' AND userid > 0 AND filename <> '.'"
        ));
        $this->assertCount(0, provider::get_contexts_for_userid((int) $ada->id));
        $this->assertCount($way === 'context' ? 0 : 1, provider::get_contexts_for_userid((int) $ben->id));
        // A second request finds nothing left to do.
        provider::delete_data_for_user(new approved_contextlist($ada, 'local_catquizlab', [$system->id]));
        $this->assertEquals($after, $this->everything());
    }

    /**
     * A person row that names a real account: its data; forgotten, the row stays for the sittings that refer to it.
     *
     * @return void
     */
    public function test_a_real_account_among_the_simulated(): void {
        global $DB;

        $someone = $this->getDataGenerator()->create_user();
        foreach ($this->runs as $run) {
            $id = $DB->get_field_sql('SELECT MIN(id) FROM {local_catquizlab_person} WHERE runid = ?', [$run->id]);
            $DB->set_field('local_catquizlab_person', 'moodleuserid', $someone->id, ['id' => $id]);
        }
        $finished = (int) $this->runs['finished']->id;
        $DB->insert_record('local_catquizlab_snapshot', (object) ['entrykey' => str_repeat('a', 64), 'runid' => $finished,
            'name' => 'facts', 'revision' => 'r', 'checksum' => 'c', 'payload' => 'x']);
        $system = \context_system::instance();
        $approved = new approved_contextlist($someone, 'local_catquizlab', [$system->id]);
        provider::export_user_data($approved);
        $this->assertCount(2, writer::with_context($system)->get_data([get_string('pluginname', 'local_catquizlab')])->persons);

        $before = $this->everything();
        provider::delete_data_for_user($approved);
        $after = $this->everything();
        $this->assertFalse($DB->record_exists('local_catquizlab_person', ['moodleuserid' => $someone->id]));
        $this->assertCount(count($before['local_catquizlab_person']), $after['local_catquizlab_person']);
        $this->assertSame(0, $DB->count_records_sql('SELECT COUNT(1) FROM {local_catquizlab_attempt} a
            LEFT JOIN {local_catquizlab_person} p ON p.id = a.personid WHERE p.id IS NULL'), 'every sitting has its person');
        $cancelled = 0;
        foreach ($before['local_catquizlab_attempt'] as $id => $was) {
            $now = $after['local_catquizlab_attempt'][$id];
            $theirs = (int) $before['local_catquizlab_person'][$was->personid]->moodleuserid === (int) $someone->id;
            if ($theirs && (int) $was->status === attempt_scheduler::STATUS_QUEUED) {
                $this->assertSame(attempt_scheduler::STATUS_CANCELLED, (int) $now->status, 'not played without its account');
                $cancelled++;
            } else {
                $this->assertEquals($was, $now, 'a collected result keeps its simulated answers');
            }
        }
        $this->assertSame(1, $cancelled);
        $this->assertSame(1, $DB->count_records('local_catquizlab_attemptlog', ['reasoncode' => 'account_unlinked']), 'and said');
        $this->assertSame(0, $DB->count_records('local_catquizlab_snapshot', ['runid' => $finished]), 'derived copies go');
        $this->assertCount(0, provider::get_contexts_for_userid((int) $someone->id));
    }

    /**
     * No other context has anything of the plugin, and asking there changes nothing.
     *
     * @return void
     */
    public function test_other_contexts(): void {
        [$ada] = $this->operators;
        $course = \context_course::instance($this->getDataGenerator()->create_course()->id);
        $before = $this->everything();
        $userlist = new userlist($course, 'local_catquizlab');
        provider::get_users_in_context($userlist);
        $this->assertCount(0, $userlist);
        provider::export_user_data(new approved_contextlist($ada, 'local_catquizlab', [$course->id]));
        $this->assertFalse(writer::with_context($course)->has_any_data());
        provider::delete_data_for_user(new approved_contextlist($ada, 'local_catquizlab', [$course->id]));
        provider::delete_data_for_users(new approved_userlist($course, 'local_catquizlab', [$ada->id]));
        provider::delete_data_for_all_users_in_context($course);
        $this->assertEquals($before, $this->everything());
    }
}
