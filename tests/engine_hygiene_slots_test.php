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

namespace local_catquizlab;

use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\engine_hygiene;
use local_catquizlab\local\registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\engine_hygiene::class)]
/**
 * The engine hygiene under a hundred staggered worker slots, by a test clock (#178 DoD03, re-audit 03.12.2026 §3.1).
 *
 * A hundred sittings start twenty seconds apart. Each start goes through the shapes the host and the lab give it — the
 * claim with its lease, the host's attempt without a usage, the saved question usage, the binding — one clock second
 * apart; every tenth start fails its first binding (the host marks it `initfailed`) and its sitting goes back to the
 * queue. Five failed starts of the same accounts lie in an activity of no run. The tick's hygiene (inventory, decisions,
 * hand-over) runs every seven clock seconds from the first start to well after the last. No real worker, no real
 * waiting: the clock is the test's.
 *
 * After every tick: no attempt of a start in progress or bound is gone. At the end: exactly the ten idle failed starts
 * of the lab's own sittings were removed by the host, the foreign ones and all others are unchanged (fingerprints), no
 * question usage without its attempt (no new orphan), and every removal is in its sitting's history once.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\engine_hygiene
 */
final class engine_hygiene_slots_test extends \advanced_testcase {
    /**
     * A hundred staggered slots, ticks every seven seconds.
     *
     * @return void
     */
    public function test_a_hundred_staggered_slots_lose_nothing_but_their_own_failed_starts(): void {
        global $DB, $CFG;
        require_once($CFG->libdir . '/questionlib.php');
        $this->resetAfterTest();
        if (!method_exists('\\mod_adaptivequiz\\local\\attempt\\lifecycle', 'abort_initialization')) {
            $this->markTestSkipped('Needs mod_adaptivequiz with the lifecycle API (#27).');
        }
        /** @var \local_catquizlab_generator $lab */
        $lab = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $course = $this->getDataGenerator()->create_course();
        $activity = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $foreignactivity = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $course->id]);
        $context = \context_module::instance((int) $activity->cmid);
        $runid = (int) $lab->create_run(['status' => registry::STATUS_RUNNING, 'testcmid' => (int) $activity->cmid])->id;

        $t0 = time() - 10000;
        $slots = [];
        for ($i = 0; $i < 100; $i++) {
            $user = $this->getDataGenerator()->create_user();
            $person = $lab->create_person(['runid' => $runid, 'moodleuserid' => $user->id]);
            $slots[$i] = ['user' => (int) $user->id, 'start' => $t0 + 20 * $i, 'fails' => $i % 10 === 9, 'host' => 0,
                'usage' => 0, 'sitting' => (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $runid,
                    'personid' => $person->id, 'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0,
                    'nextruntime' => $t0 + 20 * $i, 'timecreated' => $t0, 'timemodified' => $t0])];
        }
        $foreign = [];
        foreach ([0, 20, 40, 60, 80] as $i) {
            $foreign[] = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => $foreignactivity->id,
                'userid' => $slots[$i]['user'], 'uniqueid' => 0, 'attemptstate' => 'inprogress', 'attemptstopcriteria' => '',
                'questionsattempted' => 0, 'difficultysum' => 0, 'standarderror' => 999, 'measure' => 0,
                'timecreated' => $t0 - 600, 'timemodified' => $t0 - 600, 'initfailed' => $t0 - 500]);
        }
        $foreignbefore = json_encode($DB->get_records_list('adaptivequiz_attempt', 'id', $foreign, 'id'));

        $end = $t0 + 20 * 100 + 200;
        $ticks = 0;
        for ($now = $t0; $now <= $end; $now++) {
            foreach ($slots as $i => &$slot) {
                $since = $now - $slot['start'];
                if ($since === 0) {
                    // The claim: a new execution, a lease; the host writes its attempt (uniqueid 0).
                    $DB->update_record('local_catquizlab_attempt', (object) ['id' => $slot['sitting'],
                        'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'executionid' => 1000 + $i,
                        'leaseowner' => 'slot' . $i, 'leaseexpires' => $now + 300, 'timemodified' => $now]);
                    $slot['host'] = (int) $DB->insert_record('adaptivequiz_attempt', (object) ['instance' => $activity->id,
                        'userid' => $slot['user'], 'uniqueid' => 0, 'attemptstate' => 'inprogress',
                        'attemptstopcriteria' => '', 'questionsattempted' => 0, 'difficultysum' => 0, 'standarderror' => 999,
                        'measure' => 0, 'timecreated' => $now, 'timemodified' => $now, 'initfailed' => 0]);
                } else if ($since === 2 && $slot['fails']) {
                    // Its first binding fails for a technical reason: the host marks it.
                    $DB->set_field('adaptivequiz_attempt', 'initfailed', $now, ['id' => $slot['host']]);
                } else if ($since === 2) {
                    // The question usage, saved and linked.
                    $quba = \question_engine::make_questions_usage_by_activity('mod_adaptivequiz', $context);
                    $quba->set_preferred_behaviour('deferredfeedback');
                    \question_engine::save_questions_usage_by_activity($quba);
                    $slot['usage'] = (int) $quba->get_id();
                    $DB->set_field('adaptivequiz_attempt', 'uniqueid', $slot['usage'], ['id' => $slot['host']]);
                } else if ($since === 3 && !$slot['fails']) {
                    $DB->set_field('local_catquizlab_attempt', 'engineattemptid', $slot['host'], ['id' => $slot['sitting']]);
                } else if ($since === 5 && $slot['fails']) {
                    // The worker gives the sitting back: queued again, no lease.
                    $DB->update_record('local_catquizlab_attempt', (object) ['id' => $slot['sitting'],
                        'status' => attempt_scheduler::STATUS_QUEUED, 'leaseowner' => '', 'leaseexpires' => 0,
                        'nextruntime' => $now + 100000, 'timemodified' => $now]);
                }
            }
            unset($slot);
            if (($now - $t0) % 7 !== 0) {
                continue;
            }
            $ticks++;
            $inventory = engine_hygiene::inventory(200, $now);
            engine_hygiene::record_decisions($inventory);
            engine_hygiene::abort_failed_starts($inventory, $now);
            foreach ($slots as $i => $slot) {
                if ($slot['host'] > 0 && (!$slot['fails'] || $now - $slot['start'] < 5)) {
                    $this->assertTrue(
                        $DB->record_exists('adaptivequiz_attempt', ['id' => $slot['host']]),
                        "slot {$i}: its start in progress or bound was removed at +" . ($now - $slot['start']) . ' s'
                    );
                }
            }
        }

        $this->assertGreaterThan(300, $ticks);
        foreach ($slots as $i => $slot) {
            $there = $DB->record_exists('adaptivequiz_attempt', ['id' => $slot['host']]);
            $this->assertSame(!$slot['fails'], $there, "slot {$i}");
            $handed = $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $slot['sitting'],
                'outcome' => attempt_history::HYGIENE_HANDED, 'reasoncode' => 'hygiene_aborted']);
            $this->assertSame($slot['fails'] ? 1 : 0, $handed, "slot {$i}: removals in its history");
        }
        $this->assertSame($foreignbefore, json_encode($DB->get_records_list('adaptivequiz_attempt', 'id', $foreign, 'id')));
        // No question usage of the activity without its attempt: no new orphan.
        $orphans = $DB->count_records_sql(
            "SELECT COUNT(1) FROM {question_usages} qu
              WHERE qu.contextid = :ctx AND NOT EXISTS (SELECT 1 FROM {adaptivequiz_attempt} aa WHERE aa.uniqueid = qu.id)",
            ['ctx' => $context->id]
        );
        $this->assertSame(0, $orphans);
        $this->assertSame(90, $DB->count_records('adaptivequiz_attempt', ['instance' => $activity->id]));
    }
}
