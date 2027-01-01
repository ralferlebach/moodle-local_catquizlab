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

namespace local_catquizlab\admin;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/adminlib.php');

/**
 * A text setting that is checked by the plugin's own rules before it is stored (#204, #207).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class checked_setting extends \admin_setting_configtext {
    /**
     * Check the value.
     *
     * @param mixed $data What was entered.
     * @return bool|string True, or why it is not stored.
     */
    public function validate($data) {
        $data = trim((string) $data);
        if (isset(\local_catquizlab\local\setting_limits::LIMITS[$this->name])) {
            return \local_catquizlab\local\setting_limits::refusal($this->name, $data) ?? true;
        }
        if ($this->name === 'worker_base_url') {
            // Empty stands for the site's own address.
            return $data === '' ? true : (\local_catquizlab\local\worker_target::refusal($data) ?? true);
        }
        if ($this->name === 'dbreadiness_profile') {
            return $data === '' || \local_catquizlab\local\db_readiness::parse_profile($data) !== null
                ? true : get_string('limits:profile', 'local_catquizlab');
        }

        return parent::validate($data);
    }
}
