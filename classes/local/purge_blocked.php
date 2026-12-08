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
 * A deep deletion that cannot go on without a decision (#161).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Thrown when what is left of a run in the engine cannot be shown to be this run's alone — a CAT attempt of another
 * account names the same activity — or cannot be deleted through the adapter's contract. Nothing of it was deleted;
 * a retry would find the same rows, so the deletion is not retried: it says why and waits for the operator.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class purge_blocked extends \moodle_exception {
    /** @var int The run. */
    public int $runid;

    /** @var string Why: instance-not-exclusive, adapter-without-instance-cleanup. */
    public string $why;

    /** @var int[] The activity instances concerned. */
    public array $instances;

    /**
     * The block, named.
     *
     * @param int $runid The run.
     * @param string $why Why.
     * @param int[] $instances The activity instances concerned.
     */
    public function __construct(int $runid, string $why, array $instances) {
        $this->runid = $runid;
        $this->why = $why;
        $this->instances = array_values(array_map('intval', $instances));
        parent::__construct('purge:blocked', 'local_catquizlab', '', (object) [
            'run' => $runid,
            'why' => $why,
            'instances' => implode(', ', $this->instances),
        ]);
    }
}
