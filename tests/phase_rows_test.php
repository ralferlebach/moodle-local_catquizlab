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

use local_catquizlab\local\phase_rows;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\phase_rows::class)]
/**
 * The rows a step reads are counted, those of its preparation and of the counting are not (#183 AK04).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\phase_rows
 */
final class phase_rows_test extends \advanced_testcase {
    /**
     * A step that reads the lines of a run costs as many rows as there are; one by key costs one; nothing it writes stays.
     *
     * @return void
     */
    public function test_the_rows_of_a_step(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();

        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = (object) ['runid' => 7, 'personid' => $i, 'status' => 0, 'timecreated' => 1, 'timemodified' => 1];
        }
        $DB->insert_records('local_catquizlab_attempt', $rows);
        $id = (int) $DB->get_field('local_catquizlab_attempt', 'MAX(id)', []);
        $all = static fn(): array => $DB->get_records('local_catquizlab_attempt', ['runid' => 7]);

        $of = phase_rows::of($all);
        $this->assertEqualsWithDelta(40, $of['rowsread'], 1);
        $this->assertContains($of['rowsreturned'], [null, 40]);
        // Its preparation is not counted, and gives the step what it needs.
        $one = phase_rows::of(
            static fn(array $given): mixed => $DB->get_field('local_catquizlab_attempt', 'personid', ['id' => reset($given)]),
            static function () use ($all, $id): array {
                $all();
                return [$id];
            }
        );
        $this->assertLessThanOrEqual(40, $one['rowsread']);
        $this->assertContains($one['rowsreturned'], [null, 1]);
        // What a step writes is rolled back.
        phase_rows::of(static fn(): bool => $DB->delete_records('local_catquizlab_attempt', ['runid' => 7]));
        $this->assertSame(40, $DB->count_records('local_catquizlab_attempt', ['runid' => 7]));
    }
}
