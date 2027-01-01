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

use local_catquizlab\local\results_export;
use local_catquizlab\local\results_query;
use local_catquizlab\local\spreadsheet_csv;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\spreadsheet_csv::class)]
/**
 * Text in a CSV for people stays text, numbers and everything for machines stay what they are (#205).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\spreadsheet_csv
 */
final class spreadsheet_csv_test extends \advanced_testcase {
    /**
     * Values and how they are written.
     *
     * @return mixed[][]
     */
    public static function values(): array {
        return [
            'a formula' => ['=1+1', "'=1+1"],
            'plus' => ['+a', "'+a"],
            'minus and a word' => ['-2 logits, adaptive', "'-2 logits, adaptive"],
            'at' => ['@cell', "'@cell"],
            'behind blanks' => ["  =1+1", "'  =1+1"],
            'behind a tab' => ["\t=1+1", "'\t=1+1"],
            'a line break first' => ["\nx", "'\nx"],
            'wide form' => ["\u{ff1d}1+1", "'\u{ff1d}1+1"],
            'behind a hard blank' => ["\u{a0}=1", "'\u{a0}=1"],
            'with an apostrophe already' => ["'=1+1", "''=1+1"],
            'broken characters' => ["=\xff", "'=\xff"],
            'negative number' => ['-0.25', '-0.25'],
            'signed number' => ['+3', '+3'],
            'small number' => ['-1.5E-7', '-1.5E-7'],
            'a float' => [-0.25, -0.25],
            'an integer' => [-3, -3],
            'nothing' => [null, null],
            'empty' => ['', ''],
            'a dash for nothing' => ['-', '-'],
            'an ordinary name' => ["Rasch's model = 1PL", "Rasch's model = 1PL"],
            'an em dash' => ['— none', '— none'],
        ];
    }

    /**
     * Only text that begins like a formula gets the apostrophe, and without it the original is there again.
     *
     * @dataProvider values
     * @param mixed $value The value.
     * @param mixed $written What is written.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('values')]
    public function test_a_cell(mixed $value, mixed $written): void {
        $this->assertSame($written, spreadsheet_csv::cell($value));
        $handle = fopen('php://temp', 'w+b');
        spreadsheet_csv::row($handle, ['k' => $value, 'l' => 'x']);
        rewind($handle);
        $read = fgetcsv($handle, null, ',', '"', '');
        fclose($handle);
        $this->assertSame([(string) $written, 'x'], $read);
        if ($written !== $value) {
            $this->assertSame($value, substr($read[0], 1));
        }
    }

    /**
     * An experiment and a run named that way: the CSV has text, the JSON the name itself, and every number is the same in both.
     */
    public function test_the_exports(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $lab = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $experiment = $lab->create_experiment(['name' => '=1+1']);
        $run = $lab->create_run(['experimentid' => $experiment->id, 'cellkey' => '-strategy=classic|r1', 'status' => 30]);
        $person = $lab->create_person(['runid' => $run->id, 'abilityglobal' => -0.75, 'stratum' => '@low']);
        $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id, 'personid' => $person->id,
            'status' => 20, 'timecreated' => time(), 'timemodified' => time(), 'tracejson' => json_encode(['finaltheta' => -1.25,
                'finalse' => 0.5, 'items' => []])]);
        $query = new results_query(['experimentid' => (int) $experiment->id]);
        $dir = make_request_directory();
        $seen = 0;
        foreach (results_export::levels() as $level => $unused) {
            results_export::stream($query, (string) $level, 'csv', $dir . '/a.csv');
            results_export::stream($query, (string) $level, 'json', $dir . '/a.json');
            $json = json_decode((string) file_get_contents($dir . '/a.json'), true);
            $handle = fopen($dir . '/a.csv', 'r');
            $this->assertSame($json['columns'], fgetcsv($handle, null, ',', '"', ''));
            foreach ($json['rows'] as $row) {
                $cells = array_combine($json['columns'], fgetcsv($handle, null, ',', '"', ''));
                foreach ($row as $column => $value) {
                    if (is_int($value) || is_float($value)) {
                        $this->assertEqualsWithDelta($value, (float) $cells[$column], 1e-12, $level . ' ' . $column);
                    } else if (is_string($value) && preg_match('/^[=@-][a-z1]/', $value)) {
                        $this->assertSame("'" . $value, $cells[$column], $level . ' ' . $column);
                        $seen++;
                    }
                }
            }
            fclose($handle);
        }
        $this->assertGreaterThan(0, $seen, 'a text of this kind was in the exports');
    }

    /**
     * No page and no export writes a CSV for people past this place; the package for R keeps every value as it is stored.
     */
    public function test_no_other_way(): void {
        $root = dirname(__DIR__);
        $past = [];
        $files = array_merge(glob($root . '/*.php'), glob($root . '/classes/*/*.php'));
        foreach ($files as $file) {
            if (str_contains((string) file_get_contents($file), 'fputcsv(')) {
                $past[] = substr($file, strlen($root) + 1);
            }
        }
        $this->assertSame(['classes/local/research_package.php', 'classes/local/spreadsheet_csv.php'], $past);
    }
}
