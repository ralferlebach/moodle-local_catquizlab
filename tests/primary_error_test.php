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
require_once(__DIR__ . '/fixtures/engine_world.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\request_trace::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\reason_catalog::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\circuit_breaker::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\job_complete::class)]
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
    use \local_catquizlab\tests\engine_world;

    /** @var int[] The execution identity of each sitting, by sitting. */
    protected array $exec = [];

    /**
     * A sitting's execution identity (run_with_sittings()), 1 for a sitting made otherwise.
     *
     * @param int $sitting The sitting.
     * @return int
     */
    protected function e(int $sitting): int {
        return $this->exec[$sitting] ?? 1;
    }

    /** @var float When the next request of line() begins: one after the other, a second apart, each 0.2 s long. */
    protected float $clock = 0.0;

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
            $sitting = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run->id,
                'personid' => $person->id, 'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'executionid' => 0,
                'leaseowner' => 'w1', 'leaseexpires' => time() + 600, 'timecreated' => time() - $n + $i,
                'timemodified' => time() - $n + $i]);
            // Its execution as the claim starts it (2026120900, #187): the start's row id is its identity, with the try
            // number and the correlation id the claim gave the worker.
            $this->exec[$sitting] = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $sitting,
                'runid' => $run->id, 'tryno' => 1, 'outcome' => attempt_history::STARTED, 'workerid' => 'w1',
                'correlationid' => 'c-' . $sitting, 'timecreated' => time() - 60]);
            $DB->set_field('local_catquizlab_attemptlog', 'executionid', $this->exec[$sitting], ['id' => $this->exec[$sitting]]);
            $DB->set_field('local_catquizlab_attempt', 'executionid', $this->exec[$sitting], ['id' => $sitting]);
            $sittings[] = $sitting;
            // The lease owner is a registered process (#184): a report of an unknown worker is fenced.
            $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_worker('w1');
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
     * @param int $userid The account that made the request (request_trace::finish() adds it), 0 for none.
     * @param float|null $started When it began; null: a second after the one before (one request after the other).
     * @return array
     */
    protected function line(
        int $attemptid,
        int $status,
        ?array $exception = null,
        string $path = '/mod/adaptivequiz/view.php?id=7',
        int $userid = 0,
        ?float $started = null
    ): array {
        if ($started === null) {
            $this->clock = $this->clock > 0.0 ? $this->clock + 1.0 : floor(microtime(true)) - 600.0;
            $started = $this->clock;
        }

        return request_trace::record(
            ['correlationid' => 'c-' . $attemptid, 'attemptid' => $attemptid, 'execution' => 1,
                'executionid' => $this->exec[$attemptid] ?? 1,
                'method' => 'GET', 'path' => $path, 'wsfunction' => '', 'started' => $started],
            $status,
            $started + 0.2,
            0,
            1048576,
            $exception,
            null
        ) + ['userid' => $userid];
    }

    /**
     * The account of a sitting's person.
     *
     * @param int $sitting The sitting.
     * @return int
     */
    protected function person_user(int $sitting): int {
        global $DB;

        return (int) $DB->get_field_sql(
            'SELECT p.moodleuserid FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_person} p ON p.id = a.personid
              WHERE a.id = ?',
            [$sitting]
        );
    }

    /**
     * A navigation failure reported for a sitting by w1, execution 1.
     *
     * @param int $sitting The sitting.
     * @return void
     */
    protected function report_no_continue(int $sitting): void {
        job_complete::execute(
            $sitting,
            'failed',
            1000,
            0,
            '[nav:no-continue] Back at the activity, engine attempt 7 was in '
            . 'progress and the page offers none to continue.',
            // The worker's own word about the server is not taken: the server reads its state itself (#223).
            '{"server":{"found":true,"reason":"","engineattemptid":7,"qubaid":9,'
            . '"bound":true,"state":"inprogress","questionsattempted":99,"slots":100}}',
            'w1',
            '',
            $this->exec[$sitting]
        );
    }

    /**
     * The failed entry of a sitting's history.
     *
     * @param int $sitting The sitting.
     * @return array
     */
    protected function failed_entry(int $sitting): array {
        $history = attempt_history::of_attempt($sitting);

        return array_values(array_filter($history, static fn(array $e): bool => $e['failed']))[0];
    }

    /**
     * The first failed request of an execution is kept, a later one and a file's 404 are not, a success is not.
     *
     * @return void
     */
    public function test_the_first_failed_request_of_an_execution_is_kept(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [, [$sitting]] = $this->run_with_sittings(1);
        $user = $this->person_user($sitting);
        $page = '/mod/adaptivequiz/view.php?id=7';

        $this->assertFalse(request_trace::note_primary($this->line($sitting, 200, null, $page, $user)), 'a success is no failure');
        $this->assertFalse(
            request_trace::note_primary($this->line($sitting, 404, null, '/theme/image.php/boost/core/1/i/x', $user)),
            'a 404 of an image the page loads is not the sitting failing'
        );
        $this->assertNull(request_trace::primary($sitting, 1, $this->e($sitting)));

        $exception = ['class' => 'dml_read_exception', 'errorcode' => 'dmlreadexception', 'message' => 'Error reading',
            'file' => 'lib/dml/moodle_database.php', 'line' => 1, 'trace' => ['x'], 'debuginfo' => 'SELECT ...'];
        $this->assertTrue(request_trace::note_primary($this->line($sitting, 500, $exception, $page, $user)));
        $this->assertFalse(request_trace::note_primary($this->line($sitting, 503, null, $page, $user)), 'only the first');
        $this->assertSame(
            500,
            request_trace::first_failure($sitting, 1, $this->e($sitting))['status'],
            'the first, for the record'
        );
        $primary = request_trace::primary($sitting, 1, $this->e($sitting));
        $this->assertSame([500, 'dml_read_exception', 'dmlreadexception'], [$primary['status'],
            $primary['exception']['class'], $primary['exception']['errorcode']]);
        $this->assertArrayNotHasKey('trace', $primary['exception'], 'no stack, no query: the class, code and message');
        $this->assertArrayNotHasKey('debuginfo', $primary['exception']);
        $this->assertNull(request_trace::primary($sitting, 2, 2), 'another execution has its own');
    }

    /**
     * Bound when written (0.8.0, #187 AK02/AK04, re-audit 0.7.99): a failed request carrying the execution's headers but
     * made by another account, or by none, is kept apart. It does not take the first writer's place — the person's
     * failure after it is the execution's first and its primary error —, and it is shown in the diagnosis as unbound,
     * deciding nothing. RED with request_trace.php of 0.7.99: the stranger's 500 was the execution's first failure, its
     * open one, and the person's real 503 after it was dropped by the first-writer rule.
     *
     * @return void
     */
    public function test_an_unbound_failure_does_not_take_the_place_of_a_bound_one(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [, [$sitting]] = $this->run_with_sittings(1);
        $stranger = (int) $this->getDataGenerator()->create_user()->id;
        $page = '/mod/adaptivequiz/view.php?id=7';
        request_trace::note_primary($this->line($sitting, 500, null, $page, 0));
        request_trace::note_primary($this->line($sitting, 500, null, $page, $stranger));
        $this->assertNull(request_trace::primary($sitting, 1, $this->e($sitting)), 'nothing bound is open');
        $this->assertNull(request_trace::first_failure($sitting, 1, $this->e($sitting)), 'nothing bound is first');

        $exception = ['class' => 'moodle_exception', 'errorcode' => 'servicebusy', 'message' => 'x'];
        request_trace::note_primary($this->line($sitting, 503, $exception, $page, $this->person_user($sitting)));
        $this->assertSame(
            503,
            request_trace::primary($sitting, 1, $this->e($sitting))['status'],
            'the person\'s failure is the open one'
        );
        $this->assertSame(503, request_trace::first_failure($sitting, 1, $this->e($sitting))['status']);

        $this->report_no_continue($sitting);
        $failed = $this->failed_entry($sitting);
        $this->assertSame(503, $failed['diagnosis']['primary']['status'], 'the primary error is the bound one');
        $this->assertSame(500, $failed['diagnosis']['primaryunbound']['status'], 'the unbound one is shown, apart');
        $this->assertArrayNotHasKey('userid', $failed['diagnosis']['primaryunbound']);
        $this->assertArrayNotHasKey('earlierfailure', $failed['diagnosis'], 'the unbound failure is not an earlier one');
    }

    /**
     * Only a bound account recovers an open failure (0.8.0, #187 AK02, re-audit 0.7.99): a page served to another
     * account or to nobody, with the execution's headers, closes nothing; the person's page does. RED with
     * request_trace.php of 0.7.99: any served page deleted the open failure.
     *
     * @return void
     */
    public function test_only_a_bound_page_recovers_an_open_failure(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [, [$sitting]] = $this->run_with_sittings(1);
        $user = $this->person_user($sitting);
        $stranger = (int) $this->getDataGenerator()->create_user()->id;
        $page = '/mod/adaptivequiz/attempt.php?attempt=1';
        request_trace::note_primary($this->line($sitting, 503, null, '/mod/adaptivequiz/view.php?id=7', $user));

        request_trace::note_primary($this->line($sitting, 200, null, $page, 0));
        $this->assertSame(
            503,
            request_trace::primary($sitting, 1, $this->e($sitting))['status'],
            'a page of nobody recovers nothing'
        );
        request_trace::note_primary($this->line($sitting, 200, null, $page, $stranger));
        $this->assertSame(
            503,
            request_trace::primary($sitting, 1, $this->e($sitting))['status'],
            'a page of another account recovers nothing'
        );
        request_trace::note_primary($this->line($sitting, 200, null, $page, $user));
        $this->assertNull(request_trace::primary($sitting, 1, $this->e($sitting)), 'the person\'s page: recovered');
        $this->assertSame(503, request_trace::first_failure($sitting, 1, $this->e($sitting))['status'], 'kept for the record');
    }

    /**
     * A line of a request with headers chosen by the test (the headers are the client's to set).
     *
     * @param int $attemptid The sitting named.
     * @param int $execution The try number named.
     * @param int $executionid The execution named.
     * @param string $correlation The correlation id sent.
     * @param int $userid The account that made the request.
     * @param string $wsfunction The web service function called, '' for a page.
     * @param int $status The HTTP status.
     * @return array
     */
    protected function sent(
        int $attemptid,
        int $execution,
        int $executionid,
        string $correlation,
        int $userid,
        string $wsfunction = '',
        int $status = 500
    ): array {
        $this->clock = $this->clock > 0.0 ? $this->clock + 1.0 : floor(microtime(true)) - 600.0;

        return request_trace::record(
            ['correlationid' => $correlation, 'attemptid' => $attemptid, 'execution' => $execution,
                'executionid' => $executionid, 'method' => 'POST',
                'path' => $wsfunction === '' ? '/mod/adaptivequiz/attempt.php?attempt=1' : '/webservice/rest/server.php',
                'wsfunction' => $wsfunction, 'started' => $this->clock],
            $status,
            $this->clock + 0.2,
            0,
            1048576,
            null,
            null
        ) + ['userid' => $userid];
    }

    /**
     * A failure is bound only to the sitting's active execution, by what the server recorded of it (2026120900, #187 AK02/AK04
     * DoD01, re-audit 0.8.0): the same account naming an earlier execution of the sitting, a wrong try number or a
     * correlation id the claim did not give this execution — another worker with the worker capability that knows the
     * ids — opens nothing and takes no first writer's place; kept apart, for diagnosis. RED with the 0.8.0 binding put
     * back (the account alone, mutation B1).
     *
     * @return void
     */
    public function test_the_same_account_naming_another_execution_is_not_bound(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [, [$sitting]] = $this->run_with_sittings(1);
        $user = $this->person_user($sitting);
        $admin = (int) get_admin()->id;
        $active = $this->exec[$sitting];
        // An earlier execution of the same sitting, by the same person: its start, its own correlation id.
        $earlier = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $sitting,
            'runid' => (int) $DB->get_field('local_catquizlab_attempt', 'runid', ['id' => $sitting]), 'tryno' => 1,
            'executionid' => 0, 'outcome' => attempt_history::STARTED, 'workerid' => 'w0', 'correlationid' => 'c-old',
            'timecreated' => time() - 600]);

        $this->assertTrue(request_trace::note_primary($this->sent($sitting, 1, $earlier, 'c-old', $user)), 'kept apart');
        request_trace::note_primary($this->sent($sitting, 2, $active, 'c-' . $sitting, $user));
        request_trace::note_primary($this->sent($sitting, 1, $active, 'c-guessed', $admin, 'local_catquizlab_job_complete'));
        request_trace::note_primary($this->sent($sitting, 1, $active, 'c-guessed', $user));
        $this->assertNull(request_trace::primary($sitting, 1, $active), 'nothing of another execution is open');
        $this->assertNull(request_trace::first_failure($sitting, 1, $active), 'nor first');
        $this->assertNull(request_trace::primary($sitting, 1, $earlier), 'the earlier execution is not the active one');
        $this->assertSame(500, request_trace::unbound($sitting, 1, $active)['status'], 'kept, for diagnosis only');

        // The active execution, its try and its correlation id: the person's page and the worker's call are bound.
        $this->assertTrue(request_trace::note_primary($this->sent($sitting, 1, $active, 'c-' . $sitting, $user, '', 503)));
        $this->assertSame(503, request_trace::primary($sitting, 1, $active)['status']);
        $this->assertSame(503, request_trace::first_failure($sitting, 1, $active)['status']);
    }

    /**
     * Only a page that began after the open failure had ended recovers it (2026120900, #187 AK02 DoD01, re-audit 0.8.0): a
     * page of the same execution already under way when the failure was answered says nothing about whether the
     * worker went on. RED with the 0.8.0 recovery put back (any served page of a bound account, mutation B2).
     *
     * @return void
     */
    public function test_only_a_page_after_the_failure_recovers_it(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [, [$sitting]] = $this->run_with_sittings(1);
        $user = $this->person_user($sitting);
        $exec = $this->exec[$sitting];
        $page = '/mod/adaptivequiz/attempt.php?attempt=1';
        $start = floor(microtime(true)) - 300.0;
        request_trace::note_primary($this->line($sitting, 503, null, '/mod/adaptivequiz/view.php?id=7', $user, $start));

        // Began while the failure was being answered (it ended at +0.2 s): in parallel, not after it.
        request_trace::note_primary($this->line($sitting, 200, null, $page, $user, $start + 0.1));
        $open = request_trace::primary($sitting, 1, $exec);
        $this->assertNotNull($open, 'a page under way recovers nothing');
        $this->assertSame(503, $open['status']);
        request_trace::note_primary($this->line($sitting, 200, null, $page, $user, $start + 0.2));
        $this->assertNull(request_trace::primary($sitting, 1, $exec), 'a page begun when it had ended: recovered');
        $this->assertSame(503, request_trace::first_failure($sitting, 1, $exec)['status'], 'kept for the record');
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
        $this->world_activity($runid);
        $this->world_engine($sitting, 4, 'inprogress', 5);
        request_trace::note_primary($this->line($sitting, 500, ['class' => 'moodle_exception',
            'errorcode' => 'generalexceptionmessage', 'message' => 'Error: password=hunter2 not allowed', 'file' => 'x.php',
            'line' => 3], '/mod/adaptivequiz/view.php?id=7', $this->person_user($sitting)));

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
            $this->exec[$sitting]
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
        $this->assertStringContainsString(', 4 answer(s) stored', $parts['server'], 'the answers the server had stored');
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
     * A failed request nobody bound to the sitting decides nothing (#187 AK02, re-audit 08.12.2026): the correlation
     * headers are the client's own. One without an account (a request anybody could send) and one of another account
     * are kept for the diagnosis, the worker's own code stands.
     *
     * @return void
     */
    public function test_a_failed_request_of_another_account_is_not_the_cause(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [, [$nobody, $other]] = $this->run_with_sittings(2);
        $stranger = (int) $this->getDataGenerator()->create_user()->id;
        request_trace::note_primary($this->line($nobody, 500, null, '/mod/adaptivequiz/view.php?id=7', 0));
        request_trace::note_primary($this->line($other, 500, null, '/mod/adaptivequiz/view.php?id=7', $stranger));

        foreach ([$nobody, $other] as $sitting) {
            $this->report_no_continue($sitting);
            $failed = $this->failed_entry($sitting);
            $this->assertSame('navigation_error', $failed['reasoncode'], 'the worker\'s code, not http_error');
            $this->assertArrayNotHasKey('primary', $failed['diagnosis']);
            $this->assertSame(500, $failed['diagnosis']['primaryunbound']['status'], 'kept for the diagnosis');
            $this->assertArrayNotHasKey('userid', $failed['diagnosis']['primaryunbound'], 'no account number kept');
            $parts = attempt_history::failure_parts($failed);
            $this->assertSame('', $parts['primary']);
            $this->assertStringContainsString('HTTP 500', $parts['unbound']);
        }
        $this->assertSame(2, $DB->count_records('local_catquizlab_attempt', ['status' => attempt_scheduler::STATUS_QUEUED]));
    }

    /**
     * The worker's own diagnosis cannot name a primary error: it is the server's (#187 AK02).
     *
     * @return void
     */
    public function test_a_primary_error_sent_by_the_worker_is_ignored(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [, [$sitting]] = $this->run_with_sittings(1);
        job_complete::execute(
            $sitting,
            'failed',
            1000,
            0,
            '[nav:no-continue] Back at the activity, engine attempt 7 was in progress and the page offers none.',
            '{"primary":{"status":403,"exception":{"errorcode":"nopermissions"}}}',
            'w1',
            '',
            $this->exec[$sitting]
        );
        $failed = $this->failed_entry($sitting);
        $this->assertSame('navigation_error', $failed['reasoncode'], 'not permission_denied from the report');
        $this->assertArrayNotHasKey('primary', $failed['diagnosis']);
    }

    /**
     * A failure the worker went on after is not the cause of a later one (#187 AK02, re-audit 08.12.2026): a page served
     * after it closes it; the next failure opens a new one, which is the primary error. The first stays on record as an
     * earlier, recovered failure.
     *
     * @return void
     */
    public function test_a_recovered_failure_is_not_the_cause_of_a_later_one(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [, [$recovered, $again]] = $this->run_with_sittings(2);
        foreach ([$recovered, $again] as $sitting) {
            $user = $this->person_user($sitting);
            request_trace::note_primary($this->line($sitting, 503, null, '/mod/adaptivequiz/view.php?id=7', $user));
            // Neither a file the page loads nor a web service call is the worker going on.
            request_trace::note_primary($this->line($sitting, 200, null, '/theme/image.php/boost/core/1/i/x', $user));
            $this->assertSame(503, request_trace::primary($sitting, 1, $this->e($sitting))['status'], 'still open after an image');
            // A page served: the worker went on.
            request_trace::note_primary($this->line($sitting, 200, null, '/mod/adaptivequiz/attempt.php?attempt=1', $user));
            $this->assertNull(request_trace::primary($sitting, 1, $this->e($sitting)), 'recovered');
        }
        $exception = ['class' => 'required_capability_exception', 'errorcode' => 'nopermissions', 'message' => 'x'];
        request_trace::note_primary($this->line(
            $again,
            200,
            $exception,
            '/mod/adaptivequiz/view.php?id=7',
            $this->person_user($again)
        ));

        $this->report_no_continue($recovered);
        $failed = $this->failed_entry($recovered);
        $this->assertSame('navigation_error', $failed['reasoncode'], 'the 503 was recovered, it is not the cause');
        $this->assertArrayNotHasKey('primary', $failed['diagnosis']);
        $this->assertSame([503, true], [$failed['diagnosis']['earlierfailure']['status'],
            $failed['diagnosis']['earlierfailure']['recovered']]);
        $this->assertStringContainsString('HTTP 503', attempt_history::failure_parts($failed)['earlier']);

        $this->report_no_continue($again);
        $failed = $this->failed_entry($again);
        $this->assertSame('permission_denied', $failed['reasoncode'], 'the failure after the recovery is the cause');
        $this->assertSame('nopermissions', $failed['diagnosis']['primary']['exception']['errorcode']);
        $this->assertSame(503, $failed['diagnosis']['earlierfailure']['status']);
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
                $this->exec[$sitting]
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
        // The failed entry (the history also holds the execution's start, since 2026120900).
        $parts = attempt_history::failure_parts($this->failed_entry($sittings[0]));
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

    /**
     * "The course module is not there" stands only when the run's activity is gone; otherwise the server failed for now
     * and the sitting is tried again (CLARA, 29.12.2026: two runs stopped at once although nothing was missing).
     *
     * @return void
     */
    public function test_a_missing_activity_is_checked_before_a_run_is_stopped_for_it(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->getDataGenerator()->create_course()->id]);
        $run = $generator->create_run();
        $DB->set_field('local_catquizlab_run', 'testcmid', $page->cmid, ['id' => $run->id]);

        $this->assertSame('http_error', reason_catalog::confirmed('invalid_course_module', (int) $run->id));
        $this->assertSame('permission_denied', reason_catalog::confirmed('permission_denied', (int) $run->id));

        \local_catquizlab\local\core_compat::delete_module((int) $page->cmid);
        $this->assertSame('invalid_course_module', reason_catalog::confirmed('invalid_course_module', (int) $run->id));
    }

    /**
     * A failure names the page of the site, not "https:<path>", and stays the same for every sitting.
     *
     * @return void
     */
    public function test_a_failure_names_the_page_that_failed(): void {
        global $CFG;

        $this->assertSame(
            '[nav:http-500] Opening mod/adaptivequiz/view.php answered HTTP 500. Nothing clicked.',
            circuit_breaker::normalise(
                "[nav:http-500] Opening {$CFG->wwwroot}/mod/adaptivequiz/view.php answered HTTP 500. Nothing clicked."
            )
        );
        $this->assertSame('in <path> on line 3', circuit_breaker::normalise('in /var/www/moodle/lib/x.php on line 3'));
    }
}
