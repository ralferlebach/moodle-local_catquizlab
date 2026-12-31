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
 * Mass work that is done packet by packet (#219): what one packet does, and what must hold when the last one is done.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface chain_work {
    /**
     * Do the next packet: at most $limit records after the cursor.
     *
     * Called with the chain's row locked and, where atomic() says so, in one transaction with the cursor: what it writes
     * and that it is written are one commit. Otherwise it must find what an earlier try has done already.
     *
     * @param \stdClass $chain The chain: object, runid, lastid, done, total, data and carry (both decoded).
     * @param int $limit The most records.
     * @return array{lastid: int, done: int, more: bool, carry?: mixed[]} done: records of this packet.
     */
    public static function packet(\stdClass $chain, int $limit): array;

    /**
     * What must hold after the last packet.
     *
     * @param \stdClass $chain The chain.
     * @return string '' or what does not hold; then the chain is not done.
     */
    public static function verify(\stdClass $chain): string;

    /**
     * After the last packet's commit; may be called again after an interruption.
     *
     * @param \stdClass $chain The chain.
     * @return void
     */
    public static function finished(\stdClass $chain): void;

    /**
     * How a phase is worked: limit (records per packet), atomic, share (work_budget kind, or '' for what never waits),
     * held (whether it waits while all execution is paused or stopped).
     *
     * @param string $phase The phase.
     * @return array{limit: int, atomic: bool, share: string, held: bool}
     */
    public static function terms(string $phase): array;
}
