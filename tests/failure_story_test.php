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

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\attempt_history::class)]
/**
 * The failure summary of a long run names how each try ended (#172, re-audit 2026121703).
 *
 * The history of sitting 7 in M5 segment 2 of run 47519877490, as its summary showed it: three slow submits the
 * server stored, then "abandoned" — the line that ended the third try came before them and was cut off.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\attempt_history
 */
final class failure_story_test extends \advanced_testcase {
    /**
     * Every try's end is in the story, with the last lines, oldest first; nothing twice.
     *
     * @return void
     */
    public function test_each_try_ends_in_the_story(): void {
        global $DB;

        $this->resetAfterTest();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run();
        $person = $generator->create_person(['runid' => $run->id]);
        $id = (int) $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid' => $run->id, 'personid' => $person->id, 'status' => attempt_scheduler::STATUS_FAILED, 'tries' => 3,
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $failure = static fn(int $try, string $why): int => attempt_history::record(
            $id,
            attempt_history::FAILED,
            ['tryno' => $try, 'detail' => $why, 'reasoncode' => 'submit_cdp_timeout']
        );
        $failure(1, 'try one: submit timed out (after 3 reconciliation(s))');
        attempt_history::record($id, attempt_history::REQUEUED, ['tryno' => 1, 'detail' => 'retry']);
        $failure(2, 'try two: submit timed out (after 3 reconciliation(s))');
        attempt_history::record($id, attempt_history::REQUEUED, ['tryno' => 2, 'detail' => 'retry']);
        $end = $failure(3, 'try three: submit timed out (after 3 reconciliation(s))');
        foreach ([631, 660, 661] as $slot) {
            attempt_history::record($id, attempt_history::RECOVERED, ['tryno' => 3,
                'detail' => "reconciled: stored — slot {$slot}"]);
        }
        attempt_history::record($id, attempt_history::ABANDONED, ['tryno' => 3, 'detail' => 'no tries left after 3']);

        // As the summary read it before: the last four lines, and the end of try 3 not among them.
        $lastfour = $DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $id], 'id DESC', 'id', 0, 4);
        $this->assertArrayNotHasKey($end, $lastfour);

        $story = attempt_history::story_of_failure($id);
        $ids = array_map(static fn($l): int => (int) $l->id, $story);
        $this->assertSame($ids, array_values(array_unique($ids)));
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);
        $ends = array_values(array_filter($story, static fn($l): bool => $l->outcome === attempt_history::FAILED));
        $this->assertSame([1, 2, 3], array_map(static fn($l): int => (int) $l->tryno, $ends));
        $this->assertStringContainsString('try three', (string) $ends[2]->detail);
        $this->assertSame(attempt_history::ABANDONED, end($story)->outcome);
        $this->assertCount(7, $story);
    }
}
