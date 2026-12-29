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
 * Tests for the exporter.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab;

use local_catquizlab\local\exporter;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\exporter::class)]
/**
 * Exporter tests.
 *
 * @covers \local_catquizlab\local\exporter
 */
final class exporter_test extends \advanced_testcase {
    /** @var array Rows exercising special characters and types. */
    private const ROWS = [
        ['run' => 1, 'tier' => 'baseline', 'note' => 'a,b', 'ok' => true],
        ['run' => 2, 'tier' => 'shifted', 'note' => 'plain', 'ok' => false],
    ];

    /**
     * CSV writes a header, quotes fields needing it, and renders booleans.
     *
     * @return void
     */
    public function test_csv(): void {
        $csv = exporter::to_csv(self::ROWS);
        $lines = explode("\n", trim($csv));

        $this->assertSame('run,tier,note,ok', $lines[0]);
        $this->assertSame('1,baseline,"a,b",true', $lines[1]);
        $this->assertSame('2,shifted,plain,false', $lines[2]);
    }

    /**
     * CSV honours an explicit column selection and quotes embedded quotes.
     *
     * @return void
     */
    public function test_csv_columns_and_quoting(): void {
        $this->assertSame(
            "run,tier\n1,baseline\n2,shifted\n",
            exporter::to_csv(self::ROWS, ['run', 'tier'])
        );
        $this->assertSame(
            "v\n\"say \"\"hi\"\"\"\n",
            exporter::to_csv([['v' => 'say "hi"']])
        );
        $this->assertSame('', exporter::to_csv([]));
    }

    /**
     * JSON round-trips and leaves slashes unescaped.
     *
     * @return void
     */
    public function test_json(): void {
        $json = exporter::to_json(['runs' => self::ROWS]);
        $decoded = json_decode($json, true);

        $this->assertSame(2, count($decoded['runs']));
        $this->assertTrue($decoded['runs'][0]['ok']);
        $this->assertStringContainsString('http://x/y', exporter::to_json(['u' => 'http://x/y']));
    }

    /**
     * XML is well-formed, re-parseable and escapes special characters.
     *
     * @return void
     */
    public function test_xml(): void {
        $xml = exporter::to_xml(self::ROWS, 'runs', 'run');
        $parsed = simplexml_load_string($xml);

        $this->assertNotFalse($parsed);
        $this->assertCount(2, $parsed->run);

        $escaped = exporter::to_xml([['v' => '<a> & "b"']]);
        $reparsed = simplexml_load_string($escaped);
        $this->assertNotFalse($reparsed);
        $this->assertSame('<a> & "b"', (string) $reparsed->row->v);
    }

    /**
     * Invalid XML element names are sanitised to valid ones.
     *
     * @return void
     */
    public function test_xml_sanitises_names(): void {
        $xml = exporter::to_xml([['1bad key' => 'v']]);
        $this->assertNotFalse(simplexml_load_string($xml));
        $this->assertStringContainsString('<field_1bad_key>', $xml);
    }

    /**
     * A spreadsheet is written to the file asked for (#190 AK01: found by the static analysis — the writer's own file
     * path was never set, so writing an xlsx or ods matrix threw instead).
     */
    public function test_spreadsheet_file_is_written(): void {
        $this->resetAfterTest();
        foreach (['excel' => 'xlsx', 'ods' => 'ods'] as $format => $extension) {
            if (!class_exists('\\dataformat_' . $format . '\\writer')) {
                continue;
            }
            $path = make_request_directory() . '/matrix.' . $extension;
            $this->assertTrue(exporter::to_spreadsheet_file(['a', 'b'], [['a' => 1, 'b' => 'x']], $format, $path), $format);
            $this->assertFileExists($path);
            // Both are zip containers.
            $this->assertSame('PK', substr((string) file_get_contents($path), 0, 2), $format);
        }
    }

    /**
     * A text that begins like a formula is a text in every file a spreadsheet opens; numbers are numbers.
     */
    public function test_no_formula_in_any_spreadsheet_format(): void {
        $rows = [['name' => '=1+1', 'theta' => -1.5, 'n' => '-2', 'note' => '@SUM(A1)']];
        $columns = ['name', 'theta', 'n', 'note'];
        $this->assertSame("name,theta,n,note\n'=1+1,-1.5,-2,'@SUM(A1)\n", exporter::to_csv($rows, $columns));
        $this->assertStringContainsString('"=1+1"', exporter::to_json($rows));
        foreach (['excel' => 'xl/worksheets/sheet1.xml', 'ods' => 'content.xml'] as $format => $part) {
            $file = make_request_directory() . ($format === 'ods' ? '/x.ods' : '/x.xlsx');
            $this->assertTrue(exporter::to_spreadsheet_file($columns, $rows, $format, $file));
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($file));
            $content = $zip->getFromName($part) . $zip->getFromName('xl/sharedStrings.xml');
            $zip->close();
            $this->assertStringNotContainsString('<f>', $content);
            $this->assertStringNotContainsString('formula=', $content);
            $this->assertStringContainsString('=1+1', $content);
            $this->assertStringContainsString('-1.5', $content);
        }
    }
}
