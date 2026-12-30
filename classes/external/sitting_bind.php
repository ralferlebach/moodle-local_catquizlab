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

namespace local_catquizlab\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Bind the activity attempt the browser is in to its sitting, and say where it stands (#173).
 *
 * Called by every execution when it reaches its first question, before it answers anything: the first execution binds
 * the attempt behind the question usage it sees, every later one confirms it. The answer is the engine's own count at
 * that moment — the count the execution goes on from — and nothing else: a usage of another account or activity, a
 * second attempt beside the bound one, or a caller that does not hold the lease is refused, and the worker answers
 * nothing until it is cleared. The caller holds the lease when it is the claim's worker, in the claim's execution, and
 * the lease has not run out (lease_fence); a call from any other execution is fenced, recorded, and binds nothing.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sitting_bind extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'The catquizlab sitting.'),
            'qubaid' => new external_value(PARAM_INT, 'The question usage the browser shows.'),
            'workerid' => new external_value(PARAM_ALPHANUMEXT, 'The calling worker: only the lease holder binds.'),
            'executionid' => new external_value(
                PARAM_INT,
                'The execution\'s identity the worker was handed the sitting with (the claim\'s "executionid"): with '
                    . 'the worker, the '
                    . 'lease it binds under (#173, re-audit 27.11.2026). Without it nothing is bound.',
                VALUE_DEFAULT,
                0
            ),
        ]);
    }

    /**
     * Bind, or confirm the binding, and return the attempt's state.
     *
     * @param int $attemptid The sitting.
     * @param int $qubaid The question usage the browser shows.
     * @param string $workerid The calling worker.
     * @param int $execution The execution's identity it was handed the sitting with.
     * @return array<mixed>
     */
    public static function execute(int $attemptid, int $qubaid, string $workerid, int $execution = 0): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'attemptid' => $attemptid,
            'qubaid' => $qubaid,
            'workerid' => $workerid,
            'executionid' => $execution,
        ]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/catquizlab:worker', $context);

        // The binding and its history rows under the sitting's lock (#173 DoD03): the check "is the row there" and its
        // write in one holder, so that six callers at once leave one "bound" row, not one each.
        [$had, $answer] = \local_catquizlab\local\sitting_lock::run(
            (int) $params['attemptid'],
            \local_catquizlab\local\sitting_lock::REPORT_WAIT,
            static function () use ($params): array {
                $answer = \local_catquizlab\local\engine_identity::bind(
                    (int) $params['attemptid'],
                    (int) $params['qubaid'],
                    (string) $params['workerid'],
                    (int) $params['executionid']
                );
                self::record_answer($params, $answer);

                return $answer;
            }
        );
        if (!$had) {
            // Busy is not an answer about the identity: the worker asks again, a bounded number of times.
            return ['found' => false, 'reason' => 'busy', 'engineattemptid' => 0, 'qubaid' => 0, 'bound' => false,
                'state' => '', 'questionsattempted' => 0, 'slots' => 0, 'timemodified' => 0, 'newly' => false,
                'fence' => ''];
        }

        return $answer;
    }

    /**
     * The history rows of a bind call, written with the sitting's lock held: a fence, a refusal once per execution and
     * reason, the baseline once per execution.
     *
     * @param mixed[] $params The validated parameters.
     * @param mixed[] $answer engine_identity::bind()'s answer.
     * @return void
     */
    protected static function record_answer(array $params, array $answer): void {
        global $DB;

        if ((string) $answer['fence'] !== '') {
            // A call of an execution that does not hold the lease (#173): said in the history, nothing bound.
            $history = \local_catquizlab\local\attempt_history::class;
            $history::record((int) $params['attemptid'], $history::STALE, [
                'workerid' => (string) $params['workerid'] !== '' ? (string) $params['workerid'] : null,
                'executionid' => (int) $params['executionid'],
                // Not an end of the execution (#194 AK01): it was starting something.
                'reasoncode' => 'bind_fenced',
                'detail' => \local_catquizlab\local\stored_text::to_store('bindfenced', (object) [
                    'usage' => (int) $params['qubaid'],
                    'worker' => (string) $params['workerid'] !== '' ? (string) $params['workerid'] : '?',
                    'execution' => (int) $params['executionid'],
                    'fence' => (string) $answer['fence'],
                ]),
            ]);
        }
        // A refusal about the identity (R2-P0-1): kept in the history with its reason, once per execution and reason.
        // Busy and a fence are said above; a database that could not be asked decided nothing and leaves no row.
        $transient = [\local_catquizlab\local\engine_identity::LOOKUP_FAILED,
            \local_catquizlab\local\engine_identity::BIND_WRITE_UNKNOWN];
        $refused = empty($answer['found']) && (string) $answer['fence'] === '';
        if ($refused && !in_array((string) $answer['reason'], $transient, true)) {
            $history = \local_catquizlab\local\attempt_history::class;
            $note = \local_catquizlab\local\stored_text::to_store('bindrefused', (object) [
                'usage' => (int) $params['qubaid'], 'why' => (string) $answer['reason']]);
            $already = $DB->record_exists_select(
                'local_catquizlab_attemptlog',
                'attemptid = :attemptid AND executionid = :executionid AND outcome = :outcome AND '
                    . $DB->sql_compare_text('detail', 255) . ' = ' . $DB->sql_compare_text(':detail', 255),
                ['attemptid' => (int) $params['attemptid'], 'executionid' => (int) $params['executionid'],
                    'outcome' => $history::BIND_REFUSED, 'detail' => $note]
            );
            if (!$already) {
                $history::record((int) $params['attemptid'], $history::BIND_REFUSED, [
                    'workerid' => (string) $params['workerid'],
                    'executionid' => (int) $params['executionid'],
                    'engineattemptid' => (int) $answer['engineattemptid'] ?: null,
                    'reasoncode' => (string) $answer['reason'],
                    'detail' => $note,
                    'extra' => ['refusal' => (string) $answer['reason'], 'qubaid' => (int) $params['qubaid']],
                ]);
            }
        }
        // Each execution's baseline, as the server read it under the lock, once per execution (#173, #176 AK02): the
        // binding itself, or the confirmation by a later execution — which until 0.7.84 left no row, so a retry's
        // starting count was the worker's word alone.
        if (!empty($answer['found'])) {
            $history = \local_catquizlab\local\attempt_history::class;
            $already = $DB->record_exists('local_catquizlab_attemptlog', ['attemptid' => (int) $params['attemptid'],
                'executionid' => (int) $params['executionid'], 'outcome' => $history::BOUND]);
            if (!empty($answer['newly']) || !$already) {
                $history::record((int) $params['attemptid'], $history::BOUND, [
                    'workerid' => (string) $params['workerid'],
                    'engineattemptid' => (int) $answer['engineattemptid'],
                    'detail' => \local_catquizlab\local\stored_text::to_store(
                        !empty($answer['newly']) ? 'bound' : 'confirmed',
                        (object) ['usage' => (int) $answer['qubaid'], 'answered' => (int) $answer['questionsattempted'],
                            'presented' => (int) $answer['slots']]
                    ),
                    'extra' => ['server' => \local_catquizlab\local\engine_identity::snapshot(
                        (int) $params['attemptid'],
                        'sitting_bind'
                    )],
                ]);
            }
        }
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'found' => new external_value(PARAM_BOOL, 'Whether the sitting\'s activity attempt is known and matches.'),
            'reason' => new external_value(PARAM_ALPHANUMEXT, 'Why not, otherwise.'),
            'engineattemptid' => new external_value(PARAM_INT, 'The adaptivequiz_attempt id.'),
            'qubaid' => new external_value(PARAM_INT, 'Its question usage.'),
            'bound' => new external_value(PARAM_BOOL, 'Whether it is bound to the sitting.'),
            'state' => new external_value(PARAM_ALPHANUMEXT, 'Its attemptstate: inprogress or complete.'),
            'questionsattempted' => new external_value(PARAM_INT, 'Questions answered and stored.'),
            'slots' => new external_value(PARAM_INT, 'Questions presented: the slots of its question usage.'),
            'timemodified' => new external_value(PARAM_INT, 'When the attempt last changed.'),
            'newly' => new external_value(PARAM_BOOL, 'Whether this call made the binding.'),
            'fence' => new external_value(
                PARAM_ALPHANUMEXT,
                'Why the caller does not hold the lease (no-identity, not-running, other-owner, other-execution, '
                    . 'lease-expired); empty when it does.',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }
}
