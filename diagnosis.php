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
 * Diagnosis and repair of everything, one experiment, one run or one sitting: a preview that only reads.
 *
 * Its buttons post to the pages that carry the actions out (runs.php, operations.php), with what was shown.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

use local_catquizlab\output\diagnosis_page;

admin_externalpage_setup('local_catquizlab_manage');
require_capability('local/catquizlab:view', context_system::instance());

$page = new diagnosis_page(
    optional_param('experimentid', 0, PARAM_INT),
    optional_param('runid', 0, PARAM_INT),
    optional_param('attemptid', 0, PARAM_INT)
);
$about = optional_param('about', '', PARAM_ALPHA);
$PAGE->set_url(diagnosis_page::url($page->place, $page->id, $about));

echo $OUTPUT->header();
echo \local_catquizlab\output\shell::render('progress', $page->experimentid);
echo $page->render($about);
echo $OUTPUT->footer();
