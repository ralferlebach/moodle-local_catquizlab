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
 * Event: the global execution control changed (#194).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\event;

/**
 * An operator paused, stopped or resumed all execution, or a stop/resume finished its work.
 *
 * The audit record (#194 AK05): who, when (the event's time), the operation (pause, stop, resume), the step (requested, done), the
 * operator's reason and the result as counts. No answers, no credentials, no data of simulated persons.
 */
class global_control_changed extends \core\event\base {
    /**
     * Initialise the event data.
     *
     * @return void
     */
    protected function init(): void {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'local_catquizlab_globalop';
    }

    /**
     * The localised event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('event:global_control_changed', 'local_catquizlab');
    }

    /**
     * A human-readable description of what happened.
     *
     * @return string
     */
    public function get_description(): string {
        $other = (array) $this->other;

        return "The user with id '{$this->userid}' changed the global execution control: operation '"
            . s((string) ($other['kind'] ?? '')) . "', step '" . s((string) ($other['step'] ?? '')) . "'.";
    }

    /**
     * The other fields this event must carry.
     *
     * @return void
     */
    protected function validate_data(): void {
        parent::validate_data();
        foreach (['kind', 'step'] as $key) {
            if (!array_key_exists($key, $this->other ?? [])) {
                throw new \coding_exception("The '{$key}' value must be set in other.");
            }
        }
    }
}
