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

namespace local_catquizlab;

use local_catquizlab\local\resume_baseline;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\resume_baseline::class)]
/**
 * The resume rule of the long-run check (#172 DoD02, twenty-check of CI 47519877490).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\resume_baseline
 */
final class resume_baseline_test extends \basic_testcase {
    /**
     * Every case of the rule.
     */
    public function test_verdicts(): void {
        // Where the execution before ended, the engine agreeing or not read.
        $this->assertSame(resume_baseline::OK, resume_baseline::verdict(1000, null, 1000, false, true));
        $this->assertSame(resume_baseline::OK, resume_baseline::verdict(30, 30, 30, true, true));
        // One more, the server snapshot at that end saying so (#176).
        $this->assertSame(resume_baseline::INFLIGHT_AT_END, resume_baseline::verdict(1000, 1001, 1001, false, true));
        // One more after the operator's stop: no snapshot, or one read before the answer landed (the twenty-check).
        $this->assertSame(resume_baseline::INFLIGHT_AT_STOP, resume_baseline::verdict(1250, null, 1251, true, true));
        $this->assertSame(resume_baseline::INFLIGHT_AT_STOP, resume_baseline::verdict(1250, 1250, 1251, true, true));
        // Not without the stop, not for another engine attempt, not two more, not against a snapshot saying otherwise.
        $this->assertSame(resume_baseline::MISMATCH, resume_baseline::verdict(1250, null, 1251, false, true));
        $this->assertSame(resume_baseline::MISMATCH, resume_baseline::verdict(1250, null, 1251, true, false));
        $this->assertSame(resume_baseline::MISMATCH, resume_baseline::verdict(1250, null, 1252, true, true));
        $this->assertSame(resume_baseline::MISMATCH, resume_baseline::verdict(1250, 1249, 1251, true, true));
        $this->assertSame(resume_baseline::MISMATCH, resume_baseline::verdict(1250, null, 1249, true, true));
        // Nothing reported.
        $this->assertSame(resume_baseline::NO_COUNT, resume_baseline::verdict(null, null, 7, true, true));
    }
}
