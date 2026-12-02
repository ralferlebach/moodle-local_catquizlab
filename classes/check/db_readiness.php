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

namespace local_catquizlab\check;

use core\check\check;
use core\check\result;
use local_catquizlab\local\db_readiness as readiness;

/**
 * The database readiness in Moodle's performance checks (#182 AK06/AK07): read-only, kept facts, a hint.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class db_readiness extends check {
    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('dbready:check', 'local_catquizlab');
    }

    /**
     * The result: warning where a finding warns, unknown where one could not be read, else OK. The configured worker
     * slots are the plan; no growth is estimated here (that belongs to a start or a resume).
     *
     * @return result
     */
    public function get_result(): result {
        $facts = readiness::facts();
        $findings = readiness::evaluate($facts, ['workers' => \local_catquizlab\local\worker_capacity::configured()]);
        $counts = array_count_values(array_column($findings, 'status'));
        $summary = get_string('dbready:checksummary', 'local_catquizlab', (object) ['warn' => $counts['warn'] ?? 0,
            'unknown' => $counts['unknown'] ?? 0]);
        $statuses = ['warn' => result::WARNING, 'unknown' => result::UNKNOWN, 'ok' => result::OK, 'na' => result::NA];
        $status = $statuses[readiness::overall($findings)];

        return new result($status, $summary, \local_catquizlab\output\db_readiness_view::render($facts, $findings));
    }
}
