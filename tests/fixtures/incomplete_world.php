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
use local_catquizlab\local\registry;
use local_catquizlab\local\worker_registry;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/engine_world.php');

/**
 * A run with incomplete sittings of every kind beside those that are none (#221).
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2027 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait incomplete_world {
    use tests\engine_world;

    /** @var int The run. */
    protected int $runid = 0;

    /** @var array<string, int> Its sittings: failed, second, delayed, ended, silent, played, collected. */
    protected array $is = [];

    /**
     * Two failed sittings, one that waits out a delay, one of a worker that has ended, one of a worker that only stopped
     * reporting, one that is being played, and a result.
     *
     * @return void
     */
    protected function incomplete_run(): void {
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $this->runid = (int) $generator->create_run(['status' => registry::STATUS_RUNNING])->id;
        $this->world_activity($this->runid);
        $this->worker('ended', worker_registry::STATUS_CRASHED, 'stopped:process-gone');
        $this->worker('silent', worker_registry::STATUS_CRASHED, worker_registry::STATE_LOST);
        $this->worker('plays', worker_registry::STATUS_RUNNING, 'playing');
        $failed = ['status' => attempt_scheduler::STATUS_FAILED, 'tries' => attempt_scheduler::MAX_TRIES,
            'lasterror' => 'net::ERR_TIMED_OUT'];
        $this->is = [
            'failed' => $this->sitting($failed),
            'second' => $this->sitting($failed),
            'delayed' => $this->sitting(['status' => attempt_scheduler::STATUS_QUEUED, 'tries' => 1,
                'nextruntime' => time() + 3600]),
            'ended' => $this->sitting(['leaseowner' => 'ended', 'leaseexpires' => time() - 5]),
            'silent' => $this->sitting(['leaseowner' => 'silent', 'leaseexpires' => time() - 5]),
            'played' => $this->sitting(['leaseowner' => 'plays', 'leaseexpires' => time() + 300,
                'tries' => attempt_scheduler::MAX_TRIES]),
            'collected' => $this->sitting(['status' => attempt_scheduler::STATUS_COLLECTED,
                'tracejson' => json_encode(['items' => [101], 'responses' => [101 => 1.0], 'nitems' => 1])]),
        ];
    }

    /**
     * A worker's row in the registry.
     *
     * @param string $name Its name.
     * @param int $status Its status.
     * @param string $state Its state.
     * @return void
     */
    protected function worker(string $name, int $status, string $state): void {
        global $DB;

        $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => $name, 'slot' => 1 + $DB->count_records(
            'local_catquizlab_worker'
        ), 'status' => $status, 'workerstate' => $state, 'heartbeat' => time(), 'pid' => 0, 'hostname' => 'elsewhere',
            'generation' => 'g' . $name, 'timecreated' => time() - 900, 'timestarted' => time() - 900, 'timemodified' => time()]);
    }

    /**
     * A sitting with an account; one that was claimed has an execution.
     *
     * @param mixed[] $how Its fields; running by default.
     * @return int
     */
    protected function sitting(array $how): int {
        global $DB;

        $person = $this->getDataGenerator()->get_plugin_generator('local_catquizlab')->create_person(['runid' => $this->runid]);
        $id = (int) $DB->insert_record('local_catquizlab_attempt', (object) ($how + ['runid' => $this->runid,
            'personid' => $person->id, 'status' => attempt_scheduler::STATUS_RUNNING, 'tries' => 1, 'nextruntime' => 0,
            'leaseexpires' => 0, 'timecreated' => time() - 100, 'timemodified' => time() - 100]));
        $this->world_account($id);
        $execution = (int) $DB->insert_record('local_catquizlab_attemptlog', (object) ['attemptid' => $id, 'runid' => $this->runid,
            'tryno' => 1, 'outcome' => attempt_history::STARTED, 'workerid' => $how['leaseowner'] ?? 'ended',
            'timecreated' => time() - 100]);
        $DB->set_field('local_catquizlab_attempt', 'executionid', $execution, ['id' => $id]);

        return $id;
    }

    /**
     * Sittings with their history, as they stand.
     *
     * @param int[] $ids The sittings; all of the run by default.
     * @return array<int, mixed[]>
     */
    protected function stand(array $ids = []): array {
        global $DB;

        $out = [];
        foreach ($DB->get_records('local_catquizlab_attempt', ['runid' => $this->runid], 'id') as $id => $row) {
            if ($ids === [] || in_array((int) $id, $ids, true)) {
                $out[(int) $id] = [(array) $row, array_map(static fn(\stdClass $line): array => (array) $line, $DB->get_records(
                    'local_catquizlab_attemptlog',
                    ['attemptid' => $id],
                    'id'
                ))];
            }
        }

        return $out;
    }

    /**
     * How often a sitting was put back.
     *
     * @param int $id The sitting.
     * @return int
     */
    protected function put_back(int $id): int {
        global $DB;

        return $DB->count_records('local_catquizlab_attemptlog', ['attemptid' => $id, 'outcome' => attempt_history::REQUEUED]);
    }

    /**
     * The status of one of the sittings.
     *
     * @param string $which Which one.
     * @return int
     */
    protected function state_of(string $which): int {
        global $DB;

        return (int) $DB->get_field('local_catquizlab_attempt', 'status', ['id' => $this->is[$which]], MUST_EXIST);
    }
}
