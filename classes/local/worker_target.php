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
 * Where the simulation workers go: this site, and nowhere else (#204).
 *
 * A worker takes the site's service key and the passwords of simulated accounts to the configured address. The address is
 * therefore not free: it is the site's own (its scheme, host, port and path), this machine (localhost, any port), or one
 * the server's operator names in config.php for an internal route, for example
 *
 *     $CFG->local_catquizlab_worker_origins = ['http://moodle-web:8080'];
 *
 * Decided here for everybody who stores the address or sends something to it. docs/dev/vertrauensgrenzen.md
 *
 * @package    local_catquizlab
 * @copyright  2026 Ralf Erlebach
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class worker_target {
    /**
     * The address in force.
     *
     * @return string Without a slash at the end.
     */
    public static function url(): string {
        global $CFG;

        return rtrim(trim((string) get_config('local_catquizlab', 'worker_base_url')) ?: $CFG->wwwroot, '/');
    }

    /**
     * Why an address is not one to send the key to.
     *
     * @param string $url The address.
     * @return string|null In the user's language; null when it may be used.
     */
    public static function refusal(string $url): ?string {
        global $CFG;

        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        $clean = in_array($scheme, ['http', 'https'], true) && ($parts['host'] ?? '') !== ''
            && array_intersect_key($parts, ['user' => 0, 'pass' => 0, 'query' => 0, 'fragment' => 0]) === [];
        if (!$clean || preg_match('/[\s\\\\]/', $url)) {
            return get_string('target:malformed', 'local_catquizlab');
        }
        if (self::origin($url) === self::origin($CFG->wwwroot) && self::path($url) === self::path($CFG->wwwroot)) {
            return null;
        }
        if (self::is_this_machine($parts['host'] ?? '')) {
            return null;
        }
        foreach ((array) ($CFG->local_catquizlab_worker_origins ?? []) as $allowed) {
            if (is_string($allowed) && self::origin($url) === self::origin($allowed)) {
                return null;
            }
        }

        return get_string('target:foreign', 'local_catquizlab', self::origin($url));
    }

    /**
     * Whether the address in force may be used.
     *
     * @return bool
     */
    public static function trusted(): bool {
        return self::refusal(self::url()) === null;
    }

    /**
     * An HTTP client for the address in force: no redirect is followed, so that nothing sent to it is sent on.
     *
     * Moodle's list of blocked hosts is meant for addresses people type in, and blocks the site's own internal one with
     * them; it is set aside for this address only, after the check above.
     *
     * @return \curl
     * @throws \moodle_exception When the address may not be used.
     */
    public static function client(): \curl {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $refusal = self::refusal(self::url());
        if ($refusal !== null) {
            throw new \moodle_exception('target:refused', 'local_catquizlab', '', $refusal);
        }
        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setopt(['CURLOPT_FOLLOWLOCATION' => 0, 'CURLOPT_MAXREDIRS' => 0, 'CURLOPT_TIMEOUT' => 20,
            'CURLOPT_CONNECTTIMEOUT' => 10]);

        return $curl;
    }

    /**
     * Whether a host name is this machine, by the name alone: nothing is asked.
     *
     * @param string $host The host.
     * @return bool
     */
    protected static function is_this_machine(string $host): bool {
        $host = strtolower(trim($host, '[]'));

        return $host === 'localhost' || $host === '::1'
            || (preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host) && filter_var($host, FILTER_VALIDATE_IP) !== false);
    }

    /**
     * Scheme, host and port, comparable.
     *
     * @param string $url The address.
     * @return string
     */
    protected static function origin(string $url): string {
        $parts = parse_url(trim($url));
        $parts = is_array($parts) ? $parts : [];
        $scheme = strtolower($parts['scheme'] ?? '');

        return $scheme . '://' . strtolower($parts['host'] ?? '') . ':'
            . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    }

    /**
     * The path of an address, comparable.
     *
     * @param string $url The address.
     * @return string
     */
    protected static function path(string $url): string {
        return rtrim((string) (parse_url(trim($url), PHP_URL_PATH) ?? ''), '/');
    }
}
