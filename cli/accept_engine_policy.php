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
 * A run held because the engine's minimum population or time penalty changed since it started: what was recorded,
 * what is in force, and the operator's decision (order of 01.12.2026 §2.1, engine_policy).
 *
 * A dry run by default: writes nothing. --apply with a note records the policy in force as accepted for the run; from
 * then on the run hands out again under it. The sittings in play when the change was seen are listed in the run log.
 *
 *     php local/catquizlab/cli/accept_engine_policy.php --runid=128
 *     php local/catquizlab/cli/accept_engine_policy.php --runid=128 --apply --note="minimum set to 0 on purpose, …"
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\engine_policy;
use local_catquizlab\local\run_log;

[$options] = cli_get_params(['runid' => 0, 'apply' => false, 'note' => '', 'help' => false], ['h' => 'help']);
$runid = (int) $options['runid'];
if ($options['help'] || $runid <= 0) {
    echo "The engine settings a run is played under (order of 01.12.2026 §2.1).\n"
        . "  --runid=N              Dry run: recorded, in force, changed or not.\n"
        . "  --apply --note=\"…\"     Accept the settings in force for the run. Without --apply nothing is written.\n";
    exit(0);
}
if (!$DB->record_exists('local_catquizlab_run', ['id' => $runid])) {
    cli_error("Run {$runid} does not exist.");
}
$last = $DB->get_records_select(
    'local_catquizlab_runlog',
    'runid = :runid AND event IN (:recorded, :accepted)',
    ['runid' => $runid, 'recorded' => run_log::ENGINE_POLICY_RECORDED, 'accepted' => run_log::ENGINE_POLICY_ACCEPTED],
    'id DESC',
    'id, event, detail, timecreated',
    0,
    1
);
$recorded = $last === [] ? null : json_decode((string) reset($last)->detail, true);
$now = engine_policy::read();
$same = $recorded !== null && engine_policy::fingerprint($recorded) === engine_policy::fingerprint($now);
echo json_encode(['run' => $runid, 'recorded' => $recorded, 'inforce' => $now,
    'changed' => $recorded !== null && !$same], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
if (!$options['apply']) {
    echo "Dry run: nothing written.\n";
    exit(0);
}
if (trim((string) $options['note']) === '') {
    cli_error('--apply needs --note: why the settings in force are accepted for this run.');
}
if ($same) {
    echo "Nothing to accept: the settings in force are the ones recorded.\n";
    exit(0);
}
engine_policy::accept($runid, trim((string) $options['note']));
echo "Accepted for run {$runid}.\n";
