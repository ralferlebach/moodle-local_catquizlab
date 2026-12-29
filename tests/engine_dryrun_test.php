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

use local_catquizlab\external\diagnose_attempt;
use local_catquizlab\local\engine_dryrun;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/engine_world.php');

#[\PHPUnit\Framework\Attributes\CoversClass(engine_dryrun::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(diagnose_attempt::class)]
/**
 * Asking the engine for a question without a sitting: the failure with its place, and nothing left behind (#110).
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\engine_dryrun
 * @covers     \local_catquizlab\external\diagnose_attempt
 */
final class engine_dryrun_test extends \advanced_testcase {
    use \local_catquizlab\tests\engine_world;

    /**
     * A run whose activity the engine cannot select a question for, with one sitting.
     *
     * @return array{0: \stdClass, 1: int, 2: int} The run, the sitting, the activity.
     */
    private function broken(): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!class_exists('\\local_catquiz\\catquiz_handler')) {
            $this->markTestSkipped('Needs local_catquiz.');
        }
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $person = $generator->create_person(['runid' => $run->id]);
        $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
            'personid' => $person->id, 'status' => 10, 'timecreated' => time(), 'timemodified' => time()]);

        return [$run, $attemptid, $this->world_activity((int) $run->id)];
    }

    /**
     * The first question of a run: told why not, with file and line where the engine threw, and nothing kept.
     */
    public function test_the_first_question(): void {
        global $DB, $USER;
        [$run, $attemptid] = $this->broken();
        // Outside a test's own transaction, as in a request: what is rolled back is gone.
        $this->preventResetByRollback();
        $runid = (int) $run->id;
        $this->assertSame('run-not-found', engine_dryrun::first_question($runid + 999)['reason']);
        $DB->set_field('local_catquizlab_person', 'moodleuserid', 0, ['runid' => $runid]);
        $this->assertSame('no-simulated-person', engine_dryrun::first_question($runid)['reason']);
        $userid = $this->world_account($attemptid);
        $DB->set_field('user', 'deleted', 1, ['id' => $userid]);
        $this->assertSame('person-account-missing', engine_dryrun::first_question($runid)['reason']);
        $DB->set_field('user', 'deleted', 0, ['id' => $userid]);

        $before = $DB->count_records('adaptivequiz_attempt');
        $me = (int) $USER->id;
        $verdict = engine_dryrun::first_question($runid);
        $this->assertFalse($verdict['ok']);
        $this->assertSame(0, $verdict['questionid']);
        $this->assertNotSame('', $verdict['reason']);
        if ($verdict['exception'] !== null) {
            $place = $verdict['exception']['file'] . ':' . $verdict['exception']['line'];
            $this->assertStringContainsString($place, $verdict['reason']);
            $this->assertStringStartsNotWith('/', $verdict['exception']['file']);
            $this->assertNotSame([], $verdict['exception']['trace']);
        }
        $this->assertSame($me, (int) $USER->id);
        $this->assertSame($before, $DB->count_records('adaptivequiz_attempt'));
    }

    /**
     * Whatever the engine throws, the transaction is closed again: what the caller writes next is kept.
     */
    public function test_no_transaction_stays_open(): void {
        global $DB;
        [$run, $attemptid, $instance] = $this->broken();
        $this->preventResetByRollback();
        $userid = $this->world_account($attemptid);
        $this->world_engine($attemptid, 0, 'inprogress', 0);
        // No activity behind the course module's instance: the engine meets a missing record, a Moodle exception.
        foreach (['first', 'replay'] as $way) {
            $verdict = $way === 'first' ? engine_dryrun::first_question((int) $run->id) : engine_dryrun::replay($userid, $instance);
            $this->assertFalse($verdict['ok']);
            $this->assertFalse($DB->is_transaction_started());
        }
        // The same for one of Moodle's own exceptions out of the engine.
        $throws = new class extends engine_dryrun {
            /**
             * The verdict for it.
             *
             * @param \Throwable $e What the engine threw.
             * @return array<mixed>
             */
            public static function told(\Throwable $e): array {
                return self::from_throwable($e, '/nowhere');
            }
        };
        $told = $throws::told(new \moodle_exception('invalidrecord', 'error', '', 'adaptivequiz'));
        $this->assertStringEndsWith('moodle_exception', $told['exception']['class']);
        $this->assertStringContainsString(basename(__FILE__), $told['exception']['file']);
    }

    /**
     * What the worker is told of a sitting that failed.
     */
    public function test_what_the_worker_is_told(): void {
        global $DB;
        [$run, $attemptid, $instance] = $this->broken();
        $ask = static fn(int $id): array => \core_external\external_api::clean_returnvalue(
            diagnose_attempt::execute_returns(),
            diagnose_attempt::execute($id)
        );
        $this->assertSame('attempt-not-found', $ask($attemptid + 999)['reason']);
        $DB->set_field('local_catquizlab_person', 'moodleuserid', 0, ['runid' => $run->id]);
        $this->assertSame('attempt-incomplete', $ask($attemptid)['reason']);
        $this->world_account($attemptid);
        $this->assertSame('no-attempt-for-person', $ask($attemptid)['reason']);
        [$engine] = $this->world_engine($attemptid, 0, 'inprogress', 0);
        $told = $ask($attemptid);
        $this->assertFalse($told['ok']);
        $this->assertNotSame('', $told['reason']);
        $this->assertTrue($DB->record_exists('adaptivequiz_attempt', ['id' => $engine, 'attemptstate' => 'inprogress']));
        $DB->set_field('user', 'deleted', 1, ['id' => $this->world_account($attemptid)]);
        $this->assertSame('person-account-missing', $ask($attemptid)['reason']);
        $cmid = (int) $DB->get_field('local_catquizlab_run', 'testcmid', ['id' => $run->id]);
        $DB->set_field('course_modules', 'instance', 0, ['id' => $cmid]);
        $this->assertSame('no-test-instance', $ask($attemptid)['reason']);
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        diagnose_attempt::execute($attemptid);
    }
}
