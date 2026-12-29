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
 * The worker's runtime: found, installed and repaired from the interface.
 *
 * What is left for a shell after this is the operating system itself — Node has
 * to exist, and the web server user has to be allowed to run it. Everything
 * downstream of that is mechanical: locating the binary, installing the
 * dependencies, fetching the browser into the cache the worker will read, and
 * knowing which base URL to hand it.
 *
 * Each step reports whether it holds and what would fix it, and `ensure()`
 * performs the fixes it can. The two are kept apart deliberately: a check that
 * changes the system cannot be run on a page load, and a page that only reports
 * problems leaves the work undone.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class worker_runtime {
    /** @var string[] Where a Node binary usually lives. */
    protected const NODE_CANDIDATES = [
        '/usr/bin/node',
        '/usr/local/bin/node',
        '/opt/node/bin/node',
        '/snap/bin/node',
    ];

    /** @var bool|null Whether the runtime is in place, as a test declares it, or null to look and install. */
    protected static $assumed = null;

    /**
     * Declare the runtime in place or not, for tests that must not depend on the network.
     *
     * Putting the runtime in place downloads Node packages and a browser and asks two hosts on the internet. A test
     * of what the setup does around it then fails whenever the network of the machine it runs on does.
     * Honoured only under PHPUnit or Behat. Production never reaches this.
     *
     * @param bool|null $ok What {@see ensure()} answers, or null to do the work again.
     * @return void
     */
    public static function assume_for_testing(?bool $ok): void {
        if (!defined('PHPUNIT_TEST') && !defined('BEHAT_SITE_RUNNING')) {
            return;
        }
        self::$assumed = $ok;
    }

    /**
     * Look at the runtime without touching it.
     *
     * @return array{ok: bool, steps: array<array<mixed>>, missing: string[]}
     */
    public static function verify(): array {
        global $CFG;

        $component = 'local_catquizlab';
        $steps = [];

        $node = trim((string) get_config($component, 'worker_node_path'));
        $version = system_health::node_version();
        $steps[] = self::step(
            'node',
            get_string('health:node', $component),
            $version !== null && runtime_generation::node_ok($version['version']),
            $version !== null
                ? $version['version'] . ' (' . $node . ')'
                : get_string('health:nodemissing', $component)
        );

        // The runtime this release requires, prepared and released (#196): otherwise no worker is started.
        // Released and intact on disk (re-audit 16.12.2026, #196 AK02): a damaged one is revoked here and shown pending.
        // Not by a page view (#199 AK06): it hashes the whole runtime, an eighth of a second twice at every poll, and what it
        // revokes is a write. The minute's tick asks here too, and every start by itself; a view shows what they found.
        if (!request_mode::read_only()) {
            runtime_installer::verify_released('check');
        }
        $generation = runtime_installer::status();
        $steps[] = self::step(
            'generation',
            get_string('runtime:generation', $component),
            !$generation['pending'],
            !$generation['pending']
                ? get_string('runtime:generationreleased', $component, substr($generation['released'], 0, 12))
                : get_string('runtime:state_' . ($generation['state'] !== '' ? $generation['state'] : 'pending'), $component)
                    . ($generation['reason'] !== '' ? ' (' . $generation['reason']
                        . ($generation['reason'] === 'defect' ? ': ' . s($generation['detail']) : '') . ')' : '')
        );

        $steps[] = self::step(
            'modules',
            get_string('health:workermodules', $component),
            system_health::worker_modules_installed(),
            system_health::worker_modules_installed()
                ? get_string('health:workermodulesfound', $component)
                : get_string('health:workermodulesmissing', $component)
        );

        $steps[] = self::step(
            'browser',
            get_string('runtime:browser', $component),
            self::browser_present(),
            self::browser_present()
                ? get_string('runtime:browserfound', $component)
                : get_string('runtime:browsermissing', $component)
        );

        // The worker talks to Moodle over HTTP like any other client, so it
        // needs a URL that resolves from the server itself. Defaulting to
        // wwwroot is right far more often than leaving it empty.
        $baseurl = trim((string) get_config($component, 'worker_base_url'));
        $refusal = $baseurl === '' ? get_string('runtime:baseurlmissing', $component) : worker_target::refusal($baseurl);
        $steps[] = self::step('baseurl', get_string('runtime:baseurl', $component), $refusal === null, $refusal ?? $baseurl);

        // What the installation itself needs from the server: somewhere to
        // write, room to write it, and — only while something still has to be
        // downloaded — a way out to the internet. Shown before the button is
        // pressed, so a person learns what to ask their administrator for
        // rather than reading an npm error after two minutes of waiting.
        $needsdownload = !system_health::worker_modules_installed() || !self::browser_present();
        foreach (self::preflight($needsdownload) as $step) {
            $steps[] = $step;
        }

        $missing = [];
        foreach ($steps as $step) {
            if (!$step['ok']) {
                $missing[] = $step['id'];
            }
        }

        return ['ok' => $missing === [], 'steps' => $steps, 'missing' => $missing];
    }

    /** @var int Bytes the dependencies and a browser need, with room to spare. */
    public const DISK_NEEDED = 600 * 1024 * 1024;

    /** @var string A tiny endpoint of the npm registry, answering {} when reachable. */
    public const NPM_PING = 'https://registry.npmjs.org/-/ping';

    /** @var string Where Puppeteer downloads its Chrome from. */
    public const BROWSER_HOST = 'https://storage.googleapis.com/chrome-for-testing-public/';

    /** @var int Seconds a network check is trusted before it is repeated. */
    public const NETWORK_TTL = 600;

    /** @var bool Whether this page view may ask the network: only the preparation page, where the answer is acted on. */
    protected static bool $asking = false;

    /**
     * Let this page view ask the two download hosts, or stop it: every other page shows the last answer.
     *
     * @param bool $asking Whether to ask.
     * @return void
     */
    public static function ask_network(bool $asking = true): void {
        self::$asking = $asking;
    }

    /**
     * What the server must allow before anything can be installed.
     *
     * @param bool $network Whether to check the two download hosts as well.
     * @return array<array<mixed>> Steps, in the same shape as verify()'s.
     */
    public static function preflight(bool $network = true): array {
        $component = 'local_catquizlab';
        $steps = [];
        $user = self::process_user();

        // Every directory the installation and the worker write to, created
        // if missing and then actually written to. is_writable() alone answers
        // for the permission bits and not for a full disk, a read-only mount or
        // an ACL, all of which fail the same way later and less legibly.
        $unwritable = [];
        foreach (self::runtime_directories() as $dir) {
            if (!self::can_write($dir)) {
                $unwritable[] = $dir;
            }
        }
        $steps[] = self::step(
            'storage',
            get_string('preflight:storage', $component),
            $unwritable === [],
            $unwritable === []
                ? get_string('preflight:storageok', $component, $user)
                : get_string('preflight:storagefailed', $component, (object) [
                    'user' => $user,
                    'dirs' => implode(', ', $unwritable),
                    'root' => dirname($unwritable[0]),
                ])
        );

        $free = @disk_free_space(worker_launcher::runtime_dir() === '' ? '/' : dirname(worker_launcher::runtime_dir()));
        $enough = $free === false || $free >= self::DISK_NEEDED;
        $steps[] = self::step(
            'diskspace',
            get_string('preflight:diskspace', $component),
            $enough,
            $free === false
                ? get_string('preflight:diskspaceunknown', $component)
                : get_string($enough ? 'preflight:diskspaceok' : 'preflight:diskspacefailed', $component, (object) [
                    'free'   => display_size((int) $free),
                    'needed' => display_size(self::DISK_NEEDED),
                ])
        );

        if ($network) {
            $hosts = [
                'npmregistry'     => [self::NPM_PING, 'preflight:npmregistry'],
                'browserdownload' => [self::BROWSER_HOST, 'preflight:browserdownload'],
            ];
            foreach ($hosts as $id => [$url, $label]) {
                $reach = self::reachable($url);
                $steps[] = self::step(
                    $id,
                    get_string($label, $component),
                    $reach['ok'],
                    match (true) {
                        $reach['ok'] => get_string('preflight:reachable', $component, (object) [
                            'host' => parse_url($url, PHP_URL_HOST),
                            'via'  => self::proxy_url() === '' ? get_string('preflight:direct', $component)
                                : get_string('preflight:viaproxy', $component, self::proxy_display()),
                        ]),
                        !($reach['asked'] ?? true) => get_string('preflight:notasked', $component),
                        default => get_string('preflight:unreachable', $component, (object) [
                            'host'  => parse_url($url, PHP_URL_HOST),
                            'error' => $reach['error'],
                            'hint'  => self::proxy_url() === ''
                                ? get_string('preflight:hintnoproxy', $component)
                                : get_string('preflight:hintproxy', $component, self::proxy_display()),
                        ]),
                    }
                );
            }
        }

        return $steps;
    }

    /**
     * Whether a host answers at all, through Moodle's own HTTP client.
     *
     * Moodle's client, so that the site's proxy settings apply exactly as they
     * will for npm and the browser download. Any HTTP answer counts, a 403
     * included: the question is whether the network lets us through, not
     * whether this particular path serves a page.
     *
     * @param string $url The URL.
     * @return array{ok: bool, error: string, asked?: bool} With asked false: not known, and this page does not ask.
     */
    public static function reachable(string $url): array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $key = 'preflight_' . md5($url);
        $kept = json_decode((string) get_config('local_catquizlab', $key), true);
        $view = request_mode::read_only();
        $seen = $view ? \cache::make('local_catquizlab', 'preflight') : null;
        // A view keeps what it learned in the cache, not in the database (#199: a GET stores nothing). Until 2026122900 it
        // kept nothing at all: a server without a way out waited for both hosts on every page, twice.
        $last = is_array($kept) ? $kept : null;
        $cached = $seen !== null ? $seen->get($key) : null;
        if (is_array($cached) && (int) ($cached['at'] ?? 0) > (int) ($last['at'] ?? 0)) {
            $last = $cached;
        }
        if ($last !== null && ((int) ($last['at'] ?? 0) > time() - self::NETWORK_TTL || ($view && !self::$asking))) {
            return ['ok' => (bool) $last['ok'], 'error' => (string) $last['error']];
        }
        if ($view && !self::$asking) {
            // Not known yet, and this page is not the one that asks.
            return ['ok' => false, 'error' => '', 'asked' => false];
        }

        // Two fixed hosts of the open internet (NPM_PING, BROWSER_HOST), nothing sent with it. A page somebody waits for
        // does not wait long.
        $curl = new \curl();
        $curl->head($url, ['CURLOPT_TIMEOUT' => $view ? 3 : 10, 'CURLOPT_CONNECTTIMEOUT' => $view ? 2 : 8]);
        $info = $curl->get_info();
        $status = (int) ($info['http_code'] ?? 0);
        $errno = (int) $curl->get_errno();

        $ok = $errno === 0 && $status > 0;
        $error = $ok ? '' : ($curl->error !== '' ? $curl->error : 'HTTP ' . $status);

        $answer = ['ok' => $ok, 'error' => $error, 'at' => time()];
        if ($seen !== null) {
            $seen->set($key, $answer);
        } else {
            self::remember($key, (string) json_encode($answer));
        }

        return ['ok' => $ok, 'error' => $error];
    }

    /**
     * Keep a preflight answer for its TTL, also when another process writes the same key in the same moment.
     *
     * set_config() reads whether the row exists and then inserts it. Two starts at once on a site where the key does not
     * exist yet (a fresh site, or the first preflight of a release) both read "missing" and both insert: the second
     * insert hits the unique key and its start failed with a database error (MariaDB, concurrent_setup_test). The value
     * is only a cache of a reachability answer, so the loser writes again — the row exists now, so it is an update.
     * Inside a caller's transaction it is written as before: a failed statement there would abort that transaction on
     * PostgreSQL, so it cannot be retried in it.
     *
     * @param string $key The config key.
     * @param string $value The value.
     * @return void
     */
    protected static function remember(string $key, string $value): void {
        global $DB;

        if ($DB->is_transaction_started()) {
            set_config($key, $value, 'local_catquizlab');
            return;
        }
        try {
            set_config($key, $value, 'local_catquizlab');
        } catch (\dml_write_exception $e) {
            set_config($key, $value, 'local_catquizlab');
        }
    }

    /**
     * Forget cached network answers, so the next check asks again.
     *
     * @return void
     */
    public static function forget_network_checks(): void {
        foreach ([self::NPM_PING, self::BROWSER_HOST] as $url) {
            unset_config('preflight_' . md5($url), 'local_catquizlab');
            \cache::make('local_catquizlab', 'preflight')->delete('preflight_' . md5($url));
        }
    }

    /**
     * The directories the installation and the worker write to.
     *
     * @return string[]
     */
    public static function runtime_directories(): array {
        global $CFG;

        $home = trim((string) get_config('local_catquizlab', 'worker_home'));
        if ($home === '') {
            $home = $CFG->dataroot . '/local_catquizlab/worker-home';
        }
        $cache = trim((string) get_config('local_catquizlab', 'worker_cache_dir'));
        if ($cache === '') {
            $cache = $home . '/.cache/puppeteer';
        }

        return array_values(array_unique([
            worker_launcher::runtime_dir(),
            $home,
            $cache,
            $CFG->dataroot . '/local_catquizlab/worker-logs',
        ]));
    }

    /**
     * Whether this process can create a file in a directory.
     *
     * @param string $dir The directory, created if it does not exist.
     * @return bool
     */
    protected static function can_write(string $dir): bool {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }

        $probe = $dir . '/.catquizlab-write-test-' . getmypid();
        if (@file_put_contents($probe, 'x') !== 1) {
            return false;
        }
        @unlink($probe);

        return true;
    }

    /**
     * The operating-system user this PHP process runs as.
     *
     * Named in every message about permissions, because "the web server user"
     * is not something an administrator can type into chown.
     *
     * @return string
     */
    public static function process_user(): string {
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = @posix_getpwuid(posix_geteuid());
            if (is_array($info) && $info['name'] !== '') {
                return $info['name'];
            }
        }

        $name = @get_current_user();

        return $name !== '' ? $name : 'www-data';
    }

    /**
     * Moodle's proxy, as a URL npm and the browser download understand.
     *
     * @return string Empty when the site uses no proxy.
     */
    public static function proxy_url(): string {
        global $CFG;

        $host = trim((string) ($CFG->proxyhost ?? ''));
        if ($host === '') {
            return '';
        }

        $port = (int) ($CFG->proxyport ?? 0);
        $auth = '';
        if (trim((string) ($CFG->proxyuser ?? '')) !== '') {
            $auth = rawurlencode((string) $CFG->proxyuser) . ':' . rawurlencode((string) ($CFG->proxypassword ?? '')) . '@';
        }
        $scheme = (($CFG->proxytype ?? 'HTTP') === 'SOCKS5') ? 'socks5' : 'http';

        return $scheme . '://' . $auth . $host . ($port > 0 ? ':' . $port : '');
    }

    /**
     * The proxy as it may be shown: host and port, never the password.
     *
     * @return string
     */
    protected static function proxy_display(): string {
        global $CFG;

        $port = (int) ($CFG->proxyport ?? 0);

        return trim((string) ($CFG->proxyhost ?? '')) . ($port > 0 ? ':' . $port : '');
    }

    /**
     * Put the runtime in place as far as the plugin can.
     *
     * @return array{ok: bool, changed: string[], log: string[], steps: array<array<mixed>>}
     */
    public static function ensure(): array {
        global $CFG;

        page_guard::require_site();

        $component = 'local_catquizlab';
        $changed = [];
        $log = [];

        if (self::$assumed !== null) {
            // Only what needs the network is assumed; the plugin's own setting is made as always.
            if (trim((string) get_config($component, 'worker_base_url')) === '') {
                set_config('worker_base_url', $CFG->wwwroot, $component);
                $changed[] = 'baseurl';
            }

            return ['ok' => self::$assumed, 'changed' => $changed, 'log' => [], 'steps' => []];
        }

        // The server's side first, asked fresh. Starting an npm install that
        // cannot write or cannot reach the registry costs minutes and ends in
        // an error written for npm's developers, not for the person who
        // pressed the button.
        self::forget_network_checks();
        $needsdownload = !system_health::worker_modules_installed() || !self::browser_present();
        $blocked = array_filter(self::preflight($needsdownload), static function (array $step): bool {
            return empty($step['ok']);
        });
        if ($blocked !== []) {
            $verified = self::verify();

            return [
                'ok'      => false,
                'changed' => [],
                'log'     => array_values(array_map(static function (array $step): string {
                    return $step['label'] . ': ' . $step['detail'];
                }, $blocked)),
                'steps'   => $verified['steps'],
            ];
        }

        if (system_health::node_version() === null) {
            $found = self::find_node();
            if ($found !== null) {
                set_config('worker_node_path', $found, $component);
                $changed[] = 'node';
                $log[] = get_string('runtime:nodefound', $component, $found);
            } else {
                // The one genuine operating-system prerequisite. Saying so
                // plainly beats a plugin pretending it can install Node.
                $log[] = get_string('runtime:nodenotfound', $component);
            }
        }

        runtime_installer::verify_released('setup');
        if (runtime_generation::switch_pending() && system_health::node_version() !== null) {
            // The same preparation the upgrade's task makes (#196): beside the old runtime, checked, then released.
            $result = runtime_installer::prepare(runtime_generation::required());
            if ($result['state'] === runtime_installer::RELEASED) {
                $changed[] = 'modules';
                $changed[] = 'browser';
            } else {
                $log[] = get_string('runtime:state_' . ($result['state'] === 'busy' ? 'busy' : $result['state']), $component)
                    . ($result['reason'] !== '' ? ' (' . $result['reason'] . ')' : '')
                    . ($result['detail'] !== '' ? ': ' . self::tail($result['detail']) : '');
            }
        } else if (!self::browser_present() && system_health::worker_modules_installed()) {
            $result = worker_launcher::install_browser(worker_launcher::config_from_settings());
            $log[] = self::tail($result['output']);
            if ($result['exitcode'] === 0) {
                $changed[] = 'browser';
            }
        }

        if (trim((string) get_config($component, 'worker_base_url')) === '') {
            set_config('worker_base_url', $CFG->wwwroot, $component);
            $changed[] = 'baseurl';
        }

        $verified = self::verify();
        worker_access::told($changed);

        return [
            'ok'      => $verified['ok'],
            'changed' => $changed,
            'log'     => array_values(array_filter($log)),
            'steps'   => $verified['steps'],
        ];
    }

    /**
     * A Node binary the web server user can actually run.
     *
     * @return string|null
     */
    public static function find_node(): ?string {
        $candidates = self::NODE_CANDIDATES;

        // The `which` command follows PATH, which may hold a version manager shim
        // that resolves differently for the web server user. It is consulted, but
        // the result is checked like any other candidate.
        $which = @exec('command -v node 2>/dev/null');
        if (is_string($which) && trim($which) !== '') {
            array_unshift($candidates, trim($which));
        }

        foreach ($candidates as $candidate) {
            if (!is_executable($candidate)) {
                continue;
            }

            $output = [];
            $exit = 0;
            @exec(escapeshellarg($candidate) . ' --version 2>/dev/null', $output, $exit);
            $version = trim((string) ($output[0] ?? ''));
            if (
                $exit === 0 && $version !== ''
                && runtime_generation::node_ok($version)
            ) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Install the worker's npm dependencies.
     *
     * @return array{exitcode: int, output: string}
     */
    public static function install_dependencies(): array {
        global $CFG;

        $node = trim((string) get_config('local_catquizlab', 'worker_node_path'));
        $source = $CFG->dirroot . '/local/catquizlab/worker';
        $dir = worker_launcher::runtime_dir();

        $probe = self::npm_probe($node);
        $npm = $probe['path'];
        if ($npm === null) {
            // What was found and why it did not count, before the generic
            // advice: "install npm" to somebody who has npm is the message
            // that sent a person to apt, where it could not be installed.
            $output = $probe['findings'] === []
                ? get_string('runtime:nonpm', 'local_catquizlab', dirname($node) . '/npm')
                : implode("\n", $probe['findings']) . "\n\n" . get_string('runtime:npmfix', 'local_catquizlab');

            return ['exitcode' => 127, 'output' => $output];
        }

        // Installed in the dataroot, from the manifest the plugin ships. The
        // plugin directory is replaced on every upgrade; the dataroot is not.
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return ['exitcode' => 1, 'output' => get_string('worker:runtimedirfailed', 'local_catquizlab', $dir)];
        }
        foreach (['package.json', 'package-lock.json'] as $manifest) {
            if (is_readable($source . '/' . $manifest)) {
                copy($source . '/' . $manifest, $dir . '/' . $manifest);
            }
        }

        // Only `npm ci` (#196): exactly what was tested. Without a lockfile there is nothing to install exactly, and
        // `npm install` would pick up whatever was newest that morning — refused, not fallen back to.
        if (!is_readable($dir . '/package-lock.json')) {
            return ['exitcode' => 1, 'output' => get_string('runtime:nolockfile', 'local_catquizlab')];
        }
        $subcommand = 'ci';

        $command = 'cd ' . escapeshellarg($dir) . ' && ' . worker_launcher::environment_prefix()
            . ' ' . escapeshellarg($npm) . ' ' . $subcommand . ' --no-audit --no-fund';

        $output = [];
        $exitcode = 0;
        @exec($command . ' 2>&1', $output, $exitcode);

        return ['exitcode' => $exitcode, 'output' => self::tail(implode("\n", $output))];
    }

    /**
     * The npm that belongs to a Node binary, or any npm on the path.
     *
     * A candidate counts only if it actually runs as this process's user.
     * is_executable() on a symlink answered for the link and not for where it
     * points: an npm linked into somebody's home directory — nvm puts it there —
     * works in that person's shell and not for the web server, and the message
     * said "no npm found" to a person looking at /usr/bin/npm.
     *
     * @param string $node The Node binary.
     * @return string|null
     */
    protected static function find_npm(string $node): ?string {
        return self::npm_probe($node)['path'];
    }

    /**
     * Every npm candidate, and what happened when this process tried it.
     *
     * @param string $node The Node binary.
     * @return array{path: string|null, version: string, findings: string[]}
     */
    public static function npm_probe(string $node): array {
        $candidates = [dirname($node) . '/npm', '/usr/bin/npm', '/usr/local/bin/npm'];

        $which = @exec('command -v npm 2>/dev/null');
        if (is_string($which) && trim($which) !== '') {
            $candidates[] = trim($which);
        }

        $user = self::process_user();
        $findings = [];

        foreach (array_unique($candidates) as $candidate) {
            if (!file_exists($candidate) && !is_link($candidate)) {
                continue;
            }

            $target = is_link($candidate) ? (string) @readlink($candidate) : '';
            $resolved = (string) @realpath($candidate);

            if ($resolved === '' || !is_readable($resolved)) {
                $findings[] = get_string('runtime:npmunreachable', 'local_catquizlab', (object) [
                    'path'   => $candidate,
                    'target' => $target !== '' ? $target : $candidate,
                    'user'   => $user,
                ]);
                continue;
            }

            // Run it, with the Node it will be run with. A version answer is
            // the only evidence that counts.
            $output = [];
            $exit = 1;
            $command = 'PATH=' . escapeshellarg(dirname($node) . ':/usr/local/bin:/usr/bin:/bin')
                . ' ' . escapeshellarg($candidate) . ' --version 2>&1';
            @exec($command, $output, $exit);
            $version = trim((string) ($output[0] ?? ''));

            if ($exit === 0 && preg_match('/^\d+\.\d+/', $version)) {
                return ['path' => $candidate, 'version' => $version, 'findings' => $findings];
            }

            $findings[] = get_string('runtime:npmfailed', 'local_catquizlab', (object) [
                'path'   => $candidate,
                'user'   => $user,
                'output' => \core_text::substr(implode(' ', $output), 0, 200),
            ]);
        }

        return ['path' => null, 'version' => '', 'findings' => $findings];
    }

    /**
     * Whether a browser sits in the cache the worker reads.
     *
     * @return bool
     */
    public static function browser_present(): bool {
        $cache = null;
        foreach (worker_launcher::runtime_environment([]) as $pair) {
            $at = strpos($pair, '=');
            if ($at === false) {
                continue;
            }
            if (substr($pair, 0, $at) === 'PUPPETEER_CACHE_DIR') {
                $cache = substr($pair, $at + 1);
            }
        }

        if ($cache === null || !is_dir($cache . '/chrome')) {
            return false;
        }

        // A directory is not a browser: an interrupted download leaves one
        // behind, and the worker then fails as if nothing were installed.
        foreach (paths::glob($cache . '/chrome/*/chrome-linux*/chrome') as $binary) {
            if (is_executable($binary)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The last few lines of command output, for a message.
     *
     * @param string $output The full output.
     * @param int $lines How many lines to keep.
     * @return string
     */
    protected static function tail(string $output, int $lines = 4): string {
        $all = array_values(array_filter(explode("\n", trim($output))));

        return implode("\n", array_slice($all, -$lines));
    }

    /**
     * Build one step result.
     *
     * @param string $id Stable identifier.
     * @param string $label What is checked.
     * @param bool $ok Whether it holds.
     * @param string $detail What was found.
     * @return array<mixed>
     */
    protected static function step(string $id, string $label, bool $ok, string $detail): array {
        return ['id' => $id, 'label' => $label, 'ok' => $ok, 'missing' => !$ok, 'detail' => $detail];
    }
}
