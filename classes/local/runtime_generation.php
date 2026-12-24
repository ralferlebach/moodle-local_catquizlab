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
 * The worker runtime's generation contract (#196): which runtime this plugin release requires, which one is released.
 *
 * The required fingerprint is the plugin's own statement: its worker code (every .js file of worker/ except tests), its
 * lockfile (Puppeteer and every resolved package, the browser build Puppeteer pins), the minimum Node version and the
 * worker API contract. The released fingerprint is the one a prepared, self-tested runtime was activated with
 * (runtime_upgrade). A worker generation is bound to the released fingerprint by the server when it registers
 * (worker_registry::register()); a process of another fingerprint gets no work, over any entry. While the required
 * and the released fingerprint differ, a switch is pending: no new generation is registered, claims of the old one are
 * refused, sittings being played run to their end, and the new runtime is activated only after the old generation is
 * quiet (runtime_upgrade).
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class runtime_generation {
    /** @var string The minimum Node version (semantic; https://pptr.dev/guides/system-requirements for Puppeteer 26). */
    public const NODE_MIN = '22.12.0';

    /** @var string The Puppeteer version this release pins. */
    public const PUPPETEER = '26.1.0';

    /** @var string Configuration key of the released fingerprint. */
    public const RELEASED = 'runtimereleased';

    /** @var string|null Memo of required() for one request. */
    protected static ?string $required = null;

    /**
     * The fingerprint this release requires.
     *
     * @return string 40 hex characters.
     */
    public static function required(): string {
        global $CFG;

        if (self::$required !== null) {
            return self::$required;
        }
        $dir = $CFG->dirroot . '/local/catquizlab/worker';
        $parts = ['node>=' . self::NODE_MIN, 'contract=' . \local_catquizlab\external\job_claim::WORKER_CONTRACT];
        $files = glob($dir . '/*.js');
        $files = $files === false ? [] : $files;
        sort($files);
        foreach ($files as $file) {
            $parts[] = basename($file) . '=' . sha1_file($file);
        }
        foreach (['package.json', 'package-lock.json'] as $name) {
            $parts[] = $name . '=' . (is_readable($dir . '/' . $name) ? sha1_file($dir . '/' . $name) : 'missing');
        }

        return self::$required = sha1(implode("\n", $parts));
    }

    /**
     * The fingerprint the runtime was released with; '' when none was.
     *
     * A PHPUnit site has no runtime of its own: there the required fingerprint counts as released unless a test sets it.
     *
     * @return string
     */
    public static function released(): string {
        $released = (string) (get_config('local_catquizlab', self::RELEASED) ?: '');
        if ($released === '' && defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
            return self::required();
        }

        return $released;
    }

    /** @var bool Tests of the binding itself: an unbound registry row of a test fixture is not taken as released. */
    public static bool $strict = false;

    /**
     * Whether a process bound to a runtime may get work: bound to the released one.
     *
     * A PHPUnit fixture that inserts a registry row without a runtime counts as bound to the released one, unless a
     * test of the binding sets $strict.
     *
     * @param string $bound The runtime the server bound the process to ('' unbound).
     * @return bool
     */
    public static function matches(string $bound): bool {
        if ($bound === '' && !self::$strict && defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
            return true;
        }

        // Bound to the released runtime, and that runtime is the one this plugin code requires (re-audit 11.12.2026,
        // #196): while a switch is pending, the released runtime is the one being replaced — no new work for it.
        return $bound !== '' && $bound === self::released() && !self::switch_pending();
    }

    /**
     * Whether a switch to another runtime is pending: the released one is not what this release requires.
     *
     * @return bool
     */
    public static function switch_pending(): bool {
        return self::released() !== self::required();
    }

    /**
     * Release a runtime: after it was prepared, checked and the old generation is quiet (runtime_upgrade only).
     *
     * @param string $fingerprint The fingerprint it was prepared for.
     * @return void
     */
    public static function release(string $fingerprint): void {
        set_config(self::RELEASED, $fingerprint, 'local_catquizlab');
    }

    /**
     * Revoke a released runtime found damaged (runtime_installer::verify_released(), #196 AK02): from now on nothing
     * matches it and a switch is pending, until it is prepared again. Only that one: a release of another since stays.
     *
     * @param string $fingerprint The runtime found damaged.
     * @return void
     */
    public static function revoke(string $fingerprint): void {
        if ($fingerprint !== '' && (string) get_config('local_catquizlab', self::RELEASED) === $fingerprint) {
            set_config(self::RELEASED, 'revoked:' . $fingerprint, 'local_catquizlab');
        }
    }

    /**
     * Forget the memo (tests).
     *
     * @return void
     */
    public static function reset_memo(): void {
        self::$required = null;
    }

    /**
     * Whether a Node version satisfies NODE_MIN, semantically.
     *
     * @param string $version "v22.12.0" or "22.12.0".
     * @return bool
     */
    public static function node_ok(string $version): bool {
        $version = ltrim(trim($version), 'v');
        if (!preg_match('/^\d+\.\d+\.\d+/', $version, $m)) {
            return false;
        }

        return version_compare($m[0], self::NODE_MIN, '>=');
    }
}
