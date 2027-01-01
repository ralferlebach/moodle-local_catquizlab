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
 * Which log entries of the simulation are to be deleted: up to when, and what kinds.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\form;

use local_catquizlab\local\log_cleanup;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * Sending it only counts; deleting is confirmed on the page that shows the numbers.
 */
class log_cleanup_form extends \moodleform {
    /**
     * Build the form.
     *
     * @return void
     */
    protected function definition(): void {
        $mform = $this->_form;
        $component = 'local_catquizlab';

        // Whole minutes, in the reader's own time zone.
        $mform->addElement('date_time_selector', 'before', get_string('logcleanup:before', $component), ['step' => 1]);
        $mform->setDefault('before', usergetmidnight(time()));
        $boxes = [];
        foreach (log_cleanup::KINDS as $kind) {
            $boxes[] = $mform->createElement(
                'advcheckbox',
                $kind,
                '',
                get_string('logcleanup:kind_' . $kind, $component),
                ['group' => 1]
            );
            $mform->setDefault('kinds[' . $kind . ']', 1);
        }
        $mform->addGroup($boxes, 'kinds', get_string('logcleanup:kinds', $component), '<div class="w-100"></div>', true);
        $this->add_action_buttons(false, get_string('logcleanup:count', $component));
    }

    /**
     * A moment that is over, and something to delete.
     *
     * @param mixed[] $data What was sent.
     * @param mixed[] $files Files.
     * @return array<string, string>
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        if ((int) $data['before'] > time()) {
            $errors['before'] = get_string('logcleanup:future', 'local_catquizlab');
        }
        if (array_filter((array) ($data['kinds'] ?? [])) === []) {
            $errors['kinds'] = get_string('logcleanup:nokind', 'local_catquizlab');
        }

        return $errors;
    }
}
