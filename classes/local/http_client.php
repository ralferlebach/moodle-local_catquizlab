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

namespace local_catquizlab\local;

/**
 * Moodle's HTTP client, with the other side's certificate checked (#223).
 *
 * \curl checks the name in a certificate and not who issued it: CURLOPT_SSL_VERIFYPEER is off unless a caller turns it on.
 * Every request of this plugin is made with a client from here, so that none forgets to; the static analysis refuses any
 * other. An authority of one's own goes where Moodle looks for it: moodleorgca.crt in the data directory, curl.cainfo in
 * php.ini, or the system's list.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class http_client {
    /**
     * A client.
     *
     * @param mixed[] $settings Settings of \curl.
     * @return \curl
     */
    public static function make(array $settings = []): \curl {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $curl = new \curl($settings);
        $curl->setopt(['CURLOPT_SSL_VERIFYPEER' => 1, 'CURLOPT_SSL_VERIFYHOST' => 2]);

        return $curl;
    }
}
