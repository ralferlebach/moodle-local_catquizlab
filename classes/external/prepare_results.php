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
use local_catquizlab\local\request_mode;
use local_catquizlab\local\result_snapshots;
use local_catquizlab\local\results_query;
use local_catquizlab\output\results_page;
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
            'tab' => new external_value(
                PARAM_ALPHA,
                'Compute the figures of this tab now, not only in the background',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /** @var int Seconds a request waits for another one that computes the same. */
    protected const WAIT = 25;

    /**
     * Queue the build of a finished selection; with a tab, compute that tab's figures now, once for everybody who asks.
     *
     * @param int $experimentid The experiment.
     * @param mixed[] $filter The selection: name and value.
     * @param string $tab The tab whose figures are wanted now, or ''.
     * @return array{queued: bool, finished: bool, ready: bool, direct: bool}
     */
    public static function execute(int $experimentid, array $filter = [], string $tab = ''): array {
        global $DB;

        ['experimentid' => $experimentid, 'filter' => $filter, 'tab' => $tab] = self::validate_parameters(
            self::execute_parameters(),
            ['experimentid' => $experimentid, 'filter' => $filter, 'tab' => $tab]
        );
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/catquizlab:view', $context);
        $DB->get_record('local_catquizlab_experiment', ['id' => $experimentid], 'id', MUST_EXIST);

        $selection = array_intersect_key(array_column($filter, 'value', 'name'), array_flip(results_query::FILTERS));
        $runids = array_map('intval', $DB->get_fieldset_select('local_catquizlab_run', 'id', 'experimentid = ?', [$experimentid]));
        if (!in_array(true, result_snapshots::state($runids, $experimentid)['finished'], true)) {
            return ['queued' => false, 'finished' => false, 'ready' => false, 'direct' => true];
        }
        result_snapshots::touch($experimentid);
        $queued = build_snapshots::queue($experimentid, $selection);
        if ($tab === '' || !array_key_exists($tab, results_page::tabs())) {
            return ['queued' => $queued, 'finished' => true, 'ready' => false, 'direct' => false];
        }

        return ['queued' => $queued, 'finished' => true] + self::compute($experimentid, $selection, $tab);
    }

    /**
     * Compute a tab's figures and store them: one request does, the others wait for it and find them there.
     *
     * @param int $experimentid The experiment.
     * @param string[] $selection The selection.
     * @param string $tab The tab.
     * @return array{ready: bool, direct: bool} ready: the page finds them; direct: they cannot be kept (an entry larger
     *     than one may be), and the page has to compute them itself.
     */
    protected static function compute(int $experimentid, array $selection, string $tab): array {
        global $PAGE;

        raise_memory_limit(MEMORY_EXTRA);
        \core_php_time_limit::raise(300);
        // The reader's other pages do not wait for this one.
        \core\session\manager::write_close();
        $selection = ['experimentid' => $experimentid] + $selection;
        ksort($selection);
        $PAGE->set_url('/local/catquizlab/results.php', $selection + ['tab' => $tab]);
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_snapshot')->get_lock(
            'view-' . hash('sha256', $tab . '|' . json_encode($selection) . '|' . current_language()),
            self::WAIT
        );
        if ($lock === false) {
            // Still computed by another request: asked again by the page.
            return ['ready' => false, 'direct' => false];
        }
        $there = static function () use ($tab, $selection, $experimentid): bool {
            result_snapshots::afresh();
            results_page::view($tab, $selection, $experimentid);

            return !results_page::$pending;
        };
        $before = request_mode::declared();
        request_mode::view();
        try {
            if ($there()) {
                // Computed while this one waited.
                return ['ready' => true, 'direct' => false];
            }
            result_snapshots::afresh();
            result_snapshots::building(static fn(): string => results_page::view($tab, $selection, $experimentid));
            // Part of it is still computed by another process: asked again by the page, never computed beside it.
            $elsewhere = results_page::$pending;
            $ready = $there();

            return ['ready' => $ready, 'direct' => !$ready && !$elsewhere];
        } finally {
            request_mode::reset($before);
            $lock->release();
        }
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
            'ready' => new external_value(PARAM_BOOL, 'Whether the tab finds its figures now'),
            'direct' => new external_value(PARAM_BOOL, 'Whether the page has to compute them itself: they cannot be kept'),
        ]);
    }
}
