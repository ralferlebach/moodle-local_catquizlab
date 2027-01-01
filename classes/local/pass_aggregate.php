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
 * What a pass over the sittings adds up, so that it can be put down and gone on with (#199 AK04).
 *
 * An experiment still playing is made of runs that have ended and runs that have not. What the ended ones come to is
 * stored as the state after them, and a view goes on from there with the playing ones: the same figures as one pass
 * over the ended runs and then the others, without reading the ended ones again.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface pass_aggregate {
    /**
     * Take one sitting's row in.
     *
     * @param mixed[] $row An observation.
     * @return void
     */
    public function add(array $row): void;

    /**
     * Everything taken in so far, as an entry of result_snapshots can hold it.
     *
     * @return mixed[]
     */
    public function state(): array;

    /**
     * Go on from a state.
     *
     * @param mixed[] $state state(), as it was or read again.
     * @return void
     */
    public function resume(array $state): void;

    /**
     * What it comes to.
     *
     * @return mixed
     */
    public function result(): mixed;
}
