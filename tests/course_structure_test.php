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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/cross_process.php');
require_once(__DIR__ . '/fixtures/other_processes.php');
require_once(__DIR__ . '/fixtures/cold_cache.php');

use local_catquizlab\local\access_readiness;
use local_catquizlab\local\course_gate;
use local_catquizlab\local\course_structure;
use local_catquizlab\local\experiment_container;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_log;
use local_catquizlab\local\run_orchestrator;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\course_structure::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\course_gate::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\run_orchestrator::class)]
/**
 * The structure of a course while Moodle cannot build it just now (#217): several processes that build it at the same moment,
 * with a cold and a warm cache, and what a change, a setup and the recovery make of it.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2027 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\course_structure
 * @covers     \local_catquizlab\local\course_gate
 * @covers     \local_catquizlab\local\run_orchestrator
 */
final class course_structure_test extends \advanced_testcase {
    use cold_cache;
    use other_processes;

    /** @var int[] The course that is changed, and another one. */
    protected array $courses = [];

    /**
     * Committed fixtures, outside the suite's test transaction.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->leave_transaction();
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
        $this->setAdminUser();
        foreach ([0, 1] as $n) {
            $this->courses[$n] = (int) $this->getDataGenerator()->create_course(['numsections' => 3])->id;
        }
        course_structure::misses();
    }

    /**
     * Nothing stays in the way of the next test.
     *
     * @return void
     */
    protected function tearDown(): void {
        course_gate::$step = null;
        $this->locks_again();
        putenv('CQL_ROUNDS');
        $this->end_processes();
        parent::tearDown();
    }

    /**
     * Five processes want the structure of one course at the same moment, over and over: with the cache warm, and cold with the
     * lock directories gone. Moodle's own look may fail in the cold rounds; the plugin's gets the structure in every round.
     *
     * What was seen goes to the log of the test run: how many looks Moodle refused and how long they had waited. A refusal
     * after no time at all is one for a lock that nobody held.
     *
     * @return void
     */
    public function test_the_structure_is_found_cold_and_warm_by_all_at_once(): void {
        $rounds = (int) (getenv('CQL_COLDROUNDS') ?: 12);
        putenv('CQL_ROUNDS=' . 2 * $rounds);
        $lookers = [];
        for ($n = 0; $n < 5; $n++) {
            $lookers[] = $this->begin('looktogether', $this->courses[0]);
        }
        touch($this->go);
        for ($round = 0; $round < 2 * $rounds; $round++) {
            $this->until(fn(): bool => count(glob($this->go . '.ready' . $round . '.*')) === 5, 'ready for round ' . $round);
            if ($round % 2 === 0) {
                $this->cool();
            } else {
                get_fast_modinfo($this->courses[0]);
            }
            file_put_contents($this->go . '.new', (string) (microtime(true) + 0.03));
            rename($this->go . '.new', $this->go . '.round' . $round);
        }
        $seen = ['cold' => ['looks' => 0, 'refused' => 0, 'waitms' => 0], 'warm' => ['looks' => 0, 'refused' => 0, 'waitms' => 0]];
        foreach ($lookers as $which) {
            $answer = $this->answer($which);
            $this->assertArrayNotHasKey('exception', $answer, json_encode($answer));
            foreach ($answer['rounds'] as $round => [$refused, $waitms, $sections]) {
                $kind = $round % 2 === 0 ? 'cold' : 'warm';
                $seen[$kind]['looks']++;
                $seen[$kind]['refused'] += $refused;
                $seen[$kind]['waitms'] = max($seen[$kind]['waitms'], $waitms);
                $this->assertSame(4, $sections, 'the whole structure in round ' . $round);
            }
        }
        fwrite(STDOUT, "\nCourse structure, 5 processes at once (#217): " . json_encode($seen) . "\n");
        $this->assertSame([5 * $rounds, 5 * $rounds], array_column($seen, 'looks'));
        $this->assertSame(0, $seen['warm']['refused'], 'a structure that is there needs no lock');
    }

    /**
     * The change itself cannot read the structure: it is undone as a whole, and the course is opened as soon as it can be seen
     * again. Another course is changed meanwhile as ever, and its gate does not wait for this one.
     *
     * @return void
     */
    public function test_a_change_without_the_structure_is_undone_and_the_course_opened_later(): void {
        global $DB;

        $before = $DB->count_records('course_sections', ['course' => $this->courses[0]]);
        $change = static function (int $courseid): \Closure {
            return static function () use ($courseid): int {
                global $CFG, $DB;
                require_once($CFG->dirroot . '/course/lib.php');
                $transaction = $DB->start_delegated_transaction();
                $section = course_create_section($courseid);
                \course_modinfo::clear_instance_cache($courseid);
                get_fast_modinfo($courseid);
                $transaction->allow_commit();

                return (int) $section->id;
            };
        };
        $this->no_locks();
        $error = null;
        try {
            $this->quietly(fn() => course_gate::change($this->courses[0], 'addsection', $change($this->courses[0])));
        } catch (\moodle_exception $e) {
            $error = $e;
        }
        $this->assertTrue(course_structure::is_only_locked($error), 'said as what it is: ' . ($error ? $error->getMessage() : ''));
        $this->assertFalse($DB->is_transaction_started());
        $this->assertSame($before, $DB->count_records('course_sections', ['course' => $this->courses[0]]), 'undone');
        $this->assertFalse(course_gate::admits($this->courses[0]), 'nobody is let in on a structure that nobody has seen');
        $this->assertSame(0, $this->quietly(static fn(): int => course_gate::recover()), 'still not to be seen');
        $this->assertTrue(course_gate::admits($this->courses[1]));

        // The gate of the other course was left by its owner as well: it is opened although the first one cannot be.
        $gate = course_gate::of($this->courses[1]);
        $DB->update_record('local_catquizlab_coursegate', (object) ['id' => $gate->id, 'state' => course_gate::CLOSING,
            'owner' => 'gone|1|x', 'timechanged' => 1]);
        $this->assertSame(1, $this->quietly(static fn(): int => course_gate::recover()));
        $this->assertTrue(course_gate::admits($this->courses[1]));

        $this->locks_again();
        $this->assertSame(1, course_gate::recover());
        $this->assertTrue(course_gate::admits($this->courses[0]));
        $made = course_gate::change($this->courses[0], 'addsection', $change($this->courses[0]));
        $this->assertSame($before + 1, $DB->count_records('course_sections', ['course' => $this->courses[0]]), 'made once');
        $this->assertNotNull(get_fast_modinfo($this->courses[0])->get_section_info_by_id($made));
    }

    /**
     * What the setup's stages do when the structure cannot be read: the stage that adds the section, the one that adds the
     * activity.
     *
     * @return array<string, array{string}>
     */
    public static function changes_of_a_setup(): array {
        return ['section' => ['addsection'], 'activity' => ['addactivity']];
    }

    /**
     * A setup that cannot read the structure comes back for it, and then makes what it had not made: nothing twice, no run
     * failed. It said "setup failed, not retried" before.
     *
     * @dataProvider changes_of_a_setup
     * @param string $at The change in which the locks go.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('changes_of_a_setup')]
    public function test_a_setup_without_the_structure_comes_back(string $at): void {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_catquiz_attempts')) {
            $this->markTestSkipped('Needs local_catquiz and mod_adaptivequiz: the run is set up as on a real site.');
        }
        set_config(experiment_container::SETTING_COURSE, $this->courses[0], 'local_catquizlab');
        $definition = experiment_definition::example_baseline();
        $definition['name'] = 'Cold';
        $definition['persons']['count'] = 2;
        $definition['pool']['scales'] = ['categories' => 2, 'subcategories' => 2, 'itemspersubscale' => 4];
        $definition['budgets'] = ['global' => ['minitems' => 4, 'maxitems' => 20],
            'subscale' => ['minitems' => 1, 'maxitems' => 5], 'se' => ['min' => 0.35, 'max' => 1.0]];
        $runid = (int) experiment_service::create_sweep((int) experiment_service::save($definition)['id'])['runs'][0];
        $this->assertTrue(run_lifecycle::start($runid)['started']);

        course_gate::$step = function (string $name, \stdClass $gate) use ($at): void {
            if ($name === 'changing' && $gate->what === $at && $this->aside === []) {
                $this->no_locks();
            }
        };
        $first = $this->quietly(static fn(): array => run_orchestrator::setup($runid));
        course_gate::$step = null;
        $this->assertNotSame([], $this->aside, 'the locks went in the change: ' . json_encode($first));
        $this->assertTrue($first['transient'] ?? false, json_encode($first));
        $this->assertSame(1, $first['retry']);
        $this->assertStringContainsString(course_structure::REASON, $first['reason']);
        $this->assertSame(
            registry::STATUS_SCHEDULED,
            (int) $DB->get_field('local_catquizlab_run', 'status', ['id' => $runid]),
            'the run has not failed'
        );
        $this->assertFalse($DB->is_transaction_started());

        $this->locks_again();
        course_gate::recover();
        $this->assertTrue(course_gate::admits($this->courses[0]));
        $second = run_orchestrator::setup($runid);
        $this->assertTrue($second['ok'], json_encode($second));
        $this->assertSame(1, $DB->count_records_select(
            'course_sections',
            'course = ? AND section > 3',
            [$this->courses[0]]
        ), 'one section');
        $this->assertSame(1, $DB->count_records('course_modules', ['course' => $this->courses[0], 'deletioninprogress' => 0]));
        $this->assertSame([], $DB->get_records('course_modules', ['course' => $this->courses[1]]));
        $this->assertSame(2, $DB->count_records('local_catquizlab_attempt', ['runid' => $runid]));
    }

    /**
     * The view of a simulated person is not called hidden where nobody could look.
     *
     * @return void
     */
    public function test_an_activity_nobody_could_look_at_is_not_called_hidden(): void {
        global $DB;

        if (!\core_component::get_component_directory('mod_adaptivequiz')) {
            $this->markTestSkipped('Needs mod_adaptivequiz, which this job does not install.');
        }
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $category = $this->getDataGenerator()->get_plugin_generator('core_question')
            ->create_question_category(['contextid' => \context_course::instance($this->courses[0])->id]);
        $quiz = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $this->courses[0],
            'questionpool' => [$category->id]]);
        $user = $this->getDataGenerator()->create_and_enrol(get_course($this->courses[0]));
        $DB->set_field('local_catquizlab_run', 'testcmid', $quiz->cmid, ['id' => $run->id]);
        $generator->create_person(['runid' => $run->id, 'moodleuserid' => $user->id]);

        $this->assertTrue(access_readiness::check((int) $run->id)['ok']);
        \course_modinfo::clear_instance_cache();
        $this->no_locks();
        $this->assertSame(access_readiness::STRUCTURE_LOCKED, $this->quietly(
            static fn(): string => access_readiness::check((int) $run->id)['code']
        ));
        $this->locks_again();
        $this->assertTrue(access_readiness::check((int) $run->id)['ok']);
    }
}
