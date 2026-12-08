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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/engine_policy_garbage.php');

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\engine_policy;
use local_catquizlab\local\population_guard;
use local_catquizlab\local\run_log;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\population_guard::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\engine_policy::class)]
/**
 * The engine's two operator settings in the lab (order of 01.12.2026 §2.1; local_catquiz #181/#182; lab #174, #181,
 * #184): the minimum population as the guard's threshold exactly, 0 as off, the admissible abilities in a scope's cap,
 * the policy recorded per run and a run held when it changes.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\population_guard
 * @covers     \local_catquizlab\local\engine_policy
 */
final class engine_policy_test extends \advanced_testcase {
    /** @var int The engine context of the runs here (no such context needs to exist: only the ids are compared). */
    protected const CONTEXT = 987654;

    /** @var int Users handed out for the abilities. */
    protected int $userid = 31700000;

    /**
     * The engine with both policies.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        if (
            !class_exists('\\local_catquiz\\local\\population_policy')
                || !class_exists('\\local_catquiz\\local\\time_penalty_policy')
        ) {
            $this->markTestSkipped('Needs local_catquiz with population_policy and time_penalty_policy (#181, #182).');
        }
        unset_config('population_minimum', 'local_catquiz');
        unset_config('time_penalty_threshold', 'local_catquiz');
    }

    /**
     * A run on the test context, root scale 1.
     *
     * @return int
     */
    protected function run_on_context(): int {
        global $DB;

        $run = $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_run();
        $DB->insert_record('local_catquizlab_scalemap', (object) ['runid' => $run->id, 'catscaleid' => 1,
            'parentcatscaleid' => 0, 'contextid' => self::CONTEXT, 'level' => 0, 'nodekey' => 'root', 'generation' => 1,
            'name' => 'root', 'timecreated' => time(), 'timemodified' => time()]);

        return (int) $run->id;
    }

    /**
     * Admissible abilities in the test context: final estimates of other persons, as the engine leaves them.
     *
     * @param int $n How many.
     * @return void
     */
    protected function abilities(int $n): void {
        global $DB;

        for ($i = 0; $i < $n; $i++) {
            $DB->insert_record('local_catquiz_personparams', (object) ['userid' => ++$this->userid, 'catscaleid' => 1,
                'contextid' => self::CONTEXT, 'attemptid' => 1000 + $i, 'ability' => 0.25, 'standarderror' => 0.4,
                'isprimary' => 1, 'isvalid' => 1, 'rangebackfilled' => 0, 'timecreated' => time(),
                'timemodified' => time()]);
        }
    }

    /**
     * Sittings being played in a run.
     *
     * @param int $runid The run.
     * @param int $n How many.
     * @return void
     */
    protected function playing(int $runid, int $n): void {
        global $DB;

        for ($i = 0; $i < $n; $i++) {
            $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $runid, 'personid' => 900000 + $i,
                'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'timecreated' => time(),
                'timemodified' => time()]);
        }
    }

    /**
     * Held exactly at the minimum, counting admissible abilities and sittings in play: n−1 / n / n+1 at 25 and 50; 400
     * held only at 400 (0.7.92 held it at 50); 0 never held and no population read.
     *
     * @return void
     */
    public function test_the_guard_holds_at_the_minimum_exactly_and_not_at_all_when_off(): void {
        global $DB;

        $runid = $this->run_on_context();
        set_config('population_minimum', '25', 'local_catquiz');
        $this->abilities(24);
        $state = population_guard::state($runid);
        $this->assertSame([false, 24, 0, 25], [$state['blocked'], $state['admissible'], $state['running'],
            $state['threshold']], '25: 24 admissible');
        $this->abilities(1);
        $this->assertTrue(population_guard::state($runid)['blocked'], '25: 25 admissible');

        // 50: 45 admissible and 4 in play hand out the 50th, 5 in play do not.
        set_config('population_minimum', '50', 'local_catquiz');
        $this->abilities(20);
        $this->playing($runid, 4);
        $this->assertFalse(population_guard::state($runid)['blocked'], '50: 45 + 4');
        $this->playing($runid, 1);
        $this->assertTrue(population_guard::state($runid)['blocked'], '50: 45 + 5');
        set_config('population_minimum', '51', 'local_catquiz');
        $this->assertFalse(population_guard::state($runid)['blocked'], '51: 45 + 5');
        set_config('population_minimum', '49', 'local_catquiz');
        $this->assertTrue(population_guard::state($runid)['blocked'], '49: 45 + 5');

        // 400 simultaneous: 45 admissible, 354 in play — the 400th is handed out, then held.
        set_config('population_minimum', '400', 'local_catquiz');
        $this->playing($runid, 349);
        $state = population_guard::state($runid);
        $this->assertSame([false, 45, 354, 400, 'enabled'], [$state['blocked'], $state['admissible'], $state['running'],
            $state['threshold'], $state['policy']], '400: 45 + 354');
        $this->playing($runid, 1);
        $this->assertTrue(population_guard::state($runid)['blocked'], '400: 45 + 355');

        // 0: switched off — not held, whatever is admissible or in play, and the population is not read: one query
        // fewer than with the minimum on (the read of the admissible abilities).
        $before = $DB->perf_get_queries();
        population_guard::state($runid);
        $on = $DB->perf_get_queries() - $before;
        set_config('population_minimum', '0', 'local_catquiz');
        $before = $DB->perf_get_queries();
        $state = population_guard::state($runid);
        $this->assertSame([false, 0, 'disabled', 'engine:config', 'none'], [$state['blocked'], $state['threshold'],
            $state['policy'], $state['source'], $state['context']]);
        $this->assertSame(0, $state['admissible'], 'not read');
        $this->assertSame($on - 1, $DB->perf_get_queries() - $before, 'no population query when off');
    }

    /**
     * The forecast's scopes count the admissible abilities as the claim does: the CLARA run 128 case — threshold 50,
     * 10 admissible, so 40 in play, not 50. Off: no scope, no cap. Unknown: held, cap 0.
     *
     * @return void
     */
    public function test_a_scopes_cap_is_the_minimum_less_what_is_admissible(): void {
        $runid = $this->run_on_context();
        $this->abilities(10);
        $scopes = population_guard::scopes([$runid]);
        $scope = $scopes['runs'][$runid]['scope'];
        $this->assertNotNull($scope);
        $this->assertSame(40, $scopes['caps'][$scope], 'the minimum less the admissible abilities');
        $this->assertSame([50, 10], [$scopes['threshold'], $scopes['admissible'][$scope]]);
        // The claim agrees: 40 in play hold, 39 do not.
        $this->playing($runid, 39);
        $this->assertFalse(population_guard::state($runid)['blocked']);
        $this->playing($runid, 1);
        $this->assertTrue(population_guard::state($runid)['blocked']);

        set_config('population_minimum', '0', 'local_catquiz');
        $scopes = population_guard::scopes([$runid]);
        $this->assertSame(['scope' => null, 'source' => 'disabled'], $scopes['runs'][$runid]);
        $this->assertSame([], $scopes['caps']);

        $unknown = new class extends population_guard {
            /** @var string A policy class that answers nonsense. */
            protected const POLICY = '\\' . engine_policy_test_garbage::class;
        };
        $scopes = $unknown::scopes([$runid]);
        $this->assertSame('unknown', $scopes['runs'][$runid]['source']);
        $this->assertSame(0, $scopes['caps']['held:' . $runid]);
    }

    /**
     * An engine without the setting is read from its constants (50, "legacy"); a policy that answers no policy is
     * unknown and held — never let through.
     *
     * @return void
     */
    public function test_an_older_engine_is_50_and_an_unreadable_policy_is_held(): void {
        $runid = $this->run_on_context();
        $legacy = new class extends population_guard {
            /** @var string No such class: an engine before #181. */
            protected const POLICY = '\\local_catquiz\\local\\no_population_policy';
        };
        $this->assertSame(['state' => 'enabled', 'threshold' => 50, 'source' => 'legacy'], $legacy::policy());
        $this->assertFalse($legacy::state($runid)['blocked']);

        $garbage = new class extends population_guard {
            /** @var string A policy class that answers nonsense. */
            protected const POLICY = '\\' . engine_policy_test_garbage::class;
        };
        $state = $garbage::state($runid);
        $this->assertSame(['threshold', true, 'unknown'], [$state['unknown'], $state['blocked'], $state['policy']]);
    }

    /**
     * The time penalty as the engine reads it: 0 off (factor exactly 1.0 in the engine), positive the days, unset or not
     * a number 10, a value whose seconds would overflow unknown; an engine without it "legacy".
     *
     * @return void
     */
    public function test_the_time_penalty_is_read_as_the_engine_reads_it(): void {
        $cases = [[null, 'enabled', 10], ['0', 'disabled', 0], ['1', 'enabled', 1], ['10', 'enabled', 10],
            ['365', 'enabled', 365], ['x', 'enabled', 10]];
        foreach ($cases as [$setting, $state, $days]) {
            if ($setting === null) {
                unset_config('time_penalty_threshold', 'local_catquiz');
            } else {
                set_config('time_penalty_threshold', $setting, 'local_catquiz');
            }
            $read = engine_policy::time_penalty();
            $this->assertSame([$state, $days], [$read['state'], $read['days']], var_export($setting, true));
        }
        // A value whose seconds would overflow: refused by the engine (its default, since local_catquiz 2026120102)
        // or, by an engine that takes it, unknown here — never a count of days the engine cannot hold.
        set_config('time_penalty_threshold', '99999999999999', 'local_catquiz');
        $read = engine_policy::time_penalty();
        $this->assertContains([$read['state'], $read['days']], [['unknown', null], ['enabled', 10]]);
        $legacy = new class extends engine_policy {
            /** @var string No such class: an engine before #182. */
            protected const TIME_PENALTY = '\\local_catquiz\\local\\no_time_penalty_policy';
        };
        $this->assertSame('legacy', $legacy::time_penalty()['state']);
    }

    /**
     * Recorded at the first claim; the same conditions (an unset minimum and a set 50 alike) hand out; a change of
     * either setting holds the run, said once per ten minutes with the sittings in play; the operator's acceptance lets
     * it hand out again — as does changing the setting back.
     *
     * @return void
     */
    public function test_a_run_is_held_when_the_settings_change_until_the_operator_decides(): void {
        global $DB;

        $runid = $this->run_on_context();
        $check = engine_policy::check($runid);
        $this->assertSame([true, 'recorded'], [$check['ok'], $check['reason']]);
        $this->assertSame(1, $DB->count_records('local_catquizlab_runlog', ['runid' => $runid,
            'event' => run_log::ENGINE_POLICY_RECORDED]));
        set_config('population_minimum', '50', 'local_catquiz');
        $this->assertSame([true, 'same'], array_values(array_intersect_key(
            engine_policy::check($runid),
            ['ok' => 0, 'reason' => 0]
        )));

        $this->playing($runid, 2);
        set_config('population_minimum', '0', 'local_catquiz');
        $check = engine_policy::check($runid);
        $this->assertSame([false, 'changed'], [$check['ok'], $check['reason']]);
        engine_policy::check($runid);
        $changed = $DB->get_records('local_catquizlab_runlog', ['runid' => $runid,
            'event' => run_log::ENGINE_POLICY_CHANGED]);
        $this->assertCount(1, $changed, 'once per ten minutes');
        $detail = json_decode(reset($changed)->detail, true);
        $this->assertCount(2, $detail['inplay']);
        $this->assertSame('disabled', $detail['now']['population']['state']);

        // Back to 50: the conditions recorded, the run hands out.
        set_config('population_minimum', '50', 'local_catquiz');
        $this->assertTrue(engine_policy::check($runid)['ok']);

        // The time penalty is part of the conditions too; accepted by the operator, the run hands out under it.
        set_config('time_penalty_threshold', '0', 'local_catquiz');
        $this->assertFalse(engine_policy::check($runid)['ok']);
        engine_policy::accept($runid, 'test');
        $this->assertTrue(engine_policy::check($runid)['ok']);
        $accepted = $DB->get_record('local_catquizlab_runlog', ['runid' => $runid,
            'event' => run_log::ENGINE_POLICY_ACCEPTED]);
        $this->assertSame('test', json_decode($accepted->detail, true)['note']);
    }

    /**
     * The claim itself: a run whose settings changed hands out nothing.
     *
     * @return void
     */
    public function test_the_claim_hands_out_nothing_while_the_settings_changed(): void {
        $runid = $this->run_on_context();
        $method = new \ReflectionMethod(\local_catquizlab\external\job_claim::class, 'hands_out_work');
        $method->setAccessible(true);
        engine_policy::check($runid);
        set_config('population_minimum', '7', 'local_catquiz');
        $this->assertFalse($method->invoke(null, $runid));
        engine_policy::accept($runid, 'test');
        $this->assertTrue(engine_policy::check($runid)['ok']);
    }

    /**
     * Workers for work that can be handed out (order of 01.12.2026 §2.2): the line's holder with 100 queued sittings,
     * its scope at 50, 20 in play — 30 more can be handed out, not 100; the minimum switched off — all 100.
     *
     * @return void
     */
    public function test_the_launcher_counts_only_what_the_guard_lets_out(): void {
        global $DB;

        $runid = $this->run_on_context();
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]);
        $DB->set_field('local_catquizlab_run', 'status', \local_catquizlab\local\registry::STATUS_RUNNING, ['id' => $runid]);
        $DB->insert_record('local_catquizlab_execqueue', (object) ['experimentid' => $experimentid, 'position' => 1,
            'state' => \local_catquizlab\local\execution_queue::RUNNING, 'timecreated' => time(), 'timemodified' => time()]);
        $rows = [];
        for ($i = 0; $i < 100; $i++) {
            $rows[] = (object) ['runid' => $runid, 'personid' => 0, 'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 0,
                'nextruntime' => 0, 'timecreated' => time(), 'timemodified' => time()];
        }
        $DB->insert_records('local_catquizlab_attempt', $rows);
        $this->assertSame(50, \local_catquizlab\local\worker_launcher::assignable());
        $this->playing($runid, 20);
        $this->assertSame(30, \local_catquizlab\local\worker_launcher::assignable());
        set_config('population_minimum', '0', 'local_catquiz');
        $this->assertSame(100, \local_catquizlab\local\worker_launcher::assignable());
    }

    /**
     * Nobody holds the line, an experiment waits at its front (resumed after the line had emptied): its sittings are
     * what the next claim plays — it takes the turn —, so they are what workers are started for (CI run 126640809536,
     * #163 scheduler: nothing was started, nothing claimed, nothing played for 35 minutes).
     *
     * @return void
     */
    public function test_the_launcher_counts_the_front_of_a_line_nobody_holds(): void {
        global $DB;

        $runid = $this->run_on_context();
        $experimentid = (int) $DB->get_field('local_catquizlab_run', 'experimentid', ['id' => $runid]);
        $DB->set_field('local_catquizlab_run', 'status', \local_catquizlab\local\registry::STATUS_READY, ['id' => $runid]);
        $DB->insert_record('local_catquizlab_execqueue', (object) ['experimentid' => $experimentid, 'position' => 1,
            'state' => \local_catquizlab\local\execution_queue::WAITING, 'timecreated' => time(), 'timemodified' => time()]);
        $rows = [];
        for ($i = 0; $i < 3; $i++) {
            $rows[] = (object) ['runid' => $runid, 'personid' => 0, 'status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 1,
                'nextruntime' => 0, 'timecreated' => time(), 'timemodified' => time()];
        }
        $DB->insert_records('local_catquizlab_attempt', $rows);
        $this->assertSame(0, \local_catquizlab\local\execution_queue::holder(), 'nobody holds the line');
        $this->assertSame(3, attempt_scheduler::queue_breakdown()['claimable']);
        $this->assertSame(3, \local_catquizlab\local\worker_launcher::assignable(), 'the front is what the next claim plays');
    }

    /**
     * The engine's own call, beside the guard (#174 AK04/AK10/DoD06, re-audit 03.12.2026 §3.2): for the policies 0, 25,
     * 50 and 400 and other persons' admissible abilities at and around each threshold (49/50/51 at 50, 399/400 at
     * 400), with and without sittings in play, the engine's start value and prior read in the way it reads them
     * (firstquestionselector::get_mean_ability(), the run's policy in its context) — no engine code changed, no IRT
     * procedure touched.
     *
     * Wherever the guard lets a sitting start, the engine takes nothing from the other persons: no population mean. At
     * 0 it reads none at all (no artificial limit of 50, nothing held for it). Where the population would reach the
     * threshold, the engine would use it — and the guard holds: the guard is what keeps the persons of a run apart, and
     * a positive policy still protects.
     *
     * @return void
     */
    public function test_the_engine_takes_nothing_from_other_persons_where_the_guard_lets_a_sitting_start(): void {
        global $DB;

        if (!class_exists('\\local_catquiz\\teststrategy\\preselect_task\\firstquestionselector')) {
            $this->markTestSkipped('Needs local_catquiz with the first question selector.');
        }
        $runid = $this->run_on_context();
        $user = $this->getDataGenerator()->create_user();
        $mean = static function () use ($user): ?float {
            $selector = new \local_catquiz\teststrategy\preselect_task\firstquestionselector();
            $context = ['contextid' => self::CONTEXT, 'catscaleid' => 1, 'userid' => (int) $user->id,
                'population_policy' => \local_catquiz\local\population_policy::effective()];

            return \Closure::bind(function (array $context): ?float {
                $this->context = $context;
                $value = $this->get_mean_ability();

                return $value === null ? null : (float) $value;
            }, $selector, get_class($selector))($context);
        };
        $admissible = 0;
        $observed = [];
        // Each case: policy, admissible others, sittings in play.
        $cases = [['0', 0, 0], ['0', 60, 0], ['0', 60, 400], ['25', 24, 0], ['25', 25, 0], ['50', 49, 0], ['50', 49, 1],
            ['50', 50, 0], ['50', 51, 0], ['400', 399, 0], ['400', 400, 0], ['400', 60, 339], ['400', 60, 340]];
        $playing = 0;
        foreach ($cases as [$policy, $others, $inplay]) {
            set_config('population_minimum', $policy, 'local_catquiz');
            if ($others > $admissible) {
                $this->abilities($others - $admissible);
                $admissible = $others;
            } else if ($others < $admissible) {
                // Fewer: the newest rows of the surplus persons taken away (a fixture, not the product).
                $ids = array_keys($DB->get_records(
                    'local_catquiz_personparams',
                    ['contextid' => self::CONTEXT],
                    'id DESC',
                    'id',
                    0,
                    $admissible - $others
                ));
                $DB->delete_records_list('local_catquiz_personparams', 'id', $ids);
                $admissible = $others;
            }
            if ($inplay !== $playing) {
                $DB->delete_records('local_catquizlab_attempt', ['runid' => $runid]);
                $this->playing($runid, $inplay);
                $playing = $inplay;
            }
            $guard = population_guard::state($runid);
            $engine = $mean();
            $observed["{$policy}: {$others} + {$inplay}"] = [$guard['blocked'] ? 'held' : 'starts',
                $engine === null ? 'no population' : 'population'];
        }

        $this->assertSame([
            '0: 0 + 0' => ['starts', 'no population'],
            '0: 60 + 0' => ['starts', 'no population'],
            '0: 60 + 400' => ['starts', 'no population'],
            '25: 24 + 0' => ['starts', 'no population'],
            '25: 25 + 0' => ['held', 'population'],
            '50: 49 + 0' => ['starts', 'no population'],
            '50: 49 + 1' => ['held', 'no population'],
            '50: 50 + 0' => ['held', 'population'],
            '50: 51 + 0' => ['held', 'population'],
            '400: 399 + 0' => ['starts', 'no population'],
            '400: 400 + 0' => ['held', 'population'],
            '400: 60 + 339' => ['starts', 'no population'],
            '400: 60 + 340' => ['held', 'no population'],
        ], $observed);
        // The invariant itself, over every case: a sitting that starts never gets a population.
        foreach ($observed as $case => [$guard, $engine]) {
            $this->assertFalse($guard === 'starts' && $engine === 'population', $case);
        }
    }
}
