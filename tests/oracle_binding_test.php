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

use local_catquizlab\external\oracle_answer;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\engine_identity;
use local_catquizlab\local\lease_fence;
use local_catquizlab\local\oracle_binding;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\oracle_binding::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\oracle_answer::class)]
/**
 * The oracle finds the presented question by one bounded lookup, and only for the sitting's own (#183, #173 AK09).
 *
 * Until 0.7.88 every answer loaded the whole question usage to read one slot's question id: the oracle's cost grew
 * with the answers already given. The cost test runs the web service itself at 1, 100, 625 and 2500 slots and
 * requires the same number of queries and no growth of PHP memory beyond a fixed allowance; with the code of 0.7.88
 * it is red (evidence: negativkontrolle). The other tests: what the oracle refuses, and that the question version
 * played is the one answered, not the newest in the bank.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\oracle_binding
 * @covers     \local_catquizlab\external\oracle_answer
 */
final class oracle_binding_test extends \advanced_testcase {
    /** @var int The activity instance the runs' tests stand for. */
    protected const INSTANCE = 5813;

    /** @var int Growth of PHP's peak memory allowed between 1 and 2500 slots, in bytes. */
    protected const MEMORY_ALLOWANCE = 1048576;

    /** @var \context The activity context of the last sitting's run: its usages are made there. */
    protected \context $context;

    /**
     * A running sitting of a run with an activity, leased to w1 in execution 7.
     *
     * @return array{0: int, 1: int, 2: int} Sitting, account, run.
     */
    protected function sitting(): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('adaptivequiz_attempt')) {
            $this->markTestSkipped('Needs mod_adaptivequiz.');
        }
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $cmid = (int) $DB->insert_record('course_modules', (object) ['course' => $course->id, 'module' => 1,
            'instance' => self::INSTANCE, 'section' => 0, 'added' => time()]);
        $DB->set_field('local_catquizlab_run', 'testcmid', $cmid, ['id' => $run->id]);
        // The usages are the activity's (0.7.93: the oracle checks component and context).
        $this->context = \context_module::instance($cmid);
        $person = $generator->create_person(['runid' => $run->id, 'moodleuserid' => $user->id]);
        $attemptid = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
            'personid' => $person->id, 'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'executionid' => 7,
            'leaseowner' => 'w1', 'leaseexpires' => time() + 600, 'timecreated' => time(), 'timemodified' => time()]);

        return [$attemptid, (int) $user->id, (int) $run->id];
    }

    /**
     * A real question usage of $slots slots of one true/false question, started and saved as the engine saves it.
     *
     * @param int $slots Slots.
     * @return array{0: int, 1: \stdClass} The usage and the question played.
     */
    protected function usage(int $slots): array {
        global $CFG;
        require_once($CFG->dirroot . '/question/engine/lib.php');

        /** @var \core_question_generator $questions */
        $questions = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questions->create_question_category();
        $question = $questions->create_question('truefalse', null, ['category' => $category->id]);
        $quba = \question_engine::make_questions_usage_by_activity('mod_adaptivequiz', $this->context);
        $quba->set_preferred_behaviour('deferredfeedback');
        $definition = \question_bank::load_question((int) $question->id);
        for ($i = 0; $i < $slots; $i++) {
            $quba->add_question($definition, 1);
        }
        $quba->start_all_questions();
        \question_engine::save_questions_usage_by_activity($quba);

        return [(int) $quba->get_id(), $question];
    }

    /**
     * The sitting's engine attempt on that usage, in progress and bound.
     *
     * @param int $attemptid The sitting.
     * @param int $userid Its account.
     * @param int $usage The usage.
     * @param int $answered questionsattempted.
     * @return int The engine attempt.
     */
    protected function engine(int $attemptid, int $userid, int $usage, int $answered): int {
        global $DB;

        $engine = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => self::INSTANCE,
            'userid' => $userid, 'uniqueid' => $usage, 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '',
            'questionsattempted' => $answered, 'timecreated' => time(), 'timemodified' => time()]);
        $DB->set_field('local_catquizlab_attempt', 'engineattemptid', $engine, ['id' => $attemptid]);

        return $engine;
    }

    /**
     * The oracle's own cost — queries and PHP memory of the web service call — does not grow with the slots (#183 DoD01).
     *
     * @return void
     */
    public function test_the_oracle_costs_the_same_at_1_100_625_and_2500_slots(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        // Warm: classes, strings and caches loaded once, outside what is measured.
        [$attemptid, $userid, $runid] = $this->sitting();
        [$usage] = $this->usage(2);
        $this->engine($attemptid, $userid, $usage, 1);
        oracle_answer::execute($runid, 0, $attemptid, $usage, 2, 'w1', 7);

        $measured = [];
        foreach ([1, 100, 625, 2500] as $slots) {
            [$attemptid, $userid, $runid] = $this->sitting();
            [$usage] = $this->usage($slots);
            $this->engine($attemptid, $userid, $usage, $slots - 1);
            gc_collect_cycles();
            $queries = $DB->perf_get_queries();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            oracle_answer::execute($runid, 0, $attemptid, $usage, $slots, 'w1', 7);
            $measured[$slots] = ['queries' => $DB->perf_get_queries() - $queries,
                'memory' => memory_get_peak_usage() - $before];
            // What was measured: a usage of that many slots, and a call that got through to the slot it asked for.
            $this->assertSame($slots, $DB->count_records('question_attempts', ['questionusageid' => $usage]));
            $this->assertTrue(oracle_binding::presented($runid, $attemptid, $usage, $slots, 0, 'w1', 7)['ok']);
        }
        $this->assertSame(
            $measured[1]['queries'],
            $measured[2500]['queries'],
            'Queries of one oracle call by slots: ' . json_encode($measured)
        );
        $this->assertSame($measured[100]['queries'], $measured[625]['queries'], json_encode($measured));
        $this->assertLessThan(
            $measured[1]['memory'] + self::MEMORY_ALLOWANCE,
            $measured[2500]['memory'],
            'PHP peak memory of one oracle call by slots (bytes): ' . json_encode($measured)
        );
    }

    /**
     * The question version played in the slot is answered — not the newest version in the bank (#183 AK01).
     *
     * @return void
     */
    public function test_the_version_played_is_the_one_found(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid, $runid] = $this->sitting();
        [$usage, $question] = $this->usage(3);
        $this->engine($attemptid, $userid, $usage, 2);
        /** @var \core_question_generator $questions */
        $questions = $this->getDataGenerator()->get_plugin_generator('core_question');
        $newer = $questions->update_question($question, null, ['name' => 'A newer version']);
        $this->assertNotEquals((int) $question->id, (int) $newer->id);

        $found = oracle_binding::presented($runid, $attemptid, $usage, 3, 0, 'w1', 7);
        $this->assertTrue($found['ok'], $found['reason']);
        $this->assertSame((int) $question->id, $found['questionid']);
    }

    /**
     * A/B (#183 AK03, approved 21.12.2026): in every slot, the bounded lookup (B, since 0.7.88) finds the question
     * version the whole usage loaded (A, until 0.7.88) has there — usages of different questions, the same question
     * twice, and a newer version made in the bank midway, which slots added later play and earlier ones do not. The
     * answer itself is a function of that question, the person and the seeds alone (oracle_golden_test); the strategy
     * only decides which question is shown, so a slot found alike is an answer alike for every strategy.
     *
     * @return void
     */
    public function test_a_and_b_find_the_same_question_in_every_slot(): void {
        global $CFG;
        require_once($CFG->dirroot . '/question/engine/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();

        /** @var \core_question_generator $questions */
        $questions = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $questions->create_question_category();
        $first = $questions->create_question('truefalse', null, ['category' => $category->id]);
        $second = $questions->create_question('truefalse', null, ['category' => $category->id]);
        // The order shown: first, second, first again, then — after a newer version of the first — that newer one.
        $sequence = [(int) $first->id, (int) $second->id, (int) $first->id];
        $compared = 0;
        for ($length = 1; $length <= 4; $length++) {
            if ($length === 4) {
                $newer = $questions->update_question($first, null, ['name' => 'A newer version']);
                $sequence[] = (int) $newer->id;
            }
            [$attemptid, $userid, $runid] = $this->sitting();
            $quba = \question_engine::make_questions_usage_by_activity('mod_adaptivequiz', $this->context);
            $quba->set_preferred_behaviour('deferredfeedback');
            foreach (array_slice($sequence, 0, $length) as $questionid) {
                $quba->add_question(\question_bank::load_question($questionid), 1);
            }
            $quba->start_all_questions();
            \question_engine::save_questions_usage_by_activity($quba);
            $usage = (int) $quba->get_id();
            $this->engine($attemptid, $userid, $usage, $length - 1);

            // A: the whole usage loaded, the slot's question read from it — as the oracle did until 0.7.88.
            $loaded = \question_engine::load_questions_usage_by_activity($usage);
            $a = (int) $loaded->get_question($length, false)->id;
            // B: the bounded lookup of the slot shown, the newest.
            $b = oracle_binding::presented($runid, $attemptid, $usage, $length, 0, 'w1', 7);
            $this->assertTrue($b['ok'], $b['reason'] ?? '');
            $this->assertSame($a, $b['questionid'], "slot $length: A and B find the same question version");
            $this->assertSame($sequence[$length - 1], $b['questionid'], "slot $length: the version shown there");
            // And a caller naming A's question is accepted by B, naming another refused.
            $this->assertTrue(oracle_binding::presented($runid, $attemptid, $usage, $length, $a, 'w1', 7)['ok']);
            $other = $a === (int) $first->id ? (int) $second->id : (int) $first->id;
            $this->assertSame(
                oracle_binding::QUESTION_MISMATCH,
                oracle_binding::presented($runid, $attemptid, $usage, $length, $other, 'w1', 7)['reason']
            );
            $compared++;
        }
        $this->assertSame(4, $compared);
        $this->assertNotSame((int) $first->id, $sequence[3], 'the newer version is another question id');
    }

    /**
     * Refused, with the reason, whatever is not the sitting's current question in an attempt it holds (#183 AK02,
     * #173 AK09); nothing is written.
     *
     * @return void
     */
    public function test_what_the_oracle_refuses(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid, $runid] = $this->sitting();
        [$usage, $question] = $this->usage(4);
        $engine = $this->engine($attemptid, $userid, $usage, 3);
        $ask = static fn(array $over = []): string => oracle_binding::presented(
            $over['run'] ?? $runid,
            $over['sitting'] ?? $attemptid,
            $over['usage'] ?? $usage,
            $over['slot'] ?? 4,
            $over['question'] ?? 0,
            $over['worker'] ?? 'w1',
            $over['execution'] ?? 7
        )['reason'];
        $steps = static fn(): int => $DB->count_records_sql('SELECT COUNT(1) FROM {question_attempt_steps} qas
            JOIN {question_attempts} qa ON qa.id = qas.questionattemptid WHERE qa.questionusageid = ?', [$usage]);
        $before = $steps();

        $this->assertSame('', $ask());
        $this->assertSame('', $ask(['question' => (int) $question->id]));
        $this->assertSame(oracle_binding::QUESTION_MISMATCH, $ask(['question' => (int) $question->id + 999]));
        $this->assertSame(oracle_binding::NOT_CURRENT_SLOT, $ask(['slot' => 3]));
        $this->assertSame(oracle_binding::SLOT_NOT_FOUND, $ask(['slot' => 9]));
        $this->assertSame(oracle_binding::NO_SLOT, $ask(['slot' => 0]));
        $this->assertSame(oracle_binding::SITTING_NOT_FOUND, $ask(['run' => $runid + 1]));
        $this->assertSame(lease_fence::OTHER_OWNER, $ask(['worker' => 'w2']));
        $this->assertSame(lease_fence::OTHER_EXECUTION, $ask(['execution' => 8]));
        $this->assertSame(lease_fence::NO_IDENTITY, $ask(['worker' => '', 'execution' => 0]));
        // A usage that is not the bound attempt's.
        [$other] = $this->usage(4);
        $this->assertSame(engine_identity::QUBA_MISMATCH, $ask(['usage' => $other]));
        // The engine attempt: of another account, of another activity, gone, without its usage, finished.
        $stranger = (int) $this->getDataGenerator()->create_user()->id;
        $DB->set_field('adaptivequiz_attempt', 'userid', $stranger, ['id' => $engine]);
        $this->assertSame(engine_identity::FOREIGN_USER, $ask());
        $DB->set_field('adaptivequiz_attempt', 'userid', $userid, ['id' => $engine]);
        $DB->set_field('adaptivequiz_attempt', 'instance', self::INSTANCE + 1, ['id' => $engine]);
        $this->assertSame(engine_identity::FOREIGN_INSTANCE, $ask());
        $DB->set_field('adaptivequiz_attempt', 'instance', self::INSTANCE, ['id' => $engine]);
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'complete', ['id' => $engine]);
        $this->assertSame(oracle_binding::NOT_IN_PROGRESS, $ask());
        $DB->set_field('adaptivequiz_attempt', 'attemptstate', 'inprogress', ['id' => $engine]);
        $DB->set_field('adaptivequiz_attempt', 'uniqueid', 0, ['id' => $engine]);
        $this->assertSame(engine_identity::QUBA_MISSING, $ask());
        $this->assertSame(engine_identity::QUBA_MISSING, engine_identity::resolve($attemptid)['reason']);
        $DB->set_field('adaptivequiz_attempt', 'uniqueid', $usage, ['id' => $engine]);
        $DB->delete_records('adaptivequiz_attempt', ['id' => $engine]);
        $this->assertSame(engine_identity::ENGINE_ATTEMPT_MISSING, $ask());
        // Not bound: the server answers only for a binding it has confirmed.
        $this->engine($attemptid, $userid, $usage, 3);
        $DB->set_field('local_catquizlab_attempt', 'engineattemptid', 0, ['id' => $attemptid]);
        $this->assertSame(oracle_binding::NOT_BOUND, $ask());
        // Not running.
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_QUEUED, ['id' => $attemptid]);
        $this->assertSame(lease_fence::NOT_RUNNING, $ask());
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_RUNNING, ['id' => $attemptid]);
        $DB->set_field(
            'local_catquizlab_attempt',
            'engineattemptid',
            (int) $DB->get_field('adaptivequiz_attempt', 'id', ['uniqueid' => $usage]),
            ['id' => $attemptid]
        );
        $this->assertSame('', $ask());
        // The usage: another component, another context (order of 01.12.2026 §2.3).
        $DB->set_field('question_usages', 'component', 'mod_quiz', ['id' => $usage]);
        $this->assertSame('quba-foreign-component', $ask());
        $this->assertSame('identity', oracle_binding::kind('quba-foreign-component'));
        $DB->set_field('question_usages', 'component', 'mod_adaptivequiz', ['id' => $usage]);
        $DB->set_field('question_usages', 'contextid', \context_system::instance()->id, ['id' => $usage]);
        $this->assertSame('quba-foreign-context', $ask());
        $DB->set_field('question_usages', 'contextid', $this->context->id, ['id' => $usage]);
        $this->assertSame('', $ask());
        // Nothing written into the attempt asked about.
        $this->assertSame($before, $steps());
    }

    /**
     * The service answers with the sitting's lock held, and says a refusal as a code and its kind (order of 01.12.2026
     * §2.3): the lock held by another call is transient (ask again); another execution is a lost lease; another
     * account's attempt an identity in doubt. A supplied question id is never a way around the slot.
     *
     * @return void
     */
    public function test_the_service_refuses_by_code_and_kind_under_the_sittings_lock(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid, $runid] = $this->sitting();
        [$usage] = $this->usage(3);
        $this->engine($attemptid, $userid, $usage, 2);
        // Through the fence (the fixture's run has no item behind the question: not refused, just no answer yet).
        $this->assertSame('', oracle_answer::execute($runid, 0, $attemptid, $usage, 3, 'w1', 7)['refusal'] ?? '');

        // The lock held by another call: what the service answers then. (The database lock factories are re-entrant
        // within one process, so the contention itself needs a second process; here the answer it gives.)
        $refused = new \ReflectionMethod(oracle_answer::class, 'refused');
        $refused->setAccessible(true);
        $answer = $refused->invoke(null, oracle_binding::BUSY);
        $this->assertSame([false, 'busy', 'transient', true], [$answer['ready'], $answer['refusal'], $answer['kind'],
            $answer['retryable']]);

        $foreign = oracle_answer::execute($runid, 0, $attemptid, $usage, 3, 'w1', 8);
        $this->assertSame([false, lease_fence::OTHER_EXECUTION, 'lease', false], [$foreign['ready'], $foreign['refusal'],
            $foreign['kind'], $foreign['retryable']]);
        $old = oracle_answer::execute($runid, 0, $attemptid, $usage, 2, 'w1', 7);
        $this->assertSame([oracle_binding::NOT_CURRENT_SLOT, 'state'], [$old['refusal'], $old['kind']]);
        $this->assertSame('identity', oracle_answer::execute($runid, 999999, $attemptid, $usage, 3, 'w1', 7)['kind']);
    }

    /**
     * The web service says no answer, with the reason, where the binding is not confirmed (#173 AK09).
     *
     * @return void
     */
    public function test_the_service_gives_no_answer_without_a_confirmed_binding(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$attemptid, $userid, $runid] = $this->sitting();
        [$usage] = $this->usage(2);
        $this->engine($attemptid, $userid, $usage, 1);

        $answer = oracle_answer::execute($runid, 0, $attemptid, $usage, 2, 'w2', 7);
        $this->assertFalse($answer['ready']);
        $this->assertStringContainsString(lease_fence::OTHER_OWNER, $answer['message']);
    }

    /**
     * Rows of question_attempts the database reads for what runs in $fn: PostgreSQL's counters of the transaction
     * (pg_stat_xact_user_tables/indexes), MariaDB's and MySQL's of the session (Handler_read_*). Null where the backend
     * has neither.
     *
     * @param callable $fn What to measure.
     * @return int|null
     */
    protected function rows_read(callable $fn): ?int {
        global $DB;

        $family = $DB->get_dbfamily();
        if ($family === 'postgres') {
            $table = $DB->get_prefix() . 'question_attempts';
            // Entries returned by the table's scans and its indexes' scans (index-only scans included), this transaction.
            $read = static fn(): int => (int) $DB->get_field_sql(
                "SELECT pg_stat_get_xact_tuples_returned(c.oid)
                        + COALESCE((SELECT SUM(pg_stat_get_xact_tuples_returned(i.indexrelid)) FROM pg_index i
                                     WHERE i.indrelid = c.oid), 0)
                   FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                  WHERE c.relname = :t AND n.nspname = current_schema()",
                ['t' => $table]
            );
            $transaction = $DB->start_delegated_transaction();
            $before = $read();
            $fn();
            $rows = $read() - $before;
            $transaction->allow_commit();

            return $rows;
        }
        if ($family === 'mysql') {
            $read = static function () use ($DB): int {
                $sum = 0;
                foreach ($DB->get_records_sql("SHOW SESSION STATUS LIKE 'Handler_read%'") as $row) {
                    $row = array_values((array) $row);
                    $sum += (int) $row[1];
                }

                return $sum;
            };
            $before = $read();
            $fn();

            // The status read itself is a handler read of its own, the same each time: not subtracted, it is constant.
            return $read() - $before;
        }

        return null;
    }

    /**
     * R2-P1-4 (#183 DoD01): the rows the database reads for one oracle look-up do not grow with the usage — 1, 100,
     * 625, 2500 and, synthetically, 10000 slots: the slot shown and the one after it, by their unique key. Until 0.7.92
     * every slot of the usage was counted on every answer (2500 rows at the 2500th), and before 0.7.86 the whole usage
     * was loaded. Nothing is written.
     *
     * @return void
     */
    public function test_the_rows_read_do_not_grow_with_the_slots(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $measured = [];
        foreach ([1, 100, 625, 2500, 10000] as $slots) {
            [$attemptid, $userid, $runid] = $this->sitting();
            // A table of a site that has been used (re-audit 08.12.2026, #183 AK04: 202 rows read at 100 slots in one CI cell
            // and in one of three local runs): with a hundred rows in all, the planner may read the whole table rather than
            // its index — 101 rows for each of the two lookups —, which says nothing about a site. 5000 rows of another
            // usage first, as on any server that has played a sitting; the lookups are then read through the unique index.
            if ($slots === 1) {
                [$filler] = $this->usage(1);
                $questionid = (int) $DB->get_field('question_attempts', 'questionid', ['questionusageid' => $filler]);
                $rows = [];
                for ($slot = 2; $slot <= 5000; $slot++) {
                    $rows[] = (object) ['questionusageid' => $filler, 'slot' => $slot, 'behaviour' => 'deferredfeedback',
                        'questionid' => $questionid, 'variant' => 1, 'maxmark' => 1, 'minfraction' => 0, 'maxfraction' => 1,
                        'flagged' => 0, 'timemodified' => time()];
                }
                $DB->insert_records('question_attempts', $rows);
            }
            if ($slots <= 2500) {
                [$usage] = $this->usage($slots);
            } else {
                // 10000 slots written directly (a real usage of that size takes the question engine minutes to start).
                [$usage] = $this->usage(1);
                $questionid = (int) $DB->get_field('question_attempts', 'questionid', ['questionusageid' => $usage]);
                $rows = [];
                for ($slot = 2; $slot <= $slots; $slot++) {
                    $rows[] = (object) ['questionusageid' => $usage, 'slot' => $slot, 'behaviour' => 'deferredfeedback',
                        'questionid' => $questionid, 'variant' => 1, 'maxmark' => 1, 'minfraction' => 0, 'maxfraction' => 1,
                        'flagged' => 0, 'timemodified' => time()];
                }
                $DB->insert_records('question_attempts', $rows);
            }
            $this->engine($attemptid, $userid, $usage, $slots - 1);
            // Statistics as a busy server would have them: the planner chooses by them.
            if ($DB->get_dbfamily() === 'postgres') {
                $DB->execute('ANALYZE {question_attempts}');
            }
            $writes = $DB->perf_get_writes();
            $answer = null;
            $rows = $this->rows_read(function () use (&$answer, $runid, $attemptid, $usage, $slots): void {
                $answer = oracle_binding::presented($runid, $attemptid, $usage, $slots, 0, 'w1', 7);
            });
            $this->assertTrue($answer['ok'], (string) $answer['reason']);
            $this->assertSame($writes, $DB->perf_get_writes(), 'nothing written');
            $measured[$slots] = $rows;
        }
        if ($measured[1] === null) {
            $this->markTestSkipped('No row counters on this database.');
        }
        foreach ($measured as $slots => $rows) {
            $this->assertLessThanOrEqual($measured[1] + 4, $rows, "rows read at {$slots} slots: " . json_encode($measured));
        }
    }
}
