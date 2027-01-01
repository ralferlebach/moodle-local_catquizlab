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
 * The execution history of a test sitting.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * What was tried on a sitting, by whom, and how it ended.
 *
 * A sitting's own row holds only its latest state: tries, last error, lease.
 * A retry clears those, which is how the diagnosis of the try before it was
 * lost — exactly when it is needed, namely after the retry did not help
 * either. This is append-only: every execution leaves a row, and the row of a
 * failure survives the retry that follows it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class attempt_history {
    /** @var string A worker took it and began playing. */
    public const STARTED = 'started';

    /** @var string It finished and was read back. */
    public const COLLECTED = 'collected';

    /** @var string Finished in the engine, its trace not (yet) there: waiting, not collected (#138). */
    public const TRACE_PENDING = 'tracepending';

    /** @var string It ended without a result. */
    public const FAILED = 'failed';

    /** @var string Somebody put it back in the queue. */
    public const REQUEUED = 'requeued';

    /** @var string A sitting given up: no tries left (#90). */
    public const ABANDONED = 'abandoned';

    /** @var string Closed by an operator: the experiment or its run was stopped (#166). Not a failure of the sitting. */
    public const CANCELLED = 'cancelled';

    /**
     * @var string A global stop interrupted the execution playing it (#194): the execution fenced, the sitting back in the
     *     line with its engine attempt; handed out again only through the host reconciliation.
     */
    public const INTERRUPTED = 'interrupted';

    /** @var string Given back to the queue when its stopped experiment was resumed (#165). */
    public const RESUMED = 'resumed';

    /**
     * @var string An answer submission that ended uncertainly, reconciled with the server and continued (#134).
     *
     * Not a failure of the sitting, and not nothing either: the cause is kept
     * with its code, so a sitting that finished after a lost response still says so.
     */
    public const RECOVERED = 'recovered';

    /** @var string A report from an execution that no longer held the sitting: kept, not applied (#133). */
    public const STALE = 'stale';

    /**
     * @var string The execution bound the sitting to the engine attempt and question usage it is in, or confirmed the
     * binding (#173): one row per execution, with the server's baseline ('server').
     */
    public const BOUND = 'bound';

    /** @var string Failed on a broken invariant and held, not retried, until a person puts it back (#175). */
    public const HELD = 'held';

    /** @var string Found at risk by an audit of a past run and marked, its data unchanged (#174). */
    public const AUDITED = 'audited';

    /**
     * @var string A person decided on the sitting's engine attempt (#173 AK08, sitting_recovery): bound one, retired
     *     them for a new generation, or kept the end as it stands. With the decision's code and note.
     */
    public const DECIDED = 'decided';

    /**
     * @var string The host closed the sitting's engine attempt for a technical reason — its time limit, an error, a
     *     person (#176 AK06): once per engine attempt, with when the host closed it (if it says) and when the lab found it.
     */
    public const HOST_CLOSED = 'hostclosed';

    /**
     * @var string The engine hygiene found the sitting's start without a question usage and kept it (#178, #176 AK06):
     *     once per engine attempt, with its state and age. Until 0.7.84 it deleted it.
     */
    public const HYGIENE_KEPT = 'hygienekept';

    /**
     * @var string The engine hygiene decided about a failed start of the sitting's person (#178 AK06): handed to the
     *     host's lifecycle API with the generation it read, and the host's verdict, or why it was not handed over.
     *     Once per engine attempt and verdict.
     */
    public const HYGIENE_HANDED = 'hygienehanded';

    /**
     * @var string The host had completed the sitting's bound engine attempt while the lab failed or queued it again: the
     *     server collected it instead of playing it again (host_reconciliation, order of 01.12.2026 §3). With the path
     *     (before a retry, the sweep, the operator's CLI), the note and the server's snapshot.
     */
    public const HOST_RECONCILED = 'hostreconciled';

    /**
     * @var string The server refused to bind the usage a worker showed to the sitting (R2-P0-1, #173 AK09): the reason
     *     code, the usage and the attempt behind it; nothing was bound. Once per execution and reason.
     */
    public const BIND_REFUSED = 'bindrefused';

    /**
     * @var string The server repeated the question selection of a failing execution (#222, attempt_replay): once per
     *     execution, with what the engine threw and where. Nothing of it was kept in the engine.
     */
    public const REPLAYED = 'replayed';

    /** @var string[] Outcomes that note something about a sitting: their code says no reason why an execution ended. */
    public const NOTES = [self::RECOVERED, self::STALE, self::BOUND, self::AUDITED, self::DECIDED, self::HYGIENE_KEPT,
        self::HYGIENE_HANDED, self::BIND_REFUSED, self::REPLAYED, attempt_collector::CLEANUP_EVENT];

    /**
     * Ends found before their collected row was written: sitting id => reason code (#134).
     *
     * A worker's completion report collects the trace first, which is when the stop reason is known, and writes the
     * collected row after. The code went to whichever collected row was there before, which for a first collection
     * is none: every sitting collected through the worker's report had a collected row without a code, and the
     * export's terminalreasoncode was empty (Kampagne B, audit 11.11.2026). The code waits here for its row.
     *
     * @var array<int, string>
     */
    protected static array $pendingcodes = [];

    /**
     * An outcome in words (#214).
     *
     * An outcome of an older or a newer version that has no text of its own is named by its code and said to be unknown: the
     * entry is history and stays visible, but no missing string of Moodle takes its place.
     *
     * @param string $outcome The outcome as stored.
     * @return string Plain text: the page that prints it escapes it.
     */
    public static function outcome_label(string $outcome): string {
        $key = 'attemptlog:' . $outcome;
        // The part after the colon is stored data: only what may be a string's name is looked up.
        if (
            preg_match('/^[a-z]+$/D', $outcome) && !in_array($outcome, ['heading', 'none', 'unknown'], true)
                && get_string_manager()->string_exists($key, 'local_catquizlab')
        ) {
            return get_string($key, 'local_catquizlab');
        }

        return get_string('attemptlog:unknown', 'local_catquizlab', $outcome !== '' ? $outcome : '–');
    }

    /**
     * Record one execution.
     *
     * @param int $attemptid The sitting.
     * @param string $outcome One of the constants above.
     * @param mixed[] $detail workerid, engineattemptid, runtimems, tryno, executionid (the sitting's current one by
     *     default), detail, extra, reasoncode.
     * @return int The new row's id, or 0 when nothing was written.
     */
    public static function record(int $attemptid, string $outcome, array $detail = []): int {
        global $DB;

        if ($attemptid <= 0 || !$DB->get_manager()->table_exists('local_catquizlab_attemptlog')) {
            return 0;
        }

        $attempt = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid], 'id, runid, tries, executionid');
        if (!$attempt) {
            return 0;
        }
        // The execution the row belongs to (#173, #176): the one named, or the one holding the sitting now.
        $execution = array_key_exists('executionid', $detail) ? (int) $detail['executionid'] : (int) $attempt->executionid;

        $id = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) [
            'attemptid'       => $attemptid,
            'runid'           => (int) $attempt->runid,
            'tryno'           => (int) ($detail['tryno'] ?? $attempt->tries),
            'executionid'     => $execution > 0 ? $execution : null,
            'outcome'         => $outcome,
            'workerid'        => $detail['workerid'] ?? null,
            'engineattemptid' => isset($detail['engineattemptid']) ? (int) $detail['engineattemptid'] : null,
            'runtimems'       => isset($detail['runtimems']) ? (int) $detail['runtimems'] : null,
            // Kept whole: this is the thing somebody reads when a retry did
            // not help, and a truncated stack trace is a stack trace nobody
            // can follow.
            'detail'          => isset($detail['detail']) ? self::redact((string) $detail['detail']) : null,
            'diagnosis'       => self::diagnosis_json($detail),
            'correlationid'   => \core_text::substr(debug_trace::correlation_id(), 0, 64),
            // Why it ended, as a code (#107): for a failure now; for a sitting
            // that finished, once the collector knows its stop reason.
            // A decision of a person (#166) carries its own code: stopped, aborted, resumed.
            'reasoncode'      => isset($detail['reasoncode']) ? \core_text::substr((string) $detail['reasoncode'], 0, 40)
                : (in_array($outcome, [self::FAILED, self::RECOVERED], true)
                ? reason_catalog::failure(
                    (string) ($detail['detail'] ?? ''),
                    (array) (json_decode((string) self::diagnosis_json($detail), true) ?: [])
                )
                : ($outcome === self::COLLECTED ? self::take_pending_code($attemptid) : null)),
            // The engine this execution begins or goes on under (#198 AK02): the run's manifest names the one of its setup.
            'engine'          => in_array($outcome, engine_use::STAMPED, true) ? engine_use::now() : null,
            'timecreated'     => time(),
        ]);
        // The terminal row of a collection is written: its step of the finalisation is done (R2-P0-2).
        if ($outcome === self::COLLECTED) {
            attempt_collector::history_written($attemptid);
        }

        return $id;
    }

    /**
     * Whether an execution of a sitting was this worker's: handed out to it by a claim, now or earlier (#222).
     *
     * @param int $attemptid The sitting.
     * @param string $workerid The worker.
     * @param int $execution The execution's identity: the id of the row that says it started.
     * @return bool
     */
    public static function was_execution_of(int $attemptid, string $workerid, int $execution): bool {
        global $DB;

        return $workerid !== '' && $execution > 0 && $DB->record_exists('local_catquizlab_attemptlog', ['id' => $execution,
            'attemptid' => $attemptid, 'workerid' => $workerid, 'outcome' => self::STARTED]);
    }

    /**
     * Note a call of an execution that no longer holds the sitting: once per execution and kind of call (#222, #223).
     *
     * Only for an execution that was this worker's. Anybody with the worker's right can name any sitting, and the history of
     * a sitting is evidence: a call about somebody else's leaves nothing in it.
     *
     * @param int $attemptid The sitting, its lock held.
     * @param string $workerid The calling worker.
     * @param int $execution The execution it names.
     * @param mixed[] $detail As for record(), with the reason code that says which call it was.
     * @return bool Whether the execution was this worker's.
     */
    public static function late(int $attemptid, string $workerid, int $execution, array $detail): bool {
        global $DB;

        if (!self::was_execution_of($attemptid, $workerid, $execution)) {
            return false;
        }
        $known = $DB->record_exists('local_catquizlab_attemptlog', ['attemptid' => $attemptid, 'executionid' => $execution,
            'outcome' => self::STALE, 'reasoncode' => (string) $detail['reasoncode']]);
        if (!$known) {
            self::record($attemptid, self::STALE, ['workerid' => $workerid, 'executionid' => $execution] + $detail);
        }

        return true;
    }

    /**
     * Write what a replay found into the row that counted it (#222).
     *
     * @param int $id The row, as record() gave it.
     * @param mixed[] $found ok, reason, class, detail, file, line, trace.
     * @return void
     */
    public static function replayed(int $id, array $found): void {
        global $DB;

        $detail = self::redact((string) $found['detail']);
        $DB->update_record('local_catquizlab_attemptlog', (object) ['id' => $id, 'detail' => $detail !== '' ? $detail : null,
            'diagnosis' => self::diagnosis_json(['detail' => $detail, 'extra' => ['replay' => $found]])]);
    }

    /**
     * One history row for each of many sittings at once, for what a person decided for all of them (#166, #165): a
     * stop, an abort, a resume. In blocks of 500, one query to read them and one insert per block.
     *
     * @param int[] $attemptids The sittings.
     * @param string $outcome CANCELLED or RESUMED.
     * @param string $reasoncode Why, as a code, the same in every language (stopped_by_operator, ...).
     * @param string $detail The note in words, as the person who decided read it.
     * @return int Rows written.
     */
    public static function record_many(array $attemptids, string $outcome, string $reasoncode, string $detail = ''): int {
        global $DB;

        $attemptids = array_values(array_unique(array_filter(array_map('intval', $attemptids))));
        if ($attemptids === [] || !$DB->get_manager()->table_exists('local_catquizlab_attemptlog')) {
            return 0;
        }
        $written = 0;
        foreach (array_chunk($attemptids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'a');
            $rows = $DB->get_records_select('local_catquizlab_attempt', 'id ' . $insql, $params, 'id', 'id, runid, tries');
            $written += self::record_rows($rows, $outcome, $reasoncode, $detail);
        }

        return $written;
    }

    /**
     * One history row for each of the sittings read already: one insert, no further query (#219).
     *
     * @param \stdClass[] $sittings id, runid, tries; with $detail null also lasterror, and executionid where it is known.
     * @param string $outcome What happened to them.
     * @param string|null $reasoncode Why, as a code.
     * @param string|null $detail The note in words, or null for each sitting's own last error.
     * @return int Rows written.
     */
    public static function record_rows(array $sittings, string $outcome, ?string $reasoncode, ?string $detail): int {
        global $DB;

        $correlation = \core_text::substr(debug_trace::correlation_id(), 0, 64);
        $rows = [];
        foreach ($sittings as $a) {
            $text = $detail ?? self::redact((string) ($a->lasterror ?? ''));
            $rows[] = (object) [
                'attemptid' => (int) $a->id, 'runid' => (int) $a->runid, 'tryno' => (int) $a->tries,
                'executionid' => (int) ($a->executionid ?? 0) > 0 ? (int) $a->executionid : null,
                'outcome' => $outcome, 'workerid' => null, 'engineattemptid' => null, 'runtimems' => null,
                'detail' => $text !== '' ? $text : null, 'diagnosis' => null, 'correlationid' => $correlation,
                'reasoncode' => $reasoncode !== null ? \core_text::substr($reasoncode, 0, 40) : null, 'timecreated' => time(),
            ];
        }
        if ($rows !== []) {
            $DB->insert_records('local_catquizlab_attemptlog', $rows);
        }

        return count($rows);
    }

    /**
     * One history row per answer submission that was reconciled and continued (#134).
     *
     * @param int $attemptid The sitting.
     * @param mixed[] $reconciliations From the worker: class, verdict, answered, usage, slot, server.
     * @param mixed[] $detail workerid, tryno of the execution.
     * @return int Rows written.
     */
    public static function record_reconciliations(int $attemptid, array $reconciliations, array $detail = []): int {
        $written = 0;
        foreach ($reconciliations as $entry) {
            $verdict = (string) ($entry['verdict'] ?? '');
            // Those that ended the execution are its failure, recorded with it.
            if (!in_array($verdict, ['stored', 'notstored', 'storedlate', 'finished'], true)) {
                continue;
            }
            $class = preg_replace('/[^a-z0-9_]/', '', (string) ($entry['class'] ?? ''));
            $server = (array) ($entry['server'] ?? []);
            // The class code in brackets stays as it is: the reason catalogue reads it. The rest in words.
            $text = '[submit:' . $class . '] ' . get_string('history:reconciled', 'local_catquizlab', (object) [
                'verdict' => $verdict, 'usage' => (int) ($entry['usage'] ?? 0), 'slot' => (int) ($entry['slot'] ?? 0),
                'answered' => (int) ($entry['answered'] ?? 0), 'state' => (string) ($server['state'] ?? ''),
                'serveranswered' => (int) ($server['questionsattempted'] ?? 0), 'presented' => (int) ($server['slots'] ?? 0),
            ]) . (($entry['session'] ?? '') === 'lost' ? get_string('history:sessionlost', 'local_catquizlab') : '');
            $written += self::record($attemptid, self::RECOVERED, [
                'workerid' => $detail['workerid'] ?? null,
                'tryno' => $detail['tryno'] ?? null,
                'detail' => $text,
                'extra' => ['reconciliation' => $entry],
            ]) > 0 ? 1 : 0;
        }

        return $written;
    }

    /** @var string The code of a page that failed on the server and was opened again in the same execution (#216). */
    public const PAGE_REOPENED = 'page_reopened';

    /**
     * One history row per page that failed on the server and opened when the worker tried again (#216).
     *
     * The sitting went on in the same execution: no try was used, nothing is held. The server's error stays on record
     * with its status, how often the page was opened and how long that took; the request itself is found by the row's
     * correlation id. A page that never opened ended the execution and is that failure, not a row here.
     *
     * @param int $attemptid The sitting.
     * @param mixed[] $reopenings From the worker: verdict, path, statuses, code, opened, waitedms, firstat.
     * @param mixed[] $detail workerid, tryno of the execution.
     * @return int Rows written.
     */
    public static function record_reopenings(int $attemptid, array $reopenings, array $detail = []): int {
        $written = 0;
        foreach (array_slice($reopenings, 0, 10) as $entry) {
            if (!is_array($entry) || ($entry['verdict'] ?? '') !== 'reopened') {
                continue;
            }
            $statuses = array_slice(array_map('intval', (array) ($entry['statuses'] ?? [])), 0, 10);
            $path = clean_param((string) ($entry['path'] ?? ''), PARAM_PATH);
            // Moodle's error code, where the page said one (#217): HTTP 404 alone would read like a page that is not there.
            $code = clean_param((string) ($entry['code'] ?? ''), PARAM_ALPHANUMEXT);
            $written += self::record($attemptid, self::RECOVERED, [
                'workerid' => $detail['workerid'] ?? null,
                'tryno' => $detail['tryno'] ?? null,
                'reasoncode' => self::PAGE_REOPENED,
                'detail' => get_string('history:pagereopened', 'local_catquizlab', (object) [
                    'path' => $path, 'statuses' => implode(', ', $statuses) . ($code !== '' ? ', ' . $code : ''),
                    'opened' => (int) ($entry['opened'] ?? 0),
                    'seconds' => format_float((int) ($entry['waitedms'] ?? 0) / 1000, 1),
                ]),
                'extra' => ['reopening' => [
                    'path' => $path, 'statuses' => $statuses, 'code' => $code, 'opened' => (int) ($entry['opened'] ?? 0),
                    'waitedms' => (int) ($entry['waitedms'] ?? 0),
                    'firstat' => clean_param((string) ($entry['firstat'] ?? ''), PARAM_TEXT),
                ]],
            ]) > 0 ? 1 : 0;
        }

        return $written;
    }

    /**
     * The diagnosis to store: the reported text taken apart, plus what the
     * browser recorded (events, statuses, transport, artefacts), secrets removed.
     *
     * @param mixed[] $detail What record() was given.
     * @return string|null JSON, or null when there is nothing to say.
     */
    protected static function diagnosis_json(array $detail): ?string {
        $diagnosis = isset($detail['detail']) && $detail['detail'] !== ''
            ? self::diagnose((string) $detail['detail'])
            : [];
        $extra = (array) ($detail['extra'] ?? []);
        // The entry 'truncated' says what was cut and where the full diagnosis is (#111).
        // 'trace': where a sitting whose trace never came can be found (#138 AK4).
        // 'progress': where the execution started, what it confirmed, its budget and the server's last word (#176).
        // 'server': the engine attempt as the server itself read it when it decided (#176 AK02); 'fence' and
        // 'reported': why a report was not applied, and what it said (#173).
        $keys = ['browser', 'transport', 'artefacts', 'truncated', 'reconciliations', 'reconciliation', 'lease', 'trace',
            // Pages opened again after a server error, all of an execution and the one of a row (#216).
            'reopenings', 'reopening',
            'progress', 'server', 'fence', 'reported', 'hostend', 'hygiene',
            // R2: a cleanup decision with what it expected and found; how a collection was finished; a bind refusal.
            'cleanup', 'finalisation', 'refusal', 'qubaid',
            // The execution's open failed request on the server, its primary error (#187 AK02/AK05); one nobody bound to
            // the sitting, and an earlier one the worker went on after (re-audit 08.12.2026).
            'primary', 'primaryunbound', 'earlierfailure',
            // A global stop's interruption (#194): its sequence number and the fingerprint of the generation it fenced.
            'global',
            // The activity the execution was bound to when it was handed out (#187): course module and course, no names.
            'binding',
            // What a replay of the question selection found (#222).
            'replay'];
        foreach ($keys as $key) {
            if (!empty($extra[$key])) {
                $diagnosis[$key] = json_decode(self::redact((string) json_encode($extra[$key], JSON_UNESCAPED_SLASHES)), true);
            }
        }

        return $diagnosis === [] ? null : (string) json_encode($diagnosis, JSON_UNESCAPED_SLASHES);
    }

    /**
     * A reported text without the secrets a page URL can carry.
     *
     * The worker reports the URL of the page it was on, and Moodle puts the
     * session key in some of them. Stored as reported, a session key sat in
     * the sitting's row, in its history, and on the run page for anybody with
     * access to it — the interface test found it there after the history had
     * already been cleaned.
     *
     * @param string $text The reported text.
     * @return string
     */
    public static function redact(string $text): string {
        // In a URL and in free text alike — "sesskey=…" reaches the logs as a
        // parameter list as well as inside a link (#90) — and as a JSON field.
        $text = (string) preg_replace(
            '/((?<![a-z_])(?:sesskey|wstoken|token|password)=)[^&\s"\'|,;]+/i',
            '$1[redacted]',
            $text
        );
        // Every other secret name by the one rule of all logs (#149): encoded and array names, keys, e-mail addresses.
        $text = log_redactor::redact_pairs($text);
        $text = (string) preg_replace('/\b(Authorization:\s*(?:Bearer|Basic)?)\s*\S+/i', '$1 [redacted]', $text);

        return (string) preg_replace(
            '/("(?:sesskey|wstoken|token|password|secret|email)"\s*:\s*")[^"]*(")/i',
            '$1[redacted]$2',
            $text
        );
    }

    /**
     * A reported failure, taken apart into what can be filtered and counted.
     *
     * The worker reports one line, built from what the browser saw and what
     * the server replay found. Every field is optional: whatever the line does
     * not say is left out rather than guessed.
     *
     *     Attempt did not reach the finish page after 1 answer(s).
     *       url=https://…/mod/adaptivequiz/attempt.php title="Fehler | Client01"
     *       error="Fehler: Division by zero" errorcode="…"
     *       | server replay: DivisionByZeroError at local/catquiz/…/model_raschmodel.php:734
     *
     * @param string $text The reported failure.
     * @return array<mixed> phase, answers, slot, url, page, title, error, errorcode, exception, file, line.
     */
    public static function diagnose(string $text): array {
        $text = self::redact($text);
        $found = [];

        $nostart = stripos($text, 'No question was presented') !== false
            || stripos($text, 'attempt never started') !== false;
        $timeout = stripos($text, 'lease') !== false || stripos($text, 'timed out') !== false
            || stripos($text, 'timeout') !== false;
        $server = stripos($text, 'fetch failed') !== false || stripos($text, 'ECONNRESET') !== false
            || stripos($text, 'HTTP ERROR 500') !== false;

        if ($nostart) {
            $found['phase'] = 'start';
            $found['answers'] = 0;
            $found['slot'] = 1;
        } else if (preg_match('/did not reach the finish page after (\d+) answer/i', $text, $m)) {
            // The error came after that many answers, so on the next question.
            $found['phase'] = 'answering';
            $found['answers'] = (int) $m[1];
            $found['slot'] = (int) $m[1] + 1;
        } else if ($timeout) {
            $found['phase'] = 'timeout';
        } else if ($server) {
            $found['phase'] = 'server';
        }

        if (preg_match('/url=(\S+)/', $text, $m)) {
            // Without its session key: this history is kept, and a sesskey in
            // a stored URL is a credential in a table.
            $found['url'] = (string) preg_replace('/([?&])(?:sesskey|wstoken|token)=[^&]*&?/i', '$1', rtrim($m[1], ',;|'));
            $found['url'] = rtrim($found['url'], '?&');
            $found['page'] = basename((string) parse_url($found['url'], PHP_URL_PATH));
        }
        foreach (['title', 'error', 'errorcode'] as $key) {
            if (preg_match('/' . $key . '="([^"]*)"/', $text, $m)) {
                $found[$key] = $m[1];
            }
        }
        // The older form of the same report: "… page=Fehler: Division by zero".
        if (!isset($found['error']) && preg_match('/page=([^|]+)/', $text, $m)) {
            $found['error'] = trim($m[1]);
        }
        // An error code is a code. The worker sometimes reports the text of
        // Moodle's "more information about this error" link in its place.
        if (isset($found['errorcode']) && !preg_match('/^[a-z0-9_\/]+$/i', $found['errorcode'])) {
            unset($found['errorcode']);
        }
        // The Moodle error code, where the message names one in brackets.
        if (!isset($found['errorcode']) && preg_match('/\(([a-z_]+\/[a-z_]+)\)/', $text, $m)) {
            $found['errorcode'] = $m[1];
        }
        // What the server replay located: exception class, file and line.
        if (preg_match('/([A-Za-z_\\\\]+(?:Error|Exception)) at (\S+?):(\d+)/', $text, $m)) {
            $found['exception'] = $m[1];
            $found['file'] = $m[2];
            $found['line'] = (int) $m[3];
        }

        return $found;
    }

    /**
     * Everything that happened to one sitting, oldest first.
     *
     * @param int $attemptid The sitting.
     * @return array<array<mixed>> Rows with tryno, outcome, workerid, detail (as stored), text (for the reader), when.
     */
    public static function of_attempt(int $attemptid): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_catquizlab_attemptlog')) {
            return [];
        }

        $rows = [];
        foreach ($DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $attemptid], 'id ASC') as $row) {
            $rows[] = [
                'tryno'           => (int) $row->tryno,
                'executionid'     => (int) ($row->executionid ?? 0),
                'outcome'         => (string) $row->outcome,
                'outcomelabel'    => self::outcome_label((string) $row->outcome),
                'failed'          => $row->outcome === self::FAILED,
                'workerid'        => (string) ($row->workerid ?? ''),
                'engineattemptid' => (int) ($row->engineattemptid ?? 0),
                'runtimems'       => (int) ($row->runtimems ?? 0),
                'detail'          => (string) ($row->detail ?? ''),
                'text'            => stored_text::say((string) ($row->detail ?? '')),
                'diagnosis'       => worker_report::within((array) (json_decode((string) ($row->diagnosis ?? ''), true) ?: [])),
                'correlationid'   => (string) ($row->correlationid ?? ''),
                'reasoncode'      => (string) ($row->reasoncode ?? ''),
                'reasonlabel'     => ($row->reasoncode ?? '') !== '' ? reason_catalog::label((string) $row->reasoncode) : '',
                'when'            => userdate((int) $row->timecreated),
                'time'            => (int) $row->timecreated,
            ];
        }

        return $rows;
    }

    /**
     * How often each outcome occurred in a run.
     *
     * @param int $runid The run.
     * @return array<string, int>
     */
    public static function outcomes_of_run(int $runid): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_catquizlab_attemptlog')) {
            return [];
        }

        $counts = [];
        $rows = $DB->get_records_sql(
            'SELECT outcome, COUNT(1) AS n
               FROM {local_catquizlab_attemptlog}
              WHERE runid = :runid
           GROUP BY outcome',
            ['runid' => $runid]
        );
        foreach ($rows as $row) {
            $counts[$row->outcome] = (int) $row->n;
        }

        return $counts;
    }

    /**
     * Record why a finished sitting ended, once its stop reason is known.
     *
     * @param int $attemptid The sitting.
     * @param string $stopreason The stop reason from its trace.
     * @param mixed[] $facts What reason_catalog::outcome() tells the ends apart by.
     * @return string The code recorded.
     */
    public static function record_outcome_reason(int $attemptid, string $stopreason, array $facts = []): string {
        global $DB;

        $code = reason_catalog::outcome($stopreason, $facts);
        if (!$DB->get_manager()->table_exists('local_catquizlab_attemptlog')) {
            return $code;
        }
        $rows = $DB->get_records(
            'local_catquizlab_attemptlog',
            ['attemptid' => $attemptid, 'outcome' => self::COLLECTED],
            'id DESC',
            'id',
            0,
            1
        );
        $row = reset($rows);
        if ($row !== false) {
            $DB->set_field('local_catquizlab_attemptlog', 'reasoncode', $code, ['id' => $row->id]);
        } else {
            // Its collected row is not written yet (a worker's completion report collects first): it takes the code
            // when it is.
            self::$pendingcodes[$attemptid] = $code;
        }

        return $code;
    }

    /**
     * The end found for a sitting whose collected row is being written now, once.
     *
     * @param int $attemptid The sitting.
     * @return string|null
     */
    protected static function take_pending_code(int $attemptid): ?string {
        $code = self::$pendingcodes[$attemptid] ?? null;
        unset(self::$pendingcodes[$attemptid]);

        return $code;
    }

    /**
     * How often a sitting has been put back and failed again since.
     *
     * A sitting that fails the same way after every retry is deterministic:
     * trying it again changes nothing. Counted from the history, so the count
     * survives the retry that clears the sitting's own row.
     *
     * @param int $attemptid The sitting.
     * @return int Retries that were followed by another failure.
     */
    public static function futile_retries(int $attemptid): int {
        return self::futile_retries_of([$attemptid])[$attemptid] ?? 0;
    }

    /**
     * The same of many sittings, in one read (#219).
     *
     * @param int[] $attemptids The sittings, a packet of them at most.
     * @return array<int, int> Sitting => retries that were followed by another failure; one without any is left out.
     */
    public static function futile_retries_of(array $attemptids): array {
        global $DB;

        if ($attemptids === [] || !$DB->get_manager()->table_exists('local_catquizlab_attemptlog')) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($attemptids, SQL_PARAMS_NAMED, 'sitting');
        [$outsql, $outcomes] = $DB->get_in_or_equal([self::REQUEUED, self::FAILED, self::COLLECTED], SQL_PARAMS_NAMED, 'outcome');
        $futile = [];
        $again = [];
        $rows = $DB->get_recordset_select(
            'local_catquizlab_attemptlog',
            "attemptid {$insql} AND outcome {$outsql}",
            $params + $outcomes,
            'attemptid, id',
            'id, attemptid, outcome'
        );
        foreach ($rows as $row) {
            $id = (int) $row->attemptid;
            if ($row->outcome === self::REQUEUED) {
                $again[$id] = true;
            } else if ($row->outcome === self::COLLECTED) {
                unset($futile[$id], $again[$id]);
            } else if (isset($again[$id])) {
                $futile[$id] = ($futile[$id] ?? 0) + 1;
                unset($again[$id]);
            }
        }
        $rows->close();

        return $futile;
    }

    /**
     * How each try of a sitting ended, and its last lines (#172, re-audit 2026121703): the failure summary of a long run
     * read only the last four lines, and in M5 segment 2 of run 47519877490 those were three reconciled slow submits and
     * "abandoned" — the line that ended the third try was the fifth from the end, so the summary never named the cause.
     *
     * @param int $attemptid The sitting.
     * @param int $tail How many of the last lines besides the ends of the tries.
     * @return array<int, \stdClass> The lines (id, tryno, outcome, reasoncode, detail, timecreated), oldest first.
     */
    public static function story_of_failure(int $attemptid, int $tail = 4): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_catquizlab_attemptlog')) {
            return [];
        }
        $fields = 'id, tryno, outcome, reasoncode, detail, timecreated';
        $lines = $DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $attemptid], 'id DESC', $fields, 0, $tail);
        [$insql, $params] = $DB->get_in_or_equal(
            [self::FAILED, self::INTERRUPTED, self::STALE, self::CANCELLED],
            SQL_PARAMS_NAMED,
            'end'
        );
        $ends = $DB->get_records_select(
            'local_catquizlab_attemptlog',
            "attemptid = :attemptid AND outcome {$insql}",
            $params + ['attemptid' => $attemptid],
            'id DESC',
            $fields,
            0,
            12
        );
        $all = $lines + $ends;
        ksort($all);

        return array_values($all);
    }

    /**
     * The last failure recorded for a sitting, whatever has happened since.
     *
     * @param int $attemptid The sitting.
     * @return string Empty when it has never failed.
     */
    public static function last_failure(int $attemptid): string {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_catquizlab_attemptlog')) {
            return '';
        }

        $rows = $DB->get_records(
            'local_catquizlab_attemptlog',
            ['attemptid' => $attemptid, 'outcome' => self::FAILED],
            'id DESC',
            'id, detail',
            0,
            1
        );

        $row = reset($rows);

        return $row !== false ? (string) ($row->detail ?? '') : '';
    }

    /**
     * A failed execution in its parts (#187 AK05): the primary error on the server, the follow-up error the worker saw,
     * the sitting's engine attempt and question usage with its stored answers as the server had them, the execution,
     * and what to do next — by the failure's class (circuit_breaker::category()). No token, no answer, no person: the
     * primary error was redacted when it was written, the rest are ids and counts.
     *
     * Beside them (re-audit 08.12.2026): a failed request with the sitting's headers that neither its person nor its
     * worker made (unbound: not taken as the cause), and the execution's first failed request where the worker went on
     * after it (earlier: recovered, not the cause).
     *
     * @param mixed[] $entry One of of_attempt()'s.
     * @return array{primary: string, followup: string, server: string, execution: string, category: string, next: string,
     *     unbound: string, earlier: string}
     */
    public static function failure_parts(array $entry): array {
        $component = 'local_catquizlab';
        $diagnosis = (array) ($entry['diagnosis'] ?? []);
        $primarytext = self::request_text((array) ($diagnosis['primary'] ?? []));
        $server = (array) ($diagnosis['server'] ?? []);
        $servertext = '';
        if ($server !== []) {
            $servertext = get_string('failure:servervalue', $component, (object) [
                'engineattemptid' => (int) ($server['engineattemptid'] ?? 0),
                'qubaid' => (int) ($server['qubaid'] ?? 0),
                'state' => (string) ($server['state'] ?? '') !== '' ? stored_text::value((string) $server['state']) : '–',
                'answered' => (int) ($server['questionsattempted'] ?? 0),
            ]);
        }
        $code = (string) ($entry['reasoncode'] ?? '');
        $category = $code === '' ? '' : circuit_breaker::category($code);

        return [
            'primary' => $primarytext,
            'unbound' => self::request_text((array) ($diagnosis['primaryunbound'] ?? [])),
            'earlier' => self::request_text((array) ($diagnosis['earlierfailure'] ?? [])),
            'followup' => $code !== '' ? (string) ($entry['reasonlabel'] ?? reason_catalog::label($code)) : '',
            'server' => $servertext,
            'execution' => get_string('failure:executionvalue', $component, (object) [
                'try' => (int) ($entry['tryno'] ?? 0), 'executionid' => (int) ($entry['executionid'] ?? 0)]),
            'category' => $category,
            'next' => $category !== '' ? get_string('failure:next' . $category, $component) : '',
        ];
    }

    /**
     * A failed request the server kept, in words: its status, the request, its time and the exception behind it.
     *
     * @param mixed[] $request request_trace::primary() or first_failure(), as stored; [] for none.
     * @return string '' for none.
     */
    protected static function request_text(array $request): string {
        if ($request === []) {
            return '';
        }
        $exception = (array) ($request['exception'] ?? []);
        $fatal = (array) ($request['fatal'] ?? []);
        $what = $exception !== [] ? trim(($exception['class'] ?? '') . (($exception['errorcode'] ?? '') !== ''
            ? ' [' . $exception['errorcode'] . ']' : '') . ': ' . ($exception['message'] ?? ''))
            : ($fatal !== [] ? 'PHP fatal: ' . ($fatal['message'] ?? '') : '');

        return get_string('failure:primaryvalue', 'local_catquizlab', (object) [
            'status' => (int) ($request['status'] ?? 0),
            'request' => trim(($request['method'] ?? '') . ' ' . ($request['path'] ?? '')
                . (($request['wsfunction'] ?? '') !== '' ? ' (' . $request['wsfunction'] . ')' : '')),
            'time' => (string) ($request['time'] ?? ''),
            'what' => $what !== '' ? \core_text::substr($what, 0, 300) : '–',
        ]);
    }
}
