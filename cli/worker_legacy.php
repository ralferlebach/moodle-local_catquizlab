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
 * Worker registrations of before 2026122100 without a pid (#184 DoD04): list them, drain one, confirm one's end.
 *
 * A registration started by the launcher before spawn() recorded the process has a generation but no pid. While its
 * heartbeat is fresh it plays on and ends by its own report; nothing is changed ("draining"). Once lost, its slot is
 * refused to every new process until its end is proven: by the host's boot after its last sign of life (the reaper,
 * automatically), or here, by an operator who has seen that the process is gone. No pid is ever given to such a row —
 * not from a process list, not by name: nothing proves which process is its own.
 *
 *     php cli/worker_legacy.php [--list] [--json]
 *     php cli/worker_legacy.php --drain=WORKERID --generation=FINGERPRINT
 *     php cli/worker_legacy.php --confirm-ended=WORKERID --generation=FINGERPRINT --note="why" [--yes]
 *
 * The fingerprint is the one --list shows: a newer process under the same worker id is never confirmed or asked.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\worker_registry;

[$options] = cli_get_params(['list' => false, 'json' => false, 'drain' => '', 'confirm-ended' => '', 'generation' => '',
    'note' => '', 'yes' => false, 'help' => false], ['h' => 'help']);
if ($options['help']) {
    echo "php cli/worker_legacy.php [--list] [--json] | --drain=WORKERID --generation=FP"
        . " | --confirm-ended=WORKERID --generation=FP --note=\"why\" [--yes]\n";
    exit(0);
}
$admin = get_admin();
if (!$admin) {
    cli_error('No site administrator.');
}
\core\session\manager::set_user($admin);

$workerid = (string) ($options['drain'] !== '' ? $options['drain'] : $options['confirm-ended']);
if ($workerid === '') {
    $rows = worker_registry::legacy_rows();
    if ($options['json']) {
        echo json_encode(
            ['host' => gethostname(), 'boot' => worker_registry::boot_time(), 'rows' => $rows],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        ) . "\n";
        exit(0);
    }
    cli_writeln(count($rows) . ' registration(s) without a pid that the registry cannot release itself.');
    foreach ($rows as $row) {
        cli_writeln(sprintf(
            '  %-28s slot %2d  %-9s  host %s  generation %s  heartbeat %ds ago  attempt %d%s',
            $row['workerid'],
            $row['slot'],
            $row['state'],
            $row['hostname'],
            $row['generation'],
            $row['heartbeatage'],
            $row['currentattempt'],
            $row['stoprequested'] ? '  (asked to stop)' : ''
        ));
    }
    exit(0);
}
if ((string) $options['generation'] === '') {
    cli_error('--generation=FINGERPRINT is required (see --list).');
}

if ($options['drain'] !== '') {
    $why = worker_registry::drain_legacy($workerid, (string) $options['generation']);
    cli_writeln($why === '' ? "Asked $workerid to finish its sitting and stop." : "Not asked: $why.");
    exit($why === '' ? 0 : 1);
}

if (trim((string) $options['note']) === '') {
    cli_error('--note="why" is required: the confirmation is kept in the run log.');
}
if (!$options['yes']) {
    cli_writeln("Confirm that the process of $workerid (generation {$options['generation']}) has ended — its slot is "
        . 'given to new processes. Only if you have seen that it is gone. Type "yes":');
    if (trim((string) fgets(STDIN)) !== 'yes') {
        cli_writeln('Nothing changed.');
        exit(1);
    }
}
$why = worker_registry::confirm_legacy_end(
    $workerid,
    (string) $options['generation'],
    (int) $admin->id,
    (string) $options['note']
);
cli_writeln($why === '' ? "Confirmed: $workerid has ended; its slot is free." : "Not confirmed: $why.");
exit($why === '' ? 0 : 1);
