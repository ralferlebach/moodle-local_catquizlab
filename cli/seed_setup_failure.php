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
 * Seed CLARA's stress test 2 for the browser (#186 DoD04): six runs, one finished, five whose setup failed.
 *
 * Six strategies, set up in the real engine. The last run is set up and its sittings collected with a regular end
 * (finished). The other five fail in materialisation the way CLARA's did — the engine cannot load their pools because
 * the revision changes under every load, induced through the engine's own test seam (catscale::$beforeload) for the
 * time of their setups only —, and then get what the operator gave them on CLARA: the circuit breaker's "reset and
 * continue". What is left is an experiment for the interface's one Continue.
 *
 *     php local/catquizlab/cli/seed_setup_failure.php [--persons=2] [--categories=2 --subcategories=2 --items=3]
 *
 * Prints CONTINUE_EXPERIMENTID=<id> and CONTINUE_FINISHED_RUNID=<id>.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\circuit_breaker;
use local_catquizlab\local\completion_contract;
use local_catquizlab\local\environment;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_orchestrator;

[$options] = cli_get_params(['help' => false, 'persons' => 2, 'categories' => 2, 'subcategories' => 2, 'items' => 3,
    'name' => 'Issue 186 stress test 2', 'play' => false], ['h' => 'help']);
// Option --play (#186 DoD02, re-audit 05.12.2026 §4): the run that worked is left ready, to be played for real by the workers
// (continue_check.php --play-finished) before the breaker's reset of the five — never finished by a status alone.
$play = !empty($options['play']);
if ($options['help']) {
    cli_writeln('Seed six runs, one finished and five whose setup failed (#186). See the file header.');
    exit(0);
}
\local_catquizlab\local\cli_admin::login();
if (
    !environment::engine_available() || !environment::adaptivequiz_available() || !class_exists('\local_catquiz\catscale')
        || !property_exists('\local_catquiz\catscale', 'beforeload')
) {
    cli_problem('Needs local_catquiz with its pool seams and mod_adaptivequiz.');
    exit(1);
}

// The experiment course, as the setup wizard makes it: a run's items go into its experiment's question category in
// that course. On a fresh site (the acceptance job of #186 on GitHub, 03.12.2026) there was none, every
// materialisation returned nothing ("stage-returned-no-result") — locally the development site had it already.
if (\local_catquizlab\local\experiment_container::ensure_course() <= 0) {
    cli_problem('The experiment course could not be created.');
    exit(1);
}
$definition = experiment_definition::example_baseline();
$definition['name'] = (string) $options['name'];
$definition['persons']['count'] = max(1, (int) $options['persons']);
$definition['pool']['scales'] = ['categories' => (int) $options['categories'],
    'subcategories' => (int) $options['subcategories'], 'itemspersubscale' => (int) $options['items']];
$definition['budgets']['global']['minitems'] = 2;
// A budget every strategy can meet with this tree: "all subscales" asks each subscale's minimum within the global maximum.
$subscales = max(1, (int) $options['categories'] * (int) $options['subcategories']);
$maxitems = (int) ($definition['budgets']['global']['maxitems'] ?? 250);
$definition['budgets']['subscale']['minitems'] = max(1, min(
    (int) ($definition['budgets']['subscale']['minitems'] ?? 3),
    intdiv($maxitems, $subscales)
));
$definition['sweep']['factors']['strategy'] = ['classic', 'fastest', 'allsubs', 'highestsub', 'lowestsub', 'relsubs'];
$experimentid = (int) experiment_service::save($definition)['id'];
$runs = array_map('intval', experiment_service::create_sweep($experimentid)['runs']);
// Scheduled as a start leaves them, without the setup task a start queues: the setups are this script's, and a cron
// running meanwhile must not take one of them.
foreach ($runs as $runid) {
    run_lifecycle::set_status($runid, \local_catquizlab\local\registry::STATUS_SCHEDULED, 'seed_setup_failure');
}
// The setups are this script's.
$DB->delete_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run']);
$setup = static function (int $runid): array {
    for ($try = 0; $try <= 10; $try++) {
        $result = run_orchestrator::setup($runid);
        if (empty($result['transient'])) {
            break;
        }
    }
    run_lifecycle::provisioned($runid, !empty($result['ok']), (string) ($result['reason'] ?? ''));

    return $result;
};

// The one that worked: set up; with --play left ready for the workers, otherwise (the browser's seed, #186 DoD04)
// its sittings collected with a regular end and finished.
$finished = array_pop($runs);
if ($finished === null) {
    cli_error('The sweep created no run.');
}
$result = $setup($finished);
if (empty($result['ok'])) {
    cli_problem("Run {$finished} could not be set up: " . ($result['reason'] ?? ''));
    exit(1);
}
if (!$play) {
    $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_COLLECTED, ['runid' => $finished]);
    $DB->set_field(
        'local_catquizlab_attempt',
        'completionjson',
        json_encode(['class' => completion_contract::REGULAR]),
        ['runid' => $finished]
    );
    run_lifecycle::set_status($finished, registry::STATUS_FINISHED, 'seed_setup_failure');
}

// The five: their pools unloadable while they are set up.
\local_catquiz\catscale::$beforeload = static function (): void {
    \local_catquiz\local\pool_revision::all_changed();
};
foreach ($runs as $runid) {
    $result = $setup($runid);
    cli_writeln("run {$runid}: " . (!empty($result['ok']) ? 'ok' : 'failed: ' . ($result['reason'] ?? '')));
}
\local_catquiz\catscale::$beforeload = null;
// What the operator did on CLARA — with --play after the played run is finished (continue_check.php does it then).
foreach ($play ? [] : $runs as $runid) {
    $reset = circuit_breaker::reset_and_continue($runid);
    cli_writeln("run {$runid}: breaker reset " . (!empty($reset['ok']) ? 'done' : 'refused: ' . ($reset['reason'] ?? '')));
}
$DB->delete_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\orchestrate_run']);
cli_writeln('CONTINUE_EXPERIMENTID=' . $experimentid);
cli_writeln('CONTINUE_FINISHED_RUNID=' . $finished);
