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
 * A person parameter of the engine left behind by a finished sitting (#205).
 *
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

return static function (array $about): mixed {
    global $DB;
    $sitting = $DB->get_record_sql('SELECT a.runid, p.moodleuserid FROM {local_catquizlab_attempt} a
        JOIN {local_catquizlab_person} p ON p.id = a.personid WHERE a.id = ?', [(int) $about[0]], MUST_EXIST);
    $scale = $DB->get_records_select(
        'local_catquizlab_scalemap',
        'runid = ? AND contextid > 0',
        [$sitting->runid],
        'id',
        'id, contextid, catscaleid',
        0,
        1
    );
    $scale = reset($scale);

    return $DB->insert_record('local_catquiz_personparams', (object) ['userid' => $sitting->moodleuserid,
        'catscaleid' => $scale->catscaleid, 'contextid' => $scale->contextid, 'ability' => 0.5, 'timecreated' => time(),
        'timemodified' => time()]);
};
