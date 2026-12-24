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
 * Report page for the CAT experiment suite.
 *
 * Shows the stored evaluation results of a run (metrics by scope, with a bar
 * chart) or the trend of key metrics across an experiment's runs (with a line
 * chart), using Moodle's built-in chart API. Reachable from the management page.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_catquizlab\local\report_builder;

$runid = (int) optional_param('runid', 0, PARAM_INT);
$experimentid = (int) optional_param('experimentid', 0, PARAM_INT);

$component = 'local_catquizlab';
$context = context_system::instance();

require_login();
require_capability('local/catquizlab:view', $context);

$url = new moodle_url('/local/catquizlab/report.php');
if ($runid !== 0) {
    $url->param('runid', (string) $runid);
} else if ($experimentid !== 0) {
    $url->param('experimentid', (string) $experimentid);
}

$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('report:heading', $component));
$PAGE->set_heading(get_string('report:heading', $component));

echo $OUTPUT->header();

// The same frame as every other CatQuizLab page: opening a run used to drop
// the reader out of the process they were in the middle of.
echo \local_catquizlab\output\shell::render('results', optional_param('experimentid', 0, PARAM_INT));

// The same frame as every other CatQuizLab page: opening a run used to
// drop the reader out of the process they were in the middle of.
echo \local_catquizlab\output\shell::render('results', $experimentid);
echo $OUTPUT->heading(get_string('report:heading', $component));

if ($runid !== 0) {
    local_catquizlab_render_run_report($runid, $component);
} else if ($experimentid !== 0) {
    local_catquizlab_render_experiment_report($experimentid, $component);
} else {
    echo $OUTPUT->notification(get_string('report:noselection', $component), 'info');
}

echo $OUTPUT->footer();

/**
 * Render the results of a single run: a metric table per scope and a bar chart.
 *
 * @param int $runid The run.
 * @param string $component The plugin component name.
 * @return void
 */
function local_catquizlab_render_run_report(int $runid, string $component): void {
    global $OUTPUT, $DB;

    if (!$DB->record_exists('local_catquizlab_run', ['id' => $runid])) {
        echo $OUTPUT->notification(get_string('report:nodata', $component), 'warn');
        return;
    }

    $report = report_builder::run_report($runid);
    echo $OUTPUT->heading(get_string('report:runtitle', $component, $report['cellkey']), 3);

    if ($report['scopes'] === []) {
        echo $OUTPUT->notification(get_string('report:nodata', $component), 'info');
        return;
    }

    foreach ($report['scopes'] as $scope => $metrics) {
        echo $OUTPUT->heading($scope, 4);
        $table = new html_table();
        $table->head = [get_string('report:metric', $component), get_string('report:value', $component)];
        foreach ($metrics as $metric => $value) {
            $table->data[] = [$metric, $value === null ? '—' : format_float($value, 4)];
        }
        echo \local_catquizlab\output\accessible_table::render($table);
    }

    $scalars = report_builder::run_scalars($runid);
    if ($scalars !== []) {
        $chart = new \core\chart_bar();
        $chart->set_title(get_string('report:runchart', $component));
        $series = new \core\chart_series(get_string('report:value', $component), array_values($scalars));
        $chart->add_series($series);
        $chart->set_labels(array_keys($scalars));
        echo $OUTPUT->render_chart($chart);
    }
}

/**
 * Render the trend of key metrics across an experiment's runs.
 *
 * @param int $experimentid The experiment.
 * @param string $component The plugin component name.
 * @return void
 */
function local_catquizlab_render_experiment_report(int $experimentid, string $component): void {
    global $OUTPUT, $DB;

    if (!$DB->record_exists('local_catquizlab_experiment', ['id' => $experimentid])) {
        echo $OUTPUT->notification(get_string('report:nodata', $component), 'warn');
        return;
    }

    $report = report_builder::experiment_report($experimentid);
    $haschart = false;
    $chart = new \core\chart_line();
    $chart->set_title(get_string('report:experimentchart', $component));
    $labels = [];

    $table = new html_table();
    $table->head = [
        get_string('report:metric', $component),
        get_string('report:mean', $component),
        get_string('report:sd', $component),
        get_string('report:cv', $component),
        get_string('report:runs', $component),
    ];

    // A row per metric and cell: the dispersion of a cell is replication noise, pooled over cells it is not
    // (report_builder::experiment_report()).
    foreach (report_builder::experiment_table_rows($report) as $row) {
        $stability = $row['stability'];
        $table->data[] = [
            s($row['metric'] . ' · ' . $row['cell']),
            ($stability['mean'] ?? null) === null ? '—' : format_float((float) $stability['mean'], 4),
            ($stability['sd'] ?? null) === null ? '—' : format_float((float) $stability['sd'], 4),
            ($stability['cv'] ?? null) === null ? '—' : format_float((float) $stability['cv'], 4),
            (int) ($stability['n'] ?? 0),
        ];
    }
    foreach ($report as $metric => $data) {
        if ($data['series'] !== []) {
            $chart->add_series(new \core\chart_series($metric, array_values($data['series'])));
            $labels = range(1, count($data['series']));
            $haschart = true;
        }
    }

    echo \local_catquizlab\output\accessible_table::render($table);

    if ($haschart) {
        $chart->set_labels(array_map('strval', $labels));
        echo $OUTPUT->render_chart($chart);
    }
}
