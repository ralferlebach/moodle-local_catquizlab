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

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\global_control;
use local_catquizlab\local\mass_chain;
use local_catquizlab\local\remeasure;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/cross_process.php');
require_once(__DIR__ . '/fixtures/remeasure_world.php');
require_once(__DIR__ . '/fixtures/mass_packets.php');
require_once(__DIR__ . '/fixtures/other_processes.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\remeasure::class)]
/**
 * Measuring sittings again while other processes are at it too, or are killed (#215 AK05).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\remeasure
 */
final class remeasure_race_test extends \advanced_testcase {
    use mass_packets;
    use other_processes;
    use remeasure_world;

    /** @var mixed[] The experiment. */
    protected array $world = [];

    /** @var int[] Its sittings: seven to be measured again, one result. */
    protected array $sittings = [];

    /**
     * A committed experiment, outside the suite's test transaction.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->leave_transaction();
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
        $this->setAdminUser();
        $this->world = $this->world_of();
    }

    /**
     * What the other processes wrote is restored too.
     *
     * @return void
     */
    protected function tearDown(): void {
        mass_chain::$limit = null;
        array_map('putenv', ['CQL_SHOWN', 'CQL_BATCH', 'CQL_DIE', 'CQL_PACKET']);
        $this->end_processes();
        parent::tearDown();
    }

    /**
     * One run: five timeouts, two exhausted, one result.
     *
     * @return mixed[]
     */
    protected function world_of(): array {
        $world = $this->world();
        $this->sittings = $this->ended($world['runs'][0], array_merge(
            array_fill(0, 5, 'timeout'),
            ['exhausted', 'exhausted', 'regular']
        ));

        return $world;
    }

    /**
     * The seven put back once each, the result as it was.
     *
     * @return void
     */
    protected function assert_once(): void {
        global $DB;

        foreach (array_slice($this->sittings, 0, 7) as $id) {
            $this->assertSame(attempt_scheduler::STATUS_QUEUED, (int) $DB->get_field('local_catquizlab_attempt', 'status', [
                'id' => $id]));
            $this->assertSame(1, $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $id,
                'reasoncode' => remeasure::CODE]), 'put back once');
            $this->assertSame([remeasure::REQUEUED], array_values($DB->get_fieldset_select(
                'local_catquizlab_remeasure',
                'state',
                'attemptid = ?',
                [$id]
            )));
        }
        $this->assertSame(attempt_scheduler::STATUS_COLLECTED, (int) $DB->get_field('local_catquizlab_attempt', 'status', [
            'id' => $this->sittings[7]]));
    }

    /**
     * Four confirmations of the same preview at once, and four times the same one: each sitting is taken on once.
     *
     * @param bool $same Whether it is one confirmation sent four times.
     * @dataProvider same_provider
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('same_provider')]
    public function test_confirmed_four_times_at_once(bool $same): void {
        $shown = remeasure::assess(remeasure::choice($this->world['experimentid']));
        $this->assertSame(7, $shown['eligible']);
        putenv('CQL_SHOWN=' . $shown['fingerprint']);
        if ($same) {
            putenv('CQL_BATCH=' . random_string(20));
        }
        $started = [];
        for ($i = 0; $i < 4; $i++) {
            $started[] = $this->begin('remeasure', $this->world['experimentid']);
        }
        usleep(800000);
        touch($this->go);
        $answers = array_map(fn(int $which): array => $this->answer($which), $started);
        $this->assertSame(1, array_sum(array_column($answers, 'changed')), json_encode($answers));
        $others = array_filter($answers, static fn(array $a): bool => !$a['changed']);
        $this->assertSame([$same ? 'already-approved' : 'none-eligible'], array_values(array_unique(array_column(
            $others,
            'reason'
        ))));
        $this->do_packets();
        $this->assert_once();
    }

    /**
     * One confirmation four times, or four confirmations.
     *
     * @return array<string, array{0: bool}>
     */
    public static function same_provider(): array {
        return ['four confirmations' => [false], 'one sent four times' => [true]];
    }

    /**
     * The process is killed after the sittings of a packet are done and before the cursor moves, or after it. The packet
     * comes again; nothing is put back twice, nothing is left out.
     *
     * @return void
     */
    public function test_killed_in_the_middle(): void {
        global $DB;

        mass_chain::$limit = 3;
        $choice = remeasure::choice($this->world['experimentid']);
        $shown = remeasure::assess($choice);
        $this->assertSame(7, remeasure::accept($choice, $shown['fingerprint'], random_string(20), 'why', 2)['approved']);
        $chain = $DB->get_record('local_catquizlab_chain', ['phase' => remeasure::PHASE]);
        $this->assertSame([1, 3], [(int) $chain->packet, (int) $chain->done]);
        putenv('CQL_DIE=worked');
        putenv('CQL_PACKET=1');
        $which = $this->begin('packet', (int) $chain->id);
        touch($this->go);
        $this->until(fn(): bool => file_exists($this->go . '.dead'), 'killed');
        $this->until(fn(): bool => !proc_get_status($this->processes[$which][0])['running'], 'gone');
        $this->kill($which);
        $chain = $DB->get_record('local_catquizlab_chain', ['phase' => remeasure::PHASE]);
        $this->assertSame([1, 3], [(int) $chain->packet, (int) $chain->done], 'the cursor has not moved');
        $this->assertSame(6, $DB->count_records('local_catquizlab_remeasure', ['state' => remeasure::REQUEUED]), 'they have');
        $this->do_packets();
        $chain = $DB->get_record('local_catquizlab_chain', ['phase' => remeasure::PHASE]);
        $this->assertSame([mass_chain::DONE, 7], [$chain->state, (int) $chain->done]);
        $this->assert_once();
    }

    /**
     * Another process holds one sitting for longer than the packet waits: the packet fails without losing what it did, and
     * comes again. Meanwhile the others are back.
     *
     * @return void
     */
    public function test_a_sitting_held_by_another_process(): void {
        global $DB;

        $which = $this->begin('holdsitting', $this->sittings[2]);
        touch($this->go);
        $this->until(fn(): bool => file_exists($this->go . '.holding'), 'held');
        $choice = remeasure::choice($this->world['experimentid']);
        $shown = remeasure::assess($choice);
        $this->assertSame(7, remeasure::accept($choice, $shown['fingerprint'], random_string(20), 'why', 2)['approved']);
        $this->assertSame([2, 5], [$DB->count_records('local_catquizlab_remeasure', ['state' => remeasure::REQUEUED]),
            $DB->count_records('local_catquizlab_remeasure', ['state' => remeasure::APPROVED])]);
        $this->assertTrue(remeasure::waiting($this->world['runs'][0]));
        touch($this->go . '.end');
        $this->assertTrue($this->answer($which)['had']);
        // Tried again later; the wait is over here.
        $DB->set_field('task_adhoc', 'nextruntime', time() - 1);
        $this->do_packets();
        $this->assert_once();
    }

    /**
     * A stop ordered while a confirmation is under way: either nothing is approved, or what is approved waits for the
     * resumption. No sitting is put back under the stop.
     *
     * @return void
     */
    public function test_a_stop_in_between(): void {
        global $DB;

        mass_chain::$limit = 2;
        $choice = remeasure::choice($this->world['experimentid']);
        $shown = remeasure::assess($choice);
        remeasure::accept($choice, $shown['fingerprint'], random_string(20), 'why', 2);
        global_control::stop(2, 'test');
        $chain = $DB->get_record('local_catquizlab_chain', ['phase' => remeasure::PHASE]);
        mass_chain::work((int) $chain->id, (int) $chain->packet);
        $this->assertSame(2, $DB->count_records('local_catquizlab_remeasure', ['state' => remeasure::REQUEUED]));
        $this->assertSame(5, $DB->count_records('local_catquizlab_remeasure', ['state' => remeasure::APPROVED]));
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 99, 'opid' => 0]), 'local_catquizlab');
        $DB->set_field('task_adhoc', 'nextruntime', time() - 1);
        $this->do_packets();
        $this->assertSame(0, $DB->count_records('local_catquizlab_remeasure', ['state' => remeasure::APPROVED]));
        $this->assert_once();
    }
}
