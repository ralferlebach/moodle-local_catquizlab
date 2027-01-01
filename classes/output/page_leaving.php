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
 * Notes, from the first moment of a page, that it is being left (#212).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\output;

/**
 * A few lines of script in the page itself, before anything that can be clicked.
 *
 * The progress page reloads itself when its shape changes. That must not take the place of a click, so amd/src/page_reload.js
 * asks what is noted here. A module is loaded after the page can be used; a listener in it misses the first clicks.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class page_leaving {
    /**
     * The script element. A form whose submission was cancelled (a confirmation, a failed check) is not a sent one.
     *
     * @return string
     */
    public static function script(): string {
        return \html_writer::script(<<<'JS'
(function(w) {
    if (w.catquizlabLeaving) {
        return;
    }
    var noted = w.catquizlabLeaving = {left: 0, sent: 0};
    w.addEventListener('beforeunload', function() {
        noted.left = Date.now();
    });
    w.addEventListener('submit', function(e) {
        if (!e.defaultPrevented && e.target.method === 'post') {
            noted.sent = Date.now();
        }
    });
    w.addEventListener('pageshow', function(e) {
        if (e.persisted) {
            noted.left = noted.sent = 0;
        }
    });
})(window);
JS);
    }
}
