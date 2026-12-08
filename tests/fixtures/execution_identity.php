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

namespace local_catquizlab\tests;

use local_catquizlab\local\attempt_history;

/**
 * The execution identity a sitting's history carries in the product, given to histories a test wrote by hand
 * (#181 AK01, re-audit 03.12.2026 §3.11).
 *
 * job_claim writes the start of an execution and makes its row id the execution's identity (the start row and the sitting
 * carry it); everything the execution then writes — its collection, its failure — carries it too. A duration sample is
 * one proven whole execution: one start, one collection, and the collection of that very start. Fixtures that wrote
 * their history in one batch (insert_records() gives no ids) get the identity afterwards, exactly as the product would
 * have written it: each row the start before it in its sitting's history. Rows a test wrote with an identity of their
 * own are left as they are; so is a row with no start before it — a history without its start proves no execution.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait execution_identity {
    /**
     * Give every row of the histories without an identity the one of its execution, and a sitting without one its latest.
     *
     * @return void
     */
    protected function give_executions(): void {
        global $DB;

        $rows = $DB->get_recordset_select(
            'local_catquizlab_attemptlog',
            'executionid IS NULL OR executionid = 0',
            null,
            'attemptid, id',
            'id, attemptid, outcome'
        );
        $start = [];
        $latest = [];
        foreach ($rows as $row) {
            $attemptid = (int) $row->attemptid;
            if ($row->outcome === attempt_history::STARTED) {
                $start[$attemptid] = (int) $row->id;
                $latest[$attemptid] = (int) $row->id;
                $DB->set_field('local_catquizlab_attemptlog', 'executionid', (int) $row->id, ['id' => $row->id]);
            } else if (isset($start[$attemptid])) {
                $DB->set_field('local_catquizlab_attemptlog', 'executionid', $start[$attemptid], ['id' => $row->id]);
            }
        }
        $rows->close();
        // A sitting without an execution of its own gets its latest; one the test gave its execution keeps it.
        foreach ($latest as $attemptid => $execution) {
            $DB->set_field_select(
                'local_catquizlab_attempt',
                'executionid',
                $execution,
                'id = :id AND (executionid IS NULL OR executionid = 0)',
                ['id' => $attemptid]
            );
        }
    }
}
