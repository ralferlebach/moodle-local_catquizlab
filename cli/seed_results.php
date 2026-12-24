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
 * Results to look at, for the interface test of the plots (#105, section 10).
 *
 * An experiment over two strategies, each run with collected sittings whose
 * traces are shaped as the engine keeps them, and one twin family across both
 * runs. Prints PLOTS_EXPERIMENTID=<id>.
 *
 * Options: --persons=20 (sittings per run), --label=PLOTS (prints <label>_EXPERIMENTID):
 * --persons=2000 --label=LARGE is the large experiment of the export test (#121); --invalid --label=INVALID
 * one whose sittings are collected and none valid (#130); --strategies=all --label=FILTERS one run per strategy the
 * installed engine can play (#122); --length=625 --identical --label=DENSITY sittings of 625 questions on the same
 * coordinates (#143).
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
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;
use local_catquizlab\local\registry;
use local_catquizlab\local\test_flow;

\local_catquizlab\local\cli_admin::login();

[$options] = cli_get_params(['persons' => 20, 'label' => 'PLOTS', 'invalid' => false, 'strategies' => 'fastest,allsubs',
    'length' => 6, 'identical' => false]);
// Option --length: questions a sitting (#143: 625, every one alike); --identical: every person of a run the same
// ability and path, so that their sittings are the same point — a density marker, not a pile.
$length = max(6, (int) $options['length']);
$identical = !empty($options['identical']);
// Option --invalid: collected, but without a final ability — none of them valid (#130).
$invalid = !empty($options['invalid']);
$persons = max(1, (int) $options['persons']);
$label = (string) preg_replace('/[^A-Z0-9_]/', '', strtoupper((string) $options['label']));
$label = $label !== '' ? $label : 'PLOTS';

$definition = experiment_definition::example_baseline();
$definition['name'] = ucfirst(strtolower($label)) . ' ' . date('Ymd-His');
// Option --strategies: a list, or "all" — every strategy the installed engine can play (#122: six strategies in
// one menu). One that the engine cannot play is left out and said, not seeded as a run nobody could have made.
$strategies = $options['strategies'] === 'all'
    ? array_keys(\local_catquizlab\local\strategy_catalog::CAPABILITIES)
    : array_values(array_filter(array_map('trim', explode(',', (string) $options['strategies']))));
$playable = [];
foreach ($strategies as $strategy) {
    $probe = experiment_definition::example_baseline();
    $probe['strategy'] = $strategy;
    if (experiment_service::validate($probe)['valid']) {
        $playable[] = $strategy;
    } else {
        cli_writeln('left out (the installed engine cannot play it): ' . $strategy);
    }
}
if (count($playable) < 2) {
    cli_error('Fewer than two strategies to seed: ' . implode(', ', $playable));
}
$definition['sweep']['factors']['strategy'] = $playable;
// Six questions a sitting: within the budgets, so that the sittings are valid ones.
$definition['budgets']['global'] = ['minitems' => 3, 'maxitems' => max(30, $length)];
$definition['budgets']['subscale'] = ['minitems' => 1, 'maxitems' => max(10, $length)];
// An SE bound the seeded sittings keep: six items give a standard error of up to about 1.5 at the edges of the ability
// range. The runs are judged by their design (#112), as a real run is by its engine test; the sittings are meant to be
// valid ones.
$definition['budgets']['se'] = ['min' => 0.35, 'max' => 2.5];
$definition['persons']['count'] = $persons;
$definition['pool']['scales'] = ['categories' => 1, 'subcategories' => 1, 'itemspersubscale' => 6];
$experimentid = (int) experiment_service::save($definition)['id'];
experiment_service::create_sweep($experimentid);

mt_srand(105);
$base = [[1.2, -0.5], [0.8, 0.3], [1.5, 1.1], [1.0, -1.2], [0.9, 0.6], [1.3, -0.1]];
$items = [];
for ($k = 0; $k < $length; $k++) {
    $items[] = $base[$k % 6];
}
$responsepattern = [1.0, 0.0, 1.0, 1.0, 0.0, 1.0];
foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => $experimentid], 'id ASC') as $run) {
    \local_catquizlab\local\run_lifecycle::set_status((int) $run->id, registry::STATUS_FINISHED, 'seeded');
    for ($i = 1; $i <= $persons; $i++) {
        if ($identical) {
            mt_srand(105);
        }
        $truth = round((mt_rand() / mt_getrandmax() - 0.5) * 5, 3);
        $played = [];
        $path = [];
        foreach ($items as $k => [$a, $b]) {
            $played[(string) (11 + $k)] = ['id' => (string) (11 + $k), 'componentid' => (string) (11 + $k),
                'catscaleid' => '5', 'model' => 'raschbirnbaum', 'discrimination' => (string) $a,
                'difficulty' => (string) $b, 'guessing' => '0'];
            $estimate = round($truth + (mt_rand() / mt_getrandmax() - 0.5) * 2 / ($k + 1), 4);
            $path[] = ['step' => $k + 1, 'abilities' => ['1' => $estimate, '5' => $estimate]];
        }
        $last = end($path);
        $final = $last === false ? $truth : $last['abilities']['1'];
        $finaltheta = $invalid ? [] : ['finaltheta' => $final];
        $information = 0.0;
        foreach ($played as $item) {
            $information += test_flow::item_information($item, $final);
        }
        $personid = $DB->insert_record('local_catquizlab_person', (object) [
            'runid' => $run->id, 'twinid' => sprintf('r001-t%05d', $i), 'twinindex' => $i, 'stratum' => 'subscalevariation',
            'severity' => 'medium', 'abilityglobal' => $truth,
            'profilejson' => json_encode(['global' => $truth, 'categories' => [[
                'theta' => $truth + 0.3, 'subscales' => [['theta' => $truth + 0.5], ['theta' => $truth - 0.4]],
            ]]]),
            'timecreated' => time(), 'timemodified' => time(),
        ]);
        $attemptid = $DB->insert_record('local_catquizlab_attempt', (object) [
            'runid' => $run->id, 'personid' => $personid, 'status' => attempt_scheduler::STATUS_COLLECTED, 'tries' => 1,
            'runtimems' => 4000, 'timecreated' => time(), 'timemodified' => time(),
            'tracejson' => json_encode([
                'finalse' => 1 / sqrt($information), 'finalsesource' => 'engine-root', 'information' => $information,
                'items' => array_keys($played), 'nitems' => count($played),
                'stopreason' => 'Reached maximum number of questions', 'scaleabilities' => [],
                'abilitypath' => $path,
                // Answered, some right and some wrong: a sitting whose validity can be judged (#112).
                'responses' => array_combine(
                    array_map('intval', array_keys($played)),
                    array_map(static fn(int $k): float => $responsepattern[$k % 6], array_keys(array_values($played)))
                ),
                'progress' => ['playedquestions' => $played, 'responses' => [], 'activescales' => [5],
                    'droppedscales' => [], 'lockedscales' => []],
            ] + $finaltheta),
        ]);
        attempt_history::record($attemptid, attempt_history::COLLECTED, ['tryno' => 1]);
        attempt_history::record_outcome_reason($attemptid, 'Reached maximum number of questions');
    }
}

cli_writeln($label . '_EXPERIMENTID=' . $experimentid);
