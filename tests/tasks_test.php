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
use local_catquizlab\local\registry;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/sittings_experiment.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\task\maintain_snapshots::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\task\dispatch_worker::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\task\backfill_engine_measures::class)]
/**
 * The plugin's tasks as Moodle's cron runs them: each has a name, and none does anything it has no order for.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\task\maintain_snapshots
 * @covers     \local_catquizlab\task\dispatch_worker
 * @covers     \local_catquizlab\task\backfill_engine_measures
 */
final class tasks_test extends \advanced_testcase {
    use \local_catquizlab\tests\sittings_experiment;

    /** @var int Twins per run. */
    protected const TWINS = 12;

    /**
     * Run a task as cron does and give what it said.
     *
     * @param \core\task\task_base $task The task.
     * @return string
     */
    private function said(\core\task\task_base $task): string {
        ob_start();
        try {
            $task->execute();
        } finally {
            $said = (string) ob_get_clean();
        }

        return $said;
    }

    /**
     * Every task's class.
     *
     * @return array<string, array{0: string}>
     */
    public static function tasks(): array {
        $out = [];
        foreach (glob(dirname(__DIR__) . '/classes/task/*.php') ?: [] as $file) {
            $out[basename($file, '.php')] = ['\\local_catquizlab\\task\\' . basename($file, '.php')];
        }

        return $out;
    }

    /**
     * An adhoc task whose order names nothing, or something that is gone, ends without a change and without a new task.
     *
     * @dataProvider tasks
     * @param string $class The task.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tasks')]
    public function test_nothing_without_an_order(string $class): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $task = new $class();
        $this->assertNotSame('', $task->get_name());
        $this->assertStringNotContainsString('[[', $task->get_name());
        if (!$task instanceof \core\task\adhoc_task) {
            $this->assertTrue($DB->record_exists('task_scheduled', ['classname' => $class]));
            return;
        }
        if ($class === '\\local_catquizlab\\task\\runtime_upgrade') {
            // Its order is the released runtime itself, looked at by runtime_installer_test.
            return;
        }
        set_config('enabled', 0, 'local_catquizlab');
        $tables = ['local_catquizlab_experiment', 'local_catquizlab_run', 'local_catquizlab_attempt', 'local_catquizlab_globalop',
            'local_catquizlab_snapshot', 'user', 'task_adhoc'];
        $count = static fn(): array => array_map(static fn(string $t): int => $DB->count_records($t), $tables);
        $before = $count();
        foreach ([[], ['experimentid' => 999999, 'runid' => 999999, 'opid' => 0]] as $order) {
            $task->set_custom_data($order);
            $this->said($task);
        }
        $this->assertSame($before, $count());
    }

    /**
     * A pool is asked for only when all of it is on, and why there is none is said in the task's log.
     */
    public function test_dispatching_workers(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $task = new task\dispatch_worker();
        $task->set_custom_data(['correlationid' => 'c1']);
        set_config('enabled', 1, 'local_catquizlab');
        set_config('worker_exec_enabled', 0, 'local_catquizlab');
        $this->assertStringContainsString('not launched', $this->said($task));
        set_config('globalcontrol', json_encode(['mode' => 'paused']), 'local_catquizlab');
        \cache_helper::purge_all();
        $said = $this->said($task);
        if (local\global_control::idle()) {
            $this->assertSame('', $said);
        }
        $this->assertSame(0, $DB->count_records('local_catquizlab_worker'));
    }

    /**
     * The figures of finished runs are prepared at night, the newest first, and not while sittings are played.
     */
    public function test_snapshots_are_kept_in_order(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $built = $this->experiment(6, '2pl', [], ['classic'], [1, 2, 6], 6, ['ideal']);
        $DB->set_field('local_catquizlab_run', 'status', registry::STATUS_FINISHED, ['experimentid' => $built['experimentid']]);
        $task = new task\maintain_snapshots();
        /** @var \local_catquizlab_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('local_catquizlab');
        $worker = $generator->create_worker('w1');
        $this->assertStringContainsString('workers play', $this->said($task));
        $this->assertSame(0, $DB->count_records('local_catquizlab_snapshot', ['name' => 'blocks']));
        $DB->delete_records('local_catquizlab_worker', ['id' => $worker->id]);
        $this->assertStringContainsString("Experiment {$built['experimentid']}: ", $this->said($task));
        $this->assertGreaterThan(0, $DB->count_records('local_catquizlab_snapshot', ['name' => 'blocks']));
        $this->assertStringNotContainsString('Experiment ', $this->said($task), 'Once is enough.');
    }

    /**
     * The engine's verdict is added to the traces share by share; what has one, or no engine attempt left, is left alone.
     */
    public function test_engine_measures_are_added_share_by_share(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->experiment(4, '2pl', [], ['classic'], [1, 2, 6], 6, ['ideal']);
        $DB->set_field_select('local_catquizlab_attempt', 'engineattemptid', 999999, 'status IN (?, ?)', [
            attempt_scheduler::STATUS_COLLECTED, attempt_scheduler::STATUS_VALIDATED]);
        $before = $DB->get_records_menu('local_catquizlab_attempt', null, 'id', 'id, tracejson');
        $task = new task\backfill_engine_measures();
        $task->set_custom_data(['after' => 0]);
        $this->assertStringContainsString('written for 0 sitting(s)', $this->said($task));
        $this->assertSame($before, $DB->get_records_menu('local_catquizlab_attempt', null, 'id', 'id, tracejson'));
        [$next] = array_values(\core\task\manager::get_adhoc_tasks(task\backfill_engine_measures::class));
        $this->assertSame((int) max(array_keys($before)), (int) $next->get_custom_data()->after);
        $this->said($next);
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks(task\backfill_engine_measures::class), 'The last share.');
    }
}
