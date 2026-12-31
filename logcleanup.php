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
 * Log entries of the simulation, deleted by hand up to a moment.
 *
 * Opening the page and counting only read. Deleting is a second step with its own confirmation; the background does it.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_catquizlab\form\log_cleanup_form;
use local_catquizlab\local\log_cleanup;
use local_catquizlab\local\page_guard;
use local_catquizlab\output\log_cleanup_page;

$delete = optional_param('delete', 0, PARAM_BOOL);

admin_externalpage_setup('local_catquizlab_manage');
page_guard::trace($delete ? 'logcleanup' : '');
$context = context_system::instance();
// Moodle's own log is the site's, not the suite's.
require_capability('moodle/site:config', $context);
$url = new moodle_url('/local/catquizlab/logcleanup.php');
$PAGE->set_url($url);

if ($delete) {
    page_guard::require_post();
    require_sesskey();
    $chain = log_cleanup::begin(
        required_param('before', PARAM_INT),
        required_param_array('kinds', PARAM_ALPHA)
    );
    \local_catquizlab\local\debug_trace::record('ui', 'logcleanup', ['chain' => $chain->id ?? 0]);
    redirect(
        $url,
        $chain === null ? get_string('logcleanup:nothing', 'local_catquizlab')
            : get_string('logcleanup:begun', 'local_catquizlab', (int) $chain->total),
        null,
        $chain === null ? \core\output\notification::NOTIFY_INFO : \core\output\notification::NOTIFY_SUCCESS
    );
}

$form = new log_cleanup_form($url->out(false));
$found = $form->get_data();
$page = new log_cleanup_page(
    $form,
    $found ? (int) $found->before : 0,
    $found ? array_keys(array_filter((array) $found->kinds)) : []
);
echo $OUTPUT->header();
echo \local_catquizlab\output\shell::render('');
echo $page->render();
echo $OUTPUT->footer();
