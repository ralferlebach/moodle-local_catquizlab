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

use local_catquizlab\local\host_reconciliation;
use local_catquizlab\local\kept_state;
use local_catquizlab\local\run_log;
use local_catquizlab\local\run_package;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\kept_state::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\run_package::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\host_reconciliation::class)]
/**
 * What is decided once stays valid, and what cannot be used is said instead of used or replaced (#213).
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\kept_state
 * @covers     \local_catquizlab\local\run_package
 * @covers     \local_catquizlab\local\host_reconciliation
 */
final class kept_state_test extends \advanced_testcase {
    /**
     * No writer of a test stays behind.
     *
     * @return void
     */
    protected function tearDown(): void {
        $this->writer(null);
        parent::tearDown();
    }

    /**
     * Put something in the place of set_config().
     *
     * @param \Closure|null $writer It.
     * @return void
     */
    protected function writer(?\Closure $writer): void {
        (new \ReflectionProperty(kept_state::class, 'writer'))->setValue(null, $writer);
    }

    /**
     * The installation's name: made once, kept when valid, neither used nor replaced when damaged.
     *
     * @return void
     */
    public function test_a_damaged_instance_name_is_not_replaced(): void {
        $this->resetAfterTest();
        $name = run_package::instance();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $name);
        $this->assertSame($name, run_package::instance());

        foreach (['short', strtoupper($name) . 'X', $name . "\n", '0'] as $damaged) {
            set_config('instanceid', $damaged, 'local_catquizlab');
            try {
                run_package::runref((object) ['id' => 1, 'timecreated' => 2]);
                $this->fail('A reference was made from a damaged name.');
            } catch (\moodle_exception $e) {
                $this->assertSame('hub:instanceinvalid', $e->errorcode);
            }
            $this->assertSame($damaged, kept_state::read('instanceid'), 'left as it is');
        }
        // Empty is not decided yet.
        set_config('instanceid', '', 'local_catquizlab');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', run_package::instance());
    }

    /**
     * Only the first write another process was quicker with is tried again.
     *
     * @return void
     */
    public function test_only_a_lost_first_write_is_repeated(): void {
        global $DB;
        // Committed for real: within a transaction nothing is tried again.
        $this->preventResetByRollback();
        $this->resetAfterTest();
        $calls = 0;
        $broken = new \dml_write_exception('duplicate key');

        // The other process's row came in between.
        $this->writer(static function (string $name, $value) use (&$calls, $broken): void {
            $calls++;
            set_config($name, $calls === 1 ? 'theirs' : $value, 'local_catquizlab');
            if ($calls === 1) {
                throw $broken;
            }
        });
        kept_state::put('kepttest', 'ours');
        $this->assertSame([2, 'ours'], [$calls, kept_state::read('kepttest')]);

        // The row was there before, or is not there after: another failure, seen by the caller after one try.
        foreach (['kepttest', 'keptother'] as $name) {
            $calls = 0;
            $this->writer(static function () use (&$calls, $broken): void {
                $calls++;
                throw $broken;
            });
            try {
                kept_state::put($name, 'x');
                $this->fail('The failure was hidden.');
            } catch (\dml_write_exception $e) {
                $this->assertSame([$broken, 1], [$e, $calls]);
            }
        }
        $this->assertFalse($DB->record_exists('config_plugins', ['plugin' => 'local_catquizlab', 'name' => 'keptother']));
    }

    /**
     * Within a transaction the first failure is the only try.
     *
     * @return void
     */
    public function test_nothing_is_repeated_within_a_transaction(): void {
        global $DB;
        $this->preventResetByRollback();
        $this->resetAfterTest();
        $calls = 0;
        $this->writer(static function () use (&$calls): void {
            $calls++;
            throw new \dml_write_exception('duplicate key');
        });
        $transaction = $DB->start_delegated_transaction();
        try {
            kept_state::put('kepttest', 'x');
            $this->fail('The failure was hidden.');
        } catch (\dml_write_exception $e) {
            $this->assertSame(1, $calls);
        }
        $transaction->allow_commit();
    }

    /**
     * What stands in the two anchors, and what has to stand there afterwards: attempts of 100, 200 and 300 s exist.
     *
     * @return array<string, array<mixed>>
     */
    public static function anchors(): array {
        return [
            'neither: all that exists is historical' => [null, null, 1000, 3, false],
            'both empty' => ['', '', 1000, 3, false],
            'both valid' => ['150', 1, 150, 1, false],
            'the id lost: from the time' => ['200', null, 200, 2, true],
            'the id empty' => ['200', '', 200, 2, true],
            'the id no number' => ['200', '1e3', 200, 2, true],
            'the time lost: the id stays' => [null, 1, 200, 1, true],
            'the time no number' => ['yesterday', 1, 200, 1, true],
            'the time negative, nothing newer' => ['-5', 3, 1000, 3, true],
            'none usable' => ['x', 'y', 1000, 3, true],
        ];
    }

    /**
     * The sweep's two anchors are repaired from each other, and the line between old and new does not move.
     *
     * @dataProvider anchors
     * @param string|null $since What stands for the time; null for no row.
     * @param string|int|null $id What stands for the id, as a number the nth of the attempts.
     * @param int $time Expected time.
     * @param int $nth Expected id: that of the nth attempt.
     * @param bool $said Whether the repair is recorded.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('anchors')]
    public function test_the_anchors_are_one_state(?string $since, $id, int $time, int $nth, bool $said): void {
        global $DB;
        $this->resetAfterTest();
        $ids = [0];
        foreach ([100, 200, 300] as $created) {
            $ids[] = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => 1, 'personid' => $created,
                'status' => 0, 'timecreated' => $created, 'timemodified' => $created]);
        }
        foreach ([[host_reconciliation::SINCE, $since], [host_reconciliation::SINCE_ID, is_int($id) ? $ids[$id] : $id]] as $kept) {
            $kept[1] === null ? unset_config($kept[0], 'local_catquizlab') : set_config($kept[0], $kept[1], 'local_catquizlab');
        }

        $first = host_reconciliation::sweep(1000);
        $this->assertSame([$time, $ids[$nth]], [$first['since'], $first['sinceid']]);
        $this->assertSame([(string) $time, (string) $ids[$nth]], [kept_state::read(host_reconciliation::SINCE),
            kept_state::read(host_reconciliation::SINCE_ID)]);
        $this->assertSame($said ? 1 : 0, $DB->count_records('local_catquizlab_runlog', ['event' => run_log::RECONCILE_ANCHOR]));
        // And then it stays.
        $again = host_reconciliation::sweep(5000);
        $this->assertSame([$time, $ids[$nth]], [$again['since'], $again['sinceid']]);
    }
}
