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
use local_catquizlab\local\attempt_replay;

/**
 * Have the server find out where the engine failed in the caller's own sitting.
 *
 * The browser the worker drives sees an error page with no debug information, because production sites do not show any.
 * So when a sitting fails, the worker asks here, and the server replays the question selection for that sitting inside a
 * transaction it rolls back. What it finds stays on the server, in the sitting's history, and is added to the failure the
 * worker reports next: "DivisionByZeroError at local/catquiz/classes/…/x.php:123". The worker is told the class only.
 *
 * Who is answered, how often and with what: attempt_replay (#222).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class diagnose_attempt extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'The catquizlab attempt that failed.'),
            'workerid' => new external_value(PARAM_ALPHANUMEXT, 'The calling worker: only the lease holder is answered (#222).'),
            'executionid' => new external_value(
                PARAM_INT,
                'The execution it was handed the sitting with (the claim\'s "executionid").'
            ),
            'generation' => new external_value(
                PARAM_ALPHANUMEXT,
                'The calling process\'s generation (#184): only the process that was handed the sitting is answered.',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Replay the selection and say whether it threw.
     *
     * @param int $attemptid The catquizlab attempt.
     * @param string $workerid The calling worker.
     * @param int $execution The calling execution.
     * @param string $generation The calling process's generation.
     * @return array<mixed>
     */
    public static function execute(int $attemptid, string $workerid, int $execution, string $generation = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), ['attemptid' => $attemptid, 'workerid' => $workerid,
            'executionid' => $execution, 'generation' => $generation]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/catquizlab:worker', $context);

        return attempt_replay::run(
            (int) $params['attemptid'],
            (string) $params['workerid'],
            (int) $params['executionid'],
            (string) $params['generation']
        );
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok'     => new external_value(PARAM_BOOL, 'Whether the engine returned a question.'),
            'reason' => new external_value(PARAM_ALPHANUMEXT, 'Why not, as a code; not-lease-holder for anybody but the '
                . 'process playing the sitting.'),
            'class'  => new external_value(PARAM_RAW, 'The exception class, when one was thrown. Where is in the history.'),
        ]);
    }
}
