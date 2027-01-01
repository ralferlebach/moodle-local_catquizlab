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

/**
 * External function: response oracle for the Puppeteer worker.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_catquizlab\local\environment;
use local_catquizlab\local\item_repository;
use local_catquizlab\local\materialiser;
use local_catquizlab\local\oracle_binding;
use local_catquizlab\local\test_binder;
use local_catquizlab\local\twin_response;

/**
 * Returns the answer a simulated person gives to a presented item.
 *
 * The worker is a dumb executor: for every question it reads from the real
 * attempt UI it calls this function, which is where all simulation logic will
 * live — the ground-truth ability profile, the IRT likelihood of the model
 * under test, seeded randomness, and (for the DPF sensitivity conditions)
 * deliberate local deviations. Keeping it server-side means the worker never
 * embeds any of the experiment logic.
 *
 * Stub scope (round E0): the endpoint authenticates, validates its parameters
 * and returns a well-formed "not ready" response. The actual likelihood
 * computation against the catmodel_* subplugins lands in E3.4.
 */
class oracle_answer extends external_api {
    /**
     * Describes the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'runid'      => new external_value(PARAM_INT, 'Lab run id the attempt belongs to.'),
            'questionid' => new external_value(PARAM_INT, 'Moodle question id of the presented item.'),
            'attemptid'  => new external_value(
                PARAM_INT,
                'Lab attempt the question belongs to. The worker calls this with its own token, '
                    . 'so the person cannot be inferred from the logged-in user.',
                VALUE_DEFAULT,
                0
            ),
            'qubaid'     => new external_value(
                PARAM_INT,
                'Question usage id, as rendered in the page markup. With the slot it identifies the '
                    . 'presented question; the browser never sees a question id.',
                VALUE_DEFAULT,
                0
            ),
            'slot'       => new external_value(PARAM_INT, 'Slot within the question usage.', VALUE_DEFAULT, 0),
            'workerid'   => new external_value(
                PARAM_ALPHANUMEXT,
                'The calling worker: only the lease holder is answered (#183).',
                VALUE_DEFAULT,
                ''
            ),
            'executionid' => new external_value(
                PARAM_INT,
                'The calling execution (the claim\'s executionid): only the lease holder is answered (#183).',
                VALUE_DEFAULT,
                0
            ),
            'generation' => new external_value(
                PARAM_ALPHANUMEXT,
                'The calling process\'s generation (#184, #222): only the process that was handed the sitting is answered.',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Return the simulated answer for one presented item.
     *
     * @param int $runid Lab run id.
     * @param int $questionid Moodle question id, or 0 to resolve from the usage.
     * @param int $attemptid The lab attempt, naming the person the worker is playing.
     * @param int $qubaid Question usage id from the page markup.
     * @param int $slot Slot within that usage.
     * @param string $workerid The calling worker.
     * @param int $execution The calling execution (described as executionid).
     * @param string|null $generation The calling process's generation; null for a caller within PHP that is no worker process.
     * @return array<mixed> The oracle response.
     */
    public static function execute(
        int $runid,
        int $questionid,
        int $attemptid = 0,
        int $qubaid = 0,
        int $slot = 0,
        string $workerid = '',
        int $execution = 0,
        ?string $generation = null
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'runid'      => $runid,
            'questionid' => $questionid,
            'attemptid'  => $attemptid,
            'qubaid'     => $qubaid,
            'slot'       => $slot,
            'workerid'   => $workerid,
            'executionid' => $execution,
            'generation' => $generation ?? '',
        ]);
        unset($params);

        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/catquizlab:worker', $context);

        if (!environment::engine_available() || !environment::adaptivequiz_available()) {
            return self::not_ready(get_string('oracle:notready', 'local_catquizlab'));
        }

        // The presented question, found by one bounded lookup of the slot shown and checked to be the sitting's
        // before anything is answered (#183, #173 AK09): the sitting of this run, its lease held by this worker and
        // execution, bound to the engine attempt behind the usage shown, in progress, the slot its newest. The page
        // identifies a question by usage and slot (question-{qubaid}-{slot}); a question id the caller supplies is
        // checked against the slot, never used instead of it.
        // Checked and answered with the sitting's lock held (order of 01.12.2026 §2.3, 0.7.93): a reclaim, a release or a
        // report — each under the same lock — cannot take the lease between the check and the answer. Held by another
        // call: a transient refusal, asked again.
        [$had, $answer] = \local_catquizlab\local\sitting_lock::run(
            $attemptid,
            0,
            static function () use ($runid, $attemptid, $qubaid, $slot, $questionid, $workerid, $execution, $generation): array {
                $presented = oracle_binding::presented(
                    $runid,
                    $attemptid,
                    $qubaid,
                    $slot,
                    $questionid,
                    $workerid,
                    $execution,
                    $generation
                );
                if (!$presented['ok']) {
                    return self::refused($presented['reason']);
                }
                // A binding that holds carries its run and person (oracle_binding::presented()).
                $run = $presented['run'];
                $person = $presented['person'];
                if ($run === null || $person === null) {
                    return self::refused(oracle_binding::NO_PERSON);
                }
                if (\local_catquizlab\local\course_gate::holds($runid, $attemptid, $execution)) {
                    // The course is about to be changed (#217). The worker has a question on its page and no request under
                    // way: it stays there until it is answered. Nothing is computed, nothing is lost.
                    return ['refusal' => \local_catquizlab\local\course_gate::REFUSAL, 'kind' => 'hold', 'retryable' => true]
                        + self::not_ready(get_string('oracle:hold', 'local_catquizlab'));
                }
                $resolved = self::resolve($run, $person, $presented['questionid']);
                if ($resolved === null) {
                    return self::not_ready(get_string('oracle:notready', 'local_catquizlab'));
                }
                $correct = self::compute($run, $presented['questionid'], $resolved);

                return [
                    'ready'    => true,
                    'fraction' => $correct['fraction'],
                    'choice'   => $correct['choice'],
                    'message'  => get_string('oracle:computed', 'local_catquizlab'),
                ];
            }
        );

        return $had ? $answer : self::refused(oracle_binding::BUSY);
    }

    /**
     * A refusal with its reason and kind (order of 01.12.2026 §2.3): structured, not a text the worker has to parse.
     *
     * @param string $reason The reason (oracle_binding).
     * @return array<mixed>
     */
    protected static function refused(string $reason): array {
        $kind = oracle_binding::kind($reason);

        return ['refusal' => $reason, 'kind' => $kind, 'retryable' => $kind === 'transient']
            + self::not_ready(get_string('oracle:refused', 'local_catquizlab', $reason));
    }

    /**
     * The run's test configuration and the item behind the question.
     *
     * @param \stdClass $run The run (id, testcmid, masterseed, replication, manifestjson).
     * @param \stdClass $person The sitting's person.
     * @param int $questionid The question version played in the slot.
     * @return array<mixed>|null ['item' => ..., 'person' => ...], or null when not answerable.
     */
    protected static function resolve(\stdClass $run, \stdClass $person, int $questionid): ?array {
        if (empty($run->testcmid)) {
            return null;
        }
        $config = test_binder::read_test_config((int) $run->testcmid);
        if ($config === null) {
            return null;
        }
        $item = item_repository::for_question((int) $config['contextid'], $questionid);
        if ($item === null) {
            return null;
        }

        return ['item' => $item, 'person' => $person];
    }

    /**
     * Compute the seed-deterministic response for a resolved item (twin_response, #155).
     *
     * @param \stdClass $run The run (id, masterseed, replication, manifestjson), read once per call (#183).
     * @param int $questionid The question id.
     * @param mixed[] $resolved The resolved item and person.
     * @return array{fraction: float, choice: int} The score fraction and chosen category.
     */
    protected static function compute(\stdClass $run, int $questionid, array $resolved): array {
        $truth = materialiser::ground_truth_for_question($questionid, (int) $run->id);
        $answer = twin_response::answer(
            $run,
            $resolved['person'],
            $truth,
            $resolved['item'],
            $questionid
        );

        return ['fraction' => $answer['fraction'], 'choice' => $answer['choice']];
    }

    /**
     * Build a well-formed "not ready" response.
     *
     * @param string $message The status message.
     * @return array<mixed> The response.
     */
    protected static function not_ready(string $message): array {
        return [
            'ready'    => false,
            'fraction' => 0.0,
            'choice'   => -1,
            'message'  => $message,
        ];
    }

    /**
     * Describes the return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ready'    => new external_value(PARAM_BOOL, 'True when a real answer was computed; false while the oracle is a stub.'),
            'fraction' => new external_value(PARAM_FLOAT, 'Score fraction in [0,1] for dichotomous items (0 when not ready).'),
            'choice'   => new external_value(PARAM_INT, 'Chosen answer category for polytomous items, or -1 when not applicable.'),
            'message'  => new external_value(PARAM_TEXT, 'Human-readable status or explanation.'),
            'refusal'  => new external_value(PARAM_ALPHANUMEXT, 'Refused: the reason code (oracle_binding).', VALUE_OPTIONAL, ''),
            'kind'     => new external_value(
                PARAM_ALPHA,
                'Refused: transient (ask again), hold (stay on the question and ask again until answered), lease (stop the '
                    . 'sitting), state or identity (hold it).',
                VALUE_OPTIONAL,
                ''
            ),
            'retryable' => new external_value(PARAM_BOOL, 'Refused for a passing reason: ask again.', VALUE_OPTIONAL, false),
        ]);
    }
}
