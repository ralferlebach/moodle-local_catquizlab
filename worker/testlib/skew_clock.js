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
 * Preloaded into a worker process under test (node --require): its wall clock (Date.now, new Date()) runs
 * CATQUIZLAB_TEST_SKEW_MS ahead of the machine's (negative: behind). Timers are not touched — they run on the monotonic
 * clock, as in a real process whose system clock is wrong (R2, #184 DoD01: clock skew).
 *
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const skew = Number(process.env.CATQUIZLAB_TEST_SKEW_MS || 0);
if (skew !== 0) {
    const RealDate = Date;
    const realNow = RealDate.now.bind(RealDate);
    class SkewedDate extends RealDate {
        constructor(...args) {
            if (args.length === 0) {
                super(realNow() + skew);
            } else {
                super(...args);
            }
        }

        static now() {
            return realNow() + skew;
        }
    }
    global.Date = SkewedDate;
}
