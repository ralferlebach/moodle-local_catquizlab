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

namespace local_catquizlab\local;

/**
 * The worker runtime of a release, prepared once and switched to safely (#196).
 *
 * What a release requires is a fingerprint (runtime_generation::required()): the worker code, the manifest and the
 * lockfile, the Node minimum and the worker contract. When it differs from the released one — after an install or an
 * upgrade, or a deployment without a version bump that a start or the setup notices — one durable, idempotent task
 * (runtime_upgrade) prepares the new runtime beside the old one: Node checked semantically, the lockfile installed exactly
 * (npm ci, never install or update) with the chosen Node's npm, Puppeteer's version checked against the pin, the browser
 * installed through Puppeteer's own command line (from its package metadata), the worker's self-test run with a real
 * browser start and end. Only then is it activated: the prepared directory renamed into place (atomic), the release
 * written under the claim lock — from that commit on a process of the old generation gets no new work, the sittings it
 * plays end as they would — and the old runtime removed once no registered worker uses it.
 *
 * Nothing of this runs in the upgrade's HTTP request or its database transaction: the upgrade only queues the task.
 * A failure keeps the data, the line and the last released runtime — and, as the released runtime is not what this
 * release requires, no worker of it is started either (worker_launcher refuses while a switch is pending). An operating
 * system prerequisite (Node, rights, disk, network) is a blocker for the operator, retried only when they ask; anything
 * else is retried a bounded number of times. Nothing here runs as another user, touches the operating system, or ends
 * a process.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class runtime_installer {
    /** @var string Configuration key of the state (JSON). */
    public const STATE = 'runtimeupgrade';

    /** @var int Attempts of the task before it gives up and waits for the operator. */
    public const MAX_ATTEMPTS = 5;

    /** @var string Queued, not yet begun. */
    public const QUEUED = 'queued';
    /** @var string Being prepared. */
    public const PREPARING = 'preparing';
    /** @var string Prepared and released. */
    public const RELEASED = 'released';
    /** @var string Failed; retried by the task until MAX_ATTEMPTS. */
    public const FAILED = 'failed';
    /** @var string Blocked by something only the operator can change; retried when they ask. */
    public const BLOCKED = 'blocked';

    /** @var string[] Reasons that are the operator's (an external blocker), not a defect to retry. */
    public const EXTERNAL = ['node', 'rights', 'disk', 'network'];

    /** @var \Closure|null Test hook: runs a step's command instead of the shell; fn(string $step, string $command): array. */
    public static ?\Closure $runner = null;

    /** @var string|null Test hook: the worker's source directory (the release's manifest and lockfile). */
    public static ?string $source = null;

    /**
     * The base directory under which each generation has its own.
     *
     * @return string
     */
    public static function base(): string {
        global $CFG;

        return $CFG->dataroot . '/local_catquizlab/worker-runtime';
    }

    /**
     * The directory of one generation.
     *
     * @param string $fingerprint The generation's fingerprint.
     * @return string
     */
    public static function dir_for(string $fingerprint): string {
        $hex = preg_replace('/[^0-9a-f]/', '', $fingerprint) ?? '';

        return self::base() . '/gen-' . substr($hex, 0, 12);
    }

    /**
     * The state, as last written.
     *
     * @return array{fingerprint: string, state: string, reason: string, detail: string, attempts: int, time: int,
     *     versions: array<string, string>}
     */
    public static function state(): array {
        global $DB;

        // Read from the table, not the request's static config cache: the task and the page are different processes.
        $raw = $DB->get_field('config_plugins', 'value', ['plugin' => 'local_catquizlab', 'name' => self::STATE]);
        $state = json_decode((string) $raw, true);

        return (is_array($state) ? $state : []) + ['fingerprint' => '', 'state' => '', 'reason' => '', 'detail' => '',
            'attempts' => 0, 'time' => 0, 'versions' => []];
    }

    /**
     * Write the state.
     *
     * @param mixed[] $state The state.
     * @return void
     */
    protected static function write(array $state): void {
        $state['time'] = time();
        // The detail is the tail of a tool's output: bounded, and without the proxy's credentials.
        $detail = preg_replace('#//[^/@\s]+@#', '//***@', (string) ($state['detail'] ?? '')) ?? '';
        $state['detail'] = \core_text::substr($detail, 0, 2000);
        set_config(self::STATE, json_encode($state), 'local_catquizlab');
    }

    /**
     * Ask for the runtime this release requires, once: nothing when it is released, when it is being prepared, or when it
     * is blocked or gave up (then only the operator asks again: the setup's "Set up worker runtime", which prepares at
     * once). Called by the install and the upgrade (no npm, no network there), and by a start or the setup that finds a
     * switch pending.
     *
     * @param string $why Who asks (for the trace).
     * @return bool Whether a task was queued.
     */
    public static function request(string $why): bool {
        $required = runtime_generation::required();
        if (!runtime_generation::switch_pending()) {
            return false;
        }
        $state = self::state();
        if (
            $state['fingerprint'] === $required
                && (in_array($state['state'], [self::BLOCKED, self::RELEASED], true)
                    || ($state['state'] === self::FAILED && $state['attempts'] >= self::MAX_ATTEMPTS))
        ) {
            return false;
        }
        if ($state['fingerprint'] !== $required || $state['state'] === '') {
            self::write(['fingerprint' => $required, 'state' => self::QUEUED, 'reason' => $why, 'detail' => '', 'attempts' => 0,
                'versions' => []]);
        }
        self::queue($required);
        debug_trace::record('runtime', 'runtime_requested', ['why' => $why, 'fingerprint' => $required]);

        return true;
    }

    /**
     * The task, once per fingerprint: the same custom data finds the queued one (Moodle's reschedule_or_queue).
     *
     * @param string $fingerprint The generation.
     * @return void
     */
    protected static function queue(string $fingerprint): void {
        $task = new \local_catquizlab\task\runtime_upgrade();
        $task->set_custom_data(['fingerprint' => $fingerprint]);
        \core\task\manager::reschedule_or_queue_adhoc_task($task);
    }

    /**
     * Prepare, check and release the runtime this release requires.
     *
     * @param string $fingerprint The generation asked for (a task queued for an older one does nothing).
     * @return array{state: string, reason: string, detail: string, retry: bool} retry: the task should fail (and be
     *     retried by Moodle, with its backoff).
     */
    public static function prepare(string $fingerprint): array {
        $required = runtime_generation::required();
        if ($fingerprint !== $required) {
            return ['state' => 'superseded', 'reason' => '', 'detail' => '', 'retry' => false];
        }
        // Unchanged only if the released runtime is the required one and is intact on disk (re-audit 11.12.2026,
        // #196): a released fingerprint is no proof that its directory, its pinned package or its browser are there.
        if (!runtime_generation::switch_pending() && self::intact($fingerprint) === '') {
            // Unchanged: nothing to install, nothing downloaded.
            return ['state' => self::RELEASED, 'reason' => 'unchanged', 'detail' => '', 'retry' => false];
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_runtime')->get_lock('upgrade', 0);
        if (!$lock) {
            // Another process (the task, the setup) is at it: retried, never run twice at once.
            return ['state' => 'busy', 'reason' => 'busy', 'detail' => '', 'retry' => true];
        }
        try {
            // Asked again under the lock: another process may have finished the same preparation meanwhile.
            runtime_generation::reset_memo();
            if (runtime_generation::required() !== $fingerprint) {
                return ['state' => 'superseded', 'reason' => '', 'detail' => '', 'retry' => false];
            }
            if (!runtime_generation::switch_pending() && self::intact($fingerprint) === '') {
                return ['state' => self::RELEASED, 'reason' => 'unchanged', 'detail' => '', 'retry' => false];
            }
            $state = self::state();
            $attempts = ($state['fingerprint'] === $fingerprint ? (int) $state['attempts'] : 0) + 1;
            self::write(['fingerprint' => $fingerprint, 'state' => self::PREPARING, 'reason' => '', 'detail' => '',
                'attempts' => $attempts, 'versions' => []]);
            $result = self::steps($fingerprint);
            $final = $result['ok'] ? self::RELEASED
                : (in_array($result['reason'], self::EXTERNAL, true) ? self::BLOCKED : self::FAILED);
            self::write(['fingerprint' => $fingerprint, 'state' => $final, 'reason' => $result['reason'],
                'detail' => $result['detail'], 'attempts' => $attempts, 'versions' => $result['versions']]);
            debug_trace::record('runtime', 'runtime_' . $final, ['fingerprint' => $fingerprint, 'reason' => $result['reason'],
                'attempts' => $attempts, 'versions' => $result['versions']]);

            return ['state' => $final, 'reason' => $result['reason'], 'detail' => $result['detail'],
                'retry' => $final === self::FAILED && $attempts < self::MAX_ATTEMPTS];
        } finally {
            $lock->release();
        }
    }

    /**
     * The steps: each one's failure named, nothing after it done.
     *
     * @param string $fingerprint The generation.
     * @return array{ok: bool, reason: string, detail: string, versions: array<string, string>}
     */
    protected static function steps(string $fingerprint): array {
        global $CFG;

        $versions = ['puppeteer' => runtime_generation::PUPPETEER];
        $fail = static function (string $reason, string $detail = '') use (&$versions): array {
            return ['ok' => false, 'reason' => $reason, 'detail' => $detail, 'versions' => $versions];
        };

        // Node, semantically: 22.11 has the major of 22.12 and cannot load Puppeteer 26.
        $node = trim((string) get_config('local_catquizlab', 'worker_node_path'));
        if ($node === '' || !is_executable($node)) {
            $found = worker_runtime::find_node();
            if ($found === null) {
                return $fail('node', get_string('runtime:nodenotfound', 'local_catquizlab'));
            }
            set_config('worker_node_path', $found, 'local_catquizlab');
            $node = $found;
        }
        $nodeversion = trim(self::run('node', escapeshellarg($node) . ' --version')['output']);
        $versions['node'] = $nodeversion;
        if (!runtime_generation::node_ok($nodeversion)) {
            return $fail('node', get_string('health:nodetooold', 'local_catquizlab', (object) ['found' => $nodeversion,
                'required' => runtime_generation::NODE_MIN]));
        }

        // The manifest and its lockfile, as the release ships them; the pin exact.
        $source = self::$source ?? $CFG->dirroot . '/local/catquizlab/worker';
        if (!is_readable($source . '/package-lock.json')) {
            return $fail('lockfile', get_string('runtime:nolockfile', 'local_catquizlab'));
        }
        $manifest = json_decode((string) file_get_contents($source . '/package.json'), true);
        if (($manifest['dependencies']['puppeteer'] ?? '') !== runtime_generation::PUPPETEER) {
            return $fail('version', 'package.json: puppeteer ' . ($manifest['dependencies']['puppeteer'] ?? '?'));
        }

        // Rights and disk, in the context this process runs in — the one the workers will run in.
        foreach (worker_runtime::preflight(false) as $step) {
            if (empty($step['ok'])) {
                return $fail($step['id'] === 'diskspace' ? 'disk' : 'rights', $step['detail']);
            }
        }

        // Beside the old runtime, never over it: a directory of its own, renamed into place only when complete.
        $target = self::dir_for($fingerprint);
        $work = $target . '.tmp-' . getmypid();
        if (is_dir($work)) {
            remove_dir($work);
        }
        if (!@mkdir($work, 0700, true) && !is_dir($work)) {
            return $fail('rights', get_string('worker:runtimedirfailed', 'local_catquizlab', $work));
        }
        foreach (['package.json', 'package-lock.json'] as $file) {
            copy($source . '/' . $file, $work . '/' . $file);
        }

        // The npm ci with the npm of the chosen Node (it is put first on the path): exactly the lockfile.
        $npm = worker_runtime::npm_probe($node)['path'];
        if ($npm === null) {
            remove_dir($work);

            return $fail('node', get_string('runtime:nonpm', 'local_catquizlab', dirname($node) . '/npm'));
        }
        $env = worker_launcher::environment_prefix() . ' PATH=' . escapeshellarg(dirname($node) . ':/usr/bin:/bin')
            . ' PUPPETEER_SKIP_DOWNLOAD=1';
        $ci = self::run('npm', 'cd ' . escapeshellarg($work) . ' && ' . $env . ' ' . escapeshellarg($npm)
            . ' ci --no-audit --no-fund --ignore-scripts');
        if ($ci['exitcode'] !== 0) {
            remove_dir($work);

            return $fail(self::network($ci['output']) ? 'network' : 'npm', $ci['output']);
        }

        // What was installed is what was pinned.
        $installed = json_decode((string) @file_get_contents($work . '/node_modules/puppeteer/package.json'), true);
        if (($installed['version'] ?? '') !== runtime_generation::PUPPETEER) {
            remove_dir($work);

            return $fail('version', 'node_modules: puppeteer ' . ($installed['version'] ?? 'missing'));
        }

        // The browser, through Puppeteer's own command line as its package declares it.
        $cli = self::cli($work);
        if ($cli === null) {
            remove_dir($work);

            return $fail('cli', get_string('runtime:nopuppeteercli', 'local_catquizlab'));
        }
        $browser = self::run('browser', 'cd ' . escapeshellarg($work) . ' && ' . worker_launcher::environment_prefix()
            . ' NODE_PATH=' . escapeshellarg($work . '/node_modules') . ' '
            . escapeshellarg($node) . ' ' . escapeshellarg($cli) . ' browsers install chrome');
        if ($browser['exitcode'] !== 0) {
            remove_dir($work);

            return $fail(self::network($browser['output']) ? 'network' : 'browser', $browser['output']);
        }

        // The worker's self-test with this runtime: a real browser started and ended, no Moodle contacted. Puppeteer
        // from this runtime only (CATQUIZLAB_RUNTIME, after the prefix's, which names the runtime released so far).
        $selftest = self::run('selftest', worker_launcher::environment_prefix() . ' NODE_PATH='
            . escapeshellarg($work . '/node_modules') . ' CATQUIZLAB_RUNTIME=' . escapeshellarg($work . '/node_modules')
            . ' ' . escapeshellarg($node) . ' ' . escapeshellarg($source . '/run_attempt.js') . ' --self-test');
        if (preg_match('/browser starts \(([^)]*)\)/', $selftest['output'], $m)) {
            $versions['browser'] = $m[1];
        }
        if ($selftest['exitcode'] !== 0) {
            remove_dir($work);

            return $fail('selftest', $selftest['output']);
        }
        // What the self-test ran is what is pinned (re-audit rev2 16.12.2026, #196 AK02): Puppeteer resolved inside this
        // runtime, the browser started from the pinned build's executable, and that build reporting its version. A
        // recorded version is no check: Chrome 158 was reported while 159 was pinned, and the runtime released.
        $mismatch = self::pin_mismatch($selftest['output'], $work);
        if ($mismatch !== '') {
            remove_dir($work);

            return $fail('version', $mismatch);
        }
        // The tree as installed and checked, for intact() (#196 AK02): what changes in it afterwards is a defect.
        if (@file_put_contents($work . '/' . self::TREE, self::tree_hash($work . '/node_modules') . "\n") === false) {
            remove_dir($work);

            return $fail('rights', get_string('worker:runtimedirfailed', 'local_catquizlab', $work));
        }

        // Activation, under the claim lock as one decision (re-audit rev2 16.12.2026, #196/#184): registrations take the
        // same lock, so between "nobody uses it" and the removal no worker binds to it. The same generation, still
        // released, is revoked first — no new registration on a directory about to be replaced; a directory a registered
        // process without a seen end still uses is not removed under it (retried, bounded). Then the directory into
        // place (rename is atomic) and the release; the removal of unused ones under the same lock.
        $activated = self::activate($fingerprint, $work, $target);
        if ($activated !== '') {
            remove_dir($work);

            return $activated === 'rights' ? $fail('rights', get_string('worker:runtimedirfailed', 'local_catquizlab', $target))
                : $fail('busy', $activated);
        }

        return ['ok' => true, 'reason' => '', 'detail' => '', 'versions' => $versions];
    }

    /**
     * The activation under the claim lock (see steps()): '' when released; else busy (why) or rights.
     *
     * @param string $fingerprint The generation.
     * @param string $work The prepared directory.
     * @param string $target Its place.
     * @return string
     */
    protected static function activate(string $fingerprint, string $work, string $target): string {
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', 10);
        if (!$lock) {
            return 'claim lock';
        }
        try {
            if (is_dir($target)) {
                runtime_generation::revoke($fingerprint);
                if (self::in_use_by_live($fingerprint)) {
                    return 'runtime in use by a live worker';
                }
                remove_dir($target);
            }
            if (!@rename($work, $target)) {
                return 'rights';
            }
            runtime_generation::release($fingerprint);
            self::remove_unused($fingerprint);
        } finally {
            $lock->release();
        }

        return '';
    }

    /**
     * Whether the self-test ran something else than this runtime pins (#196 AK02): '' when Puppeteer resolved inside the
     * runtime's node_modules, the browser started from the executable of the pinned build in the workers' cache, and it
     * reported that build's version; else what differs. Nothing reported counts as a difference (fail closed).
     *
     * @param string $output The self-test's output.
     * @param string $dir The runtime directory it ran with.
     * @return string
     */
    public static function pin_mismatch(string $output, string $dir): string {
        $modules = realpath($dir . '/node_modules');
        if (!preg_match('/^info puppeteer-resolved=(.+)$/m', $output, $m)) {
            return 'puppeteer: resolution not reported';
        }
        $resolved = realpath(trim($m[1]));
        if ($modules === false || $resolved === false || !str_starts_with($resolved, $modules . DIRECTORY_SEPARATOR)) {
            return 'puppeteer: resolved outside the runtime (' . trim($m[1]) . ')';
        }
        $revision = self::pinned_browser($dir);
        if ($revision === null) {
            return 'browser: no pinned build';
        }
        if (!preg_match('/browser starts \(([^)]*)\)/', $output, $v) || !preg_match('~/(\d+(?:\.\d+)+)~', $v[1], $build)) {
            return 'browser: version not reported';
        }
        if ($build[1] !== $revision) {
            return 'browser: ' . $v[1] . ' started, ' . $revision . ' pinned';
        }
        $pinned = self::browser_executable($revision);
        if (!preg_match('/^info browser-executable=(.+)$/m', $output, $e)) {
            return 'browser: executable not reported';
        }
        $started = realpath(trim($e[1]));
        if ($pinned === null || $started === false || $started !== realpath($pinned)) {
            return 'browser: started ' . trim($e[1]) . ', pinned ' . ($pinned ?? $revision . ' (not in the cache)');
        }

        return '';
    }

    /**
     * Whether a registered worker process without a seen end (worker_registry::ended()) is bound to this runtime
     * generation.
     *
     * @param string $fingerprint The generation.
     * @return bool
     */
    protected static function in_use_by_live(string $fingerprint): bool {
        global $DB;

        // Every registered process of it whose end nobody saw (re-audit 16.12.2026, #196 AK03, #194 AK01): starting,
        // running — and crashed by the heartbeat reaper, which may still run. Only an end the registry saw frees it.
        $rows = $DB->get_records('local_catquizlab_worker', ['runtimefp' => $fingerprint], '', 'id, status, workerstate');
        foreach ($rows as $row) {
            if (!worker_registry::ended($row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the runtime is prepared and intact: the directory, the release's manifest and lockfile byte for byte, the
     * pinned Puppeteer, every package the lockfile resolves at its version, the tree as installed (TREE), and the
     * browser build Puppeteer pins, executable. File checks only, no process started — asked at setup, at a start and
     * at a switch, never per claim. '' when intact; else what is missing (re-audit 16.12.2026, #196 AK02).
     *
     * @param string $fingerprint The generation.
     * @return string
     */
    public static function intact(string $fingerprint): string {
        global $CFG;

        if (defined('PHPUNIT_TEST') && PHPUNIT_TEST && self::$source === null && self::$runner === null) {
            // A PHPUnit site has no runtime of its own (runtime_generation::released()).
            return '';
        }
        $dir = self::dir_for($fingerprint);
        if (!is_dir($dir)) {
            return 'missing:' . $dir;
        }
        // The manifest and lockfile it was installed from are the release's, byte for byte (re-audit 16.12.2026, #196
        // AK02): a lockfile changed since — by hand, by a deployment without a version bump — is another runtime.
        $source = self::$source ?? $CFG->dirroot . '/local/catquizlab/worker';
        foreach (['package.json', 'package-lock.json'] as $file) {
            if (!is_readable($dir . '/' . $file)) {
                return 'lockfile';
            }
            if (
                !is_readable($source . '/' . $file)
                    || hash_file('sha256', $dir . '/' . $file) !== hash_file('sha256', $source . '/' . $file)
            ) {
                return 'lockfile-changed:' . $file;
            }
        }
        $package = json_decode((string) @file_get_contents($dir . '/node_modules/puppeteer/package.json'), true);
        if (!is_array($package) || ($package['version'] ?? '') !== runtime_generation::PUPPETEER) {
            return 'puppeteer';
        }
        // Every package the lockfile resolves, there and at its version (an optional one of another platform may be
        // absent); then the tree as it was installed, file by file (TREE, written at the installation).
        $lock = json_decode((string) file_get_contents($dir . '/package-lock.json'), true);
        if (!is_array($lock) || !is_array($lock['packages'] ?? null)) {
            return 'lockfile';
        }
        foreach ($lock['packages'] as $path => $meta) {
            if ($path === '' || !is_array($meta) || !isset($meta['version']) || !empty($meta['link'])) {
                continue;
            }
            $installed = json_decode((string) @file_get_contents($dir . '/' . $path . '/package.json'), true);
            if (!is_array($installed)) {
                if (!empty($meta['optional'])) {
                    continue;
                }

                return 'package:' . $path;
            }
            if (($installed['version'] ?? '') !== $meta['version']) {
                return 'package:' . $path;
            }
        }
        $tree = @file_get_contents($dir . '/' . self::TREE);
        if ($tree === false || trim($tree) !== self::tree_hash($dir . '/node_modules')) {
            return 'tree';
        }
        // The browser Puppeteer pins, executable, in the cache the workers are started with
        // (worker_launcher::runtime_environment()): an empty cache directory or another browser build is no browser.
        $revision = self::pinned_browser($dir);
        if ($revision === null) {
            return 'browser:unpinned';
        }
        if (self::browser_executable($revision) === null) {
            return 'browser:' . $revision;
        }

        return '';
    }

    /** @var string The file in a runtime directory with the hash of its node_modules tree as installed (#196 AK02). */
    public const TREE = '.catquizlab-tree.sha256';

    /**
     * The hash of a directory tree: every file's relative path and content hash, every link's target, sorted. Links are
     * not followed.
     *
     * @param string $root The directory.
     * @return string '' when it is not a directory.
     */
    public static function tree_hash(string $root): string {
        if (!is_dir($root)) {
            return '';
        }
        $entries = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($files as $path => $info) {
            $relative = substr((string) $path, strlen($root) + 1);
            if ($info->isLink()) {
                $entries[$relative] = 'l:' . (string) readlink((string) $path);
            } else if ($info->isFile()) {
                $entries[$relative] = 'f:' . hash_file('sha256', (string) $path);
            }
        }
        ksort($entries, SORT_STRING);
        $hash = hash_init('sha256');
        foreach ($entries as $relative => $entry) {
            hash_update($hash, $relative . "\0" . $entry . "\n");
        }

        return hash_final($hash);
    }

    /**
     * The Chrome build the installed Puppeteer pins (puppeteer-core's revisions).
     *
     * @param string $dir The runtime directory.
     * @return string|null
     */
    public static function pinned_browser(string $dir): ?string {
        foreach (['lib/puppeteer', 'lib/cjs/puppeteer', 'lib/esm/puppeteer'] as $lib) {
            $text = @file_get_contents($dir . '/node_modules/puppeteer-core/' . $lib . '/revisions.js');
            if ($text !== false && preg_match('/\bchrome:\s*[\'"]([0-9][0-9.]*)[\'"]/', $text, $m)) {
                return $m[1];
            }
        }

        return null;
    }

    /**
     * The executable of a Chrome build in the workers' cache, null when it is not there or not executable.
     *
     * @param string $revision The build.
     * @return string|null
     */
    public static function browser_executable(string $revision): ?string {
        global $CFG;

        $home = trim((string) get_config('local_catquizlab', 'worker_home')) ?: $CFG->dataroot . '/local_catquizlab/worker-home';
        $cache = trim((string) get_config('local_catquizlab', 'worker_cache_dir')) ?: $home . '/.cache/puppeteer';
        $builds = glob($cache . '/chrome/*-' . $revision, GLOB_ONLYDIR);
        foreach ($builds === false ? [] : $builds as $build) {
            foreach (
                ['chrome-linux64/chrome', 'chrome-linux/chrome',
                'chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing',
                'chrome-mac-x64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing'] as $binary
            ) {
                if (is_file($build . '/' . $binary) && is_executable($build . '/' . $binary)) {
                    return $build . '/' . $binary;
                }
            }
        }

        return null;
    }

    /**
     * Whether the released runtime is still intact; if not, it is released no more (re-audit 16.12.2026, #196 AK02): no
     * new work and no new worker on it (runtime_generation::matches(), switch_pending()) until it is prepared again,
     * which is asked for once. Asked at a start, at the setup and by the status — never per claim.
     *
     * @param string $why Who asks (for the trace).
     * @return string '' when intact (or a switch is pending anyway); else what is wrong.
     */
    public static function verify_released(string $why): string {
        if (runtime_generation::switch_pending()) {
            return '';
        }
        $released = runtime_generation::released();
        $defect = self::intact($released);
        if ($defect === '') {
            return '';
        }
        // Revoked only under the claim lock (re-audit rev2 16.12.2026, #196): no claim or registration straddles it.
        // Without the lock nothing is revoked now — the defect is still answered, so this start starts nothing (fail
        // closed), and the next look revokes it.
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_claim')->get_lock('claim', 10);
        if (!$lock) {
            debug_trace::record('runtime', 'runtime_revoke_deferred', ['why' => $why, 'fingerprint' => $released,
                'defect' => $defect]);

            return $defect;
        }
        try {
            runtime_generation::revoke($released);
        } finally {
            $lock->release();
        }
        debug_trace::record('runtime', 'runtime_revoked', ['why' => $why, 'fingerprint' => $released, 'defect' => $defect]);
        // Its state no longer "released" (request() asks nothing for a released one), then asked for once; the state
        // says why.
        self::write(['fingerprint' => runtime_generation::required(), 'state' => '', 'reason' => 'defect',
            'detail' => $defect, 'attempts' => 0, 'versions' => []]);
        self::request('defect:' . $why);
        self::write(['fingerprint' => runtime_generation::required(), 'state' => self::QUEUED, 'reason' => 'defect',
            'detail' => $defect, 'attempts' => 0, 'versions' => []]);

        return $defect;
    }

    /**
     * Remove the runtimes of other generations that no registered worker uses any more; one in use stays until the next
     * time. The released one and the base directory's legacy modules of a worker still registered are kept. Called under
     * the claim lock (activate()), so no registration binds between the read and the removal; a registration never
     * overwrites a generation whose end was not seen (worker_registry::register(), re-audit rev2 16.12.2026, #184), so
     * a process that may still run keeps its row — and its runtime.
     *
     * @param string $released The released generation.
     * @return string[] What was removed.
     */
    public static function remove_unused(string $released): array {
        global $DB;

        $inuse = [];
        foreach ($DB->get_fieldset_select('local_catquizlab_worker', 'DISTINCT runtimefp', 'runtimefp IS NOT NULL') as $fp) {
            $inuse[basename(self::dir_for((string) $fp))] = true;
        }
        $removed = [];
        $dirs = glob(self::base() . '/gen-*');
        foreach ($dirs === false ? [] : $dirs as $dir) {
            $name = basename($dir);
            if ($dir === self::dir_for($released) || isset($inuse[$name])) {
                continue;
            }
            if (strpos($name, '.tmp-') !== false && filemtime($dir) > time() - DAYSECS) {
                // Another process's preparation, perhaps still running.
                continue;
            }
            remove_dir($dir);
            $removed[] = $name;
        }
        // The modules from before generations, once no worker bound to anything but the released one is registered.
        $legacy = self::base() . '/node_modules';
        $others = $DB->record_exists_select(
            'local_catquizlab_worker',
            'runtimefp IS NULL OR runtimefp <> :fp',
            ['fp' => $released]
        );
        if (is_dir($legacy) && !$others) {
            remove_dir($legacy);
            $removed[] = 'node_modules';
        }

        return $removed;
    }

    /**
     * Puppeteer's command line, from its package metadata ("bin"), resolved inside the installed package.
     *
     * @param string $dir The runtime directory.
     * @return string|null
     */
    public static function cli(string $dir): ?string {
        $package = $dir . '/node_modules/puppeteer';
        $meta = json_decode((string) @file_get_contents($package . '/package.json'), true);
        $bin = $meta['bin'] ?? null;
        if (is_array($bin)) {
            $bin = $bin['puppeteer'] ?? reset($bin);
        }
        if (!is_string($bin) || $bin === '') {
            return null;
        }
        $path = realpath($package . '/' . $bin);
        $root = realpath($package);
        if ($path === false || $root === false || strpos($path, $root . DIRECTORY_SEPARATOR) !== 0 || !is_readable($path)) {
            return null;
        }

        return $path;
    }

    /**
     * Whether a tool's output says the network failed (an external blocker), not the tool.
     *
     * @param string $output The output.
     * @return bool
     */
    public static function network(string $output): bool {
        return (bool) preg_match('/ENOTFOUND|ETIMEDOUT|ECONNREFUSED|ECONNRESET|EAI_AGAIN|ENETUNREACH|getaddrinfo|'
            . 'network|socket hang up|407 Proxy/i', $output);
    }

    /**
     * Run one step's command.
     *
     * @param string $step Which step.
     * @param string $command The shell command.
     * @return array{exitcode: int, output: string}
     */
    protected static function run(string $step, string $command): array {
        if (self::$runner !== null) {
            return (self::$runner)($step, $command);
        }
        $output = [];
        $exitcode = 0;
        @exec($command . ' 2>&1', $output, $exitcode);

        return ['exitcode' => $exitcode, 'output' => implode("\n", array_slice($output, -40))];
    }

    /**
     * What the setup and the history show.
     *
     * @return array{required: string, released: string, pending: bool, state: string, reason: string, detail: string,
     *     attempts: int, time: int, versions: array<string, string>, external: bool, canretry: bool}
     */
    public static function status(): array {
        $state = self::state();
        $required = runtime_generation::required();
        $pending = runtime_generation::switch_pending();
        $current = $state['fingerprint'] === $required;

        return [
            'required' => $required,
            'released' => runtime_generation::released(),
            'pending' => $pending,
            'state' => !$pending ? self::RELEASED : ($current ? (string) $state['state'] : ''),
            'reason' => $current ? (string) $state['reason'] : '',
            'detail' => $current ? (string) $state['detail'] : '',
            'attempts' => $current ? (int) $state['attempts'] : 0,
            'time' => (int) $state['time'],
            'versions' => (array) $state['versions'],
            'external' => $current && in_array($state['reason'], self::EXTERNAL, true),
            'canretry' => $pending && $current && ($state['state'] === self::BLOCKED
                || ($state['state'] === self::FAILED && (int) $state['attempts'] >= self::MAX_ATTEMPTS)),
        ];
    }
}
