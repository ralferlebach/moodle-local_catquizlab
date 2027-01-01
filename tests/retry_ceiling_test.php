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
use local_catquizlab\local\experiment_stop;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\attempt_scheduler::class)]
/**
 * The retry ceiling counts failed executions, not every execution (CI of 04.12.2026, #172/#173: twenty sittings of 2502
 * answers in three segments; every segment's end is an operator's stop, every next segment a new execution, and a
 * sitting in its third segment was given up at its first transient fault — "1 sitting(s) failed", "2 sitting(s) failed").
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\attempt_scheduler
 */
final class retry_ceiling_test extends \advanced_testcase {
    /**
     * A sitting played, its execution ended by the operator's stop, resumed and claimed again — twice, as two segment
     * ends do; then its first fault. Before: given up (three executions, three tries). Now: queued again, since none of
     * its executions failed before; and a sitting whose executions did fail is still given up at the ceiling.
     *
     * @return void
     */
    public function test_an_execution_the_operator_stopped_is_no_failed_try(): void {
        global $DB;
        $this->resetAfterTest();

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $sitting = static fn(): int => (int) $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid' => $run->id, 'personid' => 0, 'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1,
            'leaseowner' => 'w-1', 'leaseexpires' => time() + 600, 'timecreated' => time(), 'timemodified' => time(),
        ]);
        $segments = $sitting();
        // Two segment ends: the stop closes the running sitting, the resume queues it, the next claim is a new try.
        foreach ([2, 3] as $try) {
            experiment_stop::close_sittings([(int) $run->id]);
            $DB->update_record('local_catquizlab_attempt', (object) ['id' => $segments,
                'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => $try, 'leaseowner' => 'w-1']);
        }
        // Its first fault, in the third segment.
        $status = attempt_scheduler::retry_or_fail($segments);

        // Control: three executions of which every one failed — given up at the ceiling, as before.
        $failing = $sitting();
        $DB->set_field('local_catquizlab_attempt', 'tries', attempt_scheduler::MAX_TRIES, ['id' => $failing]);
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_RUNNING, ['id' => $failing]);

        $this->assertSame(
            [attempt_scheduler::STATUS_QUEUED, attempt_scheduler::STATUS_FAILED],
            [$status, attempt_scheduler::retry_or_fail($failing)],
            'a sitting whose executions were ended by the stop keeps its tries; one whose executions failed does not'
        );
        $this->assertSame([2, 0], [attempt_scheduler::stopped_executions($segments),
            attempt_scheduler::stopped_executions($failing)]);
    }
}
