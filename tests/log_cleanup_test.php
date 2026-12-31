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

namespace local_catquizlab;

use local_catquizlab\local\experiment_container;
use local_catquizlab\local\live_overview;
use local_catquizlab\local\log_cleanup;
use local_catquizlab\local\mass_chain;
use local_catquizlab\local\simulated_account;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/mass_packets.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\log_cleanup::class)]
/**
 * Log entries of the simulation deleted up to a moment: those, all of them, and nothing else.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\log_cleanup
 */
final class log_cleanup_test extends \advanced_testcase {
    use mass_packets;

    /** @var int The moment. */
    protected const BEFORE = 1700000000;

    /** @var array<string, int[]> Ids of the entries to go, by kind. */
    protected array $go = [];

    /** @var array<string, int[]> Ids of the entries to stay, by table. */
    protected array $stay = [];

    /**
     * A site's logs with entries of simulated and real people, older and newer than the moment.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        // A packet has a transaction of its own.
        $this->preventResetByRollback();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = (int) $generator->create_course()->id;
        $elsewhere = (int) $generator->create_course()->id;
        set_config(experiment_container::SETTING_COURSE, $course, 'local_catquizlab');
        $sim = (int) $generator->create_user(['email' => 'p1@' . simulated_account::DOMAIN])->id;
        $gone = $generator->create_user(['email' => 'p2@' . simulated_account::DOMAIN, 'username' => 'catlab_r1_p2']);
        delete_user($gone);
        $gone = (int) $gone->id;
        // Not simulated, whatever it looks like.
        $real = (int) $generator->create_user(['email' => 'person@catlab.invalid.example.org'])->id;
        foreach (['logstore_standard_log', 'grade_grades_history', 'task_log', 'local_catquizlab_debug'] as $table) {
            $DB->delete_records($table);
        }

        $log = static fn(array $of): array => $of + ['eventname' => '\mod_x\event\y', 'component' => 'mod_x', 'action' => 'viewed',
            'target' => 'x', 'crud' => 'r', 'edulevel' => 0, 'contextid' => 1, 'contextlevel' => 10, 'contextinstanceid' => 0,
            'userid' => 0, 'courseid' => 0, 'origin' => 'web', 'other' => 'null'];
        $called = ['eventname' => '\core\event\webservice_function_called', 'component' => 'core', 'origin' => 'ws'];
        $of = [
            'people' => [$log(['userid' => $sim]), $log(['userid' => $gone]), $log(['userid' => 2, 'relateduserid' => $sim,
                'origin' => 'cli'])],
            'workers' => [$log($called + ['userid' => 2, 'other' => '{"function":"local_catquizlab_job_claim"}'])],
            'setup' => [$log(['userid' => 2, 'courseid' => $course, 'origin' => 'cli']), $log(['userid' => 2, 'origin' => 'cli',
                'component' => 'local_catquiz', 'action' => 'added', 'target' => 'testiteminscale'])],
            // Those that stay, whatever is chosen.
            '' => [$log(['userid' => $real]), $log(['userid' => 2, 'relateduserid' => $sim]), $log(['userid' => 2,
                'courseid' => $course]), $log(['userid' => 2, 'courseid' => $elsewhere, 'origin' => 'cli']),
                $log($called + ['userid' => 2, 'other' => '{"function":"core_course_get_courses"}']),
                $log($called + ['userid' => 2, 'other' => '{"function":"localXcatquizlabXother"}'])],
        ];
        foreach ($of as $kind => $rows) {
            foreach ($rows as $row) {
                $id = (int) $DB->insert_record('logstore_standard_log', $row + ['timecreated' => self::BEFORE - 1]);
                if ($kind !== '') {
                    $this->go[$kind][] = $id;
                    $id = (int) $DB->insert_record('logstore_standard_log', $row + ['timecreated' => self::BEFORE]);
                }
                $this->stay['logstore_standard_log'][] = $id;
            }
        }
        $grade = static fn(int $userid, int $time): int => (int) $DB->insert_record('grade_grades_history', ['action' => 1,
            'oldid' => 1, 'itemid' => 1, 'userid' => $userid, 'timemodified' => $time]);
        $this->go['grades'] = [$grade($sim, self::BEFORE - 1), $grade($gone, 1)];
        $this->stay['grade_grades_history'] = [$grade($sim, self::BEFORE), $grade($real, 1)];
        $task = static fn(string $component, float $time): int => (int) $DB->insert_record('task_log', ['type' => 1,
            'component' => $component, 'classname' => 'x', 'userid' => 0, 'timestart' => $time, 'timeend' => $time, 'dbreads' => 0,
            'dbwrites' => 0, 'result' => 0, 'output' => 'x']);
        $this->go['tasks'] = [$task('local_catquizlab', self::BEFORE - 0.5)];
        $this->stay['task_log'] = [$task('local_catquizlab', self::BEFORE + 0.5), $task('moodle', 1)];
        $debug = static fn(int $time): int => (int) $DB->insert_record('local_catquizlab_debug', ['channel' => 'ui',
            'action' => 'x', 'params' => '{}', 'outcome' => 'ok', 'timecreated' => $time]);
        $this->go['debug'] = [$debug(1)];
        $this->stay['local_catquizlab_debug'] = [$debug(self::BEFORE)];
    }

    /**
     * Other sizes no longer.
     *
     * @return void
     */
    protected function tearDown(): void {
        mass_chain::$limit = null;
        log_cleanup::$window = null;
        parent::tearDown();
    }

    /**
     * What there is, by table.
     *
     * @return array<string, int[]>
     */
    protected function left(): array {
        global $DB;

        return array_map(static fn(string $table): array => array_map('intval', $DB->get_fieldset_select(
            $table,
            'id',
            '1 = 1 ORDER BY id'
        )), array_combine(array_keys($this->stay), array_keys($this->stay)));
    }

    /**
     * Counted, then deleted: exactly the entries of the simulation older than the moment. Counting deletes nothing.
     *
     * @return void
     */
    public function test_what_goes_and_what_stays(): void {
        $before = $this->left();
        $counts = log_cleanup::count(self::BEFORE, log_cleanup::KINDS);
        $this->assertSame(array_map('count', array_merge(array_flip(log_cleanup::KINDS), $this->go)), $counts);
        $this->assertSame($before, $this->left());

        $chain = log_cleanup::begin(self::BEFORE, log_cleanup::KINDS);
        $this->assertSame([array_sum($counts), 'entries'], [(int) $chain->total, $chain->unit]);
        $this->assertSame($before, $this->left(), 'the background does it');
        $this->do_packets();
        $this->assertSame($this->stay, $this->left());
        $row = array_values(log_cleanup::earlier())[0];
        $this->assertSame([mass_chain::DONE, array_sum($counts), $counts], [$row->state, (int) $row->done,
            array_merge(array_flip(log_cleanup::KINDS), $row->carry['deleted'])]);
        $this->assertNull(log_cleanup::begin(self::BEFORE, log_cleanup::KINDS), 'nothing left');
    }

    /**
     * Only the kinds chosen.
     *
     * @return void
     */
    public function test_one_kind_leaves_the_others(): void {
        global $DB;

        foreach (log_cleanup::KINDS as $kind) {
            $before = array_sum(array_map('count', $this->left()));
            log_cleanup::begin(self::BEFORE, [$kind]);
            $this->do_packets();
            $this->assertSame($before - count($this->go[$kind]), array_sum(array_map('count', $this->left())), $kind);
        }
        $this->assertSame($this->stay, $this->left());
        $this->assertSame(count(log_cleanup::KINDS), $DB->count_records('local_catquizlab_chain', ['state' => mass_chain::DONE]));
    }

    /**
     * Small windows, many packets, one that fails in the middle, a wide gap between the ids: the same end.
     *
     * @return void
     */
    public function test_packets_and_a_failure(): void {
        global $DB;

        $sim = $DB->get_field('logstore_standard_log', 'userid', ['id' => $this->go['people'][0]]);
        $row = $DB->get_record('logstore_standard_log', ['id' => $this->go['people'][0]]);
        for ($i = 0; $i < 25; $i++) {
            unset($row->id);
            $row->userid = $sim;
            $this->go['people'][] = (int) $DB->insert_record('logstore_standard_log', $row);
        }
        $row->id = max($this->go['people']) + 5000000;
        $DB->insert_record_raw('logstore_standard_log', $row, false, false, true);
        log_cleanup::$window = 7;
        mass_chain::$limit = 3;
        $chain = log_cleanup::begin(self::BEFORE, log_cleanup::KINDS);
        $failed = 0;
        mass_chain::$step = static function (string $name, \stdClass $of) use (&$failed): void {
            if ($name === 'worked' && (int) $of->packet === 3 && $failed++ === 0) {
                throw new \moodle_exception('error');
            }
        };
        try {
            $this->assertSame('more', mass_chain::work((int) $chain->id, 0));
            $this->assertSame('more', mass_chain::work((int) $chain->id, 1));
            $this->assertSame('more', mass_chain::work((int) $chain->id, 2));
            $had = $this->left();
            $this->assertSame('failed', mass_chain::work((int) $chain->id, 3));
            $this->assertSame($had, $this->left(), 'undone with its cursor');
        } finally {
            mass_chain::$step = null;
        }
        // Said at the top of every page of the progress while it goes on, in both languages (#220).
        $this->setAdminUser();
        $sm = get_string_manager();
        foreach (['en', 'de'] as $lang) {
            foreach (['live:phase_' . log_cleanup::PHASE, 'live:unit_entries'] as $key) {
                $this->assertArrayHasKey($key, $sm->load_component_strings('local_catquizlab', $lang, true, true), $lang);
            }
        }
        $said = array_values(array_filter(
            live_overview::build(0, null)['rows'],
            static fn(array $row): bool => $row['key'] === 'chain' . $chain->id
        ));
        $this->assertCount(1, $said);
        $this->assertSame('Deleting log entries', $said[0]['phase']);
        $this->assertStringContainsString('log entries', json_encode($said[0]));

        $DB->set_field('task_adhoc', 'nextruntime', 1);
        $this->do_packets();
        $this->assertSame($this->stay, $this->left());
        $row = array_values(log_cleanup::earlier())[0];
        $this->assertSame([mass_chain::DONE, (int) $chain->total], [$row->state, (int) $row->done]);
        $this->assertGreaterThan(5, (int) $row->packet);
    }

    /**
     * No moment to come, no unknown kind; without an experiment course no entry of any course.
     *
     * @return void
     */
    public function test_what_is_refused(): void {
        $before = $this->left();
        $this->assertNull(log_cleanup::begin(time() + 60, log_cleanup::KINDS));
        $this->assertNull(log_cleanup::begin(0, log_cleanup::KINDS));
        $this->assertNull(log_cleanup::begin(self::BEFORE, ['everything']));
        set_config(experiment_container::SETTING_COURSE, 0, 'local_catquizlab');
        $this->assertSame(1, log_cleanup::count(self::BEFORE, ['setup'])['setup'], 'the item in a scale only');
        $this->do_packets();
        $this->assertSame($before, $this->left());
    }

    /**
     * The tables' sizes come from the database, each with the statement of its own server.
     *
     * @return void
     */
    public function test_the_space_and_its_statement(): void {
        global $CFG, $DB;

        $usage = log_cleanup::usage();
        $this->assertSame(array_keys($this->stay), array_keys($usage));
        $command = $DB->get_dbfamily() === 'postgres' ? 'VACUUM (FULL, ANALYZE) ' : 'OPTIMIZE TABLE ';
        foreach ($usage as $table => $use) {
            $this->assertGreaterThan(0, $use['bytes'], $table);
            $this->assertSame($command . $CFG->prefix . $table . ';', $use['statement']);
        }
    }
}
