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

namespace local_catquizlab\form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * The settings that matter, on the page where the work happens.
 *
 * These live in the Moodle settings tree as well, and that is the right place
 * for a site administrator configuring a plugin they will never open again. It
 * is the wrong place for somebody running an experiment, who then has to leave
 * the plugin, find a settings section, come back, and remember which of the two
 * pages showed the state and which one changed it.
 *
 * Only the settings an operator actually turns are here. The rest — timeouts,
 * retry counts, log verbosity — stay in the settings tree, where they belong.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class settings_form extends \moodleform {
    /** @var mixed[][] Site configuration among the fields: label and type of each. */
    public const SITE_FIELDS = [
        'worker_base_url' => ['runtime:baseurl', PARAM_RAW_TRIMMED],
        'worker_node_path' => ['health:node', PARAM_RAW_TRIMMED],
    ];

    /**
     * Build the form.
     *
     * @return void
     */
    protected function definition(): void {
        global $DB;

        $mform = $this->_form;
        $component = 'local_catquizlab';

        $mform->addElement('header', 'general', get_string('settingsform:heading', $component));
        $mform->setExpanded('general', true);

        // The course, as a chooser rather than an id to look up elsewhere.
        $courses = ['0' => get_string('settingsform:nocourse', $component)];
        foreach (
            $DB->get_records_select(
                'course',
                'id <> :site',
                ['site' => SITEID],
                'fullname ASC',
                'id, fullname, shortname',
                0,
                200
            ) as $course
        ) {
            $courses[$course->id] = format_string($course->fullname) . ' (' . $course->shortname . ')';
        }
        $mform->addElement('select', 'experimentcourseid', get_string('health:course', $component), $courses);
        $mform->addHelpButton('experimentcourseid', 'settingsform:course', $component);

        $mform->addElement('advcheckbox', 'enabled', get_string('wizard:masterswitch', $component));
        // The program the server runs and the address the worker's token goes to are site configuration: shown to
        // everybody here, editable only for who may change the site.
        foreach (self::SITE_FIELDS as $field => [$label, $type]) {
            if (self::editable($field)) {
                $mform->addElement('text', $field, get_string($label, $component), ['size' => 50]);
                $mform->setType($field, $type);
            } else {
                $mform->addElement('static', $field . '_shown', get_string($label, $component), s((string) get_config(
                    $component,
                    $field
                )) . ' ' . get_string('settingsform:siteonly', $component));
            }
        }

        $mform->addElement(
            'text',
            'worker_concurrency',
            get_string('settingsform:concurrency', $component),
            ['size' => 5]
        );
        $mform->setType('worker_concurrency', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('worker_concurrency', 'settingsform:concurrency', $component);

        // What the web server carries, measured (#124): 0 is no cap.
        $mform->addElement('text', 'worker_safety_cap', get_string('setting:worker_safety_cap', $component), ['size' => 5]);
        $mform->setType('worker_safety_cap', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('worker_safety_cap', 'setting:worker_safety_cap', $component);

        $mform->addElement('text', 'worker_max_jobs', get_string('settingsform:maxjobs', $component), ['size' => 5]);
        $mform->setType('worker_max_jobs', PARAM_RAW_TRIMMED);
        if (has_capability('moodle/site:config', \context_system::instance())) {
            $mform->addElement('static', 'logcleanup', get_string('setting:logcleanup', $component), get_string(
                'setting:logcleanup_desc',
                $component
            ) . ' ' . \html_writer::link(
                new \moodle_url('/local/catquizlab/logcleanup.php'),
                get_string('logcleanup:open', $component)
            ));
        }

        // Deliberately shown, not hidden: an operator who can see it is empty
        // understands why nothing is running. It is read-only because the
        // plugin creates it — typing one in by hand is the thing this page
        // exists to make unnecessary.
        $token = (string) get_config($component, 'worker_token');
        $mform->addElement(
            'static',
            'tokenstate',
            get_string('setting:worker_token', $component),
            $token === ''
                ? get_string('settingsform:notoken', $component)
                : get_string('settingsform:tokenpresent', $component)
        );

        $mform->addElement('select', 'debuglevel', get_string('debug:level', $component), [
            'off'     => get_string('debug:leveloff', $component),
            'action'  => get_string('debug:levelaction', $component),
            'verbose' => get_string('debug:levelverbose', $component),
            'trace'   => get_string('debug:leveltrace', $component),
        ]);
        $mform->addHelpButton('debuglevel', 'debug:level', $component);

        if (has_capability('local/catquizlab:execute', \context_system::instance())) {
            $this->add_action_buttons(false, get_string('settingsform:save', $component));
        } else {
            // Shown to whoever may see the page; a field that cannot be saved is not offered as one.
            $mform->hardFreeze();
        }
    }

    /**
     * The settings this form edits.
     *
     * One list, used to save and to fill the form. Two hand-written lists
     * drifted apart: the debug level was shown and read back and never
     * written, so choosing it did nothing and the page came back saying "Off".
     *
     * @return string[]
     */
    public static function saved_fields(): array {
        return array_values(array_filter([
            'experimentcourseid',
            'enabled',
            'worker_base_url',
            'worker_node_path',
            'worker_concurrency',
            'worker_safety_cap',
            'worker_max_jobs',
            'debuglevel',
        ], [self::class, 'editable']));
    }

    /**
     * Whether this person may change a setting here: the same answer as Moodle's own settings page gives.
     *
     * @param string $field The setting.
     * @return bool
     */
    public static function editable(string $field): bool {
        global $CFG;

        if (!isset(self::SITE_FIELDS[$field])) {
            return true;
        }
        if ($field === 'worker_node_path' && !empty($CFG->preventexecpath)) {
            // Moodle's switch against setting programs over the web holds here too.
            return false;
        }

        return has_capability('moodle/site:config', \context_system::instance());
    }

    /**
     * Check the values before they are stored.
     *
     * @param mixed[] $data Submitted data.
     * @param mixed[] $files Submitted files.
     * @return array<mixed> Errors keyed by element name.
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        $component = 'local_catquizlab';

        // The same limits as on Moodle's own settings page (#207). A number comes as it was typed: "abc" is refused here,
        // not stored as 0.
        foreach (array_keys(\local_catquizlab\local\setting_limits::LIMITS) as $name) {
            $refusal = array_key_exists($name, $data)
                ? \local_catquizlab\local\setting_limits::refusal($name, $data[$name]) : null;
            if ($refusal !== null) {
                $errors[$name] = $refusal;
            }
        }
        $address = trim((string) ($data['worker_base_url'] ?? ''));
        $refusal = $address !== '' ? \local_catquizlab\local\worker_target::refusal($address) : null;
        if ($refusal !== null) {
            $errors['worker_base_url'] = $refusal;
        }

        $node = trim((string) ($data['worker_node_path'] ?? ''));
        if ($node !== '' && !is_executable($node)) {
            // Checked here rather than discovered later by a worker that cannot
            // start: the error is the same either way, but here it arrives
            // while somebody is looking at the field.
            $errors['worker_node_path'] = get_string('settingsform:nodenotexecutable', $component);
        }

        return $errors;
    }
}
