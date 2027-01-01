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
            'submits' => ['counts' => ['ok' => 3], 'last' => [['class' => 'ok', 'ms' => 40]]]],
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
     * A list where a word belongs, a word where a list belongs, and what is not the worker's to say.
     */
    public function test_what_has_another_shape_is_left_out(): void {
        $odd = ['a', ['b' => 'c']];
        $said = ['server' => ['found' => true], 'fence' => 'x', 'transport' => 'text',
            'truncated' => ['full' => $odd, 'limit' => 1],
            'artefacts' => ['path' => $odd, 'files' => ['one', $odd, 'two']],
            'browser' => ['events' => ['text', ['type' => $odd, 'detail' => 'd'], null], 'submits' => $odd],
            'reopenings' => [['path' => $odd, 'statuses' => [$odd, 500]]],
            'reconciliations' => [['verdict' => 'stored', 'server' => 'text']],
            'progress' => ['baseline' => $odd, 'answered' => 2, 'serverend' => ['state' => $odd, 'slots' => 1]]];
        $kept = ['truncated' => ['limit' => 1], 'artefacts' => ['files' => ['one', 'two']],
            'browser' => ['events' => [['detail' => 'd']], 'submits' => $odd],
            'reopenings' => [['statuses' => [500]]], 'reconciliations' => [['verdict' => 'stored']],
            'progress' => ['answered' => 2, 'serverend' => ['slots' => 1]]];
        $this->assertSame($kept, worker_report::of($said));
        $this->assertEquals($kept + ['server' => ['found' => true], 'fence' => 'x'], worker_report::within($said));
    }

    /**
     * A row kept by an earlier version is read in its shape too: the run page opens again.
     */
    public function test_a_row_of_an_earlier_version_is_read_in_its_shape(): void {
        global $DB;
        $this->resetAfterTest();
        $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => 5, 'runid' => 1, 'tryno' => 1,
            'outcome' => attempt_history::FAILED, 'timecreated' => time(),
            'diagnosis' => json_encode(['artefacts' => ['path' => ['DAST'], 'files' => ['a']], 'server' => ['found' => false]])]);
        $this->assertSame(
            ['artefacts' => ['files' => ['a']], 'server' => ['found' => false]],
            attempt_history::of_attempt(5)[0]['diagnosis']
        );
    }
}
