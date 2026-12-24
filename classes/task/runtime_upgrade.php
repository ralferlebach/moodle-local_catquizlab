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

namespace local_catquizlab\task;

/**
 * The one durable handoff of a worker runtime switch (#196): queued by the install, the upgrade, a start or the setup that
 * finds the released runtime is not the one this release requires — once per fingerprint (Moodle's
 * reschedule_or_queue_adhoc_task). Prepares it beside the old one, checks it and releases it (runtime_installer). A
 * failure is retried by Moodle with its backoff, a bounded number of times; a blocker only the operator can remove
 * (Node, rights, disk, network) is not retried until they ask. No watchdog: nothing queues this task on a schedule.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class runtime_upgrade extends \core\task\adhoc_task {
    /**
     * Human-readable task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task:runtimeupgrade', 'local_catquizlab');
    }

    /**
     * Prepare, check and release the runtime.
     *
     * @return void
     */
    public function execute(): void {
        $fingerprint = (string) ($this->get_custom_data()->fingerprint ?? '');
        $result = \local_catquizlab\local\runtime_installer::prepare($fingerprint);
        mtrace('local_catquizlab: worker runtime ' . substr($fingerprint, 0, 12) . ': ' . $result['state']
            . ($result['reason'] !== '' ? ' (' . $result['reason'] . ')' : '') . '.');
        if ($result['retry']) {
            throw new \moodle_exception('runtime:state_' . ($result['state'] === 'busy' ? 'busy' : 'failed'), 'local_catquizlab');
        }
    }
}
