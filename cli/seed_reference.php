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

/**
 * Two finished experiments of one design, the second with the first as its CLASSIC reference: what a benchmark of the
 * comparison needs (#199 DoD01, re-audit 2026122400; cli/bench_http.php --pages=deficits).
 *
 * Seeds straight into the tables, no engine and no browser. Every answer is the oracle's draw for its twin and item, a
 * CLASSIC sitting plays the whole pool, and each execution records the engine as the lab does: so the pairs hold, and
 * what is measured is the full check and not an early refusal. Synthetic: never a result.
 *
 * Usage: php local/catquizlab/cli/seed_reference.php [--runs=10] [--persons=20] [--items=5]
 *   --runs=N     runs of the target, two targeted modes with N/2 replications; the source has N/2 CLASSIC runs
 *   --persons=N  people, and so sittings, per run
 *   --items=N    items on each of the four subscales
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
use local_catquizlab\local\classic_reference;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\item_identity;
use local_catquizlab\local\person_generator;
use local_catquizlab\local\registry;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\local\run_registry;
use local_catquizlab\local\run_revision;
use local_catquizlab\local\scale_provisioner;
use local_catquizlab\local\trace_digest;
use local_catquizlab\local\twin_response;

[$options] = cli_get_params(['runs' => 10, 'persons' => 20, 'items' => 5, 'help' => false], ['h' => 'help']);
if ($options['help']) {
    cli_writeln('php cli/seed_reference.php [--runs=10] [--persons=20] [--items=5]');
    exit(0);
}
\local_catquizlab\local\cli_admin::login();
$replications = max(1, intdiv((int) $options['runs'], 2));
$persons = max(1, (int) $options['persons']);
$peritems = max(2, (int) $options['items']);

/**
 * One run: its scales, its pool, its people, and a sitting of each with its history.
 *
 * @param \stdClass $run The run.
 * @param int $persons People.
 * @param int $peritems Items per subscale.
 * @param string $engine What an execution records of its engine.
 * @return void
 */
function seedreference_play(\stdClass $run, int $persons, int $peritems, string $engine): void {
    global $DB;

    $described = run_registry::describe($run);
    $strategy = (string) $described['strategy'];
    $replication = (int) $run->replication;
    $draws = $DB->get_record(
        'local_catquizlab_run',
        ['id' => $run->id],
        'id, masterseed, replication, manifestjson',
        MUST_EXIST
    );
    $now = time();
    $root = (int) $run->id * 100;
    $scales = [(object) ['runid' => $run->id, 'level' => scale_provisioner::LEVEL_ROOT, 'catscaleid' => $root,
        'parentcatscaleid' => 0, 'contextid' => 1, 'nodekey' => 'root', 'generation' => 1, 'categoryindex' => null,
        'subscaleindex' => null, 'timecreated' => $now]];
    $items = [];
    foreach ([1, 2, 3, 4] as $subscale) {
        $scales[] = (object) ['runid' => $run->id, 'level' => scale_provisioner::LEVEL_SUBSCALE, 'catscaleid' => $root + $subscale,
            'parentcatscaleid' => $root, 'contextid' => 1, 'nodekey' => "c1s$subscale", 'generation' => 1,
            'categoryindex' => 1, 'subscaleindex' => $subscale, 'timecreated' => $now];
        for ($n = 1; $n <= $peritems; $n++) {
            $key = item_identity::key($replication, (string) $described['model'], 1, $subscale, $n);
            $difficulty = round(sin(crc32($key) % 1000) * 1.5, 5);
            $items[$root * 100 + $subscale * 1000 + $n] = (object) ['runid' => $run->id,
                'questionid' => $root * 100 + $subscale * 1000 + $n, 'itemkey' => $key,
                'contentfp' => hash('sha256', "content|$key|$difficulty"),
                'fingerprint' => hash('sha256', "realised|$key|$difficulty"), 'model' => '2pl',
                'truedifficulty' => $difficulty, 'discrimination' => 1.2, 'guessing' => 0, 'truecategory' => 1,
                'truesubscale' => $subscale, 'assignedcatscaleid' => $root + $subscale,
                'truecatscaleid' => $root + $subscale, 'itemname' => $key, 'timecreated' => $now];
        }
    }
    $DB->insert_records('local_catquizlab_scalemap', $scales);
    $DB->insert_records('local_catquizlab_item', array_values($items));
    $items = [];
    foreach ($DB->get_records('local_catquizlab_item', ['runid' => $run->id], 'questionid ASC') as $item) {
        $items[(int) $item->questionid] = $item;
    }
    $logs = [];
    for ($i = 1; $i <= $persons; $i++) {
        $global = round(-1 + 2 * (($i * 7 + $replication) % 23) / 22, 5);
        $subs = array_map(static fn(int $s): array => ['index' => $s,
            'theta' => round($global + 0.4 * ($s - 2.5), 5)], [1, 2, 3, 4]);
        $profile = ['global' => $global, 'categories' => [['index' => 1, 'theta' => $global, 'subscales' => $subs]]];
        $person = (object) ['runid' => $run->id, 'stratum' => 'conforming', 'abilityglobal' => $global,
            'twinid' => person_generator::twin_id($replication, $i), 'twinindex' => $i,
            'profilejson' => json_encode($profile), 'timecreated' => $now];
        $person->id = $DB->insert_record('local_catquizlab_person', $person);
        $person = $DB->get_record('local_catquizlab_person', ['id' => $person->id], '*', MUST_EXIST);
        $trace = ['finaltheta' => $global + 0.1, 'finalse' => 0.3, 'finalsesource' => 'engine-root',
            'rootscaleid' => $root, 'items' => [],
            'responses' => [], 'progress' => ['playedquestions' => []], 'stopreason' => 'se', 'scaleabilities' => [],
            'scalestandarderrors' => [], 'scalesesource' => []];
        foreach ($items as $questionid => $item) {
            // CLASSIC plays the whole pool, a targeted mode the first half of every subscale.
            if ($strategy !== 'classic' && $questionid % 1000 > intdiv($peritems + 1, 2)) {
                continue;
            }
            $score = (float) twin_response::draw($draws, $person, $profile, $item, [], $questionid)['fraction'];
            $trace['items'][] = $questionid;
            $trace['responses'][$questionid] = $score;
            $trace['progress']['playedquestions'][] = ['id' => $questionid, 'fraction' => $score,
                'catscaleid' => (int) $item->assignedcatscaleid];
        }
        foreach ([1, 2, 3, 4] as $subscale) {
            $trace['scaleabilities'][$root + $subscale] = round(
                $subs[$subscale - 1]['theta'] + ($strategy === 'classic' ? 0.05 : 0.02 * (($i + $subscale) % 9) - 0.1),
                5
            );
            $trace['scalestandarderrors'][$root + $subscale] = $strategy === 'classic' ? 0.3 : 0.45;
            $trace['scalesesource'][$root + $subscale] = 'engine-scale';
        }
        $trace['nitems'] = count($trace['items']);
        $json = (string) json_encode($trace);
        $id = $DB->insert_record('local_catquizlab_attempt', (object) (['runid' => $run->id, 'personid' => $person->id,
            'status' => attempt_scheduler::STATUS_COLLECTED, 'tries' => 1, 'runtimems' => 30000, 'nextruntime' => 0,
            'tracejson' => $json, 'tracebytes' => strlen($json), 'timecreated' => $now, 'timemodified' => $now,
            'engineattemptid' => 900000000 + (int) $person->id] + trace_digest::fields($json)));
        $logs[] = (object) ['attemptid' => $id, 'runid' => $run->id, 'tryno' => 1, 'outcome' => attempt_history::STARTED,
            'runtimems' => null, 'timecreated' => $now, 'engine' => $engine];
        $logs[] = (object) ['attemptid' => $id, 'runid' => $run->id, 'tryno' => 1, 'outcome' => attempt_history::COLLECTED,
            'runtimems' => 30000, 'timecreated' => $now, 'engine' => null];
    }
    $DB->insert_records('local_catquizlab_attemptlog', $logs);
    run_revision::start((int) $run->id);
    run_lifecycle::set_status((int) $run->id, registry::STATUS_FINISHED, 'benchmark fixture');
}

$engine = \local_catquizlab\local\engine_use::now();
$made = [];
foreach (['source' => ['classic'], 'target' => ['lowestsub', 'relsubs']] as $side => $strategies) {
    $definition = experiment_definition::example_baseline();
    $definition['name'] = 'Bench reference ' . $side . ' ' . (2 * $replications) . '/' . $persons . ' ' . time();
    $definition['seed'] = 4711;
    $definition['replications'] = $replications;
    $definition['persons']['count'] = $persons;
    $definition['pool']['scales'] = ['categories' => 1, 'subcategories' => 4, 'itemspersubscale' => $peritems];
    $definition['budgets'] = ['global' => ['minitems' => 2, 'maxitems' => $side === 'source' ? 6 : 4 * $peritems],
        'subscale' => ['minitems' => 1, 'maxitems' => $peritems], 'se' => ['min' => 0.35, 'max' => 1.0]];
    $definition['sweep']['factors']['strategy'] = $strategies;
    $made[$side] = (int) experiment_service::save($definition)['id'];
    experiment_service::create_sweep($made[$side]);
    foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => $made[$side]], 'id ASC') as $run) {
        seedreference_play($run, $persons, $peritems, $engine);
    }
}
classic_reference::assign($made['target'], $made['source'], 'benchmark', (int) $USER->id);
$pairs = 0;
foreach (classic_reference::pair_rows($made['target']) as $row) {
    $pairs += $row['pairstatus'] === classic_reference::PAIRED ? 1 : 0;
}
cli_writeln((string) json_encode($made + ['pairs' => $pairs]));
// A sitting that answers everything right or wrong is not valid, as in the lab: a few of many.
exit($pairs >= 0.9 * 2 * $replications * $persons ? 0 : 1);
