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

use local_catquizlab\local\golden_pairs;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\golden_pairs::class)]
/**
 * Golden pairs fail-closed (#183 DoD02, re-audit 2026122200: golden_pairs.php skipped malformed rows, let the last of
 * two rows of one key stand and passed any identical non-empty subset).
 *
 * Two lists of two planned sittings (CLASSIC and fastest, one twin each) with their manifests: identical, GREEN; each
 * defect alone, the same on both sides where it could hide, RED with its reason.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\golden_pairs
 */
final class golden_pairs_test extends \advanced_testcase {
    /**
     * The rows of a list: per sitting its steps and its end.
     *
     * @return string[][]
     */
    protected static function rows(): array {
        $rows = [];
        foreach (['classic' => 3, 'fastest' => 2] as $strategy => $n) {
            for ($i = 1; $i <= $n; $i++) {
                $rows[] = [$strategy, 'r001-t00001', sprintf('%04d', $i), "i$i", '1.0', (string) (0.1 * $i), '0.5', '', '',
                    '', ''];
            }
            $rows[] = [$strategy, 'r001-t00001', 'end', '', '', '0.3', '0.5',
                $strategy === 'classic' ? 'fixed_form_complete' : 'max_items_reached', 'valid', (string) $n, 'se'];
        }

        return $rows;
    }

    /**
     * A list and its manifest written.
     *
     * @param string $file The file.
     * @param string[][] $rows The rows.
     * @param mixed $manifest The manifest, or null for none.
     * @param string[]|null $header Another header.
     * @return string
     */
    protected function write(string $file, array $rows, $manifest, ?array $header = null): string {
        $handle = fopen($file, 'w');
        fputcsv($handle, $header ?? golden_pairs::COLUMNS, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }
        fclose($handle);
        if ($manifest !== null) {
            file_put_contents($file . '.manifest.json', json_encode($manifest));
        }

        return $file;
    }

    /**
     * The manifest of the two sittings.
     *
     * @return array<mixed>
     */
    protected static function manifest(): array {
        return ['experimentid' => 1, 'sittings' => ['classic|r001-t00001', 'fastest|r001-t00001'],
            'planned' => ['classic' => 1, 'fastest' => 1], 'design' => [['strategy' => 'classic', 'masterseed' => 42]],
            'states' => ['classic|r001-t00001' => ['lab' => 'collected', 'engine' => 'complete', 'answers' => 3],
                'fastest|r001-t00001' => ['lab' => 'collected', 'engine' => 'complete', 'answers' => 2]]];
    }

    /**
     * Each defect alone; both: whether it is on both sides.
     *
     * @return array<string, array<mixed>>
     */
    public static function defects(): array {
        return [
            'a row of another width' => ['width', false, 'field(s)'],
            'a key twice (the last stood)' => ['twice', false, 'twice'],
            'another header' => ['header', false, 'header'],
            'a step that is no step' => ['nostep', false, 'no sitting or no step'],
            'the same sitting missing on both sides' => ['missing', true, 'planned, not in the list'],
            'the same end missing on both sides' => ['noend', true, 'without its end'],
            'an end without its reason on both sides' => ['noreason', true, 'without its reason'],
            'a step missing on both sides' => ['gap', true, 'without a gap'],
            'an end counting other steps on both sides' => ['nitems', true, 'its end says'],
            'no manifest' => ['nomanifest', false, 'no manifest'],
            'another design' => ['design', false, 'other sittings'],
            'an unplanned sitting on both sides' => ['extra', true, 'not planned'],
            'another score' => ['score', false, 'score A='],
            'the same failed end on both sides' => ['failed', true, 'not a regular end'],
            'the same timeout on both sides' => ['timeout', true, 'not a regular end'],
            'an end of another kind of test on both sides' => ['otherend', true, 'not an end of classic'],
            'the same invalid sitting on both sides' => ['invalid', true, 'a golden sitting is valid'],
            'no question played on both sides' => ['empty', true, 'without a question played'],
            'no stop reason on both sides' => ['nostop', true, 'without its stop reason'],
            'no standard error on both sides' => ['nose', true, 'without an ability and its standard error'],
            'an item twice on both sides' => ['itemtwice', true, 'again'],
            'a step without its score on both sides' => ['noscore', true, 'without its item or its score'],
            'the engine attempt still open on both sides' => ['open', true, 'did not end'],
            'a cancelled sitting on both sides' => ['cancelled', true, 'did not end'],
            'the engine counted other answers on both sides' => ['answers', true, 'the engine counted'],
            'no design in the manifests' => ['nodesign', true, 'does not carry the design'],
            'another seed' => ['seed', false, 'other designs'],
        ];
    }

    /**
     * Identical lists of the planned sittings: GREEN; each defect: RED, said.
     *
     * @dataProvider defects
     * @param string $defect What is broken.
     * @param bool $both On both sides.
     * @param string $said What the comparison must say.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('defects')]
    public function test_a_defect_is_red(string $defect, bool $both, string $said): void {
        $dir = make_request_directory();
        $a = $this->write($dir . '/a.csv', self::rows(), self::manifest());
        $b = $this->write($dir . '/b.csv', self::rows(), self::manifest());
        $this->assertTrue(golden_pairs::compare($a, $b)['ok'], json_encode(golden_pairs::compare($a, $b)['problems']));

        $rows = self::rows();
        $manifest = self::manifest();
        $header = null;
        switch ($defect) {
            case 'width':
                $rows[1] = array_slice($rows[1], 0, 5);
                break;
            case 'twice':
                $copy = $rows[0];
                $copy[4] = '0.0';
                $rows[] = $copy;
                break;
            case 'header':
                $header = array_reverse(golden_pairs::COLUMNS);
                break;
            case 'nostep':
                $rows[0][2] = 'x';
                break;
            case 'missing':
                $rows = array_values(array_filter($rows, static fn(array $r): bool => $r[0] !== 'fastest'));
                break;
            case 'noend':
                $rows = array_values(array_filter($rows, static fn(array $r): bool => !($r[0] === 'fastest'
                    && $r[2] === 'end')));
                break;
            case 'noreason':
                $rows[3][7] = '';
                break;
            case 'gap':
                unset($rows[1]);
                $rows = array_values($rows);
                break;
            case 'nitems':
                $rows[3][9] = '4';
                break;
            case 'nomanifest':
                $manifest = null;
                break;
            case 'design':
                $manifest['planned']['classic'] = 2;
                break;
            case 'extra':
                $rows[] = ['allsubs', 'r001-t00001', 'end', '', '', '0.3', '0.5', 'stop', 'valid', '0', 'se'];
                break;
            case 'failed':
                $rows[3][7] = 'engine_error';
                break;
            case 'timeout':
                $rows[3][7] = 'timeout';
                break;
            case 'otherend':
                $rows[3][7] = 'max_items_reached';
                break;
            case 'invalid':
                $rows[3][8] = 'invalid';
                break;
            case 'empty':
                $rows = array_values(array_filter($rows, static fn(array $r): bool => $r[0] !== 'classic' || $r[2] === 'end'));
                $rows[0][9] = '0';
                $manifest['states']['classic|r001-t00001']['answers'] = 0;
                break;
            case 'nostop':
                $rows[3][10] = '';
                break;
            case 'nose':
                $rows[3][6] = '';
                break;
            case 'itemtwice':
                $rows[1][3] = $rows[0][3];
                break;
            case 'noscore':
                $rows[1][4] = '';
                break;
            case 'open':
                $manifest['states']['classic|r001-t00001']['engine'] = 'inprogress';
                break;
            case 'cancelled':
                $manifest['states']['classic|r001-t00001']['lab'] = 'cancelled';
                break;
            case 'answers':
                $manifest['states']['classic|r001-t00001']['answers'] = 4;
                break;
            case 'nodesign':
                unset($manifest['design']);
                break;
            case 'seed':
                $manifest['design'][0]['masterseed'] = 43;
                break;
            case 'score':
                $rows[0][4] = '0.0';
                break;
        }
        @unlink($dir . '/b.csv.manifest.json');
        $b = $this->write($dir . '/b.csv', $rows, $manifest, $header);
        if ($both) {
            $a = $this->write($dir . '/a.csv', $rows, $manifest, $header);
        }
        $result = golden_pairs::compare($a, $b);
        $this->assertFalse($result['ok'], $defect);
        $this->assertStringContainsString($said, implode("\n", $result['problems']), $defect);
    }
}
