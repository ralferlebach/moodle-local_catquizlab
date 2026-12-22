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

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\se_check;

/**
 * The reference of the SE regression (#197 DoD02): at a fixed θ, identical fixed items, the explicit Fisher sum over
 * the engine's productive root items only — pilots (answered, recorded as pilots by the engine) and unanswered out,
 * productive items without parameters making the reference unknown rather than smaller.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\se_check
 */
final class se_check_test extends \advanced_testcase {
    /**
     * Fixed 2PL items.
     *
     * @return array<int, \stdClass> By question id.
     */
    private function items(): array {
        $out = [];
        foreach (
            [101 => [-1.0, 1.2], 102 => [-0.3, 0.8], 103 => [0.0, 1.5], 104 => [0.6, 1.0], 105 => [1.4, 0.9],
            106 => [2.0, 1.1]] as $q => [$b, $a]
        ) {
            $out[$q] = (object) ['storeddifficulty' => $b, 'discrimination' => $a, 'guessing' => 0.0];
        }

        return $out;
    }

    /**
     * A trace: presented questions, responses, the engine's counted questions of the root.
     *
     * @param int[] $presented Presented questions.
     * @param mixed[] $responses Responses by question.
     * @param int[] $counted The engine's counted root questions.
     * @return array<string, mixed>
     */
    private function trace(array $presented, array $responses, array $counted): array {
        return ['items' => $presented, 'responses' => $responses,
            'progress' => ['playedquestionsbyscale' => [7 => $counted, 8 => [101]]]];
    }

    /**
     * Productive, pilot and unanswered questions, and the explicit Fisher value at θ = 0.25.
     */
    public function test_productive_pilot_unanswered(): void {
        $theta = 0.25;
        // 101–104 productive, 105 a pilot (answered, played on the root as the engine's lists keep pilots, recorded as a
        // pilot), 106 presented and not answered.
        $trace = $this->trace([101, 102, 103, 104, 105, 106], [101 => 1, 102 => 0, 103 => 1, 104 => 0, 105 => 1,
            106 => null], [101, 102, 103, 104, 105]);
        $information = 0.0;
        foreach ([[-1.0, 1.2], [-0.3, 0.8], [0.0, 1.5], [0.6, 1.0]] as [$b, $a]) {
            $p = 1.0 / (1.0 + exp(-$a * ($theta - $b)));
            $information += $a * $a * $p * (1.0 - $p);
        }
        $reference = se_check::reference($trace, 7, $theta, $this->items(), [105]);

        $this->assertSame(['presented' => 6, 'answered' => 5, 'productive' => 4, 'pilot' => 1, 'unanswered' => 1,
            'withparams' => 4], $reference['counts']);
        $this->assertEqualsWithDelta($information, $reference['information'], 1e-12);
        $this->assertEqualsWithDelta(1.0 / sqrt($information), $reference['fisher'], 1e-12);
        // Hand value of the fixture: I = 0.21477 + 0.15250 + 0.54318 + 0.24250 (rounded) → SE 0.9313.
        $this->assertEqualsWithDelta(0.9313, $reference['fisher'], 0.0005);
        // The pilot and the unanswered question change nothing: the same reference without them.
        $plain = se_check::reference(
            $this->trace([101, 102, 103, 104], [101 => 1, 102 => 0, 103 => 1, 104 => 0], [101, 102, 103, 104]),
            7,
            $theta,
            $this->items(),
            []
        );
        $this->assertSame($reference['fisher'], $plain['fisher']);
    }

    /**
     * Another scale's list is not the root's; no θ or a productive item without parameters leaves the reference unknown.
     */
    public function test_unknown_rather_than_smaller(): void {
        $trace = $this->trace([101, 102], [101 => 1, 102 => 0], [101, 102]);

        $this->assertSame(1, se_check::reference($trace, 8, 0.0, $this->items(), [])['counts']['productive']);
        $this->assertNull(se_check::reference($trace, 7, null, $this->items(), [])['fisher']);
        // Without the engine's pilot record a pilot cannot be told apart: unknown.
        $this->assertNull(se_check::reference($trace, 7, 0.0, $this->items(), null)['fisher']);
        $items = $this->items();
        unset($items[102]);
        $partial = se_check::reference($trace, 7, 0.0, $items, []);
        $this->assertNull($partial['fisher']);
        $this->assertSame(1, $partial['counts']['withparams']);
    }

    /**
     * Exactly the sittings that must be there (#197 DoD02, re-audit 2026122100): an ended sitting without a trace is a
     * mismatch, not a sitting left out; nothing to check, or only unknowns, is no pass; a sitting still in play is not
     * expected, and shown as a result it would be a mismatch.
     */
    public function test_the_expected_set_is_checked_exactly(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $runid = (int) $generator->create_run()->id;
        $this->assertFalse(se_check::passes(se_check::runs([$runid])), 'nothing to check is no pass');

        $notrace = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $runid, 'personid' => 0,
            'status' => attempt_scheduler::STATUS_COLLECTED, 'tries' => 1, 'nextruntime' => 0, 'timecreated' => time(),
            'timemodified' => time()]);
        $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $runid, 'personid' => 0,
            'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'nextruntime' => 0, 'timecreated' => time(),
            'timemodified' => time()]);
        $this->assertSame([$notrace], se_check::expected($runid));

        $report = se_check::runs([$runid]);
        $this->assertSame(1, $report['expected']);
        $this->assertSame(1, $report['checked']);
        $this->assertSame(1, $report['mismatches']);
        $this->assertSame(['no trace'], $report['sittings'][0]['problems']);
        $this->assertSame(se_check::MISMATCH, $report['sittings'][0]['verdict']);
        $this->assertFalse(se_check::passes($report));

        // The pass rule on its own: complete, no mismatch, at least one with the engine's SE.
        $report = static fn(int $expected, int $checked, int $matches): array =>
            ['expected' => $expected, 'checked' => $checked, 'mismatches' => 0, 'matches' => $matches];
        $this->assertTrue(se_check::passes($report(2, 2, 1)));
        $this->assertFalse(se_check::passes($report(3, 2, 2)), 'one not checked');
        $this->assertFalse(se_check::passes($report(2, 3, 3)), 'one shown that is not an ended sitting');
        $this->assertFalse(se_check::passes($report(2, 2, 0)), 'only unknowns');
    }
}
