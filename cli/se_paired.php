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
 * The paired fixture of the SE regression (#197 DoD02): CLASSIC, CAT (fastest) and ALLSUBS on the same simulated
 * persons and the same seeded pool (one experiment, a strategy sweep), 2PL, a root with two subscales, pilot questions
 * admitted. Two steps around the line's own preparation (cli/se_paired.sh runs them in order):
 *
 *     php cli/se_paired.php --define [--name=…]           the experiment, accepted into the line ("Defined experiment N.")
 *         [--persons=2] [--strategies=classic,fastest,allsubs]
 *     php cli/se_paired.php --pilots=K --experimentid=N   after preparation, before any worker: the K lowest question ids
 *                                                         of each run set to the engine's pilot status, caches purged
 *
 * A pilot in the engine's sense: parameters below "updated manually" and fewer responses than its threshold — it is
 * played and recorded as a pilot, and its answer does not enter the estimate or the standard error.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\execution_queue;
use local_catquizlab\local\experiment_definition;
use local_catquizlab\local\experiment_service;

[$options] = cli_get_params(
    ['define' => false, 'name' => '', 'persons' => 2, 'strategies' => 'classic,fastest,allsubs', 'pilots' => 0,
        'experimentid' => 0, 'help' => false],
    ['h' => 'help']
);
$admin = get_admin();
if (!$admin) {
    cli_error('No site administrator.');
}
\core\session\manager::set_user($admin);

if ($options['define']) {
    $d = experiment_definition::example_baseline();
    $d['name'] = $options['name'] !== '' ? (string) $options['name'] : 'SE regression: paired CLASSIC/CAT/ALLSUBS';
    $d['model'] = '2pl';
    $d['modelparams'] = ['discrimination' => experiment_definition::study_item_parameters()['discrimination']];
    $d['replications'] = 1;
    $d['persons']['count'] = max(1, (int) $options['persons']);
    $d['strategy'] = 'classic';
    $d['sweep']['factors']['strategy'] = explode(',', (string) $options['strategies']);
    $d['pilot'] = ['include' => true, 'ratio' => 50];
    $d['pool']['scales'] = ['categories' => 1, 'subcategories' => 2, 'itemspersubscale' => 8];
    $d['budgets'] = ['global' => ['minitems' => 8, 'maxitems' => 12], 'subscale' => ['minitems' => 3, 'maxitems' => 6],
        'se' => ['min' => 0.35, 'max' => 1.0]];
    $saved = experiment_service::save($d);
    if (!isset($saved['id']) || (int) $saved['id'] <= 0) {
        cli_error('Not defined: ' . json_encode($saved));
    }
    $accepted = execution_queue::accept_batch([(int) $saved['id']]);
    echo 'Defined experiment ' . (int) $saved['id'] . '. Accepted: ' . json_encode($accepted['ok']) . "\n";
    exit($accepted['ok'] ? 0 : 1);
}

if ((int) $options['pilots'] > 0 && (int) $options['experimentid'] > 0) {
    $marked = 0;
    foreach ($DB->get_records('local_catquizlab_run', ['experimentid' => (int) $options['experimentid']], 'id', 'id') as $run) {
        $maps = $DB->get_records('local_catquizlab_scalemap', ['runid' => $run->id], 'generation DESC', 'id, contextid', 0, 1);
        $contextid = $maps ? (int) reset($maps)->contextid : 0;
        $questions = array_map('intval', $DB->get_fieldset_select('local_catquizlab_item', 'questionid', 'runid = ?', [$run->id]));
        sort($questions);
        $chosen = array_slice($questions, 0, (int) $options['pilots']);
        foreach ($chosen as $questionid) {
            $DB->set_field('local_catquiz_itemparams', 'status', 0, ['componentid' => $questionid,
                'componentname' => 'question', 'contextid' => $contextid]);
            $marked++;
        }
        echo "run {$run->id} context {$contextid} items " . count($questions) . ' pilots ' . implode(',', $chosen) . "\n";
    }
    purge_all_caches();
    exit($marked > 0 ? 0 : 1);
}

echo "php cli/se_paired.php --define [--name=…] | --pilots=K --experimentid=N\n";
exit($options['help'] ? 0 : 2);
