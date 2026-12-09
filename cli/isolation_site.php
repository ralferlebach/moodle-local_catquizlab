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
 * What the site's database says before a measurement's one-shot call starts (2026120900, #181 D): plugin and engine
 * versions, the worker's Node path, experiments in progress. Read only; one JSON object on stdout. The site's
 * configuration (database, dataroot, URL, test-site flag) is cli/isolation_check.php, which needs no database.
 *
 *     php local/catquizlab/cli/isolation_site.php
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');

$versions = [];
foreach (['local_catquizlab', 'local_catquiz', 'mod_adaptivequiz', 'adaptivequizcatmodel_catquiz'] as $component) {
    $versions[$component] = (string) get_config($component, 'version');
}
$out = [
    'versions' => $versions + ['moodle' => (string) $CFG->release],
    'workernode' => (string) get_config('local_catquizlab', 'worker_node_path'),
    'experimentsrunning' => $DB->count_records_select(
        'local_catquizlab_experiment',
        'status = :running',
        ['running' => \local_catquizlab\local\experiment_service::STATUS_RUNNING]
    ),
];

echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
