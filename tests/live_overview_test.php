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

use local_catquizlab\external\live_status;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\experiment_status;
use local_catquizlab\local\live_overview;
use local_catquizlab\local\registry;

/**
 * Tests: what is at work now, directly under the choice of the experiment (#220).
 *
 * The figures of an experiment said apart; every kind of work in its state with what it is about; nothing of another
 * experiment shown as this one's; a bounded list; the same number of queries for one run and for a hundred; an answer
 * without rows where the page has them; a process that stood still goes on from its row.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\live_overview
 * @covers     \local_catquizlab\external\live_status
 */
final class live_overview_test extends \advanced_testcase {
    /** @var \local_catquizlab_generator */
    protected $generator;

    /**
     * Cron has just run.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('lastcronstart', time(), 'tool_task');
        $this->generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
    }

    /**
     * Sittings of a run, many at once.
     *
     * @param int $runid The run.
     * @param mixed[] $kinds How many of each end: regular, technical, or a status by its number.
     * @return void
     */
    protected function sittings(int $runid, array $kinds): void {
        global $DB;

        $rows = [];
        foreach ($kinds as $kind => $count) {
            for ($i = 0; $i < $count; $i++) {
                $rows[] = (object) ['runid' => $runid, 'personid' => 0, 'tries' => 1, 'nextruntime' => 0, 'timecreated' => 1,
                    'timemodified' => 1, 'status' => is_int($kind) ? $kind : attempt_scheduler::STATUS_COLLECTED,
                    'completionjson' => is_int($kind) ? null : json_encode(['class' => $kind])];
            }
        }
        $DB->insert_records('local_catquizlab_attempt', $rows);
    }

    /**
     * The overview of an experiment, its rows by their keys.
     *
     * @param int $experimentid The experiment, or 0.
     * @return array<string, array<string, mixed>>
     */
    protected function rows(int $experimentid = 0): array {
        experiment_status::reset();

        return array_column(live_overview::build($experimentid, experiment_status::snapshot($experimentid))['rows'], null, 'key');
    }

    /**
     * Collected, regular, technical and failed for good are four figures (#215's experiment, a tenth of its size).
     *
     * @return void
     */
    public function test_the_ends_are_said_apart(): void {
        $run = $this->generator->create_run(['status' => registry::STATUS_FINISHED]);
        $this->sittings((int) $run->id, ['regular' => 1169, 'technical' => 31]);

        $row = $this->rows((int) $run->experimentid)['experiment'];

        $this->assertSame('1 200 of 1 200 sittings', $row['amount']);
        $this->assertSame('1 169 regular · 31 technical diagnoses · 0 failed for good', $row['detail']);
        $this->assertSame(['experiment', 100], [$row['scope'], $row['percent']]);
    }

    /**
     * Each kind of work in its state, about its own object.
     *
     * @return void
     */
    public function test_each_kind_of_work(): void {
        global $DB;

        $mine = $this->generator->create_run(['status' => registry::STATUS_SCHEDULED]);
        $other = $this->generator->create_run(['status' => registry::STATUS_SCHEDULED]);
        $this->assertNotEquals($mine->experimentid, $other->experimentid);
        $now = time();
        foreach ([[$mine, 'held', null], [$other, 'waiting', 'turn']] as [$run, $state, $reason]) {
            $DB->insert_record('local_catquizlab_budget', (object) ['kind' => 'setup', 'object' => 'run:' . $run->id,
                'state' => $state, 'slot' => 1, 'reason' => $reason, 'runid' => $run->id, 'taskid' => 0, 'checks' => 0,
                'nextcheck' => $now + 30, 'timecreated' => $now, 'timechanged' => $now]);
        }
        $this->generator->create_person(['runid' => $mine->id, 'moodleuserid' => 2]);
        $this->generator->create_person(['runid' => $mine->id, 'moodleuserid' => 0]);
        $chain = static fn(string $state, int $last, ?int $total, ?string $error = null): int => (int) $DB->insert_record(
            'local_catquizlab_chain',
            (object) ['object' => 'run:' . $other->id . $state . $last, 'phase' => 'collect_run', 'generation' => 'g' . $last,
                'state' => $state, 'packet' => 3, 'lastid' => 0, 'done' => 150, 'total' => $total, 'unit' => 'sittings',
                'tries' => $error === null ? 0 : 6, 'taskid' => 0, 'runid' => $other->id, 'data' => '{}', 'carry' => '{}',
                'error' => $error, 'userid' => 0, 'timecreated' => $last, 'timechanged' => $last]
        );
        $running = $chain('running', $now, 1000);
        $open = $chain('running', $now - 1, null);
        $silent = $chain('running', $now - 1000, 1000);
        $failed = $chain('failed', $now, 1000, 'The database said no.');
        $DB->insert_record('local_catquizlab_coursegate', (object) ['courseid' => 77, 'state' => 'closing', 'generation' => 2,
            'owner' => 'x', 'what' => 'activity', 'runid' => $mine->id, 'timechanged' => $now, 'modulesjson' => null]);
        task\delete_experiment::queue((int) $other->experimentid, false);
        $DB->set_field('task_adhoc', 'faildelay', 60, ['classname' => '\\local_catquizlab\\task\\delete_experiment']);

        $rows = $this->rows((int) $mine->experimentid);

        $said = array_map(static fn(array $row): array => [$row['state'], $row['scope'], $row['amount']], $rows);
        $this->assertSame(['setup', 'experiment', '1 of 2 accounts'], $said['setup:run:' . $mine->id]);
        $this->assertSame(['waiting', 'other', ''], $said['setup:run:' . $other->id]);
        $this->assertSame('Other work has waited longer and comes first.', $rows['setup:run:' . $other->id]['reason']);
        $this->assertStringStartsWith('Asked again at', $rows['setup:run:' . $other->id]['next']);
        $this->assertSame(['running', 'other', '150 of 1 000 sittings'], $said['chain' . $running]);
        $this->assertSame([true, 15, 'Packet 4'], [$rows['chain' . $running]['haspercent'], $rows['chain' . $running]['percent'],
            $rows['chain' . $running]['packet']]);
        // The whole is not known: no percentage is made up.
        $this->assertSame(['150 sittings', false], [$rows['chain' . $open]['amount'], $rows['chain' . $open]['haspercent']]);
        $this->assertSame('silent', $rows['chain' . $silent]['state']);
        $this->assertSame(['error', 'The database said no.', $failed], [$rows['chain' . $failed]['state'],
            $rows['chain' . $failed]['reason'], $rows['chain' . $failed]['goon']]);
        $this->assertSame(['waiting', 'experiment', '0 sittings hold'], $said['course77']);
        $this->assertSame('error', $rows['task:delete_experiment']['state']);
        // What needs somebody comes first, after the experiment itself.
        $this->assertSame('experiment', array_key_first($rows));
        $this->assertSame('error', array_values($rows)[1]['state']);
    }

    /**
     * Cron that does not come is said; so is the global pause.
     *
     * @return void
     */
    public function test_what_holds_everything(): void {
        $this->assertSame([], $this->rows());
        set_config('lastcronstart', time() - DAYSECS, 'tool_task');
        local\global_control::pause(2, 'test');

        $rows = $this->rows();

        $this->assertSame('error', $rows['cron']['state']);
        $this->assertSame('paused', $rows['control']['state']);
    }

    /**
     * One run or a hundred: the same queries, and a list with an end.
     *
     * @return void
     */
    public function test_the_queries_do_not_grow_with_the_runs(): void {
        global $DB;

        $experiment = $this->generator->create_experiment();
        $queries = [];
        // The first one fills Moodle's caches and does not count.
        foreach ([1, 1, 98] as $more) {
            for ($i = 0; $i < $more; $i++) {
                $run = $this->generator->create_run(['experimentid' => $experiment->id, 'status' => registry::STATUS_SCHEDULED]);
                $DB->insert_record('local_catquizlab_budget', (object) ['kind' => 'setup', 'object' => 'run:' . $run->id,
                    'state' => 'waiting', 'slot' => 0, 'reason' => 'full', 'runid' => $run->id, 'taskid' => 0, 'checks' => 0,
                    'nextcheck' => 0, 'timecreated' => $i, 'timechanged' => $i]);
            }
            experiment_status::reset();
            $status = experiment_status::snapshot((int) $experiment->id);
            $this->generator->settle_load_guard();
            $before = $DB->perf_get_reads();
            $view = live_overview::build((int) $experiment->id, $status);
            $queries[] = $DB->perf_get_reads() - $before;
        }
        // One more, whatever the number: how many wait is counted where they are more than are read.
        $this->assertSame($queries[1] + 1, $queries[2]);
        $this->assertCount(live_overview::MOST + 1, $view['rows']);
        $this->assertSame((40 - live_overview::MOST) . ' more, not shown', $view['more']);
    }

    /**
     * The poll sends the items once; then nothing until one changes. A finished experiment keeps its own item, and what the
     * installation does beside it is still told.
     *
     * @return void
     */
    public function test_the_poll_sends_what_changed(): void {
        global $DB;

        $run = $this->generator->create_run(['status' => registry::STATUS_FINISHED]);
        $this->sittings((int) $run->id, ['regular' => 2]);
        $id = (int) $run->experimentid;
        $ask = static fn(string $revision, string $processes): array => \core_external\external_api::clean_returnvalue(
            live_status::execute_returns(),
            live_status::execute($id, 0, $revision, $processes)
        );
        $first = $ask('', '');
        $this->assertSame([false, false, 1], [$first['processes']['unchanged'], $first['processes']['keep'],
            count($first['processes']['rows'])]);
        $this->assertStringContainsString('data-process="experiment"', $first['processes']['rows'][0]['html']);
        $same = $ask('', $first['processes']['revision']);
        $this->assertSame([true, []], [$same['processes']['unchanged'], $same['processes']['rows']]);

        $settled = $ask($first['revision'], $first['processes']['revision']);
        $this->assertTrue($settled['unchanged']);
        $this->assertSame([true, []], [$settled['processes']['keep'], $settled['processes']['rows']]);
        $DB->insert_record('local_catquizlab_budget', (object) ['kind' => 'bulk', 'object' => 'export_run:abc', 'state' => 'held',
            'slot' => 1, 'runid' => 0, 'taskid' => 0, 'checks' => 0, 'nextcheck' => 0, 'timecreated' => 1, 'timechanged' => 1]);
        $beside = $ask($first['revision'], $settled['processes']['revision']);
        $this->assertTrue($beside['unchanged'], 'the experiment is not worked out again');
        $this->assertSame(['bulk:export_run:abc'], array_column($beside['processes']['rows'], 'key'));
    }

    /**
     * Who may only look gets no button.
     *
     * @return void
     */
    public function test_the_button_needs_the_right_to_run(): void {
        global $DB;

        $DB->insert_record('local_catquizlab_chain', (object) ['object' => 'site', 'phase' => 'release_held_runs',
            'generation' => 'g', 'state' => 'failed', 'packet' => 0, 'lastid' => 0, 'done' => 0, 'total' => 3, 'unit' => 'runs',
            'tries' => 6, 'taskid' => 0, 'runid' => 0, 'data' => '{}', 'carry' => '{}', 'error' => 'x', 'userid' => 0,
            'timecreated' => time(), 'timechanged' => time()]);
        $this->assertStringContainsString('goonchain', live_overview::render(0, null));
        $role = $this->getDataGenerator()->create_role();
        assign_capability('local/catquizlab:view', CAP_ALLOW, $role, \context_system::instance());
        $user = $this->getDataGenerator()->create_user();
        role_assign($role, $user->id, \context_system::instance());
        $this->setUser($user);
        $html = live_overview::render(0, null);
        $this->assertStringContainsString('Releasing held runs', $html);
        $this->assertStringNotContainsString('goonchain', $html);
    }
}
