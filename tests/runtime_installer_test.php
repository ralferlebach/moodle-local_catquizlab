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

global $CFG;
require_once(__DIR__ . '/fixtures/cross_process.php');

use local_catquizlab\local\global_control;
use local_catquizlab\local\runtime_generation;
use local_catquizlab\local\runtime_installer;
use local_catquizlab\local\worker_launcher;
use local_catquizlab\local\worker_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\runtime_installer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\local\runtime_generation::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_catquizlab\task\runtime_upgrade::class)]
/**
 * The worker runtime switch (#196): Node checked semantically, the lockfile installed exactly, Puppeteer's pin and its
 * command line from the package metadata, a self-test, an atomic activation and a release under the claim lock — and every
 * failure named, the operator's blockers apart from what is retried, nothing released before it is checked, nothing
 * downloaded when nothing changed. The commands are replaced by a recorder; the directories and the release are real.
 *
 * @package    local_catquizlab
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_catquizlab\local\runtime_installer
 * @covers     \local_catquizlab\local\runtime_generation
 * @covers     \local_catquizlab\task\runtime_upgrade
 */
final class runtime_installer_test extends \advanced_testcase {
    /** @var array<int, array{0: string, 1: string}> The commands run, step and command. */
    protected $ran = [];

    /** @var array<string, array{exitcode: int, output: string}> What a step answers, by step. */
    protected $answers = [];

    /** @var string The installed Puppeteer's version the fake npm ci writes. */
    protected $installs = runtime_generation::PUPPETEER;

    /**
     * A site whose released runtime is an older one, a real Node, and the recorder.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('no node on this host');
        }
        set_config('worker_node_path', $node, 'local_catquizlab');
        // From a clean state, also after a test that had to leave the suite's transaction (the cross-process lock).
        unset_config(runtime_installer::STATE, 'local_catquizlab');
        $DB->delete_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\runtime_upgrade']);
        runtime_generation::reset_memo();
        runtime_generation::release(str_repeat('0', 40));
        $this->answers = ['node' => ['exitcode' => 0, 'output' => 'v22.12.0']];
        $this->fakes = function (string $step, string $command): array {
            if (
                $step === 'npm' && ($this->answers['npm']['exitcode'] ?? 0) === 0
                    && preg_match("/^cd '([^']+)'/", $command, $m)
            ) {
                // What npm ci leaves: every package the lockfile resolves, at its version; the pinned package with its
                // declared command line; puppeteer-core's pinned browser build.
                $lock = json_decode((string) file_get_contents($m[1] . '/package-lock.json'), true);
                foreach ((array) ($lock['packages'] ?? []) as $path => $meta) {
                    if ($path === '' || !isset($meta['version'])) {
                        continue;
                    }
                    make_writable_directory($m[1] . '/' . $path);
                    file_put_contents($m[1] . '/' . $path . '/package.json', json_encode(['name' => basename($path),
                        'version' => $meta['version']]));
                }
                $package = $m[1] . '/node_modules/puppeteer';
                make_writable_directory($package . '/lib/puppeteer/node');
                file_put_contents($package . '/package.json', json_encode(['name' => 'puppeteer',
                    'version' => $this->installs, 'bin' => './lib/puppeteer/node/cli.js']));
                file_put_contents($package . '/lib/puppeteer/node/cli.js', '');
                make_writable_directory($m[1] . '/node_modules/puppeteer-core/lib/puppeteer');
                file_put_contents(
                    $m[1] . '/node_modules/puppeteer-core/lib/puppeteer/revisions.js',
                    "exports.PUPPETEER_REVISIONS = Object.freeze({\n    chrome: '159.0.8154.59',\n});\n"
                );
            }
            if ($step === 'browser' && ($this->answers['browser']['exitcode'] ?? 0) === 0) {
                // What the browser install leaves: the browser in the workers' cache, executable.
                make_writable_directory($this->browserdir() . '/chrome-linux64');
                file_put_contents($this->browserdir() . '/chrome-linux64/chrome', "#!/bin/sh\n");
                chmod($this->browserdir() . '/chrome-linux64/chrome', 0755);
            }

            if ($step === 'selftest' && !isset($this->answers['selftest'])) {
                // What a self-test with this runtime reports: Puppeteer resolved in it, the pinned build started.
                preg_match("/CATQUIZLAB_RUNTIME='([^']+)'/", $command, $r);
                return ['exitcode' => 0, 'output' => 'info puppeteer-resolved=' . ($r[1] ?? '') . "/puppeteer/package.json\n"
                    . 'info browser-executable=' . $this->browserdir() . "/chrome-linux64/chrome\n"
                    . "ok   browser starts (Chrome/159.0.8154.59)\nWorker self test passed"];
            }

            return $this->answers[$step] ?? ['exitcode' => 0, 'output' => 'ok'];
        };
        runtime_installer::$runner = function (string $step, string $command): array {
            $this->ran[] = [$step, $command];

            return ($this->fakes)($step, $command);
        };
    }

    /** @var \Closure The fake npm, browser and self-test of setUp(), for a test that replaces one of them. */
    protected $fakes;

    /**
     * Where the fake browser install puts the browser: the workers' cache (runtime_installer::intact()).
     *
     * @return string
     */
    protected function browserdir(): string {
        global $CFG;

        return $CFG->dataroot . '/local_catquizlab/worker-home/.cache/puppeteer/chrome/linux-159.0.8154.59';
    }

    /**
     * The hooks off.
     *
     * @return void
     */
    protected function tearDown(): void {
        \local_catquizlab_test_mark_tables_written();
        runtime_installer::$runner = null;
        runtime_installer::$source = null;
        runtime_generation::reset_memo();
        parent::tearDown();
    }

    /**
     * The steps run, in order.
     *
     * @return string[]
     */
    protected function steps(): array {
        return array_column($this->ran, 0);
    }

    /**
     * Node is compared by version, not by major: 22.11 cannot load Puppeteer 26.
     *
     * @return void
     */
    public function test_node_is_checked_semantically(): void {
        $this->assertFalse(runtime_generation::node_ok('v22.11.0'));
        $this->assertFalse(runtime_generation::node_ok('v20.18.1'));
        $this->assertFalse(runtime_generation::node_ok('garbage'));
        $this->assertTrue(runtime_generation::node_ok('v22.12.0'));
        $this->assertTrue(runtime_generation::node_ok('22.23.5'));
        $this->assertTrue(runtime_generation::node_ok('v24.0.0'));

        $this->answers['node'] = ['exitcode' => 0, 'output' => 'v22.11.0'];
        $result = runtime_installer::prepare(runtime_generation::required());
        $this->assertSame(runtime_installer::BLOCKED, $result['state']);
        $this->assertSame('node', $result['reason']);
        $this->assertFalse($result['retry'], 'an operating system prerequisite is the operator\'s, not retried');
        $this->assertSame(['node'], $this->steps(), 'nothing installed on a Node that cannot run it');
        $this->assertTrue(runtime_generation::switch_pending(), 'nothing released');
        $this->assertTrue(runtime_installer::status()['canretry']);
        $this->assertTrue(runtime_installer::status()['external']);
    }

    /**
     * The whole switch: npm ci exactly, the browser through the package's own command line, the self-test, then the
     * directory in place and the release.
     *
     * @return void
     */
    public function test_a_prepared_and_checked_runtime_is_released(): void {
        $required = runtime_generation::required();
        $result = runtime_installer::prepare($required);

        $this->assertSame(runtime_installer::RELEASED, $result['state'], $result['detail']);
        $this->assertSame(['node', 'npm', 'browser', 'selftest'], $this->steps());
        [, $npm] = $this->ran[1];
        $this->assertStringContainsString(' ci --no-audit --no-fund', $npm);
        $this->assertStringNotContainsString(' install', $npm);
        $this->assertStringContainsString('PATH=' . escapeshellarg(dirname((string) get_config(
            'local_catquizlab',
            'worker_node_path'
        )) . ':/usr/bin:/bin'), $npm, 'npm runs with the chosen Node');
        [, $browser] = $this->ran[2];
        $this->assertStringContainsString('/node_modules/puppeteer/lib/puppeteer/node/cli.js\' browsers install chrome', $browser);
        $this->assertSame($required, runtime_generation::released());
        $this->assertFalse(runtime_generation::switch_pending());
        $this->assertDirectoryExists(runtime_installer::dir_for($required) . '/node_modules/puppeteer');
        $this->assertSame(runtime_installer::dir_for($required), worker_launcher::runtime_dir());
        $this->assertSame([], glob(runtime_installer::base() . '/gen-*.tmp-*'), 'no half-prepared directory left');
        $state = runtime_installer::state();
        $this->assertSame('Chrome/159.0.8154.59', $state['versions']['browser']);
        $this->assertSame('v22.12.0', $state['versions']['node']);
        $this->assertSame(runtime_generation::PUPPETEER, $state['versions']['puppeteer']);

        // Unchanged: nothing installed, nothing downloaded.
        $this->ran = [];
        $this->assertSame('unchanged', runtime_installer::prepare($required)['reason']);
        $this->assertSame([], $this->ran);
        $this->assertFalse(runtime_installer::request('again'));
    }

    /**
     * A network failure is a blocker for the operator; another failure is retried a bounded number of times; nothing is
     * released and nothing half-prepared stays.
     *
     * @return void
     */
    public function test_failures_are_named_retried_within_a_bound_and_release_nothing(): void {
        $required = runtime_generation::required();
        $this->answers['npm'] = ['exitcode' => 1, 'output' => 'npm ERR! code ENOTFOUND registry.npmjs.org'];
        $blocked = runtime_installer::prepare($required);
        $this->assertSame(
            [runtime_installer::BLOCKED, 'network', false],
            [$blocked['state'], $blocked['reason'], $blocked['retry']]
        );

        $this->answers['npm'] = ['exitcode' => 1, 'output' => 'npm ERR! code EINTEGRITY'];
        for ($i = 1; $i <= runtime_installer::MAX_ATTEMPTS; $i++) {
            $failed = runtime_installer::prepare($required);
            $this->assertSame(runtime_installer::FAILED, $failed['state']);
            $this->assertSame('npm', $failed['reason']);
            // The blocked attempt counted as the first: attempts 2 … MAX_ATTEMPTS + 1, retried while below the bound.
            $this->assertSame($i + 1 < runtime_installer::MAX_ATTEMPTS, $failed['retry'], 'attempt ' . ($i + 1));
        }
        $this->assertTrue(runtime_installer::status()['canretry']);
        $this->assertFalse(runtime_installer::request('start'), 'given up: only the operator asks again');
        $this->assertTrue(runtime_generation::switch_pending());
        $this->assertSame([], glob(runtime_installer::base() . '/gen-*'));

        // The self-test is what releases: a runtime whose browser does not start is not released.
        unset($this->answers['npm']);
        $this->answers['selftest'] = ['exitcode' => 1, 'output' => 'FAIL browser starts (Failed to launch)'];
        $this->assertSame('selftest', runtime_installer::prepare($required)['reason']);
        $this->assertTrue(runtime_generation::switch_pending());
    }

    /**
     * What npm installed must be the pin; a lockfile must be there; the manifest must pin exactly.
     *
     * @return void
     */
    public function test_the_pin_and_the_lockfile_are_required(): void {
        global $CFG;

        $required = runtime_generation::required();
        $this->installs = '24.9.0';
        $this->assertSame('version', runtime_installer::prepare($required)['reason']);
        $this->assertTrue(runtime_generation::switch_pending());

        $source = make_request_directory();
        copy($CFG->dirroot . '/local/catquizlab/worker/package.json', $source . '/package.json');
        runtime_installer::$source = $source;
        $this->ran = [];
        $this->assertSame('lockfile', runtime_installer::prepare($required)['reason']);
        $this->assertSame(['node'], $this->steps(), 'no npm without a lockfile, and no npm install instead');

        file_put_contents($source . '/package-lock.json', '{}');
        file_put_contents($source . '/package.json', json_encode(['dependencies' => ['puppeteer' => '^26.0.0']]));
        $this->assertSame('version', runtime_installer::prepare($required)['reason'], 'a range is not a pin');
    }

    /**
     * Puppeteer's command line comes from its package metadata and must stay inside the package.
     *
     * @return void
     */
    public function test_the_command_line_is_resolved_inside_the_package(): void {
        $dir = make_request_directory();
        $package = $dir . '/node_modules/puppeteer';
        make_writable_directory($package . '/lib');
        file_put_contents($package . '/lib/cli.js', '');
        file_put_contents($dir . '/outside.js', '');
        file_put_contents($package . '/package.json', json_encode(['bin' => ['puppeteer' => './lib/cli.js']]));
        $this->assertSame(realpath($package . '/lib/cli.js'), runtime_installer::cli($dir));
        file_put_contents($package . '/package.json', json_encode(['bin' => '../../outside.js']));
        $this->assertNull(runtime_installer::cli($dir));
        file_put_contents($package . '/package.json', json_encode(['bin' => './lib/missing.js']));
        $this->assertNull(runtime_installer::cli($dir));
        unlink($package . '/package.json');
        $this->assertNull(runtime_installer::cli($dir));
    }

    /**
     * Asked for once: a second request queues no second task; a task for an older release does nothing; two at once never
     * prepare together.
     *
     * @return void
     */
    public function test_the_request_is_idempotent_and_serialised(): void {
        global $DB;

        $this->assertTrue(runtime_installer::request('upgrade'));
        $this->assertTrue(runtime_installer::request('start'));
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\runtime_upgrade']));

        $this->assertSame('superseded', runtime_installer::prepare(str_repeat('a', 40))['state']);
        $this->assertSame([], $this->ran);

        // A second process preparing at the same time (another task run, the setup): this one does nothing and is retried.
        // Out of the suite's test transaction (PostgreSQL), so that both processes' locks meet in the database.
        if ($DB->is_transaction_started()) {
            $DB->force_transaction_rollback();
            // What the rollback took back: the site's older runtime and its Node.
            set_config('worker_node_path', trim((string) shell_exec('command -v node 2>/dev/null')), 'local_catquizlab');
            runtime_generation::release(str_repeat('0', 40));
            $this->assertTrue(runtime_installer::request('upgrade'));
        }
        $marker = make_request_directory() . '/locked';
        $other = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/runtime_lock_child.php', $marker, '3000'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $until = microtime(true) + 20;
        while (!file_exists($marker) && microtime(true) < $until) {
            usleep(20000);
        }
        // Not reading the other process's output before: that would wait for its end.
        $this->assertFileExists($marker, 'the other process took the lock');
        $busy = runtime_installer::prepare(runtime_generation::required());
        fclose($pipes[1]);
        $childerr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($other), (string) $childerr);
        $this->assertSame(['busy', true], [$busy['state'], $busy['retry']]);
        $this->assertSame([], $this->ran);

        // The task runs it; a failure to retry is Moodle's retry (an exception), an operator's blocker is not.
        $this->answers['node'] = ['exitcode' => 0, 'output' => 'v22.11.0'];
        $task = \core\task\manager::get_next_adhoc_task(time());
        $this->assertInstanceOf(\local_catquizlab\task\runtime_upgrade::class, $task);
        ob_start();
        $task->execute();
        ob_end_clean();
        \core\task\manager::adhoc_task_complete($task);
        $this->assertSame(runtime_installer::BLOCKED, runtime_installer::state()['state']);
        $this->assertFalse(runtime_installer::request('start'), 'blocked: not asked again until the operator does');
    }

    /**
     * While a switch is pending no worker is started, and the start asks for the runtime; the global control is not
     * touched by a release.
     *
     * @return void
     */
    public function test_no_worker_starts_before_the_release_and_the_release_lifts_no_hold(): void {
        global $DB;

        $config = worker_launcher::config_from_settings();
        $config['enabled'] = true;
        $launched = worker_launcher::launch_pool($config);
        $this->assertSame('runtime-switch-pending', $launched['reason']);
        $this->assertSame(0, $launched['launched']);
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\runtime_upgrade']));

        $this->setAdminUser();
        global_control::pause(2, 'maintenance');
        $this->assertSame(runtime_installer::RELEASED, runtime_installer::prepare(runtime_generation::required())['state']);
        $this->assertSame(global_control::PAUSED, global_control::mode(), 'the release lifts no pause');
    }

    /**
     * The old runtime goes once nobody uses it; one a registered worker still uses stays.
     *
     * @return void
     */
    public function test_an_old_runtime_is_removed_only_when_unused(): void {
        global $DB;

        $old = str_repeat('1', 40);
        $other = str_repeat('2', 40);
        make_writable_directory(runtime_installer::dir_for($old) . '/node_modules');
        make_writable_directory(runtime_installer::dir_for($other) . '/node_modules');
        $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => 'w-old', 'slot' => 1, 'pid' => 1,
            'heartbeat' => time(), 'jobsdone' => 0, 'runtimefp' => $old, 'timecreated' => time(), 'timemodified' => time()]);

        $this->assertSame(runtime_installer::RELEASED, runtime_installer::prepare(runtime_generation::required())['state']);
        $this->assertDirectoryExists(runtime_installer::dir_for($old), 'in use: kept');
        $this->assertDirectoryDoesNotExist(runtime_installer::dir_for($other), 'unused: removed');

        $DB->delete_records('local_catquizlab_worker');
        runtime_installer::remove_unused(runtime_generation::required());
        $this->assertDirectoryDoesNotExist(runtime_installer::dir_for($old));
        $this->assertDirectoryExists(runtime_installer::dir_for(runtime_generation::required()));
    }

    /**
     * Re-audit rev2 16.12.2026, #196 AK02: the self-test's Puppeteer, browser executable and browser version are compared
     * with what this runtime pins, fail closed. The evidence 196/02-prepare-twice.txt released a runtime whose self-test
     * started Chrome 158 while 159 was pinned. Negative fixtures: another build, Puppeteer from a node_modules beside the
     * script, another executable, nothing reported — each refused as "version", nothing released, nothing left.
     *
     * @return void
     */
    public function test_the_self_test_must_run_what_is_pinned(): void {
        global $CFG;

        $required = runtime_generation::required();
        $before = runtime_generation::released();
        $exe = $this->browserdir() . '/chrome-linux64/chrome';
        $adjacent = $CFG->dirroot . '/local/catquizlab/worker/node_modules/puppeteer/package.json';
        $other = make_request_directory() . '/chrome';
        file_put_contents($other, "#!/bin/sh\n");
        chmod($other, 0755);
        $cases = [
            'another build' => ['resolved' => null, 'exe' => $exe, 'version' => 'Chrome/158.0.7258.154',
                'expect' => '158.0.7258.154 started, 159.0.8154.59 pinned'],
            'beside the script' => ['resolved' => $adjacent, 'exe' => $exe, 'version' => 'Chrome/159.0.8154.59',
                'expect' => 'resolved outside the runtime'],
            'another executable' => ['resolved' => null, 'exe' => $other, 'version' => 'Chrome/159.0.8154.59',
                'expect' => 'browser: started ' . $other],
            'nothing reported' => ['resolved' => false, 'exe' => $exe, 'version' => 'Chrome/159.0.8154.59',
                'expect' => 'resolution not reported'],
        ];
        foreach ($cases as $label => $case) {
            $this->ran = [];
            runtime_installer::$runner = function (string $step, string $command) use ($case): array {
                $this->ran[] = [$step, $command];
                if ($step !== 'selftest') {
                    // The npm and browser fakes of setUp(), through a fresh instance of the recorder.
                    return ($this->fakes)($step, $command);
                }
                preg_match("/CATQUIZLAB_RUNTIME='([^']+)'/", $command, $r);
                $resolved = $case['resolved'] ?? (($r[1] ?? '') . '/puppeteer/package.json');
                return ['exitcode' => 0, 'output' => ($case['resolved'] === false ? '' : 'info puppeteer-resolved='
                    . $resolved . "\n") . 'info browser-executable=' . $case['exe'] . "\nok   browser starts ("
                    . $case['version'] . ")\nWorker self test passed"];
            };
            if ($case['resolved'] === $adjacent && !is_readable($adjacent)) {
                // A checkout without worker/node_modules: a node_modules of its own beside a script stands in.
                $fake = make_request_directory() . '/worker/node_modules/puppeteer';
                make_writable_directory($fake);
                file_put_contents($fake . '/package.json', '{}');
                $runner = runtime_installer::$runner;
                $case['resolved'] = $fake . '/package.json';
                runtime_installer::$runner = function (string $step, string $command) use ($case, $runner): array {
                    $answer = $runner($step, $command);
                    if ($step === 'selftest') {
                        $answer['output'] = preg_replace('/^info puppeteer-resolved=.*$/m', 'info puppeteer-resolved='
                            . $case['resolved'], $answer['output']);
                    }
                    return $answer;
                };
            }
            $result = runtime_installer::prepare($required);
            $this->assertSame(runtime_installer::FAILED, $result['state'], $label);
            $this->assertSame('version', $result['reason'], $label);
            $this->assertStringContainsString($case['expect'], $result['detail'], $label);
            $this->assertSame($before, runtime_generation::released(), $label . ': nothing released');
            $this->assertDirectoryDoesNotExist(runtime_installer::dir_for($required), $label);
            $this->assertSame([], glob(runtime_installer::base() . '/gen-*.tmp-*'), $label . ': nothing left');
            unset_config(runtime_installer::STATE, 'local_catquizlab');
        }
    }

    /**
     * Re-audit rev2 16.12.2026, #196: a damaged released runtime is revoked only under the claim lock. With the lock
     * busy nothing is revoked now, and the start is refused all the same (the defect answered); the next look revokes.
     *
     * @return void
     */
    public function test_a_revocation_waits_for_the_claim_lock_and_the_start_fails_closed(): void {
        global $CFG;

        $required = runtime_generation::required();
        $this->assertSame(runtime_installer::RELEASED, runtime_installer::prepare($required)['state']);
        remove_dir(runtime_installer::dir_for($required) . '/node_modules/puppeteer');
        // File locks keep two holders apart within one process, as two processes are (advisory locks are re-entrant
        // per connection); the verification waits its bounded 10 s, then answers without revoking.
        $CFG->lock_factory = '\\core\\lock\\file_lock_factory';
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', 0);
        $this->assertNotFalse($lock);
        try {
            $this->assertSame('puppeteer', runtime_installer::verify_released('start'));
            $this->assertSame($required, runtime_generation::released(), 'not revoked without the lock');
        } finally {
            $lock->release();
        }
        $this->assertSame('puppeteer', runtime_installer::verify_released('start'));
        $this->assertSame('revoked:' . $required, (string) get_config('local_catquizlab', runtime_generation::RELEASED));
        $this->assertTrue(runtime_generation::switch_pending());
    }

    /**
     * Re-audit rev2 16.12.2026, #184/#196: the stable slot identity of a generation the heartbeat reaper presumed lost is
     * not given to a new process while its end is not seen — no new row over it, no foreign lease touched, and its
     * runtime stays among those in use; once its pid is found gone on its host the identity starts again.
     *
     * @return void
     */
    public function test_a_lost_generation_keeps_its_identity_and_its_runtime(): void {
        global $DB;

        $required = runtime_generation::required();
        $this->assertSame(runtime_installer::RELEASED, runtime_installer::prepare($required)['state']);
        $old = str_repeat('7', 40);
        make_writable_directory(runtime_installer::dir_for($old) . '/node_modules');
        $this->assertNotNull(worker_registry::acquire_slot(1, 'catquizlab-exec-1'));
        $generation = worker_registry::generation_of('catquizlab-exec-1');
        $DB->set_field('local_catquizlab_worker', 'runtimefp', $old, ['workerid' => 'catquizlab-exec-1']);
        $this->assertNotNull(worker_registry::acquire_slot(2, 'catquizlab-exec-2'));
        $other = worker_registry::generation_of('catquizlab-exec-2');
        // Its heartbeat runs out: lost, its pid (this process) alive.
        $DB->set_field('local_catquizlab_worker', 'pid', getmypid(), ['workerid' => 'catquizlab-exec-1']);
        $DB->set_field(
            'local_catquizlab_worker',
            'heartbeat',
            time() - worker_registry::HEARTBEAT_TIMEOUT - 5,
            ['workerid' => 'catquizlab-exec-1']
        );
        worker_registry::reap();
        $this->assertSame(worker_registry::STATE_LOST, $DB->get_field(
            'local_catquizlab_worker',
            'workerstate',
            ['workerid' => 'catquizlab-exec-1']
        ));

        // A start into its slot under its stable identity, and an adoption of it: refused, nothing overwritten.
        $this->assertNull(worker_registry::acquire_slot(1, 'catquizlab-exec-1'));
        $this->assertFalse(worker_registry::adopt('catquizlab-exec-1'));
        $this->assertSame($generation, worker_registry::generation_of('catquizlab-exec-1'));
        $this->assertSame($other, worker_registry::generation_of('catquizlab-exec-2'), 'another worker untouched');
        $this->assertSame($old, $DB->get_field('local_catquizlab_worker', 'runtimefp', ['workerid' => 'catquizlab-exec-1']));
        $this->assertNotContains(basename(runtime_installer::dir_for($old)), runtime_installer::remove_unused($required));
        $this->assertDirectoryExists(runtime_installer::dir_for($old), 'its runtime is not removed under it');

        // Its pid found gone: the end is seen; the identity starts again, and the old runtime may go.
        $process = proc_open(['true'], [], $pipes);
        $dead = (int) proc_get_status($process)['pid'];
        proc_close($process);
        $DB->set_field('local_catquizlab_worker', 'pid', $dead, ['workerid' => 'catquizlab-exec-1']);
        worker_registry::reap_dead_processes();
        $this->assertNotNull(worker_registry::acquire_slot(1, 'catquizlab-exec-1'));
        $this->assertNotSame($generation, worker_registry::generation_of('catquizlab-exec-1'));
        $this->assertContains(basename(runtime_installer::dir_for($old)), runtime_installer::remove_unused($required));
    }

    /**
     * A released fingerprint is no proof (re-audit 11.12.2026, #196): a runtime damaged on disk — its pinned package gone,
     * its browser gone, its directory gone — is not "unchanged"; the next preparation installs it again, and nothing is
     * released while it is not intact.
     *
     * @return void
     */
    public function test_a_damaged_runtime_is_not_unchanged(): void {
        $required = runtime_generation::required();
        $this->assertSame(runtime_installer::RELEASED, runtime_installer::prepare($required)['state']);
        $this->assertSame('', runtime_installer::intact($required));
        $dir = runtime_installer::dir_for($required);

        foreach (
            [
            'puppeteer' => static function () use ($dir): void {
                unlink($dir . '/node_modules/puppeteer/package.json');
            },
            'browser' => function (): void {
                remove_dir($this->browserdir());
            },
            'missing' => static function () use ($dir): void {
                remove_dir($dir);
            },
            ] as $what => $damage
        ) {
            $damage();
            $this->assertStringStartsWith($what, runtime_installer::intact($required), $what);
            $this->ran = [];
            $again = runtime_installer::prepare($required);
            $this->assertSame(runtime_installer::RELEASED, $again['state'], $what);
            $this->assertNotSame('unchanged', $again['reason'], $what);
            $this->assertContains('npm', $this->steps(), $what . ': installed again');
            $this->assertSame('', runtime_installer::intact($required), $what . ': intact again');
        }
    }

    /**
     * What intact() checks is the installation itself (re-audit 16.12.2026, #196 AK02): a lockfile changed in the
     * release, a package at another version, a file changed in the tree, an empty browser directory, another browser
     * build, a browser that is not executable — each a defect, none "unchanged"; repaired, intact again.
     *
     * @return void
     */
    public function test_intact_checks_the_lockfile_the_packages_the_tree_and_the_pinned_browser(): void {
        global $CFG;

        $source = make_request_directory();
        foreach (['package.json', 'package-lock.json'] as $file) {
            copy($CFG->dirroot . '/local/catquizlab/worker/' . $file, $source . '/' . $file);
        }
        runtime_installer::$source = $source;
        $required = runtime_generation::required();
        $this->assertSame(runtime_installer::RELEASED, runtime_installer::prepare($required)['state']);
        $this->assertSame('', runtime_installer::intact($required));
        $dir = runtime_installer::dir_for($required);
        $this->assertFileExists($dir . '/' . runtime_installer::TREE);
        $exe = $this->browserdir() . '/chrome-linux64/chrome';
        $other = dirname($this->browserdir()) . '/linux-150.0.1.1';

        $cases = [
            'lockfile-changed' => [
                static function () use ($source): void {
                    file_put_contents($source . '/package-lock.json', "\n", FILE_APPEND);
                },
                static function () use ($source, $CFG): void {
                    copy($CFG->dirroot . '/local/catquizlab/worker/package-lock.json', $source . '/package-lock.json');
                },
            ],
            'package:node_modules/ws' => [
                static function () use ($dir): void {
                    file_put_contents($dir . '/node_modules/ws/package.json', json_encode(['name' => 'ws',
                        'version' => '0.0.1']));
                },
                null,
            ],
            'tree' => [
                static function () use ($dir): void {
                    file_put_contents($dir . '/node_modules/puppeteer/lib/puppeteer/node/cli.js', '/* changed */');
                },
                null,
            ],
            'browser:159.0.8154.59' => [
                function () use ($exe, $other): void {
                    // An empty cache directory of the right name, and another build beside it.
                    unlink($exe);
                    make_writable_directory($other . '/chrome-linux64');
                    file_put_contents($other . '/chrome-linux64/chrome', '');
                    chmod($other . '/chrome-linux64/chrome', 0755);
                },
                null,
            ],
            'browser:' => [
                static function () use ($exe): void {
                    file_put_contents($exe, '');
                    chmod($exe, 0644);
                },
                null,
            ],
        ];
        foreach ($cases as $what => [$damage, $undo]) {
            if ($what === 'package:node_modules/ws') {
                $lock = json_decode((string) file_get_contents($dir . '/package-lock.json'), true);
                $this->assertArrayHasKey('node_modules/ws', $lock['packages'], 'the lockfile resolves ws');
            }
            $damage();
            $this->assertStringStartsWith($what, runtime_installer::intact($required), $what);
            $this->ran = [];
            if ($undo !== null) {
                $undo();
                $this->assertSame('', runtime_installer::intact($required), $what . ': undone');
                continue;
            }
            $again = runtime_installer::prepare($required);
            $this->assertSame(runtime_installer::RELEASED, $again['state'], $what);
            $this->assertNotSame('unchanged', $again['reason'], $what);
            $this->assertContains('npm', $this->steps(), $what . ': installed again');
            $this->assertSame('', runtime_installer::intact($required), $what . ': intact again');
        }
        // Unchanged: nothing installed, nothing downloaded.
        $this->ran = [];
        $this->assertSame('unchanged', runtime_installer::prepare($required)['reason']);
        $this->assertSame([], $this->steps());
    }

    /**
     * A released runtime found damaged is released no more (re-audit 16.12.2026, #196 AK02): verify_released() revokes
     * it — nothing matches it, a switch is pending, no worker starts, the preparation is asked for once — until it is
     * prepared again. An intact one is left alone.
     *
     * @return void
     */
    public function test_a_damaged_released_runtime_is_revoked_until_prepared_again(): void {
        global $DB;

        $required = runtime_generation::required();
        $this->assertSame(runtime_installer::RELEASED, runtime_installer::prepare($required)['state']);
        $this->assertSame('', runtime_installer::verify_released('test'));
        $this->assertTrue(runtime_generation::matches($required));

        unlink($this->browserdir() . '/chrome-linux64/chrome');
        $DB->delete_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\runtime_upgrade']);
        $this->assertStringStartsWith('browser:', runtime_installer::verify_released('test'));
        $this->assertFalse(runtime_generation::matches($required), 'no work on a damaged runtime');
        $this->assertTrue(runtime_generation::switch_pending());
        $status = runtime_installer::status();
        $this->assertSame('defect', $status['reason']);
        $this->assertSame(1, $DB->count_records('task_adhoc', ['classname' => '\\local_catquizlab\\task\\runtime_upgrade']));
        $launch = worker_launcher::launch_pool(['concurrency' => 1, 'enabled' => 1]);
        $this->assertSame(0, $launch['launched']);
        $this->assertSame('runtime-switch-pending', $launch['reason']);

        $this->assertSame(runtime_installer::RELEASED, runtime_installer::prepare($required)['state']);
        $this->assertTrue(runtime_generation::matches($required));
        $this->assertSame('', runtime_installer::verify_released('test'));
    }

    /**
     * A runtime whose worker the heartbeat reaper marked crashed is still in use (re-audit 16.12.2026, #196 AK03, #194
     * AK01): the process may still run; only an end the registry saw frees the directory.
     *
     * @return void
     */
    public function test_a_lost_worker_still_holds_its_runtime(): void {
        global $DB;

        $required = runtime_generation::required();
        $dir = runtime_installer::dir_for($required);
        make_writable_directory($dir . '/node_modules');
        file_put_contents($dir . '/marker', 'in use');
        $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => 'w-lost', 'slot' => 1, 'pid' => 1,
            'status' => worker_registry::STATUS_CRASHED, 'workerstate' => worker_registry::STATE_LOST,
            'heartbeat' => time() - 900, 'jobsdone' => 0, 'runtimefp' => $required,
            'timecreated' => time(), 'timemodified' => time()]);

        $busy = runtime_installer::prepare($required);
        $this->assertSame('busy', $busy['reason']);
        $this->assertFileExists($dir . '/marker');

        $DB->set_field('local_catquizlab_worker', 'workerstate', 'stopped:process-gone', ['workerid' => 'w-lost']);
        $this->assertSame(runtime_installer::RELEASED, runtime_installer::prepare($required)['state']);
        $this->assertFileDoesNotExist($dir . '/marker');
    }

    /**
     * The worker's claim does not admit the old runtime while a switch is pending (#196): matches() is false for every
     * fingerprint until the required one is released.
     *
     * @return void
     */
    public function test_no_runtime_matches_while_a_switch_is_pending(): void {
        $old = runtime_generation::released();
        $this->assertTrue(runtime_generation::switch_pending());
        $this->assertFalse(runtime_generation::matches($old), 'the old runtime is not admitted during the switch');
        $this->assertFalse(runtime_generation::matches(runtime_generation::required()));
        runtime_generation::$strict = true;
        try {
            $this->assertFalse(runtime_generation::matches(''), 'unbound is no runtime');
        } finally {
            runtime_generation::$strict = false;
        }

        $this->assertSame(runtime_installer::RELEASED, runtime_installer::prepare(runtime_generation::required())['state']);
        $this->assertTrue(runtime_generation::matches(runtime_generation::required()));
        $this->assertFalse(runtime_generation::matches($old));
    }

    /**
     * A runtime directory a live worker uses is not replaced under it (#196): the preparation waits (retried), nothing
     * is released, the directory stays as it was; once the worker has ended, the replacement goes through.
     *
     * @return void
     */
    public function test_a_runtime_in_use_is_not_replaced_under_a_live_worker(): void {
        global $DB;

        $required = runtime_generation::required();
        $dir = runtime_installer::dir_for($required);
        make_writable_directory($dir . '/node_modules');
        file_put_contents($dir . '/marker', 'in use');
        $DB->insert_record('local_catquizlab_worker', (object) ['workerid' => 'w-live', 'slot' => 1, 'pid' => 1,
            'status' => worker_registry::STATUS_RUNNING, 'heartbeat' => time(), 'jobsdone' => 0, 'runtimefp' => $required,
            'timecreated' => time(), 'timemodified' => time()]);

        $busy = runtime_installer::prepare($required);
        $this->assertSame(runtime_installer::FAILED, $busy['state']);
        $this->assertSame('busy', $busy['reason']);
        $this->assertTrue($busy['retry']);
        $this->assertFileExists($dir . '/marker', 'not removed under the live worker');
        $this->assertTrue(runtime_generation::switch_pending(), 'nothing released');
        $this->assertSame([], glob(runtime_installer::base() . '/gen-*.tmp-*'), 'no half-prepared directory left');

        $DB->set_field('local_catquizlab_worker', 'status', worker_registry::STATUS_STOPPED, ['workerid' => 'w-live']);
        $this->assertSame(runtime_installer::RELEASED, runtime_installer::prepare($required)['state']);
        $this->assertFileDoesNotExist($dir . '/marker');
        $this->assertFalse(runtime_generation::switch_pending());
    }
}
