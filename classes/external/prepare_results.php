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

namespace local_catquizlab\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_catquizlab\local\result_snapshots;
use local_catquizlab\local\results_query;
use local_catquizlab\task\build_snapshots;

/**
 * A page's request for the snapshot of the finished selection it had to compute (#199 AK04).
 *
 * The page view itself writes nothing; this is a call of its own, by POST with the session key, for whoever may see the
 * results. It queues the build once and tells whether there is one to wait for.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class prepare_results extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'experimentid' => new external_value(PARAM_INT, 'The experiment'),
            'filter' => new external_multiple_structure(new external_single_structure([
                'name' => new external_value(PARAM_ALPHA, 'A filter of the results page'),
                'value' => new external_value(PARAM_TEXT, 'Its value'),
            ]), 'The selection', VALUE_DEFAULT, []),
        ]);
    }

    /**
     * Queue the build of a finished selection.
     *
     * @param int $experimentid The experiment.
     * @param mixed[] $filter The selection: name and value.
     * @return array{queued: bool, finished: bool}
     */
    public static function execute(int $experimentid, array $filter = []): array {
        global $DB;

        ['experimentid' => $experimentid, 'filter' => $filter] = self::validate_parameters(
            self::execute_parameters(),
            ['experimentid' => $experimentid, 'filter' => $filter]
        );
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/catquizlab:view', $context);
        $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid], 'id', MUST_EXIST);

        $selection = array_intersect_key(array_column($filter, 'value', 'name'), array_flip(results_query::FILTERS));
        $runids = array_map('intval', $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$experimentid]));
        if (!in_array(true, result_snapshots::state($runids, $experimentid)['finished'], true)) {
            return ['queued' => false, 'finished' => false];
        }
        result_snapshots::touch($experimentid);

        return ['queued' => build_snapshots::queue($experimentid, $selection), 'finished' => true];
    }

    /**
     * What it returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'queued' => new external_value(PARAM_BOOL, 'Whether a build was queued by this call'),
            'finished' => new external_value(PARAM_BOOL, 'Whether any run of the experiment has finished'),
        ]);
    }
}
