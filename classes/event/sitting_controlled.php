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
 * Event: a person stopped or put back one sitting.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\event;

/**
 * A person decided about one sitting, apart from its run: stopped it, or put it back in the queue.
 *
 * Who and when are the event's own; other holds decision (stopped, requeued), was (the state before it) and runid.
 */
class sitting_controlled extends \core\event\base {
    /**
     * Initialise the event data.
     *
     * @return void
     */
    protected function init(): void {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'local_catquizlab_attempt';
    }

    /**
     * The localised event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('event:sitting_controlled', 'local_catquizlab');
    }

    /**
     * A human-readable description of what happened.
     *
     * @return string
     */
    public function get_description(): string {
        $other = (array) $this->other;

        return "The user with id '{$this->userid}' decided about the sitting with id '{$this->objectid}' of run '"
            . (int) ($other['runid'] ?? 0) . "': " . ($other['decision'] ?? '') . ' (it was ' . ($other['was'] ?? '') . ').';
    }

    /**
     * Where the sitting is shown.
     *
     * @return \moodle_url
     */
    public function get_url(): \moodle_url {
        return new \moodle_url('/local/catquizlab/runs.php', ['runid' => (int) ($this->other['runid'] ?? 0)]);
    }

    /**
     * The other fields this event must carry.
     *
     * @return void
     */
    protected function validate_data(): void {
        parent::validate_data();
        foreach (['decision', 'was', 'runid'] as $key) {
            if (!array_key_exists($key, $this->other ?? [])) {
                throw new \coding_exception("The '{$key}' value must be set in other.");
            }
        }
    }
}
