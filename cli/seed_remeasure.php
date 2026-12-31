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
 * Seed a finished experiment with sittings that failed for good, for the page "Measure again" (#215).
 *
 * Two classical runs set up in the real engine. In the first, all sittings but one have used up their attempts before the
 * first question was stored; the last one and the second run are regular. Everything a new measurement needs is as the
 * setup made it, so the failed ones can be chosen.
 *
 *     php local/catquizlab/cli/seed_remeasure.php [--persons=4]
 *
 * Prints REMEASURE_EXPERIMENTID=<id>, REMEASURE_RUNID=<id of the first run> and REMEASURE_FAILED=<number>.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\completion_contract;
use local_catquizlab\local\engine_policy;
use local_catquizlab\local\environment;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_orchestrator;

[$options] = cli_get_params(['help' => false, 'persons' => 4], ['h' => 'help']);
if ($options['help']) {
    cli_writeln('Seed a finished experiment with sittings that failed for good (#215). See the file header.');
    exit(0);
}
\local_catquizlab\local\cli_admin::login();
if (!environment::engine_available() || !environment::adaptivequiz_available()) {
    cli_problem('Needs local_catquiz and mod_adaptivequiz.');
    exit(1);
}
if (\local_catquizlab\local\experiment_container::ensure_course() <= 0) {
    cli_problem('The experiment course could not be created.');
    exit(1);
}
$definition = experiment_definition::example_baseline();
$definition['name'] = 'Issue 215 measure again ' . date('His');
$definition['persons']['count'] = max(2, (int) $options['persons']);
$definition['replications'] = 2;
$definition['pool']['scales'] = ['categories' => 2, 'subcategories' => 2, 'itemspersubscale' => 3];
$definition['budgets']['global']['minitems'] = 2;
$definition['budgets']['subscale']['minitems'] = 1;
$experimentid = (int) experiment_service::save($definition)['id'];
$runs = array_map('intval', experiment_service::create_sweep($experimentid)['runs']);
$failed = 0;
foreach ($runs as $n => $runid) {
    run_lifecycle::set_status($runid, registry::STATUS_SCHEDULED, 'seed_remeasure');
    $done = run_orchestrator::setup($runid);
    if (!$done['ok']) {
        cli_problem('Run ' . $runid . ' could not be set up: ' . json_encode($done));
        exit(1);
    }
    engine_policy::check($runid);
    $sittings = array_map('intval', array_keys($DB->get_records('local_catquizlab_attempt', ['runid' => $runid], 'id', 'id')));
    foreach ($sittings as $i => $id) {
        $fails = $n === 0 && $i < count($sittings) - 1;
        attempt_history::record($id, attempt_history::STARTED, ['executionid' => $id]);
        attempt_history::record($id, $fails ? attempt_history::FAILED : attempt_history::COLLECTED, ['executionid' => $id]
            + ($fails ? ['reasoncode' => 'navigation_timeout', 'detail' => 'Navigation timeout of 60000 ms exceeded'] : []));
        $DB->update_record('local_catquizlab_attempt', (object) ['id' => $id, 'executionid' => $id, 'tries' => $fails ? 3 : 1,
            'status' => $fails ? attempt_scheduler::STATUS_FAILED : attempt_scheduler::STATUS_COLLECTED,
            'lasterror' => $fails ? 'Navigation timeout of 60000 ms exceeded' : null, 'timemodified' => time(),
            'completionjson' => $fails ? null : json_encode(['rules' => completion_contract::RULES, 'source' => 'seed',
                'class' => completion_contract::REGULAR, 'end' => 'fixed_form_complete'])]);
        $failed += (int) $fails;
    }
    run_lifecycle::set_status($runid, registry::STATUS_FINISHED, 'seed_remeasure');
}
cli_writeln('REMEASURE_EXPERIMENTID=' . $experimentid);
cli_writeln('REMEASURE_RUNID=' . $runs[0]);
cli_writeln('REMEASURE_FAILED=' . $failed);
