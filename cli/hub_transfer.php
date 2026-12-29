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
 * Hand finished runs to the central installation, and look after what a hub received (#203).
 *
 * On an installation that runs experiments:
 *   php cli/hub_transfer.php --submit=RUNID     send a finished run (again: the same submission)
 *   php cli/hub_transfer.php --fetch=RUNID      ask for its figures and compare them with the ones here
 *
 * On the hub:
 *   php cli/hub_transfer.php --list             what was received
 *   php cli/hub_transfer.php --remove=ENTRYID   remove an entry and its package
 *
 * Exit code: 0 done (for --fetch: every figure equal), 1 refused or different, 2 wrong use, 3 not computed yet.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_catquizlab\local\hub;
use local_catquizlab\local\hub_client;

[$options, $unknown] = cli_get_params(
    ['submit' => 0, 'fetch' => 0, 'list' => false, 'remove' => 0, 'help' => false],
    ['h' => 'help']
);
$asked = array_filter(['submit' => (int) $options['submit'], 'fetch' => (int) $options['fetch'],
    'list' => (int) $options['list'], 'remove' => (int) $options['remove']]);
if ($unknown || $options['help'] || count($asked) !== 1) {
    cli_writeln('Usage: hub_transfer.php --submit=RUNID | --fetch=RUNID | --list | --remove=ENTRYID');
    exit($options['help'] ? 0 : 2);
}

try {
    if (isset($asked['submit'])) {
        $said = hub_client::submit($asked['submit']);
        cli_writeln(($said['accepted'] ? 'accepted' : 'refused') . ' ' . $said['runref'] . ' ' . $said['state']);
        cli_writeln($said['message']);
        exit($said['accepted'] ? 0 : 1);
    }
    if (isset($asked['fetch'])) {
        $said = hub_client::fetch($asked['fetch']);
        cli_writeln($said['state'] . ': ' . $said['message']);
        if ($said['comparison'] === null) {
            exit($said['state'] === 'pending' ? 3 : 1);
        }
        cli_writeln($said['comparison']['equal'] . ' figures equal, ' . count($said['comparison']['different']) . ' different');
        foreach ($said['comparison']['different'] as $name) {
            cli_writeln('  ' . $name);
        }
        exit($said['comparison']['different'] === [] ? 0 : 1);
    }
    if (isset($asked['remove'])) {
        $done = hub::remove($asked['remove']);
        cli_writeln($done ? 'removed' : 'no such entry');
        exit($done ? 0 : 1);
    }
    $entries = $DB->get_records('local_catquizlab_transfer', ['direction' => hub::RECEIVED], 'id');
    foreach ($entries as $entry) {
        $different = json_decode((string) $entry->resultjson, true)['comparison']['different'] ?? [];
        cli_writeln(implode("\t", [$entry->id, \local_catquizlab\external\hub_fetch_results::state($entry),
            userdate((int) $entry->timecreated, '%Y-%m-%d %H:%M', 99, false), display_size((int) $entry->bytes),
            'from ' . $entry->remotehost, $entry->runref, count($different) . ' figures different', (string) $entry->error]));
    }
    cli_writeln(count($entries) . ' received');
} catch (\moodle_exception $e) {
    cli_error($e->getMessage(), 1);
}
