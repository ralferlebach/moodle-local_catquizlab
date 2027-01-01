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

namespace local_catquizlab\event;

/**
 * An experiment was deleted. Triggered once, when nothing of it is left; its runs have their own events.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class experiment_deleted extends \core\event\base {
    /**
     * Initialise the event data.
     *
     * @return void
     */
    protected function init(): void {
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'local_catquizlab_experiment';
    }

    /**
     * The localised event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('event:experiment_deleted', 'local_catquizlab');
    }

    /**
     * What happened, for the site's log.
     *
     * @return string
     */
    public function get_description(): string {
        return "The user with id '{$this->userid}' deleted the experiment with id '{$this->objectid}' and its "
            . (int) ($this->other['runs'] ?? 0) . ' run(s)' . (!empty($this->other['deep']) ? ', with their engine data.' : '.');
    }
}
