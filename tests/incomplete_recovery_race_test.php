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

namespace local_catquizlab;

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\incomplete_recovery;
use local_catquizlab\local\mass_chain;
use local_catquizlab\local\repair_plan;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/cross_process.php');
require_once(__DIR__ . '/fixtures/incomplete_world.php');
require_once(__DIR__ . '/fixtures/mass_packets.php');
require_once(__DIR__ . '/fixtures/other_processes.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\incomplete_recovery::class)]
/**
 * Putting incomplete sittings back while workers report, renew and fail, and while it is confirmed twice or killed (#221).
 *
 * The other side is always another process on the same database. It acts at a given step of this one, and has ended before this
 * one goes on.
 *
 * @package    local_catquizlab
 * @copyright  2027 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\incomplete_recovery
 */
final class incomplete_recovery_race_test extends \advanced_testcase {
    use incomplete_world;
    use mass_packets;
    use other_processes;

    /**
     * A committed run, outside the suite's test transaction.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->leave_transaction();
        set_config('globalcontrol', json_encode(['mode' => 'running', 'seq' => 0, 'opid' => 0]), 'local_catquizlab');
        $this->setAdminUser();
        $this->incomplete_run();
    }

    /**
     * What the other processes wrote is restored too.
     *
     * @return void
     */
    protected function tearDown(): void {
        incomplete_recovery::$step = null;
        mass_chain::$limit = null;
        array_map('putenv', ['CQL_SHOWN', 'CQL_BATCH', 'CQL_DIE', 'CQL_PACKET', 'CQL_ENGINE', 'CQL_WORKER']);
        $this->end_processes();
        parent::tearDown();
    }

    /**
     * Confirm what is shown now; something happens in another process once a step is reached.
     *
     * @param string $step The step.
     * @param callable $happens What happens.
     * @return mixed[] What became of the confirmation.
     */
    protected function confirm_while(string $step, callable $happens): array {
        $plan = repair_plan::finding('requeueincomplete', $this->runid);
        $this->assertSame(4, $plan['affected']);
        incomplete_recovery::$step = static function (string $name) use ($step, $happens): void {
            if ($name === $step) {
                incomplete_recovery::$step = null;
                $happens();
            }
        };
        $done = repair_plan::confirm_incomplete($this->runid, $plan['shown'], $plan['params']['batch']);
        $this->assertNull(incomplete_recovery::$step, 'the step was reached');
        $this->assertTrue($done['ok']);

        return incomplete_recovery::outcome($this->runid, $done['batch']);
    }

    /**
     * Have another process do something, from its start to its end.
     *
     * @param string $role What.
     * @param int $id With what.
     * @return mixed[] Its answer.
     */
    protected function other(string $role, int $id): array {
        touch($this->go);

        return $this->answer($this->begin($role, $id));
    }

    /**
     * After the plan was checked, and after the packet has read what it is to do.
     *
     * @return array<string, array{0: string}>
     */
    public static function steps(): array {
        return ['after the check' => ['shown'], 'after the reading' => ['read']];
    }

    /**
     * The late report that the sitting is finished counts; the sitting is not put back.
     *
     * @param string $step When it comes.
     * @dataProvider steps
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('steps')]
    public function test_a_report_in_between(string $step): void {
        [$engine] = $this->world_engine($this->is['ended']);
        putenv('CQL_ENGINE=' . $engine);
        $left = [];
        $became = $this->confirm_while($step, function () use (&$left): void {
            $this->other('finish', $this->is['ended']);
            $left = $this->stand([$this->is['ended']]);
        });
        $this->assertContains($this->state_of('ended'), [attempt_scheduler::STATUS_COLLECTED,
            attempt_scheduler::STATUS_TRACEPENDING], 'the report was taken in');
        $this->assertEquals($left, $this->stand([$this->is['ended']]), 'and is as the report left it');
        $this->assertEquals([['requeued' => 2, 'hurried' => 1], ['other' => 1]], [$became['changed'], $became['left']]);
    }

    /**
     * A sitting that waits out a delay, and that the engine turns out to have finished: collected, and left at that.
     *
     * @param string $step When it comes.
     * @dataProvider steps
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('steps')]
    public function test_a_report_about_a_delayed_one(string $step): void {
        [$engine] = $this->world_engine($this->is['delayed']);
        putenv('CQL_ENGINE=' . $engine);
        putenv('CQL_WORKER=ended');
        $left = [];
        $became = $this->confirm_while($step, function () use (&$left): void {
            $this->other('finish', $this->is['delayed']);
            $left = $this->stand([$this->is['delayed']]);
        });
        $this->assertContains($this->state_of('delayed'), [attempt_scheduler::STATUS_COLLECTED,
            attempt_scheduler::STATUS_TRACEPENDING]);
        $this->assertEquals($left, $this->stand([$this->is['delayed']]));
        $this->assertEquals([['requeued' => 2, 'released' => 1], ['other' => 1]], [$became['changed'], $became['left']]);
    }

    /**
     * A heartbeat that renews the lease: the sitting stays with its worker.
     *
     * @param string $step When it comes.
     * @dataProvider steps
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('steps')]
    public function test_a_lease_renewed_in_between(string $step): void {
        $left = [];
        $became = $this->confirm_while($step, function () use (&$left): void {
            $this->assertTrue($this->other('renew', $this->is['ended'])['renewed']);
            $left = $this->stand([$this->is['ended']]);
        });
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, $this->state_of('ended'));
        $this->assertEquals($left, $this->stand([$this->is['ended']]));
        $this->assertSame(0, $this->put_back($this->is['ended']));
        $this->assertEquals([['requeued' => 2, 'hurried' => 1], ['other' => 1]], [$became['changed'], $became['left']]);
    }

    /**
     * Another sitting fails meanwhile: nobody was shown it, and it is not put back with the others.
     *
     * @param string $step When it fails.
     * @dataProvider steps
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('steps')]
    public function test_another_one_fails_in_between(string $step): void {
        $left = [];
        $others = [$this->is['silent'], $this->is['collected'], $this->is['played']];
        $became = $this->confirm_while($step, function () use (&$left, $others): void {
            $this->other('report', $this->is['played']);
            $left = $this->stand($others);
        });
        $this->assertSame(attempt_scheduler::STATUS_FAILED, $this->state_of('played'));
        $this->assertEquals($left, $this->stand($others));
        $this->assertEquals([['requeued' => 2, 'released' => 1, 'hurried' => 1], []], [$became['changed'], $became['left']]);
        $this->assertContains(
            '#' . $this->is['played'],
            repair_plan::finding('requeueincomplete', $this->runid)['objects'],
            'it is for the next plan'
        );
    }

    /**
     * Its report is being taken in at that moment: it is left to that.
     *
     * @return void
     */
    public function test_one_somebody_is_ending(): void {
        $which = null;
        $became = $this->confirm_while('read', function () use (&$which): void {
            $which = $this->begin('holdsitting', $this->is['ended']);
            touch($this->go);
            $this->until(fn(): bool => file_exists($this->go . '.holding'), 'held');
        });
        touch($this->go . '.end');
        $this->assertTrue($this->answer($which)['had']);
        $this->assertSame(['busy' => 1], $became['left']);
        $this->assertSame([attempt_scheduler::STATUS_RUNNING, 0], [$this->state_of('ended'), $this->put_back($this->is['ended'])]);
    }

    /**
     * Confirmed four times at once, with one token or with four: each sitting is put back once.
     *
     * @param bool $same Whether it is one confirmation sent four times.
     * @dataProvider same_provider
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('same_provider')]
    public function test_confirmed_four_times_at_once(bool $same): void {
        global $DB;

        putenv('CQL_SHOWN=' . repair_plan::finding('requeueincomplete', $this->runid)['shown']);
        putenv($same ? 'CQL_BATCH=' . random_string(20) : 'CQL_BATCH');
        $others = [$this->is['silent'], $this->is['collected'], $this->is['played']];
        $before = $this->stand($others);
        $started = [];
        for ($i = 0; $i < 4; $i++) {
            $started[] = $this->begin('incomplete', $this->runid);
        }
        usleep(800000);
        touch($this->go);
        $reasons = array_column(array_map(fn(int $which): array => $this->answer($which), $started), 'reason');
        sort($reasons);
        $this->assertSame($same ? ['', 'already', 'already', 'already'] : ['', 'changed', 'changed', 'changed'], $reasons);
        $this->do_packets();
        $this->assertSame(4, $DB->count_records('local_catquizlab_recovery', ['state' => incomplete_recovery::CHANGED]));
        foreach (['failed', 'second', 'ended'] as $one) {
            $this->assertSame([attempt_scheduler::STATUS_QUEUED, 1], [$this->state_of($one), $this->put_back($this->is[$one])]);
        }
        $this->assertEquals($before, $this->stand($others));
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
     * Confirmed once more by somebody who was shown the same, while the first confirmation is done: between the look at the
     * sittings and the look at what is confirmed. It is not taken a second time, and nobody is told that it was.
     *
     * @return void
     */
    public function test_confirmed_again_while_the_first_is_done(): void {
        global $DB;

        $shown = repair_plan::finding('requeueincomplete', $this->runid)['shown'];
        // The first confirmation is recorded, and nothing is changed yet.
        putenv('CQL_SHOWN=' . $shown);
        putenv('CQL_DIE=read');
        touch($this->go);
        $which = $this->begin('incomplete', $this->runid);
        $this->until(fn(): bool => file_exists($this->go . '.dead'), 'confirmed');
        $this->kill($which);
        $this->assertSame(4, $DB->count_records('local_catquizlab_recovery', ['state' => incomplete_recovery::APPROVED]));
        $chain = (int) $DB->get_field('local_catquizlab_chain', 'id', ['phase' => incomplete_recovery::PHASE], MUST_EXIST);

        putenv('CQL_DIE');
        putenv('CQL_PACKET=0');
        putenv('CQL_LIMIT=500');
        incomplete_recovery::$step = function (string $name) use ($chain): void {
            if ($name === 'looked') {
                incomplete_recovery::$step = null;
                $this->other('packet', $chain);
            }
        };
        $again = repair_plan::confirm_incomplete($this->runid, $shown, random_string(20));
        putenv('CQL_LIMIT');
        $this->assertNull(incomplete_recovery::$step);
        $this->assertSame([false, 'changed'], [$again['ok'], $again['reason']]);
        $this->assertSame(4, $DB->count_records('local_catquizlab_recovery', ['state' => incomplete_recovery::CHANGED]));
        $this->assertSame(4, $DB->count_records('local_catquizlab_recovery'));
        foreach (['failed', 'second', 'ended'] as $one) {
            $this->assertSame([attempt_scheduler::STATUS_QUEUED, 1], [$this->state_of($one), $this->put_back($this->is[$one])]);
        }
    }

    /**
     * Killed between the work of a packet and its cursor: the packet comes again, and nothing is done twice.
     *
     * @return void
     */
    public function test_killed_in_the_middle(): void {
        global $DB;

        for ($i = 0; $i < 4; $i++) {
            $this->sitting(['status' => attempt_scheduler::STATUS_FAILED, 'lasterror' => 'net::ERR_TIMED_OUT']);
        }
        mass_chain::$limit = 3;
        $plan = repair_plan::finding('requeueincomplete', $this->runid);
        $this->assertSame(8, $plan['affected']);
        $this->assertTrue(repair_plan::confirm_incomplete($this->runid, $plan['shown'], $plan['params']['batch'])['ok']);
        $chain = $DB->get_record('local_catquizlab_chain', ['phase' => incomplete_recovery::PHASE]);
        $this->assertSame([1, 3, 8], [(int) $chain->packet, (int) $chain->done, (int) $chain->total]);
        putenv('CQL_DIE=worked');
        putenv('CQL_PACKET=1');
        $which = $this->begin('packet', (int) $chain->id);
        touch($this->go);
        $this->until(fn(): bool => file_exists($this->go . '.dead'), 'killed');
        $this->until(fn(): bool => !proc_get_status($this->processes[$which][0])['running'], 'gone');
        $this->kill($which);
        $this->assertSame(1, (int) $DB->get_field('local_catquizlab_chain', 'packet', ['id' => $chain->id]), 'still to confirm');
        $this->assertSame(2, $DB->count_records('local_catquizlab_recovery', ['state' => incomplete_recovery::APPROVED]));
        $this->do_packets();
        $chain = $DB->get_record('local_catquizlab_chain', ['id' => $chain->id]);
        $this->assertSame([mass_chain::DONE, 8], [$chain->state, (int) $chain->done]);
        $this->assertEquals(
            ['requeued' => 6, 'released' => 1, 'hurried' => 1],
            incomplete_recovery::outcome($this->runid, $plan['params']['batch'])['changed']
        );
        $this->assertSame(7, $DB->count_records('local_catquizlab_attemptlog', ['runid' => $this->runid, 'outcome' => 'requeued']));
    }
}
