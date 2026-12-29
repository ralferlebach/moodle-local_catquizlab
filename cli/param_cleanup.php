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
 * Engine person parameters left after a sitting's trace was stored (order of 01.12.2026 §3.1, #174 AK02).
 *
 * Since 0.7.93 a cleanup cut off by a crash is resumed by the sweep (attempt_collector::resume_cleanup()). Sittings
 * collected before have no flag: this lists, read-only, those of a run whose account still has engine parameters in
 * the run's contexts — with whether another sitting of the account is in play (then they are that sitting's).
 *
 * --apply removes them only for the sittings named, with a note, and only as attempt_collector::cleanup_params() allows
 * (stored trace, no open sitting of the account in a shared context, under the claim lock); nothing else is changed.
 *
 *     php local/catquizlab/cli/param_cleanup.php --runid=128 [--json]
 *     php local/catquizlab/cli/param_cleanup.php --apply --sittings=48453,48243 --note="CLARA run 128, approved by …"
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\attempt_collector;
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\sitting_lock;

[$options] = cli_get_params(
    ['runid' => 0, 'sittings' => '', 'apply' => false, 'note' => '', 'json' => false, 'help' => false],
    ['h' => 'help']
);
$named = array_values(array_filter(array_map('intval', explode(',', (string) $options['sittings']))));
if ($options['help'] || ((int) $options['runid'] <= 0 && $named === [])) {
    echo "Engine person parameters left after a stored trace (order of 01.12.2026 §3.1).\n"
        . "  --runid=N                Dry run: the run's collected sittings whose account still has parameters.\n"
        . "  --sittings=S,…           Only these sittings.\n"
        . "  --apply --note=\"…\"       Remove them for the named sittings. Without --apply nothing is written.\n";
    exit(0);
}
if (!$DB->get_manager()->table_exists('local_catquiz_personparams')) {
    cli_error('No engine on this site.');
}
$params = ['collected' => attempt_scheduler::STATUS_COLLECTED, 'validated' => attempt_scheduler::STATUS_VALIDATED,
    'running' => attempt_scheduler::STATUS_RUNNING];
$where = 'a.status IN (:collected, :validated) AND a.tracejson IS NOT NULL';
if ($named !== []) {
    [$insql, $inparams] = $DB->get_in_or_equal($named, SQL_PARAMS_NAMED, 's');
    $where .= " AND a.id {$insql}";
    $params += $inparams;
} else {
    $where .= ' AND a.runid = :runid';
    $params['runid'] = (int) $options['runid'];
}
$rows = $DB->get_records_sql(
    "SELECT a.id, a.runid, a.status, a.paramcleanup, p.moodleuserid,
            (SELECT COUNT(1) FROM {local_catquiz_personparams} pp
              WHERE pp.userid = p.moodleuserid
                AND pp.contextid IN (SELECT sm.contextid FROM {local_catquizlab_scalemap} sm
                                      WHERE sm.runid = a.runid AND sm.contextid > 0)) AS params,
            (SELECT COUNT(1) FROM {local_catquizlab_attempt} o JOIN {local_catquizlab_person} op ON op.id = o.personid
              WHERE op.moodleuserid = p.moodleuserid AND o.id <> a.id AND o.status = :running) AS inplay
       FROM {local_catquizlab_attempt} a
       JOIN {local_catquizlab_person} p ON p.id = a.personid
      WHERE {$where}
   ORDER BY a.id",
    $params
);
$list = [];
foreach ($rows as $row) {
    if ((int) $row->params === 0) {
        continue;
    }
    $list[] = ['sitting' => (int) $row->id, 'run' => (int) $row->runid, 'status' => (int) $row->status,
        'params' => (int) $row->params, 'inplay' => (int) $row->inplay, 'flag' => (int) $row->paramcleanup];
}
if ($options['json']) {
    echo json_encode($list, JSON_PRETTY_PRINT) . "\n";
} else {
    foreach ($list as $l) {
        printf(
            "sitting %d run %d status %d: %d parameter rows%s%s\n",
            $l['sitting'],
            $l['run'],
            $l['status'],
            $l['params'],
            $l['inplay'] > 0 ? ', another sitting of the account in play' : '',
            ($l['flag'] & attempt_collector::FINALISE_PARAMS) ? ', cleanup pending (the sweep resumes it)' : ''
        );
    }
    echo count($list) . " sitting(s) with parameters left.\n";
}
if (!$options['apply']) {
    // Beside the figures, not among them: with --json the output is JSON and nothing else.
    fwrite(STDERR, "Dry run: nothing written.\n");
    exit(0);
}
if ($named === [] || trim((string) $options['note']) === '') {
    cli_error('--apply needs --sittings and --note.');
}
foreach ($list as $l) {
    [$had, $result] = sitting_lock::run($l['sitting'], 5, static function () use ($l, $DB, $options): string {
        $flag = (int) $DB->get_field('local_catquizlab_attempt', 'paramcleanup', ['id' => $l['sitting']]);
        $DB->set_field(
            'local_catquizlab_attempt',
            'paramcleanup',
            $flag | attempt_collector::FINALISE_PARAMS,
            ['id' => $l['sitting']]
        );
        $result = attempt_collector::cleanup_params($l['sitting']);
        attempt_history::record($l['sitting'], attempt_history::DECIDED, [
            'reasoncode' => 'param-cleanup',
            'detail' => 'parameters left after the stored trace: ' . $result . ' (' . trim((string) $options['note']) . ')',
        ]);

        return $result;
    });
    printf("sitting %d: %s\n", $l['sitting'], $had ? $result : 'locked, nothing done');
}
