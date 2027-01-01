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

/**
 * What became of each request the worker made, as the server saw it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * One line per worker request: status, duration, connection, and the exception behind an error (#110).
 *
 * The web server's access log knows a request's status and, configured for it,
 * its duration and whether the client went away. It does not know why Moodle
 * answered 500: an exception Moodle catches and turns into an error page is
 * logged nowhere unless debugging is on. Six hundred such answers in two
 * experiments left no trace but their status.
 *
 * So the plugin keeps its own line for every request that carries the worker's
 * correlation header — the same as the access log's, and what Moodle saw. In a
 * file, not the database: when a request fails, the database is the first
 * suspect, and the line must not depend on it.
 *
 * Requests without the header — every real user's — are not touched.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_trace {
    /** @var string The header the worker sends with every request of a sitting. */
    public const HEADER_CORRELATION = 'X-CatQuizLab-Correlation';

    /**
     * @var string The header naming the sitting and its execution: "attemptid.execution.executionid" — the try number
     *     and, from 0.7.85 on, the execution's identity (#173, #176), which a reset does not repeat. Two parts from a
     *     worker before 0.7.85: no identity (0), and none is made up.
     */
    public const HEADER_ATTEMPT = 'X-CatQuizLab-Attempt';

    /** @var string The directory under the data root the lines are written to, one file per day. */
    public const DIRECTORY = 'catquizlab/requests';

    /** @var int[] PHP errors that end a request. */
    protected const FATAL = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];

    /** @var bool Whether this request is being traced. */
    protected static bool $active = false;

    /** @var array<mixed> The request as it began: correlation, sitting, method, path. */
    protected static array $request = [];

    /** @var array<mixed>|null The exception Moodle turned into an error page, if any. */
    protected static ?array $exception = null;

    /**
     * Begin tracing, if the request is the worker's: the after_config hook.
     *
     * @param \core\hook\after_config $hook The hook.
     * @return void
     */
    public static function after_config(\core\hook\after_config $hook): void {
        self::begin($_SERVER, $_POST);
    }

    /**
     * Begin tracing a request described by these server variables.
     *
     * @param mixed[] $server The request's server variables.
     * @param mixed[] $post The request's form fields: only a web service call's function name is read from them.
     * @return bool Whether it is traced.
     */
    public static function begin(array $server, array $post = []): bool {
        if (self::$active || (defined('CLI_SCRIPT') && CLI_SCRIPT && !(defined('PHPUNIT_TEST') && PHPUNIT_TEST))) {
            return false;
        }
        $correlation = self::header($server, self::HEADER_CORRELATION);
        if ($correlation === '' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $correlation)) {
            return false;
        }
        $attempt = self::header($server, self::HEADER_ATTEMPT);
        [$attemptid, $execution, $executionid] = array_slice(array_map('intval', explode('.', $attempt . '.0.0')), 0, 3)
            + [0, 0, 0];

        self::$active = true;
        self::$exception = null;
        self::$request = [
            'correlationid' => $correlation,
            'attemptid' => $attemptid,
            'execution' => $execution,
            'executionid' => $executionid,
            'method' => (string) ($server['REQUEST_METHOD'] ?? ''),
            'path' => self::redact_uri((string) ($server['REQUEST_URI'] ?? '')),
            // A web service call by its function, so that each is measured apart (#183 AK04, #177): its name only.
            'wsfunction' => self::wsfunction($post),
            'started' => (float) ($server['REQUEST_TIME_FLOAT'] ?? microtime(true)),
        ];
        // Every entry this request leaves carries the worker's id (#107, #110).
        debug_trace::continue_correlation($correlation);

        // The exception behind an error page: noted, then handed on unchanged
        // to the handler Moodle installed, which renders the page as before.
        $previous = set_exception_handler(null);
        set_exception_handler(static function (\Throwable $e) use ($previous): void {
            self::$exception = self::describe($e);
            if (is_callable($previous)) {
                $previous($e);
            } else {
                throw $e;
            }
        });
        register_shutdown_function([self::class, 'finish']);
        self::test_fault($server);

        return true;
    }

    /** @var string The header with which a test's worker asks for a server error (#187 DoD01/DoD02). */
    public const HEADER_FAULT = 'X-CatQuizLab-Fault';

    /**
     * A server error a test asked for, before the request does anything (#187 DoD01/DoD02): only on a site configured
     * as a test site ($CFG->local_catquizlab_testfaults), only for a request of a worker's sitting, and only with the
     * header — an HTTP 500 with an exception, which the line of the request keeps as its primary error. Nothing else of
     * the site is touched: the request ends before Moodle reads the session or the page runs.
     *
     * @param mixed[] $server The request's server variables.
     * @return void
     * @throws \moodle_exception When asked for.
     */
    protected static function test_fault(array $server): void {
        global $CFG;

        if (empty($CFG->local_catquizlab_testfaults) || self::header($server, self::HEADER_FAULT) !== 'servererror') {
            return;
        }
        if (!headers_sent()) {
            http_response_code(500);
        }
        throw new \moodle_exception('testfault', 'local_catquizlab', '', 'servererror');
    }

    /**
     * Note an exception Moodle handled without its exception handler — a web service's, for instance.
     *
     * @param \Throwable $e The exception.
     * @return void
     */
    public static function note_exception(\Throwable $e): void {
        if (self::$active) {
            self::$exception = self::describe($e);
        }
    }

    /**
     * Write the request's line: at shutdown, after Moodle has answered.
     *
     * @return void
     */
    public static function finish(): void {
        if (!self::$active) {
            return;
        }
        self::$active = false;
        try {
            // At shutdown the database may be gone already: read, not assumed.
            $db = $GLOBALS['DB'] ?? null;
            $status = http_response_code();
            $line = self::record(
                self::$request,
                is_int($status) && $status !== 0 ? $status : 200,
                microtime(true),
                connection_status(),
                memory_get_peak_usage(true),
                self::$exception,
                error_get_last(),
                self::process_figures($db instanceof \moodle_database ? (int) $db->perf_get_queries() : null)
                    + self::edge_figures()
            );
            self::write($line);
            // Who made the request, for the primary error only (#187 AK02): its account binds it to the sitting's
            // person or the worker, so that a request anybody could send with the headers decides nothing. Not in the
            // day's file.
            $user = $GLOBALS['USER'] ?? null;
            self::note_primary($line + ['userid' => is_object($user) ? (int) ($user->id ?? 0) : 0]);
        } catch (\Throwable $e) {
            // A line that cannot be written must not become a second failure.
            $e = null;
        }
    }

    /**
     * The line for a request — kept apart from finish() so that it can be tested.
     *
     * @param mixed[] $request The request as it began.
     * @param int $status The HTTP status sent.
     * @param float $now The time it ended.
     * @param int $connection connection_status(): 0 normal, 1 aborted by the client, 2 timed out.
     * @param int $peakbytes Peak memory.
     * @param mixed[]|null $exception The exception behind an error page.
     * @param mixed[]|null $lasterror error_get_last().
     * @param mixed[] $process What else was measured of the request (#132, #110, #164): queries, rssmb, hwmmb, dbms, dbreads,
     *     dbwrites, lockwaitms, lockheldms — each optional.
     * @return array<mixed>
     */
    public static function record(
        array $request,
        int $status,
        float $now,
        int $connection,
        int $peakbytes,
        ?array $exception,
        ?array $lasterror,
        array $process = []
    ): array {
        $fatal = null;
        if ($lasterror !== null && in_array((int) ($lasterror['type'] ?? 0), self::FATAL, true)) {
            $fatal = [
                'message' => self::redact_text((string) $lasterror['message']),
                'file' => (string) ($lasterror['file'] ?? ''),
                'line' => (int) ($lasterror['line'] ?? 0),
            ];
        }
        // As the access log's %X: what became of the connection.
        $states = [];
        if ($connection & CONNECTION_ABORTED) {
            $states[] = 'aborted';
        }
        if ($connection & CONNECTION_TIMEOUT) {
            $states[] = 'timeout';
        }

        return [
            'time' => gmdate('Y-m-d\TH:i:s', (int) $request['started'])
                . sprintf('.%03dZ', (int) (fmod($request['started'], 1) * 1000)),
            'correlationid' => (string) $request['correlationid'],
            'attemptid' => (int) $request['attemptid'],
            'execution' => (int) $request['execution'],
            'executionid' => (int) ($request['executionid'] ?? 0),
            'method' => (string) $request['method'],
            'path' => (string) $request['path'],
            'wsfunction' => (string) ($request['wsfunction'] ?? ''),
            'status' => $status,
            'durationms' => (int) round(1000 * max(0.0, $now - (float) $request['started'])),
            'connection' => $states === [] ? 'normal' : implode('+', $states),
            'peakmb' => round($peakbytes / 1048576, 1),
            // The limit this request ran under, as PHP had it (#132): a peak means little without its ceiling, and the
            // web server's limit is not the command line's.
            'memorylimit' => (string) ini_get('memory_limit'),
            // Its time limit and the server API it ran under (#110: the web server's limits, as the request had them).
            'maxexecution' => (int) ini_get('max_execution_time'),
            'sapi' => PHP_SAPI,
            'pid' => (int) getmypid(),
        ] + array_intersect_key($process, array_flip(['queries', 'rssmb', 'hwmmb', 'dbms', 'dbreads', 'dbwrites',
            'lockwaitms', 'lockheldms'])) + [
            'exception' => $exception,
            'fatal' => $fatal,
        ];
    }

    /**
     * The database queries of the request and the memory of the process that served it, at its end (#132, #110).
     *
     * rssmb is what the process holds now; hwmmb the most it ever held — under Apache's prefork or mod_php one
     * process serves many requests, so hwmmb is the process's, not this request's: the request's own is peakmb.
     *
     * @param int|null $queries The request's database queries, if known.
     * @return array<mixed> queries, rssmb, hwmmb — those that could be read.
     */
    public static function process_figures(?int $queries): array {
        $out = $queries === null ? [] : ['queries' => $queries];
        // Not with @: a suppressed warning still replaces error_get_last(), which the shutdown handlers read for a fatal.
        $path = '/proc/self/status';
        $status = is_file($path) && is_readable($path) ? file_get_contents($path, false, null, 0, 8192) : false;
        if (is_string($status)) {
            foreach (['rssmb' => 'VmRSS', 'hwmmb' => 'VmHWM'] as $name => $key) {
                if (preg_match('/^' . $key . ':\s+(\d+) kB/m', $status, $m)) {
                    $out[$name] = round((int) $m[1] / 1024, 1);
                }
            }
        }

        return $out;
    }

    /**
     * What the request spent in the database and on the session lock, read at its edge (#164 AK02): Moodle's own
     * counters, measured whatever the engine traces — the time of every query of the request summed by the database
     * layer (moodle_database::perf_get_queries_time()), its reads and writes, and how long it waited for the session
     * lock and held it ($PERF->sessionlock). At shutdown, after Moodle has closed the session.
     *
     * @return array<mixed> dbms, dbreads, dbwrites, lockwaitms, lockheldms — those that could be read.
     */
    public static function edge_figures(): array {
        global $PERF;
        $out = [];
        // At shutdown the database may be gone already: read, not assumed.
        $db = $GLOBALS['DB'] ?? null;
        if ($db instanceof \moodle_database) {
            $out['dbms'] = round(1000 * (float) $db->perf_get_queries_time(), 3);
            $out['dbreads'] = (int) $db->perf_get_reads();
            $out['dbwrites'] = (int) $db->perf_get_writes();
        }
        $lock = isset($PERF) && is_object($PERF) ? (array) ($PERF->sessionlock ?? []) : [];
        if (isset($lock['wait']) && is_numeric($lock['wait'])) {
            $out['lockwaitms'] = round(1000 * (float) $lock['wait'], 3);
        }
        if (isset($lock['held']) && is_numeric($lock['held'])) {
            $out['lockheldms'] = round(1000 * (float) $lock['held'], 3);
        }
        return $out;
    }

    /**
     * Describe an exception: class, message, Moodle's error code and debug info, where it was thrown.
     *
     * @param \Throwable $e The exception.
     * @return array<mixed>
     */
    public static function describe(\Throwable $e): array {
        global $CFG;

        $root = isset($CFG->dirroot) ? rtrim((string) $CFG->dirroot, '/') . '/' : '';
        $strip = static fn(string $path): string =>
            $root !== '' && strpos($path, $root) === 0 ? substr($path, strlen($root)) : $path;
        $out = [
            'class' => get_class($e),
            'message' => self::redact_text($e->getMessage()),
            'errorcode' => $e instanceof \moodle_exception ? (string) $e->errorcode : '',
            'debuginfo' => $e instanceof \moodle_exception ? self::redact_text((string) $e->debuginfo) : '',
            'file' => $strip($e->getFile()),
            'line' => $e->getLine(),
        ];
        // The first frames: where in Moodle, the engine or the plugin it happened.
        $frames = [];
        foreach (array_slice($e->getTrace(), 0, 8) as $frame) {
            $frames[] = (isset($frame['file']) ? $strip($frame['file']) . ':' . ($frame['line'] ?? 0) : '?')
                . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
        }
        $out['trace'] = $frames;
        if ($e->getPrevious() !== null) {
            $out['previous'] = get_class($e->getPrevious()) . ': ' . self::redact_text($e->getPrevious()->getMessage());
        }

        return $out;
    }

    /**
     * Append a line to the day's file.
     *
     * @param mixed[] $line The line.
     * @return void
     */
    public static function write(array $line): void {
        global $CFG;

        $dir = $CFG->dataroot . '/' . self::DIRECTORY;
        if (!is_dir($dir) && !@mkdir($dir, $CFG->directorypermissions ?? 02777, true) && !is_dir($dir)) {
            return;
        }
        $file = $dir . '/' . substr((string) $line['time'], 0, 10) . '.jsonl';
        @file_put_contents(
            $file,
            json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
            FILE_APPEND | LOCK_EX
        );
    }

    /** @var string The directory, under DIRECTORY, of each execution's failed requests (#187 AK02/AK05). */
    public const PRIMARY = 'primary';

    /** @var string The name prefix, in PRIMARY, of an execution's open failure: the first since its last page (#187). */
    public const OPEN = 'open-';

    /**
     * @var string The name prefix, in PRIMARY, of a failed request carrying the execution's headers but made by an account
     *     that is neither the sitting's person nor a worker (0.8.0, re-audit 0.7.99): kept to be read, never the primary
     *     error and never a recovery.
     */
    public const UNBOUND = 'unbound-';

    /**
     * Keep an execution's failed requests apart from the day's file (#187 AK02/AK05): an HTTP error, an exception behind
     * the page or a fatal error. Its worker reports what it saw after it — a missing control, a page that was not the one
     * it asked for —, the follow-up error; the primary one is read when the failure is reported, by the sitting and its
     * execution, without scanning the day's file.
     *
     * Two of them (re-audit 08.12.2026): the execution's first failed request, kept for the record, and its open one —
     * the first failed request since the execution's last page that was served. A page served after a failure means the
     * worker went on: that failure was recovered and caused nothing that follows, its open file goes; a failure after it
     * opens the next. What failed after the open one follows from it. No token, no answer, no person: the line is
     * redacted as the day's file is; the account that made the request is kept as its number only.
     *
     * Bound when written, not only when read (0.8.0, re-audit 0.7.99; the execution from 2026120900): the correlation headers
     * are the client's to set, so only a request of the sitting's active execution — its identity, its try number and
     * the correlation id its claim gave, as the server recorded them — made by the sitting's person, or a web service
     * call of an account with the worker capability, opens a failure, writes the first one or recovers the open one
     * (bound()). Anything else is kept apart (UNBOUND) and decides nothing: it cannot take the first writer's place, and
     * a page served to it closes nothing. A recovery is confirmed, not assumed (2026120900): only a page begun after the open
     * failure had ended closes it.
     *
     * @param mixed[] $line A line as record() made it, with the requesting account's userid.
     * @return bool Whether a failure was kept (the first, or an open one).
     */
    public static function note_primary(array $line): bool {
        global $CFG;

        $status = (int) ($line['status'] ?? 0);
        $path = (string) ($line['path'] ?? '');
        // A 4xx of a page, not of a file the page loads (an icon, a theme's image or script): those do not fail a sitting.
        $page = !preg_match('#/(pluginfile\.php|draftfile\.php|theme/|lib/)#', $path);
        $failed = $status >= 500 || ($status >= 400 && $page) || !empty($line['exception']) || !empty($line['fatal']);
        $attemptid = (int) ($line['attemptid'] ?? 0);
        if ($attemptid <= 0) {
            return false;
        }
        $dir = $CFG->dataroot . '/' . self::DIRECTORY . '/' . self::PRIMARY;
        $name = self::primary_name($attemptid, (int) ($line['execution'] ?? 0), (int) ($line['executionid'] ?? 0));
        if (!$failed) {
            // A page served — not a file it loads, not a web service or AJAX call, which are no navigation — recovers
            // the open failure: the worker went on after it. Only a page of a bound account (the database is read only
            // when there is an open failure to close).
            $navigation = $page && $status > 0 && $status < 400 && (string) ($line['wsfunction'] ?? '') === ''
                && !preg_match('#^/(webservice/|lib/ajax/)#', $path);
            $openfile = $dir . '/' . self::OPEN . $name;
            if ($navigation && file_exists($openfile) && self::bound($line)) {
                // Confirmed, not assumed (2026120900, #187 AK02/AK04, re-audit 0.8.0): only a page of the same execution that
                // began after the open failure had ended follows from it. A page already under way when the failure
                // was answered — the worker's next request in parallel, a page the browser loads on its own — says
                // nothing about whether the worker went on, and leaves the failure open.
                $open = self::read_primary(self::OPEN . $name);
                $ended = $open === null ? null : self::ended_ms($open);
                $began = self::time_ms((string) ($line['time'] ?? ''));
                if ($ended !== null && $began >= $ended) {
                    @unlink($openfile);
                }
            }

            return false;
        }
        if (!is_dir($dir) && !@mkdir($dir, $CFG->directorypermissions ?? 02777, true) && !is_dir($dir)) {
            return false;
        }
        $kept = array_intersect_key($line, array_flip(['time', 'correlationid', 'attemptid', 'execution', 'executionid',
            'method', 'path', 'wsfunction', 'status', 'durationms', 'connection', 'peakmb', 'memorylimit', 'maxexecution',
            'userid']));
        $exception = (array) ($line['exception'] ?? []);
        $kept['exception'] = $exception === [] ? null : array_intersect_key($exception, array_flip(['class', 'errorcode',
            'message', 'file', 'line', 'previous']));
        $kept['fatal'] = $line['fatal'] ?? null;
        $json = (string) json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!self::bound($line)) {
            return self::write_once($dir . '/' . self::UNBOUND . $name, $json);
        }
        $open = self::write_once($dir . '/' . self::OPEN . $name, $json);
        $first = self::write_once($dir . '/' . $name, $json);

        return $open || $first;
    }

    /**
     * Whether a request belongs to the sitting's active execution and was made by an account the failure may be bound
     * to (0.8.0, #187 AK02/AK04; the execution from 2026120900, re-audit 0.8.0). The request's headers are the client's to
     * set, so each part is checked against the server's own record, the execution's start (attempt_history STARTED, its
     * row id the execution's identity):
     *
     * - the execution named is the sitting's active one (local_catquizlab_attempt.executionid), and its start is of
     *   this sitting with this try number;
     * - the correlation id is the one the claim gave this execution (and only its worker): a request of another
     *   execution — an earlier one of the same account, another worker with the worker capability — does not carry it;
     * - the account is the sitting's person, or, for a web service call, one with the worker capability.
     *
     * Unknown is not bound: no account, no execution identity (a worker before 0.7.85), a sitting, start or person
     * that cannot be read, a database that is gone at shutdown. What is not bound is kept apart, for diagnosis only.
     *
     * @param mixed[] $line A line as record() made it, with the requesting account's userid.
     * @return bool
     */
    protected static function bound(array $line): bool {
        global $DB;

        $attemptid = (int) ($line['attemptid'] ?? 0);
        $executionid = (int) ($line['executionid'] ?? 0);
        $userid = (int) ($line['userid'] ?? 0);
        $wsfunction = (string) ($line['wsfunction'] ?? '');
        if ($attemptid <= 0 || $executionid <= 0 || $userid <= 0 || !($DB instanceof \moodle_database)) {
            return false;
        }
        try {
            $row = $DB->get_record_sql(
                'SELECT a.executionid, p.moodleuserid, l.attemptid AS startattempt, l.tryno, l.outcome, l.correlationid
                   FROM {local_catquizlab_attempt} a
              LEFT JOIN {local_catquizlab_person} p ON p.id = a.personid
              LEFT JOIN {local_catquizlab_attemptlog} l ON l.id = a.executionid
                  WHERE a.id = :id',
                ['id' => $attemptid]
            );
            if (
                !$row || (int) $row->executionid !== $executionid || (int) $row->startattempt !== $attemptid
                || (string) $row->outcome !== attempt_history::STARTED
                || (int) $row->tryno !== (int) ($line['execution'] ?? -1)
                || (string) $row->correlationid === ''
                || !hash_equals((string) $row->correlationid, (string) ($line['correlationid'] ?? ''))
            ) {
                return false;
            }
            if ((int) $row->moodleuserid > 0 && (int) $row->moodleuserid === $userid) {
                return true;
            }

            return $wsfunction !== '' && has_capability('local/catquizlab:worker', \context_system::instance(), $userid);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * When a kept request ended, in milliseconds: its start and its duration; null when its start cannot be read.
     *
     * @param mixed[] $line A kept line.
     * @return int|null
     */
    protected static function ended_ms(array $line): ?int {
        $time = (string) ($line['time'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $time)) {
            return null;
        }

        return self::time_ms($time) + max(0, (int) ($line['durationms'] ?? 0));
    }

    /**
     * A failed request carrying the execution's headers made by an account it is not bound to (0.8.0): informative only.
     *
     * @param int $attemptid The sitting.
     * @param int $execution Its try number.
     * @param int $executionid The execution's identity.
     * @return array<mixed>|null
     */
    public static function unbound(int $attemptid, int $execution, int $executionid): ?array {
        return self::read_primary(self::UNBOUND . self::primary_name($attemptid, $execution, $executionid));
    }

    /**
     * Write a file that does not exist yet; one that does is left as it is (mode "x": the first writer wins).
     *
     * @param string $file The file.
     * @param string $content Its content.
     * @return bool Whether it was written.
     */
    protected static function write_once(string $file, string $content): bool {
        $handle = @fopen($file, 'x');
        if ($handle === false) {
            return false;
        }
        fwrite($handle, $content);
        fclose($handle);

        return true;
    }

    /**
     * The open failure of an execution (#187 AK02): its first failed request since the last page served to it, as
     * note_primary() kept it — the failure what the worker reports followed from, if any. Null when none is open: none
     * failed, the worker went on after each (recovered), or none was traced.
     *
     * @param int $attemptid The sitting.
     * @param int $execution Its try number.
     * @param int $executionid The execution's identity (0 from workers before 0.7.85).
     * @return array<mixed>|null
     */
    public static function primary(int $attemptid, int $execution, int $executionid): ?array {
        return self::read_primary(self::OPEN . self::primary_name($attemptid, $execution, $executionid));
    }

    /**
     * The first failed request of an execution, whether or not the worker went on after it (for the record: an earlier
     * failure it recovered from is not the cause of a later one).
     *
     * @param int $attemptid The sitting.
     * @param int $execution Its try number.
     * @param int $executionid The execution's identity.
     * @return array<mixed>|null
     */
    public static function first_failure(int $attemptid, int $execution, int $executionid): ?array {
        return self::read_primary(self::primary_name($attemptid, $execution, $executionid));
    }

    /**
     * A kept failure.
     *
     * @param string $name Its file name in PRIMARY.
     * @return array<mixed>|null
     */
    protected static function read_primary(string $name): ?array {
        global $CFG;

        $file = $CFG->dataroot . '/' . self::DIRECTORY . '/' . self::PRIMARY . '/' . $name;
        if (!is_readable($file)) {
            return null;
        }
        $line = json_decode((string) @file_get_contents($file, false, null, 0, 65536), true);

        return is_array($line) ? $line : null;
    }

    /**
     * The file name of an execution's primary failure.
     *
     * @param int $attemptid The sitting.
     * @param int $execution Its try number.
     * @param int $executionid The execution's identity.
     * @return string
     */
    protected static function primary_name(int $attemptid, int $execution, int $executionid): string {
        return $attemptid . '.' . $execution . '.' . $executionid . '.json';
    }

    /** @var int The most lines read() hands back: the newest, the rest stays on disk (#132). */
    public const READ_LIMIT = 5000;

    /**
     * The lines of the days from $from to $until, oldest first — at most the newest $limit of them.
     *
     * Bounded (#132): a day of a load test is several hundred thousand lines,
     * and holding them all as arrays ran PHP out of memory on the logs page.
     * Whoever needs more walks each() and keeps what it needs.
     *
     * @param int $from Unix time.
     * @param int $until Unix time.
     * @param int $limit The most lines to keep, newest; 0 for READ_LIMIT.
     * @return array<array<mixed>>
     */
    public static function read(int $from, int $until, int $limit = 0): array {
        $limit = $limit > 0 ? $limit : self::READ_LIMIT;
        $kept = [];
        foreach (self::each($from, $until) as $line) {
            $kept[] = $line;
            // Trimmed in batches by position in the file (the order the requests
            // ended in), with a margin of $limit for a long request that began
            // before shorter ones it ended after.
            if (count($kept) >= 4 * $limit) {
                $kept = array_slice($kept, -2 * $limit);
            }
        }
        usort($kept, static fn(array $a, array $b): int => $a['unixms'] <=> $b['unixms']);

        return array_slice($kept, -$limit);
    }

    /** @var int How many bytes of trace files one view reads at most, from the newest back (#132). */
    public const SCAN_BYTES = 256 * 1048576;

    /**
     * Which parts of which day files a read of $from to $until covers, newest first within the byte budget (#132).
     *
     * The budget is spent from the end: the newest day file first, back to
     * the oldest. A file that does not fit any more is read from an offset —
     * its newest part — and older files are skipped. What was left out is
     * said, not hidden: 'skippedbytes' is the part of the window not read.
     *
     * @param int $from Unix time.
     * @param int $until Unix time.
     * @param int $maxbytes The budget; 0 for no limit.
     * @return array<mixed> files (list of [path, offset], oldest first), bytes (to read), skippedbytes (left out).
     */
    public static function scan_plan(int $from, int $until, int $maxbytes = 0): array {
        global $CFG;

        $plan = ['files' => [], 'bytes' => 0, 'skippedbytes' => 0];
        $dir = $CFG->dataroot . '/' . self::DIRECTORY;
        if (!is_dir($dir)) {
            return $plan;
        }
        $days = [];
        $first = strtotime(gmdate('Y-m-d', $from) . ' 00:00:00 UTC');
        if ($first === false) {
            return $plan;
        }
        for ($day = $first; $day <= $until; $day += 86400) {
            $file = $dir . '/' . gmdate('Y-m-d', $day) . '.jsonl';
            if (is_readable($file)) {
                $days[] = $file;
            }
        }
        $budget = $maxbytes > 0 ? $maxbytes : PHP_INT_MAX;
        foreach (array_reverse($days) as $file) {
            $size = (int) @filesize($file);
            if ($budget <= 0) {
                $plan['skippedbytes'] += $size;
                continue;
            }
            $offset = max(0, $size - $budget);
            $plan['skippedbytes'] += $offset;
            $plan['bytes'] += $size - $offset;
            $budget -= $size - $offset;
            array_unshift($plan['files'], [$file, $offset]);
        }

        return $plan;
    }

    /**
     * The lines of the days from $from to $until, one at a time, in the order they were written.
     *
     * Streamed (#132): one line in memory at a time, and a line outside the
     * window is passed over on its time stamp without being decoded — the
     * time is the first field of every line record() writes.
     *
     * @param int $from Unix time.
     * @param int $until Unix time.
     * @param mixed[]|null $plan A scan_plan() for the same window; the whole window when not given.
     * @return \Generator<array<mixed>> Each line, with 'unixms' added.
     */
    public static function each(int $from, int $until, ?array $plan = null): \Generator {
        $plan ??= self::scan_plan($from, $until);
        $lower = $from * 1000;
        $upper = ($until + 1) * 1000;
        foreach ($plan['files'] as [$file, $offset]) {
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                continue;
            }
            try {
                if ($offset > 0) {
                    fseek($handle, $offset);
                    // The rest of a line cut in two by the offset.
                    fgets($handle);
                }
                while (($raw = fgets($handle)) !== false) {
                    $ms = self::stamp_ms($raw);
                    if ($ms !== null && ($ms < $lower || $ms > $upper)) {
                        continue;
                    }
                    $line = json_decode($raw, true);
                    if (!is_array($line) || !isset($line['time'])) {
                        continue;
                    }
                    $line['unixms'] = $ms ?? self::time_ms((string) $line['time']);
                    if ($line['unixms'] < $lower || $line['unixms'] > $upper) {
                        continue;
                    }
                    yield $line;
                }
            } finally {
                fclose($handle);
            }
        }
    }

    /**
     * The time of a raw line from its leading field, without decoding it.
     *
     * @param string $raw A line as written: {"time":"2026-10-12T08:15:00.123Z",...
     * @return int|null Milliseconds, or null when the line does not begin that way.
     */
    protected static function stamp_ms(string $raw): ?int {
        if (strncmp($raw, '{"time":"', 9) !== 0 || strlen($raw) < 33 || $raw[32] !== 'Z') {
            return null;
        }

        return self::time_ms(substr($raw, 9, 24));
    }

    /**
     * Milliseconds since the epoch of a time as record() writes it.
     *
     * @param string $time 2026-10-12T08:15:00.123Z
     * @return int
     */
    protected static function time_ms(string $time): int {
        // Consecutive lines mostly share their second; strtotime() was most of
        // the time a large day file took to read.
        static $second = '';
        static $unix = 0;
        $prefix = substr($time, 0, 19);
        if ($prefix !== $second) {
            $second = $prefix;
            $unix = (int) strtotime($prefix . ' UTC');
        }

        return $unix * 1000 + (int) substr($time, 20, 3);
    }

    /**
     * Remove the files older than so many days.
     *
     * @param int $days Days to keep.
     * @return int Files removed.
     */
    public static function purge_older_than(int $days): int {
        global $CFG;

        $dir = $CFG->dataroot . '/' . self::DIRECTORY;
        $removed = 0;
        $limit = gmdate('Y-m-d', time() - max(1, $days) * 86400);
        foreach (paths::glob($dir . '/*.jsonl') as $file) {
            if (basename($file, '.jsonl') < $limit && @unlink($file)) {
                $removed++;
            }
        }
        // The primary failures with them (#187): kept as long as the day's lines they come from.
        $before = time() - max(1, $days) * 86400;
        foreach (paths::glob($dir . '/' . self::PRIMARY . '/*.json') as $file) {
            if ((int) @filemtime($file) < $before && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * A header's value from the server variables.
     *
     * @param mixed[] $server The server variables.
     * @param string $name The header.
     * @return string
     */
    protected static function header(array $server, string $name): string {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));

        return trim((string) ($server[$key] ?? ''));
    }

    /**
     * The web service function a request calls, '' for none (a name of lower-case letters, digits and underscores).
     *
     * @param mixed[] $post The request's form fields.
     * @return string
     */
    public static function wsfunction(array $post): string {
        $name = $post['wsfunction'] ?? '';

        return is_string($name) && preg_match('/^[a-z][a-z0-9_]{0,99}$/', $name) ? $name : '';
    }

    /**
     * A URI without the secrets it may carry.
     *
     * @param string $uri The URI.
     * @return string
     */
    public static function redact_uri(string $uri): string {
        // One rule for every log (#149): encoded, repeated and array names too, and no fragment, no control characters.
        return log_redactor::redact_uri($uri);
    }

    /**
     * Text without the secrets it may carry.
     *
     * @param string $text The text.
     * @return string
     */
    protected static function redact_text(string $text): string {
        return attempt_history::redact($text);
    }

    /**
     * Forget the request — for tests.
     *
     * @return void
     */
    public static function reset(): void {
        self::$active = false;
        self::$request = [];
        self::$exception = null;
    }
}
