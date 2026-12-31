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

namespace local_catquizlab\output;

use local_catquizlab\local\experiment_order;
use local_catquizlab\local\experiment_status;
use local_catquizlab\local\situation;

/**
 * The one page frame every CatQuizLab page renders inside.
 *
 * The navigation existed on `index.php` and nowhere else, so opening a run or a
 * result dropped the reader out of the process they were in the middle of and
 * onto a page that looked like it belonged somewhere else. Worse, the tabs were
 * cut by object — "experiments and runs", "settings" — rather than by the work,
 * so there was no place that meant "what is happening right now".
 *
 * Four steps, in the order the work happens:
 *
 *   1. Vorbereitung      — can this installation run anything
 *   2. Experimentenplan  — what shall be run
 *   3. Verlauf           — what is happening
 *   4. Ergebnisse        — what came out
 *
 * Settings are not a step. They are reached from preparation, where somebody
 * setting an installation up is already looking.
 *
 * The chosen experiment travels with the reader: every page keeps it in its
 * links, so moving between steps does not mean choosing it again.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class shell {
    /** @var bool Whether the frame has already gone out in this request. */
    protected static $rendered = false;

    /** @var string Step 1: is the installation able to run anything. */
    public const STEP_PREPARE = 'prepare';

    /** @var string Step 2: what shall be run. */
    public const STEP_PLAN = 'plan';

    /** @var string Step 3: what is happening. */
    public const STEP_PROGRESS = 'progress';

    /** @var string Step 4: what came out. */
    public const STEP_RESULTS = 'results';

    /**
     * Step 5: what happened, in order, in one place.
     *
     * Not a debug detail tucked away behind a setting. When something goes
     * wrong the first question is always what happened and in what order, and
     * answering it meant reading four panels on three tabs and a task log — so
     * people asked here instead, which is slower for everybody.
     *
     * @var string
     */
    public const STEP_LOGS = 'logs';

    /**
     * The four steps, in order, with where each one lives.
     *
     * @return array<string, string>
     */
    public static function steps(): array {
        return [
            self::STEP_PREPARE  => '/local/catquizlab/index.php',
            self::STEP_PLAN     => '/local/catquizlab/index.php',
            self::STEP_PROGRESS => '/local/catquizlab/runs.php',
            self::STEP_RESULTS  => '/local/catquizlab/results.php',
            self::STEP_LOGS     => '/local/catquizlab/logs.php',
        ];
    }

    /**
     * Render the frame: title, experiment selector, state, and the four steps.
     *
     * @param string $current Which step this page belongs to.
     * @param int $experimentid The experiment in context, or 0.
     * @param bool $live With what is at work now, directly under the selection (#220); the page keeps it current.
     * @return string
     */
    public static function render(string $current, int $experimentid = 0, bool $live = false): string {
        global $OUTPUT, $DB;

        // An id for an experiment that has been deleted, or was never there,
        // would otherwise leave the reader scoped to nothing: an empty results
        // page that looks like a broken query rather than a stale bookmark.
        if ($experimentid > 0 && !$DB->record_exists('local_catquizlab_experiment', ['id' => $experimentid])) {
            $experimentid = 0;
        }

        // Once per request, whatever the page does. Several pages call this from
        // more than one branch — a confirmation dialogue and the main output,
        // say — and a branch that falls through to another produced the frame
        // twice: two tab rows, two experiment selectors, and a reader with two
        // places to answer the same question.
        if (self::$rendered) {
            return '';
        }
        self::$rendered = true;

        return $OUTPUT->render_from_template('local_catquizlab/shell', self::context($current, $experimentid) + [
                // From the memo of the same snapshot the status bar is made of.
                'live' => $live ? \local_catquizlab\local\live_overview::render(
                    $experimentid,
                    experiment_status::snapshot($experimentid)
                ) : '',
            ])
            . $OUTPUT->render_from_template(
                'local_catquizlab/processmodel',
                \local_catquizlab\local\process_model::chain($current, $experimentid)
            );
    }

    /**
     * Forget that the frame was rendered.
     *
     * For tests, which run several page renders in one process.
     *
     * @return void
     */
    public static function reset_for_testing(): void {
        self::$rendered = false;
    }

    /**
     * Everything the frame shows.
     *
     * @param string $current Which step this page belongs to.
     * @param int $experimentid The experiment in context, or 0.
     * @return array<mixed>
     */
    public static function context(string $current, int $experimentid = 0): array {
        global $DB;

        $component = 'local_catquizlab';

        $steps = [];
        $number = 0;
        foreach (self::steps() as $key => $path) {
            $number++;
            $params = $experimentid > 0 ? ['experimentid' => $experimentid] : [];
            if ($key === self::STEP_PREPARE) {
                $params['tab'] = 'setup';
            } else if ($key === self::STEP_PLAN) {
                $params['tab'] = 'experiments';
            }

            $steps[] = [
                'key'     => $key,
                'number'  => $number,
                'label'   => get_string('step:' . $key, $component),
                'url'     => (new \moodle_url($path, $params))->out(false),
                'current' => $key === $current,
            ];
        }

        // The selector is on every step, because the question "which
        // experiment" does not stop being relevant when the reader moves from
        // planning to watching.
        // Every experiment A–Z (#153), not the 50 changed last: the one in view is always in it, and the list is
        // searchable by typing (core/form-autocomplete), so length is no reason to cut it.
        $experiments = [];
        $rows = experiment_order::sort($DB->get_records('local_catquizlab_experiment', null, '', 'id, name'));
        foreach ($rows as $row) {
            $experiments[] = [
                'id'       => (int) $row->id,
                // Unescaped here: the template escapes, once (escaped twice, "&" showed as "&amp;", #152).
                'name'     => format_string($row->name, true, ['escape' => false]),
                'selected' => (int) $row->id === $experimentid,
            ];
        }

        $verdict = situation::assess();

        // One status for the experiment in view, from one snapshot (#128): the
        // same the progress card, the run summary and the live poll show.
        $status = experiment_status::snapshot($experimentid);
        if ($status !== null) {
            $next = $status['next'];
            // The next step, unless it is only "go to the page you are on".
            $status['shownext'] = $next['post'] || $next['kind'] === 'problems' || $next['step'] !== $current;
            $status['badge'] = ['ok' => 'success', 'active' => 'info', 'warn' => 'warning', 'problem' => 'danger'][$status['tone']];
            // The badge in the names both Bootstrap lines know: background and a text colour of enough contrast.
            $status['badgeclass'] = 'bg-' . $status['badge'] . ($status['badge'] === 'warning' ? ' text-dark' : ' text-white');
            unset($status['progress'], $status['runner']);
        }

        return [
            'title'        => get_string('pluginname', $component),
            'steps'        => $steps,
            'experiments'  => $experiments,
            'hasexperiments' => $experiments !== [],
            'experimentid' => $experimentid,
            'selectclass'  => bs::select(),
            'selecturl'    => (new \moodle_url(self::steps()[$current] ?? '/local/catquizlab/index.php'))->out(false),
            // Beside the selector, and only on the plan step: creating an
            // experiment is a planning action, and offering it from Results is
            // an invitation to leave the thing being read.
            'newurl'       => $current === self::STEP_PLAN
                ? (new \moodle_url('/local/catquizlab/experiment.php'))->out(false)
                : '',
            'currentstep'  => $current,
            // The installation's verdict where no experiment is chosen; with
            // one, its status bar says what matters about it.
            'situation'    => $status === null ? $verdict : null,
            'status'       => $status,
            'settingsurl'  => (new \moodle_url('/local/catquizlab/index.php', ['tab' => 'settings']))->out(false),
        ];
    }
}
