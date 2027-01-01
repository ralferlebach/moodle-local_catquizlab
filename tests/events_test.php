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
 * Tests for the run lifecycle events.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab;

use local_catquizlab\event\run_scheduled;
use local_catquizlab\event\run_aggregated;
use local_catquizlab\event\run_aborted;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\event\run_scheduled::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\event\run_aggregated::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\event\run_aborted::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\event\experiment_deleted::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\event\experiment_metadata_updated::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\event\global_control_changed::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\event\loadguard_released::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\event\sitting_controlled::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\event\run_deleted::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\event\setup_changed::class)]
/**
 * Run lifecycle event tests.
 *
 * @covers \local_catquizlab\event\run_scheduled
 * @covers \local_catquizlab\event\run_aggregated
 * @covers \local_catquizlab\event\run_aborted
 * @covers \local_catquizlab\event\experiment_deleted
 * @covers \local_catquizlab\event\experiment_metadata_updated
 * @covers \local_catquizlab\event\global_control_changed
 * @covers \local_catquizlab\event\loadguard_released
 * @covers \local_catquizlab\event\sitting_controlled
 * @covers \local_catquizlab\event\run_deleted
 * @covers \local_catquizlab\event\setup_changed
 */
final class events_test extends \advanced_testcase {
    /**
     * Each lifecycle event triggers with the run id and a readable description.
     *
     * @return void
     */
    public function test_events_trigger(): void {
        $this->resetAfterTest();
        $context = \context_system::instance();

        foreach ([run_scheduled::class, run_aggregated::class, run_aborted::class] as $class) {
            $sink = $this->redirectEvents();
            $class::create(['objectid' => 7, 'context' => $context])->trigger();
            $events = $sink->get_events();
            $sink->close();

            $this->assertCount(1, $events);
            $this->assertInstanceOf($class, $events[0]);
            $this->assertSame(7, (int) $events[0]->objectid);
            $this->assertStringContainsString('7', $events[0]->get_description());
            $this->assertNotEmpty($class::get_name());
        }
    }

    /**
     * What each event must carry, and what the site's log then says of it.
     *
     * @return array<string, array<mixed>>
     */
    public static function audited(): array {
        return [
            'experiment deleted' => [event\experiment_deleted::class, 7, ['runs' => 3, 'deep' => true], [],
                ["id '7'", '3 run(s)', 'engine data']],
            'experiment deleted, engine kept' => [event\experiment_deleted::class, 7, ['runs' => 3, 'deep' => false], [],
                ["id '7'", '3 run(s).']],
            'run deleted' => [event\run_deleted::class, 8, ['experimentid' => 7, 'deep' => true], [],
                ["'8'", "'7'", 'engine data']],
            'run deleted, engine kept' => [event\run_deleted::class, 8, ['experimentid' => 7], [], ["'8'", "'7'."]],
            'renamed' => [event\experiment_metadata_updated::class, 7, ['oldname' => 'a', 'newname' => 'b', 'designhash' => 'c'],
                ['oldname', 'newname', 'designhash'], ["'7'", 'design is unchanged']],
            'global control' => [event\global_control_changed::class, 5, ['kind' => 'stop', 'step' => 'requested'],
                ['kind', 'step'], ["'stop'", "'requested'"]],
            'load guard' => [event\loadguard_released::class, null, ['reason' => 'x', 'limitbefore' => 1, 'limitafter' => 4,
                'failures' => 2, 'executions' => 9, 'configured' => 4, 'cap' => 6],
                ['reason', 'limitbefore', 'limitafter', 'failures', 'executions'], ['from 1 to 4', 'configured 4', 'cap 6']],
            'one sitting' => [event\sitting_controlled::class, 12, ['decision' => 'stopped', 'was' => 'running', 'runid' => 8],
                ['decision', 'was', 'runid'], ["id '12'", "run '8'", 'stopped', 'running']],
            'setup' => [event\setup_changed::class, null, ['changed' => ['role', '<b>token</b>']], [],
                ['role, &lt;b&gt;token&lt;/b&gt;.']],
        ];
    }

    /**
     * Who did what to which object stands in the site's log, and an event that would not say it is not written.
     *
     * @dataProvider audited
     * @param string $class The event.
     * @param int|null $objectid What it is about.
     * @param mixed[] $other What it carries.
     * @param string[] $needed Without any of these it is refused.
     * @param string[] $says What its description names.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('audited')]
    public function test_the_audit_record(string $class, ?int $objectid, array $other, array $needed, array $says): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $data = ['context' => \context_system::instance(), 'other' => $other];
        $data += $objectid === null ? [] : ['objectid' => $objectid];
        $sink = $this->redirectEvents();
        $class::create($data)->trigger();
        [$event] = $sink->get_events();
        $sink->close();
        $this->assertStringContainsString("id '" . get_admin()->id . "'", $event->get_description());
        foreach ($says as $part) {
            $this->assertStringContainsString($part, $event->get_description());
        }
        $this->assertStringNotContainsString('[[', $class::get_name());
        foreach ($needed as $key) {
            $short = $data;
            unset($short['other'][$key]);
            try {
                $class::create($short)->trigger();
                $this->fail("Written without '{$key}'.");
            } catch (\coding_exception $e) {
                $this->assertStringContainsString("'{$key}'", $e->getMessage());
            }
        }
    }
}
