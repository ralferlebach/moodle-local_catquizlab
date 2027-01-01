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
 * Sittings without a result, chosen to be measured again from the first question (#215).
 *
 * Opening it, choosing runs and kinds and turning its pages only read. The confirmation is a POST with a reason, the
 * session key and the execute right; the server checks the choice again and refuses it where it is no longer the one shown.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_catquizlab\local\page_guard;
use local_catquizlab\local\remeasure;
use local_catquizlab\output\remeasure_page;

$confirm = optional_param('confirm', 0, PARAM_BOOL);

admin_externalpage_setup('local_catquizlab_manage');
page_guard::trace($confirm ? 'remeasure' : '', optional_param('experimentid', 0, PARAM_INT));
$context = context_system::instance();
require_capability('local/catquizlab:view', $context);

$choice = remeasure::choice(
    optional_param('experimentid', 0, PARAM_INT),
    optional_param_array('runids', [], PARAM_INT),
    optional_param('attemptid', 0, PARAM_INT),
    optional_param_array('kinds', [], PARAM_ALPHA)
);
$url = remeasure_page::url($choice);
$PAGE->set_url($url);

if ($confirm) {
    page_guard::require_post();
    require_sesskey();
    require_capability('local/catquizlab:execute', $context);
    $done = remeasure::accept(
        $choice,
        required_param('fingerprint', PARAM_ALPHANUM),
        required_param('batch', PARAM_ALPHANUM),
        required_param('note', PARAM_TEXT),
        (int) $USER->id
    );
    \local_catquizlab\local\debug_trace::record('ui', 'remeasure', ['experimentid' => $choice['experimentid']] + $done);
    [$text, $type] = remeasure_page::answer($done);
    redirect($url, $text, null, $type);
}

$page = new remeasure_page($choice, optional_param('page', 0, PARAM_INT));
echo $OUTPUT->header();
echo \local_catquizlab\output\shell::render('progress', $choice['experimentid']);
echo $page->render();
echo $OUTPUT->footer();
