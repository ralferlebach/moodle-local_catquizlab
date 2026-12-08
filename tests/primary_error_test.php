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

use local_catquizlab\external\job_complete;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\circuit_breaker;
use local_catquizlab\local\reason_catalog;
use local_catquizlab\local\registry;
use local_catquizlab\local\request_trace;
use local_catquizlab\local\run_lifecycle;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/webservice/tests/helpers.php');

/**
 * The primary error of a failed execution and the class of its failure (#187 AK01/AK02/AK04/AK05, DoD01).
 *
 * The worker reports what it saw on the page — no Continue, Moodle's error page, the login page —; the server's line
 * of the request that failed before says why. A 5xx is transient and retried, a missing permission or course module
 * is permanent and holds the sitting at once, a verified foreign identity is its own class; the run is paused after
 * three in a row with the same permanent cause instead of after ten exhausted sittings.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\request_trace
 * @covers     \local_catquizlab\local\reason_catalog
 * @covers     \local_catquizlab\local\circuit_breaker
 * @covers     \local_catquizlab\external\job_complete
 */
final class primary_error_test extends \externallib_advanced_testcase {
    /**
     * A running run and $n running sittings held by "w1", execution 1.
     *
     * @param int $n How many sittings.
     * @return array{0: int, 1: int[]} The run and its sittings.
     */
    protected function run_with_sittings(int $n): array {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['status' => registry::STATUS_RUNNING]);
        $sittings = [];
        for ($i = 0; $i < $n; $i++) {
            $user = $this->getDataGenerator()->create_user();
            $person = $generator->create_person(['runid' => $run->id, 'moodleuserid' => $user->id]);
            $sittings[] = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
                'personid' => $person->id, 'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'executionid' => 1,
                'leaseowner' => 'w1', 'leaseexpires' => time() + 600, 'timecreated' => time() - $n + $i,
                'timemodified' => time() - $n + $i]);
        }

        return [(int) $run->id, $sittings];
    }

    /**
     * A line of a request of the sitting's execution as request_trace::record() makes it.
     *
     * @param int $attemptid The sitting.
     * @param int $status The HTTP status.
     * @param array|null $exception The exception behind the page.
     * @param string $path The request's path.
     * @return array
     */
    protected function line(
        int $attemptid,
        int $status,
        ?array $exception = null,
        string $path = '/mod/adaptivequiz/view.php?id=7'
    ): array {
        return request_trace::record(
            ['correlationid' => 'c-' . $attemptid, 'attemptid' => $attemptid, 'execution' => 1, 'executionid' => 1,
                'method' => 'GET', 'path' => $path, 'wsfunction' => '', 'started' => microtime(true) - 0.2],
            $status,
            microtime(true),
            0,
            1048576,
            $exception,
            null
        );
    }

    /**
     * The first failed request of an execution is kept, a later one and a file's 404 are not, a success is not.
     *
     * @return void
     */
    public function test_the_first_failed_request_of_an_execution_is_kept(): void {
        $this->resetAfterTest();

        $this->assertFalse(request_trace::note_primary($this->line(41, 200)), 'a success is no failure');
        $this->assertFalse(
            request_trace::note_primary($this->line(41, 404, null, '/theme/image.php/boost/core/1/i/x')),
            'a 404 of an image the page loads is not the sitting failing'
        );
        $this->assertNull(request_trace::primary(41, 1, 1));

        $exception = ['class' => 'dml_read_exception', 'errorcode' => 'dmlreadexception', 'message' => 'Error reading',
            'file' => 'lib/dml/moodle_database.php', 'line' => 1, 'trace' => ['x'], 'debuginfo' => 'SELECT ...'];
        $this->assertTrue(request_trace::note_primary($this->line(41, 500, $exception)));
        $this->assertFalse(request_trace::note_primary($this->line(41, 503)), 'only the first');
        $primary = request_trace::primary(41, 1, 1);
        $this->assertSame([500, 'dml_read_exception', 'dmlreadexception'], [$primary['status'],
            $primary['exception']['class'], $primary['exception']['errorcode']]);
        $this->assertArrayNotHasKey('trace', $primary['exception'], 'no stack, no query: the class, code and message');
        $this->assertArrayNotHasKey('debuginfo', $primary['exception']);
        $this->assertNull(request_trace::primary(41, 2, 2), 'another execution has its own');
    }

    /**
     * The worker's navigation tags and the primary error decide the code; the code decides the class (#187 AK01/AK04).
     *
     * @return void
     */
    public function test_navigation_failures_are_classed_by_their_primary_error(): void {
        $nocontinue = '[nav:no-continue] Back at the activity, engine attempt 7 was in progress and the page offers none.';
        $errorpage = '[nav:error-page] The activity page is Moodle\'s error page: Fehler. Nothing clicked.';
        $cases = [
            [$nocontinue, [], 'navigation_error', 'capacity'],
            [$nocontinue, ['status' => 500], 'http_error', 'capacity'],
            [$nocontinue, ['status' => 200, 'fatal' => ['message' => 'Allowed memory size exhausted']], 'http_error', 'capacity'],
            [$errorpage, ['status' => 404, 'exception' => ['errorcode' => 'invalidcoursemodule']], 'invalid_course_module',
                'permission'],
            [$errorpage, ['status' => 200, 'exception' => ['errorcode' => 'nopermissions']], 'permission_denied', 'permission'],
            [$errorpage, [], 'submit_moodle_error_page', 'deterministic'],
            ['[nav:http-403] Opening view.php answered HTTP 403. Nothing clicked.', [], 'permission_denied', 'permission'],
            ['[nav:http-404] Opening view.php answered HTTP 404. Nothing clicked.', [], 'invalid_course_module', 'permission'],
            ['[nav:invalid-cm] The activity page is Moodle\'s error page (invalidcoursemodule): x', [], 'invalid_course_module',
                'permission'],
            ['[nav:no-permission] The activity page is Moodle\'s error page (nopermissions): x', [], 'permission_denied',
                'permission'],
            ['[nav:login] Opening view.php led to the login page.', [], 'login_failed', 'deterministic'],
            ['[nav:http-502] Opening view.php answered HTTP 502. Nothing clicked.', [], 'http_error', 'capacity'],
            // A verified foreign identity stays what it is, whatever request failed before.
            ['[identity:usage-mismatch] the server has another usage', ['status' => 500], 'identity_mismatch', 'identity'],
            ['Something nobody knows', [], 'unknown_failure', 'unknown'],
        ];
        foreach ($cases as [$message, $primary, $code, $category]) {
            $diagnosis = $primary === [] ? [] : ['primary' => $primary];
            $this->assertSame($code, reason_catalog::failure($message, $diagnosis), $message);
            $this->assertSame($category, circuit_breaker::category($code), $code);
            $this->assertContains($code, reason_catalog::FAILURES);
        }
        $this->assertTrue(circuit_breaker::holds('permission_denied'));
        $this->assertTrue(circuit_breaker::holds('invalid_course_module'));
        $this->assertFalse(circuit_breaker::holds('http_error'));
        $this->assertFalse(circuit_breaker::holds('login_failed'));
    }

    /**
     * A 5xx before a page without Continue: retried with its primary error kept and shown, not held, no identity.
     *
     * @return void
     */
    public function test_a_server_error_before_a_missing_continue_is_retried_with_its_primary_error(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$runid, [$sitting]] = $this->run_with_sittings(1);
        request_trace::note_primary($this->line($sitting, 500, ['class' => 'moodle_exception',
            'errorcode' => 'generalexceptionmessage', 'message' => 'Error: password=hunter2 not allowed', 'file' => 'x.php',
            'line' => 3]));

        job_complete::execute(
            $sitting,
            'failed',
            1000,
            0,
            '[nav:no-continue] Back at the activity, engine attempt 7 was in '
            . 'progress and the page offers none to continue.',
            '{"server":{"found":true,"reason":"","engineattemptid":7,"qubaid":9,'
            . '"bound":true,"state":"inprogress","questionsattempted":4,"slots":5}}',
            'w1',
            '',
            1
        );

        $this->assertSame(attempt_scheduler::STATUS_QUEUED, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $sitting]
        ), 'retried with backoff, not held');
        $history = attempt_history::of_attempt($sitting);
        $failed = array_values(array_filter($history, static fn(array $e): bool => $e['failed']))[0];
        $this->assertSame('http_error', $failed['reasoncode']);
        $this->assertSame(500, $failed['diagnosis']['primary']['status']);
        $parts = attempt_history::failure_parts($failed);
        $this->assertStringContainsString('HTTP 500', $parts['primary']);
        $this->assertStringContainsString('generalexceptionmessage', $parts['primary']);
        $this->assertStringNotContainsString('hunter2', $parts['primary'], 'no secret');
        $this->assertSame('capacity', $parts['category']);
        $this->assertSame(get_string('failure:nextcapacity', 'local_catquizlab'), $parts['next']);
        $this->assertStringContainsString('4', $parts['server'], 'the answers the server had stored');
        $this->assertFalse(run_lifecycle::is_paused($runid));

        // The lifecycle export carries both, the primary error and the class (#176/#187).
        $lines = [];
        \local_catquizlab\local\log_view::stream_lifecycle(['attemptid' => $sitting], static function (array $line) use (&$lines) {
            $lines[] = $line;
        });
        $failedline = array_values(array_filter($lines, static fn(array $l): bool => $l['action'] === 'attempt_failed'))[0];
        $this->assertSame(['capacity', 500], [$failedline['category'], $failedline['primary']['status']]);
    }

    /**
     * A permission the simulated users lack: each sitting held at once, the run paused after three in a row — no retry
     * storm, nothing deleted, every sitting there to be put back (#187 AK04).
     *
     * @return void
     */
    public function test_a_missing_permission_holds_at_once_and_pauses_the_run_after_three(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$runid, $sittings] = $this->run_with_sittings(4);

        foreach (array_slice($sittings, 0, 3) as $i => $sitting) {
            job_complete::execute(
                $sitting,
                'failed',
                1000,
                0,
                '[nav:no-permission] The activity page is Moodle\'s error page '
                . '(nopermissions): Sorry, but you do not currently have permissions to do that. Nothing clicked.',
                '',
                'w1',
                '',
                1
            );
            $row = $DB->get_record('local_catquizlab_attempt', ['id' => $sitting]);
            $this->assertSame(
                [attempt_scheduler::STATUS_FAILED, 1],
                [(int) $row->status, (int) $row->tries],
                'held, no try spent on a retry'
            );
            $this->assertSame($i === 2, run_lifecycle::is_paused($runid), 'paused with the third');
        }
        $manifest = json_decode((string) $DB->get_field('local_catquizlab_run', 'manifestjson', ['id' => $runid]), true);
        $this->assertSame(circuit_breaker::PAUSE_REASON . ':permission_denied', $manifest['lifecycle']['pausedreason']);
        $this->assertSame(attempt_scheduler::STATUS_RUNNING, (int) $DB->get_field(
            'local_catquizlab_attempt',
            'status',
            ['id' => $sittings[3]]
        ), 'the fourth untouched');
        $this->assertSame(4, $DB->count_records('local_catquizlab_attempt', ['runid' => $runid]), 'nothing deleted');
        $parts = attempt_history::failure_parts(attempt_history::of_attempt($sittings[0])[0]);
        $this->assertSame('permission', $parts['category']);
    }

    /**
     * The server error a test asks for: only on a test site, only with the header (#187 DoD01/DoD02).
     *
     * @return void
     */
    public function test_a_server_error_is_made_only_on_a_test_site_and_only_when_asked_for(): void {
        global $CFG;
        $this->resetAfterTest();
        $fault = new \ReflectionMethod(request_trace::class, 'test_fault');
        $asked = ['HTTP_X_CATQUIZLAB_FAULT' => 'servererror'];

        unset($CFG->local_catquizlab_testfaults);
        $fault->invoke(null, $asked);
        $CFG->local_catquizlab_testfaults = 1;
        $fault->invoke(null, []);
        $fault->invoke(null, ['HTTP_X_CATQUIZLAB_FAULT' => 'something else']);
        try {
            $fault->invoke(null, $asked);
            $this->fail('No server error on a test site that asked for one.');
        } catch (\moodle_exception $e) {
            $this->assertSame('testfault', $e->errorcode);
        }
        unset($CFG->local_catquizlab_testfaults);
    }
}
