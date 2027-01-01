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
        $this->assertEqualsWithDelta(40, array_sum($of['fetched']) + array_sum($of['scanned']), 1);
        $this->assertContains($of['returned'], [null, 40]);
        // Its preparation is not counted, and gives the step what it needs.
        $one = phase_rows::of(
            static fn(array $given): mixed => $DB->get_field('local_catquizlab_attempt', 'personid', ['id' => reset($given)]),
            static function () use ($all, $id): array {
                $all();
                return [$id];
            }
        );
        $this->assertLessThanOrEqual(40, array_sum($one['fetched']) + array_sum($one['scanned']));
        $this->assertContains($one['returned'], [null, 1]);
        // What a step writes is rolled back.
        phase_rows::of(static fn(): bool => $DB->delete_records('local_catquizlab_attempt', ['runid' => 7]));
        $this->assertSame(40, $DB->count_records('local_catquizlab_attempt', ['runid' => 7]));
    }

    /**
     * Measurements at 13, 50 and 150 answers, and what is said of them.
     *
     * @return array<string, array{0: array<int, mixed[]>, 1: string|null, 2: string|null, 3: string|null}> The lengths; what
     *     grows, what is missing, what is read whole because it is small (a part of the sentence; null: nothing).
     */
    public static function measurements(): array {
        $of = static fn(array $with = []): array => $with + ['reads' => 19, 'returned' => 14, 'fetched' => ['item' => 5],
            'scanned' => [], 'scans' => [], 'sizes' => []];
        $whole = static fn(int $met, int $n, int $pg, string $table = 'question_usages', array $with = []): array => $of($with + [
            'scanned' => [$table => $met], 'scans' => [$table => 2], 'sizes' => [$table => ['rows' => $n, 'pages' => $pg]],
            'byindex' => $of(['fetched' => ['item' => 5, $table => 2]])]);

        return [
            'the same at every length' => [[13 => $of(), 50 => $of(), 150 => $of()], null, null, null],
            // The case of the evidence of 2026122400: 602, 603, 604 rows met in two readings of a table of 302.
            'a small table read whole, the sitting further down in it' => [
                [13 => $whole(602, 302, 3), 50 => $whole(603, 302, 3), 150 => $whole(604, 302, 3)], null, null,
                '302 rows on 3 page'],
            'a table read whole that is not small' => [
                [13 => $whole(9000, 4500, 40), 150 => $whole(9000, 4500, 40)], '4500 rows, 40 pages', null, null],
            'the history itself read whole, small as it is' => [
                [13 => $whole(40, 20, 1, 'question_attempts'), 150 => $whole(300, 150, 2, 'question_attempts')],
                'question_attempts holds the history', null, null],
            'more rows by index' => [[13 => $of(), 150 => $of(['fetched' => ['item' => 142]])],
                'rows fetched by index: 5', null, null],
            'more rows by index, hidden behind a small table read whole' => [
                [13 => $whole(602, 302, 3), 150 => $whole(602, 302, 3, 'question_usages', [
                    'byindex' => $of(['fetched' => ['item' => 142]])])], 'rows fetched by index: 7', null, '302 rows'],
            'no index there is' => [
                [13 => $whole(602, 302, 3), 150 => $whole(602, 302, 3, 'question_usages', [
                    'byindex' => $of(['scans' => ['question_usages' => 1]])])], 'no index leads to question_usages', null, '302'],
            'more queries' => [[13 => $of(), 150 => $of(['reads' => 156])], 'queries: 19', null, null],
            'more rows returned' => [[13 => $of(), 150 => $of(['returned' => 151])], 'rows returned: 14', null, null],
            'the rows returned not counted' => [[13 => $of(), 150 => $of(['returned' => null])], null, 'returned at 150', null],
            'a figure below zero' => [[13 => $of(), 150 => $of(['reads' => -1])], null, 'reads at 150', null],
            'no counter-check' => [[13 => $whole(602, 302, 3), 150 => ['byindex' => null] + $whole(602, 302, 3)],
                null, 'counter-check by index at 150', '302'],
            'no size (MariaDB)' => [[13 => $of(), 150 => $of(['scans' => ['all' => 1], 'scanned' => ['all' => 9],
                'byindex' => $of()])], 'whole tables read: 0', 'the size of all', null],
            'one length only' => [[13 => $of()], null, 'two lengths', null],
        ];
    }

    /**
     * #183 AK04 (re-audit 2026122400): real growth is found, a missing figure is no pass, and a small table read whole is
     * said and is no growth.
     *
     * @dataProvider measurements
     * @param mixed[][] $lengths Answers => measurement.
     * @param string|null $grows What grows.
     * @param string|null $missing What is not measured.
     * @param string|null $small What is read whole because it is small.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('measurements')]
    public function test_growth_is_told_from_size_and_from_silence(
        array $lengths,
        ?string $grows,
        ?string $missing,
        ?string $small
    ): void {
        $said = phase_rows::judge($lengths, ['question_attempts']);
        foreach (['grows' => $grows, 'missing' => $missing, 'small' => $small] as $what => $expected) {
            if ($expected === null) {
                $this->assertSame([], $said[$what], $what);
            } else {
                $this->assertStringContainsString($expected, implode("\n", $said[$what]), $what);
            }
        }
    }

    /**
     * The negative control on the database itself: a step that reads its whole history is found to grow, by the plan the
     * database chooses and by index; one that reads one line of it is not.
     *
     * @return void
     */
    public function test_a_real_history_that_grows(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();

        $of = ['all' => [], 'one' => []];
        foreach ([10, 200] as $answers) {
            $lines = [];
            for ($i = 0; $i < $answers; $i++) {
                $lines[] = (object) ['attemptid' => $answers, 'runid' => 1, 'tryno' => 1, 'outcome' => 'started',
                    'timecreated' => 1 + $i];
            }
            $DB->insert_records('local_catquizlab_attemptlog', $lines);
            $last = (int) $DB->get_field('local_catquizlab_attemptlog', 'MAX(id)', []);
            $steps = ['all' => static fn(): array => $DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $answers]),
                'one' => static fn(): mixed => $DB->get_record('local_catquizlab_attemptlog', ['id' => $last])];
            foreach ($steps as $name => $step) {
                $of[$name][$answers] = ['reads' => 1, 'byindex' => phase_rows::of($step, null, true)] + phase_rows::of($step);
            }
        }
        $this->assertNotSame([], phase_rows::judge($of['all'])['grows']);
        if ($DB->get_dbfamily() === 'postgres') {
            $this->assertSame([], phase_rows::judge($of['one'])['grows']);
            $this->assertSame(200, array_sum($of['all'][200]['byindex']['fetched']));
            $this->assertSame([], $of['all'][200]['byindex']['scans']);
        }
    }
}
