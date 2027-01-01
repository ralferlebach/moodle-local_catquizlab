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
 * Why an execution ended, as one code among a fixed set.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Normalised reason codes for how an execution ended (#107).
 *
 * The reported text of a failure differs with the page, the language and the
 * engine version; "did not reach the finish page after 33 answer(s)" and "…
 * after 1 answer(s)" are the same kind of failure. A code per kind makes
 * failures countable, filterable and comparable across runs — and it covers the
 * sittings that ended as they should, whose reason is just as much a result.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reason_catalog {
    /** @var string[] Codes of a sitting that ended as the test intended. */
    public const OUTCOMES = [
        'target_se_reached',
        'max_items_reached',
        'fixed_form_complete',
        'fixed_form_incomplete',
        'subscale_rule_satisfied',
        'pool_exhausted',
        'no_eligible_item_remaining',
        'no_eligible_item_before_minimum',
        'ended_before_minimum',
        'timeout',
        'finished_other',
    ];

    /** @var string[] Ends that are a stop rule of the design, met (#118): the planned end. */
    public const DESIGN_STOPS = ['target_se_reached', 'max_items_reached', 'fixed_form_complete', 'subscale_rule_satisfied'];

    /**
     * Ends on a criterion, not on exhaustion: what "stop-rule success" has always counted.
     *
     * Not the maximum number of questions, not running out of items — those end a
     * test as the design allows, but without its criterion met. Kept apart from
     * DESIGN_STOPS (#118) so that the metric keeps its documented meaning.
     */
    public const CRITERION_STOPS = ['target_se_reached', 'fixed_form_complete', 'subscale_rule_satisfied'];

    /** @var string[] Ends that make a result invalid by themselves (#118): before the design allowed one. */
    public const INVALID_OUTCOMES = ['no_eligible_item_before_minimum', 'ended_before_minimum', 'fixed_form_incomplete'];

    /**
     * The engine's own end codes, as it stores them in local_catquiz_attempts.status
     * (\local_catquiz\local\status::$mapping): language-independent, unlike its stop text.
     *
     * @var array<int, string>
     */
    public const ENGINE_STATUS = [
        -1 => 'statusundefined', 0 => 'statusok', 1 => 'noremainingquestions', 2 => 'testiteminrelatedscale',
        3 => 'errorfetchnextquestion', 4 => 'reachedmaximumquestions', 5 => 'abortpersonabilitynotchanged',
        6 => 'emptyfirstquestionlist', 7 => 'errornoitems', 8 => 'exceededmaxattempttime', 9 => 'attemptclosedbytimelimit',
        // The engine's own word for running out before the minimum (local_catquiz 2026100909, #141).
        10 => 'noremainingquestionsbeforeminimum',
        // The main scale measured precisely enough, before the maximum (local_catquiz 2026100913,
        // mod_adaptivequiz #20): it used to be reported as "no remaining questions".
        11 => 'stoptargetprecision',
        // A general error of the engine, stored as such since local_catquiz 2026111701 (its #64), no longer as
        // "undefined"; numbers are never reused.
        12 => 'error',
        // Every scale the strategy measures done by its own stop rule, after the minimum (local_catquiz #172,
        // 2026111701): a regular end, before that reported as a general error or as "no remaining questions".
        13 => 'stopscalescomplete',
    ];

    /**
     * The host's end codes (adaptivequiz_attempt.stopcode, mod_adaptivequiz #20) => the engine's code.
     *
     * Written by whoever ends the sitting — the host, its algorithm or the CAT
     * model — and language-independent like the engine's status. "manual" and
     * "error" have no engine counterpart and decide nothing here.
     */
    public const HOST_STOPCODES = [
        'targetprecision' => 'stoptargetprecision',
        'maximumquestions' => 'reachedmaximumquestions',
        'timelimit' => 'attemptclosedbytimelimit',
        'noeligiblequestions' => 'noremainingquestions',
        // The host from 2026111701 on, and its CAT model (#172, adapter #12): the two ends it now tells apart itself.
        'scalescomplete' => 'stopscalescomplete',
        'noeligiblebeforeminimum' => 'noremainingquestionsbeforeminimum',
    ];

    /** @var array<string, string>|null The engine's stop texts in every installed language => its code. */
    protected static ?array $enginetexts = null;

    /**
     * The engine's end code: from its status number where there is one, else from its stop text (#118).
     *
     * The stop text is the engine's string in the language of the moment — "You
     * ran out of questions", "Keine weiteren Fragen" — so a text is matched
     * against the engine's strings in every installed language, not against
     * English patterns, which matched neither of those.
     *
     * @param string $stopreason The stop text.
     * @param int|null $status The engine's status number, if known.
     * @param string|null $hostcode The host's stop code (adaptivequiz_attempt.stopcode), if known.
     * @return string|null The code, such as "noremainingquestions"; null if unknown.
     */
    public static function engine_code(string $stopreason, ?int $status = null, ?string $hostcode = null): ?string {
        // The engine's number first: it tells "before the minimum" apart, the host's code does not.
        // A status of 0 is the engine's "ok" — it says nothing about the end, the host's code may.
        if ($status !== null && $status > 0 && array_key_exists($status, self::ENGINE_STATUS)) {
            return self::ENGINE_STATUS[$status];
        }
        if ($hostcode !== null && isset(self::HOST_STOPCODES[$hostcode])) {
            return self::HOST_STOPCODES[$hostcode];
        }
        if ($status === 0) {
            return self::ENGINE_STATUS[0];
        }
        $text = \core_text::strtolower(trim($stopreason));
        if ($text === '') {
            return null;
        }
        if (in_array($text, self::ENGINE_STATUS, true)) {
            return $text;
        }
        // The stop keys of older traces, which the old list of stop texts knew.
        $legacy = ['maxquestions' => 'reachedmaximumquestions', 'maxitems' => 'reachedmaximumquestions',
            'nomoreitems' => 'noremainingquestions', 'nomorequestions' => 'noremainingquestions',
            'timeout' => 'exceededmaxattempttime', 'standarderror' => 'standarderror',
            'standarderrorpersubscale' => 'standarderror'];
        if (isset($legacy[$text])) {
            return $legacy[$text];
        }
        if (self::$enginetexts === null) {
            self::$enginetexts = [];
            $strings = get_string_manager();
            if ($strings->string_exists('noremainingquestions', 'local_catquiz')) {
                foreach (array_keys($strings->get_list_of_translations()) as $lang) {
                    foreach (self::ENGINE_STATUS as $code) {
                        if ($strings->string_exists($code, 'local_catquiz')) {
                            $label = \core_text::strtolower(trim($strings->get_string($code, 'local_catquiz', null, $lang)));
                            self::$enginetexts[$label] = $code;
                        }
                    }
                }
            }
        }

        return self::$enginetexts[$text] ?? null;
    }

    /** @var string[] Codes of a technical failure, most specific first. */
    public const FAILURES = [
        'execution_context_destroyed',
        'navigation_error',
        'fetch_failed',
        'http_error',
        'login_failed',
        'engine_exception',
        'worker_timeout',
        'circuit_breaker_pause',
        'manual_stop',
        'sitting_stopped',
        // A page that failed on the server and opened when the worker tried again (#216): the sitting went on.
        'page_reopened',
        // What an answer submission ended in, each cause its own (#134).
        'submit_http_404',
        'submit_http_4xx',
        'submit_http_5xx',
        'submit_connect_timeout',
        'submit_connect_failed',
        'submit_cdp_timeout',
        'submit_unexpected_redirect',
        'submit_moodle_error_page',
        'submit_no_state',
        'submit_state_mismatch',
        // The lease ran out while the worker was still on the sitting (#133).
        'lease_lost',
        // Invariants the worker found broken, and a server it could not ask (#172, #173, #175).
        'budget_violation',
        'no_progress',
        'identity_mismatch',
        'state_unavailable',
        // A permission the user lacks, a course module that is not there (#187 AK01/AK04).
        'permission_denied',
        'invalid_course_module',
        'unknown_failure',
    ];

    /**
     * @var string[] Holds of all execution by the global control (#194, #175): its own reasons, apart from an operator's
     *     stop of one experiment, a lease, a navigation error or the breaker — never a failure, never counted by the
     *     breaker, never a used try; a global resume releases no breaker hold and keeps backoff and jitter.
     */
    public const GLOBAL_HOLDS = [global_control::REASON, 'global_paused'];

    /** @var string[] The codes a worker may report itself (#175); the rest are the server's to decide. */
    public const WORKER_REASONS = ['budget_violation', 'no_progress', 'identity_mismatch', 'state_unavailable', 'lease_lost'];

    /** @var array<string, string> The tags a worker's message carries => their code (#172, #173, #175). */
    public const WORKER_TAGS = [
        '[guard:budget]' => 'budget_violation',
        '[guard:noprogress]' => 'no_progress',
        '[identity:' => 'identity_mismatch',
        '[state:unavailable]' => 'state_unavailable',
        // The activity page before anything is clicked (#187), never an identity verdict. What repeats the same way
        // whatever the load — a 4xx (permission, a page that is not there), Moodle's error page (an invalid course
        // module), a redirect elsewhere (session, login) — is deterministic, so that the breaker pauses on it; what a
        // load explains — a 5xx, an unreachable page, a page without the sitting's Continue while the server has its
        // attempt in progress — is navigation, retried with backoff.
        // A permission that is missing and a course module that is not there, from the status or Moodle's error code
        // (#187 AK01/AK04): permanent until somebody changes the site, told apart from any other 4xx or error page.
        '[nav:http-401' => 'permission_denied',
        '[nav:http-403' => 'permission_denied',
        '[nav:http-404' => 'invalid_course_module',
        '[nav:no-permission]' => 'permission_denied',
        '[nav:invalid-cm]' => 'invalid_course_module',
        // Sent to the login page: the session, not a page elsewhere.
        '[nav:login]' => 'login_failed',
        '[nav:http-4' => 'submit_http_4xx',
        '[nav:http-' => 'http_error',
        '[nav:error-page]' => 'submit_moodle_error_page',
        '[nav:elsewhere]' => 'submit_unexpected_redirect',
        '[nav:' => 'navigation_error',
    ];

    /** @var string[] The submission classes the worker reports as "[submit:<class>]" (#134). */
    public const SUBMIT_CLASSES = ['http_404', 'http_4xx', 'http_5xx', 'connect_timeout', 'connect_failed', 'cdp_timeout',
        'unexpected_redirect', 'moodle_error_page', 'no_state'];

    /**
     * Every code, for a filter.
     *
     * @return array<string, string> Code => label.
     */
    public static function all(): array {
        $codes = [];
        foreach (array_merge(self::OUTCOMES, self::FAILURES) as $code) {
            $codes[$code] = self::label($code);
        }

        return $codes;
    }

    /**
     * A code in words.
     *
     * @param string $code The code.
     * @return string
     */
    public static function label(string $code): string {
        $manager = get_string_manager();
        $component = 'local_catquizlab';
        if ($manager->string_exists('reason:' . $code, $component)) {
            return get_string('reason:' . $code, $component);
        }
        // What the history notes beside the ends (attempt_history::NOTES): the group in words, then the finding.
        if (preg_match('/^hygiene_(?:kept_)?(.+)$/', $code, $m)) {
            return get_string('reason:hygiene', $component, stored_text::value($m[1]));
        }
        if ($code === 'done' || preg_match('/^(deferred|blocked|nothing|artefact):/', $code)) {
            return get_string('reason:paramcleanup', $component, stored_text::value($code));
        }
        if (preg_match('/^(reconcile-|late-report)/', $code)) {
            return get_string('reason:hostreconciled', $component);
        }
        $said = stored_text::value($code);

        return $said !== $code ? get_string('reason:usagerefused', $component, $said) : $code;
    }

    /**
     * The code of a technical failure, from what was reported about it.
     *
     * @param string $message The reported failure.
     * @param mixed[] $diagnosis The stored diagnosis (transport, browser events …).
     * @return string One of FAILURES.
     */
    public static function failure(string $message, array $diagnosis = []): string {
        $events = array_column((array) ($diagnosis['browser']['events'] ?? []), 'type');
        $status = (int) ($diagnosis['transport']['status'] ?? 0);

        // What a worker found broken says so in a tag of its own (#172, #173, #175); it comes first, because the
        // message goes on to quote the page or the server, whose words the patterns below would match.
        foreach (self::WORKER_TAGS as $tag => $code) {
            if (strpos($message, $tag) !== false) {
                // What the worker saw on the page may follow from a request the server failed before it (#187 AK02):
                // the primary error, kept with the report, decides where it says more than the page.
                return strpos($tag, '[nav:') === 0 ? self::primary_cause($code, (array) ($diagnosis['primary'] ?? [])) : $code;
            }
        }

        // The host's question page bound to its own attempt (mod_adaptivequiz #27, f4ed4bef/772fe171): "attemptlost" —
        // the attempt was reset or deleted meanwhile. Not a page to try again on: the sitting's engine attempt is gone,
        // held like any identity in doubt (#173), never restarted without a decision.
        if ((string) ($diagnosis['errorcode'] ?? '') === 'attemptlost' || preg_match('/errorcode="?attemptlost\b/', $message)) {
            return 'identity_mismatch';
        }

        // A submission the worker classified says its cause itself (#134): a 404
        // answered with Moodle's error page is a 404, not an engine exception.
        if (strpos($message, '[lease:lost]') !== false) {
            return 'lease_lost';
        }
        // An execution nobody reported, written when its worker was found dead or its lease ran out (#134).
        if (strpos($message, '[worker:gone]') !== false || strpos($message, '[lease:lapsed]') !== false) {
            return 'worker_timeout';
        }
        if (preg_match('/\[reconcile:(mismatch|missing)\]/', $message)) {
            return 'submit_state_mismatch';
        }
        if (preg_match('/\[submit:([a-z0-9_]+)\]/', $message, $match) && in_array($match[1], self::SUBMIT_CLASSES, true)) {
            // Where the server's replay located an exception behind the error page, that is the cause.
            if ($match[1] === 'moodle_error_page' && preg_match('/server replay: [A-Za-z_\\\\]+ at /', $message)) {
                return 'engine_exception';
            }
            return 'submit_' . $match[1];
        }

        $checks = [
            'execution_context_destroyed' => stripos($message, 'Execution context was destroyed') !== false,
            'login_failed'                => (bool) preg_match('/Login as .* failed|Invalid login/i', $message),
            'http_error'                  => $status >= 400 || (bool) preg_match('/HTTP (ERROR )?5\d\d|HTTP 4\d\d/i', $message),
            'fetch_failed'                => stripos($message, 'fetch failed') !== false
                || !empty($diagnosis['transport']['wsfunction']),
            'worker_timeout'              => (bool) preg_match('/lease expired|stopped reporting|timed? ?out/i', $message)
                && stripos($message, 'No expected state') === false,
            'engine_exception'            => !empty($diagnosis['exception'])
                || (bool) preg_match('/Moodle showed an error page|server replay|Division by zero|Exception/i', $message),
            'navigation_error'            => (bool) preg_match(
                '/did not reach the finish page|No expected state|Navigation after|No question was presented/i',
                $message
            ) || in_array('context-lost', $events, true),
            'circuit_breaker_pause'       => stripos($message, 'failure-streak') !== false,
            'manual_stop'                 => (bool) preg_match('/cancelled|manual/i', $message),
        ];
        foreach ($checks as $code => $matches) {
            if ($matches) {
                return $code;
            }
        }

        return 'unknown_failure';
    }

    /** @var string[] Moodle's error codes of a permission the user lacks (#187). */
    public const PERMISSION_ERRORCODES = ['nopermissions', 'requireloginerror', 'accessdenied', 'notenrolled',
        'activityiscurrentlyhidden', 'sitepolicynotagreed'];

    /** @var string[] Moodle's error codes of a course module, course or record that is not there (#187). */
    public const MISSING_ERRORCODES = ['invalidcoursemodule', 'invalidrecord', 'invalidrecordunknown', 'invalidcourseid',
        'coursemodulenotfound'];

    /**
     * A navigation failure's code in the light of the execution's first failed request (#187 AK02/AK04).
     *
     * The worker reports what it saw — no Continue, Moodle's error page, a page elsewhere —; the server's line of the
     * request before says why: a 5xx or a fatal error is the server failing (transient, retried with backoff), a
     * permission or a missing course module is permanent until the site changes. Without a primary error the worker's
     * code stands.
     *
     * @param string $code The code from the worker's tag.
     * @param mixed[] $primary request_trace::primary(), or [].
     * @return string
     */
    public static function primary_cause(string $code, array $primary): string {
        if ($primary === []) {
            return $code;
        }
        $errorcode = (string) ($primary['exception']['errorcode'] ?? '');
        $status = (int) ($primary['status'] ?? 0);
        if (in_array($errorcode, self::PERMISSION_ERRORCODES, true) || in_array($status, [401, 403], true)) {
            return 'permission_denied';
        }
        if (in_array($errorcode, self::MISSING_ERRORCODES, true)) {
            return 'invalid_course_module';
        }
        if ($status >= 500 || !empty($primary['fatal'])) {
            return 'http_error';
        }

        return $code;
    }

    /**
     * The code of a reported failure: the worker's own, when it sent a known one, otherwise read from the message (#175).
     *
     * @param string $reason The code the worker sent, '' from workers before 0.7.84.
     * @param string $message The reported failure.
     * @param mixed[] $diagnosis The worker's diagnosis.
     * @return string One of FAILURES.
     */
    public static function reported(string $reason, string $message, array $diagnosis = []): string {
        if (in_array($reason, self::WORKER_REASONS, true)) {
            return $reason;
        }

        return self::failure($message, $diagnosis);
    }

    /**
     * A reported failure, held against the site where the site can tell.
     *
     * "The course module is not there" is permanent: the sitting is held at once and the run soon after. Moodle also says
     * it about an activity that is there — for a page that came upon the course while another activity was being added to
     * it (CLARA, runs 110 and 111), or about any other record it did not find. So it stands only when the run's activity
     * is really gone. Otherwise the server failed, for now, and the sitting is tried again.
     *
     * @param string $code The code as reported().
     * @param int $runid The sitting's run.
     * @return string One of FAILURES.
     */
    public static function confirmed(string $code, int $runid): string {
        global $DB;

        if ($code !== 'invalid_course_module') {
            return $code;
        }
        $courseid = (int) $DB->get_field('local_catquizlab_run', 'courseid', ['id' => $runid]);
        $cmid = (int) $DB->get_field('local_catquizlab_run', 'testcmid', ['id' => $runid]);
        // Gone, being deleted, of another course or another instance: it will not come back by itself (#217).
        $there = $cmid > 0 && $DB->record_exists('course_modules', ['id' => $cmid]) && !in_array(
            \local_catquizlab\external\job_claim::activity_binding($runid)['why'],
            ['being-deleted', 'other-course', 'other-instance', 'no-instance'],
            true
        );
        if ($there && $courseid > 0 && !course_gate::seen($courseid, [])['ok']) {
            // There, and still not what the pages are shown: the structure they share is read anew by the next one.
            core_compat::forget_course_structure($courseid);
        }

        return $there ? 'http_error' : $code;
    }

    /**
     * The code of a sitting that ended as intended — from facts, not from wording (#106).
     *
     * The engine reports "maximum reached", "time exceeded", or "no remaining
     * questions"; the last covers several ends it does not tell apart. They are
     * told apart here from what is known about the sitting, in this order: the
     * engine's own statement; the classical test, which plays its form to the
     * end; the precision target, met when the final SE is at or below the
     * run's lower SE bound; a subscale strategy that dropped scales; every item
     * of the pool played; and otherwise no item left that the strategy would
     * choose. Whether a subscale rule blocked the test the engine does not
     * record, so that end is not claimed.
     *
     * @param string $stopreason The engine's stop reason.
     * @param mixed[] $facts strategy, finalse, semin, dropped (count), played (count), poolsize.
     * @return string One of OUTCOMES.
     */
    public static function outcome(string $stopreason, array $facts = []): string {
        // The engine's code first (#118): its number where it was read, its
        // text — in any installed language — where not, then the old patterns.
        $status = isset($facts['enginestatus']) && is_numeric($facts['enginestatus']) ? (int) $facts['enginestatus'] : null;
        $hostcode = isset($facts['hoststopcode']) && $facts['hoststopcode'] !== '' ? (string) $facts['hoststopcode'] : null;
        $code = self::engine_code($stopreason, $status, $hostcode);
        if ($code === null) {
            if (preg_match('/maximum number of questions|reachedmaximumquestions|max\.? number of questions/i', $stopreason)) {
                $code = 'reachedmaximumquestions';
            } else if (preg_match('/time exc?eeded|exceededmaxattempttime|timelimit/i', $stopreason)) {
                $code = 'exceededmaxattempttime';
            } else if (
                preg_match(
                    '/noremainingquestions|no (more |remaining )?(questions|items)|ran out of questions/i',
                    $stopreason
                )
            ) {
                $code = 'noremainingquestions';
            }
        }

        // The engine spells it "Time exeeded" (attemptstatus_8); both codes count.
        if ($code === 'exceededmaxattempttime' || $code === 'attemptclosedbytimelimit') {
            return 'timeout';
        }
        $strategy = (string) ($facts['strategy'] ?? '');
        // A fixed form is judged by its form before any maximum (re-audit 27.11.2026): "maximum reached" after 1000 of
        // 2500 items of a classical test is a form broken off, not the design's end.
        if ($code === 'reachedmaximumquestions' && !($strategy !== '' && strategy_catalog::fixed_form($strategy))) {
            return 'max_items_reached';
        }
        if ($strategy !== '' && strategy_catalog::fixed_form($strategy)) {
            // A fixed form is complete when it was played in full (#112): every
            // item of the scale. Fewer is a form broken off, whatever ended it.
            $form = (int) ($facts['poolsize'] ?? 0);
            if ($form > 0 && array_key_exists('played', $facts) && (int) $facts['played'] < $form) {
                return 'fixed_form_incomplete';
            }

            return 'fixed_form_complete';
        }

        // The engine says itself that it ran out before the minimum (#141).
        if ($code === 'noremainingquestionsbeforeminimum') {
            return 'no_eligible_item_before_minimum';
        }
        // The engine says itself that the main scale is precise enough (mod_adaptivequiz #20); it
        // stops so only after the minimum.
        if ($code === 'stoptargetprecision') {
            return 'target_se_reached';
        }
        // Before the minimum number of questions no end is a regular one (#118):
        // not even a standard error at its target — the design does not allow a
        // stop there. "No remaining questions" there is its own code.
        // The minimum counts answered productive questions, as the engine does
        // since local_catquiz 2026100909 (#141): pilot items do not count. The
        // played items stand in where that count is not known.
        $played = (int) ($facts['answered'] ?? $facts['played'] ?? 0);
        $minitems = (int) ($facts['minitems'] ?? 0);
        $minapplies = $strategy === '' || strategy_catalog::uses($strategy, 'globalmin');
        if ($minapplies && $minitems > 0 && $played < $minitems) {
            return $code === 'noremainingquestions' ? 'no_eligible_item_before_minimum' : 'ended_before_minimum';
        }

        // Every measured scale done by its own stop rule (local_catquiz #172): the engine says so only after the
        // minimum, checked above all the same.
        if ($code === 'stopscalescomplete') {
            return 'subscale_rule_satisfied';
        }

        $finalse = $facts['finalse'] ?? null;
        $semin = $facts['semin'] ?? null;
        // A trace that says itself it stopped on its standard error (older traces).
        if (
            $code === 'standarderror'
                || (is_numeric($finalse) && is_numeric($semin) && (float) $finalse <= (float) $semin)
        ) {
            return 'target_se_reached';
        }
        if ($strategy !== '' && strategy_catalog::uses_subscales($strategy) && (int) ($facts['dropped'] ?? 0) > 0) {
            return 'subscale_rule_satisfied';
        }
        if ((int) ($facts['poolsize'] ?? 0) > 0 && $played >= (int) $facts['poolsize']) {
            return 'pool_exhausted';
        }
        if ($code === 'noremainingquestions') {
            return 'no_eligible_item_remaining';
        }

        return 'finished_other';
    }

    /**
     * Whether an end is the planned one: a stop rule of the design, met (#118).
     *
     * @param string $code An outcome code.
     * @return bool
     */
    public static function is_design_stop(string $code): bool {
        return in_array($code, self::DESIGN_STOPS, true);
    }

    /**
     * Whether an end met a criterion — the success of the stop rules — not the maximum or exhaustion.
     *
     * @param string $code An outcome code.
     * @return bool
     */
    public static function is_criterion_stop(string $code): bool {
        return in_array($code, self::CRITERION_STOPS, true);
    }

    /**
     * A reason a step was refused or stopped, in the reader's language (#hard-coded strings, 02.11.2026).
     *
     * The plugin's steps answer with machine codes — "setup-incomplete: …", "stage:materialise (…)", "not-held" —
     * and those went into translated messages as they were. Known codes are said in words (reasontext:<code>,
     * with what followed the code as {$a}); an unknown one stays as it was, so that nothing is hidden.
     *
     * @param string $reason The code, optionally followed by ": detail", or "stage:name (detail)".
     * @return string
     */
    public static function text(string $reason): string {
        $reason = trim($reason);
        if ($reason === '') {
            return '';
        }
        $manager = get_string_manager();
        $component = 'local_catquizlab';
        if (preg_match('/^stage:([a-z_]+)(?:\s*\((.*)\))?$/s', $reason, $m)) {
            return get_string('reasontext:stage', $component, (object) [
                'stage' => $manager->string_exists('stage:' . $m[1], $component) ? get_string('stage:' . $m[1], $component)
                    : $m[1],
                'detail' => isset($m[2]) && $m[2] !== '' ? self::text($m[2]) : '',
            ]);
        }
        if (!preg_match('/^([a-z][a-z0-9_-]*)(?::\s*(.*)|\s*\((.*)\))?$/s', $reason, $m)) {
            return $reason;
        }
        $key = 'reasontext:' . $m[1];
        if (!$manager->string_exists($key, $component)) {
            return $reason;
        }
        $detail = trim((($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '')));

        return get_string($key, $component, $detail);
    }
}
