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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_catquizlab;

use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\circuit_breaker;
use local_catquizlab\local\experiment_levels;
use local_catquizlab\local\object_actions;
use local_catquizlab\local\progress_overview;
use local_catquizlab\local\registry;
use local_catquizlab\local\repair_plan;
use local_catquizlab\local\run_lifecycle;
use local_catquizlab\output\sittings_view;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\object_actions::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\run_levels::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\experiment_levels::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\output\sittings_view::class)]
/**
 * Every action has its object, its place and its right, and stands there when the object's state allows it (Entwurf 01).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\object_actions
 * @covers     \local_catquizlab\local\run_levels
 * @covers     \local_catquizlab\local\experiment_levels
 * @covers     \local_catquizlab\output\sittings_view
 */
final class object_actions_test extends \advanced_testcase {
    /**
     * @var string[] The 71 combinations of script and action the proposal of 30.12.2026 counted: none may get lost.
     */
    protected const BEFORE = [
        'runs' => 'globalresume globalpause globalstop resetallheld requeuetask prepareexperiment startruns startexperiment '
            . 'stopexperiment resumeexperiment continueexperiment restartstopped provision recheck start resumerun cancel '
            . 'resetcircuit repairaccess cleanscales requeuefailed requeueincomplete reset resetrerun reproduce delete deletedeep '
            . 'queueexport artefactzip requeueattempt restartattempt',
        'operations' => 'killpipeline wizard wizardstart setupruntime setupaccess installbrowser setphpcli selftest startworkers '
            . 'reap releaseorphans releaseguard killtasks killworkers purgeempty exportdebug cleardebug pauserun resumerun',
        'tasks' => 'runscheduled',
        'experiment' => 'createsweep createsweepandstart startdrafts duplicate export archive delete',
        'import' => 'storearchive',
        'presets' => 'extract delete',
        'results' => 'package researchpackage researchpackagelater csv json meta',
        'compare' => 'export',
        'classicref' => 'assign revoke export',
    ];

    /** @var int The experiment. */
    protected int $experimentid = 0;

    /**
     * An experiment.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->experimentid = (int) $this->plugin()->create_experiment(['name' => 'A & B'])->id;
    }

    /**
     * The generator.
     *
     * @return \local_catquizlab_generator
     */
    protected function plugin(): \local_catquizlab_generator {
        return $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
    }

    /**
     * A sitting of somebody new.
     *
     * @param int $run Its run.
     * @param int $status Its status.
     * @param string|null $error What it reported.
     * @return int
     */
    protected function sitting(int $run, int $status, ?string $error = null): int {
        global $DB;

        return (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => $run, 'status' => $status,
            'personid' => $this->plugin()->create_person(['runid' => $run])->id, 'tries' => 1, 'lasterror' => $error,
            'timecreated' => time(), 'timemodified' => time()]);
    }

    /**
     * The keys a bar offers, those behind "More" too.
     *
     * @param mixed[] $bar The bar.
     * @param string $where buttons or more.
     * @return string[]
     */
    protected static function keys(array $bar, string $where = 'buttons'): array {
        return array_map(static fn(array $b): string => $b['key'] !== '' ? $b['key'] : $b['action'], $bar[$where]);
    }

    /**
     * What the scripts carry out is what the inventory lists, in both directions, and nothing of before is gone.
     *
     * @return void
     */
    public function test_the_inventory_is_what_the_scripts_do(): void {
        $found = [];
        foreach (glob(__DIR__ . '/../*.php') as $file) {
            $script = basename($file, '.php');
            $code = file_get_contents($file);
            $names = [];
            preg_match_all("/(?:\\\$action|'action', '', PARAM_ALPHA\\)) === '([a-z]+)'/", $code, $one);
            preg_match_all('/if \(in_array\(\$action, \[([^\]]*)\]/', $code, $many);
            preg_match_all("/'([a-z]+)'/", implode(',', $many[1]), $listed);
            $names = [...$one[1], ...$listed[1]];
            foreach (array_unique($names) as $name) {
                $found["{$script}:{$name}"] = true;
            }
        }
        // The new pages have one action each, their own confirmation; they are reached by links.
        $new = '/^(remeasure|logcleanup|diagnosis|index|settings):/';
        $own = array_filter(array_keys($found), static fn(string $k): bool => preg_match($new, $k)
            === 1);
        $found = array_diff(array_keys($found), $own);
        sort($found);
        $listed = array_keys(object_actions::INVENTORY);
        sort($listed);
        $this->assertSame($listed, $found);

        $before = [];
        foreach (self::BEFORE as $script => $names) {
            foreach (explode(' ', $names) as $name) {
                $before[] = "{$script}:{$name}";
            }
        }
        $this->assertCount(71, $before);
        $this->assertSame([], array_values(array_diff($before, $listed)));
        // Disabled on purpose, and it stays so.
        $this->assertSame([object_actions::NOWHERE], array_values(array_unique(array_column(array_filter(
            object_actions::INVENTORY,
            static fn(string $k): bool => $k === 'operations:purgeempty',
            ARRAY_FILTER_USE_KEY
        ), 1))));
    }

    /**
     * What is said to be previewed is refused without a preview by the script that carries it out.
     *
     * @return void
     */
    public function test_repairs_are_the_gated_ones(): void {
        $repairs = array_filter(object_actions::INVENTORY, static fn(array $a): bool => $a[1] === object_actions::REPAIR);
        foreach ($repairs as $key => [, , $how]) {
            $action = explode(':', $key)[1];
            $this->assertSame(object_actions::PREVIEW, $how, $key);
            $this->assertTrue(isset(repair_plan::GATED[$action]) || isset(repair_plan::OWN_PREVIEW[$action]), $key);
        }
        foreach (repair_plan::GATED as $action => [, $page]) {
            $this->assertArrayHasKey("{$page}:{$action}", object_actions::INVENTORY);
        }
    }

    /**
     * A run in each state offers what that state allows, and nothing else.
     *
     * @return void
     */
    public function test_a_run_offers_what_its_state_allows(): void {
        global $DB;

        $wanted = [
            registry::STATUS_DRAFT => ['runs:start'],
            registry::STATUS_SCHEDULED => ['runs:provision', 'cancel'],
            registry::STATUS_READY => ['operations:pauserun', 'cancel'],
            registry::STATUS_RUNNING => ['operations:pauserun', 'cancel'],
            registry::STATUS_AGGREGATING => ['cancel'],
            registry::STATUS_FINISHED => [],
            registry::STATUS_FAILED => ['resetcircuit', 'heldlog', 'runs:recheck'],
            registry::STATUS_CANCELLED => ['runs:resumerun'],
        ];
        $always = ['details', 'diagnosis', 'log'];
        foreach ($wanted as $status => $keys) {
            $run = $this->plugin()->create_run(['experimentid' => $this->experimentid, 'status' => $status]);
            $run = $DB->get_record('local_catquizlab_run', ['id' => $run->id]);
            $bar = object_actions::run($run);
            $this->assertSame([...$keys, ...$always], self::keys($bar), "status {$status}");
            $this->assertSame('runactions', $bar['section']);
            $more = self::keys(object_actions::more_of_run($run));
            $allowed = registry::allowed_actions($status);
            $this->assertSame($allowed['reset'], in_array('runs:resetrerun', $more, true));
            $this->assertSame($allowed['reset'], in_array('reset', $more, true));
            $this->assertSame($allowed['reproduce'], in_array('runs:reproduce', $more, true));
            $this->assertContains('runs:delete', $more);
        }

        // Paused by a person: the pause can be ended. Held by the breaker: the way is its check, not the end of a pause.
        $run = (int) $this->plugin()->create_run(['experimentid' => $this->experimentid, 'status' => registry::STATUS_RUNNING])->id;
        $read = static fn(): \stdClass => $DB->get_record('local_catquizlab_run', ['id' => $run]);
        run_lifecycle::set_paused($run, true, '', ['by' => 'operator']);
        $this->assertSame(['operations:resumerun', 'cancel', ...$always], self::keys(object_actions::run($read())));
        run_lifecycle::set_paused($run, false);
        run_lifecycle::set_paused($run, true, circuit_breaker::PAUSE_REASON . ':browser_not_started');
        $this->assertSame(['resetcircuit', 'heldlog', 'cancel', ...$always], self::keys(object_actions::run($read())));
        run_lifecycle::set_paused($run, false);
        $this->assertContains('cases', self::keys(object_actions::run($read(), 3)));
    }

    /**
     * Whoever may only look gets the links and no button; whoever may not delete does not see it.
     *
     * @return void
     */
    public function test_rights_decide_what_is_offered(): void {
        global $DB;

        $run = $this->plugin()->create_run(['experimentid' => $this->experimentid, 'status' => registry::STATUS_RUNNING]);
        $run = $DB->get_record('local_catquizlab_run', ['id' => $run->id]);
        $role = $this->getDataGenerator()->create_role();
        assign_capability('local/catquizlab:view', CAP_ALLOW, $role, \context_system::instance());
        $user = $this->getDataGenerator()->create_user();
        role_assign($role, $user->id, \context_system::instance());
        $this->setUser($user);
        $this->assertSame([], array_filter(object_actions::run($run)['buttons'], static fn(array $b): bool => $b['post']));
        $this->assertSame([], self::keys(object_actions::more_of_run($run)));

        assign_capability('local/catquizlab:execute', CAP_ALLOW, $role, \context_system::instance());
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertContains('operations:pauserun', self::keys(object_actions::run($run)));
        $this->assertNotContains('runs:delete', self::keys(object_actions::more_of_run($run)));
    }

    /**
     * The overview: a draft can be started, a finished one leads to its results, and its cases are counted.
     *
     * @return void
     */
    public function test_an_experiment_offers_what_its_state_calls_for(): void {
        $finished = (int) $this->plugin()->create_run(['experimentid' => $this->experimentid,
            'status' => registry::STATUS_FINISHED])->id;
        $this->sitting($finished, attempt_scheduler::STATUS_FAILED, 'login_failed');
        $this->sitting($finished, attempt_scheduler::STATUS_COLLECTED);
        $draft = (int) $this->plugin()->create_experiment(['name' => 'Draft'])->id;
        $html = array_column(experiment_levels::add(progress_overview::build())['experiments'], 'actionshtml', 'experimentid');

        $this->assertStringContainsString(get_string('actions:cases', 'local_catquizlab', 1), $html[$this->experimentid]);
        $this->assertStringContainsString('results.php?experimentid=' . $this->experimentid, $html[$this->experimentid]);
        // The name as it is, escaped once.
        $this->assertStringContainsString('A &amp; B', $html[$this->experimentid]);
        $this->assertStringNotContainsString('&amp;amp;', $html[$this->experimentid]);
        $this->assertStringContainsString('value="startexperiment"', $html[$draft]);
        $this->assertStringNotContainsString('value="stopexperiment"', $html[$draft]);
    }

    /**
     * A sitting is found by its number, its person, its state and its diagnosis, and by nothing of another run.
     *
     * @return void
     */
    public function test_sittings_are_found(): void {
        $run = (int) $this->plugin()->create_run(['experimentid' => $this->experimentid, 'status' => registry::STATUS_RUNNING])->id;
        $running = ['experimentid' => $this->experimentid, 'status' => registry::STATUS_RUNNING];
        $other = (int) $this->plugin()->create_run($running)->id;
        $failed = $this->sitting($run, attempt_scheduler::STATUS_FAILED, 'login_failed');
        $good = $this->sitting($run, attempt_scheduler::STATUS_COLLECTED);
        $theirs = $this->sitting($other, attempt_scheduler::STATUS_FAILED, 'login_failed');
        $found = static fn(array $filter): array => array_map('intval', array_keys((new sittings_view($run, $filter))->rows()[0]));

        $this->assertSame([$failed], $found([]), 'those with a problem first');
        $this->assertSame([$failed, $good], $found(['show' => 'all']));
        $this->assertSame([$failed], $found(['q' => 'login']));
        $this->assertSame([$good], $found(['q' => (string) $good, 'show' => 'all']));
        $this->assertSame([], $found(['q' => 'login', 'show' => 'queued']));
        $this->assertSame([], $found(['q' => '100%']), 'a wildcard is a character');
        $this->assertSame([], $found(['attemptid' => $theirs]), 'a sitting of another run');
        $this->assertSame([$good], $found(['attemptid' => $good]));
        // Somebody else's words in a filter stay words.
        $html = (new sittings_view($run, ['q' => '"><script>x</script>', 'show' => 'nonsense']))->render(false);
        $this->assertStringNotContainsString('<script>', $html);

        // One page at a time, and the next is said.
        for ($i = 0; $i < sittings_view::PERPART; $i++) {
            $this->sitting($run, attempt_scheduler::STATUS_QUEUED);
        }
        $first = (new sittings_view($run, ['show' => 'all']))->render(false);
        $this->assertSame(sittings_view::PERPART, substr_count($first, 'data-sitting='));
        $this->assertStringContainsString('rel="next"', $first);
        $last = (new sittings_view($run, ['show' => 'all', 'page' => 1]))->render(false);
        $this->assertSame(2, substr_count($last, 'data-sitting='));
        $this->assertStringContainsString('rel="prev"', $last);
    }
}
