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
use local_catquizlab\local\attempt_history;
use local_catquizlab\local\attempt_scheduler;
use local_catquizlab\local\registry;
use local_catquizlab\local\request_mode;
use local_catquizlab\local\worker_capacity;
use local_catquizlab\local\worker_runtime;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\request_mode::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_capacity::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\worker_runtime::class)]
/**
 * A view writes nothing (#199, re-audit 2026122200: "a normal GET writes the load guard's and the preflight's
 * configuration").
 *
 * In a read-only request (a GET, or a view that declares itself so: the live poll), the load guard is evaluated for the
 * request only — not stored, no throttle entry logged —, the network is not asked, and the live poll itself performs no
 * write at all. A request that may write (a heartbeat, the scheduled task, the CLI) stores them as
 * before. RED with 2026122200: the poll and the guard wrote.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\request_mode
 * @covers     \local_catquizlab\local\worker_capacity
 * @covers     \local_catquizlab\local\worker_runtime
 */
final class request_readonly_test extends \advanced_testcase {
    protected function tearDown(): void {
        request_mode::reset();
        worker_runtime::ask_network(false);
        parent::tearDown();
    }

    /**
     * Failed executions enough to trip the guard, in its window.
     *
     * @return int The run.
     */
    protected function failures(): int {
        global $DB;

        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['status' => registry::STATUS_RUNNING]);
        for ($i = 0; $i < 12; $i++) {
            $DB->insert_record('local_catquizlab_attemptlog', (object) ['runid' => (int) $run->id, 'attemptid' => $i + 1,
                'tryno' => 1, 'outcome' => attempt_history::FAILED, 'reasoncode' => 'navigation_error',
                'timecreated' => time() - 10]);
        }

        return (int) $run->id;
    }

    /**
     * A stale guard in a view: the verdict for the request, nothing stored, nothing logged; stored by a writer.
     *
     * @return void
     */
    public function test_the_guard_is_evaluated_not_stored_in_a_view(): void {
        global $DB;

        $this->resetAfterTest();
        $this->failures();
        set_config('loadguard_minfailures', 3, 'local_catquizlab');
        $stale = json_encode(['checked' => time() - 3600, 'until' => 0, 'released' => []]);
        set_config('loadguard', $stale, 'local_catquizlab');
        $logs = $DB->count_records('local_catquizlab_runlog');

        request_mode::reset(true);
        $writes = $DB->perf_get_writes();
        $guard = worker_capacity::load_guard();
        $this->assertSame(0, $DB->perf_get_writes() - $writes, 'a view stored nothing');
        $this->assertSame($stale, get_config('local_catquizlab', 'loadguard'));
        $this->assertSame($logs, $DB->count_records('local_catquizlab_runlog'));
        $this->assertGreaterThan(0, $guard['failures'], 'the view still sees the verdict as it is now');

        request_mode::reset(false);
        $kept = worker_capacity::load_guard();
        $this->assertNotSame($stale, get_config('local_catquizlab', 'loadguard'), 'a writer keeps it');
        $this->assertSame($guard['throttled'], $kept['throttled'], 'the same verdict either way');
    }

    /**
     * A view does not wait for the network: only the preparation page asks, and what it learned is kept for the others —
     * in the cache, not in the database.
     *
     * Behind a firewall that does not answer, the settings page took 17 and the preparation page 41 seconds, at every
     * view (29.12.2026). RED with 2026122800.
     *
     * @return void
     */
    public function test_only_the_preparation_page_asks_the_network(): void {
        $this->resetAfterTest();
        // Nothing listens there: refused at once, and a request that was made leaves its answer.
        $url = 'http://127.0.0.1:9/';
        $key = 'preflight_' . md5($url);
        $cache = \cache::make('local_catquizlab', 'preflight');

        request_mode::reset(true);
        $answer = worker_runtime::reachable($url);
        $this->assertSame(['ok' => false, 'error' => '', 'asked' => false], $answer, 'not known, and said so');
        $this->assertFalse($cache->get($key), 'no request was made');

        worker_runtime::ask_network();
        $asked = worker_runtime::reachable($url);
        $this->assertFalse($asked['ok']);
        $this->assertNotSame('', $asked['error']);
        $this->assertArrayNotHasKey('asked', $asked);
        $this->assertFalse(get_config('local_catquizlab', $key), 'a view stores nothing in the database');
        $this->assertSame($asked['error'], $cache->get($key)['error']);

        // The next page shows that answer, however old; the preparation page asks again once it is too old.
        worker_runtime::ask_network(false);
        $cache->set($key, ['ok' => true, 'error' => '', 'at' => time() - 10 * worker_runtime::NETWORK_TTL]);
        $this->assertTrue(worker_runtime::reachable($url)['ok']);
        worker_runtime::ask_network();
        $this->assertFalse(worker_runtime::reachable($url)['ok']);

        // A request that may write keeps its answer in the plugin's configuration, and the newer answer counts.
        $cache->delete($key);
        request_mode::reset(false);
        worker_runtime::reachable($url);
        $this->assertNotFalse(get_config('local_catquizlab', $key));
        request_mode::reset(true);
        worker_runtime::ask_network(false);
        $this->assertFalse(worker_runtime::reachable($url)['ok']);
        $cache->set($key, ['ok' => true, 'error' => '', 'at' => time() + 5]);
        $this->assertTrue(worker_runtime::reachable($url)['ok']);
    }

    /**
     * The step says "not checked yet" where nobody asked, not that the host cannot be reached.
     *
     * @return void
     */
    public function test_an_unknown_answer_is_not_a_failure_of_the_network(): void {
        $this->resetAfterTest();
        worker_runtime::forget_network_checks();
        request_mode::reset(true);
        $steps = array_column(worker_runtime::preflight(true), null, 'id');
        foreach (['npmregistry', 'browserdownload'] as $id) {
            $this->assertFalse($steps[$id]['ok']);
            $this->assertSame(get_string('preflight:notasked', 'local_catquizlab'), $steps[$id]['detail']);
        }
    }

    /**
     * The live poll of a scope with a stale guard: no write at all, in full and when unchanged.
     *
     * @return void
     */
    public function test_the_live_poll_writes_nothing(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['status' => registry::STATUS_FINISHED]);
        $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => (int) $run->id, 'personid' => 0,
            'status' => attempt_scheduler::STATUS_COLLECTED, 'tries' => 1, 'nextruntime' => 0,
            'timecreated' => time() - 100, 'timemodified' => time() - 100]);
        set_config(
            'loadguard',
            json_encode(['checked' => time() - 3600, 'until' => 0, 'released' => []]),
            'local_catquizlab'
        );
        request_mode::reset();
        // Moodle's own record of the user's last access (core, once a minute) is no write of this view.
        global $USER;
        $USER->lastaccess = time();
        $DB->set_field('user', 'lastaccess', $USER->lastaccess, ['id' => $USER->id]);
        $writes = $DB->perf_get_writes();
        $first = live_status::execute((int) $run->experimentid, 0, '');
        $second = live_status::execute((int) $run->experimentid, 0, (string) $first['revision']);
        $this->assertSame(0, $DB->perf_get_writes() - $writes, 'the poll wrote');
        $this->assertTrue((bool) $second['unchanged']);
        $this->assertNull(request_mode::declared(), 'the poll is a view for its own call only');
    }

    /**
     * The engine's measures of old sittings are written by their task, a share at a time, oldest first: it moves on
     * past every sitting it looked at, writes none where the engine has nothing, and requeues itself while any are left.
     *
     * @return void
     */
    public function test_the_engine_measures_are_backfilled_by_their_task(): void {
        global $DB;

        $this->resetAfterTest();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $run = $generator->create_run(['status' => registry::STATUS_FINISHED]);
        $ids = [];
        foreach ([1, 2, 3] as $n) {
            $ids[] = (int) $DB->insert_record('local_catquizlab_attempt', (object) ['runid' => (int) $run->id,
                'personid' => 0, 'status' => attempt_scheduler::STATUS_COLLECTED, 'tries' => 1, 'nextruntime' => 0,
                'engineattemptid' => 990000 + $n, 'tracejson' => json_encode(['items' => [1]]),
                'timecreated' => time(), 'timemodified' => time()]);
        }
        $before = $DB->get_fieldset_select('local_catquizlab_attempt', 'tracejson', 'runid = ?', [(int) $run->id]);
        [$written, $last] = \local_catquizlab\task\backfill_engine_measures::fill(0, 2);
        $this->assertSame([0, $ids[1]], [$written, $last], 'two looked at, none the engine knows');
        [$written, $last] = \local_catquizlab\task\backfill_engine_measures::fill($last, 2);
        $this->assertSame([0, $ids[2]], [$written, $last]);
        $this->assertSame([0, $ids[2]], \local_catquizlab\task\backfill_engine_measures::fill($last, 2), 'nothing left');
        $this->assertSame($before, $DB->get_fieldset_select(
            'local_catquizlab_attempt',
            'tracejson',
            'runid = ?',
            [(int) $run->id]
        ));
    }
}
