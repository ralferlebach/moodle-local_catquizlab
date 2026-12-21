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

/**
 * Worker launcher: run the Puppeteer worker on this host (E3.2 exec variant).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * Launches the Puppeteer worker locally to drain the attempt queue (E3.2).
 *
 * This is the exec variant of the worker binding (the queue-polling variant is
 * the job_claim / job_complete web services). {@see self::build_command()} turns
 * a config into the worker's argument vector — pure and testable.
 * {@see self::launch()} runs it, but only when the exec worker is enabled and
 * fully configured and the script is readable, so it never runs during CI.
 */
class worker_launcher {
    /**
     * Build the worker command argument vector from a config.
     *
     * @param mixed[] $config node, script, baseurl, token, workerid, maxjobs.
     * @return string[] The argument vector.
     */
    public static function build_command(array $config): array {
        $argv = [
            (string) ($config['node'] ?? 'node'),
            (string) ($config['script'] ?? ''),
            '--base-url=' . (string) ($config['baseurl'] ?? ''),
            // The token is NOT here: see runtime_environment(). Command-line
            // arguments are visible in process listings, monitoring output and
            // crash reports, and this one opens every web service function the
            // worker is allowed to call.
        ];
        if (!empty($config['workerid'])) {
            $argv[] = '--worker-id=' . $config['workerid'];
        }
        if (!empty($config['generation'])) {
            // The process's generation (#184): every call it makes names it, and one of an earlier process under the
            // same worker id is refused. Not a credential — the token is that, and it stays out of the command line.
            $argv[] = '--generation=' . $config['generation'];
        }
        if (!empty($config['startdelayms'])) {
            // Wait this long after reporting in before claiming work (#120).
            $argv[] = '--start-delay=' . (int) $config['startdelayms'];
        }
        // Where a failed execution leaves its screenshots, DOM and events, in
        // moodledata (#107).
        if (!empty($config['artefactdir'])) {
            $argv[] = '--artefact-dir=' . $config['artefactdir'];
        }
        if (!empty($config['captureall'])) {
            $argv[] = '--capture=all';
        }
        $maxjobs = (int) ($config['maxjobs'] ?? 0);
        if ($maxjobs > 0) {
            $argv[] = '--max-jobs=' . $maxjobs;
        }
        if (!empty($config['loginmode'])) {
            $argv[] = '--login-mode=' . $config['loginmode'];
        }
        if (!empty($config['loginurltemplate'])) {
            $argv[] = '--login-url-template=' . $config['loginurltemplate'];
        }
        if (($config['loginsuffix'] ?? '') !== '') {
            $argv[] = '--login-suffix=' . $config['loginsuffix'];
        }
        return $argv;
    }

    /**
     * Read the worker config from the plugin settings.
     *
     * @return array<mixed>
     */
    public static function config_from_settings(): array {
        global $CFG;

        return [
            'enabled' => (bool) get_config('local_catquizlab', 'worker_exec_enabled'),
            'node'    => (string) get_config('local_catquizlab', 'worker_node_path'),
            'script'  => $CFG->dirroot . '/local/catquizlab/worker/run_attempt.js',
            'baseurl' => (string) get_config('local_catquizlab', 'worker_base_url'),
            'token'   => (string) get_config('local_catquizlab', 'worker_token'),
            'maxjobs' => (int) get_config('local_catquizlab', 'worker_max_jobs'),
            'workerid' => 'catquizlab-exec',
            'artefactdir' => artefact_store::root(),
            'captureall'  => (bool) get_config('local_catquizlab', 'artefacts_capture_all'),
            'loginmode' => (string) get_config('local_catquizlab', 'worker_login_mode'),
            'loginurltemplate' => (string) get_config('local_catquizlab', 'worker_login_url_template'),
            'loginsuffix' => (string) get_config('local_catquizlab', 'worker_login_suffix'),
            // The limit in force: configured, safety cap and load guard (#124).
            'concurrency' => worker_capacity::effective()['limit'],
        ];
    }

    /**
     * The slots a launch may fill: free ones within the limit, no more than the limit leaves room for.
     *
     * Every live worker counts against the limit, those above it too — they
     * are draining but still playing. Starting into the free slots below the
     * limit while 198 above it were still busy is how 250 lowered to 50 became
     * 248 live workers (#124).
     *
     * @param int $limit The limit in force.
     * @param int $wanted How many would be useful (no more than there is work for).
     * @return int[] Slot numbers, lowest first.
     */
    public static function slots_to_start(int $limit, int $wanted): array {
        $room = max(0, $limit - count(worker_registry::live()));

        return array_slice(worker_registry::free_slots(min($limit, $wanted)), 0, $room);
    }

    /**
     * Launch the worker if the exec variant is enabled and configured.
     *
     * @param array $config The worker config (see config_from_settings).
     * @return array|null exitcode and output, or null when not launched.
     */
    /**
     * Run the worker's self-test the way the worker itself will be run.
     *
     * The point is the context, not the checks: the reported installation had a
     * self-test that passed as the interactive user and a worker that could not
     * find Chrome as the web server user. Running it from here — same process
     * owner, same environment, same binary — is what makes the two comparable.
     *
     * @param mixed[] $config The worker configuration.
     * @return array{exitcode: int, output: string, command: string}
     */
    public static function self_test(array $config): array {
        $node = (string) ($config['node'] ?? get_config('local_catquizlab', 'worker_node_path'));
        $script = (string) ($config['script'] ?? ($GLOBALS['CFG']->dirroot . '/local/catquizlab/worker/run_attempt.js'));

        $command = self::command_with_environment($config, [$node, $script, '--self-test']);

        $output = [];
        $exitcode = 0;
        @exec($command . ' 2>&1', $output, $exitcode);

        return [
            'exitcode' => $exitcode,
            'output'   => implode("\n", $output),
            // Shown so the same command can be repeated in a shell when the
            // result needs to be taken further.
            'command'  => $command,
        ];
    }

    /**
     * Install the browser into the cache the worker will actually read.
     *
     * Puppeteer resolves its cache from the runtime of whoever runs it, so a
     * browser installed by the interactive user is invisible to the web server
     * user — which is the whole of the reported defect. Installing through the
     * same environment the worker gets puts it where the worker looks, and
     * doing it from the interface keeps an operator out of a shell for what is
     * a one-line command with one easily-missed precondition.
     *
     * @param mixed[] $config The worker configuration.
     * @return array{exitcode: int, output: string, command: string}
     */
    public static function install_browser(array $config): array {
        global $CFG;

        $node = (string) ($config['node'] ?? get_config('local_catquizlab', 'worker_node_path'));

        // Puppeteer's own command line, from the packages npm just installed,
        // run by Node directly. This used npx found beside the Node binary: it
        // failed the same way npm did when npx was a link into somebody's home
        // directory, and where it worked it downloaded Puppeteer a second time
        // because it ran in the plugin directory, where no packages are.
        // From the package's own metadata ("bin"), not a file path inside it that a release of Puppeteer moves (#196:
        // 26 has no lib/cjs). A developer's checkout keeps its modules beside the script.
        $cli = runtime_installer::cli(self::runtime_dir()) ?? runtime_installer::cli($CFG->dirroot . '/local/catquizlab/worker');
        if ($cli === null) {
            return [
                'exitcode' => 127,
                'output'   => get_string('runtime:nopuppeteercli', 'local_catquizlab'),
                'command'  => '',
            ];
        }

        $argv = [$node, $cli, 'browsers', 'install', 'chrome'];
        $command = 'cd ' . escapeshellarg(self::runtime_dir()) . ' && '
            . self::command_with_environment($config, $argv);

        $output = [];
        $exitcode = 0;
        @exec($command . ' 2>&1', $output, $exitcode);

        return [
            'exitcode' => $exitcode,
            'output'   => implode("\n", $output),
            'command'  => $command,
        ];
    }

    /**
     * One shell command, with the browser's environment in front of it.
     *
     * @param mixed[] $config The worker configuration.
     * @param string[] $argv The argument vector.
     * @return string
     */
    protected static function command_with_environment(array $config, array $argv): string {
        return self::environment_prefix($config) . ' ' . implode(' ', array_map('escapeshellarg', $argv));
    }

    /**
     * The `env …` prefix that puts a command into the worker's runtime.
     *
     * Shared with the dependency installer: npm and the browser download must
     * write into the same cache the worker reads, or they install something
     * nobody will find.
     *
     * @param mixed[] $config The worker configuration.
     * @return string
     */
    public static function environment_prefix(array $config = []): string {
        $env = array_map('escapeshellarg', self::runtime_environment($config));

        // The token is deliberately absent from this string. Putting it in an
        // `env NAME=value` prefix would only move it from the worker's argv to
        // env's own, which is just as visible in a process listing. It is
        // exported into this process instead, and the child inherits it —
        // /proc/<pid>/environ is readable by the owner and root, argv by
        // anyone.
        self::export_token($config);

        // The browser Puppeteer pins, from PUPPETEER_CACHE_DIR, and no other (re-audit 16.12.2026, #196 AK02): a
        // PUPPETEER_EXECUTABLE_PATH inherited from the web server's or cron's environment would start another browser
        // than the one runtime_installer::intact() checked (on the dev host the self-test found Chrome 158 from
        // /usr/bin/google-chrome beside the pinned 159).
        return 'env -u PUPPETEER_EXECUTABLE_PATH -u PUPPETEER_BROWSER_REVISION ' . implode(' ', $env);
    }

    /**
     * Where a worker's output is kept.
     *
     * Under the plugin's own directory in dataroot, one file per worker, so a
     * restarted worker appends to its own history rather than to a shared file
     * nobody can untangle.
     *
     * @param string $workerid The worker instance.
     * @return string
     */
    public static function log_path(string $workerid): string {
        global $CFG;

        $dir = $CFG->dataroot . '/local_catquizlab/worker-logs';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            // Falling back rather than failing the launch: a worker without a
            // log is worse off than one with, and far better than none at all.
            return '/dev/null';
        }

        return $dir . '/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $workerid) . '.log';
    }

    /** @var string How a worker's log line says it sent a read once more (worker/run_attempt.js, RESEND_MARK). */
    public const RESEND_MARK = '[catquizlab:resend]';

    /**
     * The reads the workers sent once more because the server had closed the connection, from a time on.
     *
     * A worker sends a web service read again on a new connection when the server closed the one it used before any
     * response (CI 26.11.2026, c6ec43c2: Apache ended a process under load). Said in its log, one line each, its time
     * first; counted here so that a load step reports them rather than hiding them (#100: a failure a retry covered is
     * still one).
     *
     * @param int $since Unix time: lines from then on.
     * @param int $keep How many lines to return as they are.
     * @return array{n: int, lines: string[]}
     */
    public static function resends(int $since, int $keep = 20): array {
        global $CFG;

        $dir = $CFG->dataroot . '/local_catquizlab/worker-logs';
        $found = ['n' => 0, 'lines' => []];
        foreach (paths::glob($dir . '/*.log') as $path) {
            clearstatcache(true, $path);
            if ((int) @filemtime($path) < $since) {
                continue;
            }
            $handle = @fopen($path, 'r');
            if (!$handle) {
                continue;
            }
            while (($line = fgets($handle)) !== false) {
                if (strpos($line, self::RESEND_MARK . ' ') !== 0) {
                    continue;
                }
                $at = strtotime((string) strtok(substr($line, strlen(self::RESEND_MARK) + 1), ' '));
                if ($at === false || $at < $since) {
                    continue;
                }
                $found['n']++;
                if (count($found['lines']) < $keep) {
                    $found['lines'][] = \core_text::substr(rtrim($line), 0, 600);
                }
            }
            fclose($handle);
        }

        return $found;
    }

    /**
     * The tail of a worker's log, for the interface.
     *
     * @param string $workerid The worker instance.
     * @param int $lines How many lines to return.
     * @return string
     */
    public static function log_tail(string $workerid, int $lines = 40): string {
        $path = self::log_path($workerid);
        if ($path === '/dev/null' || !is_readable($path)) {
            return '';
        }

        // A worker that has just started has a log file and nothing in it, and
        // that is the normal case for the first seconds of every run — not an
        // edge case. Reading zero bytes from it threw, and the exception took
        // the whole operations page with it: the one place somebody looks when
        // a worker is not behaving.
        // The file is written by a different process while this one reads it,
        // so PHP's cached stat data can be older than the file. Without this
        // the log of a worker that has just written its first lines still looks
        // empty — which is exactly when somebody is looking at it.
        clearstatcache(true, $path);

        $size = (int) filesize($path);
        if ($size <= 0) {
            return '';
        }

        // Read the end rather than the file: these grow for as long as a worker
        // runs, and the interesting part is always the last thing said.
        $window = min($size, 64 * 1024);
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return '';
        }
        fseek($handle, -$window, SEEK_END);
        $text = (string) fread($handle, $window);
        fclose($handle);

        $all = array_values(array_filter(explode("\n", trim($text))));

        return implode("\n", array_slice($all, -$lines));
    }

    /**
     * Put the worker token into this process's environment, for the child.
     *
     * @param mixed[] $config The worker configuration.
     * @return void
     */
    protected static function export_token(array $config): void {
        $token = (string) ($config['token'] ?? get_config('local_catquizlab', 'worker_token'));
        if ($token !== '') {
            putenv('CATQUIZLAB_WORKER_TOKEN=' . $token);
        }
    }

    /**
     * The runtime in this process's own context, before a slot is reserved (#196/#184): '' when workers can be started;
     * otherwise the blocker as a code with its class — runtime-blocked:<missing|unwritable|readonly|failed>:<path>
     * (user <account>).
     *
     * @param mixed[] $config The worker configuration.
     * @return string
     */
    public static function runtime_preflight(array $config): string {
        try {
            self::runtime_environment($config);
        } catch (\moodle_exception $e) {
            $path = (string) ($e->a ?? '');
            $class = $e->errorcode === 'worker:runtimedirunwritable' ? (is_dir($path) ? 'unwritable' : 'missing')
                : (is_dir(dirname($path)) && !is_writable(dirname($path)) ? 'readonly' : 'failed');
            run_log::record(0, run_log::WORKER_REFUSED, ['state' => 'runtime-blocked', 'class' => $class, 'path' => $path,
                'user' => worker_runtime::process_user()]);

            return 'runtime-blocked:' . $class . ':' . $path . ' (user ' . worker_runtime::process_user() . ')';
        }

        return '';
    }

    /**
     * The environment a headless browser needs to start at all.
     *
     * Puppeteer resolves its cache from the runtime environment of the unix
     * user that runs it. A worker started by hand runs as the interactive user
     * and finds the browser; the same worker started from cron runs as the web
     * server user, whose HOME may not exist, and reports that Chrome cannot be
     * found — after a self-test that passed. Chrome then needs XDG paths for
     * its crash handler, which fails with "--database is required" when they
     * point nowhere writable.
     *
     * Setting these explicitly makes the two contexts the same one. The
     * directories are created here rather than assumed, because the failure
     * they cause otherwise (EACCES on mkdir) reads as a permissions problem
     * with the plugin.
     *
     * @param mixed[] $config The worker configuration.
     * @return string[] name=value pairs for the command prefix.
     */
    public static function runtime_environment(array $config): array {
        global $CFG;

        $home = trim((string) ($config['home'] ?? get_config('local_catquizlab', 'worker_home')));
        if ($home === '') {
            // Under the plugin's own data directory: it belongs to the web
            // server user by construction, which is the user that will run the
            // worker from cron.
            $home = $CFG->dataroot . '/local_catquizlab/worker-home';
        }

        $cache = trim((string) get_config('local_catquizlab', 'worker_cache_dir'));
        if ($cache === '') {
            $cache = $home . '/.cache/puppeteer';
        }

        // Moodle's own directory permissions, not 0777: these hold a browser
        // profile and its cache, which nobody but the web server user has any
        // business reading. And no error suppression — a runtime directory that
        // cannot be created surfaces later as a Chrome or Puppeteer error, and
        // the reader then debugs the browser instead of the file system.
        foreach ([$home, $cache, $home . '/.config', $home . '/.local/share'] as $dir) {
            if (is_dir($dir)) {
                continue;
            }

            // 0700 directly rather than through make_writable_directory(),
            // for two reasons. It uses $CFG->directorypermissions, which
            // defaults to 0777 across a dataroot — reasonable for files a site
            // serves, not for a browser profile with its cookies and cache. And
            // it reports a failure through debugging(), which is a diagnostic
            // channel: the caller then has both a debugging message and, from
            // the line below, an exception saying the same thing twice.
            //
            // The warning is suppressed and immediately replaced by an
            // exception carrying the path, so nothing is swallowed — the
            // failure arrives where it happened, with the information needed to
            // act on it.
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                throw new \moodle_exception(
                    'worker:runtimedirfailed',
                    'local_catquizlab',
                    '',
                    $dir
                );
            }
        }

        // Existing directories are checked too: one created once by the wrong
        // user stays unusable, and that is exactly the case that produced an
        // EACCES from inside Puppeteer rather than from here.
        foreach ([$home, $cache] as $dir) {
            if (!is_writable($dir)) {
                throw new \moodle_exception(
                    'worker:runtimedirunwritable',
                    'local_catquizlab',
                    '',
                    $dir
                );
            }
        }

        $environment = [];

        // Moodle's proxy, for npm and for Puppeteer's browser download. Without
        // it a site behind a proxy — the normal case at a university — could
        // reach the internet from Moodle and not from the installation it
        // started, and the failure read as npm's network error.
        $proxy = worker_runtime::proxy_url();
        if ($proxy !== '') {
            $names = ['HTTPS_PROXY', 'HTTP_PROXY', 'https_proxy', 'http_proxy', 'npm_config_proxy', 'npm_config_https_proxy'];
            foreach ($names as $name) {
                $environment[] = $name . '=' . $proxy;
            }
            $bypass = trim((string) ($CFG->proxybypass ?? ''));
            if ($bypass !== '') {
                $environment[] = 'NO_PROXY=' . $bypass;
                $environment[] = 'no_proxy=' . $bypass;
            }
        }

        $environment = array_merge($environment, [
            'HOME=' . $home,
            'PUPPETEER_CACHE_DIR=' . $cache,
            // Where the worker's dependencies live: in the dataroot, which
            // survives a plugin upgrade. In the plugin directory they did not —
            // every upgrade replaced the folder, the modules vanished, and an
            // installation that was ready on Friday was not on Monday. Node
            // falls back to NODE_PATH for anything it cannot find beside the
            // script, so the script itself needs no change.
            'NODE_PATH=' . self::runtime_dir() . '/node_modules',
            // And the one Puppeteer is loaded from, nothing beside the script (re-audit rev2 16.12.2026, #196 AK02).
            'CATQUIZLAB_RUNTIME=' . self::runtime_dir() . '/node_modules',
            'XDG_CACHE_HOME=' . $home . '/.cache',
            'XDG_CONFIG_HOME=' . $home . '/.config',
            'XDG_DATA_HOME=' . $home . '/.local/share',
        ]);

        return $environment;
    }

    /**
     * The directory the worker's dependencies are installed in: the released generation's.
     *
     * @return string
     */
    public static function runtime_dir(): string {
        // The released generation's own directory (#196); before generations, and on a site that never released one,
        // the base directory the modules were installed in until then.
        $released = runtime_generation::released();
        if ($released !== '' && is_dir(runtime_installer::dir_for($released) . '/node_modules')) {
            return runtime_installer::dir_for($released);
        }

        return runtime_installer::base();
    }

    /**
     * Run one worker in the foreground and return what it reported.
     *
     * @param mixed[] $config The worker configuration.
     * @return array{exitcode: int, output: string}|null Null when not configured.
     */
    public static function launch(array $config): ?array {
        if (empty($config['enabled']) || !self::is_configured($config)) {
            return null;
        }

        $command = self::command_with_environment($config, self::build_command($config));
        $output = [];
        $exitcode = 0;
        exec($command . ' 2>&1', $output, $exitcode);

        return ['exitcode' => $exitcode, 'output' => implode("\n", $output)];
    }

    /**
     * Distinct worker ids for a pool of the given size.
     *
     * @param string $base The base worker id.
     * @param int $concurrency The pool size (at least 1).
     * @return string[]
     */
    public static function worker_ids(string $base, int $concurrency): array {
        $concurrency = max(1, $concurrency);
        if ($concurrency === 1) {
            return [$base];
        }
        $ids = [];
        for ($i = 1; $i <= $concurrency; $i++) {
            $ids[] = $base . '-' . $i;
        }
        return $ids;
    }

    /**
     * Launch a pool of workers that drain the queue in parallel.
     *
     * All but the last worker are started in the background; the last runs in the
     * foreground so its exit code is captured. Disabled or not configured, it starts
     * none and says why (reason): a safe no-op in CI, never a silent null.
     *
     * @param mixed[] $config The worker configuration (includes 'concurrency').
     * @return array{launched: int, reason: string, exitcode: int, output: string, skipped: int, failures?: array<mixed>,
     *     plan?: array<mixed>}
     */
    public static function launch_pool(array $config): array {
        // Never a silent null. The tick called this every five minutes for
        // fifteen minutes on an installation whose worker switch was off, got
        // null back, printed nothing, and the page said "stalled" with no word
        // about what was missing.
        // The global control (#194 AK02): no worker and no new worker generation while paused, stopped or resuming — a
        // hint here; the binding check is the slot reservation's own (worker_registry::register(): admit() in its commit).
        if (!global_control::allows_new_work()) {
            return ['launched' => 0, 'skipped' => 0, 'reason' => global_control::hold_reason(), 'failures' => [],
                'exitcode' => 0, 'output' => ''];
        }
        // No new generation on a runtime that is not released, or while a switch is pending (#196 AK03).
        if (runtime_generation::switch_pending()) {
            // A deployment without a version bump, or an upgrade whose task has not run yet: asked for once, by this
            // start (runtime_installer::request() is idempotent and asks nothing while it is prepared or blocked).
            runtime_installer::request('start');

            return ['launched' => 0, 'skipped' => 0, 'reason' => 'runtime-switch-pending', 'failures' => [],
                'exitcode' => 0, 'output' => ''];
        }
        // Released, but is it still there as released (re-audit 16.12.2026, #196 AK02)? A damaged one is revoked and
        // asked for again; no worker starts on it.
        $defect = runtime_installer::verify_released('start');
        if ($defect !== '') {
            return ['launched' => 0, 'skipped' => 0, 'reason' => 'runtime-defect: ' . $defect, 'failures' => [],
                'exitcode' => 0, 'output' => ''];
        }
        $missing = self::missing($config);
        if ($missing !== []) {
            return [
                'launched' => 0,
                'skipped'  => 0,
                'reason'   => 'not-configured: ' . implode(', ', $missing),
                'failures' => [],
                'exitcode' => 0,
                'output'   => '',
            ];
        }

        $concurrency = max(1, (int) ($config['concurrency'] ?? 1));
        $prefix = (string) ($config['workerid'] ?? 'catquizlab-exec');

        // Work first, workers second. Starting a worker with nothing to claim
        // costs a Node and a Chrome process, shows "workers running" beside 0%
        // progress, and ends as an apparent crash when the process exits having
        // found nothing — three misleading signals for no benefit, multiplied
        // by the configured concurrency.
        $breakdown = attempt_scheduler::queue_breakdown();
        if ($breakdown['claimable'] === 0 && $breakdown['waitingturn'] > 0) {
            // Sittings that may not be taken until their experiment holds the line (#163): the line moves first, if
            // it can without preparing anything; whatever then holds it is what workers are started for.
            execution_queue::take_turn();
            $breakdown = attempt_scheduler::queue_breakdown();
        }
        if ($breakdown['claimable'] === 0) {
            return [
                'launched' => 0,
                'skipped'  => $concurrency,
                'reason'   => 'no-claimable-work',
                'exitcode' => 0,
                'output'   => '',
            ];
        }

        // And no more workers than there is work for: four workers for two
        // attempts means two processes that start, find nothing and exit.
        $concurrency = min($concurrency, $breakdown['claimable']);
        // Work that can be handed out, not only work that is queued (order of 01.12.2026 §2.2, #184): the population
        // guard lets a run have so many in play; workers beyond that would wait for nothing (CLARA 30.11.2026: 400
        // workers for runs held at 50). The workers playing now count as well.
        $concurrency = min($concurrency, worker_registry::summary()['playing'] + self::assignable());

        // Workers above a lowered limit are asked to finish and stop (#124).
        worker_capacity::note_change();

        // The runtime in the context that will run the workers, before any slot is reserved (#196/#184 incident
        // 09.12.2026): its directories created and writable by this process's own account. A failure is a blocker said
        // with its class and path — not a slot reserved for a process that cannot start, nor a reap wave after.
        $preflight = self::runtime_preflight($config);
        if ($preflight !== '') {
            return ['launched' => 0, 'skipped' => $concurrency, 'reason' => $preflight, 'failures' => [], 'exitcode' => 0,
                'output' => ''];
        }

        // Only the slots nobody holds. Before this every dispatch started the
        // configured number of workers again, so a site limited to one job at a
        // time accumulated workers with each scheduler tick and claimed several
        // attempts in parallel — exactly what the limit was set to prevent.
        //
        // And only as many as the limit leaves room for, counting every live
        // worker — those above it too, which are draining but still playing.
        // Counting the slots up to the limit alone is how 250 lowered to 50
        // became 248: the 198 above it were invisible to the count (#124).
        $planning = self::plan_launch((int) ($config['concurrency'] ?? 1), $concurrency, $prefix);
        if ($planning === null) {
            return [
                'launched' => 0,
                'skipped'  => $concurrency,
                'reason'   => 'planner-busy',
                'exitcode' => 0,
                'output'   => '',
            ];
        }
        ['free' => $free, 'planned' => $planned] = $planning;
        if ($free === []) {
            return [
                'launched' => 0,
                'skipped'  => $concurrency,
                'reason'   => 'all-slots-busy',
                'exitcode' => 0,
                'output'   => '',
            ];
        }

        $launched = 0;
        $failures = [];
        $plan = [];
        $pending = $planned;
        foreach ($planned as ['workerid' => $workerid, 'startsat' => $startsat]) {
            // The generation its slot was taken with, from the authorised plan itself (re-audit 11.12.2026, #184): read
            // again from the registry it could already be another holder's (a registration or adoption since), and the
            // process, its handshake and any release would then name that holder. Plan, spawn, handshake and failure
            // name one and the same generation.
            $generation = (string) ($pending[0]['generation'] ?? '');
            if (!self::still_planned($workerid, $generation)) {
                // The slot is no longer this plan's: not spawned, nothing of the new holder touched.
                array_shift($pending);
                $failures[] = ['workerid' => $workerid, 'reason' => 'slot-taken-since-plan', 'output' => ''];
                continue;
            }
            try {
                $command = self::command_with_environment(
                    $config,
                    self::build_command(['workerid' => $workerid, 'generation' => $generation,
                        'startdelayms' => max(0, $startsat - time()) * 1000] + $config)
                );
            } catch (\Throwable $e) {
                // After the reservation after all (#184 incident): only this dispatch's own slots not started yet are
                // given back — each by its generation; a process already confirmed keeps its slot and its leases.
                foreach ($pending as $unstarted) {
                    worker_registry::release(
                        (string) $unstarted['workerid'],
                        'not-started: ' . $e->getMessage(),
                        (string) ($unstarted['generation'] ?? '')
                    );
                }
                throw $e;
            }
            array_shift($pending);

            // Detached: the caller must not wait for a worker that plays
            // attempts for minutes. A blocking exec() is also why interrupting
            // the caller used to leave a claimed attempt with nobody to finish
            // it and nothing recording that the worker was gone.
            //
            // Output goes to a per-worker log rather than /dev/null. A worker
            // that dies on startup wrote its reason to stderr and it went
            // nowhere: the registry then showed a slot taken by a process that
            // no longer existed, with nothing to say why.
            $log = self::log_path($workerid);
            // Its pid recorded for its generation (build 2026122100): a worker killed without a stop report is seen
            // gone by it, and its slot is given again (worker_registry::record_process()).
            $pid = self::spawn($command, $log);
            if ($pid > 0) {
                worker_registry::record_process($workerid, $generation, $pid);
            }

            // A successful exec() of a backgrounded command means the shell was
            // asked to start something. It does not mean Node ran, that
            // Puppeteer found a browser, or that the worker reached Moodle —
            // and counting it as a launch is why "workers started: 1" appeared
            // beside "250 claimable, 0 in progress".
            //
            // So the worker has to say so itself. It registers a heartbeat as
            // soon as it is up; until that arrives, nothing was started.
            $handshake = self::await_handshake($workerid, $generation);
            if ($handshake['ok']) {
                $launched++;
                $plan[] = ['workerid' => $workerid, 'startsat' => $startsat];
                continue;
            }

            // It never reported. Release the slot it was holding, and keep what
            // it wrote on the way down: a worker that dies on startup has
            // already said why, and throwing that away leaves a registry entry
            // for a process that never existed.
            worker_registry::release($workerid, '', $generation);
            $failures[] = [
                'workerid' => $workerid,
                'reason'   => $handshake['reason'],
                'output'   => self::log_tail($workerid, 400),
            ];
        }

        $reason = '';
        if ($launched === 0) {
            $reason = $failures !== [] ? 'no-handshake' : 'no-slot-acquired';
        }

        return [
            'launched' => $launched,
            // When each started worker begins: staggered, the interval apart.
            'plan'     => $plan,
            'skipped'  => $concurrency - $launched,
            'reason'   => $reason,
            'failures' => $failures,
            'exitcode' => 0,
            'output'   => $failures === [] ? '' : $failures[0]['output'],
        ];
    }

    /**
     * Whether the slot a launch plan reserved is still the plan's: held under the generation the plan took it with
     * (re-audit 11.12.2026, #184). A slot registered or adopted under another generation since is another holder's: it
     * is not spawned into, and nothing of it is released.
     *
     * @param string $workerid The planned worker id.
     * @param string $generation The generation the plan took the slot with.
     * @return bool
     */
    public static function still_planned(string $workerid, string $generation): bool {
        return $generation !== '' && worker_registry::generation_of($workerid) === $generation;
    }

    /**
     * Start a worker detached and say its process (build 2026122100, #151/#184/#196).
     *
     * @param string $command The command, with its environment prefix.
     * @param string $log The worker's own log, where its output goes.
     * @return int The pid of the started process, 0 when the shell named none.
     */
    public static function spawn(string $command, string $log): int {
        $output = [];
        // The background job is the command itself (env execs node), so $! is the worker's own process. Its output
        // goes to the log; only the pid comes back here, and exec() does not wait for the worker.
        exec($command . ' >> ' . escapeshellarg($log) . ' 2>&1 & echo $!', $output);
        $pid = (int) trim((string) end($output));

        return $pid > 0 ? $pid : 0;
    }

    /**
     * Free slots, their start windows and the slots taken — one planner at a time (re-audit 03.12.2026 §3.6, #184 AK03).
     *
     * Two dispatches at once — the tick and a person's button — each read the starts still planned before either wrote
     * its own, and gave the same windows twice: a burst. The lock covers the reading and the planning only, not the
     * processes' start and handshake, which take seconds each. One after another (#120): every worker gets its own start
     * time, the interval apart, after any worker still waiting for its own — all of them at once took the load from
     * nothing to thousands of requests a minute. In the free windows between the starts still planned (order of
     * 01.12.2026 §2.2): a worker that died before its start leaves its window to the next one, instead of every new
     * start going behind the last; a window in the past is not made up for (no burst after an outage).
     *
     * @param int $configured The configured concurrency.
     * @param int $concurrency How many may be started now.
     * @param string $prefix The worker id prefix.
     * @return array<mixed>|null free (slots), planned (workerid, startsat each); null while another planner plans.
     */
    public static function plan_launch(int $configured, int $concurrency, string $prefix): ?array {
        $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_launch')->get_lock('plan', 10);
        if (!$lock) {
            return null;
        }
        try {
            $free = self::slots_to_start($configured, $concurrency);
            $now = time();
            $stagger = self::start_stagger();
            // The windows taken: every live worker's start within the interval before now or ahead — one that began a
            // moment ago keeps its window as well as one still waiting (a start at the same second is a burst too).
            // A worker asked to stop before it began will not begin: its window is free (R2, #184 AK03).
            $taken = [];
            foreach (worker_registry::live() as $worker) {
                $at = (int) ($worker->startsat ?? 0);
                $notbegun = $at > $now && (int) ($worker->currentattempt ?? 0) === 0;
                if ($at > $now - $stagger && !($notbegun && (int) ($worker->stoprequested ?? 0) > 0)) {
                    $taken[] = $at;
                }
            }
            $starts = self::plan_starts_around(count($free), $stagger, $now, $taken);
            $planned = [];
            foreach ($free as $slot) {
                $workerid = $prefix . '-' . $slot;
                // The slot is taken before the process starts, not after. Starting first would leave a window in
                // which a second dispatch sees the slot free and starts a second worker for it.
                if (worker_registry::acquire_slot($slot, $workerid) === null) {
                    continue;
                }
                // The next start time not yet given out: a slot lost to another start leaves no gap in the sequence.
                $startsat = max($now, (int) array_shift($starts));
                worker_registry::plan_start($workerid, $startsat);
                $planned[] = ['workerid' => $workerid, 'slot' => $slot, 'startsat' => $startsat,
                    'generation' => worker_registry::generation_of($workerid)];
            }
            if ($planned !== []) {
                // Plan apart from what happens (#184 AK06): the windows given out, the ones taken, the interval, the clock;
                // the generations as fingerprints, never themselves.
                run_log::record(0, run_log::WORKER_PLANNED, ['now' => $now, 'stagger' => $stagger, 'taken' => $taken,
                    'planned' => array_map(static fn(array $p): array => ['generation' => worker_registry::fingerprint(
                        (string) $p['generation']
                    )] + $p, $planned)]);
            }
        } finally {
            $lock->release();
        }

        return ['free' => $free, 'planned' => $planned];
    }

    /**
     * When each of a number of workers begins: one after another, the interval apart (#120).
     *
     * @param int $count How many workers are started.
     * @param int $stagger The interval in seconds; 0 starts them all at once.
     * @param int $now The time of the start.
     * @param int $lastplanned When the last worker still waiting begins, 0 for none:
     *      a second start continues after it rather than beside it.
     * @return int[] Unix times, ascending.
     */
    public static function plan_starts(int $count, int $stagger, int $now, int $lastplanned = 0): array {
        if ($stagger <= 0) {
            return array_fill(0, max(0, $count), $now);
        }
        // Nobody waiting, or the last one began long ago: the first begins now.
        $first = max($now, $lastplanned > 0 ? $lastplanned + $stagger : $now);
        $starts = [];
        for ($i = 0; $i < $count; $i++) {
            $starts[] = $first + $i * $stagger;
        }

        return $starts;
    }

    /**
     * Start times for workers, the interval apart from each other and from every start still planned, in the earliest
     * free windows from now (order of 01.12.2026 §2.2, #184). Until 0.7.92 new starts went behind the last one planned
     * (plan_starts()), even where earlier windows had been freed by workers that never began: the plan only grew
     * (CLARA 30.11.2026: the last start 9490 s ahead). The horizon is bounded by the starts planned and asked for.
     *
     * @param int $count How many.
     * @param int $stagger Seconds between starts; 0: all now.
     * @param int $now The clock.
     * @param int[] $taken Starts still planned (of live workers that have not begun).
     * @return int[]
     */
    public static function plan_starts_around(int $count, int $stagger, int $now, array $taken): array {
        if ($stagger <= 0) {
            return array_fill(0, max(0, $count), $now);
        }
        $taken = array_values(array_filter(array_map('intval', $taken), static fn(int $t): bool => $t > $now - $stagger));
        sort($taken);
        $starts = [];
        for ($t = $now; count($starts) < $count; $t += 1) {
            $clear = true;
            foreach (array_merge($taken, $starts) as $other) {
                if (abs($other - $t) < $stagger) {
                    $clear = false;
                    // Jump to the first second this one no longer blocks.
                    $t = max($t, $other + $stagger) - 1;
                    break;
                }
            }
            if ($clear) {
                $starts[] = $t;
            }
        }

        return $starts;
    }

    /**
     * Sittings the line's holder can hand out now: per guard scope its queued and due sittings, at most its cap less
     * what is in play in it; without a scope (no engine context, the minimum switched off) all of them (order of
     * 01.12.2026 §2.2). Three grouped reads and the guard's scopes, whatever the number of sittings.
     *
     * @param int|null $now The clock.
     * @return int
     */
    public static function assignable(?int $now = null): int {
        global $DB;

        $now = $now ?? time();
        // The experiment the next claim plays: the holder of the line, or — when nobody holds it — the front entry the
        // claim takes the turn for (job_claim moves the line by take_turn()). The same view as queue_breakdown().
        // Until 0.7.94 only the holder: after the line had emptied and an experiment was resumed (CI run 126640809536,
        // #163 scheduler, every cell), its sittings counted as claimable but not as assignable, so no worker was
        // started, and without a worker no claim moved the line — nothing played for 35 minutes.
        $holder = execution_queue::next_holder();
        if ($holder <= 0) {
            return 0;
        }
        $runids = array_values(array_filter(
            array_map('intval', $DB->get_fieldset_select(
                'local_catquizlab_run',
                'id',
                'experimentid = :experimentid AND status IN (:ready, :running)',
                ['experimentid' => $holder, 'ready' => registry::STATUS_READY, 'running' => registry::STATUS_RUNNING]
            )),
            static fn(int $runid): bool => !run_lifecycle::is_paused($runid)
        ));
        if ($runids === []) {
            return 0;
        }
        [$insql, $params] = $DB->get_in_or_equal($runids, SQL_PARAMS_NAMED, 'as');
        $queued = $DB->get_records_sql_menu(
            "SELECT runid, COUNT(1) FROM {local_catquizlab_attempt}
              WHERE runid {$insql} AND status = :queued AND nextruntime <= :now GROUP BY runid",
            $params + ['queued' => attempt_scheduler::STATUS_QUEUED, 'now' => $now]
        );
        $playing = $DB->get_records_sql_menu(
            "SELECT runid, COUNT(1) FROM {local_catquizlab_attempt}
              WHERE runid {$insql} AND status = :running GROUP BY runid",
            $params + ['running' => attempt_scheduler::STATUS_RUNNING]
        );
        $scopes = population_guard::scopes($runids);
        $byscope = [];
        $free = 0;
        foreach ($runids as $runid) {
            $n = (int) ($queued[$runid] ?? 0);
            $scope = $scopes['runs'][$runid]['scope'] ?? null;
            if ($scope === null) {
                $free += $n;
                continue;
            }
            $entry = $byscope[$scope] ?? ['queued' => 0, 'playing' => 0];
            $entry['queued'] += $n;
            $entry['playing'] += (int) ($playing[$runid] ?? 0);
            $byscope[$scope] = $entry;
        }
        foreach ($byscope as $scope => $b) {
            $free += min($b['queued'], max(0, (int) ($scopes['caps'][$scope] ?? 0) - $b['playing']));
        }

        return $free;
    }

    /**
     * The interval between worker starts, in seconds (#120); 0 starts them at once.
     *
     * @return int
     */
    public static function start_stagger(): int {
        $value = get_config('local_catquizlab', 'worker_start_stagger');

        return $value === false || $value === '' ? 20 : max(0, (int) $value);
    }

    /**
     * The URL that starts workers and comes back to the page it was pressed on.
     *
     * @return \moodle_url
     */
    public static function start_url(): \moodle_url {
        global $PAGE;

        $return = '';
        try {
            $return = $PAGE->has_set_url() ? $PAGE->url->out_as_local_url(false) : '';
        } catch (\Throwable $e) {
            $return = '';
        }

        return new \moodle_url('/local/catquizlab/operations.php', array_filter([
            'action' => 'startworkers', 'sesskey' => sesskey(), 'returnurl' => $return,
        ]));
    }

    /** @var string[] Launch outcomes that are a normal state, not a failure: nothing to do, or no room. */
    public const IDLE_REASONS = ['no-claimable-work', 'all-slots-busy', 'no-slot-acquired', 'planner-busy'];

    /**
     * Why nothing is claimable, as codes and counts a log line can be built from (incident 2026-11-09).
     *
     * "no-claimable-work" was the whole of it, every five minutes for hours, while six runs waited to be
     * started and the execution queue had been held for 48 days by an experiment without runs. What the
     * tick knows is said: runs never started (and of which experiments), runs being set up, sittings not
     * due, held or paused, sittings in play, and who holds the execution queue.
     *
     * @param mixed[] $breakdown attempt_scheduler::queue_breakdown().
     * @param mixed[] $queue execution_queue::advance()'s result.
     * @return array<array<mixed>> Each with code, n and, where it helps, experiments (ids) or since (time).
     */
    public static function idle_reasons(array $breakdown, array $queue = []): array {
        global $DB;

        $why = [];
        $drafts = $DB->get_records_sql_menu(
            'SELECT experimentid, COUNT(1) FROM {local_catquizlab_run} WHERE status = :draft GROUP BY experimentid',
            ['draft' => registry::STATUS_DRAFT]
        );
        if ($drafts !== []) {
            $why[] = ['code' => 'runsnotstarted', 'n' => (int) array_sum($drafts),
                'experiments' => array_map('intval', array_keys($drafts))];
        }
        $setup = $DB->count_records('local_catquizlab_run', ['status' => registry::STATUS_SCHEDULED]);
        if ($setup > 0) {
            $why[] = ['code' => 'runspreparing', 'n' => $setup];
        }
        foreach (['notdue', 'blocked', 'paused', 'running'] as $kind) {
            if ((int) ($breakdown[$kind] ?? 0) > 0) {
                $why[] = ['code' => $kind, 'n' => (int) $breakdown[$kind]];
            }
        }
        // Sittings of experiments behind the holder of the line (#163): they wait for their turn, not for a worker.
        if ((int) ($breakdown['waitingturn'] ?? 0) > 0) {
            $why[] = ['code' => 'waitingturn', 'n' => (int) $breakdown['waitingturn'],
                'experiments' => !empty($breakdown['holder']) ? [(int) $breakdown['holder']] : []];
        }
        if (($queue['reason'] ?? '') === 'busy' && !empty($queue['holder'])) {
            $why[] = ['code' => 'queueheld', 'n' => 1, 'experiments' => [(int) $queue['holder']],
                'since' => (int) ($queue['since'] ?? 0)];
        }
        if ($why === []) {
            $why[] = ['code' => 'nothing', 'n' => 0];
        }

        return $why;
    }

    /**
     * idle_reasons() in words.
     *
     * @param mixed[][] $why From idle_reasons().
     * @return string One sentence, parts separated by semicolons.
     */
    public static function idle_text(array $why): string {
        $parts = [];
        foreach ($why as $item) {
            $code = (string) ($item['code'] ?? '');
            $key = 'tick:why_' . $code;
            if ($code === '' || !get_string_manager()->string_exists($key, 'local_catquizlab')) {
                continue;
            }
            $parts[] = get_string($key, 'local_catquizlab', (object) [
                'n' => (int) ($item['n'] ?? 0),
                'experiments' => implode(', ', array_map('intval', (array) ($item['experiments'] ?? []))),
                'since' => !empty($item['since']) ? userdate((int) $item['since'], get_string('strftimedatetimeshort'))
                    : '–',
            ]);
        }

        return implode('; ', $parts);
    }

    /**
     * What a press of "Start workers" did, in a sentence — and when it goes on by itself.
     *
     * Each outcome of launch_pool() said itself as a code ("no-claimable-work",
     * "all-slots-busy"), on another tab than the button's, or not at all: the
     * button looked as if nothing had happened. Now every outcome is a
     * sentence: how many were started and that they claim work now; that the
     * workers are already running; why there is nothing to play and when it
     * will be; what is missing from the setup; why a start did not report back.
     * And when the scheduler, which starts workers by itself, runs next.
     *
     * @param mixed[]|null $result launch_pool()'s result.
     * @param int|null $nexttick When the scheduler runs next; null to look it up.
     * @return array{message: string, type: string} The message and its notification type.
     */
    public static function explain(?array $result, ?int $nexttick = null): array {
        $component = 'local_catquizlab';
        $result = $result ?? ['launched' => 0, 'reason' => 'not-configured: ?'];
        $launched = (int) ($result['launched'] ?? 0);
        $reason = (string) ($result['reason'] ?? '');
        $breakdown = attempt_scheduler::queue_breakdown();
        $workers = worker_registry::summary();
        if ($nexttick === null) {
            $task = \core\task\manager::get_scheduled_task(\local_catquizlab\task\pipeline_tick::class);
            $nexttick = $task && !$task->get_disabled() ? (int) $task->get_next_run_time() : 0;
        }
        $when = $nexttick > 0
            ? get_string('workers:nexttick', $component, userdate(max(time(), $nexttick), get_string('strftimetime')))
            : get_string('workers:notick', $component);

        if ($launched > 0) {
            $message = get_string('workers:launched', $component, (object) [
                'n' => $launched, 'claimable' => (int) $breakdown['claimable'] + (int) $breakdown['running'],
                'live' => (int) $workers['live'],
            ]);
            // Started is not the same as playing (#120): say when each begins.
            $staggered = self::stagger_message((array) ($result['plan'] ?? []));

            return ['type' => \core\output\notification::NOTIFY_SUCCESS,
                'message' => $staggered === '' ? $message : $message . ' ' . $staggered];
        }
        if (str_starts_with($reason, 'not-configured')) {
            $missing = array_filter(array_map('trim', explode(',', substr($reason, strlen('not-configured:')))));
            $labels = array_map(static function (string $setting) use ($component): string {
                $key = 'setting:' . $setting;
                return get_string_manager()->string_exists($key, $component) ? get_string($key, $component) : $setting;
            }, $missing);
            return ['type' => \core\output\notification::NOTIFY_ERROR,
                'message' => get_string('workers:notconfigured', $component, implode(', ', $labels))];
        }
        // No slot left: all busy, or taken by another start a moment earlier.
        if ($reason === 'all-slots-busy' || $reason === 'no-slot-acquired' || $reason === 'planner-busy') {
            $message = get_string('workers:allbusy', $component, (object) [
                'live' => (int) $workers['live'], 'claimable' => (int) $breakdown['claimable'],
            ]);
            // Saying "already running" beside sittings nobody plays yet needs its reason.
            $waiting = self::waiting_message();

            return ['type' => \core\output\notification::NOTIFY_INFO,
                'message' => $waiting === '' ? $message : $message . ' ' . $waiting];
        }
        if ($reason === 'no-claimable-work') {
            $parts = [];
            $waitingby = ['running' => $breakdown['running'], 'notdue' => $breakdown['notdue'],
                'blocked' => $breakdown['blocked'], 'paused' => $breakdown['paused']];
            foreach ($waitingby as $kind => $n) {
                if ($n > 0) {
                    $parts[] = get_string('workers:queue_' . $kind, $component, $n);
                }
            }
            if ((int) ($breakdown['waitingturn'] ?? 0) > 0) {
                $parts[] = get_string('workers:queue_waitingturn', $component, (object) ['n' => (int) $breakdown['waitingturn'],
                    'holder' => (int) ($breakdown['holder'] ?? 0)]);
            }
            $nextdue = $breakdown['notdue'] > 0 ? self::next_due() : 0;
            if ($nextdue > 0) {
                $parts[] = get_string('workers:nextdue', $component, userdate($nextdue, get_string('strftimetime')));
            }
            $message = $parts === []
                ? get_string('workers:nothingqueued', $component)
                : get_string('workers:nothingclaimable', $component, implode('; ', $parts));
            if ($breakdown['notdue'] > 0 || $breakdown['blocked'] > 0) {
                $message .= ' ' . $when;
            }
            // What a person has to do first, where there is something: runs never started (incident
            // 2026-11-09 — the button was pressed with six runs in draft and said only "nothing queued").
            $todo = array_values(array_filter(
                self::idle_reasons($breakdown),
                static fn(array $item): bool => in_array($item['code'], ['runsnotstarted', 'runspreparing'], true)
            ));
            if ($todo !== []) {
                $message .= ' ' . ucfirst(self::idle_text($todo)) . '.';
            }
            return ['type' => \core\output\notification::NOTIFY_INFO, 'message' => $message];
        }
        // A start that did not report back within its few seconds.
        $failure = (array) (($result['failures'] ?? [])[0] ?? []);
        return ['type' => \core\output\notification::NOTIFY_ERROR,
            'message' => get_string('workers:nohandshake', $component, (object) [
                'reason' => trim((string) ($failure['reason'] ?? '')) !== ''
                    ? (string) $failure['reason'] : get_string('workers:noreason', $component),
                'output' => trim((string) ($failure['output'] ?? '')) !== ''
                    ? s(\core_text::substr(trim((string) $failure['output']), -300)) : '–',
            ]) . ' ' . $when];
    }

    /**
     * A time of day to the second: with starts twenty seconds apart, the minute says too little (#120).
     *
     * @param int $time Unix time.
     * @return string
     */
    public static function clock(int $time): string {
        return userdate($time, '%H:%M:%S');
    }

    /**
     * When the workers just started begin, as a sentence (#120).
     *
     * @param mixed[] $plan launch_pool()'s plan: workerid and startsat of each worker started.
     * @return string Empty where nothing waits: one worker beginning now, or no stagger.
     */
    public static function stagger_message(array $plan): string {
        $stagger = self::start_stagger();
        $times = array_map(static fn(array $entry): int => (int) ($entry['startsat'] ?? 0), $plan);
        if ($stagger <= 0 || $times === [] || max($times) <= time()) {
            return '';
        }
        $a = (object) [
            'stagger' => $stagger,
            'first'   => self::clock(max(time(), min($times))),
            'last'    => self::clock(max($times)),
        ];

        return get_string(count($times) === 1 ? 'workers:staggeredone' : 'workers:staggered', 'local_catquizlab', $a);
    }

    /**
     * How many live workers still wait for their staggered start, as a sentence (#120).
     *
     * @return string Empty where none waits.
     */
    public static function waiting_message(): string {
        $waiting = array_filter(worker_registry::live(), static fn(\stdClass $w): bool => worker_registry::waits_for($w) > 0);
        if ($waiting === []) {
            return '';
        }

        return get_string('workers:stillwaiting', 'local_catquizlab', (object) [
            'n'    => count($waiting),
            'last' => self::clock(worker_registry::last_planned_start()),
        ]);
    }

    /**
     * How starts and retries are spread on this installation, as a sentence (#120).
     *
     * Shown beside the workers: a worker that is up and plays nothing, or a
     * failed sitting due minutes later than its backoff, is otherwise a fault
     * to somebody who does not know the settings.
     *
     * @return array{text: string, off: bool} The sentence, and whether both are switched off.
     */
    public static function load_spreading(): array {
        $stagger = self::start_stagger();
        $spread = get_config('local_catquizlab', 'retry_spread');
        $spread = $spread === false || $spread === '' ? 300 : max(0, (int) $spread);
        $key = 'workers:loadspreading';
        if ($stagger <= 0 && $spread <= 0) {
            $key = 'workers:loadspreadingoff';
        } else if ($spread <= 0) {
            $key = 'workers:loadspreadingpartstagger';
        } else if ($stagger <= 0) {
            $key = 'workers:loadspreadingpartspread';
        }

        return [
            'text' => get_string($key, 'local_catquizlab', (object) ['stagger' => $stagger, 'spread' => $spread]),
            'off'  => $stagger <= 0 && $spread <= 0,
        ];
    }

    /**
     * When the sittings waiting for a retry are due, as a sentence (#120).
     *
     * @param int $experimentid Restrict to one experiment, 0 for the installation.
     * @return string Empty where none waits.
     */
    public static function retry_window_message(int $experimentid = 0): string {
        $window = attempt_scheduler::retry_window($experimentid);
        if ($window['n'] <= 0) {
            return '';
        }

        return get_string($window['n'] === 1 ? 'workers:retrywindowone' : 'workers:retrywindow', 'local_catquizlab', (object) [
            'n'     => $window['n'],
            'first' => self::clock($window['first']),
            'last'  => self::clock($window['last']),
        ]);
    }

    /**
     * When the earliest sitting waiting after a failure is due again.
     *
     * @return int Unix time, 0 when none waits.
     */
    protected static function next_due(): int {
        global $DB;

        // The holder's (#163): another experiment's retry is not work a worker may take now.
        return (int) $DB->get_field_sql(
            'SELECT MIN(nextruntime) FROM {local_catquizlab_attempt}
              WHERE status = :queued AND nextruntime > :now
                AND runid IN (SELECT id FROM {local_catquizlab_run} WHERE experimentid = :holder)',
            ['queued' => attempt_scheduler::STATUS_QUEUED, 'now' => time(), 'holder' => execution_queue::holder()]
        );
    }

    /**
     * Wait for a worker to report that it is actually up.
     *
     * Short by design: a worker that is going to start does so in a second or
     * two, and one that is going to fail has usually failed by then. Waiting
     * longer would make the button feel broken for the case it is meant to
     * diagnose.
     *
     * @param string $workerid The worker.
     * @param string $generation The generation of its plan: only that process's report is its handshake (#184 AK04).
     * @param float $seconds How long to wait.
     * @return array{ok: bool, reason: string, waited: float}
     */
    protected static function await_handshake(string $workerid, string $generation, float $seconds = 8.0): array {
        $started = microtime(true);
        $deadline = $started + $seconds;

        while (microtime(true) < $deadline) {
            // 200ms: short enough that a fast worker is not kept waiting, long
            // enough that this is not a busy loop against the database.
            usleep(200000);

            if (worker_registry::has_reported($workerid, $generation)) {
                return ['ok' => true, 'reason' => '', 'waited' => microtime(true) - $started];
            }
        }

        return ['ok' => false, 'reason' => 'no-heartbeat', 'waited' => microtime(true) - $started];
    }

    /**
     * Whether the config has everything needed to launch.
     *
     * @param mixed[] $config The worker config.
     * @return bool
     */
    protected static function is_configured(array $config): bool {
        return self::missing($config) === [];
    }

    /**
     * What a launch would need and does not have, by name.
     *
     * @param mixed[] $config The launch configuration.
     * @return string[]
     */
    public static function missing(array $config): array {
        $missing = [];
        if (empty($config['enabled'])) {
            $missing[] = 'worker_exec_enabled';
        }
        if (empty($config['node'])) {
            $missing[] = 'worker_node_path';
        }
        if (empty($config['baseurl'])) {
            $missing[] = 'worker_base_url';
        }
        if (empty($config['token'])) {
            $missing[] = 'worker_token';
        }
        if (empty($config['script']) || !is_readable((string) $config['script'])) {
            $missing[] = 'worker script';
        }

        return $missing;
    }
}
