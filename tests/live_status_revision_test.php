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
use local_catquizlab\local\execution_queue;
use local_catquizlab\local\live_revision;
use local_catquizlab\local\registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\external\live_status::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\live_revision::class)]
/**
 * The live poll of a settled scope (#199 AK06, DoD02): "unchanged" for a few counts, never for a scope in play.
 *
 * The poll computed the whole operations view every two seconds, also for experiments long finished. A settled scope
 * (no sitting open, no run moving, no worker reporting in) asked with its revision is answered "unchanged" without the
 * view; any change of what the view is drawn from gives another revision and the full answer; a scope in play is always
 * answered in full (forecasts, guard and recovery move with the clock); the revision is the scope's, not another's; the
 * capability is checked first. RED with the endpoint of 2026122100: it took no revision and computed the view on every
 * call.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\external\live_status
 * @covers     \local_catquizlab\local\live_revision
 */
final class live_status_revision_test extends \advanced_testcase {
    /**
     * An experiment with one finished run of three collected sittings.
     *
     * @return array{experimentid: int, runid: int, sittings: int[]}
     */
    protected function settled_experiment(): array {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['status' => registry::STATUS_FINISHED]);
        $sittings = [];
        for ($i = 0; $i < 3; $i++) {
            $sittings[] = (int) $DB->insert_record('local_catquizlab_attempt', (object) [
                'runid' => (int) $run->id, 'personid' => 0, 'status' => attempt_scheduler::STATUS_COLLECTED, 'tries' => 1,
                'nextruntime' => 0, 'timecreated' => time() - 100, 'timemodified' => time() - 100,
            ]);
        }

        return ['experimentid' => (int) $run->experimentid, 'runid' => (int) $run->id, 'sittings' => $sittings];
    }

    /**
     * A poll as the page makes it, its answer validated as over AJAX, and the reads it took.
     *
     * @param int $experimentid The experiment.
     * @param string $revision The revision the page has.
     * @return array{0: array, 1: int}
     */
    protected function poll(int $experimentid, string $revision = ''): array {
        global $DB;

        // A request of its own: what the last one evaluated of the load guard, for its second, is not there. Two calls within
        // one second of the clock cost two queries fewer than two in different ones (MariaDB, gate of 25.12.2026).
        $memo = new \ReflectionProperty(\local_catquizlab\local\worker_capacity::class, 'viewverdict');
        $memo->setAccessible(true);
        $memo->setValue(null, []);
        // Nor is the share of database connections, which a process keeps for ten seconds: two queries on MariaDB.
        (new \ReflectionProperty(\local_catquizlab\local\work_budget::class, 'reading'))->setValue(null, null);
        $before = $DB->perf_get_reads();
        $answer = live_status::execute($experimentid, 0, $revision);
        $reads = $DB->perf_get_reads() - $before;

        return [\core_external\external_api::clean_returnvalue(live_status::execute_returns(), $answer), $reads];
    }

    /**
     * Settled and asked with its revision: "unchanged", for the revision's few counts and not the view.
     *
     * @return void
     */
    public function test_a_settled_scope_with_its_revision_is_unchanged_and_cheap(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        ['experimentid' => $e] = $this->settled_experiment();

        [$full, $fullreads] = $this->poll($e);
        $this->assertTrue($full['settled']);
        $this->assertFalse($full['unchanged']);
        $this->assertNotSame('', $full['revision']);
        $this->assertSame(3, $full['collected']);
        $this->assertArrayHasKey('runs', $full);

        [$again, $againreads] = $this->poll($e, $full['revision']);
        $this->assertTrue($again['unchanged']);
        $this->assertSame($full['revision'], $again['revision']);
        $this->assertArrayNotHasKey('runs', $again, 'the view is not computed');
        // Twelve for the scope, nine at most for what the installation does beside it (#220), and two for the connections of
        // the database: none grows.
        $this->assertLessThanOrEqual(12 + 9 + 2, $againreads, 'a few counts: what a request of its own takes, at any time');
        $this->assertGreaterThan($againreads * 1.5, $fullreads, 'against the full view');

        // Without its revision (a first load, a reload): the full answer.
        [$plain] = $this->poll($e);
        $this->assertFalse($plain['unchanged']);
    }

    /**
     * Every change the view is drawn from moves the revision, and the full answer comes back.
     *
     * @return array<string, array{0: string}>
     */
    public static function changes(): array {
        return [
            'a sitting changed within the same second' => ['sittingtime'],
            'a sitting queued again (resume)' => ['requeue'],
            'an execution event (history)' => ['history'],
            'a run event (run log)' => ['runlog'],
            'the run restarted' => ['runstatus'],
            'the experiment edited' => ['experiment'],
            'a setting changed' => ['setting'],
        ];
    }

    /**
     * Each change on its own: another revision, the full answer.
     *
     * @dataProvider changes
     * @param string $change The change.
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('changes')]
    public function test_a_change_moves_the_revision(string $change): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        ['experimentid' => $e, 'runid' => $runid, 'sittings' => $sittings] = $this->settled_experiment();
        [$first] = $this->poll($e);

        switch ($change) {
            case 'sittingtime':
                // No clock and no count moves: the counter does, and it is what every write of a sitting raises.
                \local_catquizlab\local\run_revision::bump_attempts($sittings[0]);
                break;
            case 'requeue':
                $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_QUEUED, ['id' => $sittings[0]]);
                break;
            case 'history':
                $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $sittings[0], 'runid' => $runid,
                    'tryno' => 1, 'outcome' => 'note', 'timecreated' => time() - 100]);
                break;
            case 'runlog':
                \local_catquizlab\local\run_log::record($runid, \local_catquizlab\local\run_log::RUN_RESUMED, []);
                break;
            case 'runstatus':
                $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_READY, ['id' => $runid]);
                break;
            case 'experiment':
                $DB->set_field('local_catquizlab_experiment', 'timemodified', time() + 5, ['id' => $e]);
                break;
            case 'setting':
                set_config('loadguard_minfailures', 7, 'local_catquizlab');
                break;
        }

        [$after] = $this->poll($e, $first['revision']);
        $this->assertNotSame($first['revision'], $after['revision'], $change);
        $this->assertFalse($after['unchanged'], $change);
        $this->assertArrayHasKey('runs', $after);
    }

    /**
     * Re-audit 2026122200: the workers serve other experiments; a finished experiment's view is not moved by them,
     * stays settled and is answered "unchanged". The site's scope is moved by a worker that comes.
     *
     * @return void
     */
    public function test_workers_elsewhere_do_not_move_a_finished_experiment(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        ['experimentid' => $e] = $this->settled_experiment();
        [$first] = $this->poll($e);
        [$site] = $this->poll(0);
        $worker = $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_worker('cqlrevision');
        global $DB;
        $DB->set_field('local_catquizlab_worker', 'heartbeat', time(), ['id' => $worker->id]);
        [$after] = $this->poll($e, $first['revision']);
        $this->assertSame($first['revision'], $after['revision']);
        $this->assertTrue($after['settled']);
        $this->assertTrue($after['unchanged']);
        [$siteafter] = $this->poll(0, $site['revision']);
        $this->assertNotSame($site['revision'], $siteafter['revision'], 'the site scope sees the worker');
    }

    /**
     * A scope in play is answered in full, its revision unchanged or not; one experiment's revision is not another's.
     *
     * @return void
     */
    public function test_a_scope_in_play_is_always_answered_in_full(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        ['experimentid' => $e, 'sittings' => $sittings] = $this->settled_experiment();
        $DB->set_field('local_catquizlab_attempt', 'status', attempt_scheduler::STATUS_RUNNING, ['id' => $sittings[1]]);
        [$first] = $this->poll($e);
        $this->assertFalse($first['settled']);
        [$again] = $this->poll($e, $first['revision']);
        $this->assertFalse($again['unchanged'], 'in play: the clock moves the view');
        $this->assertSame($first['revision'], live_revision::of($e)['revision']);

        ['experimentid' => $other] = $this->settled_experiment();
        [$otherfirst] = $this->poll($other);
        $this->assertNotSame($otherfirst['revision'], $first['revision']);
        [$cross] = $this->poll($other, $first['revision']);
        $this->assertFalse($cross['unchanged'], 'another scope\'s revision is not this one\'s');
    }

    /**
     * A deadline of the load guard ahead: the site's view changes with the clock and is not settled; an experiment that
     * has ended is not held up by it (re-audit 2026122301), and hears of the workers and the pipeline beside "unchanged".
     * The guard's own caches, which the view stamps on every computation, move no revision.
     *
     * @return void
     */
    public function test_the_guard_deadline_and_the_views_own_caches(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        ['experimentid' => $e] = $this->settled_experiment();
        [$first] = $this->poll($e);
        [$second] = $this->poll($e, $first['revision']);
        $this->assertTrue($second['unchanged'], 'the guard\'s own check and the preflight caches are not a change');

        set_config('loadguard', json_encode(['checked' => time(), 'since' => time() - 300, 'until' => time() + 120,
            'noreleaseuntil' => 0, 'released' => []]), 'local_catquizlab');
        [$held] = $this->poll($e, $first['revision']);
        $this->assertTrue($held['settled']);
        $this->assertTrue($held['unchanged']);
        $this->assertSame(0, $held['liveworkers']);
        $this->assertSame(
            ['catquizlab-pipeline-state', 'catquizlab-pipeline-reason'],
            array_column($held['regions'], 'name')
        );
        $this->assertArrayNotHasKey('progress', $held);
        [$site] = $this->poll(0);
        $this->assertFalse($site['settled']);
        [$site] = $this->poll(0, $site['revision']);
        $this->assertFalse($site['unchanged']);
    }

    /**
     * Accepted into the line, no run there yet: about to move, and asked about as what plays (23.12.2026).
     *
     * @return void
     */
    public function test_an_experiment_in_the_line_is_not_settled(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $e = (int) $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_experiment()->id;
        $this->assertTrue(live_revision::of($e)['settled']);
        $entry = $DB->insert_record('local_catquizlab_execqueue', (object) ['experimentid' => $e,
            'state' => execution_queue::WAITING, 'position' => 1, 'timecreated' => time()]);
        [$first] = $this->poll($e);
        $this->assertFalse($first['settled']);
        [$again] = $this->poll($e, $first['revision']);
        $this->assertFalse($again['unchanged']);
        $this->assertFalse(live_revision::of(0)['settled']);
        $DB->update_record('local_catquizlab_execqueue', (object) ['id' => $entry, 'state' => execution_queue::CANCELLED,
            'timefinished' => time()]);
        $this->assertTrue(live_revision::of($e)['settled']);
    }

    /**
     * What a page is made of is its own: a run of another experiment does not make it reload itself.
     *
     * @return void
     */
    public function test_the_shape_of_an_experiments_page(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        ['experimentid' => $e] = $this->settled_experiment();
        $own = live_status::current_shape($e);
        $site = live_status::current_shape();
        ['experimentid' => $other] = $this->settled_experiment();
        $this->assertSame($own, live_status::current_shape($e));
        $this->assertNotSame($site, live_status::current_shape());
        $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_run(['experimentid' => $e]);
        $this->assertNotSame($own, live_status::current_shape($e));
        $this->assertSame($own, live_status::current_shape($other));
    }

    /**
     * Without the capability, nothing — not even the revision.
     *
     * @return void
     */
    public function test_the_capability_comes_first(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        ['experimentid' => $e] = $this->settled_experiment();
        $revision = live_revision::of($e)['revision'];
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        live_status::execute($e, 0, $revision);
    }
}
