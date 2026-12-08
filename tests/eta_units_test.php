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

use local_catquizlab\local\eta;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\eta::class)]
/**
 * The forecast's units and unknowns (#181 AK02, AK09; order of 30.11.2026 §7).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\eta
 */
final class eta_units_test extends \advanced_testcase {
    /**
     * The pace of a run's sittings in flight, as eta computes it.
     *
     * @param array $run The run's figures.
     * @param array $q Its question figures.
     * @param int $now The clock.
     * @return array|null
     */
    protected function pace(array $run, array $q, int $now): ?array {
        $method = new \ReflectionMethod(eta::class, 'pace_of');
        $method->setAccessible(true);

        return $method->invoke(null, $run, $q, $now);
    }

    /**
     * An unknown baseline is no pace: until 0.7.89 "($run['flyingbaseline'] ?? 0) === null" turned null into 0, and a
     * resumed sitting's 1000 earlier answers counted as answered in this execution (eta.php:797).
     *
     * @return void
     */
    public function test_an_unknown_baseline_is_no_pace(): void {
        $now = 1796025600;
        // Two sittings in flight, each bound 600 s ago; 1100 answers on the engine, of which 1000 from before.
        $run = ['flying' => 2, 'flyingstarts' => 2 * ($now - 900), 'flyingbound' => 2 * ($now - 600),
            'flyingbaseline' => null];
        $this->assertNull($this->pace($run, ['inflight' => 1100], $now), 'baseline unknown');
        unset($run['flyingbaseline']);
        $this->assertNull($this->pace($run, ['inflight' => 1100], $now), 'baseline missing');
        $run['flyingbaseline'] = 1000;
        $run['flyingbound'] = null;
        $this->assertNull($this->pace($run, ['inflight' => 1100], $now), 'bind time unknown');
    }

    /**
     * The pace counts the answers since the bind over the time since the bind (#181 AK02, 0.7.90): 100 answers in two
     * sittings bound 600 s ago are 12 s a question — not the 18 s the claim times would give.
     *
     * @return void
     */
    public function test_the_pace_runs_from_the_bind(): void {
        $now = 1796025600;
        $run = ['flying' => 2, 'flyingstarts' => 2 * ($now - 900), 'flyingbound' => 2 * ($now - 600),
            'flyingbaseline' => 1000];
        $pace = $this->pace($run, ['inflight' => 1100], $now);
        $this->assertSame(100, $pace['questions']);
        $this->assertEqualsWithDelta(12.0, $pace['seconds'], 0.001);
    }
}
