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

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\worker_report;

/**
 * A worker's report keeps its shape, or is left out (#223).
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\worker_report
 * @covers     \local_catquizlab\local\attempt_history
 */
final class worker_report_test extends \advanced_testcase {
    /** @var mixed[] A report as the worker of this build sends it (worker/run_attempt.js, navigation.js, sitting_watch.js). */
    private const REPORT = [
        'browser' => ['events' => [['at' => 12, 'type' => 'navigated', 'detail' => '/mod/adaptivequiz/attempt.php']],
            'statuses' => [['status' => 500, 'url' => '/x', 'at' => 13]],
            'submits' => ['counts' => ['ok' => 3, 'connection_reset' => 1], 'last' => [
                ['label' => 'Submit answer', 'context' => ['qubaid' => 7, 'slot' => 4, 'answered' => 3], 'chain' => [
                    ['method' => 'POST', 'status' => 303, 'url' => '/mod/adaptivequiz/attempt.php', 'location' => '/next'],
                    ['method' => 'GET', 'status' => 200, 'url' => '/next', 'location' => '']],
                    'state' => 'question', 'navigated' => true, 'error' => '', 'startedat' => '2027-01-01T10:00:00.120Z',
                    'ms' => 40, 'class' => 'ok'],
                ['label' => 'Start', 'context' => null, 'chain' => [['method' => 'POST', 'status' => 0, 'url' => '/a',
                    'location' => '', 'failure' => 'net::ERR_CONNECTION_RESET']], 'state' => null, 'navigated' => false,
                    'error' => 'The request failed', 'startedat' => '2027-01-01T10:00:01.120Z', 'ms' => 3,
                    'class' => 'connection_reset']]]],
        'transport' => ['wsfunction' => 'local_catquizlab_sitting_state', 'status' => 0, 'code' => 'ECONNREFUSED',
            'elapsedms' => 3],
        'artefacts' => ['path' => 'experiment-1/run-2', 'files' => ['screenshot-last.jpg', 'events.json']],
        'truncated' => ['originalbytes' => 70000, 'limit' => 60000, 'full' => null],
        'reconciliations' => [['class' => 'cdp_timeout', 'verdict' => 'stored', 'usage' => 7,
            'server' => ['state' => 'inprogress', 'slots' => 2]]],
        'reopenings' => [['verdict' => 'reopened', 'path' => '/mod/adaptivequiz/attempt.php', 'statuses' => [500, 502]]],
        'progress' => ['baseline' => 0, 'answered' => 4, 'serverend' => ['found' => true, 'state' => 'inprogress']],
    ];

    /**
     * What a worker really sends is kept to the last value.
     */
    public function test_a_real_report_is_kept_whole(): void {
        $this->assertSame(self::REPORT, worker_report::of(self::REPORT));
        $this->assertSame(self::REPORT + ['server' => ['found' => true]], worker_report::within(
            self::REPORT + ['server' => ['found' => true]]
        ));
    }

    /**
     * What a worker's browser reported of nine ways a submission can end, recorded from the worker itself
     * (worker/test/submit.test.js compares it with what it sends today), is kept whole (#233).
     */
    public function test_what_the_worker_recorded_is_kept_whole(): void {
        $recorded = json_decode((string) file_get_contents(__DIR__ . '/fixtures/worker_browser.json'), true);
        $this->assertCount(9, $recorded);
        foreach ($recorded as $how => $browser) {
            $this->assertNotSame([], $browser['statuses'], $how);
            $this->assertCount(1, $browser['submits']['last'], $how);
            $this->assertSame(['browser' => $browser], worker_report::of(['browser' => $browser]), $how);
        }
    }

    /**
     * A list where a word belongs, a word where a list belongs, and what is not the worker's to say.
     */
    public function test_what_has_another_shape_is_left_out(): void {
        $odd = ['a', ['b' => 'c']];
        $said = ['server' => ['found' => true], 'fence' => 'x', 'transport' => 'text',
            'truncated' => ['full' => $odd, 'limit' => 1],
            'artefacts' => ['path' => $odd, 'files' => ['one', $odd, 'two']],
            'browser' => ['events' => ['text', ['type' => $odd, 'detail' => 'd'], null],
                'statuses' => 'text', 'submits' => $odd],
            'reopenings' => [['path' => $odd, 'statuses' => [$odd, 500]]],
            'reconciliations' => [['verdict' => 'stored', 'server' => 'text']],
            'progress' => ['baseline' => $odd, 'answered' => 2, 'serverend' => ['state' => $odd, 'slots' => 1]]];
        $kept = ['truncated' => ['limit' => 1], 'artefacts' => ['files' => ['one', 'two']],
            'browser' => ['events' => [['detail' => 'd']], 'submits' => []],
            'reopenings' => [['statuses' => [500]]], 'reconciliations' => [['verdict' => 'stored']],
            'progress' => ['answered' => 2, 'serverend' => ['slots' => 1]]];
        $this->assertSame($kept, worker_report::of($said));
        $this->assertEquals($kept + ['server' => ['found' => true], 'fence' => 'x'], worker_report::within($said));
    }

    /**
     * What is said of the browser's responses and submissions, and what is kept of it (#233).
     *
     * @return array<string, array{mixed[], mixed[]}>
     */
    public static function browser_parts(): array {
        $odd = ['a', ['b' => 'c']];
        $response = ['status' => 200, 'url' => '/x', 'at' => 5];
        $last = static fn(mixed $entry): array => ['submits' => ['last' => [$entry]]];
        return [
            'a word for the responses' => [['statuses' => '500'], []],
            'names for the list of responses' => [['statuses' => ['first' => $response]], []],
            'no response among them' => [['statuses' => [$response, 'x', 7, null, [], $odd]], ['statuses' => [$response]]],
            'values of another kind' => [['statuses' => [['status' => '200', 'url' => $odd, 'at' => 5, 'body' => 'x']]],
                ['statuses' => [['at' => 5]]]],
            'yes for the submissions' => [['submits' => true], []],
            'a list for the submissions' => [['submits' => $odd], ['submits' => []]],
            'counts that are none' => [['submits' => ['counts' => ['ok' => 2, 'x' => '3', 'y' => [1], 'z' => 1.5]]],
                ['submits' => ['counts' => ['ok' => 2]]]],
            'a word for the counts' => [['submits' => ['counts' => 'many', 'last' => 'one', 'all' => [1]]], ['submits' => []]],
            'a submission with parts of another kind' => [
                $last(['label' => $odd, 'class' => 'ok', 'ms' => '40', 'navigated' => 'yes', 'state' => ['x'], 'error' => 5]),
                $last(['class' => 'ok']),
            ],
            'its navigations' => [
                $last(['class' => 'ok', 'chain' => ['x', ['method' => 'GET', 'status' => $odd, 'url' => '/a', 'cookie' => 'c']]]),
                $last(['class' => 'ok', 'chain' => [['method' => 'GET', 'url' => '/a']]]),
            ],
            'its place' => [
                $last(['class' => 'ok', 'chain' => ['a' => []], 'context' => ['slot' => 3, 'qubaid' => $odd, 'more' => 1]]),
                $last(['class' => 'ok', 'context' => ['slot' => 3]]),
            ],
            'a word for its place' => [$last(['class' => 'ok', 'context' => 'here']), $last(['class' => 'ok'])],
            'nothing left of it' => [$last(['label' => 4]), ['submits' => ['last' => []]]],
            'a worker before submissions were counted' => [['statuses' => [$response]], ['statuses' => [$response]]],
            'a submission before its start was noted' => [
                $last(['label' => 'x', 'context' => null, 'state' => null, 'navigated' => null, 'ms' => 1]),
                $last(['label' => 'x', 'context' => null, 'state' => null, 'navigated' => null, 'ms' => 1]),
            ],
        ];
    }

    /**
     * Each part in its own shape, when it is stored and when it is read; the rest of the report stays.
     *
     * @dataProvider browser_parts
     * @param mixed[] $said What the worker says of the browser.
     * @param mixed[] $kept What is kept of it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('browser_parts')]
    public function test_the_parts_of_the_browser(array $said, array $kept): void {
        $events = ['events' => self::REPORT['browser']['events']];
        $of = worker_report::of(['browser' => $events + $said]);
        $this->assertSame(['browser' => $events + $kept], $of);
        $this->assertSame($of, worker_report::of($of), 'what was kept stays');
        $this->assertSame($of + ['server' => ['found' => true]], worker_report::within(
            ['browser' => $events + $said, 'server' => ['found' => true]]
        ));
    }

    /**
     * A row kept by an earlier version is read in its shape too: the run page opens again.
     */
    public function test_a_row_of_an_earlier_version_is_read_in_its_shape(): void {
        global $DB;
        $this->resetAfterTest();
        $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => 5, 'runid' => 1, 'tryno' => 1,
            'outcome' => attempt_history::FAILED, 'timecreated' => time(),
            'diagnosis' => json_encode(['artefacts' => ['path' => ['DAST'], 'files' => ['a']], 'server' => ['found' => false],
                'browser' => ['events' => [], 'statuses' => [['status' => 200, 'url' => ['x'], 'at' => 1]], 'submits' => 'x']])]);
        $this->assertSame(
            ['artefacts' => ['files' => ['a']], 'server' => ['found' => false],
                'browser' => ['events' => [], 'statuses' => [['status' => 200, 'at' => 1]]]],
            attempt_history::of_attempt(5)[0]['diagnosis']
        );
    }
}
