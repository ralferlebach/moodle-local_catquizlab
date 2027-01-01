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
 * Hands out the figures the hub computed for a run the same account sent (#203).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hub_fetch_results extends external_api {
    /**
     * Describes the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'runref' => new external_value(PARAM_ALPHANUM, 'The run reference of the submission.'),
        ]);
    }

    /**
     * The figures of a run.
     *
     * @param string $runref The run reference.
     * @return array<mixed>
     */
    public static function execute(string $runref): array {
        global $USER;

        $params = self::validate_parameters(self::execute_parameters(), ['runref' => $runref]);

        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/catquizlab:hubtransfer', $context);
        hub::require_role();

        // Another account's run is not told apart from none at all.
        $entry = hub::find($params['runref'], (int) $USER->id);
        $state = $entry ? self::state($entry) : 'unknown';

        return [
            'available'   => $state === 'ready',
            'state'       => $state,
            'resultsjson' => $state === 'ready' ? (string) $entry?->resultjson : '',
            'message'     => get_string('hub:state:' . $state, 'local_catquizlab'),
        ];
    }

    /**
     * Where an entry stands, in a word that does not depend on the language.
     *
     * @param \stdClass $entry The entry.
     * @return string
     */
    public static function state(\stdClass $entry): string {
        return [hub::PENDING => 'pending', hub::READY => 'ready', hub::FAILED => 'failed'][(int) $entry->status] ?? 'pending';
    }

    /**
     * Describes the return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'available'   => new external_value(PARAM_BOOL, 'True when the figures are here.'),
            'state'       => new external_value(PARAM_ALPHA, 'unknown, pending, ready or failed.'),
            'resultsjson' => new external_value(PARAM_RAW, 'The figures and their comparison with the submitted ones, as JSON.'),
            'message'     => new external_value(PARAM_TEXT, 'Human-readable status.'),
        ]);
    }
}
