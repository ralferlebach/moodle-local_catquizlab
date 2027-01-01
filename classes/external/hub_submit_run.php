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
use local_catquizlab\local\hub;

/**
 * Takes a finished run of another installation (#203).
 *
 * Only on an installation whose role is "hub". The account of the call is who sends: one per installation.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hub_submit_run extends external_api {
    /**
     * Describes the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'payload' => new external_value(PARAM_RAW, 'Run package as a JSON string.'),
            'hash'    => new external_value(PARAM_ALPHANUM, 'SHA-256 hash of the payload for integrity checking.'),
        ]);
    }

    /**
     * Take a run package.
     *
     * @param string $payload Run package as a JSON string.
     * @param string $hash SHA-256 hash of the payload.
     * @return array<mixed> What became of it.
     */
    public static function execute(string $payload, string $hash): array {
        global $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'payload' => $payload,
            'hash'    => $hash,
        ]);

        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/catquizlab:hubtransfer', $context);
        hub::require_role();

        try {
            $entry = hub::receive($params['payload'], $params['hash'], (int) $USER->id);
        } catch (\moodle_exception $e) {
            // Refused for what it is. Anything else (a database that does not answer) is an error of the call.
            if (!str_starts_with($e->errorcode, 'hub:')) {
                throw $e;
            }
            return ['accepted' => false, 'verified' => $e->errorcode !== 'hub:hashmismatch', 'state' => 'refused',
                'runref' => '', 'message' => $e->getMessage()];
        }

        return ['accepted' => true, 'verified' => true, 'state' => hub_fetch_results::state($entry),
            'runref' => $entry->runref, 'message' => get_string('hub:accepted', 'local_catquizlab')];
    }

    /**
     * Describes the return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'accepted' => new external_value(PARAM_BOOL, 'True when the hub has the run, now or already.'),
            'verified' => new external_value(PARAM_BOOL, 'True when the payload hash matched.'),
            'state'    => new external_value(PARAM_ALPHA, 'refused, pending, ready or failed.'),
            'runref'   => new external_value(PARAM_ALPHANUM, 'The name of the run between the two installations.'),
            'message'  => new external_value(PARAM_TEXT, 'Human-readable status.'),
        ]);
    }
}
