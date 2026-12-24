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
 * Native load indicators of PHP and Moodle (#189).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_catquizlab\local;

/**
 * What PHP and Moodle say about load, without the operating system (#189 AK01/AK02/AK04).
 *
 * Diagnostic only: nothing here admits, throttles or releases anything, and nothing reads a file of the operating
 * system, runs a command or needs a library. Each value says what it is and how far it reaches:
 *
 * - load: sys_getloadavg(), the 1/5/15-minute load average — runnable processes, not a CPU share, its scope unknown
 *   (host or container, as the platform counts it). Not on Windows. Never normalised: the number of CPUs is neither
 *   known nor assumed, and it may change at runtime.
 * - PHP CPU time: getrusage() before and after, user and system seconds of this PHP process — the difference within
 *   one request or task. A negative difference is a counter reset, said as such, never 0.
 * - wall time: hrtime(true), monotonic — wall time, not CPU and not database time.
 * - PHP memory: memory_get_usage(true) and its peak — the memory PHP took from the system for this process, not the
 *   host's RAM and not the process's RSS.
 * - database: this request's queries, reads, writes and their time as Moodle's DML counts them (perf_get_*), and the
 *   connection indicators of the DB check (#182, db_readiness::facts(), with its own age and TTL). Wall time of a
 *   query is not database CPU.
 *
 * Missing is said as UNSUPPORTED (the function is not there) or ERROR (it failed), unknown as UNKNOWN — never a 0 or an
 * "ok" in their place.
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class native_telemetry {
    /** @var string Measured. */
    public const OK = 'ok';

    /** @var string The function does not exist on this platform. */
    public const UNSUPPORTED = 'unsupported';

    /** @var string The function exists and failed. */
    public const ERROR = 'error';

    /** @var string Not known: no measurement, or none comparable (a counter went back). */
    public const UNKNOWN = 'unknown';

    /** @var string A counter went back between two readings: a reset, not a difference. */
    public const RESET = 'reset';

    /** @var int Seconds a snapshot is reused before it is taken again. */
    public const TTL = 60;

    /** @var array<string, callable|null> Replacements of the native functions, for unit tests only. */
    protected static array $probes = [];

    /**
     * Replace a native function by a fixture (unit tests only): 'sys_getloadavg', 'getrusage', 'hrtime',
     * 'memory_get_usage', 'memory_get_peak_usage'; a callable returning what the function would, or null to say the
     * function does not exist. Without arguments, every replacement goes.
     *
     * @param string|null $function The function.
     * @param callable|null $probe Its replacement; null: the function is missing.
     * @param bool $missing Whether the function is to be missing (with $probe null).
     * @return void
     */
    public static function probe(?string $function = null, ?callable $probe = null, bool $missing = false): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('native_telemetry::probe() is for unit tests only.');
        }
        if ($function === null) {
            self::$probes = [];
            return;
        }
        self::$probes[$function] = $missing ? null : $probe;
    }

    /**
     * Call a native function or its fixture.
     *
     * @param string $function The function.
     * @param mixed ...$args Its arguments.
     * @return array{0: bool, 1: mixed} Whether it exists, and what it returned.
     */
    protected static function call(string $function, mixed ...$args): array {
        if (array_key_exists($function, self::$probes)) {
            $probe = self::$probes[$function];
            return $probe === null ? [false, null] : [true, $probe(...$args)];
        }
        if (!function_exists($function)) {
            return [false, null];
        }
        try {
            return [true, @$function(...$args)];
        } catch (\Throwable $e) {
            return [true, false];
        }
    }

    /**
     * The load average (#189 AK01): a raw value of unknown scope, never a CPU share.
     *
     * @return array{status: string, one: ?float, five: ?float, fifteen: ?float, scope: string}
     */
    public static function load(): array {
        [$exists, $value] = self::call('sys_getloadavg');
        $out = ['status' => self::UNSUPPORTED, 'one' => null, 'five' => null, 'fifteen' => null, 'scope' => self::UNKNOWN];
        if (!$exists) {
            return $out;
        }
        if (!is_array($value) || count($value) < 3) {
            return ['status' => self::ERROR] + $out;
        }
        $values = [];
        foreach (array_slice(array_values($value), 0, 3) as $raw) {
            if (!is_numeric($raw) || (float) $raw < 0 || !is_finite((float) $raw)) {
                return ['status' => self::ERROR] + $out;
            }
            $values[] = (float) $raw;
        }
        [$one, $five, $fifteen] = $values + [null, null, null];

        return ['status' => self::OK, 'one' => $one, 'five' => $five, 'fifteen' => $fifteen, 'scope' => self::UNKNOWN];
    }

    /**
     * A reading to measure from: monotonic time, the process's CPU time, its PHP memory.
     *
     * @return array{wall: ?int, user: ?float, system: ?float, rusage: string, memory: ?int, peak: ?int}
     */
    public static function start(): array {
        [$hasclock, $wall] = self::call('hrtime', true);
        [$hasusage, $usage] = self::call('getrusage');
        [, $memory] = self::call('memory_get_usage', true);
        [, $peak] = self::call('memory_get_peak_usage', true);
        $rusage = !$hasusage ? self::UNSUPPORTED : (is_array($usage) && isset(
            $usage['ru_utime.tv_sec'],
            $usage['ru_utime.tv_usec'],
            $usage['ru_stime.tv_sec'],
            $usage['ru_stime.tv_usec']
        ) ? self::OK : self::ERROR);

        return [
            'wall' => $hasclock && is_int($wall) ? $wall : null,
            'user' => $rusage === self::OK ? (float) $usage['ru_utime.tv_sec'] + $usage['ru_utime.tv_usec'] / 1e6 : null,
            'system' => $rusage === self::OK ? (float) $usage['ru_stime.tv_sec'] + $usage['ru_stime.tv_usec'] / 1e6 : null,
            'rusage' => $rusage,
            'memory' => is_int($memory) ? $memory : null,
            'peak' => is_int($peak) ? $peak : null,
        ];
    }

    /**
     * What a request or task used since start() (#189 AK01): PHP CPU time apart from wall time, PHP memory apart from
     * the host's.
     *
     * @param mixed[] $start start() at its beginning.
     * @return array{status: string, wallms: ?float, userms: ?float, systemms: ?float, cpustatus: string,
     *     memory: ?int, peak: ?int, memoryscope: string}
     */
    public static function since(array $start): array {
        $now = self::start();
        $wall = ($start['wall'] ?? null) !== null && $now['wall'] !== null ? ($now['wall'] - $start['wall']) / 1e6 : null;
        $cpustatus = self::UNKNOWN;
        $user = $system = null;
        if (($start['rusage'] ?? '') === self::OK && $now['rusage'] === self::OK) {
            $user = ($now['user'] - $start['user']) * 1000;
            $system = ($now['system'] - $start['system']) * 1000;
            // A counter that went back is a reset (another process, a restart), not a difference.
            $cpustatus = $user < 0 || $system < 0 ? self::RESET : self::OK;
            if ($cpustatus === self::RESET) {
                $user = $system = null;
            }
        } else if (($start['rusage'] ?? '') === self::UNSUPPORTED || $now['rusage'] === self::UNSUPPORTED) {
            $cpustatus = self::UNSUPPORTED;
        } else if (($start['rusage'] ?? '') === self::ERROR || $now['rusage'] === self::ERROR) {
            $cpustatus = self::ERROR;
        }
        if ($wall !== null && $wall < 0) {
            $wall = null;
        }

        return [
            'status' => $wall === null ? self::UNKNOWN : self::OK,
            'wallms' => $wall === null ? null : round($wall, 3),
            'userms' => $user === null ? null : round($user, 3),
            'systemms' => $system === null ? null : round($system, 3),
            'cpustatus' => $cpustatus,
            'memory' => $now['memory'],
            'peak' => $now['peak'],
            'memoryscope' => 'php-process',
        ];
    }

    /**
     * This request's database work as Moodle's DML counts it (#189 AK02): queries, reads, writes and their time — wall
     * time of the queries, not database CPU. ERROR where the driver fails to say.
     *
     * @return array{status: string, queries: ?int, reads: ?int, writes: ?int, seconds: ?float}
     */
    public static function request_db(): array {
        global $DB;

        try {
            return [
                'status' => self::OK,
                'queries' => (int) $DB->perf_get_queries(),
                'reads' => (int) $DB->perf_get_reads(),
                'writes' => (int) $DB->perf_get_writes(),
                'seconds' => round((float) $DB->perf_get_queries_time(), 6),
            ];
        } catch (\Throwable $e) {
            return ['status' => self::ERROR, 'queries' => null, 'reads' => null, 'writes' => null, 'seconds' => null];
        }
    }

    /**
     * The indicators for the operations view (#189 AK04), taken centrally at most every TTL seconds — one reader takes
     * them (single flight, a lock not waited for), everybody else gets the last ones with their age. Never per worker,
     * never per answer; a failure is said, and the guard and the claim do not wait for any of it.
     *
     * The DB indicators are the DB check's (#182): its facts, with their own age.
     *
     * @param int|null $now The clock.
     * @param bool $refresh Take them now (with the lock), whatever their age.
     * @return array{measured: int, age: int, source: string, load: array<mixed>, db: array<mixed>, error: string}
     */
    public static function snapshot(?int $now = null, bool $refresh = false): array {
        $now = $now ?? time();
        $kept = json_decode((string) get_config('local_catquizlab', 'nativetelemetry'), true);
        $kept = is_array($kept) ? $kept : [];
        $measured = (int) ($kept['measured'] ?? 0);
        if ($refresh || $measured <= $now - self::TTL || $measured > $now) {
            $lock = \core\lock\lock_config::get_lock_factory('local_catquizlab_telemetry')->get_lock('snapshot', 0);
            if ($lock) {
                try {
                    // Read again under the lock, from the table and not the request's config cache (re-audit 11.12.2026,
                    // #189): a process that held the lock just before may have measured meanwhile — then its reading
                    // is the current one, and nothing is measured twice. A refresh asked for measures anyway.
                    $fresh = self::kept_now();
                    $freshat = (int) ($fresh['measured'] ?? 0);
                    if (!$refresh && $freshat > $now - self::TTL && $freshat <= $now) {
                        $kept = $fresh;
                    } else {
                        $kept = self::take($now);
                        set_config('nativetelemetry', json_encode($kept), 'local_catquizlab');
                        self::$measurements++;
                    }
                } finally {
                    $lock->release();
                }
            }
        }
        $measured = (int) ($kept['measured'] ?? 0);

        return [
            'measured' => $measured,
            'age' => $measured > 0 ? max(0, $now - $measured) : -1,
            'source' => (string) ($kept['source'] ?? self::UNKNOWN),
            'load' => self::load_of($kept['load'] ?? null),
            'db' => (array) ($kept['db'] ?? ['status' => self::UNKNOWN]),
            'error' => (string) ($kept['error'] ?? ''),
        ];
    }

    /** @var int Measurements taken by this process (tests of the single flight). */
    public static int $measurements = 0;

    /**
     * The kept indicators as committed now, past the request's config cache.
     *
     * @return array<mixed>
     */
    protected static function kept_now(): array {
        global $DB;

        $raw = $DB->get_field('config_plugins', 'value', ['plugin' => 'local_catquizlab', 'name' => 'nativetelemetry']);
        $kept = json_decode((string) $raw, true);

        return is_array($kept) ? $kept : [];
    }

    /**
     * A kept load reading as load() gives it (JSON keeps 1.0 as 1); none kept: unknown, not taken here.
     *
     * @param mixed $kept The kept reading.
     * @return array{status: string, one: ?float, five: ?float, fifteen: ?float, scope: string}
     */
    protected static function load_of(mixed $kept): array {
        $kept = is_array($kept) ? $kept : [];
        $float = static fn(mixed $v): ?float => is_numeric($v) ? (float) $v : null;

        return ['status' => (string) ($kept['status'] ?? self::UNKNOWN), 'one' => $float($kept['one'] ?? null),
            'five' => $float($kept['five'] ?? null), 'fifteen' => $float($kept['fifteen'] ?? null),
            'scope' => (string) ($kept['scope'] ?? self::UNKNOWN)];
    }

    /**
     * Take the indicators.
     *
     * @param int $now The clock.
     * @return array<mixed>
     */
    protected static function take(int $now): array {
        global $CFG;

        $error = '';
        $db = ['status' => self::UNKNOWN];
        try {
            $facts = db_readiness::facts();
            $status = (array) ($facts['status'] ?? []);
            $variables = (array) ($facts['variables'] ?? []);
            $connections = $status['connections'] ?? $status['threads_connected'] ?? null;
            $host = strtolower(trim((string) ($CFG->dbhost ?? '')));
            // OK only for a reading that has its values (re-audit 11.12.2026, #189): no connection count, or no time of
            // the DB check's reading, is UNKNOWN — never a status that claims a measurement it does not have.
            $complete = is_numeric($connections) && (int) ($facts['time'] ?? 0) > 0;
            $db = [
                'status' => $complete ? self::OK : self::UNKNOWN,
                'family' => (string) ($facts['family'] ?? ''),
                // Open connections as the server counts them now — of every client, not only this site's.
                'connections' => is_numeric($connections) ? (int) $connections : null,
                'maxconnections' => is_numeric($variables['max_connections'] ?? null) ? (int) $variables['max_connections']
                    : null,
                'measured' => (int) ($facts['time'] ?? 0),
                // Where the server is, as this web server's configuration names it; other web servers are not seen.
                'scope' => in_array($host, ['', 'localhost', '127.0.0.1', '::1'], true) || str_starts_with($host, '/')
                    ? 'local' : 'remote',
            ];
        } catch (\Throwable $e) {
            $db = ['status' => self::ERROR];
            $error = get_class($e);
        }

        return ['measured' => $now, 'source' => 'php+moodle-dml', 'load' => self::load(), 'db' => $db, 'error' => $error];
    }
}
