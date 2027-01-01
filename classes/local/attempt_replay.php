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
 * The server's own look at why a sitting failed, once per execution, kept on the server (#222).
 *
 * The browser sees an error page without the place the error came from. The worker may ask the server to repeat the
 * question selection of its own sitting (engine_dryrun::replay(), rolled back). Until 2027010100 any worker could ask for
 * any sitting, as often as it liked, and got the file, the line and the stack trace. Now:
 *
 * - only the process that holds the sitting's lease now is answered (lease_fence::caller()), asked again after the
 *   replay; anybody else gets the same refusal, whether the sitting exists or not, and nothing runs;
 * - one replay per execution, counted before it runs, so that one that ends the PHP process counts too; asked again, the
 *   same answer is given without a new replay;
 * - one replay at a time on the whole site; who waits longer than WAIT seconds is told "busy";
 * - the caller learns whether the engine threw and which class; message, file, line and trace stay in the sitting's
 *   history, and the failure the execution reports next gets them from there (said()).
 *
 * PHP code of the plugin that wants a replay calls engine_dryrun itself.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class attempt_replay {
    /** @var int Seconds to wait for another sitting's replay. */
    public const WAIT = 10;

    /** @var int How many frames of the trace a failure quotes; the history keeps those the replay reported. */
    protected const QUOTED = 4;

    /**
     * Repeat the question selection of the sitting the caller plays.
     *
     * @param int $attemptid The sitting.
     * @param string $workerid The calling worker.
     * @param int $execution The calling execution.
     * @param string $generation The calling process's generation.
     * @return array{ok: bool, reason: string, class: string} What the caller may know: a code, and the class that was thrown.
     */
    public static function run(int $attemptid, string $workerid, int $execution, string $generation): array {
        // Before any lock: who does not hold the lease neither waits nor makes anybody wait.
        $holds = static fn(): bool
            => lease_fence::caller($attemptid, $workerid, $execution, $generation)[1] === lease_fence::HOLDS;
        if (!$holds()) {
            return self::answer(false, engine_identity::NOT_LEASE_HOLDER);
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_replay')->get_lock('replay', self::WAIT);
        if (!$lock) {
            return self::answer(false, 'busy');
        }
        try {
            return self::once($attemptid, $workerid, $execution, $holds);
        } finally {
            $lock->release();
        }
    }

    /**
     * The answer, with nobody else replaying: the one the execution has already, or a replay.
     *
     * @param int $attemptid The sitting.
     * @param string $workerid The calling worker.
     * @param int $execution The calling execution.
     * @param callable $holds Whether the caller holds the lease now: it may have lost it while it waited.
     * @return array{ok: bool, reason: string, class: string}
     */
    protected static function once(int $attemptid, string $workerid, int $execution, callable $holds): array {
        if (!$holds()) {
            return self::answer(false, engine_identity::NOT_LEASE_HOLDER);
        }
        $kept = self::kept($attemptid, $execution);
        if ($kept !== null) {
            return self::answer(!empty($kept['ok']), (string) ($kept['reason'] ?? 'interrupted'), (string) ($kept['class'] ?? ''));
        }

        return self::replay($attemptid, $workerid, $execution, $holds);
    }

    /**
     * What the replay of an execution found, as the failure it explains says it.
     *
     * @param int $attemptid The sitting.
     * @param int $execution The execution.
     * @return string '' without a replay, or with one that says nothing.
     */
    public static function said(int $attemptid, int $execution): string {
        $kept = $execution > 0 ? self::kept($attemptid, $execution) : null;
        if ($kept === null || !empty($kept['ok']) || (string) ($kept['detail'] ?? '') === '') {
            return '';
        }
        if ((string) ($kept['class'] ?? '') === '') {
            return ' | server replay: ' . $kept['detail'];
        }
        $frames = array_slice((array) ($kept['trace'] ?? []), 0, self::QUOTED);

        return ' | server replay: ' . $kept['class'] . ' at ' . $kept['file'] . ':' . (int) $kept['line']
            . ($frames !== [] ? ' | trace: ' . implode(' <- ', $frames) : '');
    }

    /**
     * Replay, and keep what it found.
     *
     * @param int $attemptid The sitting.
     * @param string $workerid The calling worker.
     * @param int $execution The calling execution.
     * @param callable $holds Whether the caller holds the lease now.
     * @return array{ok: bool, reason: string, class: string}
     */
    protected static function replay(int $attemptid, string $workerid, int $execution, callable $holds): array {
        global $DB;

        $engine = engine_identity::resolve($attemptid, 0, false);
        if (empty($engine['found']) || $engine['state'] !== 'inprogress') {
            return self::answer(false, empty($engine['found']) ? (string) $engine['reason'] : 'not-in-progress');
        }
        $sitting = $DB->get_record('local_catquizlab_attempt', ['id' => $attemptid], 'id, runid, personid', MUST_EXIST);
        [$userid, $instance] = engine_identity::owner($sitting);
        // Counted first.
        $logid = attempt_history::record($attemptid, attempt_history::REPLAYED, [
            'workerid' => $workerid, 'executionid' => $execution, 'engineattemptid' => (int) $engine['engineattemptid'],
            'extra' => ['replay' => ['reason' => 'interrupted']],
        ]);
        $verdict = engine_dryrun::replay($userid, $instance, (int) $engine['engineattemptid']);
        $exception = is_array($verdict['exception']) ? $verdict['exception'] : null;
        $refused = str_starts_with($verdict['reason'], 'engine-refused');
        $found = [
            'ok' => $verdict['ok'],
            'reason' => $exception !== null ? 'engine-threw' : ($refused ? 'engine-refused' : $verdict['reason']),
            'class' => (string) ($exception['class'] ?? ''),
            'detail' => $verdict['reason'],
            'file' => (string) ($exception['file'] ?? ''),
            'line' => (int) ($exception['line'] ?? 0),
            'trace' => (array) ($exception['trace'] ?? []),
        ];
        attempt_history::replayed($logid, $found);

        // Lost meanwhile: what was found is in the history of the execution, and no longer this caller's to know.
        return $holds() ? self::answer($found['ok'], $found['reason'], $found['class'])
            : self::answer(false, engine_identity::NOT_LEASE_HOLDER);
    }

    /**
     * What the history keeps of an execution's replay.
     *
     * @param int $attemptid The sitting.
     * @param int $execution The execution.
     * @return array<mixed>|null Null when there was none.
     */
    protected static function kept(int $attemptid, int $execution): ?array {
        global $DB;

        $rows = $DB->get_records('local_catquizlab_attemptlog', ['attemptid' => $attemptid, 'executionid' => $execution,
            'outcome' => attempt_history::REPLAYED], 'id ASC', 'id, diagnosis', 0, 1);
        if ($rows === []) {
            return null;
        }

        return (array) (json_decode((string) reset($rows)->diagnosis, true)['replay'] ?? []);
    }

    /**
     * What the caller is told.
     *
     * @param bool $ok Whether the engine gave a question.
     * @param string $reason A code.
     * @param string $class The class thrown.
     * @return array{ok: bool, reason: string, class: string}
     */
    protected static function answer(bool $ok, string $reason, string $class = ''): array {
        return ['ok' => $ok, 'reason' => $reason, 'class' => $class];
    }
}
