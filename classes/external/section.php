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
use local_catquizlab\local\object_actions;
use local_catquizlab\local\progress_overview;
use local_catquizlab\local\request_mode;
use local_catquizlab\local\results_query;
use local_catquizlab\local\worker_launcher;
use local_catquizlab\output\results_page;
use local_catquizlab\output\sittings_view;

/**
 * A folded part of a page, made when it is opened (#199 AK03).
 *
 * The page says that the part is there; what it costs is paid by whoever opens it. Each part is named here with what it
 * takes; everything asks for the capability of the page it stands on. Reads only.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class section extends external_api {
    /** @var string[] The parts there are. */
    public const NAMES = ['resultsbasis', 'experimentruns', 'runactions', 'runsittings', 'workerlog', 'dbready'];

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'name' => new external_value(PARAM_ALPHA, 'The part'),
            'id' => new external_value(PARAM_INT, 'The experiment or worker it is of', VALUE_DEFAULT, 0),
            'filter' => new external_multiple_structure(new external_single_structure([
                'name' => new external_value(PARAM_ALPHA, 'A filter of the results page'),
                'value' => new external_value(PARAM_TEXT, 'Its value'),
            ]), 'The selection of the results page', VALUE_DEFAULT, []),
        ]);
    }

    /**
     * Make a part.
     *
     * @param string $name The part.
     * @param int $id The experiment or worker.
     * @param mixed[] $filter The selection.
     * @return array{html: string}
     */
    public static function execute(string $name, int $id = 0, array $filter = []): array {
        global $DB, $OUTPUT, $PAGE;

        ['name' => $name, 'id' => $id, 'filter' => $filter] = self::validate_parameters(
            self::execute_parameters(),
            ['name' => $name, 'id' => $id, 'filter' => $filter]
        );
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/catquizlab:view', $context);
        if (!in_array($name, self::NAMES, true)) {
            throw new \invalid_parameter_exception('section: ' . $name);
        }

        $html = '';
        $before = request_mode::declared();
        request_mode::view();
        try {
            switch ($name) {
                case 'experimentruns':
                    $DB->get_record('local_catquizlab_experiment', ['id' => $id], 'id', MUST_EXIST);
                    [$runs] = \local_catquizlab\local\run_levels::add([progress_overview::runs_of($id)]);
                    $html = $OUTPUT->render_from_template('local_catquizlab/progress_runs', $runs + ['experimentid' => $id]);
                    break;
                case 'runactions':
                    $run = $DB->get_record('local_catquizlab_run', ['id' => $id], '*', MUST_EXIST);
                    $bar = object_actions::more_of_run($run);
                    $html = $bar['buttons'] === [] ? get_string('actions:none', 'local_catquizlab') : object_actions::render($bar);
                    break;
                case 'runsittings':
                    $DB->get_record('local_catquizlab_run', ['id' => $id], 'id', MUST_EXIST);
                    $html = (new sittings_view($id, array_column($filter, 'value', 'name')))->render(false);
                    break;
                case 'workerlog':
                    $worker = $DB->get_record('local_catquizlab_worker', ['id' => $id], 'id, workerid', MUST_EXIST);
                    $tail = worker_launcher::log_tail((string) $worker->workerid, 10);
                    $html = \html_writer::tag('pre', s($tail !== '' ? $tail : '–'), ['class' => 'small mb-0', 'tabindex' => 0]);
                    break;
                case 'dbready':
                    // Infrastructure details: only for those who may run experiments, as on the settings page.
                    require_capability('local/catquizlab:execute', $context);
                    $html = \local_catquizlab\output\db_readiness_view::site();
                    break;
                default:
                    raise_memory_limit(MEMORY_EXTRA);
                    $given = array_column($filter, 'value', 'name');
                    $selection = array_intersect_key($given, array_flip(results_query::FILTERS));
                    // The view it stands under: what is said of scale results belongs to the views made of them.
                    $tab = array_key_exists($given['tab'] ?? '', results_page::tabs()) ? $given['tab'] : 'overview';
                    if ($id > 0) {
                        $selection['experimentid'] = $id;
                    }
                    $PAGE->set_url('/local/catquizlab/results.php', $selection);
                    $html = (new results_page(new results_query($selection), $tab, $selection))->render_basis($id);
            }
        } finally {
            request_mode::reset($before);
        }

        return ['html' => (string) $html];
    }

    /**
     * What it returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure(['html' => new external_value(PARAM_RAW, 'The part, rendered')]);
    }
}
