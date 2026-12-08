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

namespace local_catquizlab\local;

/**
 * What happened, in order, from every source at once.
 *
 * This plugin records in four places: the debug trace, the per-run execution
 * log, Moodle's task table and the worker logs on disk. Each is correct and
 * none is complete, so answering "what happened" meant reading all four and
 * merging them by hand — which is why people asked here rather than looking.
 *
 * One chronological list, filterable, and formatted so a person can select the
 * filtered part and paste it into a support thread without editing it. That
 * last part is not decoration: a log somebody has to reformat before sending is
 * a log that arrives incomplete.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class log_view {
    /** @var int How many lines to show at once. */
    public const PAGE = 500;

    /** @var int Rows each database source reads at least, newest first (#132). */
    public const SOURCE_ROWS = 2000;

    /** @var int The furthest back a reader can page: so many pages of PAGE lines (#132). */
    public const MAX_PAGES = 20;

    /**
     * The merged log.
     *
     * @param array<mixed> $filter since, until, channel, experimentid, runid, attemptid, workerid, search.
     * @param int $limit How many lines.
     * @return array<array<mixed>>
     */
    public static function lines(array $filter = [], int $limit = self::PAGE): array {
        return self::window($filter, $limit, 0)['lines'];
    }

    /**
     * One page of the merged log: the newest $limit lines, or the $limit before them, and so on (#132).
     *
     * Bounded at every step. Each source applies the whole filter line by
     * line and keeps only its newest ($page + 1) × $limit lines, so neither a
     * day of request traces nor a busy debug table is ever held in memory as a
     * whole; the newest lines of the merged log are always among the newest of
     * each source, so nothing that belongs on the page is lost.
     *
     * @param array<mixed> $filter As for lines().
     * @param int $limit Lines per page.
     * @param int $page 0 for the newest page, 1 for the one before it, …
     * @return array<mixed> lines (array[]), page, limit, hasolder, hasnewer, scan (what was read, how long, how much memory).
     */
    public static function window(array $filter = [], int $limit = self::PAGE, int $page = 0): array {
        $started = microtime(true);
        $scan = null;
        $limit = max(1, $limit);
        $page = max(0, min(self::MAX_PAGES - 1, $page));
        // One more than the page needs: whether there is anything older.
        $keep = $limit * ($page + 1) + 1;

        $lines = [];
        // Lifecycle only (#176): the sittings' and runs' own records, whatever the number of requests beside them.
        $sources = !empty($filter['lifecycleonly'])
            ? [self::from_runlog($filter, $keep), self::from_attemptlog($filter, $keep)]
            : [
                self::from_debug($filter, $keep),
                self::from_runlog($filter, $keep),
                self::from_attemptlog($filter, $keep),
                self::from_tasks($filter),
                self::from_dispatch($filter),
                self::from_requests($filter, $keep, $scan),
            ];
        foreach ($sources as $source) {
            $matching = array_values(array_filter($source, static fn(array $line): bool => self::matches($line, $filter)));
            $lines = array_merge($lines, self::newest($matching, $keep));
        }

        $lines = self::newest($lines, $keep);
        $hasolder = count($lines) > $limit * ($page + 1);
        $end = count($lines) - $limit * $page;
        $lines = $end > 0 ? array_slice($lines, max(0, $end - $limit), min($limit, $end)) : [];

        foreach ($lines as &$line) {
            $line['stamp'] = self::stamp($line);
            // Shown, copied, downloaded: never a token, a session key or a password (#131).
            $line['text'] = self::redact((string) $line['text']);
        }
        unset($line);

        if (!empty($filter['newestfirst'])) {
            $lines = array_reverse($lines);
        }

        return [
            'lines' => $lines,
            'page' => $page,
            'limit' => $limit,
            'hasolder' => $hasolder && $page + 1 < self::MAX_PAGES,
            'hasnewer' => $page > 0,
            // What it took, for the page and the exports (#132 LOG-MEM-003): no request contents.
            'scan' => [
                'requestlines' => (int) ($scan['lines'] ?? 0),
                'requestbytes' => (int) ($scan['bytes'] ?? 0),
                'skippedbytes' => (int) ($scan['skippedbytes'] ?? 0),
                'partial' => (bool) ($scan['partial'] ?? false),
                'seconds' => round(microtime(true) - $started, 3),
                'peakmb' => round(memory_get_peak_usage() / 1048576, 1),
            ],
        ];
    }

    /**
     * The newest so many lines, oldest first.
     *
     * Newest last: a log is read downwards, and a person pasting the tail of
     * it wants the end to be the end.
     *
     * @param array<array<mixed>> $lines Lines in any order.
     * @param int $keep How many.
     * @return array<array<mixed>>
     */
    protected static function newest(array $lines, int $keep): array {
        usort($lines, static function (array $a, array $b): int {
            // Milliseconds first: two entries of the same second used to keep
            // only the order their sources happened to be merged in.
            // The source last: the same ms and seq in two sources used to
            // leave their order to the merge (#132 LOG-MEM-001·5).
            return $a['ms'] <=> $b['ms'] ?: $a['seq'] <=> $b['seq'] ?: strcmp($a['source'], $b['source']);
        });

        return count($lines) > $keep ? array_slice($lines, -$keep) : $lines;
    }

    /**
     * The whole filtered selection as one block of text.
     *
     * @param array<mixed> $filter As for lines().
     * @param int $limit How many lines.
     * @return string
     */
    public static function as_text(array $filter = [], int $limit = self::PAGE): string {
        $out = [];
        foreach (self::lines($filter, $limit) as $line) {
            $out[] = $line['stamp'] . '  ' . str_pad($line['source'], 9) . '  ' . $line['text'];
        }

        return implode("\n", $out);
    }

    /** @var int The most lines a download carries. */
    public const EXPORT_LIMIT = 5000;

    /**
     * The filtered selection as a file: text or JSON, saying what it holds (#132 AK 5).
     *
     * A download used to be the newest 5000 lines without a word about it:
     * whether the selection had more, which window it covered and which filter
     * made it was not in the file. Now each file names its filter, time range,
     * line limit, whether it is cut, and what was read to make it.
     *
     * @param array<mixed> $filter As for lines().
     * @param string $format 'txt' or 'json'.
     * @param int $limit The most lines.
     * @return string
     */
    public static function export(array $filter, string $format, int $limit = self::EXPORT_LIMIT): string {
        $window = self::window($filter, $limit, 0);
        $meta = self::export_metadata($filter, $window);
        if ($format === 'json') {
            return (string) json_encode($meta + ['lines' => $window['lines']], JSON_PRETTY_PRINT
                | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $out = [];
        foreach ($meta as $key => $value) {
            $out[] = '# ' . $key . ': ' . (is_scalar($value) ? var_export($value, true)
                : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        foreach ($window['lines'] as $line) {
            $out[] = $line['stamp'] . '  ' . str_pad($line['source'], 9) . '  ' . $line['text'];
        }

        return implode("\n", $out) . "\n";
    }

    /**
     * What a download holds: filter, time range, limit, truncation, order, what was read.
     *
     * @param array<mixed> $filter The filter.
     * @param array<mixed> $window The window() it was made from.
     * @return array<mixed>
     */
    public static function export_metadata(array $filter, array $window): array {
        $until = (int) ($filter['until'] ?? 0);
        $since = (int) ($filter['since'] ?? 0);

        $first = $window['lines'] === [] ? null : $window['lines'][0];
        $last = $window['lines'] === [] ? null : $window['lines'][count($window['lines']) - 1];
        if (!empty($filter['newestfirst'])) {
            [$first, $last] = [$last, $first];
        }

        return [
            'generated' => date('c'),
            'filter' => array_filter($filter, static fn($value): bool => $value !== '' && $value !== 0 && $value !== null),
            'from' => $since > 0 ? date('c', $since) : null,
            'to' => date('c', $until > 0 ? $until : time()),
            // The same window in UTC, and what the file actually covers (#176): a window asked for is not the window
            // the lines span — a cut file starts later than asked.
            'requested' => ['from' => $since > 0 ? gmdate('Y-m-d\TH:i:s\Z', $since) : null,
                'to' => gmdate('Y-m-d\TH:i:s\Z', $until > 0 ? $until : time())],
            'covered' => ['first' => is_array($first) ? self::utc_ms((int) $first['ms']) : null,
                'last' => is_array($last) ? self::utc_ms((int) $last['ms']) : null],
            'order' => get_string(!empty($filter['newestfirst']) ? 'logs:ordernewest' : 'logs:orderoldest', 'local_catquizlab'),
            // The time zone of the stamps (#131).
            'timezone' => usertimezone(),
            'redacted' => get_string('logs:redactednote', 'local_catquizlab'),
            'limit' => (int) $window['limit'],
            'count' => count($window['lines']),
            // Cut: there are older lines in the selection than the file holds.
            'truncated' => (bool) $window['hasolder'],
            // Not read: the request traces were larger than one view reads.
            'partial' => (bool) $window['scan']['partial'],
            // Everything the filter selects is in the file only when it is neither cut nor partial (#176): "partial"
            // false alone said nothing about the lines the limit left out.
            'complete' => !$window['hasolder'] && !$window['scan']['partial'],
            'scan' => $window['scan'],
        ];
    }

    /**
     * A time in milliseconds as UTC with milliseconds.
     *
     * @param int $ms Epoch milliseconds.
     * @return string
     */
    public static function utc_ms(int $ms): string {
        return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000);
    }

    /**
     * The position of a line in the merged log (#176): milliseconds, then the source's own sequence, then the source.
     *
     * @param array<mixed> $line A line.
     * @return string ms:seq:source
     */
    public static function cursor_of(array $line): string {
        return (int) $line['ms'] . ':' . (int) $line['seq'] . ':' . $line['source'];
    }

    /**
     * Whether a line comes after a cursor in the merged order.
     *
     * @param array<mixed> $line A line.
     * @param array<mixed>|null $cursor [ms, seq, source]; null for the beginning.
     * @return bool
     */
    protected static function after_cursor(array $line, ?array $cursor): bool {
        if ($cursor === null) {
            return true;
        }

        return ((int) $line['ms'] <=> $cursor[0] ?: (int) $line['seq'] <=> $cursor[1]
            ?: strcmp((string) $line['source'], $cursor[2])) > 0;
    }

    /**
     * The lifecycle of the selected sittings and runs, complete, oldest first, streamed (#176 AK3).
     *
     * The records of executions (started, bound, failed, held, requeued, collected …) and of runs, without the
     * requests: whatever their number, they cannot push a lifecycle line out of the file. Both tables are read as
     * record sets in the merged order and handed to $emit one line at a time, so memory does not grow with the
     * selection. A limit ends the file early and says where to go on: the next call with 'after' => nextcursor
     * gives exactly the lines after it — none twice, none left out, also within one millisecond.
     *
     * @param array<mixed> $filter As for lines(); 'after' a cursor (cursor_of()) to start behind.
     * @param callable $emit Called with each line.
     * @param int $limit The most lines; 0 for all.
     * @return array{count: int, nextcursor: ?string, first: ?string, last: ?string}
     */
    public static function stream_lifecycle(array $filter, callable $emit, int $limit = 0): array {
        global $DB;

        $cursor = null;
        if (preg_match('/^(\d+):(\d+):([a-z]+)$/', (string) ($filter['after'] ?? ''), $match)) {
            $cursor = [(int) $match[1], (int) $match[2], $match[3]];
        }
        $since = max((int) ($filter['since'] ?? 0), $cursor ? intdiv($cursor[0], 1000) : 0);
        $until = (int) ($filter['until'] ?? 0);
        // The open sources, by name.
        /** @var array<string, \moodle_recordset> $sources */
        $sources = [];
        foreach (['attempt' => 'local_catquizlab_attemptlog', 'lifecycle' => 'local_catquizlab_runlog'] as $source => $table) {
            if (!empty($filter['channel']) && $filter['channel'] !== $source) {
                continue;
            }
            $where = ['timecreated >= :since'];
            $params = ['since' => $since];
            if ($until > 0) {
                $where[] = 'timecreated <= :until';
                $params['until'] = $until;
            }
            foreach (['runid', 'experimentid'] as $key) {
                if (!empty($filter[$key])) {
                    $where[] = $key === 'runid' ? 'runid = :runid'
                        : 'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = :experimentid)';
                    $params[$key] = (int) $filter[$key];
                }
            }
            if ($source === 'attempt' && !empty($filter['attemptid'])) {
                $where[] = 'attemptid = :attemptid';
                $params['attemptid'] = (int) $filter['attemptid'];
            }
            // The order of the merged log: milliseconds, then id.
            $order = $source === 'attempt' ? 'timecreated ASC, id ASC'
                : 'CASE WHEN timecreatedms > 0 THEN timecreatedms ELSE timecreated * 1000 END ASC, id ASC';
            $sources[$source] = $DB->get_recordset_select($table, implode(' AND ', $where), $params, $order);
        }
        $build = ['attempt' => 'attemptlog_line', 'lifecycle' => 'runlog_line'];
        // The next line of each source, by name.
        /** @var array<string, array<string, mixed>> $heads */
        $heads = [];
        $next = static function (string $source) use (&$sources, &$heads, $build, $cursor, $filter): void {
            $set = $sources[$source];
            while ($set->valid()) {
                $method = $build[$source];
                $line = self::$method($set->current());
                $set->next();
                if (self::after_cursor($line, $cursor) && self::matches($line, $filter)) {
                    $heads[$source] = $line;
                    return;
                }
            }
            unset($heads[$source]);
        };
        foreach (array_keys($sources) as $source) {
            $next($source);
        }

        $count = 0;
        $first = null;
        $last = null;
        $nextcursor = null;
        while ($heads !== []) {
            uasort($heads, static fn(array $a, array $b): int => $a['ms'] <=> $b['ms'] ?: $a['seq'] <=> $b['seq']
                ?: strcmp($a['source'], $b['source']));
            $source = array_key_first($heads);
            $line = $heads[$source];
            if ($limit > 0 && $count >= $limit) {
                // The line written before is there: the limit is at least one.
                $nextcursor = $last === null ? null : self::cursor_of($last);
                break;
            }
            $line['stamp'] = self::stamp($line);
            $line['text'] = self::redact((string) $line['text']);
            $emit($line);
            $count++;
            $first = $first ?? $line;
            $last = $line;
            $next($source);
        }
        foreach ($sources as $set) {
            $set->close();
        }

        return ['count' => $count, 'nextcursor' => $nextcursor,
            'first' => $first !== null ? self::utc_ms((int) $first['ms']) : null,
            'last' => $last !== null ? self::utc_ms((int) $last['ms']) : null];
    }

    /** @var string[] Patterns of secrets a log line must not carry, and what replaces them (#131). */
    protected const REDACTIONS = [
        '/\\b(wstoken|token|sesskey|password|passwd|secret|apikey|api_key|privatetoken)=([^&\\s"\'<>]+)/i' => '$1=[redacted]',
        '/"(wstoken|token|sesskey|password|passwd|secret|apikey|api_key|privatetoken)"\\s*:\\s*"[^"]*"/i' => '"$1":"[redacted]"',
        '/\\b(MoodleSession\\w*)=([^;\\s"\'<>]+)/' => '$1=[redacted]',
        '/\\b(Authorization:\\s*(Bearer|Basic))\\s+\\S+/i' => '$1 [redacted]',
        '/\\b(Cookie:)\\s*[^\\r\\n]+/i' => '$1 [redacted]',
    ];

    /**
     * A line without the secrets it may carry: tokens, session keys, passwords, cookies (#131).
     *
     * @param string $text The line.
     * @return string
     */
    public static function redact(string $text): string {
        $text = (string) preg_replace(array_keys(self::REDACTIONS), array_values(self::REDACTIONS), $text);

        // Then by the one rule of all logs (#149): encoded and array names, keys, e-mail addresses as values.
        return log_redactor::redact_pairs($text);
    }

    /**
     * A line split into what it says and its technical part (JSON or a trace), for folding (#131).
     *
     * @param string $text The line.
     * @return array{0: string, 1: string} The head, and the detail ('' when none).
     */
    public static function split_detail(string $text): array {
        $cut = null;
        foreach ([' {', ' [{', ' Stack trace', ' #0 '] as $marker) {
            $at = strpos($text, $marker);
            if ($at !== false && $at > 0 && ($cut === null || $at < $cut)) {
                $cut = $at;
            }
        }
        if ($cut === null || strlen($text) - $cut < 40) {
            return [$text, ''];
        }

        return [substr($text, 0, $cut), substr($text, $cut + 1)];
    }

    /** @var int A worker request that took this long, in milliseconds, is worth a warning. */
    public const SLOW_REQUEST_MS = 10000;

    /**
     * The worker's requests as the server saw them: status, duration, connection, exception (#110).
     *
     * From files, not the database (request_trace says why), so the time window
     * is applied here: the last two days unless one is given.
     *
     * Streamed and bounded (#132): the whole filter is applied to each line as
     * it is read, and only the newest $keep matching lines are held.
     *
     * @param array<mixed> $filter The filter.
     * @param int $keep How many matching lines to keep, newest.
     * @param array<mixed>|null $scan Filled with what was read: lines, bytes, skipped bytes, partial, seconds.
     * @return array<array<mixed>>
     */
    protected static function from_requests(array $filter, int $keep = self::PAGE, ?array &$scan = null): array {
        global $DB;

        $started = microtime(true);
        $scan = ['lines' => 0, 'bytes' => 0, 'skippedbytes' => 0, 'partial' => false, 'seconds' => 0.0];
        // A channel of their own: filtering by another used to bring every
        // request along, and read the whole day's file for them (#132).
        if (!empty($filter['channel']) && $filter['channel'] !== 'request') {
            return [];
        }

        $until = (int) ($filter['until'] ?? 0) ?: time();
        $since = (int) ($filter['since'] ?? 0) ?: $until - 2 * DAYSECS;
        // The sittings of the run or experiment asked for, read once: a query
        // per line, or per sitting, was what a large trace multiplied (#132 AK 6).
        $allowed = null;
        if (!empty($filter['runid']) || !empty($filter['experimentid'])) {
            $where = [];
            $params = [];
            if (!empty($filter['runid'])) {
                $where[] = 'a.runid = :runid';
                $params['runid'] = (int) $filter['runid'];
            }
            $experimentid = (int) ($filter['experimentid'] ?? 0);
            if ($experimentid !== 0) {
                $where[] = 'r.experimentid = :experimentid';
                $params['experimentid'] = $experimentid;
            }
            $allowed = array_flip(array_map('intval', $DB->get_fieldset_sql(
                'SELECT a.id FROM {local_catquizlab_attempt} a JOIN {local_catquizlab_run} r ON r.id = a.runid WHERE '
                    . implode(' AND ', $where),
                $params
            )));
        }
        $wanted = (int) ($filter['attemptid'] ?? 0);
        // A worker asked for (#176): the executions it started, from their start records, read once. A request carries
        // its sitting and execution, not its worker; the history says who started which execution.
        $byworker = null;
        $worker = trim((string) ($filter['workerid'] ?? ''));
        if ($worker !== '') {
            $byworker = [];
            $startrows = $DB->get_recordset_select('local_catquizlab_attemptlog', 'outcome = :started AND '
                . $DB->sql_like('workerid', ':worker', false), ['started' => attempt_history::STARTED,
                'worker' => '%' . $DB->sql_like_escape($worker) . '%'], '', 'id, attemptid, tryno');
            foreach ($startrows as $row) {
                $byworker[(int) $row->attemptid . '.' . (int) $row->tryno] = true;
                // A request naming the execution's identity is matched by it (#173): the STARTED row is the identity.
                $byworker['#' . (int) $row->id] = true;
            }
            $startrows->close();
        }

        $plan = request_trace::scan_plan($since, $until, request_trace::SCAN_BYTES);
        $scan['bytes'] = $plan['bytes'];
        $scan['skippedbytes'] = $plan['skippedbytes'];
        $scan['partial'] = $plan['skippedbytes'] > 0;
        $lines = [];
        $i = 0;
        foreach (request_trace::each($since, $until, $plan) as $request) {
            $i++;
            $attemptid = (int) ($request['attemptid'] ?? 0);
            if ($wanted > 0 && $wanted !== $attemptid) {
                continue;
            }
            if ($allowed !== null && !isset($allowed[$attemptid])) {
                continue;
            }
            $execution = (int) ($request['execution'] ?? 0);
            $executionid = (int) ($request['executionid'] ?? 0);
            if ($byworker !== null && !isset($byworker[$executionid > 0 ? '#' . $executionid : $attemptid . '.' . $execution])) {
                continue;
            }
            $runid = 0;

            $status = (int) ($request['status'] ?? 0);
            $connection = (string) ($request['connection'] ?? 'normal');
            $exception = $request['exception'] ?? null;
            $fatal = $request['fatal'] ?? null;
            // The words of a line from the language file; the figures and paths as the trace holds them.
            $text = get_string('logline:request', 'local_catquizlab', (object) [
                'method' => (string) ($request['method'] ?? ''), 'path' => (string) ($request['path'] ?? ''),
                'status' => $status, 'seconds' => sprintf('%.1f', ((int) ($request['durationms'] ?? 0)) / 1000),
            ]);
            if ($connection !== 'normal') {
                $text .= get_string('logline:connection', 'local_catquizlab', $connection);
            }
            $text .= get_string('logline:peak', 'local_catquizlab', sprintf('%.1f', (float) ($request['peakmb'] ?? 0)));
            if (is_array($exception)) {
                $text .= get_string('logline:exception', 'local_catquizlab', (object) [
                    'class' => $exception['class'],
                    'code' => $exception['errorcode'] !== '' ? ' [' . $exception['errorcode'] . ']' : '',
                    'message' => $exception['message'],
                    'debug' => $exception['debuginfo'] !== '' ? ' (' . $exception['debuginfo'] . ')' : '',
                    'file' => $exception['file'], 'line' => $exception['line'],
                ]);
            }
            if (is_array($fatal)) {
                $text .= get_string('logline:fatal', 'local_catquizlab', (object) [
                    'message' => $fatal['message'], 'file' => $fatal['file'], 'line' => $fatal['line'],
                ]);
            }
            $failed = $status >= 500 || is_array($exception) || is_array($fatal) || $connection !== 'normal';
            $slow = (int) ($request['durationms'] ?? 0) >= self::SLOW_REQUEST_MS || $status >= 400;
            $ms = (int) $request['unixms'];
            $line = self::line(intdiv($ms, 1000), $i, 'request', $text, [
                'ms' => $ms,
                'runid' => $runid,
                'attemptid' => $attemptid,
                'execution' => $execution,
                'executionid' => $executionid,
                // Matched by its execution above, not by this field: it is filled in below for the lines kept.
                'workerid' => $worker,
                'correlationid' => (string) ($request['correlationid'] ?? ''),
                'failed' => $failed,
                'severity' => $failed ? self::ERROR : ($slow ? self::WARNING : self::INFO),
                'action' => 'request',
            ]);
            if (!self::matches($line, $filter)) {
                continue;
            }
            $line['workerid'] = '';
            $lines[] = $line;
            // Trimmed in batches and by position in the file, which is the order
            // the requests ended in: no sort per batch. Twice what is needed is
            // kept, so a long request that began before shorter ones it ended
            // after still finds its place in the final sort.
            if (count($lines) >= 4 * $keep) {
                $lines = array_slice($lines, -2 * $keep);
            }
        }
        $lines = self::newest($lines, $keep);

        // The run of each line kept, and the worker of its execution (#176), in one query each.
        $ids = array_values(array_unique(array_filter(array_map('intval', array_column($lines, 'attemptid')))));
        if ($ids !== []) {
            [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'att');
            $runs = $DB->get_records_select_menu('local_catquizlab_attempt', 'id ' . $insql, $params, '', 'id, runid');
            // The worker of each attempt and try ("attemptid.tryno").
            /** @var array<string, string> $workers */
            $workers = [];
            $startrows = $DB->get_recordset_select(
                'local_catquizlab_attemptlog',
                'outcome = :started AND attemptid ' . $insql,
                $params + ['started' => attempt_history::STARTED],
                'id ASC',
                'id, attemptid, tryno, workerid'
            );
            // By the execution's identity where the request names it (#173); by sitting and try number otherwise — and
            // there only where the try number names one execution: after a reset it names several, and which of them
            // sent the request is not known (re-audit 27.11.2026: no made-up attribution).
            $byid = [];
            $seen = [];
            foreach ($startrows as $row) {
                $key = (int) $row->attemptid . '.' . (int) $row->tryno;
                $byid['#' . (int) $row->id] = (string) ($row->workerid ?? '');
                $workers[$key] = isset($seen[$key]) && $workers[$key] !== (string) ($row->workerid ?? '')
                    ? '' : (string) ($row->workerid ?? '');
                $seen[$key] = true;
            }
            $startrows->close();
            foreach ($lines as &$line) {
                $line['runid'] = (int) ($runs[$line['attemptid']] ?? 0);
                $line['workerid'] = (int) $line['executionid'] > 0 ? ($byid['#' . (int) $line['executionid']] ?? '')
                    : ($workers[$line['attemptid'] . '.' . $line['execution']] ?? '');
            }
            unset($line);
        }
        $scan['lines'] = $i;
        $scan['seconds'] = round(microtime(true) - $started, 3);

        return $lines;
    }

    /**
     * Lines from the debug trace.
     *
     * @param array<mixed> $filter The filter.
     * @param int $keep How many lines the page needs, newest (#132).
     * @return array<array<mixed>>
     */
    protected static function from_debug(array $filter, int $keep = self::PAGE): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_catquizlab_debug')) {
            return [];
        }

        $where = ['1=1'];
        $params = [];

        self::apply_time($filter, $where, $params);

        // Channel, run, sitting — and the experiment, which the debug log
        // records too and which used to be ignored here: filtering by an
        // experiment dropped its worker and debug lines (#90).
        foreach (['channel' => 'channel', 'runid' => 'runid', 'attemptid' => 'attemptid'] as $key => $column) {
            if (!empty($filter[$key])) {
                $where[] = $column . ' = :' . $key;
                $params[$key] = $filter[$key];
            }
        }
        if (!empty($filter['experimentid'])) {
            $where[] = '(experimentid = :experimentid OR runid IN (SELECT id FROM {local_catquizlab_run}'
                . ' WHERE experimentid = :experimentid2))';
            $params['experimentid'] = $filter['experimentid'];
            $params['experimentid2'] = $filter['experimentid'];
        }

        $rows = $DB->get_records_select(
            'local_catquizlab_debug',
            implode(' AND ', $where),
            $params,
            // The newest rows: the oldest 2000 of a busy window used to be all
            // the page ever saw, however much happened after them (#132).
            'timecreated DESC, id DESC',
            '*',
            0,
            max(self::SOURCE_ROWS, $keep)
        );
        $rows = array_reverse($rows, true);

        $lines = [];
        foreach ($rows as $row) {
            $detail = json_decode((string) $row->detail, true) ?: [];
            $text = $row->action
                . ($row->runid ? ' run=' . $row->runid : '')
                . ($row->outcome && $row->outcome !== 'ok' ? ' ' . $row->outcome : '')
                . ($row->params ? ' ' . $row->params : '')
                . ($detail !== [] ? ' ' . json_encode($detail, JSON_UNESCAPED_SLASHES) : '');

            $lines[] = self::line((int) $row->timecreated, (int) $row->id, $row->channel, $text, [
                'runid'         => (int) $row->runid,
                'correlationid' => (string) ($row->correlationid ?? ''),
                'failed'        => $row->outcome === 'error',
                'severity'      => $row->outcome === 'error' ? self::ERROR
                    : ($row->outcome === 'warning' ? self::WARNING : self::DEBUG),
                'action'        => (string) $row->action,
                'userid'        => (int) ($row->userid ?? 0),
                'ms'            => (int) ($row->timecreatedms ?? 0),
                'workerid'      => (string) ($row->workerid ?? ''),
                // The sitting, under its own name: it used to be filed as
                // "attemptno", the lifecycle attempt of a run — another thing.
                'attemptid'     => (int) ($row->attemptid ?? 0),
            ]);
        }

        return $lines;
    }

    /**
     * Lines from the sittings' histories: every execution, started, failed,
     * collected, put back — in the same chronology as the worker and the run
     * lifecycle (#90).
     *
     * @param array<mixed> $filter The filter.
     * @param int $keep How many lines the page needs, newest (#132).
     * @return array<array<mixed>>
     */
    protected static function from_attemptlog(array $filter, int $keep = self::PAGE): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_catquizlab_attemptlog')) {
            return [];
        }
        if (!empty($filter['channel']) && $filter['channel'] !== 'attempt') {
            return [];
        }

        $where = ['1=1'];
        $params = [];
        self::apply_time($filter, $where, $params);
        foreach (['runid' => 'runid', 'attemptid' => 'attemptid'] as $key => $column) {
            if (!empty($filter[$key])) {
                $where[] = $column . ' = :' . $key;
                $params[$key] = $filter[$key];
            }
        }
        if (!empty($filter['experimentid'])) {
            $where[] = 'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = :experimentid)';
            $params['experimentid'] = $filter['experimentid'];
        }

        $rows = $DB->get_records_select(
            'local_catquizlab_attemptlog',
            implode(' AND ', $where),
            $params,
            // The newest rows: the oldest 2000 of a busy window used to be all
            // the page ever saw, however much happened after them (#132).
            'timecreated DESC, id DESC',
            '*',
            0,
            max(self::SOURCE_ROWS, $keep)
        );
        $rows = array_reverse($rows, true);

        $lines = [];
        foreach ($rows as $row) {
            $lines[] = self::attemptlog_line($row);
        }

        return $lines;
    }

    /**
     * One line of a sitting's history (#90, #176).
     *
     * @param \stdClass $row A local_catquizlab_attemptlog row.
     * @return array<mixed>
     */
    protected static function attemptlog_line(\stdClass $row): array {
        $failed = in_array($row->outcome, [attempt_history::FAILED, attempt_history::ABANDONED, attempt_history::HELD], true);
        $text = 'sitting=' . $row->attemptid . ' run=' . $row->runid . ' try=' . $row->tryno . ' ' . $row->outcome
            . (!empty($row->reasoncode) ? ' reason=' . $row->reasoncode : '')
            . (!empty($row->workerid) ? ' worker=' . $row->workerid : '')
            . (!empty($row->engineattemptid) ? ' engine=' . $row->engineattemptid : '')
            . self::progress_text((string) ($row->diagnosis ?? ''))
            . (!empty($row->detail) ? ' ' . attempt_history::redact((string) $row->detail) : '');
        return self::line((int) $row->timecreated, (int) $row->id, 'attempt', $text, [
            'runid'         => (int) $row->runid,
            'attemptid'     => (int) $row->attemptid,
            'correlationid' => (string) ($row->correlationid ?? ''),
            'failed'        => $failed,
            'severity'      => $failed ? self::ERROR
                : (in_array($row->outcome, [attempt_history::RECOVERED, attempt_history::AUDITED], true)
                    ? self::WARNING : self::INFO),
            'action'        => 'attempt_' . $row->outcome,
            'workerid'      => (string) ($row->workerid ?? ''),
            'execution'     => (int) $row->tryno,
            'executionid'   => (int) ($row->executionid ?? 0),
        ]) + (!empty($row->reasoncode) && $failed ? [
            // A failure's class (#187 AK04/AK05): identity, permission, capacity, deterministic or unknown.
            'category' => circuit_breaker::category((string) $row->reasoncode),
        ] : []) + self::progress_fields((string) ($row->diagnosis ?? ''));
    }

    /**
     * One line of a run's lifecycle record.
     *
     * @param \stdClass $row A local_catquizlab_runlog row.
     * @return array<mixed>
     */
    protected static function runlog_line(\stdClass $row): array {
        $detail = json_decode((string) $row->detail, true) ?: [];
        // Run 0 is the installation: worker limit, draining, load guard (#124).
        $text = ((int) $row->runid === 0 ? get_string('logline:installation', 'local_catquizlab')
            : 'run=' . $row->runid . ' attempt#' . $row->attemptno)
            . ' ' . $row->event
            . ($row->stage ? ' stage=' . $row->stage : '')
            . ($row->dbqueries ? ' queries=' . $row->dbqueries : '')
            . ($detail !== [] ? ' ' . json_encode($detail, JSON_UNESCAPED_SLASHES) : '');

        return self::line((int) $row->timecreated, (int) $row->id, 'lifecycle', $text, [
            'runid'         => (int) $row->runid,
            'correlationid' => (string) ($row->correlationid ?? ''),
            'failed'        => $row->event === run_log::STAGE_FAILED || $row->event === run_log::RUN_FAILED,
            'severity'      => in_array($row->event, [run_log::STAGE_FAILED, run_log::RUN_FAILED], true)
                ? self::ERROR
                : (in_array($row->event, [run_log::RUN_AUTOPAUSED, run_log::ABILITIES_OUTSIDE,
                    run_log::WORKERS_DRAINING, run_log::LOAD_THROTTLED], true)
                    ? self::WARNING : self::INFO),
            'action'        => (string) $row->event,
            'attemptno'     => (int) ($row->attemptno ?? 0),
            'userid'        => (int) ($row->userid ?? 0),
            'ms'            => (int) ($row->timecreatedms ?? 0),
            'taskid'        => (int) ($row->taskid ?? 0),
        ]);
    }

    /**
     * An execution's progress as its history row keeps it, in one line (#176): the worker's side — where it started
     * and from what, what it confirmed, its bound, the server as the worker last saw it — and, apart from it, the
     * engine attempt as the server itself read it when it decided (re-audit 27.11.2026, AK02).
     *
     * @param string $diagnosis The row's diagnosis JSON.
     * @return string '' when it has none.
     */
    public static function progress_text(string $diagnosis): string {
        $parts = self::progress_fields($diagnosis);
        $text = '';
        if (isset($parts['worker'])) {
            $progress = $parts['worker'];
            $seen = (array) ($progress['serverend'] ?? []);
            $text .= ' baseline=' . ($progress['baseline'] ?? '?') . '(' . ($progress['baselinesource'] ?? '') . ')'
                . ' answered(worker)=' . (int) ($progress['answered'] ?? 0)
                . ' actions=' . (int) ($progress['actions'] ?? 0)
                . ' reconciliations=' . (int) ($progress['reconciliations'] ?? 0)
                . ' lastslot=' . (int) ($progress['lastslot'] ?? 0)
                . ' usage=' . (int) ($progress['qubaid'] ?? 0)
                . ' budget=' . (int) ($progress['budget'] ?? 0) . '(' . ($progress['budgetkind'] ?? '') . ')'
                . ($seen !== [] ? ' server-as-seen-by-worker=' . ($seen['state'] ?: ($seen['reason'] ?? '')) . ' '
                    . (int) ($seen['questionsattempted'] ?? 0) . '/' . (int) ($seen['slots'] ?? 0)
                    . (!empty($seen['source']) ? '(' . $seen['source'] . ')' : '') : '');
        }
        if (isset($parts['server'])) {
            $server = $parts['server'];
            $text .= ' server=' . ($server['found'] ? $server['state'] : ($server['reason'] ?? '?'))
                . ' engine=' . (int) ($server['engineattemptid'] ?? 0) . ' usage=' . (int) ($server['qubaid'] ?? 0)
                . ' answered(server)=' . (int) ($server['questionsattempted'] ?? 0)
                . ' slots=' . (int) ($server['slots'] ?? 0)
                . ' at=' . ($server['at'] ?? '?') . ' source=' . ($server['source'] ?? '?');
        }

        return $text;
    }

    /**
     * The progress a history row keeps, as fields (#176 AK02): 'worker' (the execution's own progress) and 'server'
     * (the engine attempt as the server read it), each only when the row has it.
     *
     * @param string $diagnosis The row's diagnosis JSON.
     * @return array<mixed>
     */
    public static function progress_fields(string $diagnosis): array {
        // Only rows that carry one are decoded: a browser record can be long.
        if (
            $diagnosis === '' || (strpos($diagnosis, '"progress"') === false && strpos($diagnosis, '"server"') === false
                && strpos($diagnosis, '"hostend"') === false && strpos($diagnosis, '"primary"') === false)
        ) {
            return [];
        }
        $decoded = json_decode($diagnosis, true) ?: [];
        $out = [];
        if (!empty($decoded['progress']) && is_array($decoded['progress'])) {
            $out['worker'] = $decoded['progress'];
        }
        if (!empty($decoded['server']) && is_array($decoded['server'])) {
            $out['server'] = $decoded['server'];
        }
        // The host's own technical end (#176 AK06): its time and the lab's, apart.
        if (!empty($decoded['hostend']) && is_array($decoded['hostend'])) {
            $out['hostend'] = $decoded['hostend'];
        }
        // The execution's first failed request on the server (#187 AK05): the primary error beside the reason code, the
        // follow-up error. Redacted when written; said again through the export's redaction.
        // Beside it, a failed request nobody bound to the sitting and an earlier one the worker went on after: not the
        // cause, said as what they are (re-audit 08.12.2026).
        foreach (['primary', 'primaryunbound', 'earlierfailure'] as $key) {
            if (!empty($decoded[$key]) && is_array($decoded[$key])) {
                $out[$key] = $decoded[$key];
            }
        }

        return $out;
    }

    /**
     * Lines from the per-run execution log.
     *
     * @param array<mixed> $filter The filter.
     * @param int $keep How many lines the page needs, newest (#132).
     * @return array<array<mixed>>
     */
    protected static function from_runlog(array $filter, int $keep = self::PAGE): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_catquizlab_runlog')) {
            return [];
        }

        // Only when asked for, or when no channel is: filtering by "worker"
        // used to bring the whole run lifecycle along, which is the opposite
        // of what a channel filter is for.
        if (!empty($filter['channel']) && $filter['channel'] !== 'lifecycle') {
            return [];
        }

        $where = ['1=1'];
        $params = [];

        self::apply_time($filter, $where, $params);

        if (!empty($filter['runid'])) {
            $where[] = 'runid = :runid';
            $params['runid'] = $filter['runid'];
        }

        if (!empty($filter['experimentid'])) {
            $where[] = 'runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = :experimentid)';
            $params['experimentid'] = $filter['experimentid'];
        }

        $rows = $DB->get_records_select(
            'local_catquizlab_runlog',
            implode(' AND ', $where),
            $params,
            // The newest rows: the oldest 2000 of a busy window used to be all
            // the page ever saw, however much happened after them (#132).
            'timecreated DESC, id DESC',
            '*',
            0,
            max(self::SOURCE_ROWS, $keep)
        );
        $rows = array_reverse($rows, true);

        $lines = [];
        foreach ($rows as $row) {
            $lines[] = self::runlog_line($row);
        }

        return $lines;
    }

    /**
     * Lines from Moodle's own ad-hoc task table.
     *
     * The queue as Moodle sees it, which is the part this plugin does not
     * control and the part people most often need to see: a task waiting out an
     * eight-hour retry looks like nothing happening at all.
     *
     * @param array<mixed> $filter The filter.
     * @return array<array<mixed>>
     */
    protected static function from_tasks(array $filter): array {
        global $DB;

        if (!empty($filter['channel']) && $filter['channel'] !== 'task') {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal(task_overview::ADHOC, SQL_PARAMS_NAMED, 'cls');

        $lines = [];
        foreach ($DB->get_records_select('task_adhoc', 'classname ' . $insql, $params) as $row) {
            $data = json_decode((string) $row->customdata, true) ?: [];
            $runid = (int) ($data['runid'] ?? 0);

            if (!empty($filter['runid']) && $runid !== (int) $filter['runid']) {
                continue;
            }

            $text = get_string('logline:queued', 'local_catquizlab', self::short_class($row->classname))
                . ($runid ? ' run=' . $runid : '')
                . ' due=' . duration::until((int) $row->nextruntime)
                . ((int) $row->faildelay > 0
                    ? get_string('logline:retrying', 'local_catquizlab', duration::human((int) $row->faildelay)) : '');

            $lines[] = self::line((int) $row->timecreated, (int) $row->id, 'task', $text, [
                'runid'  => $runid,
                'failed' => (int) $row->faildelay > 0,
            ]);
        }

        return $lines;
    }

    /**
     * The pipeline's last decision about starting a worker.
     *
     * Recorded on every tick whether or not debug recording is on: it is the
     * one line that answers "why is nothing running", and it used to exist
     * only in cron's output.
     *
     * @param array<mixed> $filter The filter.
     * @return array<array<mixed>>
     */
    protected static function from_dispatch(array $filter): array {
        if (!empty($filter['channel']) && $filter['channel'] !== 'task') {
            return [];
        }

        $last = json_decode((string) get_config('local_catquizlab', 'lastdispatch'), true);
        if (!is_array($last) || empty($last['time'])) {
            return [];
        }
        if (!empty($filter['since']) && (int) $last['time'] < (int) $filter['since']) {
            return [];
        }

        $reason = (string) ($last['reason'] ?? '');
        $why = worker_launcher::idle_text((array) ($last['why'] ?? []));
        $text = get_string('logline:tick', 'local_catquizlab', (object) [
            'launched' => (int) $last['launched'], 'claimable' => (int) $last['claimable'],
        ]) . ($reason !== '' ? ', reason=' . $reason : '') . ($why !== '' ? ' — ' . $why : '');

        // Nothing to do is a state, not a failure: it was an error line, the one line on an idle installation,
        // and it read as the reason nothing ran (incident 2026-11-09). What needs a person is a warning — runs
        // never started, a held queue — and only a start that went wrong is an error.
        $codes = array_column((array) ($last['why'] ?? []), 'code');
        if ($reason === '' || in_array($reason, worker_launcher::IDLE_REASONS, true)) {
            $severity = array_intersect($codes, ['runsnotstarted', 'queueheld']) !== [] ? self::WARNING : self::INFO;
        } else {
            $severity = self::ERROR;
        }

        return [self::line((int) $last['time'], PHP_INT_MAX, 'task', $text, [
            'failed' => $severity === self::ERROR,
            'severity' => $severity,
        ])];
    }

    /**
     * Remove entries older than the configured retention.
     *
     * A debug recording on a busy installation writes a row per service call;
     * left alone it grows without a ceiling. Nothing here is the record of an
     * experiment — that is in the run tables and the results — so a window
     * that covers troubleshooting is enough.
     *
     * @return int Rows removed.
     */
    public static function prune(): int {
        global $DB;

        $retention = (int) get_config('local_catquizlab', 'logretention');
        if ($retention <= 0) {
            return 0;
        }

        $cutoff = time() - $retention;
        $removed = 0;

        foreach (['local_catquizlab_debug', 'local_catquizlab_runlog'] as $table) {
            if (!$DB->get_manager()->table_exists($table)) {
                continue;
            }
            $removed += (int) $DB->count_records_select($table, 'timecreated < ?', [$cutoff]);
            $DB->delete_records_select($table, 'timecreated < ?', [$cutoff]);
        }

        return $removed;
    }

    /**
     * When the most recent entry of any source was written.
     *
     * @return int A timestamp, or 0 when nothing was ever recorded.
     */
    public static function latest(): int {
        global $DB;

        $times = [0];
        foreach (['local_catquizlab_runlog', 'local_catquizlab_debug'] as $table) {
            if ($DB->get_manager()->table_exists($table)) {
                $times[] = (int) $DB->get_field_sql('SELECT MAX(timecreated) FROM {' . $table . '}');
            }
        }
        $last = json_decode((string) get_config('local_catquizlab', 'lastdispatch'), true);
        $times[] = (int) ($last['time'] ?? 0);

        return max($times);
    }

    /**
     * Add the time window to a query.
     *
     * @param array<mixed> $filter The filter.
     * @param array<mixed> $where Conditions, by reference.
     * @param array<mixed> $params Parameters, by reference.
     * @return void
     */
    protected static function apply_time(array $filter, array &$where, array &$params): void {
        if (!empty($filter['since'])) {
            $where[] = 'timecreated >= :since';
            $params['since'] = (int) $filter['since'];
        }

        if (!empty($filter['until'])) {
            $where[] = 'timecreated <= :until';
            $params['until'] = (int) $filter['until'];
        }
    }

    /**
     * Build one line.
     *
     * @param int $time When.
     * @param int $seq A tiebreaker within the same second.
     * @param string $source Which log it came from.
     * @param string $text What it says.
     * @param array<mixed> $meta Run, correlation and whether it failed.
     * @return array<mixed>
     */
    protected static function line(int $time, int $seq, string $source, string $text, array $meta = []): array {
        return [
            'time'   => $time,
            'seq'    => $seq,
            'source' => $source,
            'text'   => trim($text),
            // Filled in for the lines that are shown, not for every line read (#132).
            'stamp'  => '',
            'hasms'  => isset($meta['ms']) && $meta['ms'] > 0,
            // A source without milliseconds for this row (0 or none) is placed at its second, not at 1970 (#176).
            'ms'     => (int) ($meta['ms'] ?? 0) > 0 ? (int) $meta['ms'] : $time * 1000,
            'workerid' => (string) ($meta['workerid'] ?? ''),
            'taskid'   => (int) ($meta['taskid'] ?? 0),
            'runid'  => (int) ($meta['runid'] ?? 0),
            'correlationid' => (string) ($meta['correlationid'] ?? ''),
            'failed' => !empty($meta['failed']),
            // A level on every line, so a reader can ask for the errors
            // without knowing which of the four sources wrote them.
            'severity' => (string) ($meta['severity'] ?? (!empty($meta['failed']) ? self::ERROR : self::INFO)),
            'action'   => (string) ($meta['action'] ?? ''),
            'attemptno' => (int) ($meta['attemptno'] ?? 0),
            'attemptid' => (int) ($meta['attemptid'] ?? 0),
            // Which execution of the sitting (#176): the header's second number on a request, the try of a history row.
            'execution' => (int) ($meta['execution'] ?? 0),
            // The execution's identity (#173, #176): unique, where the source has it; 0 is unknown, not made up.
            'executionid' => (int) ($meta['executionid'] ?? 0),
            'userid'   => (int) ($meta['userid'] ?? 0),
        ];
    }

    /**
     * A line's time as shown: ISO-ish and sortable, with milliseconds where the source has them.
     *
     * A support thread is read by somebody in another timezone as often as not.
     *
     * @param array<mixed> $line A line.
     * @return string
     */
    protected static function stamp(array $line): string {
        // Without $fixday/$fixhour: userdate() strips the leading zero of %d by default, which made the 3rd of a
        // month "2026-11-3" — neither ISO nor sortable, on days 1 to 9 only.
        return userdate((int) $line['time'], '%Y-%m-%d %H:%M:%S', 99, false, false)
            . (!empty($line['hasms']) ? sprintf('.%03d', (int) $line['ms'] % 1000) : '');
    }

    /** @var string Everything that happened, in order. */
    public const DEBUG = 'debug';

    /** @var string The normal course of events. */
    public const INFO = 'info';

    /** @var string Something that deserves attention but is not a failure. */
    public const WARNING = 'warning';

    /** @var string Something failed. */
    public const ERROR = 'error';

    /** @var string[] The levels, least to most severe. */
    public const SEVERITIES = [self::DEBUG, self::INFO, self::WARNING, self::ERROR];

    /**
     * Whether a line is at least as severe as the level asked for.
     *
     * @param string $line The line's severity.
     * @param string $wanted The lowest severity to show.
     * @return bool
     */
    public static function at_least(string $line, string $wanted): bool {
        $order = array_flip(self::SEVERITIES);

        return ($order[$line] ?? 1) >= ($order[$wanted] ?? 0);
    }

    /**
     * Whether a line passes the filters that are applied after it is gathered.
     *
     * Applied here rather than in each source's query: the sources store
     * different columns, and a reader asking for "everything about correlation
     * X, errors only, oldest first" should not have to know which of them can
     * answer in SQL. Line by line, so that a source can drop what does not
     * match while it reads instead of after it has read everything (#132).
     *
     * @param array<mixed> $line A line.
     * @param array<mixed> $filter The filter.
     * @return bool
     */
    protected static function matches(array $line, array $filter): bool {
        $search = trim((string) ($filter['search'] ?? ''));
        $severity = (string) ($filter['severity'] ?? '');
        $action = trim((string) ($filter['action'] ?? ''));
        $correlation = trim((string) ($filter['correlationid'] ?? ''));
        $attempt = (int) ($filter['attemptno'] ?? 0);
        $userid = (int) ($filter['userid'] ?? 0);
        $until = (int) ($filter['until'] ?? 0);
        $worker = trim((string) ($filter['workerid'] ?? ''));
        $task = (int) ($filter['taskid'] ?? 0);
        $sitting = (int) ($filter['attemptid'] ?? 0);
        $execution = (int) ($filter['execution'] ?? 0);
        $executionid = (int) ($filter['executionid'] ?? 0);

        return ($search === '' || stripos((string) $line['text'], $search) !== false)
            && ($severity === '' || self::at_least((string) $line['severity'], $severity))
            && ($action === '' || stripos((string) $line['action'] . ' ' . $line['text'], $action) !== false)
            && ($correlation === '' || stripos((string) $line['correlationid'], $correlation) !== false)
            && ($sitting <= 0 || (int) $line['attemptid'] === $sitting)
            && ($attempt <= 0 || (int) $line['attemptno'] === $attempt)
            && ($userid <= 0 || (int) $line['userid'] === $userid)
            && ($until <= 0 || (int) $line['time'] <= $until)
            && ($worker === '' || stripos((string) $line['workerid'], $worker) !== false)
            && ($task <= 0 || (int) $line['taskid'] === $task)
            && ($execution <= 0 || (int) $line['execution'] === $execution)
            && ($executionid <= 0 || (int) ($line['executionid'] ?? 0) === $executionid);
    }

    /**
     * A task class without its namespace.
     *
     * @param string $classname The class.
     * @return string
     */
    protected static function short_class(string $classname): string {
        $parts = explode('\\', trim($classname, '\\'));

        return end($parts) ?: $classname;
    }
}
