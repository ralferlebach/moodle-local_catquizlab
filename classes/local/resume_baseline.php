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
 * Where a later execution of a sitting may start (#173, #176, #172 DoD02 twenty-check): at the count the execution
 * before it ended at — as its worker reported it; one more where an answer was in flight at that end and the engine
 * stored it. Pure, so the long-run check and its tests apply the same rule.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class resume_baseline {
    /** @var string The resume started where the execution before ended. */
    public const OK = 'ok';

    /** @var string One more: the engine's count read at the end of the execution before says so (server snapshot). */
    public const INFLIGHT_AT_END = 'inflightatend';

    /** @var string One more after the operator's stop: the stopped worker's last count, its submission landed later. */
    public const INFLIGHT_AT_STOP = 'inflightatstop';

    /** @var string The execution before reported no count. */
    public const NO_COUNT = 'nocount';

    /** @var string Any other start. */
    public const MISMATCH = 'mismatch';

    /**
     * The verdict on one resume.
     *
     * @param ?int $before The count the execution before reported at its end (its worker's), null: none.
     * @param ?int $engineend The engine's count in the server snapshot of that end, null: none.
     * @param int $baseline The count the later execution started at (the engine's, read at binding).
     * @param bool $stopped Whether the execution before was ended by the operator's stop.
     * @param bool $sameattempt Whether the later execution plays the same engine attempt.
     * @return string One of the constants.
     */
    public static function verdict(?int $before, ?int $engineend, int $baseline, bool $stopped, bool $sameattempt): string {
        if ($before === null) {
            return self::NO_COUNT;
        }
        if ($baseline === $before) {
            return self::OK;
        }
        if ($engineend !== null && $engineend === $before + 1 && $baseline === $engineend) {
            return self::INFLIGHT_AT_END;
        }
        // The operator's stop ended the execution with a submission in flight: its worker never confirmed it, its late
        // report was fenced as stale, a snapshot of it — where one exists — was read before the answer landed. The engine
        // stored the answer; the resume starts at the engine's own count, one more (twenty-check of CI 47519877490: 15 of
        // 20 resumes "started at N+1, the one before ended at N"). That no answer was doubled or lost is the final
        // counts' check (trace and engine against the expected answers), not this one.
        if (
            $stopped && $sameattempt && $baseline === $before + 1
            && ($engineend === null || $engineend === $before)
        ) {
            return self::INFLIGHT_AT_STOP;
        }

        return self::MISMATCH;
    }
}
