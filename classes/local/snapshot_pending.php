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

namespace local_catquizlab\local;

/**
 * A page view asked for figures of a large finished selection that nobody has computed yet (#199 AK04).
 *
 * The view does not compute them itself: many of them at once would each do the same. It says that they are being
 * prepared and asks for it by a POST of its own (external\prepare_results), which one request does for all.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class snapshot_pending extends \RuntimeException {
    /**
     * Of how many sittings.
     *
     * @param int $sittings The sittings of the selection's experiment, or 0 where they were not counted.
     * @param bool $elsewhere Whether another process computes them at this moment: to be asked for again, not computed here.
     */
    public function __construct(
        /** @var int The sittings. */
        public int $sittings,
        /** @var bool Whether another process computes them now. */
        public bool $elsewhere = false
    ) {
        parent::__construct('The figures of ' . $sittings . ' sittings are not there yet.');
    }
}
